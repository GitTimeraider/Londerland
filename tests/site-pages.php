<?php
/*
 * Tests of the site's own pages: nothing in a page's Markdown may become a script or a dangerous link.
 * After `composer install --working-dir=api`, in a terminal in the repository folder:
 *   php tests/site-pages.php
 */
error_reporting(E_ALL & ~E_DEPRECATED);
require __DIR__ . '/../api/vendor/autoload.php';
require __DIR__ . '/../api/functions/page-functions.php';
$pages = new class {
	use PageFunctions;
};
$failed = 0;
$check = function ($name, $ok, $html) use (&$failed) {
	if (!$ok) {
		$failed++;
		echo 'FAILED: ' . $name . "\n        " . $html . "\n";
	}
};
$bad = [
	'<script>alert(1)</script>', '<img src=x onerror=alert(1)>', "text <svg/onload=alert(1)>", '<iframe src="https://example.com"></iframe>',
	'[a](javascript:alert(1))', '[a](JaVaScRiPt:alert(1))', '[a](&#106;avascript:alert(1))', "[a](<java\tscript:alert(1)>)", '[a](\x01javascript:alert(1))',
	'[a](vbscript:x)', '[a](data:text/html,<script>alert(1)</script>)', '[a](blob:https://x/y)', '[a](file:///etc/passwd)', '<javascript:alert(1)>',
	'![a](javascript:x)', '![a](data:image/svg+xml;base64,PHN2Zz4=)', "[a]: javascript:alert(1)\n\n[a]", '[a](https://x "\" onclick=\"alert(1)")', '![" onerror="alert(1)](x.png)',
];
foreach ($bad as $markdown) {
	$html = $pages->sitePageHtml($markdown);
	$document = new DOMDocument();
	@$document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');
	$ok = true;
	foreach ($document->getElementsByTagName('*') as $element) {
		$ok = $ok && !in_array($element->nodeName, ['script', 'svg', 'iframe', 'object', 'embed', 'style', 'form', 'base'], true);
		foreach ($element->attributes as $attribute) {
			$ok = $ok && stripos($attribute->name, 'on') !== 0;
			if (in_array($attribute->name, ['href', 'src'], true)) {
				$url = preg_replace('/[\x00-\x20]+/', '', $attribute->value);
				$ok = $ok && (!preg_match('/^[^\/?#]*:/', $url) || preg_match('/^(https?|mailto|tel):/i', $url));
			}
		}
	}
	$check($markdown, $ok, $html);
}
$good = [
	'**bold**' => '<strong>bold</strong>', '[a](https://example.com)' => 'href="https://example.com"', '[a](#About-us)' => 'href="#About-us"',
	'[a](mailto:a@example.com)' => 'href="mailto:a@example.com"', '![a](data/userTabs/a.png)' => 'src="data/userTabs/a.png"', "| a |\n| --- |\n| b |" => '<td>b</td>',
];
foreach ($good as $markdown => $expected) {
	$html = $pages->sitePageHtml($markdown);
	$check($markdown, strpos($html, $expected) !== false, $html);
}
echo count($bad) + count($good) - $failed . ' passed, ' . $failed . " failed\n";
exit($failed ? 1 : 0);
