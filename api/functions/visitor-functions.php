<?php

/**
 * Visitor statistics (Settings > System Settings > Visitors): how often the site is used, kept on this server only.
 *
 * What is stored for longer are counts per day (visits, visitors, opened tabs, the site a visitor came from, kind of
 * device, browser), never who. To count a visitor once a day, the browser's address is turned into a code with a random
 * key that exists for that day only. The next day the key and the codes are deleted, so nobody, the admin included, can
 * find out afterwards which address visited. No cookies are used, and browsers that ask not to be tracked are left out.
 */
trait VisitorFunctions
{
	// Raise when the tables change; stored as visitorStatsDbVersion once they exist
	private static $visitorDbVersion = '1';
	// The endpoint is open to everyone, so what one network, and everyone together, can add per day is limited
	private static $visitorMaxHitsPerNetwork = 5000;
	private static $visitorMaxPerNetwork = 500;
	private static $visitorMaxPerDay = 20000;
	private static $visitorMaxReferrers = 100;

	/** Whether this visitor's browser should report anything at all */
	public function visitorStatsActive()
	{
		if (!$this->hasDB() || empty($this->config['visitorStatsEnabled']) || $this->visitorOptedOut()) {
			return false;
		}
		$groupId = (int)($this->user['groupID'] ?? 999);
		if ($groupId <= 1) {
			return !empty($this->config['visitorStatsAdmins']);
		}
		return $groupId >= 999 || !empty($this->config['visitorStatsMembers']);
	}

	// "Do Not Track" and its successor Global Privacy Control
	private function visitorOptedOut()
	{
		return ($_SERVER['HTTP_DNT'] ?? '') === '1' || ($_SERVER['HTTP_SEC_GPC'] ?? '') === '1';
	}

