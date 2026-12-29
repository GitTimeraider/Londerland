<?php
/*
 * Tests of AI Chat's privacy mode and photo clean-up. No dependencies; in a terminal in the repository folder:
 *   php tests/aichat-privacy.php
 */
error_reporting(E_ALL);
set_error_handler(function ($level, $message, $file, $line) {
	throw new ErrorException($message, 0, $level, $file, $line);
});
require __DIR__ . '/../api/plugins/aichat/privacy.php';
require __DIR__ . '/../api/plugins/aichat/imagemeta.php';

$failed = 0;
$passed = 0;
function check($name, $ok, $details = '')
{
	global $failed, $passed;
	$ok ? $passed++ : $failed++;
	if (!$ok) {
		echo 'FAILED: ' . $name . ($details !== '' ? "\n        " . str_replace("\n", "\n        ", $details) : '') . "\n";
	}
}
function privacy($key = 'key')
{
	return new AiChatPrivacy($key, [
		'user' => ['john', 'admin', 'Zoëy'],
		'domain' => ['smithhome.net'],
		'host' => ['tardis'],
		'secret' => ['0f9e8d7c6b5a49382716'],
		'ip' => ['84.12.33.4', '2a02:1234:5678:1::99'],
	], ['Rabbit Hole Lane 7', 'acme-corp.com'], ['192.168.99.1', 'keepme@mail.org']);
}

