<?php
/**
 * Privacy mode of AI Chat: recognised secrets and identifiers are replaced by placeholders in everything that leaves
 * the server, and put back in what the AI returns.
 *
 * - Placeholders are calculated from the value and a key (server key + chat), so a value keeps its placeholder within
 *   a chat and no list of secrets has to be stored. Stored chats keep the real values.
 * - Only values seen by hide() in this request can be put back; the AI cannot know any others.
 * - Private IPv4 networks are swapped bit by bit, so addresses that share a subnet of any size still do, and the last
 *   number stays (.1 is still the gateway).
 * - Every method throws when a text cannot be processed: the caller must then not send it.
 *
 * This class knows nothing about Londerland, see tests/aichat-privacy.php.
 */
class AiChatPrivacy
{
	private const CODE = '[a-hj-km-np-z2-9]{6}';
	// names that identify nobody and would also hit ordinary words
	private const GENERIC = ['admin', 'administrator', 'root', 'user', 'users', 'guest', 'test', 'demo', 'default', 'owner', 'server', 'docker', 'plex', 'media', 'home', 'family', 'system', 'support', 'service', 'local', 'localhost', 'londerland', 'www', 'api', 'null', 'none', 'true', 'false', 'unknown'];
	// accounts that exist on many systems: the AI needs them for good advice, and they identify nobody
	private const STANDARD_LOGINS = ['postgres', 'mysql', 'mariadb', 'redis', 'mongodb', 'mongo', 'oracle', 'sa', 'www-data', 'www', 'http', 'nginx', 'apache', 'caddy', 'nobody', 'daemon', 'bin', 'sys', 'sync', 'mail', 'backup', 'ubuntu', 'debian', 'centos', 'fedora', 'alpine', 'core', 'pi', 'git', 'ftp', 'sshd', 'ssh', 'systemd', 'node', 'app', 'abc', 'ansible', 'vagrant', 'jenkins', 'ec2-user', 'azureuser', 'opc', 'operator', 'super', 'superuser', 'sysadmin', 'administrators', 'anonymous', 'public', 'shared', 'assistant', 'homeassistant', 'linuxbrew', 'runner', 'username', 'usernames', 'login', 'account', 'gebruiker', 'gebruikersnaam', 'benutzer', 'name', 'myuser', 'youruser', 'your-username', 'your_username', 'example'];
	// words that follow "username is" or "login:" in ordinary sentences and code
	private const NO_LOGIN = ['a', 'an', 'the', 'not', 'no', 'yes', 'ok', 'in', 'on', 'off', 'is', 'it', 'of', 'to', 'for', 'with', 'and', 'or', 'as', 'at', 'by', 'my', 'your', 'this', 'that', 'what', 'who', 'which', 'can', 'could', 'should', 'must', 'may', 'will', 'has', 'was', 'too', 'also', 'always', 'never', 'only', 'just', 'same', 'case', 'wrong', 'right', 'correct', 'incorrect', 'invalid', 'valid', 'required', 'optional', 'empty', 'missing', 'blank', 'taken', 'used', 'unknown', 'stored', 'hidden', 'visible', 'shown', 'known', 'set', 'unset', 'failed', 'failing', 'fails', 'success', 'successful', 'denied', 'allowed', 'broken', 'working', 'disabled', 'enabled', 'locked', 'hello', 'hi', 'hey', 'please', 'enter', 'string', 'str', 'text', 'int', 'integer', 'number', 'bool', 'boolean', 'any', 'object', 'array', 'function', 'async', 'await', 'new', 'return', 'self', 'char', 'varchar', 'nullable', 'undefined', 'nil', 'een', 'de', 'het', 'niet', 'geen', 'ja', 'nee', 'en', 'of', 'van', 'voor', 'met', 'op', 'mijn', 'jouw', 'dit', 'dat', 'wat', 'wie', 'kan', 'moet', 'mag', 'wordt', 'ook', 'altijd', 'nooit', 'fout', 'goed', 'juist', 'onjuist', 'leeg', 'verplicht', 'onbekend', 'bezet', 'verkeerd', 'mislukt', 'nicht', 'ein', 'eine', 'der', 'die', 'das', 'falsch', 'richtig'];
	private const LOGIN_NAME = 'user[ _\-]?name|login[ _\-]?name|gebruikersnaam|inlognaam|benutzername|account[ _\-]?name';
	private const LOGIN = '[\p{L}\p{N}_][\p{L}\p{N}_.\-]{0,62}[\p{L}\p{N}_]';
	// what a password-like setting is called, with anything in front of it (DATAPASS, but not compass or bypass);
	// "tokens" and "max_tokens" are not among them
	private const KEYWORD = '(?:passw(?:or)?d|passwort|kennwort|wachtwoord|contrase(?:ñ|n)a|passphrase|(?<!com|by|tres|sur|over|under|im)pass|pw|(?<![a-z])ww|pincode|pwd|secret[_-]?key(?:[_-]base)?|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|preshared[_-]?key|encryption[_-]?key|auth[_-]?key|signing[_-]?key|master[_-]?key|credentials?)\d*';
	// keys that are recognised by their own form, wherever they are
	private const SECRET_FORMS = [
		'-----BEGIN [A-Z0-9 ]{0,40}PRIVATE KEY(?: BLOCK)?-----(?:(?!-----).)*+(?:-----END [A-Z0-9 ]{0,40}PRIVATE KEY(?: BLOCK)?-----)?',
		'gh[pousr]_[A-Za-z0-9]{30,}+',
		'github_pat_[A-Za-z0-9_]{30,}+',
		'gl(?:pat|dt|rt|cbt)-[A-Za-z0-9_\-]{20,}+',
		'(?:sk|pk|rk)[-_](?:live|test|ant|proj|or|svcacct)?[A-Za-z0-9_\-]{20,}+',
		'(?:AKIA|ASIA)[0-9A-Z]{16}(?![0-9A-Z])',
		'AIza[A-Za-z0-9_\-]{35}',
		'ya29\.[A-Za-z0-9_\-]{20,}+',
		'xox[a-z]-[A-Za-z0-9\-]{10,}+',
		'eyJ[A-Za-z0-9_\-]{8,}+\.eyJ[A-Za-z0-9_\-]{8,}+(?:\.[A-Za-z0-9_\-]*+)?',
		'(?:hf|npm|glsa|dckr_pat|tvly|jina|pypi|hvs|hvb|tskey|dop_v1|shpat|SG)[_.\-][A-Za-z0-9_.\-]{20,}+',
		'AGE-SECRET-KEY-1[A-Z0-9]{50,}+',
		'\d{8,10}:AA[A-Za-z0-9_\-]{32,}+',
	];
	// parts of an address on which the host name is somebody else's (free dynamic DNS and the like)
	private const SHARED_DOMAINS = ['duckdns.org', 'ddns.net', 'dynu.net', 'no-ip.org', 'no-ip.com', 'hopto.org', 'zapto.org', 'synology.me', 'myds.me', 'quickconnect.to', 'myqnapcloud.com', 'ts.net', 'eu.org', 'freeddns.org', 'mooo.com', 'dedyn.io', 'myfritz.net', 'trycloudflare.com', 'pages.dev', 'workers.dev', 'github.io'];

