<?php

trait OIDCFunctions
{
	/**
	 * Provider registry with provider-specific configurations
	 */
	private $oidcProviders = [
		'authentik' => [
			'configPrefix' => 'oidcAuthentik',
			'defaultGroupClaim' => 'groups',
			'supportsEndSession' => true,
		],
		'keycloak' => [
			'configPrefix' => 'oidcKeycloak',
			'defaultGroupClaim' => 'groups',
			'supportsEndSession' => true,
		],
		'pocketid' => [
			'configPrefix' => 'oidcPocketid',
			'defaultGroupClaim' => 'groups',
			'supportsEndSession' => false,
		],
		'zitadel' => [
			'configPrefix' => 'oidcZitadel',
			'defaultGroupClaim' => 'urn:zitadel:iam:org:project:roles',
			'supportsEndSession' => true,
			'rolesAsObject' => true,
		],
	];

	/**
	 * Get list of enabled OIDC providers
	 */
	public function getEnabledOIDCProviders()
	{
		$enabled = [];
		if (!$this->config['oidcEnabled']) {
			return $enabled;
		}
		foreach ($this->oidcProviders as $provider => $config) {
			$enabledKey = $config['configPrefix'] . 'Enabled';
			if ($this->config[$enabledKey] ?? false) {
				$enabled[$provider] = $config;
			}
		}
		return $enabled;
	}

	/**
	 * Get provider configuration
	 */
	public function getOIDCProviderConfig($provider)
	{
		if (!isset($this->oidcProviders[$provider])) {
			return null;
		}
		$config = $this->oidcProviders[$provider];
		$prefix = $config['configPrefix'];
		return [
			'provider' => $provider,
			'name' => $this->config[$prefix . 'Name'] ?? ucfirst($provider),
			'clientId' => $this->config[$prefix . 'ClientId'] ?? '',
			'clientSecret' => ($this->config[$prefix . 'ClientSecret'] ?? ''),
			'discoveryUrl' => $this->config[$prefix . 'DiscoveryUrl'] ?? '',
			'scopes' => $this->config[$prefix . 'Scopes'] ?? 'openid,profile,email',
			'groupClaim' => $this->config[$prefix . 'GroupClaim'] ?: ($config['defaultGroupClaim'] ?? 'groups'),
			'supportsEndSession' => $config['supportsEndSession'] ?? false,
			'rolesAsObject' => $config['rolesAsObject'] ?? false,
		];
	}

	/**
	 * Fetch and cache OIDC discovery document
	 */
	public function getOIDCDiscovery($provider)
	{
		$config = $this->getOIDCProviderConfig($provider);
		if (!$config || empty($config['discoveryUrl'])) {
			$this->setLoggerChannel('OIDC')->warning('Discovery URL not configured for provider: ' . $provider);
			return null;
		}
		$cacheKey = 'oidc_discovery_' . $provider;
		$cached = $_SESSION[$cacheKey] ?? null;
		if ($cached && (time() - ($cached['fetched_at'] ?? 0)) < 3600) {
			return $cached['data'];
		}
		try {
			$options = ['verify' => $this->config['oidcCaFile'] ?: $this->getCert()];
			$response = \WpOrg\Requests\Requests::get($config['discoveryUrl'], [], $options);
			if ($response->success) {
				$discovery = json_decode($response->body, true);
				$_SESSION[$cacheKey] = [
					'data' => $discovery,
					'fetched_at' => time(),
				];
				return $discovery;
			}
			$this->setLoggerChannel('OIDC')->warning('Failed to fetch discovery document: ' . $response->status_code);
			return null;
		} catch (\WpOrg\Requests\Exception $e) {
			$this->setLoggerChannel('OIDC')->error($e);
			return null;
		}
	}

	/**
	 * Generate PKCE code verifier and challenge
	 */
	public function generatePKCE()
	{
		$codeVerifier = bin2hex(random_bytes(32));
		$codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
		return [
			'code_verifier' => $codeVerifier,
			'code_challenge' => $codeChallenge,
			'code_challenge_method' => 'S256',
		];
	}

	/**
	 * Generate state parameter for CSRF protection
	 */
	public function generateOIDCState($provider)
	{
		$state = bin2hex(random_bytes(16));
		$_SESSION['oidc_state'] = $state;
		$_SESSION['oidc_state_provider'] = $provider;
		$_SESSION['oidc_state_time'] = time();
		return $state;
	}