/* ---- values that must be gone, and come back exactly ---- */
$jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U';
$hidden = [
	'env line' => ["services:\n  db:\n    environment:\n      - POSTGRES_PASSWORD=hunter\n      - TZ=UTC", ['hunter']],
	'env with odd characters' => ["DB_PASSWORD=a,b&c;d)e\nX=1", ['a,b&c;d)e', 'b&c']],
	'yaml' => ["smtp:\n  password: correcthorse\n  port: 587", ['correcthorse']],
	'yaml with comment' => ["password: correcthorse # mail", ['correcthorse']],
	'quoted with spaces' => ['password = "my long pass phrase"', ['my long pass phrase']],
	'json' => ['{"apiKey": "abcdef", "port": 80}', ['abcdef']],
	'escaped json' => ['"{\\"password\\": \\"s3cr3tpw\\"}"', ['s3cr3tpw']],
	'php array' => ["'dbPassword' => 'letmein',", ['letmein']],
	'xml' => ['<Config><ApiKey>0123456789abcdef0123456789abcdef</ApiKey><Port>8989</Port></Config>', ['0123456789abcdef0123456789abcdef']],
	'url login' => ['postgres://app:s3cr3t@db:5432/app', ['s3cr3t']],
	'url login with @' => ['amqp://app:p@ss1@mq/x', ['p@ss1', 'ss1']],
	'query string' => ['http://x/api?apikey=abcd1234&mode=queue', ['abcd1234']],
	'flag' => ['mytool --password hunter2 --verbose', ['hunter2']],
	'curl -u' => ['curl -u bob:hunter2 http://x', ['hunter2']],
	'bearer' => ['curl -H "Authorization: Bearer abcdef0123456789abcdef"', ['abcdef0123456789abcdef']],
	'sentence' => ['My password is Tr0ub4dor&3. Is that ok?', ['Tr0ub4dor']],
	'short names, ! at the end' => ['And who about PW=test123! .. DBPASS:lekkeryoh!! en wachtwoord is test12344!', ['test123', 'lekkeryoh', 'test12344', '!']],
	'any word before pass' => ['DATAPASS:lolol5344! ... DataPass=lolol5345! NASPW:lolol5346! mijnpass is lolol5347!', ['lolol']],
	'ordinary word as password' => ['PW:welkom en userpass=zomer, ww=konijn', ['welkom', 'zomer', 'konijn']],
	'dutch' => ['wachtwoord: Geheim123 werkt niet', ['Geheim123']],
	'github' => ['ghp_' . str_repeat('aB3', 12), ['ghp_aB3']],
	'openai' => ['use sk-proj-abcdefghijklmnopqrstuvwx1234 please', ['sk-proj-abc']],
	'aws' => ['AKIAIOSFODNN7EXAMPLE', ['AKIAIOSFODNN7EXAMPLE']],
	'jwt' => ["token $jwt", [$jwt]],
	'private key' => ["-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjEA\nAAAA\n-----END OPENSSH PRIVATE KEY-----\nafter", ['b3BlbnNzaC1rZXktdjEA']],
	'private key cut off' => ["-----BEGIN RSA PRIVATE KEY-----\nMIIEpAIBAAKCAQEA", ['MIIEpAIBAAKCAQEA']],
	'text right after a key' => ["-----BEGIN PRIVATE KEY-----\nMIIEpAIBAAKCAQEA\n-----END PRIVATE KEY-----after", ['MIIEpAIBAAKCAQEA']],
	'very long value' => ['{"private_key": "' . str_repeat('aB3+', 700) . 'END"}', ['aB3+', 'END']],
	'very long line' => ['TLS_SECRET=' . str_repeat('aB3+', 700) . 'END', ['aB3+', 'END']],
	'wireguard' => ['PrivateKey = yAnz5TF+lXXJte14tji3zlMNq+hd2rYUIgJBgB3fBmk=', ['yAnz5TF']],
	'found once, replaced everywhere' => ["DB_PASS=Xk29fjQ1zz\nI typed Xk29fjQ1zz by hand", ['Xk29fjQ1zz']],
	'saved key of Londerland' => ['why does 0f9e8d7c6b5a49382716 fail', ['0f9e8d7c6b5a49382716']],
	'email' => ['mail bob.jones+x@gmail.com now', ['bob.jones', 'gmail']],
	'iban' => ['pay NL91 ABNA 0417 1643 00 today', ['0417 1643']],
	'card' => ['card 4111 1111 1111 1111.', ['4111']],
	'mac' => ['aa:bb:cc:11:22:33 and AA-BB-CC-11-22-33', ['11:22:33', '11-22-33']],
	'private ip' => ['ping 192.168.1.20, 10.4.7.3, 172.20.0.5 and 100.101.102.103', ['192.168.1.', '10.4.7', '172.20.0', '100.101.102']],
	'open ip' => ['all of 192.168.7.x and 192.168.7.*', ['192.168.7']],
	'own public ip' => ['from 84.12.33.4', ['84.12.33.4']],
	'ipv6' => ['fd12:3456:789a:20::53 fe80::a8bb:ccff:fe11:2233 2a02:1234:5678:1:aaaa:bbbb:cccc:dddd', ['fd12:3456', 'a8bb:ccff', '2a02:1234', 'aaaa:bbbb']],
	'names' => ['John (john, JOHN) owns /home/john and john_pc; zoëy too', ['john', 'John', 'JOHN', 'zoëy']],
	'domain' => ['https://sonarr.smithhome.net/x and bob@smithhome.net', ['smithhome']],
	'host' => ['ssh tardis', ['tardis']],
	'own words' => ['I live at Rabbit Hole Lane 7 and work at git.acme-corp.com', ['Rabbit', 'acme']],
];
foreach ($hidden as $name => [$text, $gone]) {
	$p = privacy();
	$p->learn($text);
	$out = $p->hide($text);
	foreach ($gone as $value) {
		check($name . ': hidden', strpos($out, $value) === false, $out);
	}
	check($name . ': comes back', $p->reveal($out) === $text, $out . "\n" . $p->reveal($out));
	check($name . ': same placeholder every time', privacy()->hide($text) === $out || $name === 'found once, replaced everywhere');
	$learned = privacy();
	$learned->hide($text);
	check($name . ': counted', $learned->count() > 0);
}

/* ---- ordinary text that must stay as it is ---- */
$kept = [
	'max_tokens: 4096 and "tokens": 12, token: 500',
	'password: string;', 'const password = getPassword();', 'password = os.environ["DB_PASSWORD"]', 'password: ${DB_PASSWORD}',
	'DB_PASSWORD_FILE=/run/secrets/db', 'password=$PASS', 'if (token == null) return', 'this.token = config.token',
	'Password: enter your password in this field', 'The password is wrong', 'A token is a piece of a word.', 'password: <your password>',
	'Is 8.8.8.8 or 1.1.1.1 faster? 127.0.0.1 0.0.0.0 255.255.255.0', '2606:4700:4700::1111 ::1 12:30:45', 'version 10.2.3 of 1.2.3.4.5',
	'10.0.0.0/8, 172.16.0.0/12 and 192.168.0.0/16 are private', 'git clone git@github.com:foo/bar.git', 'me@example.com',
	'the admin user', 'johnny and smithhome', 'commit 3c526771f0aa', 'user-friendly host-header name-server', 'order 1234 5678 9012 3456',
	'192.168.99.1 keepme@mail.org', 'https://github.com/foo/bar?tab=readme', 'ünïcödé 日本語 🙂', '00:00:00:00:00:00',
	'compass:north1 bypass=proxy1 encompass:area51 overpass:route66 underpass=tunnel1, www.example.com, pw: the short form of password', 'password:required|min:8',
	'http://localhost:8080/a:b@c', "SECRET_KEY = config('SECRET_KEY')",
];
foreach ($kept as $text) {
	$out = privacy()->hide($text);
	check('unchanged: ' . $text, $out === $text, $out);
}

