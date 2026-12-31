<?php
/*
 * Visitor statistics. hit is open to everyone (see publicRoutes in api/v2/index.php) and always gives the same empty
 * answer; reading and clearing the statistics is for admins and co-admins.
 */
$app->post('/visitors/hit', function ($request, $response, $args) {
	$Londerland = ($request->getAttribute('Londerland')) ?? new Londerland();
	// Only from Londerland's own page: another website cannot make its visitors count here
	$site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
	$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
	$host = parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '');
	$own = $site !== '' ? $site === 'same-origin' : $origin !== '' && strcasecmp($host, (string)($_SERVER['HTTP_HOST'] ?? '')) === 0;
	if ($own && (int)$request->getHeaderLine('Content-Length') <= 5000) {
		$Londerland->visitorHit(json_decode((string)file_get_contents('php://input', false, null, 0, 5000), true));
	}
	return $response->withStatus(204);
});
$app->get('/visitors', function ($request, $response, $args) {
	$Londerland = ($request->getAttribute('Londerland')) ?? new Londerland();
	if ($Londerland->qualifyRequest(1, true)) {
		$GLOBALS['api']['response']['data'] = $Londerland->visitorStats($request->getQueryParams()['days'] ?? 30);
	}
	$response->getBody()->write(jsonE($GLOBALS['api']));
	return $response
		->withHeader('Content-Type', 'application/json;charset=UTF-8')
		->withStatus($GLOBALS['responseCode']);
});
$app->delete('/visitors', function ($request, $response, $args) {
	$Londerland = ($request->getAttribute('Londerland')) ?? new Londerland();
	if ($Londerland->checkRoute($request) && $Londerland->qualifyRequest(1, true)) {
		$Londerland->visitorStatsClear();
	}
	$response->getBody()->write(jsonE($GLOBALS['api']));
	return $response
		->withHeader('Content-Type', 'application/json;charset=UTF-8')
		->withStatus($GLOBALS['responseCode']);
});