	private function visitorTablesReady()
	{
		if (($this->config['visitorStatsDbVersion'] ?? '') === self::$visitorDbVersion) {
			return true;
		}
		foreach ([
			'visitor_stats' => 'CREATE TABLE `visitor_stats` (
				`id`	INTEGER PRIMARY KEY AUTOINCREMENT UNIQUE,
				`day`	TEXT,
				`kind`	TEXT,
				`name`	TEXT,
				`hits`	INTEGER
			);',
			'visitor_today' => 'CREATE TABLE `visitor_today` (
				`id`	INTEGER PRIMARY KEY AUTOINCREMENT UNIQUE,
				`day`	TEXT,
				`kind`	TEXT,
				`code`	TEXT,
				`network`	TEXT,
				`hits`	INTEGER
			);',
		] as $table => $create) {
			if ($this->config['driver'] == 'sqlite3') {
				$query = ["SELECT `name` FROM `sqlite_master` WHERE `type` = 'table' AND `name` = %s", $table];
			} else {
				$query = ['SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s', (string)$this->config['dbName'], $table];
			}
			if (!$this->processQueries([['function' => 'fetchSingle', 'query' => $query]])
				&& $this->processQueries([['function' => 'query', 'query' => $create]]) === false) {
				return false;
			}
		}
		$this->updateConfig(['visitorStatsDbVersion' => self::$visitorDbVersion]);
		$this->config['visitorStatsDbVersion'] = self::$visitorDbVersion;
		return true;
	}

	private function visitorToday()
	{
		return (new DateTime('now', $this->siteTimeZone()))->format('Y-m-d');
	}

	/** The key of today; making it also removes everything of the days before */
	private function visitorDayKey($day)
	{
		$query = [['function' => 'fetchSingle', 'query' => ['SELECT `code` FROM `visitor_today` WHERE `day` = ? AND `kind` = ? ORDER BY `id` ASC', $day, 'key']]];
		$key = $this->processQueries($query);
		if (!$key) {
			$this->visitorForgetDays($day);
			$this->processQueries([['function' => 'query', 'query' => ['INSERT INTO [visitor_today]', ['day' => $day, 'kind' => 'key', 'code' => bin2hex(random_bytes(32)), 'network' => '', 'hits' => 0]]]]);
			// read again: when two visitors were first at the same time, both use the first key
			$key = $this->processQueries($query);
		}
		return $key ?: null;
	}

	private function visitorForgetDays($today)
	{
		$this->processQueries([['function' => 'query', 'query' => ['DELETE FROM `visitor_today` WHERE `day` != ?', $today]]]);
		$days = (int)($this->config['visitorStatsDays'] ?? 365);
		if ($days > 0) {
			$first = (new DateTime($today))->modify('-' . $days . ' days')->format('Y-m-d');
			$this->processQueries([['function' => 'query', 'query' => ['DELETE FROM `visitor_stats` WHERE `day` < ?', $first]]]);
		}
	}

	/** Every hour from cron.php, so yesterday's key and codes also go when nobody visits or the statistics are switched off */
	public function visitorCleanup()
	{
		if ($this->hasDB() && ($this->config['visitorStatsDbVersion'] ?? '') !== '') {
			$this->visitorForgetDays($this->visitorToday());
		}
		return true;
	}

	private function visitorCount($day, $kind, $name = '')
	{
		$updated = $this->processQueries([['function' => 'fetchSingle', 'query' => ['SELECT `id` FROM `visitor_stats` WHERE `day` = ? AND `kind` = ? AND `name` = ? ORDER BY `id` ASC', $day, $kind, (string)$name]]]);
		if ($updated) {
			$this->processQueries([['function' => 'query', 'query' => ['UPDATE `visitor_stats` SET `hits` = `hits` + 1 WHERE `id` = ?', (int)$updated]]]);
		} else {
			// Two at once can both add a row; the totals are sums, so that is no problem
			$this->processQueries([['function' => 'query', 'query' => ['INSERT INTO [visitor_stats]', ['day' => $day, 'kind' => $kind, 'name' => (string)$name, 'hits' => 1]]]]);
		}
	}

	/** The part of an address that stays the same within one connection: IPv4 whole, IPv6 the first 64 bits */
	private function visitorNetwork($ip)
	{
		$packed = @inet_pton($ip);
		return $packed === false ? 'unknown' : bin2hex(strlen($packed) === 16 ? substr($packed, 0, 8) : $packed);
	}

	/**
	 * One event from a browser: a visit (with where it came from) or an opened tab. Always answers the same, so the
	 * endpoint tells nothing about who or what is counted.
	 */
	public function visitorHit($data)
	{
		if (!$this->visitorStatsActive() || !is_array($data) || !$this->visitorTablesReady()) {
			return;
		}
		$event = $data['event'] ?? '';
		if (!in_array($event, ['visit', 'tab'], true)) {
			return;
		}
		$agent = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
		if ($agent === '' || preg_match('/bot|crawl|spider|slurp|headless|preview|curl|wget|python|monitor|uptime/i', $agent)) {
			return;
		}
		if ($this->config['driver'] != 'sqlite3') {
			$this->visitorRecord($event, $data, $agent);
			return;
		}
		// SQLite lets one request write at a time: wait for the turn instead of losing the visit
		$this->processQueries([['function' => 'query', 'query' => 'PRAGMA busy_timeout = 3000']]);
		if ($this->processQueries([['function' => 'query', 'query' => 'BEGIN IMMEDIATE']]) === false) {
			return;
		}
		try {
			$this->visitorRecord($event, $data, $agent);
		} finally {
			$this->processQueries([['function' => 'query', 'query' => 'COMMIT']]);
		}
	}

	private function visitorRecord($event, $data, $agent)
	{
		$day = $this->visitorToday();
		$key = $this->visitorDayKey($day);
		if (!$key) {
			return;
		}
		$network = hash_hmac('sha256', 'network ' . $this->visitorNetwork($this->userIP()), $key);
		$code = hash_hmac('sha256', 'visitor ' . $this->userIP() . ' ' . $agent, $key);
		$used = $this->processQueries([['function' => 'fetch', 'query' => ['SELECT COUNT(*) AS `visitors`, SUM(`hits`) AS `hits` FROM `visitor_today` WHERE `day` = ? AND `kind` = ? AND `network` = ?', $day, 'visitor', $network]]]);
		if ((int)($used['hits'] ?? 0) >= self::$visitorMaxHitsPerNetwork) {
			return;
		}
		$known = $this->processQueries([['function' => 'fetchSingle', 'query' => ['SELECT `id` FROM `visitor_today` WHERE `day` = ? AND `kind` = ? AND `code` = ?', $day, 'visitor', $code]]]);
		if ($known) {
			$this->processQueries([['function' => 'query', 'query' => ['UPDATE `visitor_today` SET `hits` = `hits` + 1 WHERE `id` = ?', (int)$known]]]);
		} else {
			$total = (int)$this->processQueries([['function' => 'fetchSingle', 'query' => ['SELECT COUNT(*) FROM `visitor_today` WHERE `day` = ?', $day]]]);
			if ((int)($used['visitors'] ?? 0) >= self::$visitorMaxPerNetwork || $total > self::$visitorMaxPerDay) {
				return;
			}
			$this->processQueries([['function' => 'query', 'query' => ['INSERT INTO [visitor_today]', ['day' => $day, 'kind' => 'visitor', 'code' => $code, 'network' => $network, 'hits' => 1]]]]);
			$this->visitorCount($day, 'visitors');
			$this->visitorCount($day, 'device', $this->visitorDevice($agent));
			$this->visitorCount($day, 'browser', $this->visitorBrowser($agent));
		}
		if ($event === 'visit') {
			$this->visitorCount($day, 'visits');
			$referrer = $this->visitorReferrer($data['referrer'] ?? '');
			if ($referrer !== '') {
				$this->visitorCount($day, 'referrer', $this->visitorKnownReferrer($day, $referrer));
			}
			return;
		}
		// Only tabs this visitor really has
		$tabId = is_scalar($data['tab'] ?? null) ? (int)$data['tab'] : 0;
		foreach ($this->getUserTabsAndCategories('tabs') ?: [] as $tab) {
			if ((int)$tab['id'] === $tabId) {
				$this->visitorCount($day, 'tab', $tabId);
				return;
			}
		}
	}

	/** Only the name of the site, never the page or the search words in its address; '' for this site itself */
	private function visitorReferrer($referrer)
	{
		if (!is_string($referrer) || !preg_match('#^https?://#i', $referrer)) {
			return '';
		}
		$host = strtolower((string)parse_url(substr($referrer, 0, 2000), PHP_URL_HOST));
		$host = preg_replace('/^www\./', '', $host);
		$own = strtolower(preg_replace('/^www\./i', '', preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''))));
		if ($host === $own || strlen($host) > 100 || !preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host)) {
			return '';
		}
		return $host;
	}

	private function visitorKnownReferrer($day, $host)
	{
		$names = array_column($this->processQueries([['function' => 'fetchAll', 'query' => ['SELECT `name` FROM `visitor_stats` WHERE `day` = ? AND `kind` = ?', $day, 'referrer']]]) ?: [], 'name');
		return in_array($host, $names, true) || count($names) < self::$visitorMaxReferrers ? $host : 'other';
	}

	private function visitorDevice($agent)
	{
		if (preg_match('/ipad|tablet|kindle|silk/i', $agent) || (stripos($agent, 'android') !== false && stripos($agent, 'mobile') === false)) {
			return 'Tablet';
		}
		return preg_match('/mobi|iphone|ipod|android/i', $agent) ? 'Phone' : 'Computer';
	}

	private function visitorBrowser($agent)
	{
		// The order matters: most browsers also name Chrome and Safari
		foreach (['Edge' => '/edg(e|a|ios)?\//i', 'Opera' => '/opr\/|opera/i', 'Samsung Internet' => '/samsungbrowser/i', 'Vivaldi' => '/vivaldi/i', 'Firefox' => '/firefox|fxios/i', 'Chrome' => '/chrome|crios|chromium/i', 'Safari' => '/safari/i'] as $name => $pattern) {
			if (preg_match($pattern, $agent)) {
				return $name;
			}
		}
		return 'Other';
	}

	/* ===================== the page for admins ===================== */

	public function visitorStats($days)
	{
		$days = in_array((int)$days, [7, 30, 90, 365], true) ? (int)$days : 30;
		$today = $this->visitorToday();
		$first = (new DateTime($today))->modify('-' . ($days - 1) . ' days');
		$series = [];
		for ($index = 0, $date = clone $first; $index < $days; $index++, $date->modify('+1 day')) {
			$series[$date->format('Y-m-d')] = ['visits' => 0, 'visitors' => 0];
		}
		$lists = ['tab' => [], 'referrer' => [], 'device' => [], 'browser' => []];
		if ($this->hasDB() && ($this->config['visitorStatsDbVersion'] ?? '') !== '') {
			$this->visitorForgetDays($today);
			$rows = $this->processQueries([['function' => 'fetchAll', 'query' => ['SELECT `day`, `kind`, SUM(`hits`) AS `hits` FROM `visitor_stats` WHERE `day` >= ? AND `kind` IN (?, ?) GROUP BY `day`, `kind`', $first->format('Y-m-d'), 'visits', 'visitors']]]) ?: [];
			foreach ($rows as $row) {
				if (isset($series[$row['day']])) {
					$series[$row['day']][$row['kind']] = (int)$row['hits'];
				}
			}
			$rows = $this->processQueries([['function' => 'fetchAll', 'query' => ['SELECT `kind`, `name`, SUM(`hits`) AS `hits` FROM `visitor_stats` WHERE `day` >= ? AND `kind` NOT IN (?, ?) GROUP BY `kind`, `name` ORDER BY SUM(`hits`) DESC', $first->format('Y-m-d'), 'visits', 'visitors']]]) ?: [];
			$tabNames = [];
			foreach ($this->processQueries([['function' => 'fetchAll', 'query' => 'SELECT `id`, `name` FROM `tabs`']]) ?: [] as $tab) {
				// tab names are stored with their HTML characters escaped
				$tabNames[(string)$tab['id']] = htmlspecialchars_decode((string)$tab['name']);
			}
			foreach ($rows as $row) {
				if (isset($lists[$row['kind']])) {
					$name = $row['kind'] === 'tab' ? ($tabNames[(string)$row['name']] ?? 'Deleted tab') : (string)$row['name'];
					$lists[$row['kind']][$name] = ($lists[$row['kind']][$name] ?? 0) + (int)$row['hits'];
				}
			}
		}
		$opened = array_sum($lists['tab']);
		foreach ($lists as $kind => $list) {
			arsort($list);
			$lists[$kind] = [];
			foreach (array_slice($list, 0, 10, true) as $name => $hits) {
				$lists[$kind][] = ['name' => (string)$name, 'hits' => $hits];
			}
		}
		$perDay = [];
		foreach ($series as $day => $counts) {
			$perDay[] = ['day' => $day] + $counts;
		}
		return [
			'enabled' => !empty($this->config['visitorStatsEnabled']),
			'days' => $days,
			'visits' => array_sum(array_column($perDay, 'visits')),
			// added up per day: someone who comes back tomorrow cannot be recognised, so counts again
			'visitors' => array_sum(array_column($perDay, 'visitors')),
			'tabsOpened' => $opened,
			'perDay' => $perDay,
			'tabs' => $lists['tab'],
			'referrers' => $lists['referrer'],
			'devices' => $lists['device'],
			'browsers' => $lists['browser'],
		];
	}

	public function visitorStatsClear()
	{
		if (($this->config['visitorStatsDbVersion'] ?? '') !== '') {
			$this->processQueries([
				['function' => 'query', 'query' => 'DELETE FROM `visitor_stats`'],
				['function' => 'query', 'query' => 'DELETE FROM `visitor_today`'],
			]);
		}
		$this->audit('visitors.clear');
		$this->setAPIResponse('success', 'The visitor statistics are empty', 200);
		return true;
	}
}