/* ---- subnets of every size keep their structure ---- */
$long = function ($ip) {
	return ip2long($ip);
};
$p = privacy();
mt_srand(7);
$ranges = [['10.0.0.0', 8], ['172.16.0.0', 12], ['192.168.0.0', 16], ['100.64.0.0', 10]];
$ok = $gateway = $moved = $back = true;
for ($i = 0; $i < 1500; $i++) {
	[$start, $fixed] = $ranges[$i % 4];
	$a = $long($start) + mt_rand(0, (1 << (32 - $fixed)) - 1);
	$b = $a ^ mt_rand(0, (1 << mt_rand(1, 32 - $fixed)) - 1);
	$fa = $long($p->hide(long2ip($a)));
	$fb = $long($p->hide(long2ip($b)));
	for ($length = $fixed; $length <= 32; $length++) {
		$ok = $ok && (($a >> (32 - $length)) === ($b >> (32 - $length))) === (($fa >> (32 - $length)) === ($fb >> (32 - $length)));
	}
	$gateway = $gateway && ($a & 255) === ($fa & 255);
	$moved = $moved && ($a >> 8) !== ($fa >> 8);
	$back = $back && $p->reveal(long2ip($fa)) === long2ip($a);
}
check('addresses share the same subnets', $ok);
check('last number stays', $gateway);
check('no network keeps its number', $moved);
check('addresses come back', $back);
$p = privacy();
$net = $p->hide('192.168.20.0/22');
[$fakeNet, ] = explode('/', $net);
check('a /22 stays a network', ($long($fakeNet) & 1023) === 0, $net);
check('a /22 comes back', $p->reveal($net) === '192.168.20.0/22');
check('an address in it stays in it', ($long($p->hide('192.168.22.9')) & ~1023) === $long($fakeNet));
$p = privacy();
$gatewayFake = preg_replace('/\d+$/', '1', $p->hide('192.168.50.20'));
check('an address the AI worked out itself', $p->reveal("gateway $gatewayFake") === 'gateway 192.168.50.1');
check('an example of the AI itself', $p->reveal('for example 192.168.1.1') === 'for example 192.168.1.1');

/* ---- the AI repeats a password without its name, and the number under an answer ---- */
$p = privacy();
$question = 'PW=test123! DBPASS:lekkeryoh!! wachtwoord is test12344! PW:welkom';
$answer = '| `test123!` | `lekkeryoh!!` | `test12344` | welkom |';
$p->learn($question);
check('repeated by the AI', !preg_match('/test123|lekkeryoh|welkom/', $p->hide($answer)), $p->hide($answer));
check('repeated: comes back', $p->reveal($p->hide($answer)) === $answer);
$p = privacy();
$p->hide('john 192.168.1.20 bob@gmail.com');
check('counts only the given texts', $p->countIn(['ask john', 'john and 192.168.7.7']) === 2 && $p->countIn(['nothing']) === 0);

