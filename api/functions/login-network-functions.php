<?php

/**
 * Login only from chosen networks (Docker environment variables):
 *  LONDERLAND_LOGIN_ALLOWED_IPS     IPs and subnets that may log in, comma or space separated
 *                                    (for example "192.168.1.0/24, 10.8.0.0/24, 203.0.113.7, fd00::/8").
 *                                    Empty or not set = logging in works from everywhere, as before.
 *  LONDERLAND_TRUSTED_PROXIES       Reverse proxies whose X-Forwarded-For header is believed. Without it the
 *                                    address that connects to the container counts, so behind a proxy every
 *                                    visitor would look like the proxy.
 * Logins are refused in the backend (every token is made by createToken), not only hidden in the browser.
 */
trait LoginNetworkFunctions
{
	private function loginNetworkList($variable)
	{
		$value = getenv($variable);
		if ($value === false) {
			$value = $_SERVER[$variable] ?? '';
		}
		return array_values(array_filter(preg_split('/[\s,;]+/', trim((string)$value))));
	}

	/**
	 * true when $ip is inside $network: a single address or a subnet like 192.168.1.0/24 or fd00::/8
	 */
	public function ipInNetwork($ip, $network)
	{
		$ipBinary = @inet_pton($ip);
		if ($ipBinary === false) {
			return false;
		}
		$parts = explode('/', $network, 2);
		$networkBinary = @inet_pton($parts[0]);
		if ($networkBinary === false) {
			return false;
		}
		// IPv4 written as IPv6 (::ffff:192.168.1.5) is compared as IPv4
		if (strlen($ipBinary) === 16 && strlen($networkBinary) === 4 && strncmp($ipBinary, str_repeat("\0", 10) . "\xff\xff", 12) === 0) {
			$ipBinary = substr($ipBinary, 12);
		}
		if (strlen($ipBinary) !== strlen($networkBinary)) {
			return false;
		}
		$maxBits = strlen($ipBinary) * 8;
		$bits = isset($parts[1]) ? $parts[1] : (string)$maxBits;
		if (!ctype_digit($bits) || (int)$bits > $maxBits) {
			return false;
		}
		$bits = (int)$bits;
		$fullBytes = intdiv($bits, 8);
		if (strncmp($ipBinary, $networkBinary, $fullBytes) !== 0) {
			return false;
		}
		$rest = $bits % 8;
		if ($rest === 0) {
			return true;
		}
		$mask = (0xFF << (8 - $rest)) & 0xFF;
		return (ord($ipBinary[$fullBytes]) & $mask) === (ord($networkBinary[$fullBytes]) & $mask);
	}

