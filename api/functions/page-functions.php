<?php

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;

/**
 * Settings > Tab Editor > Pages: the site's own pages, written in Markdown and shown as Londerland tabs.
 *
 * Who may read a page is decided by its tab: a page is only given to someone who has an enabled tab with the page's
 * address (admins read them all, for the preview). The Markdown becomes HTML on the server; HTML typed in a page is
 * shown as text and links other than http, https, mailto and addresses on this site are dropped, so a page can never
 * run a script in a visitor's browser.
 */
trait PageFunctions
{
	private static $sitePageMaxLength = 200000;

	public static function sitePageUrl($slug)
	{
		return 'api/v2/pages/' . $slug . '/view';
	}

	private function sitePageTableExists()
	{
		if ($this->config['driver'] == 'sqlite3') {
			$query = ["SELECT `name` FROM `sqlite_master` WHERE `type` = 'table' AND `name` = %s", 'site_pages'];
		} else {
			$query = ['SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s', (string)$this->config['dbName'], 'site_pages'];
		}
		return (bool)$this->processQueries([['function' => 'fetchSingle', 'query' => $query]]);
	}

	private function sitePageEnsureTable()
	{
		if (!$this->sitePageTableExists()) {
			$this->processQueries([[
				'function' => 'query',
				'query' => 'CREATE TABLE `site_pages` (
					`id`	INTEGER PRIMARY KEY AUTOINCREMENT UNIQUE,
					`slug`	TEXT,
					`title`	TEXT,
					`content`	LONGTEXT,
					`created`	DATETIME,
					`updated`	DATETIME,
					`updated_by`	TEXT
				);'
			]]);
		}
	}

	private function sitePageFind($column, $value)
	{
		if (!$this->sitePageTableExists()) {
			return null;
		}
		$query = $column === 'id'
			? ['SELECT * FROM `site_pages` WHERE `id` = ?', (int)$value]
			: ['SELECT * FROM `site_pages` WHERE `slug` = ?', (string)$value];
		return $this->processQueries([['function' => 'fetch', 'query' => $query]]) ?: null;
	}

	private function sitePageDate($value)
	{
		if (is_object($value) && method_exists($value, 'format')) {
			$value = $value->format('Y-m-d H:i:s');
		}
		return $value ? str_replace(' ', 'T', (string)$value) . 'Z' : null;
	}

	private function sitePageTabs()
	{
		$byUrl = [];
		foreach ($this->processQueries([['function' => 'fetchAll', 'query' => 'SELECT `id`, `name`, `url`, `enabled`, `group_id` FROM `tabs`']]) ?: [] as $tab) {
			$byUrl[(string)$tab['url']][] = ['id' => (int)$tab['id'], 'name' => (string)$tab['name'], 'enabled' => (bool)$tab['enabled'], 'groupId' => (int)$tab['group_id']];
		}
		return $byUrl;
	}

	private function sitePageFormat($page, $tabs, $withContent = false)
	{
		$formatted = [
			'id' => (int)$page['id'],
			'slug' => (string)$page['slug'],
			'title' => (string)$page['title'],
			'url' => self::sitePageUrl($page['slug']),
			'updated' => $this->sitePageDate($page['updated']),
			'updatedBy' => (string)$page['updated_by'],
			'tabs' => $tabs[self::sitePageUrl($page['slug'])] ?? [],
		];
		if ($withContent) {
			$formatted['content'] = (string)$page['content'];
		}
		return $formatted;
	}

	/* ===================== reading ===================== */

	/**
	 * Markdown to safe HTML, see the note at the top of this file
	 */
	public function sitePageHtml($markdown)
	{
		$environment = new Environment([
			'html_input' => 'escape',
			'allow_unsafe_links' => false,
			'max_nesting_level' => 50,
			'max_delimiters_per_line' => 500,
			'external_link' => [
				// Every address written with http(s):// opens in a new browser tab; without it, it is part of this site
				'internal_hosts' => [],
				'open_in_new_window' => true,
				'nofollow' => '',
				'noopener' => 'external',
				'noreferrer' => 'external',
			],
			'table' => ['max_autocompleted_cells' => 1000],
		]);
		$environment->addExtension(new CommonMarkCoreExtension());
		$environment->addExtension(new AutolinkExtension());
		$environment->addExtension(new ExternalLinkExtension());
		$environment->addExtension(new StrikethroughExtension());
		$environment->addExtension(new TableExtension());
		return $this->sitePageCleanLinks((string)(new MarkdownConverter($environment))->convert(mb_substr((string)$markdown, 0, self::$sitePageMaxLength)));
	}

	/**
	 * A second check on top of CommonMark's own: only known kinds of addresses stay in links and pictures. CommonMark
	 * refuses a list of bad ones (javascript:, data:, ...); this refuses everything that is not on a list of good ones.
	 */
	private function sitePageCleanLinks($html)
	{
		return preg_replace_callback('/<(a|img)\b[^>]*>/i', function ($tag) {
			return preg_replace_callback('/\s(href|src)="([^"]*)"/i', function ($match) {
				$url = trim(html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
				$scheme = preg_match('/^([^\/?#]*?):/', $url, $found) ? strtolower($found[1]) : null;
				$allowed = strtolower($match[1]) === 'src' ? ['http', 'https'] : ['http', 'https', 'mailto', 'tel'];
				return $scheme === null || in_array($scheme, $allowed, true) ? $match[0] : '';
			}, $tag[0]);
		}, $html);
	}

	/**
	 * A page for whoever opens its tab. Without a tab that shows it to this visitor the page does not exist for them:
	 * the answer is the same as for an address that was never used.
	 */
	public function sitePageView($slug)
	{
		$slug = (string)$slug;
		$page = $this->hasDB() && $this->sitePageAllowed($slug) ? $this->sitePageFind('slug', $slug) : null;
		if (!$page) {
			$this->setAPIResponse('error', 'Page not found', 404);
			return false;
		}
		return '<div class="site-page"><article class="site-page-body">' . $this->sitePageHtml($page['content']) . '</article></div>';
	}

	private function sitePageAllowed($slug)
	{
		if ($this->qualifyRequest(1)) {
			return true;
		}
		foreach ($this->getUserTabsAndCategories('tabs') ?: [] as $tab) {
			if ((string)$tab['url'] === self::sitePageUrl($slug)) {
				return true;
			}
		}
		return false;
	}

	/* ===================== editing (admins, checked by the routes) ===================== */

	public function sitePageList()
	{
		if (!$this->sitePageTableExists()) {
			return [];
		}
		$tabs = $this->sitePageTabs();
		return array_map(function ($page) use ($tabs) {
			return $this->sitePageFormat($page, $tabs);
		}, $this->processQueries([['function' => 'fetchAll', 'query' => 'SELECT `id`, `slug`, `title`, `updated`, `updated_by` FROM `site_pages` ORDER BY `title` ASC']]) ?: []);
	}

	public function sitePageGet($id)
	{
		$page = $this->sitePageFind('id', $id);
		if (!$page) {
			$this->setAPIResponse('error', 'Page not found', 404);
			return false;
		}
		return $this->sitePageFormat($page, $this->sitePageTabs(), true);
	}

	private function sitePageInput($data)
	{
		$title = $data['title'] ?? '';
		$content = $data['content'] ?? '';
		// Only text: the database library runs a list (["..."]) as raw SQL instead of storing it
		if (!is_string($title) || !is_string($content)) {
			$this->setAPIResponse('error', 'Title and text have to be text', 422);
			return false;
		}
		$title = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $title));
		if ($title === '' || mb_strlen($title) > 50) {
			$this->setAPIResponse('error', 'Enter a title of at most 50 characters', 422);
			return false;
		}
		if (mb_strlen($content) > self::$sitePageMaxLength) {
			$this->setAPIResponse('error', 'The page is too long (at most ' . self::$sitePageMaxLength . ' characters)', 422);
			return false;
		}
		return ['title' => $title, 'content' => $content];
	}

	private function sitePageSlug($title)
	{
		$base = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title) ?: '')), '-');
		$base = trim(substr($base, 0, 50), '-') ?: 'page';
		$slug = $base;
		for ($number = 2; $this->sitePageFind('slug', $slug); $number++) {
			$slug = $base . '-' . $number;
		}
		return $slug;
	}

	private function sitePageGroup($value)
	{
		foreach ($this->groupSelect() as $group) {
			if ((string)$group['value'] === (string)$value) {
				return (int)$group['value'];
			}
		}
		return null;
	}

	/**
	 * Adds a page and, unless "tab" is off, the tab that shows it to the chosen group (and all higher groups)
	 */
	public function sitePageAdd($data)
	{
		$input = $this->sitePageInput($data);
		if (!$input) {
			return false;
		}
		$withTab = filter_var($data['tab'] ?? true, FILTER_VALIDATE_BOOLEAN);
		$groupId = $this->sitePageGroup(is_scalar($data['groupId'] ?? null) ? $data['groupId'] : $this->getDefaultGroupId());
		if ($withTab && $groupId === null) {
			$this->setAPIResponse('error', 'Choose the group that sees the page', 422);
			return false;
		}
		if ($withTab && $this->isTabNameTaken($this->sanitizeUserString($input['title']))) {
			$this->setAPIResponse('error', 'There is already a tab with this name. Choose another title.', 409);
			return false;
		}
		$this->sitePageEnsureTable();
		$now = gmdate('Y-m-d H:i:s');
		$slug = $this->sitePageSlug($input['title']);
		$this->processQueries([['function' => 'query', 'query' => ['INSERT INTO [site_pages]', [
			'slug' => $slug,
			'title' => $input['title'],
			'content' => $input['content'],
			'created' => $now,
			'updated' => $now,
			'updated_by' => (string)($this->user['username'] ?? ''),
		]]]]);
		$page = $this->sitePageFind('slug', $slug);
		if (!$page) {
			$this->setAPIResponse('error', 'The page could not be saved', 500);
			return false;
		}
		$this->audit('page.create', $input['title']);
		if ($withTab) {
			$this->addTab([
				'name' => $input['title'],
				'url' => self::sitePageUrl($slug),
				'image' => 'fontawesome::file-text',
				'type' => 0,
				'enabled' => 1,
				'group_id' => $groupId,
			]);
		}
		$this->setAPIResponse('success', $withTab ? 'Page and tab added. Reload Londerland to see the tab.' : 'Page added', 200);
		return $this->sitePageFormat($page, $this->sitePageTabs(), true);
	}

	public function sitePageUpdate($id, $data)
	{
		$page = $this->sitePageFind('id', $id);
		if (!$page) {
			$this->setAPIResponse('error', 'Page not found', 404);
			return false;
		}
		$input = $this->sitePageInput($data);
		if (!$input) {
			return false;
		}
		// Someone else saved the page since it was opened here: do not silently undo their work
		$known = $data['updated'] ?? null;
		if (is_string($known) && $known !== '' && $known !== $this->sitePageDate($page['updated'])) {
			$this->setAPIResponse('error', 'This page was changed by ' . ($page['updated_by'] ?: 'someone else') . ' in the meantime. Copy your text, open the page again and add your changes.', 409);
			return false;
		}
		$saved = $this->processQueries([['function' => 'query', 'query' => ['UPDATE [site_pages] SET', $input + [
			'updated' => gmdate('Y-m-d H:i:s'),
			'updated_by' => (string)($this->user['username'] ?? ''),
		], 'WHERE `id` = ?', (int)$page['id']]]]);
		if ($saved === false) {
			$this->setAPIResponse('error', 'The page could not be saved', 500);
			return false;
		}
		$this->audit('page.update', $input['title']);
		$this->setAPIResponse('success', 'Page saved', 200);
		return $this->sitePageFormat($this->sitePageFind('id', $id), $this->sitePageTabs(), true);
	}

	/** Deletes the page and the tabs that show it (they would only show an error) */
	public function sitePageDelete($id)
	{
		$page = $this->sitePageFind('id', $id);
		if (!$page) {
			$this->setAPIResponse('error', 'Page not found', 404);
			return false;
		}
		foreach ($this->sitePageTabs()[self::sitePageUrl($page['slug'])] ?? [] as $tab) {
			$this->deleteTab($tab['id']);
		}
		$this->processQueries([['function' => 'query', 'query' => ['DELETE FROM `site_pages` WHERE `id` = ?', (int)$page['id']]]]);
		$this->audit('page.delete', $page['title']);
		$this->setAPIResponse('success', 'Page deleted', 200);
		return true;
	}
}