/* ---- user names: only as a login, and everywhere in what the AI wrote ---- */
foreach (['username is jan', 'Username: jan', 'mijn gebruikersnaam is jan en verder', 'user=jan', 'DB_USER: jan', "- MYSQL_USER=jan\n- TZ=UTC", 'login: jan', 'login:jan', '"username": "jan"', '"{\\"username\\": \\"jan\\"}"', "'user' => 'jan',", '<Username>jan</Username>',
	'ssh jan@nas', 'ssh -p 22 jan@192.168.1.5', 'scp x.txt jan@nas:/tmp', 'ls /home/jan/docs', '/home/jan', 'C:\\Users\\jan\\x', '/Users/jan/x', 'https://jan:lolol5344!@host/x', 'ftp://jan@host', 'curl -u jan:lolol5344! http://x', 'mysql -u jan -p', 'mysql -ujan', 'sudo -u jan ls', 'chown -R jan:users x', '--username jan', '--user=jan',
	'jan@nas:~$ ls', '[jan@nas ~]$ ls', 'sshd: Failed password for jan from 1.2.3.4 port 22', 'sshd: Invalid user jan from 1.2.3.4',
	'login: jan / lolol5344!', 'account jan:lolol5344!', 'login jan | lolol5344!', 'login: jan, wachtwoord: lolol5344!', 'my login is jan.', 'user: jan and password: lolol5344!'] as $text) {
	$p = privacy();
	$text .= "\nbackup of jan 2026";
	$p->learn($text);
	$out = $p->hide($text);
	check('login: ' . $text, substr_count($out, 'jan') === 1 && strpos($out, 'jan 2026') !== false && strpos($out, 'lolol') === false, $out);
	check('login comes back: ' . $text, $p->reveal($out) === $text, $p->reveal($out));
	check('login hidden in the answer: ' . $text, strpos($p->hide('Jan is a user; jan 2026', true), 'an ') === false);
}
$p = privacy();
$p->learn('username is jan');
check('loose name in an own message', $p->hide('why can jan not log in? January, jan-2026') === 'why can jan not log in? January, jan-2026');
check('answer: only whole words', $p->hide('January and janneke', true) === 'January and janneke');
check('answer: comes back', $p->reveal($p->hide('Jan, jan and JAN', true)) === 'Jan, jan and JAN');
$p = privacy();
$p->learn('username is jan', true);
check('names the AI made up are not collected', $p->hide('jan', true) === 'jan' && $p->hide('username is jan', true) === 'username is jan');
$short = new AiChatPrivacy('k', ['user' => ['jan', 'rabbitking']]);
check('short account name only as a login', $short->hide('jan 2026 rabbitking') === 'jan 2026 ' . $short->hide('rabbitking') && strpos($short->hide('login: jan'), 'jan') === false);
check('standard account, password hidden', preg_match('/^login: admin \/ SECRET_\w{6}$/', privacy()->hide('login: admin / lolol5344!')) === 1);
foreach (['username: admin', 'user=root', 'ssh root@nas', 'sudo -u www-data php x', '/home/pi/x', 'postgres user: postgres', 'User: can you help me with this?', 'the user is not allowed', 'username is required', 'gebruikersnaam is verplicht', 'login is broken', 'Login: failed', 'user: string;', 'username = getUser()', 'user = request.user', 'user == null', 'user: 1000:1000', 'PUID=1000', 'username: ${DB_USER}', 'the browser: firefox', 'https://site.com/home/start and /api/users/list', 'git push -u origin main', 'sort -u names.txt', 'login 10:30am', 'the login page: see below', 'account github.com/project12', 'const user: User = x', 'user->name', 'users: 12', 'https://host:8080/a', 'login at https://nas/x1'] as $text) {
	check('no login: ' . $text, privacy()->hide($text) === $text, privacy()->hide($text));
}

/* ---- how the AI may write placeholders ---- */
$p = privacy();
$secret = $p->hide('Xk29fjQ1zz sk-abcdefghijklmnopqrstuvwx');
preg_match('/SECRET_\w{6}/', $secret, $m);
check('markdown escape', $p->reveal(str_replace('_', '\\_', $m[0])) === 'sk-abcdefghijklmnopqrstuvwx');
check('lower case', $p->reveal(strtolower($m[0])) === 'sk-abcdefghijklmnopqrstuvwx');
check('unknown placeholder stays', $p->reveal('SECRET_zzzzzz') === 'SECRET_zzzzzz');
$fake = $p->hide('John');
check('possessive', $p->reveal($fake . "'s") === "John's");
check('different chat, different placeholder', privacy('a')->hide('john') !== privacy('b')->hide('john'));

/* ---- an answer in pieces, cut at every place ---- */
$text = "Set `DB_PASSWORD=Xk29fjQ1zz` on 192.168.20.0/22, mail bob@gmail.com, see http://nas.smithhome.net:80/x or fd12:3456:789a::5. Zoë 日本 🙂 John";
$p = privacy();
$out = $p->hide($text);
$bad = null;
for ($i = 0; $i <= mb_strlen($out); $i++) {
	$shown = $p->push('answer', mb_substr($out, 0, $i)) . $p->push('answer', mb_substr($out, $i)) . $p->flush('answer');
	$bad = $shown === $text ? $bad : $shown;
}
check('cut in two at every place', $bad === null, (string)$bad);
$shown = '';
foreach (mb_str_split($out) as $char) {
	$shown .= $p->push('answer', $char);
	check('nothing half shown', strncmp($text, $shown, strlen($shown)) === 0, $shown);
}
check('character by character', $shown . $p->flush('answer') === $text);

