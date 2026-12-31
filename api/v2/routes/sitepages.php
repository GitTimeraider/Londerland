<?php
/*
 * The site's own pages (Settings > Tab Editor > Pages). view is for everyone who has a tab with that address (checked in
 * sitePageView()); everything else is for admins and co-admins, like the Tab Editor.
 */
function sitePageRoute($app, $method, $path, $callback)
{
	$app->$method($path, function ($request, $response, $args) use ($callback) {
		$Londerland = ($request->getAttribute('Londerland')) ?? new Londerland();
		if ($Londerland->checkRoute($request) && $Londerland->qualifyRequest(1, true)) {
			$data = $request->getMethod() === 'GET' ? [] : $Londerland->apiData($request);
			$result = $callback($Londerland, is_array($data) ? $data : [], $args);
			if ($result !== false) {
				$GLOBALS['api']['response']['data'] = $result;
			}
		}
		$response->getBody()->write(jsonE($GLOBALS['api']));
		return $response
			->withHeader('Content-Type', 'application/json;charset=UTF-8')
			->withStatus($GLOBALS['responseCode']);
	});
}

$app->get('/pages/{slug}/view', function ($request, $response, $args) {
	$Londerland = ($request->getAttribute('Londerland')) ?? new Londerland();
	$html = $Londerland->sitePageView($args['slug']);
	if ($html !== false) {
		$GLOBALS['api']['response']['data'] = $html;
	}
	$response->getBody()->write(jsonE($GLOBALS['api']));
	return $response
		->withHeader('Content-Type', 'application/json;charset=UTF-8')
		->withStatus($GLOBALS['responseCode']);
});
sitePageRoute($app, 'get', '/pages', function ($Londerland) {
	return $Londerland->sitePageList();
});
sitePageRoute($app, 'post', '/pages', function ($Londerland, $data) {
	return $Londerland->sitePageAdd($data);
});
// The text as visitors will see it, without saving it
sitePageRoute($app, 'post', '/pages/preview', function ($Londerland, $data) {
	return $Londerland->sitePageHtml(is_string($data['content'] ?? null) ? $data['content'] : '');
});
sitePageRoute($app, 'get', '/pages/{id:[0-9]+}', function ($Londerland, $data, $args) {
	return $Londerland->sitePageGet($args['id']);
});
sitePageRoute($app, 'put', '/pages/{id:[0-9]+}', function ($Londerland, $data, $args) {
	return $Londerland->sitePageUpdate($args['id'], $data);
});
sitePageRoute($app, 'delete', '/pages/{id:[0-9]+}', function ($Londerland, $data, $args) {
	return $Londerland->sitePageDelete($args['id']);
});