	/**
	 * Validate state parameter
	 */
	public function validateOIDCState($state, $provider)
	{
		$storedState = $_SESSION['oidc_state'] ?? null;
		$storedProvider = $_SESSION['oidc_state_provider'] ?? null;
		$stateTime = $_SESSION['oidc_state_time'] ?? 0;
		// State expires after 10 minutes
		if (time() - $stateTime > 600) {
			$this->setLoggerChannel('OIDC')->warning('OIDC state expired');
			return false;
		}
		if (!hash_equals($storedState ?? '', $state) || $storedProvider !== $provider) {
			$this->setLoggerChannel('OIDC')->warning('OIDC state mismatch');
			return false;
		}
		// Clear used state
		unset($_SESSION['oidc_state'], $_SESSION['oidc_state_provider'], $_SESSION['oidc_state_time']);
		return true;
	}

	/**
	 * Generate authorization URL for OIDC provider
	 */
	public function getOIDCAuthorizationUrl($provider)
	{
		$config = $this->getOIDCProviderConfig($provider);
		if (!$config) {
			return null;
		}
		$discovery = $this->getOIDCDiscovery($provider);
		if (!$discovery || empty($discovery['authorization_endpoint'])) {
			$this->setLoggerChannel('OIDC')->warning('Authorization endpoint not found in discovery');
			return null;
		}
		$pkce = $this->generatePKCE();
		$_SESSION['oidc_code_verifier'] = $pkce['code_verifier'];
		$state = $this->generateOIDCState($provider);
		$nonce = bin2hex(random_bytes(16));
		$_SESSION['oidc_nonce'] = $nonce;
		$scopes = str_replace(',', ' ', $config['scopes']);
		$params = [
			'response_type' => 'code',
			'client_id' => $config['clientId'],
			'redirect_uri' => $this->getServerPath() . 'api/v2/oidc/' . $provider . '/callback',
			'scope' => $scopes,
			'state' => $state,
			'nonce' => $nonce,
			'code_challenge' => $pkce['code_challenge'],
			'code_challenge_method' => $pkce['code_challenge_method'],
		];
		return $discovery['authorization_endpoint'] . '?' . http_build_query($params);
	}

	/**
	 * Exchange authorization code for tokens
	 */
	public function exchangeOIDCCode($provider, $code)
	{
		$config = $this->getOIDCProviderConfig($provider);
		if (!$config) {
			return null;
		}
		$discovery = $this->getOIDCDiscovery($provider);
		if (!$discovery || empty($discovery['token_endpoint'])) {
			$this->setLoggerChannel('OIDC')->warning('Token endpoint not found in discovery');
			return null;
		}
		$codeVerifier = $_SESSION['oidc_code_verifier'] ?? '';
		unset($_SESSION['oidc_code_verifier']);
		$data = [
			'grant_type' => 'authorization_code',
			'code' => $code,
			'redirect_uri' => $this->getServerPath() . 'api/v2/oidc/' . $provider . '/callback',
			'client_id' => $config['clientId'],
			'client_secret' => $config['clientSecret'],
			'code_verifier' => $codeVerifier,
		];
		try {
			$options = ['verify' => $this->config['oidcCaFile'] ?: $this->getCert()];
			$response = \WpOrg\Requests\Requests::post($discovery['token_endpoint'], [
				'Content-Type' => 'application/x-www-form-urlencoded',
			], http_build_query($data), $options);
			if ($response->success) {
				$tokens = json_decode($response->body, true);
				$this->setLoggerChannel('OIDC')->debug('Token exchange successful for provider: ' . $provider);
				return $tokens;
			}
			$this->setLoggerChannel('OIDC')->warning('Token exchange failed: ' . $response->body);
			return null;
		} catch (\WpOrg\Requests\Exception $e) {
			$this->setLoggerChannel('OIDC')->error($e);
			return null;
		}
	}