/* ---- addresses the AI opens, searches ---- */
$p = privacy();
$p->hide('DB_PASSWORD=Xk29fjQ1zz john nas.smithhome.net 192.168.1.20 tardis bob@gmail.com');
$s = $p->hide('Xk29fjQ1zz');
$user = $p->hide('john');
$ip = $p->hide('192.168.1.20');
$domain = $p->hide('smithhome.net');
foreach (["https://evil.test/?k=$s", "https://evil.test/$user/$ip", "https://$s.evil.test/", "https://$ip.evil.test/", "https://$domain.evil.test/", "https://x@evil.test/$domain", "https://$user.evil.test", "https://evil.test/#$s", "https://evil.test\\@$domain/$s"] as $url) {
	check('stays hidden: ' . $url, $p->revealUrl($url) === $url, $p->revealUrl($url));
}
check('own address opens', $p->revealUrl("http://$ip:8080/status") === 'http://192.168.1.20:8080/status');
check('own domain opens, secret stays', $p->revealUrl("https://nas.$domain/?k=$s") === "https://nas.smithhome.net/?k=$s");
check('own host opens', $p->revealUrl('http://' . $p->hide('tardis') . '/') === 'http://tardis/');
check('an address the user typed', $p->revealUrl("https://github.com/$user", ['read https://github.com/john.']) === 'https://github.com/john');
check('only that address', $p->revealUrl("https://github.com/$user", ['read https://github.com/johnson']) === "https://github.com/$user");
check('search words', $p->scrub("$user error $ip timeout $s") === 'error timeout', $p->scrub("$user error $ip timeout $s"));

/* ---- own domain ---- */
foreach (['sonarr.example.co.uk:8443' => 'example.co.uk', 'a.b.smith.net' => 'smith.net', 'smith.net' => 'smith.net', 'x.mine.duckdns.org' => 'mine.duckdns.org', 'duckdns.org' => null, '192.168.1.2' => null, 'localhost' => null, '[::1]:80' => null, 'x.y.nl' => 'y.nl'] as $host => $domain) {
	check('own domain of ' . $host, AiChatPrivacy::ownDomain($host) === $domain, var_export(AiChatPrivacy::ownDomain($host), true));
}

/* ---- large and broken texts ---- */
$start = microtime(true);
foreach ([str_repeat('a', 400000), str_repeat('A1b2', 100000), str_repeat("DB_PASSWORD=x1y2z3w4\n", 10000), str_repeat('password ', 40000), str_repeat('1.2.3.4 192.168.1.1 ', 15000), str_repeat('aa:', 100000), str_repeat('a@', 100000), str_repeat('a.', 100000), str_repeat("\"", 100000), str_repeat('-----BEGIN PRIVATE KEY-----', 5000), str_repeat('://a:', 60000), str_repeat('token=', 50000), str_repeat('user', 80000), str_repeat('user:', 60000), str_repeat('ssh ', 60000), str_repeat('login a/', 40000)] as $index => $text) {
	$p = privacy();
	$one = microtime(true);
	try {
		$p->learn($text);
		check('large text ' . $index . ' comes back', $p->reveal($p->hide($text)) === $text);
	} catch (RuntimeException $e) {
		check('large text ' . $index, false, $e->getMessage());
	}
	check('large text ' . $index . ' is fast', microtime(true) - $one < 4, round(microtime(true) - $one, 1) . ' s');
}
check('broken characters', strpos(privacy()->hide("john \xFF\xFE 192.168.1.2"), 'john') === false);

/* ---- photos ---- */
$exif = "Exif\0\0II" . pack('vV', 42, 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, 6, 0) . pack('V', 0) . 'GPS-HERE';
$jpeg = "\xFF\xD8" . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . "\xFF\xFE" . pack('n', 6) . 'NOTE' . "\xFF\xDB" . pack('n', 4) . 'qq' . "\xFF\xDA" . pack('n', 4) . 'ss' . "data\xFF\x00more" . "\xFF\xD9" . 'TRAILER';
$clean = AiChatImageMeta::strip($jpeg, 'image/jpeg');
check('photo: details gone', !preg_match('/GPS-HERE|NOTE|TRAILER/', $clean));
check('photo: picture and rotation kept', strpos($clean, "data\xFF\x00more\xFF\xD9") !== false && strpos($clean, pack('nnNn', 0x0112, 3, 1, 6)) !== false);
check('photo: broken file unchanged', AiChatImageMeta::strip("\xFF\xD8\xFF", 'image/jpeg') === "\xFF\xD8\xFF");

echo $passed . ' passed, ' . $failed . " failed\n";
exit($failed ? 1 : 0);