	private $key;
	private $names = []; // lower case name => category
	private $never = [];
	private $logins = []; // user names found where a login stands (lower case) => true
	private $secrets = []; // values to replace wherever they are => true
	private $ownIps = []; // public addresses of the user: packed => true
	private $ownSites = []; // first 48 bits of the user's public IPv6 addresses => true
	private $namePattern = null;

	private $real = []; // placeholder => real value, as seen in this request
	private $fake = []; // category + real value => placeholder
	private $nets = []; // private IPv4 networks seen: [fake network as number, prefix length]
	private $sites = []; // IPv6: fake site (hex) => real site
	private $devices = []; // IPv6: fake interface id (hex) => real one
	private $slots = [];
	private $buffers = [];

	/**
	 * $known: ['user' => [...], 'domain' => [...], 'host' => [...], 'secret' => [...], 'ip' => [...]]
	 * $always / $never: words that are always / never replaced
	 */
	public function __construct($key, $known = [], $always = [], $never = [])
	{
		$this->key = (string)$key;
		foreach ($never as $word) {
			$this->never[$this->lower(trim($word))] = true;
		}
		foreach ($known as $category => $values) {
			foreach ($values as $value) {
				$value = trim((string)$value);
				// user names of up to three letters are only hidden where they are used as a login (hideLogins)
				if ($category === 'secret') {
					if (strlen($value) >= 8 && $this->looksSecret($value)) {
						$this->secrets[$value] = true;
					}
				} elseif ($category === 'ip') {
					$this->addOwnIp($value);
				} elseif (mb_strlen($value) >= ($category === 'user' ? 4 : 3) && !in_array($this->lower($value), self::GENERIC, true)) {
					$this->names[$this->lower($value)] = $category;
				}
			}
		}
		foreach ($always as $word) {
			$word = trim((string)$word);
			if (mb_strlen($word) >= 2) {
				$isDomain = preg_match('/^(?:[a-z0-9-]+\.)+[a-z]{2,}$/i', $word);
				$this->names[$this->lower($word)] = $isDomain ? 'domain' : 'name';
			}
		}
	}

	/** Splits a list the user typed: one per line or separated by commas */
	public static function words($text)
	{
		return array_values(array_unique(array_filter(array_map('trim', preg_split('/[\r\n,;]+/', (string)$text)), 'strlen')));
	}

	/**
	 * The domain somebody owns, from the address they use: "sonarr.example.co.uk" => "example.co.uk". Null for
	 * addresses and names without a domain.
	 */
	public static function ownDomain($host)
	{
		$host = strtolower(trim(preg_replace('/:\d+$/', '', (string)$host), '. '));
		if (!preg_match('/^(?:[a-z0-9-]+\.)+[a-z][a-z0-9-]+$/', $host)) {
			return null;
		}
		foreach (self::SHARED_DOMAINS as $shared) {
			if ($host === $shared) {
				return null;
			}
			if (substr($host, -strlen($shared) - 1) === '.' . $shared) {
				$own = explode('.', substr($host, 0, -strlen($shared) - 1));
				return end($own) . '.' . $shared;
			}
		}
		$labels = explode('.', $host);
		$count = count($labels);
		$take = $count > 2 && strlen($labels[$count - 1]) === 2 && preg_match('/^(?:com?|net|org|gov|edu|ac|or|ne)$/', $labels[$count - 2]) ? 3 : 2;
		return implode('.', array_slice($labels, -$take));
	}

	/* ===================== hiding ===================== */

	/**
	 * Looks for secrets first, without replacing anything. A password found next to its name ("DB_PASSWORD=...") is
	 * then also replaced where it stands alone, in any of the texts that follow. User names are found the same way, but
	 * are replaced outside a login only in what the AI wrote. $byAi: the AI wrote this text.
	 */
	public function learn($text, $byAi = false)
	{
		$before = [$this->slots, $this->real, $this->fake];
		$text = $this->hideSecrets($this->clean($text));
		if (!$byAi) {
			$this->hideLogins($text);
		}
		[$this->slots, $this->real, $this->fake] = $before;
	}

	public function hide($text, $byAi = false)
	{
		$text = (string)$text;
		if ($text === '') {
			return '';
		}
		return implode('', array_map(function ($part) {
			return is_array($part) ? $part['fake'] : $part;
		}, $this->segments($text, $byAi)));
	}

	/** For texts the AI wrote: a user name in them was put back by reveal(), so it is hidden wherever it stands */
	public function hideByAi($text)
	{
		return $this->hide($text, true);
	}