	private function ipInNetworks($ip, $networks)
	{
		foreach ($networks as $network) {
			if ($this->ipInNetwork($ip, $network)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Address of the visitor for the login check. X-Forwarded-For is only read when the request comes from a
	 * trusted proxy, and then the right-most address that is not a trusted proxy counts, so a visitor cannot
	 * pick an allowed address by sending the header themselves.
	 */
	public function requestFromTrustedProxy()
	{
		$trusted = $this->loginNetworkList('LONDERLAND_TRUSTED_PROXIES');
		return $trusted && $this->ipInNetworks(trim((string)($_SERVER['REMOTE_ADDR'] ?? '')), $trusted);
	}

	public function loginClientIP()
	{
		$remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
		$trusted = $this->loginNetworkList('LONDERLAND_TRUSTED_PROXIES');
		if (!$trusted || !$this->ipInNetworks($remote, $trusted) || empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
			return $remote;
		}
		$chain = array_map('trim', explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']));
		$client = $remote;
		for ($index = count($chain) - 1; $index >= 0; $index--) {
			if (!filter_var($chain[$index], FILTER_VALIDATE_IP)) {
				break;
			}
			$client = $chain[$index];
			if (!$this->ipInNetworks($client, $trusted)) {
				break;
			}
		}
		return $client;
	}

	public function loginAllowedFromNetwork()
	{
		$allowed = $this->loginNetworkList('LONDERLAND_LOGIN_ALLOWED_IPS');
		if (!$allowed) {
			return true;
		}
		return $this->ipInNetworks($this->loginClientIP(), $allowed);
	}

	/**
	 * Call before anything that logs someone in or creates an account: false (and a 403 API answer) when the
	 * visitor's network may not log in
	 */
	public function loginNetworkCheck()
	{
		if ($this->loginAllowedFromNetwork()) {
			return true;
		}
		$ip = $this->loginClientIP();
		if (isset($this->logger)) {
			$this->setLoggerChannel('Authentication');
			$this->logger->warning('Login refused: ' . $ip . ' is not in LONDERLAND_LOGIN_ALLOWED_IPS');
		}
		$this->setAPIResponse('error', 'Logging in is not allowed from your network (' . $ip . ')', 403);
		return false;
	}

	/* ===== setup code =====
	 * Without a config file Londerland starts its setup wizard: on a new install, but also when the data folder is
	 * suddenly missing. So that no visitor can take over the site then, the wizard asks for a code that is only written
	 * to the container log (docker logs). It is kept in a .php file, which shows nothing when it is opened.
	 */
	private function setupCodeFile()
	{
		return dirname($this->userConfigPath) . DIRECTORY_SEPARATOR . 'setup-code.php';
	}

	// Called when the wizard opens: makes the code when there is none, and writes it to the log at most once a minute
	public function announceSetupCode()
	{
		if ($this->hasConfig()) {
			return;
		}
		$file = $this->setupCodeFile();
		if (!is_file($file)) {
			$this->makeDir(dirname($file), 0770);
			$code = $this->randString(12, 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789');
			// x: of two visitors at the same time, only the first makes a code
			$handle = @fopen($file, 'x');
			if ($handle) {
				fwrite($handle, "<?php return '" . $code . "';\n");
				fclose($handle);
				@chmod($file, 0600);
			}
		} elseif (filemtime($file) > time() - 60) {
			return;
		}
		@touch($file);
		clearstatcache(true, $file);
		$code = is_file($file) ? include $file : null;
		file_put_contents('php://stderr', is_string($code) ? '[Londerland] Setup code for the setup wizard: ' . $code . PHP_EOL : '[Londerland] Could not write the setup code: is the data folder writable?' . PHP_EOL);
	}

	public function checkSetupCode($array)
	{
		$file = $this->setupCodeFile();
		$expected = is_file($file) ? include $file : null;
		$code = $array['setupCode'] ?? null;
		if (is_string($expected) && $expected !== '' && is_string($code) && hash_equals($expected, strtoupper(trim($code)))) {
			return true;
		}
		$this->setAPIResponse('error', 'The setup code is not correct. It is in the container log (docker logs).', 403);
		return false;
	}

	public function forgetSetupCode()
	{
		@unlink($this->setupCodeFile());
	}

	/* ===== passwords from recovery e-mails =====
	 * Asking for a new password changes nothing yet, as anyone can fill in someone's e-mail address: the password from
	 * the e-mail works next to the current one for an hour, and replaces it on the first login. Stored hashed.
	 */
	private const RECOVERY_LIFETIME = 3600;

	private function recoveryPasswords(callable $change)
	{
		$handle = @fopen(dirname($this->userConfigPath) . DIRECTORY_SEPARATOR . 'recovery-passwords.json', 'c+');
		if (!$handle) {
			return null;
		}
		flock($handle, LOCK_EX);
		@chmod(dirname($this->userConfigPath) . DIRECTORY_SEPARATOR . 'recovery-passwords.json', 0600);
		$entries = array_filter(json_decode((string)stream_get_contents($handle), true) ?: [], function ($entry) {
			return ($entry['expires'] ?? 0) > time();
		});
		$result = $change($entries);
		ftruncate($handle, 0);
		rewind($handle);
		fwrite($handle, json_encode((object)$entries));
		fflush($handle);
		flock($handle, LOCK_UN);
		fclose($handle);
		return $result;
	}

	public function saveRecoveryPassword($userId, $password)
	{
		$hash = password_hash($password, PASSWORD_BCRYPT);
		$this->recoveryPasswords(function (&$entries) use ($userId, $hash) {
			$entries[(int)$userId] = ['hash' => $hash, 'expires' => time() + self::RECOVERY_LIFETIME];
		});
	}

	public function isRecoveryPassword($userId, $password)
	{
		$hash = $this->recoveryPasswords(function (&$entries) use ($userId) {
			return $entries[(int)$userId]['hash'] ?? null;
		});
		return is_string($hash) && is_string($password) && password_verify($password, $hash);
	}

	public function forgetRecoveryPassword($userId)
	{
		$this->recoveryPasswords(function (&$entries) use ($userId) {
			unset($entries[(int)$userId]);
		});
	}

	/**
	 * Before a change that hands over the account (password, e-mail address, 2FA): a login of the last 10 minutes or the
	 * current password. The first also covers users without a password they know (OpenID Connect, proxy login).
	 */
	public function confirmIdentity($array)
	{
		if ($this->isApiKey($this->requestApiKey()) || empty($this->user['userID'])) {
			return true;
		}
		$login = $this->user['tokenDate'] ?? null;
		if ($login instanceof DateTimeInterface && $login->getTimestamp() > time() - 600) {
			return true;
		}
		$password = is_array($array) ? ($array['currentPassword'] ?? null) : null;
		$message = 'Enter your current password to make this change. If you do not have one, log out and in again first.';
		if (is_string($password) && $password !== '') {
			$throttleKeys = $this->throttleKeys('confirm', $this->user['username']);
			if ($this->throttleWait($throttleKeys) > 0) {
				$this->setAPIResponse('error', 'Too many wrong passwords. Try again later.', 429);
				return false;
			}
			if (password_verify($password, (string)($this->getUserById($this->user['userID'])['password'] ?? ''))) {
				return true;
			}
			$this->throttleHit($throttleKeys);
			$message = 'That password is not correct';
		}
		$this->setAPIResponse('error', $message, 403, ['confirmPassword' => true]);
		return false;
	}

	/* ===== limit on wrong logins, kept on the server =====
	 * The browser used to count its own wrong logins, so a script could simply try passwords without end. Wrong
	 * passwords and 2FA codes are now counted per account and per address in data/config/login-throttle.json
	 * (never served by the web server). After "Max Login Attempts" wrong tries the account or address has to wait
	 * for the "Login Lockout" time (at least one minute).
	 */
	private const THROTTLE_WINDOW = 900;

	private function throttleFile()
	{
		return dirname($this->userConfigPath) . DIRECTORY_SEPARATOR . 'login-throttle.json';
	}

	// Runs $change on the stored counters while holding a lock on the file
	private function throttleUpdate(callable $change)
	{
		$handle = @fopen($this->throttleFile(), 'c+');
		if (!$handle) {
			return null;
		}
		flock($handle, LOCK_EX);
		$entries = json_decode((string)stream_get_contents($handle), true) ?: [];
		$now = time();
		foreach ($entries as $key => $entry) {
			if (($entry['until'] ?? 0) <= $now && ($entry['first'] ?? 0) <= $now - self::THROTTLE_WINDOW) {
				unset($entries[$key]);
			}
		}
		$result = $change($entries, $now);
		ftruncate($handle, 0);
		rewind($handle);
		fwrite($handle, json_encode($entries));
		fflush($handle);
		flock($handle, LOCK_UN);
		fclose($handle);
		@chmod($this->throttleFile(), 0600);
		return $result;
	}

	/**
	 * Counter names for an action ("login", "recover", "register"): one for the visitor's address and, when a name is
	 * given, one for that account. Behind a proxy that is not in LONDERLAND_TRUSTED_PROXIES every visitor has the
	 * proxy's address, so the address is then left out (one visitor would lock out everyone).
	 */
	public function throttleKeys($action, $username = '')
	{
		$keys = [];
		if (!$this->behindUnknownProxy()) {
			$keys[] = $action . ':ip:' . sha1($this->userIP());
		}
		$username = strtolower(trim((string)$username));
		if ($username !== '') {
			$keys[] = $action . ':user:' . sha1($username);
		}
		return $keys;
	}

	// Seconds the visitor still has to wait, 0 when not locked out
	public function throttleWait(array $keys)
	{
		$wait = $this->throttleUpdate(function (&$entries, $now) use ($keys) {
			$wait = 0;
			foreach ($keys as $key) {
				$wait = max($wait, ($entries[$key]['until'] ?? 0) - $now);
			}
			return $wait;
		});
		return max(0, (int)$wait);
	}

	// Counts one wrong try; an address may fail four times as often as one account (several people can share it)
	public function throttleHit(array $keys, $limit = null)
	{
		$limit = max(1, (int)($limit ?? $this->config['loginAttempts']));
		$lock = max(60, (int)ceil(((int)$this->config['loginLockout']) / 1000));
		$this->throttleUpdate(function (&$entries, $now) use ($keys, $limit, $lock) {
			foreach ($keys as $key) {
				$entry = $entries[$key] ?? ['count' => 0, 'first' => $now, 'until' => 0];
				if ($entry['first'] <= $now - self::THROTTLE_WINDOW) {
					$entry = ['count' => 0, 'first' => $now, 'until' => 0];
				}
				$entry['count']++;
				if ($entry['count'] >= (strpos($key, ':ip:') !== false ? $limit * 4 : $limit)) {
					$entry = ['count' => 0, 'first' => $now, 'until' => $now + $lock];
				}
				$entries[$key] = $entry;
			}
		});
	}

	public function throttleClear(array $keys)
	{
		$this->throttleUpdate(function (&$entries) use ($keys) {
			foreach ($keys as $key) {
				unset($entries[$key]);
			}
		});
	}
}