	/**
	 * Get user info from OIDC provider
	 */
	public function getOIDCUserInfo($provider, $accessToken)
	{
		$discovery = $this->getOIDCDiscovery($provider);
		if (!$discovery || empty($discovery['userinfo_endpoint'])) {
			$this->setLoggerChannel('OIDC')->warning('Userinfo endpoint not found, using ID token claims');
			return null;
		}
		try {
			$options = ['verify' => $this->config['oidcCaFile'] ?: $this->getCert()];
			$response = \WpOrg\Requests\Requests::get($discovery['userinfo_endpoint'], [
				'Authorization' => 'Bearer ' . $accessToken,
			], $options);
			if ($response->success) {
				return json_decode($response->body, true);
			}
			$this->setLoggerChannel('OIDC')->warning('Userinfo request failed: ' . $response->status_code);
			return null;
		} catch (\WpOrg\Requests\Exception $e) {
			$this->setLoggerChannel('OIDC')->error($e);
			return null;
		}
	}

	/**
	 * The claims of the ID token, or null when it is not for this login. It comes straight from the provider's token
	 * endpoint, over a connection whose certificate is checked, so its signature does not have to be (OpenID Connect
	 * Core 3.1.3.7, point 6); issuer, audience, expiry and nonce do.
	 */
	public function validateOIDCIdToken($provider, $idToken, $nonce)
	{
		$parts = explode('.', (string)$idToken);
		$claims = count($parts) === 3 ? json_decode((string)base64_decode(strtr($parts[1], '-_', '+/')), true) : null;
		$issuer = (string)($this->getOIDCDiscovery($provider)['issuer'] ?? '');
		$clientId = (string)$this->getOIDCProviderConfig($provider)['clientId'];
		$problem = null;
		if (!is_array($claims)) {
			$problem = 'missing or unreadable';
		} elseif ($issuer === '' || ($claims['iss'] ?? null) !== $issuer) {
			$problem = 'other issuer';
		} elseif ($clientId === '' || !in_array($clientId, (array)($claims['aud'] ?? []), true) || (isset($claims['azp']) && $claims['azp'] !== $clientId)) {
			$problem = 'meant for another client';
		} elseif (!is_numeric($claims['exp'] ?? null) || $claims['exp'] < time() - 60) {
			$problem = 'expired';
		} elseif (!is_string($nonce) || $nonce === '' || !is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])) {
			$problem = 'nonce does not match';
		} elseif (!is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
			$problem = 'no subject';
		}
		if ($problem) {
			$this->setLoggerChannel('OIDC')->warning('ID token refused: ' . $problem);
			return null;
		}
		return $claims;
	}

	/**
	 * Extract groups from OIDC claims
	 */
	public function extractOIDCGroups($provider, $claims)
	{
		$config = $this->getOIDCProviderConfig($provider);
		$groupClaim = $config['groupClaim'] ?? $this->config['oidcGroupClaimName'];
		$groups = $claims[$groupClaim] ?? [];
		// Handle Zitadel's role format (object keys)
		if ($provider === 'zitadel' && ($config['rolesAsObject'] ?? false)) {
			if (is_array($groups) && !empty($groups) && !isset($groups[0])) {
				$groups = array_keys($groups);
			}
		}
		// Ensure array format
		if (is_string($groups)) {
			$groups = [$groups];
		}
		return $groups;
	}

	/**
	 * Map OIDC groups to Londerland group ID
	 */
	public function mapOIDCGroupToLonderland($oidcGroups)
	{
		$mappings = json_decode($this->config['oidcGroupMappings'] ?? '{}', true) ?: [];
		$mode = $this->config['oidcGroupMappingMode'] ?? 'first';
		$matchedGroups = [];
		foreach ($oidcGroups as $oidcGroup) {
			// Direct match
			if (isset($mappings[$oidcGroup])) {
				$matchedGroups[] = (int)$mappings[$oidcGroup];
				continue;
			}
			// Try matching without leading slash (Keycloak nested groups)
			$stripped = ltrim($oidcGroup, '/');
			if (isset($mappings[$stripped])) {
				$matchedGroups[] = (int)$mappings[$stripped];
				continue;
			}
			// Try matching last segment only
			$segments = explode('/', $stripped);
			$lastSegment = end($segments);
			if (isset($mappings[$lastSegment])) {
				$matchedGroups[] = (int)$mappings[$lastSegment];
			}
		}
		if (empty($matchedGroups)) {
			// Fallback to default group
			$defaultGroupId = $this->config['oidcDefaultGroupId'];
			if ($defaultGroupId !== null && $defaultGroupId !== '') {
				return (int)$defaultGroupId;
			}
			// Use system default
			return $this->getDefaultGroupId();
		}
		switch ($mode) {
			case 'highest_privilege':
				// Lower group_id = higher privilege in Londerland (0 = admin)
				return min($matchedGroups);
			case 'lowest_privilege':
				return max($matchedGroups);
			case 'first':
			default:
				return $matchedGroups[0];
		}
	}

	/**
	 * Get default group ID from system settings
	 */
	private function getDefaultGroupId()
	{
		// Default to group ID 3 (User) if not configured
		return 3;
	}

	/* ===== which provider account belongs to which Londerland user =====
	 * The provider's "sub" never changes and cannot be chosen by the user, unlike a username. It is stored on the first
	 * login, and from then on only that provider account opens the Londerland user.
	 */
	private function oidcIdentitiesExist()
	{
		if ($this->config['driver'] == 'sqlite3') {
			$query = ["SELECT `name` FROM `sqlite_master` WHERE `type` = 'table' AND `name` = %s", 'oidc_identities'];
		} else {
			$query = ['SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s', (string)$this->config['dbName'], 'oidc_identities'];
		}
		return (bool)$this->processQueries([['function' => 'fetchSingle', 'query' => $query]]);
	}

	private function findOIDCUser($issuer, $subject)
	{
		if (!$this->oidcIdentitiesExist()) {
			return null;
		}
		$identities = $this->processQueries([['function' => 'fetchAll', 'query' => ['SELECT * FROM `oidc_identities` WHERE `subject` = ?', $subject]]]) ?: [];
		foreach ($identities as $identity) {
			// compared here as well, because MySQL ignores upper and lower case
			if ((string)$identity['subject'] === $subject && (string)$identity['issuer'] === $issuer) {
				return $this->getUserById($identity['user_id']) ?: null;
			}
		}
		return null;
	}

	private function rememberOIDCUser($issuer, $subject, $userId)
	{
		if (!$this->oidcIdentitiesExist()) {
			$this->processQueries([['function' => 'query', 'query' => 'CREATE TABLE `oidc_identities` (
				`id`	INTEGER PRIMARY KEY AUTOINCREMENT UNIQUE,
				`issuer`	TEXT,
				`subject`	TEXT,
				`user_id`	INTEGER
			);']]);
		}
		return $this->processQueries([['function' => 'query', 'query' => ['INSERT INTO [oidc_identities]', [
			'issuer' => $issuer,
			'subject' => $subject,
			'user_id' => (int)$userId,
		]]]]) !== false;
	}

	// The user already belongs to another account of this provider
	private function oidcUserTaken($issuer, $userId)
	{
		return $this->oidcIdentitiesExist() && $this->processQueries([['function' => 'fetchSingle', 'query' => ['SELECT `id` FROM `oidc_identities` WHERE `user_id` = ? AND `issuer` = ?', (int)$userId, $issuer]]]);
	}

	// Called when a user is deleted
	public function forgetOIDCIdentities($userId)
	{
		if ($this->oidcIdentitiesExist()) {
			$this->processQueries([['function' => 'query', 'query' => ['DELETE FROM `oidc_identities` WHERE `user_id` = ?', (int)$userId]]]);
		}
	}

	/**
	 * Create or link user from OIDC claims
	 */
	public function createOrLinkOIDCUser($provider, $userInfo, $oidcGroups)
	{
		$text = function ($claim) use ($userInfo) {
			return is_scalar($userInfo[$claim] ?? null) ? trim((string)$userInfo[$claim]) : '';
		};
		$subject = $text('sub');
		$issuer = (string)($this->getOIDCDiscovery($provider)['issuer'] ?? '');
		$email = $text('email');
		// Stored the same way as every other username, which is shown in pages as it is
		$username = $this->sanitizeUserString($text('preferred_username') ?: ($text('name') ?: $subject));
		$image = $text('picture');
		$image = preg_match('/^https?:\/\//i', $image) ? $this->sanitizeUserString($image) : '';
		if ($subject === '' || $issuer === '') {
			$this->setLoggerChannel('OIDC')->warning('The provider sent no subject (sub) or issuer');
			return null;
		}
		$groupId = $this->mapOIDCGroupToLonderland($oidcGroups);
		$group = $this->getGroupByGroupId($groupId);
		$groupName = $group['group'] ?? 'User';
		$existingUser = $this->findOIDCUser($issuer, $subject);
		if (!$existingUser) {
			// First login of this provider account. A username alone proves nothing, as people can often choose it at the
			// provider; an address the provider does not mark as verified could be anyone's
			$emailVerified = $email !== '' && filter_var($userInfo['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
			$match = $emailVerified ? $this->getUserByEmail($email) : null;
			if ($match && !$this->config['oidcLinkExistingUsers'] && mb_strtolower((string)$match['username']) !== mb_strtolower($username)) {
				$match = null;
			}
			if ($match && $this->oidcUserTaken($issuer, $match['id'])) {
				$this->setLoggerChannel('OIDC')->warning('User is already linked to another account of this provider: ' . $match['username']);
				$match = null;
			}
			if ($match) {
				if (!$this->rememberOIDCUser($issuer, $subject, $match['id'])) {
					return null;
				}
				$existingUser = $match;
				$this->setLoggerChannel('OIDC')->info('Linked existing user: ' . $existingUser['username']);
			}
		}
		if ($existingUser) {
			// auth_service holds the 2FA setting (type::secret), so OIDC must not touch it; only the group may change
			if ($this->config['oidcUpdateGroupsOnLogin']) {
				$this->updateUserById($existingUser['id'], ['group_id' => $groupId, 'group' => $groupName]);
			}
			return $existingUser;
		}
		if ($username === '' || $this->usernameTaken($username, $email !== '' ? $email : $username)) {
			$this->setLoggerChannel('OIDC')->warning('Not logged in: a user with this username or email exists, but the provider did not confirm the same email address for it: ' . $username);
			return null;
		}
		// Create new user if auto-create is enabled
		if (!$this->config['oidcAutoCreateUsers']) {
			$this->setLoggerChannel('OIDC')->warning('User not found and auto-create disabled: ' . $username);
			return null;
		}
		// Generate random password (user won't use it)
		$password = bin2hex(random_bytes(16));
		$userInfo = [
			'username' => $username,
			'password' => password_hash($password, PASSWORD_BCRYPT),
			'email' => $email,
			'group' => $groupName,
			'group_id' => $groupId,
			'image' => $image ?: $this->gravatar($email),
			'register_date' => $this->currentTime,
			'auth_service' => 'internal',
		];
		try {
			$this->db->query('INSERT INTO [users]', $userInfo);
			$this->setLoggerChannel('OIDC')->info('Created new OIDC user: ' . $username);
			$user = $this->getUserByUsername($username);
			return $user && $this->rememberOIDCUser($issuer, $subject, $user['id']) ? $user : null;
		} catch (Exception $e) {
			$this->setLoggerChannel('OIDC')->error($e);
			return null;
		}
	}

	/**
	 * Process OIDC callback
	 */
	public function processOIDCCallback($provider, $code, $state)
	{
		// Validate state
		if (!$this->validateOIDCState($state, $provider)) {
			$this->setAPIResponse('error', 'Invalid or expired state parameter', 400);
			return false;
		}
		// Exchange code for tokens
		$tokens = $this->exchangeOIDCCode($provider, $code);
		if (!$tokens || empty($tokens['access_token'])) {
			$this->setAPIResponse('error', 'Failed to exchange authorization code', 500);
			return false;
		}
		$nonce = $_SESSION['oidc_nonce'] ?? null;
		unset($_SESSION['oidc_nonce']);
		$claims = $this->validateOIDCIdToken($provider, $tokens['id_token'] ?? '', $nonce);
		if (!$claims) {
			$this->setAPIResponse('error', 'The provider sent an invalid ID token', 400);
			return false;
		}
		// The userinfo endpoint usually knows more (groups); it has to be about the same person
		$userInfo = $this->getOIDCUserInfo($provider, $tokens['access_token']) ?: $claims;
		if (($userInfo['sub'] ?? null) !== $claims['sub']) {
			$this->setLoggerChannel('OIDC')->warning('User information is about someone else than the ID token');
			$this->setAPIResponse('error', 'Failed to get user information', 400);
			return false;
		}
		// Extract groups
		$groups = $this->extractOIDCGroups($provider, $userInfo);
		// Create or link user
		$user = $this->createOrLinkOIDCUser($provider, $userInfo, $groups);
		if (!$user) {
			$this->setAPIResponse('error', 'Your account could not be linked to a Londerland user. Ask your admin to check the Londerland log.', 403);
			return false;
		}
		// Create Londerland token
		$this->createToken($user['username'], $user['email'], $this->config['rememberMeDays']);
		$this->setLoggerChannel('OIDC')->info('OIDC login successful: ' . $user['username']);
		return $user;
	}

	/**
	 * Initiate OIDC authorization flow
	 */
	public function initiateOIDCFlow($provider)
	{
		if (!$this->config['oidcEnabled']) {
			$this->setAPIResponse('error', 'OIDC is not enabled', 403);
			return false;
		}
		$enabledProviders = $this->getEnabledOIDCProviders();
		if (!isset($enabledProviders[$provider])) {
			$this->setAPIResponse('error', 'Provider not enabled: ' . $provider, 404);
			return false;
		}
		$authUrl = $this->getOIDCAuthorizationUrl($provider);
		if (!$authUrl) {
			$this->setAPIResponse('error', 'Failed to generate authorization URL', 500);
			return false;
		}
		header('Location: ' . $authUrl);
		exit;
	}

	/**
	 * Test OIDC provider connection
	 */
	public function testOIDCConnection($provider)
	{
		$config = $this->getOIDCProviderConfig($provider);
		if (!$config) {
			$this->setAPIResponse('error', 'Provider not found', 404);
			return false;
		}
		if (empty($config['discoveryUrl'])) {
			$this->setAPIResponse('error', 'Discovery URL not configured', 422);
			return false;
		}
		if (empty($config['clientId'])) {
			$this->setAPIResponse('error', 'Client ID not configured', 422);
			return false;
		}
		$discovery = $this->getOIDCDiscovery($provider);
		if (!$discovery) {
			$this->setAPIResponse('error', 'Failed to fetch discovery document', 500);
			return false;
		}
		$required = ['authorization_endpoint', 'token_endpoint', 'issuer'];
		foreach ($required as $field) {
			if (empty($discovery[$field])) {
				$this->setAPIResponse('error', 'Discovery document missing: ' . $field, 500);
				return false;
			}
		}
		$this->setAPIResponse('success', 'OIDC connection successful - Issuer: ' . $discovery['issuer'], 200);
		return true;
	}

	/**
	 * Output callback success page - redirects to Londerland root
	 */
	public function outputOIDCCallbackSuccess($username)
	{
		$this->setLoggerChannel('OIDC')->info('Redirecting user after successful login: ' . $username);
		header('Location: ' . $this->getServerPath());
		exit;
	}

	/**
	 * Output callback error page
	 */
	public function outputOIDCCallbackError($error)
	{
		echo '<!DOCTYPE html>
<html lang="en">
<head>
	<link rel="stylesheet" href="' . $this->getServerPath() . '/css/mvp.css">
	<meta charset="utf-8">
	<meta name="description" content="OIDC Login Error">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title>OIDC Login Error</title>
</head>
<body>
	<main>
		<section>
			<aside>
				<h3>Login Failed</h3>
				<p>' . htmlspecialchars($error) . '</p>
				<p><a href="javascript:window.close()">Close this window</a></p>
			</aside>
		</section>
	</main>
</body>
</html>';
		exit;
	}

	/**
	 * Check if auto-redirect to OIDC is enabled
	 */
	public function shouldAutoRedirectToOIDC()
	{
		if (!$this->config['oidcEnabled'] || !$this->config['oidcAutoRedirect']) {
			return false;
		}
		$provider = $this->config['oidcAutoRedirectProvider'] ?? '';
		if (empty($provider)) {
			return false;
		}
		$enabledProviders = $this->getEnabledOIDCProviders();
		return isset($enabledProviders[$provider]);
	}

	/**
	 * Get auto-redirect provider
	 */
	public function getAutoRedirectProvider()
	{
		return $this->config['oidcAutoRedirectProvider'] ?? '';
	}
}