	/** The text as a list of strings and replaced parts: ['fake' => ..., 'real' => ...] */
	public function segments($text, $byAi = false)
	{
		$this->slots = [];
		$text = $this->hideSecrets($this->clean($text));
		if (!$byAi) {
			$text = $this->hideLogins($text);
		}
		$text = $this->hidePatterns($text);
		$text = $this->hideNames($text);
		if ($byAi && $this->logins) {
			$text = $this->replace($this->wordPattern(array_map('strval', array_keys($this->logins))), function ($m) {
				return $this->name($m[0]);
			}, $text);
		}
		$parts = [];
		foreach ($this->check(preg_split('/\x02(.)(.)\x03/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE)) as $index => $piece) {
			if ($index % 3 === 0) {
				if ($piece !== '') {
					$parts[] = $piece;
				}
			} elseif ($index % 3 === 1) {
				$high = mb_ord($piece, 'UTF-8') - 0xE000;
			} else {
				$parts[] = $this->slots[$high * 4096 + mb_ord($piece, 'UTF-8') - 0xE000];
			}
		}
		$this->slots = [];
		return $parts;
	}

	/** Texts inside a value of any depth (tool arguments) */
	public function map($value, $method)
	{
		if (is_array($value)) {
			foreach ($value as $key => $item) {
				$value[$key] = $this->map($item, $method);
			}
			return $value;
		}
		return is_string($value) ? $this->$method($value) : $value;
	}

	/** How many different values are hidden in these texts and the AI's answer */
	public function countIn($texts, $answer = '')
	{
		$found = [];
		foreach (array_merge($texts, [$answer]) as $index => $text) {
			foreach ($this->segments($text, $index === count($texts)) as $part) {
				if (is_array($part)) {
					$found[$part['fake']] = true;
				}
			}
		}
		return count($found);
	}

	/** How many different values were replaced so far */
	public function count()
	{
		return count($this->fake);
	}

	private function clean($text)
	{
		$text = (string)$text;
		if (!mb_check_encoding($text, 'UTF-8')) {
			$text = mb_scrub($text, 'UTF-8');
		}
		return str_replace(["\x02", "\x03"], '', $text);
	}

	private function check($result)
	{
		if ($result === null || $result === false) {
			throw new RuntimeException('Privacy mode could not process this text (' . preg_last_error_msg() . ')');
		}
		return $result;
	}

	private function replace($pattern, $callback, $text)
	{
		return $this->check(preg_replace_callback($pattern, $callback, $text));
	}

	private function lower($text)
	{
		return mb_strtolower((string)$text, 'UTF-8');
	}

	// A replaced part is held as a short marker until the end, so no other rule can match inside it
	private function slot($fake, $real)
	{
		$index = count($this->slots);
		if ($index >= 6000 * 4096) {
			throw new RuntimeException('Privacy mode: too many values to hide');
		}
		$this->slots[] = ['fake' => $fake, 'real' => $real];
		return "\x02" . mb_chr(0xE000 + intdiv($index, 4096), 'UTF-8') . mb_chr(0xE000 + $index % 4096, 'UTF-8') . "\x03";
	}

	private function isNever($value)
	{
		return isset($this->never[$this->lower($value)]);
	}

	private function code($kind, $value, $attempt = 0)
	{
		// no 0/o and 1/l/i
		$alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
		$hash = hash_hmac('sha256', $kind . "\0" . $value . "\0" . $attempt, $this->key, true);
		$code = '';
		for ($i = 0; $i < 6; $i++) {
			$code .= $alphabet[unpack('n', $hash, $i * 2)[1] % 31];
		}
		return $code;
	}

	private function placeholder($kind, $value, $make)
	{
		$id = $kind . "\0" . $value;
		if (!isset($this->fake[$id])) {
			$attempt = 0;
			do {
				$fake = $make($this->code($kind, $value, $attempt), $attempt);
				if (++$attempt > 2000) {
					throw new RuntimeException('Privacy mode: no free placeholder');
				}
			} while (isset($this->real[$fake]) || $this->lower($fake) === $this->lower($value));
			$this->fake[$id] = $fake;
			$this->real[$fake] = $value;
		}
		return $this->slot($this->fake[$id], $value);
	}

	private function secret($value)
	{
		if ($this->isNever($value)) {
			return $value;
		}
		// from here on it is also hidden where it stands alone, such as in the AI's own answer; also without the "!" that
		// may only have ended the sentence
		foreach ([$value, rtrim($value, '.,!?;:')] as $form) {
			if (strlen($form) >= 5 && !in_array(strtolower($form), self::GENERIC, true)) {
				$this->secrets[$form] = true;
			}
		}
		return $this->placeholder('secret', $value, function ($code) {
			return 'SECRET_' . $code;
		});
	}

	private function looksSecret($value)
	{
		$letter = preg_match('/[a-z]/i', $value);
		return strlen($value) >= 6 && (($letter && preg_match('/\d/', $value)) || ($letter && preg_match('/[!@#$%^&*+=?~]/', $value)) || (strlen($value) >= 20 && !preg_match('/\s/', $value)));
	}

	// Not a password but a reference to one, a type or an empty value
	private function notSecret($value)
	{
		return strpos($value, "\x02") !== false
			|| strlen($value) < 3
			|| preg_match('/^(?:\$|%\w+%$|<|\{|\[|\(|!secret\b|!env|!vault|\*+$|x+$|\.+$|-+$)/i', $value)
			|| preg_match('/^[a-z_][\w]*(?:\(|\[|->|::|\??\.[a-z_]+(?:[.(\[]|$))/i', $value)
			|| preg_match('#^(?:\./|/(?:run|etc|var|home|mnt|config|data|opt|usr|root|app)/)#', $value)
			|| preg_match('/^(?:string|str|text|int|integer|number|bool|boolean|any|object|array|null|nil|none|undefined|true|false|yes|no|on|off|optional|required|nullable|varchar|char|password|passwd|token|secret|function|async|await|new|return|this|self|SECRET_' . self::CODE . ')\b(?:[,;?]|\|.*)?$/i', $value)
			|| preg_match('/^SECRET_' . self::CODE . '/', $value);
	}

	private function hideSecrets($text)
	{
		// "login: jan / password", "account jan:password"; the name itself is for hideLogins
		$text = $this->replace('/((?<![\p{L}\p{N}])(?:log[ \-]?in|inlog(?:gegevens)?|account|creds|credentials?|user(?:[ _\-]?name)?|gebruiker(?:snaam)?)[ \t]{0,3}(?:is[ \t]|[:=])?[ \t]{0,3})(' . self::LOGIN . ')([ \t]{0,3}[\/:|][ \t]{0,3})([^\s"\'`<>|\/\x02][^\s"\'`<>|\x02]{3,}+)/iu', function ($m) {
			$value = rtrim($m[4], '.,?;:)');
			$address = $m[3] === '/' && strpos($m[2], '.') !== false; // github.com/project1
			if ($address || ctype_digit($m[2]) || !$this->looksSecret($value) || $this->notSecret($value)) {
				return $m[0];
			}
			if (!$this->isLogin($m[2])) {
				return $m[1] . $m[2] . $m[3] . $this->secret($value) . substr($m[4], strlen($value));
			}
			return $m[1] . $this->login($m[2]) . $m[3] . $this->secret($value) . substr($m[4], strlen($value));
		}, $text);
		$text = $this->replace('/(?<![A-Za-z0-9])(?:' . implode('|', self::SECRET_FORMS) . ')/s', function ($m) {
			return $this->secret($m[0]);
		}, $text);
		// user:password@host in an address, also with a password that holds an @
		$text = $this->replace('#(://[^\s/:@"\'<>\x02]{0,200}+:)([^\s/"\'<>\x02]{1,300})@(?=[\w\[.-])#', function ($m) {
			return $this->notSecret($m[2]) && strlen($m[2]) >= 3 ? $m[0] : $m[1] . $this->secret($m[2]) . '@';
		}, $text);
		$text = $this->replace('/\b((?:Bearer|Basic)\s+)([A-Za-z0-9._~+\/=\-]{12,}+)/i', function ($m) {
			return $this->looksSecret($m[2]) ? $m[1] . $this->secret($m[2]) : $m[0];
		}, $text);
		$text = $this->replace('#(discord(?:app)?\.com/api/webhooks/\d+/|hooks\.slack\.com/services/)([\w/\-]{20,}+)#i', function ($m) {
			return $m[1] . $this->secret($m[2]);
		}, $text);
		// <ApiKey>...</ApiKey>
		$text = $this->replace('/(<[\w:.\-]{0,60}?' . self::KEYWORD . '>)([^<>\x02]{3,}+)(?=<\/)/iu', function ($m) {
			return $this->notSecret(trim($m[2])) ? $m[0] : $m[1] . $this->secret($m[2]);
		}, $text);
		// a quoted value: "password": "...", 'apiKey' => '...', password="...", and \"password\": \"...\"
		foreach (['\\\\"' => '((?:[^"\\\\\n\x02]){3,}+)(?=\\\\")', '"' => '((?:[^"\\\\\n\x02]|\\\\.){3,}+)(?=")', "'" => '((?:[^\'\\\\\n\x02]|\\\\.){3,}+)(?=\')', '`' => '([^`\n\x02]{3,}+)(?=`)'] as $quote => $value) {
			$text = $this->replace('/(' . self::KEYWORD . '[\\\\"\'\]]{0,4}[ \t]{0,20}(?:=>|:=|=|:)[ \t]{0,20}' . $quote . ')' . $value . '/iu', function ($m) {
				return $this->notSecret($m[2]) ? $m[0] : $m[1] . $this->secret($m[2]);
			}, $text);
		}
		// a line of a settings file: NAME=value, name: value, - NAME=value. The value runs to the next space
		$text = $this->replace('/^([ \t]*(?:[-#;][ \t]*|export[ \t]+|set[ \t]+|ENV[ \t]+|ARG[ \t]+)?["\']?[\w.\-]{0,100}?' . self::KEYWORD . '["\']?[ \t]*(=>|=|:)[ \t]*)(?![=:"\'`])([^\s\x02]{3,}+)(?=([^\n]*))/imu', function ($m) {
			$value = rtrim($m[3], '"\'`,;');
			$rest = trim($m[4]);
			$plain = $m[2] === ':' && !$this->looksSecret($value) && $rest !== '' && $rest[0] !== '#';
			return $plain || $this->notSecret($value) || $this->isCount($m[1], $value) ? $m[0] : $m[1] . $this->secret($value) . substr($m[3], strlen($value));
		}, $text);
		// anywhere else: ?token=..., password=... in a sentence or connection string
		$text = $this->replace('/(' . self::KEYWORD . '["\'\]]{0,2}[ \t]{0,4}(=>|:=|=|:)[ \t]{0,4})(?![=:"\'`\/])([^\s"\'`<>,;&|)\]}\x02]{3,}+)/iu', function ($m) {
			$value = rtrim($m[3], '.?');
			// "PW=word" and "PW:word"; with a space after it, "password: word" can be an ordinary sentence
			$certain = $this->looksSecret($value) || in_array(substr($m[1], -1), ['=', ':'], true);
			return !$certain || $this->notSecret($value) || $this->isCount($m[1], $value) ? $m[0] : $m[1] . $this->secret($value) . substr($m[3], strlen($value));
		}, $text);
		// --password value, -u name:password
		$text = $this->replace('/(--[\w\-]{0,40}?' . self::KEYWORD . '[ \t]+["\']?)([^\s"\'\-\x02][^\s"\'\x02]{2,}+)/iu', function ($m) {
			return $this->notSecret($m[2]) ? $m[0] : $m[1] . $this->secret($m[2]);
		}, $text);
		$text = $this->replace('/(\s(?:-u|--user)[ \t]+["\']?[\w.@\-]{1,100}+:)([^\s"\'\x02]{3,300}+)/', function ($m) {
			return $this->notSecret($m[2]) || preg_match('/^\d{1,6}$/', $m[2]) ? $m[0] : $m[1] . $this->secret($m[2]);
		}, $text);
		// "my password is hunter2"
		$text = $this->replace('/(' . self::KEYWORD . '[ \t]+(?:is|was|ist|war|to|naar)[ \t:]+["\'`]?)([^\s"\'`\x02]{4,300}+)/iu', function ($m) {
			$value = rtrim($m[2], '.,?;:)');
			return !$this->looksSecret($value) || $this->notSecret($value) ? $m[0] : $m[1] . $this->secret($value) . substr($m[2], strlen($value));
		}, $text);
		// the saved keys of Londerland, and secrets found above, wherever they stand alone
		$secrets = array_map('strval', array_keys($this->secrets));
		usort($secrets, function ($a, $b) {
			return strlen($b) - strlen($a);
		});
		foreach ($secrets as $secret) {
			if (strpos($text, $secret) !== false) {
				$text = $this->replace('/(?<![A-Za-z0-9])' . preg_quote($secret, '/') . '(?![A-Za-z0-9])/', function ($m) {
					return $this->secret($m[0]);
				}, $text);
			}
		}
		return $text;
	}

	private function isLogin($value)
	{
		$lower = $this->lower($value);
		return !preg_match('/^[\d.\-_]+$/', $value)
			&& !in_array($lower, self::GENERIC, true)
			&& !in_array($lower, self::STANDARD_LOGINS, true)
			&& !in_array($lower, self::NO_LOGIN, true)
			&& !$this->isNever($value)
			&& !preg_match('/^(?:config|settings|options|process|os|env|this|self|req|request|res|response|session|user|users|account|props|data|params|args|auth|form|event|row|item|obj|input)\./i', $value)
			&& !preg_match('/^(?:SECRET|user|name|host|mail)[_\-]' . self::CODE . '$/i', $value);
	}

	private function login($value)
	{
		$this->logins[$this->lower($value)] = true;
		return $this->name($value, 'user');
	}

	/**
	 * User names, only where they are used as a login: after a word such as "username", and in places that always hold
	 * one (ssh jan@..., /home/jan, C:\Users\jan, https://jan:...@). "jan 2026" stays as it is.
	 */
	private function hideLogins($text)
	{
		$name = self::LOGIN;
		$word = '(?:' . self::LOGIN_NAME . '|user|usr|login|gebruiker|benutzer)\d{0,3}';
		$swap = function ($m) {
			return $this->isLogin($m[2]) ? $m[1] . $this->login($m[2]) : $m[0];
		};
		$end = '(?![\p{L}\p{N}_])';
		foreach ([
			// https://jan:password@host, https://jan@host
			'#(://)(' . $name . ')(?=(?::[^\s/@]*+)?@)#u',
			// ssh jan@host, also with options or a file in between
			'/((?<![\w\-])(?:ssh|scp|sftp|rsync|mosh|sshfs|ssh-copy-id)[ \t](?:[^\n]{0,200}?[ \t"\'])??)(' . $name . ')(?=@[\w\[\x02])/u',
			// a terminal prompt (jan@nas:~$) and the log of the SSH server
			'/((?:^|\n)[ \t]*\[?)(' . $name . ')(?=@[\w.\-]{1,100}+[: ][~\/])/u',
			'/((?:password|publickey|user) for (?:invalid user )?|session (?:opened|closed) for user |[Ii]nvalid user )(' . $name . ')(?=(?:\(uid=\d+\))?(?: from| by|[ \t]*(?:[\r\n]|$)))/u',
			'#((?<![\w./])/(?:home|Users)/)(' . $name . ')' . $end . '#u',
			'/([A-Za-z]:\\\\{1,2}Users\\\\{1,2})(' . $name . ')' . $end . '/iu',
			'/((?<![\w\-])(?:sudo|mysql\w*|mariadb[\w\-]*|psql|pg_\w+|curl|smbclient)[ \t](?:[^\n]{0,200}?[ \t])??-[uU][ \t]{0,3}["\']?)(' . $name . ')' . $end . '/u',
			'/((?<![\w\-])chown[ \t]+(?:-\w+[ \t]+)*)(' . $name . ')' . $end . '/u',
			'/(--(?:' . $word . ')(?:[ \t]+|=)["\']?)(' . $name . ')' . $end . '/iu',
			// <Username>jan</Username>
			'/(<[\w:.\-]{0,60}?' . $word . '>)([^<>\x02]{2,64})(?=<\/)/iu',
			// "username": "jan", user='jan'
			'/(' . $word . '[\\\\"\'\]]{0,4}[ \t]{0,20}(?:=>|:=|=|:)[ \t]{0,20}\\\\?["\'`])([\p{L}\p{N}_][^"\'`\\\\\n\x02$<>{}()]{1,63})(?=\\\\?["\'`])/iu',
			// user=jan, login:jan
			'/(' . $word . '["\'\]]{0,2}[ \t]{0,4}(?:=>|=|:)(?<![=!<>:]=))(' . $name . ')(?![\p{L}\p{N}_@(\[]|:\/\/|->)/iu',
			// username: jan, username is jan, my login is jan
			'/((?<![\p{L}\p{N}])(?:' . self::LOGIN_NAME . ')[ \t]*(?:[:=][ \t]+|[ \t](?:is|was|=|ist|war)[ \t:]+)["\'`]?)(' . $name . ')(?![\p{L}\p{N}_@(\[]|:\/\/|->)/iu',
			'/((?<![\p{L}\p{N}])(?:my|mijn|mein|the|de|het)[ \t]+(?:user|login|gebruiker|benutzer|account)[ \t]+(?:is|was|ist|war)[ \t:]+["\'`]?)(' . $name . ')(?=["\'`]?[ \t]*(?:[.,!?;\n]|$|(?:and|en|und|with|met|mit)[ \t]))/iu',
			// "login: jan" at the end of a line, or with something hidden behind it
			'/(' . $word . '["\']?[ \t]{0,20}(?:=>|=|:)[ \t]+)(' . $name . ')(?=[ \t]*(?:[\r\n]|$|#|[,;|&\/]|(?:and|en|und|with|met|mit|pass\w*|pw|wachtwoord)\b|\x02))/iu',
		] as $pattern) {
			$text = $this->replace($pattern, $swap, $text);
		}
		return $text;
	}

	// "token: 4096" is an amount
	private function isCount($name, $value)
	{
		return preg_match('/token\W*$/i', $name) && preg_match('/^[\d.,]+$/', $value);
	}

	private function hidePatterns($text)
	{
		$text = $this->replace('/(?<![A-Za-z0-9._%+\-])[A-Za-z0-9._%+\-]{1,64}+@(?:[A-Za-z0-9\-]{1,63}+\.)+[A-Za-z]{2,24}(?![A-Za-z0-9\-])/', function ($m) {
			// git@github.com and example addresses belong to nobody
			if ($this->isNever($m[0]) || preg_match('/^(?:git|noreply|no-reply)@|@(?:[\w\-]+\.)*example\.(?:com|net|org)$/i', $m[0])) {
				return $m[0];
			}
			return $this->placeholder('mail', $m[0], function ($code) {
				return 'mail-' . $code . '@example.net';
			});
		}, $text);
		$text = $this->replace('/(?<![A-Za-z0-9])[A-Z]{2}\d{2}(?: ?[A-Z0-9]{4}){2,7}(?: ?[A-Z0-9]{1,3})?(?![A-Za-z0-9])/', function ($m) {
			return !$this->isNever($m[0]) && $this->isIban($m[0]) ? $this->placeholder('iban', $m[0], function ($code) {
				return 'IBAN_' . $code;
			}) : $m[0];
		}, $text);
		$text = $this->replace('/(?<![\w.\-])(?:3[47]\d{2}[ \-]?\d{6}[ \-]?\d{5}|(?:4\d|5[1-5]|2[2-7]|6[05])\d{2}(?:[ \-]?\d{4}){3})(?![\w\-]|\.\d)/', function ($m) {
			return !$this->isNever($m[0]) && $this->isCard($m[0]) ? $this->placeholder('card', $m[0], function ($code) {
				return 'CARD_' . $code;
			}) : $m[0];
		}, $text);
		$text = $this->replace('/(?<![0-9A-Fa-f:.\-])[0-9A-Fa-f]{2}([:\-])(?:[0-9A-Fa-f]{2}\1){4}[0-9A-Fa-f]{2}(?![0-9A-Fa-f:\-])/', function ($m) {
			if ($this->isNever($m[0]) || preg_match('/^(?:00[:\-]){5}00$|^(?:ff[:\-]){5}ff$/i', $m[0])) {
				return $m[0];
			}
			// the first half names the manufacturer, which helps the answer
			return $this->placeholder('mac', $m[0], function ($code, $attempt) use ($m) {
				$hash = bin2hex(substr(hash_hmac('sha256', "mac\0" . strtolower(strtr($m[0], '-', ':')) . $attempt, $this->key, true), 0, 3));
				$hash = preg_match('/[A-F]/', $m[0]) ? strtoupper($hash) : $hash;
				return substr($m[0], 0, 9) . implode($m[1], str_split($hash, 2));
			});
		}, $text);
		$text = $this->replace(self::IP6, function ($m) {
			return $this->hideIp6($m[1], isset($m[2]) ? (int)$m[2] : null) . (isset($m[2]) ? '/' . $m[2] : '');
		}, $text);
		return $this->replace(self::IP4, function ($m) {
			return $this->hideIp4($m);
		}, $text);
	}

	private function hideNames($text)
	{
		if ($this->namePattern === null) {
			$names = array_filter(array_map('strval', array_keys($this->names)), function ($name) {
				return !$this->isNever($name);
			});
			$this->namePattern = [];
			usort($names, function ($a, $b) {
				return strlen($b) - strlen($a);
			});
			// in parts, so a long list stays within what one pattern may hold
			foreach (array_chunk($names, 500) as $chunk) {
				$this->namePattern[] = $this->wordPattern($chunk);
			}
		}
		foreach ($this->namePattern as $pattern) {
			$text = $this->replace($pattern, function ($m) {
				return $this->name($m[0]);
			}, $text);
		}
		return $text;
	}

	private function wordPattern($words)
	{
		usort($words, function ($a, $b) {
			return strlen($b) - strlen($a);
		});
		return '/(?<![\p{L}\p{N}])(?:' . implode('|', array_map(function ($word) {
			return preg_quote($word, '/');
		}, $words)) . ')(?![\p{L}\p{N}])/iu';
	}

	private function name($text, $category = 'user')
	{
		$category = $this->names[$this->lower($text)] ?? $category;
		return $this->placeholder($category, $text, function ($code, $attempt) use ($category, $text) {
			// "John", "john" and "JOHN" are the same person
			$code = $this->code($category, $this->lower($text), $attempt);
			$fake = $category === 'domain' ? 'domain-' . $code . '.example' : $category . '-' . $code;
			if ($text === mb_strtoupper($text) && $text !== $this->lower($text)) {
				return strtoupper($fake);
			}
			return $text === $this->lower($text) ? $fake : ucfirst($fake);
		});
	}

	private function isIban($value)
	{
		$value = str_replace(' ', '', $value);
		if (strlen($value) < 15 || strlen($value) > 34) {
			return false;
		}
		$rest = 0;
		foreach (str_split(substr($value, 4) . substr($value, 0, 4)) as $char) {
			$digit = ctype_digit($char) ? (int)$char : ord($char) - 55;
			$rest = ($rest * ($digit > 9 ? 100 : 10) + $digit) % 97;
		}
		return $rest === 1;
	}

	private function isCard($value)
	{
		$sum = 0;
		foreach (str_split(strrev(preg_replace('/\D/', '', $value))) as $index => $digit) {
			$digit = (int)$digit * ($index % 2 ? 2 : 1);
			$sum += $digit > 9 ? $digit - 9 : $digit;
		}
		return $sum % 10 === 0;
	}

	/* ===================== addresses ===================== */

	// the last number may be left open: 192.168.1.x, 192.168.1.*
	private const IP4 = '/(?<![\d.])(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3}|[xX*])(?:\/(\d{1,2})(?!\d))?(?![\dA-Za-z]|\.\d)/';
	private const IP6 = '/(?<![0-9A-Za-z:.])([0-9A-Fa-f]{0,4}(?::[0-9A-Fa-f]{0,4}){2,7})(?:\/(\d{1,3})(?!\d))?(?![0-9A-Za-z:]|\.\d)/';

	/** Private range of an address: [first address as number, length of the fixed part], or null for a public one */
	private function range4($number)
	{
		foreach ([[0x0A000000, 8], [0xAC100000, 12], [0xC0A80000, 16], [0x64400000, 10]] as [$start, $fixed]) {
			if ($number >> (32 - $fixed) === $start >> (32 - $fixed)) {
				return [$start, $fixed];
			}
		}
		return null;
	}

	/**
	 * Swaps the network part of a private address (up to /24). Whether a bit is flipped depends only on the real bits
	 * before it, so two addresses share exactly as many leading bits after as before. The first free bit is always
	 * flipped, so no network keeps its own number.
	 */
	private function swap4($number, $fixed, $back)
	{
		$out = $number;
		for ($bit = $fixed; $bit < 24; $bit++) {
			$before = ($back ? $out : $number) >> (32 - $bit);
			$flip = $bit === $fixed ? 1 : ord(hash_hmac('sha256', "net\0" . $bit . "\0" . $before, $this->key, true)[0]) & 1;
			$out ^= $flip << (31 - $bit);
		}
		return $out;
	}

	private function parse4($m)
	{
		$open = !ctype_digit($m[4]);
		if ($m[1] > 255 || $m[2] > 255 || $m[3] > 255 || (!$open && $m[4] > 255) || (isset($m[5]) && $m[5] > 32)) {
			return null;
		}
		return [((int)$m[1] << 24) + ((int)$m[2] << 16) + ((int)$m[3] << 8) + ($open ? 0 : (int)$m[4]), $open ? $m[4] : null];
	}

	private function swapText4($number, $open, $prefix, $fixed, $back)
	{
		$swapped = $this->swap4($number, $fixed, $back);
		// 192.168.20.0/22: the address of a network stays the address of a network
		if ($prefix !== null && $prefix < 24 && ($number & ((1 << (32 - $prefix)) - 1)) === 0) {
			$swapped = ($swapped >> (32 - $prefix)) << (32 - $prefix);
		}
		$text = long2ip($swapped);
		return [$swapped, $open === null ? $text : preg_replace('/\d+$/', '', $text) . $open];
	}

	private function hideIp4($m)
	{
		$parsed = $this->parse4($m);
		$tail = isset($m[5]) ? '/' . $m[5] : '';
		$text = substr($m[0], 0, strlen($m[0]) - strlen($tail));
		if (!$parsed || $this->isNever($text) || $this->isNever($m[0])) {
			return $m[0];
		}
		[$number, $open] = $parsed;
		$prefix = isset($m[5]) ? (int)$m[5] : null;
		$range = $this->range4($number);
		if (!$range) {
			if ($open !== null || !isset($this->ownIps[inet_pton(long2ip($number))])) {
				return $m[0];
			}
			// addresses reserved for examples
			return $this->placeholder('ip', $text, function ($code, $attempt) use ($text) {
				$pick = (hexdec(substr(hash_hmac('sha256', "ip\0" . $text, $this->key), 0, 8)) + $attempt) % 762;
				return ['203.0.113.', '198.51.100.', '192.0.2.'][intdiv($pick, 254)] . ($pick % 254 + 1);
			}) . $tail;
		}
		if ($prefix !== null && $prefix <= $range[1]) {
			return $m[0]; // 10.0.0.0/8: the whole private range
		}
		[$swapped, $fake] = $this->swapText4($number, $open, $prefix, $range[1], false);
		$length = min(24, $prefix ?? 24);
		$this->nets[$swapped >> (32 - $length)][$length] = true;
		$this->fake["ip\0" . $text] = $fake;
		return $this->slot($fake, $text) . $tail;
	}

	private function revealIp4($m)
	{
		$tail = isset($m[5]) ? '/' . $m[5] : '';
		$text = substr($m[0], 0, strlen($m[0]) - strlen($tail));
		if (isset($this->real[$text])) {
			return $this->real[$text] . $tail;
		}
		$parsed = $this->parse4($m);
		$range = $parsed ? $this->range4($parsed[0]) : null;
		if (!$range) {
			return $m[0];
		}
		$prefix = isset($m[5]) ? (int)$m[5] : null;
		// only networks the AI was shown (and parts of them): 192.168.1.1 as its own example stays as it is
		for ($length = $range[1] + 1; $length <= 24; $length++) {
			if (isset($this->nets[$parsed[0] >> (32 - $length)][$length]) && ($prefix === null || $prefix >= $length)) {
				return $this->swapText4($parsed[0], $parsed[1], $prefix, $range[1], true)[1] . $tail;
			}
		}
		return $m[0];
	}

	private function addOwnIp($ip)
	{
		$packed = @inet_pton($ip);
		if ($packed === false) {
			return;
		}
		if (strlen($packed) === 4) {
			$this->ownIps[$packed] = true;
		} elseif ((ord($packed[0]) & 0xE0) === 0x20) {
			$this->ownSites[substr($packed, 0, 6)] = true;
		}
	}

	private function hideIp6($text, $prefix)
	{
		$packed = @inet_pton($text);
		if ($packed === false || $this->isNever($text)) {
			return $text;
		}
		$local = (ord($packed[0]) & 0xFE) === 0xFC;
		$link = ord($packed[0]) === 0xFE && (ord($packed[1]) & 0xC0) === 0x80;
		$site = substr($packed, 0, 6);
		if (!$local && !$link && !isset($this->ownSites[$site])) {
			return $text;
		}
		if ($prefix !== null && $prefix < 48 && !$link) {
			return $text; // fd00::/8, the provider's block
		}
		$device = substr($packed, 8);
		$fakeSite = $site;
		if (!$link) {
			for ($attempt = 0; $attempt === 0 || (isset($this->sites[$fakeSite]) && $this->sites[$fakeSite] !== $site); $attempt++) {
				$hash = hash_hmac('sha256', "site\0" . $site . $attempt, $this->key, true);
				$fakeSite = $local ? "\xFD" . substr($hash, 0, 5) : "\x20\x01\x0D\xB8" . substr($hash, 0, 2);
			}
			$this->sites[$fakeSite] = $site;
		}
		// ::1, ::53 are given by hand; longer ones can hold the MAC address
		$fakeDevice = $device;
		if (strncmp($device, "\0\0\0\0\0\0", 6) !== 0) {
			$fakeDevice = substr(hash_hmac('sha256', "device\0" . $device, $this->key, true), 0, 8);
			$this->devices[$fakeDevice] = $device;
		}
		$fake = inet_ntop($fakeSite . substr($packed, 6, 2) . $fakeDevice);
		if ($fake === inet_ntop($packed)) {
			return $text; // fe80::1
		}
		$this->fake["ip\0" . $text] = $fake;
		$this->real[$fake] = $text;
		return $this->slot($fake, $text);
	}

	private function revealIp6($text)
	{
		$packed = @inet_pton($text);
		if ($packed === false) {
			return $text;
		}
		$canonical = inet_ntop($packed);
		if (isset($this->real[$canonical])) {
			return $this->real[$canonical];
		}
		$site = $this->sites[substr($packed, 0, 6)] ?? substr($packed, 0, 6);
		$device = $this->devices[substr($packed, 8)] ?? substr($packed, 8);
		$real = $site . substr($packed, 6, 2) . $device;
		return $real === $packed ? $text : inet_ntop($real);
	}

	/* ===================== putting back ===================== */

	public function reveal($text)
	{
		return $this->putBack($text, null);
	}

	private function putBack($text, $with)
	{
		$text = (string)$text;
		if ($text === '' || !$this->fake) {
			return $text;
		}
		$text = $this->clean($text);
		// Markdown may have written SECRET\_abc123
		$tokens = '/(?:(?:SECRET|IBAN|CARD)\\\\?_' . self::CODE . '|mail-' . self::CODE . '@example\.net|domain-' . self::CODE . '\.example|(?:user|name|host)-' . self::CODE . ')/i';
		$text = $this->replace($tokens, function ($m) use ($with) {
			$fake = str_replace('\\', '', $m[0]);
			$real = $this->real[$fake] ?? null;
			if ($real === null) {
				// written with other capitals than it was given
				foreach ($this->real as $known => $value) {
					if (strcasecmp((string)$known, $fake) === 0) {
						$real = $value;
						break;
					}
				}
			}
			return $real === null ? $m[0] : ($with ?? $this->slot($real, $real));
		}, $text);
		$text = $this->replace('/(?<![0-9A-Fa-f:.\-])[0-9A-Fa-f]{2}([:\-])(?:[0-9A-Fa-f]{2}\1){4}[0-9A-Fa-f]{2}(?![0-9A-Fa-f:\-])/', function ($m) use ($with) {
			foreach ([$m[0], strtolower($m[0]), strtoupper($m[0])] as $form) {
				foreach ([':', '-'] as $separator) {
					$real = $this->real[strtr($form, ':-', $separator . $separator)] ?? null;
					if ($real !== null) {
						return $with ?? strtr($real, ':-', $m[1] . $m[1]);
					}
				}
			}
			return $m[0];
		}, $text);
		$text = $this->replace(self::IP6, function ($m) use ($with) {
			$real = $this->revealIp6($m[1]);
			return $with !== null && $real !== $m[1] ? $with : $real . (isset($m[2]) ? '/' . $m[2] : '');
		}, $text);
		$text = $this->replace(self::IP4, function ($m) use ($with) {
			$real = $this->revealIp4($m);
			return $with !== null && $real !== $m[0] ? $with : $real;
		}, $text);
		$text = $this->replace('/\x02(.)(.)\x03/u', function ($m) {
			return $this->slots[(mb_ord($m[1], 'UTF-8') - 0xE000) * 4096 + mb_ord($m[2], 'UTF-8') - 0xE000]['real'];
		}, $text);
		$this->slots = [];
		return $text;
	}

	/** Takes the placeholders out: a search engine finds nothing with them */
	public function scrub($text)
	{
		return trim(preg_replace('/\s+/', ' ', $this->putBack($text, ' ')));
	}

	/**
	 * The address the AI wants to open. A web page the AI read can ask it to open "evil.example/?key=<placeholder>",
	 * so real values are only put back when the user typed this very address, or in the host name when the whole host
	 * is a known address or lies in a known domain. Everything else keeps its placeholders.
	 */
	public function revealUrl($url, $userTexts = [])
	{
		$full = $this->reveal($url);
		if ($full === $url) {
			return $url;
		}
		foreach ($userTexts as $text) {
			$at = 0;
			while (($at = strpos((string)$text, $full, $at)) !== false) {
				$at += strlen($full);
				// the whole address, not the start of a longer one
				if (preg_match('/^(?:$|[\s"\'<>)\]]|[.,;:!?](?:\s|$))/', substr((string)$text, $at, 2))) {
					return $full;
				}
			}
		}
		if (!preg_match('#^((?:https?://)?)(\[[0-9a-f:]+\]|[a-z0-9.\-]+)((?::\d+)?(?:[/?\#].*)?)$#is', $url, $m)) {
			return $url;
		}
		$host = $m[2];
		if ($host[0] === '[') {
			$host = '[' . $this->revealIp6(substr($host, 1, -1)) . ']';
		} elseif (preg_match('/^\d+\.\d+\.\d+\.\d+$/', $host) && preg_match(self::IP4, $host, $ip)) {
			$host = $this->revealIp4($ip);
		} elseif (preg_match('/^((?:[a-z0-9\-]+\.)*)(domain-' . self::CODE . '\.example)$/i', $host, $parts)) {
			$host = $parts[1] . $this->reveal($parts[2]);
		} elseif (preg_match('/^host-' . self::CODE . '$/i', $host)) {
			$host = $this->reveal($host);
		}
		return $m[1] . $host . $m[3];
	}

	/**
	 * A piece of an answer that is still being written: returns what can be shown already. The end is held back while
	 * it could be the start of a placeholder; flush() gives the rest.
	 */
	public function push($channel, $piece)
	{
		$text = ($this->buffers[$channel] ?? '') . $piece;
		$hold = strlen($text) - strlen(rtrim($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-.:@/\\*'));
		// a very long run without a space (base64) is no placeholder
		$hold = $hold > 4096 ? 200 : $hold;
		$ready = substr($text, 0, strlen($text) - $hold);
		$this->buffers[$channel] = substr($text, strlen($text) - $hold);
		return $this->reveal($ready);
	}

	public function flush($channel)
	{
		$rest = $this->buffers[$channel] ?? '';
		unset($this->buffers[$channel]);
		return $this->reveal($rest);
	}
}
