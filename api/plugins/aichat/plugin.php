<?php
// PLUGIN INFORMATION
$GLOBALS['plugins']['AI Chat'] = array( // Plugin Name
	'name' => 'AI Chat', // Plugin Name
	'author' => 'Londerland', // Who wrote the plugin
	'category' => 'Utilities', // One to Two Word Description
	'link' => '', // Link to plugin info
	'license' => 'personal,business', // License Type use , for multiple
	'idPrefix' => 'AICHAT', // html element id prefix
	'configPrefix' => 'AICHAT', // config file prefix for array items without the hyphen
	'dbPrefix' => 'AICHAT', // db prefix
	'version' => '1.0.0', // SemVer of plugin
	'image' => 'api/plugins/aichat/logo.png', // 1:1 non transparent image for plugin
	'settings' => true, // does plugin need a settings modal?
	'bind' => true, // use default bind to make settings page - true or false
	'api' => 'api/v2/plugins/aichat/settings', // api route for settings page
	'homepage' => false // Is plugin for use on homepage? true or false
);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'imagemeta.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'privacy.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'mcp.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'voice.php';

/**
 * Chat with any OpenAI-compatible (/v1/chat/completions) server for logged in users.
 * The browser only talks to these routes; the API key never leaves the server.
 */
class AiChat extends Londerland
{
	use AiChatMcp;
	use AiChatVoice;

	// Text-like files are sent to the model as text, images as image parts, PDFs as extracted text
	private const TEXT_EXTENSIONS = ['txt', 'md', 'markdown', 'csv', 'tsv', 'json', 'xml', 'yaml', 'yml', 'ini', 'conf', 'cfg', 'toml', 'log', 'html', 'htm', 'css', 'js', 'mjs', 'ts', 'tsx', 'jsx', 'php', 'py', 'rb', 'go', 'rs', 'java', 'kt', 'c', 'h', 'cpp', 'hpp', 'cs', 'swift', 'sh', 'bash', 'zsh', 'ps1', 'bat', 'sql', 'env', 'dockerfile', 'vue', 'svelte', 'lua', 'pl', 'r', 'scala', 'dart', 'tex'];
	private const IMAGE_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp'];
	// Office and OpenDocument files are zip archives of XML; their text is read out like a PDF's
	private const DOCUMENT_EXTENSIONS = ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'];
	// Most XML read from one part of such a document, so a crafted file cannot unpack into gigabytes
	private const MAX_DOCUMENT_XML = 52428800;
	// Cap on extracted text per file so one big upload cannot blow up the request
	private const MAX_FILE_TEXT = 200000;
	// Largest image sent to the model: Claude refuses images over 10 MB once base64 encoded (4/3 of the file size).
	// The browser shrinks uploads below this; older or other uploads above it are left out with a note
	private const MAX_IMAGE_BYTES = 7340032;
	// fetch_url: largest download and how much page text the model gets per call
	private const MAX_FETCH_BYTES = 5242880;
	private const MAX_PAGE_TEXT = 20000;
	// An answer whose progress file was not written for this long is treated as gone (its PHP process died)
	private const LIVE_STALE_SECONDS = 600;

	/** Progress of the answer this request is generating, written to a file so a reopened chat can follow it */
	private $live = null;
	private $liveWritten = 0;
	private $liveStopChecked = 0;
	/** Privacy mode of the chat being answered (AiChatPrivacy), or null when it is off */
	private $privacy = null;
	/** Whether the chat model gets placeholders; false for models that skip privacy mode (web search and images still do) */
	private $privacyModel = false;
	private $privacyUserTexts = [];
	private $privacyDefault = null;
	private $fileTexts = [];
	// A web page with less text than this (or one that asks for JavaScript) is read again with the JavaScript reader
	private const MIN_PAGE_TEXT = 400;
	// Exception code for links the chat may not read at all; those are never handed to the JavaScript reader either
	private const FETCH_REFUSED = 1;
	private const NEW_CHAT_TITLE = 'New chat';

	/* ===================== access & setup ===================== */

	/**
	 * Logged in user that may use the chat (never a guest or a bare API key), with the tables in place.
	 */
	public function _aiChatAccess($request)
	{
		if (!$this->checkRoute($request)) {
			return false;
		}
		if (!$this->config['AICHAT-enabled'] || !$this->hasDB()) {
			$this->setAPIResponse('error', 'AI Chat is not enabled', 404);
			return false;
		}
		$userId = $this->user['userID'] ?? null;
		$groupId = (int)($this->user['groupID'] ?? 999);
		if (!$userId || empty($this->user['loggedin']) || $groupId >= 999) {
			$this->setAPIResponse('error', 'Please log in to use AI Chat', 401);
			return false;
		}
		if (!$this->_aiChatGroupAllowed($groupId)) {
			$this->setAPIResponse('error', 'Your group may not use AI Chat', 401);
			return false;
		}
		if ($this->config['AICHAT-baseUrl'] == '') {
			$this->setAPIResponse('error', 'AI Chat has no server configured yet', 409);
			return false;
		}
		$this->_aiChatEnsureTables();
		return true;
	}

	/**
	 * Groups chosen under the former "Groups with AI Chat" list, or the Minimum Authentication group and higher before
	 * that was set. Only a fallback now: a group's own switch under Groups (AICHAT-groupAccess-<id>-include) wins once
	 * it has been saved.
	 */
	private function _aiChatLegacyGroups()
	{
		$setting = trim((string)($this->config['AICHAT-groups-include'] ?? 'auto'));
		$groups = array_map(function ($group) {
			return (int)$group['value'];
		}, $this->groupSelect());
		if ($setting === 'auto') {
			$minimum = (int)$this->config['AICHAT-Auth-include'];
			$allowed = array_filter($groups, function ($group) use ($minimum) {
				return $group <= $minimum;
			});
		} else {
			$allowed = array_map('intval', $this->_aiChatSplitList($setting));
		}
		return array_values(array_filter($allowed, function ($group) {
			return $group < 999;
		}));
	}

	/**
	 * Whether a group gets the chat: its switch under Groups, or the older group list while that switch was never
	 * saved. Guests (999) never get the chat, whatever the settings say.
	 */
	private function _aiChatGroupAllowed($groupId)
	{
		$groupId = (int)$groupId;
		if ($groupId >= 999) {
			return false;
		}
		$key = 'AICHAT-groupAccess-' . $groupId . '-include';
		if (array_key_exists($key, $this->config) && $this->config[$key] !== '') {
			return filter_var($this->config[$key], FILTER_VALIDATE_BOOLEAN);
		}
		return in_array($groupId, $this->_aiChatLegacyGroups(), true);
	}

	public function _aiChatAdminAccess($request)
	{
		return $this->checkRoute($request) && $this->qualifyRequest(1, true);
	}

	private function _aiChatUserId()
	{
		return (int)$this->user['userID'];
	}

	private function _aiChatTableExists($table)
	{
		if ($this->config['driver'] == 'sqlite3') {
			$query = ["SELECT `name` FROM `sqlite_master` WHERE `type` = 'table' AND `name` = %s", $table];
		} else {
			$query = ['SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s', (string)$this->config['dbName'], $table];
		}
		return (bool)$this->processQueries([['function' => 'fetchSingle', 'query' => $query]]);
	}

	private function _aiChatEnsureTables()
	{
		$tables = [
			'AICHAT-chats' => 'CREATE TABLE `AICHAT-chats` (
				`id`	INTEGER PRIMARY KEY AUTOINCREMENT UNIQUE,
				`user_id`	INTEGER,
				`title`	TEXT,
				`model`	TEXT,
				`pinned`	INTEGER DEFAULT 0,
				`keep`	INTEGER DEFAULT 0,
				`folder_id`	INTEGER,
				`created`	DATETIME,
				`updated`	DATETIME,
				`summary`	LONGTEXT,
				`summary_until`	INTEGER DEFAULT 0,
				`privacy`	INTEGER
			);',
			'AICHAT-messages' => 'CREATE TABLE `AICHAT-messages` (
				`id`	INTEGER PRIMARY KEY AUTOINCREMENT UNIQUE,
				`chat_id`	INTEGER,
				`role`	TEXT,
				`content`	LONGTEXT,
				`reasoning`	LONGTEXT,
				`attachments`	TEXT,
				`meta`	LONGTEXT,
				`model`	TEXT,
				`created`	DATETIME
			);',
			'AICHAT-files' => 'CREATE TABLE `AICHAT-files` (
				`id`	INTEGER PRIMARY KEY AUTOINCREMENT UNIQUE,
				`user_id`	INTEGER,
				`name`	TEXT,
				`mime`	TEXT,
				`size`	INTEGER,
				`path`	TEXT,
				`created`	DATETIME
			);',
			'AICHAT-folders' => 'CREATE TABLE `AICHAT-folders` (
				`id`	INTEGER PRIMARY KEY AUTOINCREMENT UNIQUE,
				`user_id`	INTEGER,
				`name`	TEXT,
				`created`	DATETIME
			);',
			'AICHAT-prefs' => 'CREATE TABLE `AICHAT-prefs` (
				`user_id`	INTEGER PRIMARY KEY,
				`default_model`	TEXT,
				`system_prompt`	TEXT,
				`send_on_enter`	INTEGER DEFAULT 1,
				`web_tools`	INTEGER DEFAULT 1,
				`mcp_tools`	INTEGER DEFAULT 1,
				`privacy`	TEXT,
				`privacy_always`	TEXT,
				`privacy_never`	TEXT
			);',
			// Public read-only links: a copy of the questions and answers when the link was made (see _aiChatShareCreate)
			'AICHAT-shares' => 'CREATE TABLE `AICHAT-shares` (
				`id`	INTEGER PRIMARY KEY AUTOINCREMENT UNIQUE,
				`token`	TEXT UNIQUE,
				`chat_id`	INTEGER,
				`user_id`	INTEGER,
				`title`	TEXT,
				`messages`	LONGTEXT,
				`created`	DATETIME,
				`expires`	DATETIME,
				`views`	INTEGER DEFAULT 0
			);',
			// Tool servers (mcp.php): the token is encrypted; tools is JSON with each tool and whether it is on
			'AICHAT-mcp' => 'CREATE TABLE `AICHAT-mcp` (
				`id`	INTEGER PRIMARY KEY AUTOINCREMENT UNIQUE,
				`name`	TEXT,
				`url`	TEXT,
				`header`	TEXT,
				`token`	TEXT,
				`enabled`	INTEGER DEFAULT 1,
				`groups`	TEXT,
				`real_values`	INTEGER DEFAULT 0,
				`tools`	LONGTEXT
			);'
		];
		foreach ($tables as $name => $create) {
			if (!$this->_aiChatTableExists($name)) {
				$this->processQueries([['function' => 'query', 'query' => $create]]);
			}
		}
		// Tables from the first version of the plugin have no meta column yet
		if (!$this->_aiChatColumnExists('AICHAT-messages', 'meta')) {
			$this->processQueries([['function' => 'query', 'query' => 'ALTER TABLE `AICHAT-messages` ADD `meta` LONGTEXT']]);
		}
		// Summary of the messages no longer sent to the model, up to and including message summary_until
		if (!$this->_aiChatColumnExists('AICHAT-chats', 'summary')) {
			$this->processQueries([['function' => 'query', 'query' => 'ALTER TABLE `AICHAT-chats` ADD `summary` LONGTEXT']]);
		}
		if (!$this->_aiChatColumnExists('AICHAT-chats', 'summary_until')) {
			$this->processQueries([['function' => 'query', 'query' => 'ALTER TABLE `AICHAT-chats` ADD `summary_until` INTEGER DEFAULT 0']]);
		}
		if (!$this->_aiChatColumnExists('AICHAT-prefs', 'web_tools')) {
			$this->processQueries([['function' => 'query', 'query' => 'ALTER TABLE `AICHAT-prefs` ADD `web_tools` INTEGER DEFAULT 1']]);
		}
		if (!$this->_aiChatColumnExists('AICHAT-prefs', 'mcp_tools')) {
			$this->processQueries([['function' => 'query', 'query' => 'ALTER TABLE `AICHAT-prefs` ADD `mcp_tools` INTEGER DEFAULT 1']]);
		}
		// Keeping chats and folders came later too
		if (!$this->_aiChatColumnExists('AICHAT-chats', 'keep')) {
			$this->processQueries([['function' => 'query', 'query' => 'ALTER TABLE `AICHAT-chats` ADD `keep` INTEGER DEFAULT 0']]);
		}
		if (!$this->_aiChatColumnExists('AICHAT-chats', 'folder_id')) {
			$this->processQueries([['function' => 'query', 'query' => 'ALTER TABLE `AICHAT-chats` ADD `folder_id` INTEGER']]);
		}
		// Privacy mode: per chat (null = chat from before privacy mode, follows the default) and the user's own settings
		if (!$this->_aiChatColumnExists('AICHAT-chats', 'privacy')) {
			$this->processQueries([['function' => 'query', 'query' => 'ALTER TABLE `AICHAT-chats` ADD `privacy` INTEGER']]);
		}
		foreach (['privacy', 'privacy_always', 'privacy_never'] as $column) {
			if (!$this->_aiChatColumnExists('AICHAT-prefs', $column)) {
				$this->processQueries([['function' => 'query', 'query' => 'ALTER TABLE `AICHAT-prefs` ADD `' . $column . '` TEXT']]);
			}
		}
	}

	private function _aiChatColumnExists($table, $column)
	{
		if ($this->config['driver'] == 'sqlite3') {
			$columns = $this->processQueries([['function' => 'fetchAll', 'query' => ['PRAGMA table_info(%n)', $table]]]) ?: [];
			foreach ($columns as $info) {
				if ($info['name'] === $column) {
					return true;
				}
			}
			return false;
		}
		return (bool)$this->processQueries([[
			'function' => 'fetchSingle',
			'query' => ['SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s', (string)$this->config['dbName'], $table, $column]
		]]);
	}

	private function _aiChatNow()
	{
		return gmdate('Y-m-d H:i:s');
	}

	// Stored as UTC; the browser gets ISO 8601 so it can show local time
	private function _aiChatIsoDate($value)
	{
		if (is_object($value) && method_exists($value, 'format')) {
			$value = $value->format('Y-m-d H:i:s');
		}
		return $value ? str_replace(' ', 'T', (string)$value) . 'Z' : null;
	}

	/* ===================== settings ===================== */

	public function _aiChatGetSettings()
	{
		// per group: AI Chat on or off (off = no chat button and no access) and the models it may use; guests are
		// never offered
		$groupSettings = array(array(
			'type' => 'html',
			'override' => 12,
			'label' => 'Groups',
			'html' => '<p lang="en">Turn AI Chat on or off per group. Users in a group that is off get no chat button and cannot use the chat. Guests never get it.</p><p lang="en">Models: comma separated model IDs the group may use; <code>*</code> is a wildcard (e.g. <code>gpt-4o*, llama3*</code>). Empty = every model allowed under Models.</p>'
		));
		foreach ($this->groupSelect() as $group) {
			$groupId = (int)$group['value'];
			if ($groupId >= 999) {
				continue;
			}
			$groupSettings[] = array(
				'type' => 'switch',
				'name' => 'AICHAT-groupAccess-' . $groupId . '-include',
				'label' => $group['name'] . ': AI Chat',
				'value' => $this->_aiChatGroupAllowed($groupId)
			);
			$groupSettings[] = array(
				'type' => 'input',
				'name' => 'AICHAT-groupModels-' . $groupId,
				'label' => $group['name'] . ': Models',
				'value' => $this->config['AICHAT-groupModels-' . $groupId] ?? '',
				'placeholder' => 'Empty = all allowed models'
			);
		}
		$sections = array(
			'custom' => '
				<div class="row">
					<div class="col-xl-12">
						<div class="card card-info">
							<div class="card-header"><span lang="en">How it works</span></div>
							<div class="card-wrapper collapse show" aria-expanded="true">
								<div class="card-body">
									<ul class="list-icons">
										<li><i class="fa fa-chevron-right text-info"></i> <span lang="en">Works with any server that speaks the OpenAI API (/v1/chat/completions), for example OpenAI, Anthropic (https://api.anthropic.com/v1/), Ollama (http://ollama:11434/v1), LM Studio, LiteLLM, OpenRouter, vLLM or LocalAI.</span></li>
										<li><i class="fa fa-chevron-right text-info"></i> <span lang="en">Logged in users in the groups turned on under Groups get a chat button in the bottom right corner. Guests never see it.</span></li>
										<li><i class="fa fa-chevron-right text-info"></i> <span lang="en">The API key stays on the Londerland server; browsers never receive it.</span></li>
										<li><i class="fa fa-chevron-right text-info"></i> <span lang="en">Save the settings, then use Test Connection to check the server and load its models.</span></li>
										<li><i class="fa fa-chevron-right text-info"></i> <span lang="en">Optional: set up Web Search and Images to give users a globe button (search the web first) and an image button (create a picture).</span></li>
									</ul>
								</div>
							</div>
						</div>
					</div>
				</div>',
			'Connection' => array(
				array(
					'type' => 'input',
					'name' => 'AICHAT-baseUrl',
					'label' => 'API Base URL',
					'value' => $this->config['AICHAT-baseUrl'],
					'placeholder' => 'https://api.openai.com/v1',
					'help' => 'Address up to and including /v1. Londerland adds /models and /chat/completions to it.'
				),
				array(
					'type' => 'password-alt',
					'name' => 'AICHAT-apiKey',
					'label' => 'API Key',
					'value' => $this->config['AICHAT-apiKey'],
					'help' => 'Sent as "Authorization: Bearer <key>". Leave empty for servers without a key (for example a local Ollama).'
				),
				array(
					'type' => 'number',
					'name' => 'AICHAT-requestTimeout',
					'label' => 'Request Timeout (seconds)',
					'value' => $this->config['AICHAT-requestTimeout'],
					'placeholder' => '300'
				),
				array(
					'type' => 'switch',
					'name' => 'AICHAT-verifySSL',
					'label' => 'Verify SSL Certificate',
					'help' => 'Turn off only for servers with a self-signed certificate.',
					'value' => $this->config['AICHAT-verifySSL']
				),
				array(
					'type' => 'button',
					'label' => 'Test Connection',
					'class' => ' aichatTestConnection',
					'icon' => 'fa fa-flask',
					'text' => 'Test (save first)'
				),
			),
			'Models' => array(
				array(
					'type' => 'input',
					'name' => 'AICHAT-defaultModel',
					'label' => 'Default Model',
					'value' => $this->config['AICHAT-defaultModel'],
					'placeholder' => 'gpt-4o-mini',
					'help' => 'Used for new chats when a user has not picked their own default.'
				),
				array(
					'type' => 'input',
					'name' => 'AICHAT-allowedModels',
					'label' => 'Allowed Models',
					'value' => $this->config['AICHAT-allowedModels'],
					'placeholder' => 'Empty = every model the server lists',
					'help' => 'Comma separated model IDs users may pick. A * works as wildcard, for example "gpt-4o*, claude-*".'
				),
				array(
					'type' => 'input',
					'name' => 'AICHAT-extraModels',
					'label' => 'Extra Models',
					'value' => $this->config['AICHAT-extraModels'],
					'placeholder' => 'model-a, model-b',
					'help' => 'Comma separated model IDs to offer even if the server does not list them under /models.'
				),
			),
			'Chat' => array(
				array(
					'type' => 'textbox',
					'name' => 'AICHAT-systemPrompt',
					'label' => 'System Prompt',
					'value' => $this->config['AICHAT-systemPrompt'],
					'placeholder' => 'You are a helpful assistant.',
					'attr' => 'rows="4"'
				),
				array(
					'type' => 'switch',
					'name' => 'AICHAT-fileNameHint',
					'label' => 'Ask the Model to Name Files',
					'help' => 'Adds one sentence to the system prompt asking the model to put a file name on code blocks that hold a whole file (```bash filename=backup.sh), so their Download button saves them under that name. Without it, downloads are named after the language (file.sh, file.py, file.txt).',
					'value' => $this->config['AICHAT-fileNameHint']
				),
				array(
					'type' => 'input',
					'name' => 'AICHAT-temperature',
					'label' => 'Temperature',
					'value' => $this->config['AICHAT-temperature'],
					'placeholder' => 'Empty = server default (0 to 2)'
				),
				array(
					'type' => 'number',
					'name' => 'AICHAT-maxTokens',
					'label' => 'Max Answer Tokens',
					'value' => $this->config['AICHAT-maxTokens'],
					'placeholder' => 'Empty = server default'
				),
				array(
					'type' => 'number',
					'name' => 'AICHAT-contextMessages',
					'label' => 'Messages Sent as Context',
					'value' => $this->config['AICHAT-contextMessages'],
					'placeholder' => '40',
					'help' => 'The most earlier messages of a chat sent along with each question. When a chat goes past this, its oldest messages are dropped, a block at a time (see below).'
				),
				array(
					'type' => 'number',
					'name' => 'AICHAT-dropMessages',
					'label' => 'Messages Dropped at Once',
					'value' => $this->config['AICHAT-dropMessages'],
					'placeholder' => '20',
					'help' => 'How many of the oldest messages are dropped together once the number above is reached; at most that number. Dropping a block at a time keeps the start of what the model gets the same for many questions, which servers with prompt caching charge less for. Higher = fewer summaries and more caching, but the model sees fewer messages on average.'
				),
				array(
					'type' => 'switch',
					'name' => 'AICHAT-summarizeDropped',
					'label' => 'Summarize Dropped Messages',
					'help' => 'The model writes a short summary of the dropped messages, which is sent along instead, so it still knows what was discussed earlier. Costs one extra request each time messages are dropped. Off = dropped messages are forgotten.',
					'value' => $this->config['AICHAT-summarizeDropped']
				),
				array(
					'type' => 'switch',
					'name' => 'AICHAT-autoTitle',
					'label' => 'Name Chats Automatically',
					'help' => 'Asks the model for a short title after the first answer.',
					'value' => $this->config['AICHAT-autoTitle']
				),
				array(
					'type' => 'number',
					'name' => 'AICHAT-retentionDays-include',
					'label' => 'Delete Chats After (days without activity)',
					'value' => $this->config['AICHAT-retentionDays-include'],
					'placeholder' => '0 = never',
					'help' => 'Chats nobody wrote in for this many days are deleted with their files. Users can mark a chat as Keep to save it permanently. 0 or empty = chats are never deleted automatically. Existing chats count too, so set this with care. Checked every hour by cron.php (the Docker image runs it by itself).'
				),
			),
			'Groups' => $groupSettings,
			'Privacy' => array(
				array(
					'type' => 'html',
					'override' => 12,
					'label' => 'Privacy mode',
					'html' => '<p lang="en">In a chat with privacy mode on, passwords, keys, tokens, email addresses, local IP and MAC addresses, bank and card numbers, and the usernames, domain and saved keys of this Londerland are replaced by placeholders before anything is sent to the AI, the search engine or the image server. The answer shows the real values again. What the AI sees (in the chat\'s menu) shows exactly what is sent.</p><p lang="en">It hides what it recognises: other personal details in ordinary sentences, and text in pictures, are still sent.</p>'
				),
				array(
					'type' => 'switch',
					'name' => 'AICHAT-privacyDefault',
					'label' => 'Privacy Mode On by Default',
					'help' => 'For new chats, and for chats from before privacy mode existed. Users can choose their own default under Settings in the chat window, and turn it on or off per chat with the shield button.',
					'value' => $this->config['AICHAT-privacyDefault']
				),
				array(
					'type' => 'input',
					'name' => 'AICHAT-privacySkipModels',
					'label' => 'Models Without Privacy Mode',
					'value' => $this->config['AICHAT-privacySkipModels'],
					'placeholder' => 'llama3*, qwen*',
					'help' => 'Comma separated model IDs that always get the real values, for models that run on your own server. A * works as wildcard. Web searches and image prompts still hide them.'
				),
				array(
					'type' => 'textbox',
					'name' => 'AICHAT-privacyAlways',
					'label' => 'Always Hide',
					'value' => $this->config['AICHAT-privacyAlways'],
					'placeholder' => 'my-other-domain.com, Rabbit Hole Lane 7',
					'help' => 'Words, names or domains to hide for every user, separated by commas or one per line. A domain also covers its subdomains. Users can add their own under Settings in the chat window.',
					'attr' => 'rows="3"'
				),
				array(
					'type' => 'textbox',
					'name' => 'AICHAT-privacyNever',
					'label' => 'Never Hide',
					'value' => $this->config['AICHAT-privacyNever'],
					'placeholder' => 'alice, 192.168.1.1',
					'help' => 'Values that stay readable for every user, for example a username that is also an ordinary word.',
					'attr' => 'rows="3"'
				),
			),
			'Web Search' => array(
				array(
					'type' => 'select',
					'name' => 'AICHAT-searchProvider-include',
					'label' => 'Search Provider',
					'value' => $this->config['AICHAT-searchProvider-include'],
					'options' => [
						['name' => 'Off', 'value' => 'none'],
						['name' => 'SearXNG (self-hosted, no key)', 'value' => 'searxng'],
						['name' => 'Brave Search API (key)', 'value' => 'brave'],
						['name' => 'Tavily (key)', 'value' => 'tavily'],
						['name' => 'DuckDuckGo (no key, best effort)', 'value' => 'duckduckgo'],
					],
					'help' => 'Users get a globe button to search the web before the answer.'
				),
				array(
					'type' => 'input',
					'name' => 'AICHAT-searchUrl',
					'label' => 'SearXNG URL',
					'value' => $this->config['AICHAT-searchUrl'],
					'placeholder' => 'http://searxng:8080',
					'help' => 'Only for SearXNG. Its settings.yml must allow the json format (search: formats: [html, json]).'
				),
				array(
					'type' => 'password-alt',
					'name' => 'AICHAT-searchApiKey',
					'label' => 'Search API Key',
					'value' => $this->config['AICHAT-searchApiKey'],
					'help' => 'For Brave or Tavily.'
				),
				array(
					'type' => 'number',
					'name' => 'AICHAT-searchResults',
					'label' => 'Results per Search',
					'value' => $this->config['AICHAT-searchResults'],
					'placeholder' => '5'
				),
				array(
					'type' => 'switch',
					'name' => 'AICHAT-searchAuto',
					'label' => 'Model May Use the Web by Itself',
					'help' => 'Offers models with tool calling a fetch_url tool to open and read web pages (a link the user pasted or a search result) and, when a Search Provider is chosen above, a web_search tool. Users get a Web button in the chat box to turn this off and on for themselves.',
					'value' => $this->config['AICHAT-searchAuto']
				),
				array(
					'type' => 'number',
					'name' => 'AICHAT-toolRounds',
					'label' => 'Tool Steps per Answer',
					'value' => $this->config['AICHAT-toolRounds'],
					'placeholder' => '6',
					'help' => 'How many times the model may search, read a page or create an image before it has to answer with what it found (1 to 20).'
				),
				array(
					'type' => 'switch',
					'name' => 'AICHAT-fetchAllowPrivate',
					'label' => 'Allow Reading Local Addresses',
					'help' => 'Off = pages on localhost and private networks (192.168.x.x, 10.x.x.x, Docker networks, ...) are refused, so nobody can make the chat read your internal services. Only turn on if every chat user may see those.',
					'value' => $this->config['AICHAT-fetchAllowPrivate']
				),
				array(
					'type' => 'select',
					'name' => 'AICHAT-renderer',
					'label' => 'Reader for JavaScript Pages',
					'value' => $this->config['AICHAT-renderer'],
					'options' => [
						['name' => 'Off', 'value' => 'none'],
						['name' => 'Browserless (self-hosted Chrome)', 'value' => 'browserless'],
						['name' => 'Jina Reader (online service)', 'value' => 'jina'],
					],
					'help' => 'Pages that build their content with JavaScript arrive empty when they are read the normal way. With a reader, such pages (little text, a "turn on JavaScript" message, or an error) are read again in a real browser that runs their scripts. Browserless runs on your own server; Jina Reader is an online service that receives the addresses of those pages.'
				),
				array(
					'type' => 'input',
					'name' => 'AICHAT-rendererUrl',
					'label' => 'Reader URL',
					'value' => $this->config['AICHAT-rendererUrl'],
					'placeholder' => 'http://browserless:3000',
					'help' => 'Browserless: its address. Jina Reader: leave empty to use https://r.jina.ai.'
				),
				array(
					'type' => 'password-alt',
					'name' => 'AICHAT-rendererKey',
					'label' => 'Reader Token / API Key',
					'value' => $this->config['AICHAT-rendererKey'],
					'help' => 'Browserless: the TOKEN set on its container. Jina Reader: an API key from jina.ai (optional; without one only a few pages per minute are allowed).'
				),
				array(
					'type' => 'button',
					'label' => 'Test Page Reader',
					'class' => ' aichatTestReader',
					'icon' => 'fa fa-globe',
					'text' => 'Test (save first)'
				),
				array(
					'type' => 'button',
					'label' => 'Test Search',
					'class' => ' aichatTestSearch',
					'icon' => 'fa fa-search',
					'text' => 'Test (save first)'
				),
			),
			'Tools (MCP)' => array(
				array(
					'type' => 'html',
					'override' => 12,
					'label' => 'Tool servers',
					'html' => '<p lang="en">Lets models with tool calling use tools of MCP servers (Model Context Protocol, over HTTP), for example for your notes, calendar or smart home. New tools are off. "Ask first" shows each call to the user, who has to allow it; use "Without asking" only for tools that change nothing and share nothing private: a web page or document the AI reads can try to talk it into using a tool.</p><p lang="en">These changes are saved right away, not with the Save button of this window.</p><div class="aichat-mcp-admin"></div><button type="button" class="btn btn-info btn-sm aichatMcpLoad"><i class="fa fa-plug m-r-5"></i><span lang="en">Manage tool servers</span></button>'
				),
			),
			'Voice' => array(
				array(
					'type' => 'select',
					'name' => 'AICHAT-voiceInput-include',
					'label' => 'Dictate Questions',
					'value' => $this->config['AICHAT-voiceInput-include'],
					'options' => [
						['name' => 'Off', 'value' => 'off'],
						['name' => 'By the browser', 'value' => 'browser'],
						['name' => 'By the voice server below', 'value' => 'server'],
					],
					'help' => 'Adds a microphone button. By the browser needs no setup, but Chrome, Edge and Safari may send the sound to Google, Microsoft or Apple, and Firefox cannot do it. Needs https.'
				),
				array(
					'type' => 'select',
					'name' => 'AICHAT-voiceOutput-include',
					'label' => 'Read Answers Aloud',
					'value' => $this->config['AICHAT-voiceOutput-include'],
					'options' => [
						['name' => 'Off', 'value' => 'off'],
						['name' => 'With the voices of the device', 'value' => 'browser'],
						['name' => 'By the voice server below', 'value' => 'server'],
					],
					'help' => 'Adds a speaker button under answers. The voices of the device work offline: only voices that are installed on it are used, so the text goes nowhere.'
				),
				array(
					'type' => 'input',
					'name' => 'AICHAT-voiceBaseUrl',
					'label' => 'Voice API Base URL',
					'value' => $this->config['AICHAT-voiceBaseUrl'],
					'placeholder' => 'Empty = same as the chat server',
					'help' => 'An OpenAI-compatible server with /audio/transcriptions and /audio/speech, for example https://api.openai.com/v1 or Speaches on your own server (http://speaches:8000/v1).'
				),
				array(
					'type' => 'password-alt',
					'name' => 'AICHAT-voiceApiKey',
					'label' => 'Voice API Key',
					'value' => $this->config['AICHAT-voiceApiKey'],
					'help' => 'Empty = the key of the chat server, if the address above is empty too. Another server never gets that key.'
				),
				array(
					'type' => 'input',
					'name' => 'AICHAT-voiceInputModel',
					'label' => 'Dictation Model',
					'value' => $this->config['AICHAT-voiceInputModel'],
					'placeholder' => 'whisper-1'
				),
				array(
					'type' => 'input',
					'name' => 'AICHAT-voiceOutputModel',
					'label' => 'Reading Model',
					'value' => $this->config['AICHAT-voiceOutputModel'],
					'placeholder' => 'tts-1'
				),
				array(
					'type' => 'input',
					'name' => 'AICHAT-voiceName',
					'label' => 'Voice',
					'value' => $this->config['AICHAT-voiceName'],
					'placeholder' => 'alloy'
				),
				array(
					'type' => 'switch',
					'name' => 'AICHAT-voicePrivate-include',
					'label' => 'Use the Voice Server in Privacy Mode',
					'help' => 'Nothing can be hidden in sound, so in chats with privacy mode on the voice server is not used. Only turn this on for a server of your own.',
					'value' => $this->config['AICHAT-voicePrivate-include']
				),
			),
			'Images' => array(
				array(
					'type' => 'switch',
					'name' => 'AICHAT-images-include',
					'label' => 'Allow Image Generation',
					'help' => 'Users get an image button that turns their message into a picture.',
					'value' => $this->config['AICHAT-images-include']
				),
				array(
					'type' => 'input',
					'name' => 'AICHAT-imageBaseUrl',
					'label' => 'Image API Base URL',
					'value' => $this->config['AICHAT-imageBaseUrl'],
					'placeholder' => 'Empty = same as the chat server',
					'help' => 'An OpenAI-compatible server with /images/generations, for example https://api.openai.com/v1 or a LocalAI server. Claude cannot create images, so use another server here when chatting with Claude.'
				),
				array(
					'type' => 'password-alt',
					'name' => 'AICHAT-imageApiKey',
					'label' => 'Image API Key',
					'value' => $this->config['AICHAT-imageApiKey'],
					'help' => 'Empty = same key as the chat server.'
				),
				array(
					'type' => 'input',
					'name' => 'AICHAT-imageModel',
					'label' => 'Image Model',
					'value' => $this->config['AICHAT-imageModel'],
					'placeholder' => 'gpt-image-1'
				),
				array(
					'type' => 'input',
					'name' => 'AICHAT-imageSize',
					'label' => 'Image Size',
					'value' => $this->config['AICHAT-imageSize'],
					'placeholder' => '1024x1024'
				),
				array(
					'type' => 'switch',
					'name' => 'AICHAT-imageAuto',
					'label' => 'Model May Create Images by Itself',
					'help' => 'Offers a generate_image tool, so models with tool calling can make a picture when asked in normal chat.',
					'value' => $this->config['AICHAT-imageAuto']
				),
			),
			'Uploads' => array(
				array(
					'type' => 'switch',
					'name' => 'AICHAT-uploads-include',
					'label' => 'Allow Image and File Uploads',
					'help' => 'Images are sent to vision models; text, code and PDF files are sent as text.',
					'value' => $this->config['AICHAT-uploads-include']
				),
				array(
					'type' => 'number',
					'name' => 'AICHAT-maxUploadMB-include',
					'label' => 'Max Upload Size (MB)',
					'value' => $this->config['AICHAT-maxUploadMB-include'],
					'placeholder' => '20'
				),
				array(
					'type' => 'number',
					'name' => 'AICHAT-imageHistory',
					'label' => 'Earlier Images Sent Along',
					'value' => $this->config['AICHAT-imageHistory'],
					'placeholder' => '20',
					'help' => 'Images from earlier messages are sent again with every question (each costs up to a few thousand tokens). Only the newest this many go along; older ones are replaced by a short note. Images in the question being asked always go along. Claude refuses images over 2000 pixels once a request holds more than 20 images.'
				),
				array(
					'type' => 'number',
					'name' => 'AICHAT-imageMaxSide-include',
					'label' => 'Max Image Size (pixels)',
					'value' => $this->config['AICHAT-imageMaxSide-include'],
					'placeholder' => '2000',
					'help' => 'Images are made smaller in the browser before upload so their longest side is at most this, and recompressed if needed to stay under 7 MB (Claude refuses images over 10 MB). Smaller images use fewer tokens: newer Claude models see up to 2576 pixels, older ones up to 1568, and once a request holds more than 20 images Claude refuses any image over 2000 pixels. 0 = only recompress images that are too large.'
				),
			),
			'Usage Limits' => array(
				array(
					'type' => 'select',
					'name' => 'AICHAT-usage-include',
					'label' => 'Show Usage Limits',
					'value' => $this->config['AICHAT-usage-include'],
					'options' => [
						['name' => 'Off', 'value' => 'off'],
						['name' => 'Admins and co-admins', 'value' => 'admin'],
						['name' => 'Everyone with AI Chat', 'value' => 'all'],
					],
					'help' => 'Shows the used percentage of each OmniRoute connection (for example the 5 hour and weekly limits of Claude Code) under Settings in the chat window.'
				),
				array(
					'type' => 'input',
					'name' => 'AICHAT-usageUrl',
					'label' => 'OmniRoute Address',
					'value' => $this->config['AICHAT-usageUrl'],
					'placeholder' => 'Empty = API Base URL without /v1',
					'help' => 'Address of the OmniRoute dashboard, for example http://omniroute:20128. Leave empty when the API Base URL already points to OmniRoute.'
				),
				array(
					'type' => 'password-alt',
					'name' => 'AICHAT-usageApiKey',
					'label' => 'OmniRoute API Key',
					'value' => $this->config['AICHAT-usageApiKey'],
					'help' => 'Leave empty to use the API Key under Connection. In OmniRoute, turn on "Own Cost and Token Usage" and "Shared Account Quota" for that key. A key with the "manage" scope also works and shows the connection names.'
				),
				array(
					'type' => 'input',
					'name' => 'AICHAT-usageProviders',
					'label' => 'Providers to Show',
					'value' => $this->config['AICHAT-usageProviders'],
					'placeholder' => 'claude',
					'help' => 'Comma separated OmniRoute provider IDs (for example claude, codex). Leave empty to show every connection. A provider left out here shows no limits when its model is selected in the chat.'
				),
				array(
					'type' => 'button',
					'label' => 'Test Usage',
					'class' => ' aichatTestUsage',
					'icon' => 'fa fa-tachometer',
					'text' => 'Test (save first)'
				),
			),
			'Sharing' => array(
				array(
					'type' => 'html',
					'override' => 12,
					'label' => 'Public links',
					'html' => '<p lang="en">Users can make a read-only link to one of their chats (Share in the chat\'s menu) that anyone with the link can open, without logging in. The link shows a copy of the questions and answers as they were when the link was made: no attached files or pictures, no custom instructions, no reasoning and no name of the user. Links can expire, are removed when the chat is deleted, stop working when the user\'s group may no longer share, and all stop at once when this is switched off. Search engines are asked not to index them.</p>'
				),
				array(
					'type' => 'switch',
					'name' => 'AICHAT-share-include',
					'label' => 'Allow public links',
					'value' => $this->config['AICHAT-share-include']
				),
				array(
					'type' => 'select2',
					'class' => 'select2-multiple',
					'id' => 'AICHAT-shareGroups-include-select',
					'name' => 'AICHAT-shareGroups-include',
					'label' => 'Groups that may share',
					'value' => (string)($this->config['AICHAT-shareGroups-include'] ?? ''),
					'options' => array_values(array_filter(array_map(function ($group) {
						return (int)$group['value'] < 999 ? ['name' => $group['name'], 'value' => (string)$group['value']] : null;
					}, $this->groupSelect()))),
					'help' => 'Empty = every group with AI Chat.'
				),
				array(
					'type' => 'html',
					'override' => 12,
					'label' => 'Shared chats',
					'html' => $this->_aiChatSharesHtml()
				),
			),
			'Chat Button' => array(
				array(
					'type' => 'input',
					'name' => 'AICHAT-launcherLabel-include',
					'label' => 'Button Name',
					'value' => $this->config['AICHAT-launcherLabel-include'],
					'placeholder' => 'Empty = only "AI"',
					'help' => 'Short name shown under "AI" on the chat button (up to about 10 characters fit). Leave empty to show only "AI".'
				),
				array(
					'type' => 'input',
					'name' => 'AICHAT-launcherColor-include',
					'label' => 'Button Color',
					'value' => $this->config['AICHAT-launcherColor-include'],
					'class' => 'aichat-color-picker',
					'placeholder' => '#2cabe3',
					'help' => 'Any colour code, e.g. #b39ddb (light purple) or #5e35b1 (dark purple). Empty = default blue. The text turns dark on light colours.'
				),
			)
		);

		// Few tabs with titled sections in them. A new section goes into one of these tabs; one that is forgotten here
		// still shows, as a tab of its own
		$tabs = array(
			'Connection' => array('Connection', 'Models', 'Usage Limits'),
			'Chat' => array('Chat', 'Uploads', 'Chat Button'),
			'Access' => array('Groups', 'Sharing'),
			'Privacy' => array('Privacy'),
			'Web & Tools' => array('Web Search', 'Tools (MCP)'),
			'Voice & Images' => array('Voice', 'Images'),
		);
		$settings = array('custom' => $sections['custom']);
		unset($sections['custom']);
		foreach ($tabs as $tab => $names) {
			$settings[$tab] = array();
			foreach ($names as $name) {
				if (count($names) > 1) {
					$settings[$tab][] = array('type' => 'heading', 'label' => $name);
				}
				$settings[$tab] = array_merge($settings[$tab], $sections[$name]);
				unset($sections[$name]);
			}
		}
		return $settings + $sections;
	}

	/* ===================== public links ===================== */

	// Sharing is switched on and this user's group may share (the group must also still have AI Chat)
	private function _aiChatShareAllowedFor($groupId)
	{
		if (empty($this->config['AICHAT-share-include']) || !$this->_aiChatGroupAllowed($groupId)) {
			return false;
		}
		$groups = $this->_aiChatSplitList($this->config['AICHAT-shareGroups-include'] ?? '');
		return !$groups || in_array((string)(int)$groupId, $groups, true);
	}

	public function _aiChatShareAccess($request)
	{
		if (!$this->_aiChatAccess($request)) {
			return false;
		}
		if (!$this->_aiChatShareAllowedFor((int)$this->user['groupID'])) {
			$this->setAPIResponse('error', 'Sharing chats is not allowed for your group', 403);
			return false;
		}
		return true;
	}

	private function _aiChatShareUrl($token)
	{
		return 'api/v2/plugins/aichat/shared/' . $token;
	}

	private function _aiChatFormatShare($share)
	{
		if (!$share) {
			return null;
		}
		return [
			'url' => $this->_aiChatShareUrl($share['token']),
			'created' => $this->_aiChatIsoDate($share['created']),
			'expires' => $this->_aiChatIsoDate($share['expires']),
			'views' => (int)$share['views'],
		];
	}

	public function _aiChatShareGet($chatId)
	{
		if (!$this->_aiChatFindChat($chatId)) {
			return false;
		}
		$share = $this->processQueries([[
			'function' => 'fetch',
			'query' => ['SELECT * FROM `AICHAT-shares` WHERE `chat_id` = ? AND `user_id` = ?', (int)$chatId, $this->_aiChatUserId()]
		]]);
		$this->setAPIResponse('success', null, 200, $this->_aiChatFormatShare($share));
		return true;
	}

	/**
	 * Makes (or makes again, with a new address) the public link of a chat. The link shows a copy of the chat as it is
	 * now: only the text of the questions and answers. Making it again replaces the copy and the old address stops working.
	 */
	public function _aiChatShareCreate($chatId, $data)
	{
		$chat = $this->_aiChatFindChat($chatId);
		if (!$chat) {
			return false;
		}
		$messages = [];
		$size = 0;
		foreach ($this->_aiChatMessages($chatId) as $message) {
			if (!in_array($message['role'], ['user', 'assistant'], true) || trim((string)$message['content']) === '') {
				continue;
			}
			$content = (string)$message['content'];
			$size += strlen($content);
			if ($size > 2 * 1024 * 1024) {
				$this->setAPIResponse('error', 'This chat is too long to share', 413);
				return false;
			}
			$messages[] = ['role' => $message['role'], 'content' => $content, 'created' => $this->_aiChatIsoDate($message['created'])];
		}
		if (!$messages) {
			$this->setAPIResponse('error', 'There is nothing in this chat to share yet', 422);
			return false;
		}
		$days = (int)($data['days'] ?? 0);
		$days = in_array($days, [1, 7, 30, 90, 365], true) ? $days : 0;
		$share = [
			// 256 random bits: an address nobody can guess
			'token' => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
			'chat_id' => (int)$chatId,
			'user_id' => $this->_aiChatUserId(),
			'title' => mb_substr((string)$chat['title'], 0, 200),
			'messages' => json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			'created' => $this->_aiChatNow(),
			'expires' => $days ? gmdate('Y-m-d H:i:s', time() + $days * 86400) : null,
			'views' => 0,
		];
		$this->processQueries([
			['function' => 'query', 'query' => ['DELETE FROM `AICHAT-shares` WHERE `chat_id` = ? AND `user_id` = ?', (int)$chatId, $this->_aiChatUserId()]],
			['function' => 'query', 'query' => ['INSERT INTO [AICHAT-shares]', $share]],
		]);
		$this->setLoggerChannel('AI Chat')->info('Chat shared with a public link', ['chat' => (int)$chatId]);
		$this->setAPIResponse('success', 'Public link created', 200, $this->_aiChatFormatShare($share));
		return true;
	}

	public function _aiChatShareDelete($chatId)
	{
		if (!$this->_aiChatFindChat($chatId)) {
			return false;
		}
		$this->processQueries([['function' => 'query', 'query' => ['DELETE FROM `AICHAT-shares` WHERE `chat_id` = ? AND `user_id` = ?', (int)$chatId, $this->_aiChatUserId()]]]);
		$this->setAPIResponse('success', 'The link no longer works', 200);
		return true;
	}

	/**
	 * The shared chat for a public address, or null: unknown or expired link, sharing switched off, AI Chat off, or the
	 * owner's account gone, locked or in a group that may no longer share.
	 */
	public function _aiChatSharedChat($token)
	{
		$token = (string)$token;
		if (!$this->hasDB() || empty($this->config['AICHAT-enabled']) || empty($this->config['AICHAT-share-include']) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
			return null;
		}
		if (!$this->_aiChatTableExists('AICHAT-shares')) {
			return null;
		}
		$share = $this->processQueries([[
			'function' => 'fetch',
			'query' => ['SELECT * FROM `AICHAT-shares` WHERE `token` = ?', $token]
		]]);
		// the database may compare text without regard to case (MySQL); the address has to match exactly
		if (!$share || !hash_equals((string)$share['token'], $token)) {
			return null;
		}
		$expires = $this->_aiChatIsoDate($share['expires']);
		if ($expires && strtotime($expires) <= time()) {
			return null;
		}
		$owner = $this->processQueries([[
			'function' => 'fetch',
			'query' => ['SELECT `group_id`, `locked` FROM `users` WHERE `id` = ?', (int)$share['user_id']]
		]]);
		if (!$owner || !empty($owner['locked']) || !$this->_aiChatShareAllowedFor((int)$owner['group_id'])) {
			return null;
		}
		$this->processQueries([['function' => 'query', 'query' => ['UPDATE `AICHAT-shares` SET `views` = `views` + 1 WHERE `id` = ?', (int)$share['id']]]]);
		$messages = json_decode((string)$share['messages'], true);
		return [
			'title' => (string)$share['title'],
			'created' => $this->_aiChatIsoDate($share['created']),
			'messages' => is_array($messages) ? $messages : [],
		];
	}

	/**
	 * The public page. Everything in it is text the server escaped; js/aichat-share.js (same origin, the only script the page's
	 * Content-Security-Policy allows) turns the answers' Markdown into sanitized HTML without images.
	 */
	public function _aiChatSharedPageHtml($chat)
	{
		$e = function ($value) {
			return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
		};
		// the page is at api/v2/plugins/aichat/shared/<token>, five folders below the site
		$root = '../../../../../';
		$site = trim(strip_tags((string)$this->config['title'])) ?: 'Londerland';
		$version = rawurlencode((string)$this->fileHash);
		if ($chat === null) {
			$body = '<main class="shared-missing"><h1>' . $e('This link does not work') . '</h1><p>' . $e('The chat was not found. The link may have expired, or it was turned off.') . '</p></main>';
			$title = $site;
		} else {
			$items = '';
			foreach ($chat['messages'] as $message) {
				$isUser = $message['role'] === 'user';
				$items .= '<article class="shared-message ' . ($isUser ? 'is-user' : 'is-assistant') . '"><div class="shared-role">' . $e($isUser ? 'Question' : 'Answer') . '</div><div class="shared-content" data-markdown="' . ($isUser ? '0' : '1') . '">' . $e($message['content']) . '</div></article>';
			}
			$body = '<main><header class="shared-head"><h1>' . $e($chat['title']) . '</h1><p class="shared-meta">' . $e('A conversation with AI, shared from ' . $site) . ' · <time datetime="' . $e($chat['created']) . '">' . $e(substr((string)$chat['created'], 0, 10)) . '</time></p></header>' . $items . '<footer class="shared-foot">' . $e('Answers were written by AI and can be wrong.') . '</footer></main>';
			$title = $chat['title'] . ' - ' . $site;
		}
		return '<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>' . $e($title) . '</title>
<link rel="stylesheet" href="' . $root . 'css/aichat-share.css?v=' . $version . '">
</head>
<body>
' . $body . '
<script src="' . $root . 'assets/vendor/marked/marked.umd.js?v=' . $version . '"></script>
<script src="' . $root . 'assets/vendor/dompurify/purify.min.js?v=' . $version . '"></script>
<script src="' . $root . 'js/aichat-share.js?v=' . $version . '"></script>
</body>
</html>';
	}

	/* ----- admin ----- */

	private function _aiChatSharesHtml()
	{
		if (!$this->hasDB() || !$this->_aiChatTableExists('AICHAT-shares')) {
			return '<p lang="en">No chats are shared.</p>';
		}
		$shares = $this->processQueries([[
			'function' => 'fetchAll',
			'query' => 'SELECT s.`id`, s.`token`, s.`title`, s.`created`, s.`expires`, s.`views`, u.`username` FROM `AICHAT-shares` s LEFT JOIN `users` u ON u.`id` = s.`user_id` ORDER BY s.`id` DESC'
		]]) ?: [];
		if (!$shares) {
			return '<p lang="en">No chats are shared.</p>';
		}
		$e = function ($value) {
			return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
		};
		$rows = '';
		foreach ($shares as $share) {
			$expires = $this->_aiChatIsoDate($share['expires']);
			$rows .= '<tr><td><a href="' . $e($this->_aiChatShareUrl($share['token'])) . '" target="_blank" rel="noopener noreferrer">' . $e($share['title']) . '</a></td><td>' . $e($share['username'] ?? '-') . '</td><td>' . $e(substr((string)$this->_aiChatIsoDate($share['created']), 0, 10)) . '</td><td>' . ($expires ? $e(substr($expires, 0, 10)) : '<span lang="en">never</span>') . '</td><td>' . (int)$share['views'] . '</td><td><button type="button" class="btn btn-sm btn-danger aichatRevokeShare" data-id="' . (int)$share['id'] . '"><i class="fa fa-ban"></i> <span lang="en">Stop</span></button></td></tr>';
		}
		return '<div class="table-responsive"><table class="table table-sm"><thead><tr><th lang="en">Chat</th><th lang="en">User</th><th lang="en">Shared</th><th lang="en">Expires</th><th lang="en">Views</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
	}

	public function _aiChatAdminRevokeShare($id)
	{
		if (!$this->_aiChatTableExists('AICHAT-shares')) {
			$this->setAPIResponse('error', 'Not found', 404);
			return false;
		}
		$share = $this->processQueries([['function' => 'fetch', 'query' => ['SELECT `title` FROM `AICHAT-shares` WHERE `id` = ?', (int)$id]]]);
		if (!$share) {
			$this->setAPIResponse('error', 'Not found', 404);
			return false;
		}
		$this->processQueries([['function' => 'query', 'query' => ['DELETE FROM `AICHAT-shares` WHERE `id` = ?', (int)$id]]]);
		$this->audit('plugin.share_revoke', 'AI Chat', ['chat' => $share['title']]);
		$this->setAPIResponse('success', 'The link no longer works', 200);
		return true;
	}

	/* ===================== upstream API ===================== */

	private function _aiChatUrl($path)
	{
		return rtrim(trim($this->config['AICHAT-baseUrl']), '/') . '/' . ltrim($path, '/');
	}

	private function _aiChatHeaders()
	{
		$headers = ['Content-Type: application/json', 'Accept: application/json'];
		if (trim($this->config['AICHAT-apiKey']) !== '') {
			$headers[] = 'Authorization: Bearer ' . trim($this->config['AICHAT-apiKey']);
		}
		return $headers;
	}

	private function _aiChatCurl($url, $timeout)
	{
		$curl = curl_init($url);
		curl_setopt_array($curl, [
			CURLOPT_HTTPHEADER => $this->_aiChatHeaders(),
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_TIMEOUT => (int)$timeout,
			CURLOPT_SSL_VERIFYPEER => (bool)$this->config['AICHAT-verifySSL'],
			CURLOPT_SSL_VERIFYHOST => $this->config['AICHAT-verifySSL'] ? 2 : 0,
			CURLOPT_FOLLOWLOCATION => true,
		]);
		return $curl;
	}

	/**
	 * Plain JSON request to the upstream server: [httpCode, decodedBody, errorText]. In privacy mode the caller hides
	 * the texts it sends (_aiChatHide), before shortening them; the answer gets its real values back here unless
	 * $reveal is false.
	 */
	private function _aiChatRequest($method, $path, $body = null, $timeout = 30, $reveal = true)
	{
		$curl = $this->_aiChatCurl($this->_aiChatUrl($path), $timeout);
		curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
		if ($method === 'POST') {
			curl_setopt($curl, CURLOPT_POST, true);
			curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body));
		}
		$raw = curl_exec($curl);
		$error = curl_error($curl);
		$code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
		if ($raw === false) {
			return [0, null, $error ?: 'Could not reach the AI server'];
		}
		$decoded = json_decode($raw, true);
		if ($code < 200 || $code >= 300) {
			return [$code, $decoded, $this->_aiChatReveal($this->_aiChatUpstreamError($decoded, $raw, $code))];
		}
		if ($reveal && is_string($decoded['choices'][0]['message']['content'] ?? null)) {
			$decoded['choices'][0]['message']['content'] = $this->_aiChatReveal($decoded['choices'][0]['message']['content']);
		}
		return [$code, $decoded, null];
	}

	private function _aiChatUpstreamError($decoded, $raw, $code)
	{
		$message = $decoded['error']['message'] ?? ($decoded['error'] ?? ($decoded['message'] ?? null));
		if (!is_string($message) || $message === '') {
			$message = trim(strip_tags((string)$raw)) ?: 'No details';
		}
		return 'AI server answered ' . $code . ': ' . mb_substr($message, 0, 500);
	}

	private function _aiChatSplitList($value)
	{
		return array_values(array_filter(array_map('trim', explode(',', (string)$value)), 'strlen'));
	}

	private function _aiChatModelAllowed($model, $allowed)
	{
		if (!$allowed) {
			return true;
		}
		foreach ($allowed as $pattern) {
			if (fnmatch($pattern, $model, FNM_CASEFOLD)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Models users may pick: what the server lists plus the extra models, filtered by the allow list
	 */
	public function _aiChatModels($reportErrors = true, $forCurrentUser = true)
	{
		[$code, $body, $error] = $this->_aiChatRequest('GET', 'models', null, 20);
		$models = [];
		// Provider behind each model (OmniRoute and OpenAI give it as owned_by), so the chat can show that provider's usage limits
		$owners = [];
		foreach ($body['data'] ?? ($body['models'] ?? []) as $model) {
			$id = is_array($model) ? ($model['id'] ?? ($model['name'] ?? null)) : $model;
			if (is_string($id) && $id !== '') {
				$models[] = $id;
				if (is_array($model) && is_string($model['owned_by'] ?? null) && $model['owned_by'] !== '') {
					$owners[$id] = $model['owned_by'];
				}
			}
		}
		$models = array_merge($models, $this->_aiChatSplitList($this->config['AICHAT-extraModels']));
		$defaultModel = trim($this->config['AICHAT-defaultModel']);
		if ($defaultModel !== '') {
			$models[] = $defaultModel;
		}
		$allowed = $this->_aiChatSplitList($this->config['AICHAT-allowedModels']);
		// a group's own list narrows the overall allow list further
		$groupAllowed = $forCurrentUser ? $this->_aiChatSplitList($this->config['AICHAT-groupModels-' . (int)($this->user['groupID'] ?? 999)] ?? '') : [];
		$models = array_values(array_unique(array_filter($models, function ($model) use ($allowed, $groupAllowed) {
			return $this->_aiChatModelAllowed($model, $allowed) && $this->_aiChatModelAllowed($model, $groupAllowed);
		})));
		natcasesort($models);
		$models = array_values($models);
		if ($error && !$models && $reportErrors) {
			$this->setAPIResponse('error', $error, 502);
			return false;
		}
		$owners = array_intersect_key($owners, array_flip($models));
		return ['models' => $models, 'owners' => $owners, 'warning' => $error];
	}

	private function _aiChatPickModel($requested)
	{
		$list = $this->_aiChatModels(false)['models'] ?? [];
		if ($requested && in_array($requested, $list, true)) {
			return $requested;
		}
		$prefs = $this->_aiChatGetPrefs();
		foreach ([$prefs['default_model'] ?? null, trim($this->config['AICHAT-defaultModel'])] as $candidate) {
			if ($candidate && in_array($candidate, $list, true)) {
				return $candidate;
			}
		}
		return $list[0] ?? null;
	}

	public function _aiChatTestConnection()
	{
		$result = $this->_aiChatModels(true, false);
		if ($result === false) {
			return false;
		}
		$count = count($result['models']);
		if ($result['warning']) {
			// Usually a wrong URL or key: say so, even though the configured models still work as fallback
			$this->setAPIResponse('error', $result['warning'] . ' (users can still pick the ' . $count . ' configured model(s), but answers will probably fail)', 502, $result['models']);
			return false;
		}
		$this->setAPIResponse('success', 'Connected. Models available to users: ' . $count, 200, $result['models']);
		return $result['models'];
	}

	/* ===================== usage limits (OmniRoute) ===================== */

	public function _aiChatUsageMode()
	{
		$mode = $this->config['AICHAT-usage-include'] ?? 'off';
		return in_array($mode, ['admin', 'all'], true) ? $mode : 'off';
	}

	public function _aiChatUsageAllowed()
	{
		$mode = $this->_aiChatUsageMode();
		return $mode === 'all' || ($mode === 'admin' && (int)($this->user['groupID'] ?? 999) <= 1);
	}

	private function _aiChatUsageBase()
	{
		$url = trim((string)$this->config['AICHAT-usageUrl']);
		if ($url === '') {
			// OmniRoute serves the OpenAI API under /v1 and its management API under /api on the same address
			$url = preg_replace('~/v1/?$~i', '', rtrim(trim((string)$this->config['AICHAT-baseUrl']), '/'));
		}
		return rtrim($url, '/');
	}

	/**
	 * JSON request to OmniRoute: [httpCode, decodedBody, errorText]
	 */
	private function _aiChatUsageRequest($method, $path)
	{
		$key = trim((string)$this->config['AICHAT-usageApiKey']) ?: trim((string)$this->config['AICHAT-apiKey']);
		$headers = ['Accept: application/json'];
		if ($key !== '') {
			$headers[] = 'Authorization: Bearer ' . $key;
		}
		[$code, $raw, $error] = $this->_aiChatHttp($method, $this->_aiChatUsageBase() . $path, $headers, $method === 'POST' ? '' : null, 60);
		if ($error) {
			return [$code, null, $error];
		}
		$decoded = json_decode($raw, true);
		return is_array($decoded) ? [$code, $decoded, null] : [$code, null, 'OmniRoute did not answer with JSON. Check the OmniRoute address.'];
	}

	public function _aiChatUsageCacheFile()
	{
		return $this->_aiChatFileDir() . DIRECTORY_SEPARATOR . 'usage-cache.json';
	}

	/**
	 * Used percentages per OmniRoute connection. Kept for 60 seconds, so many open chats do not
	 * hammer OmniRoute (or the providers behind it).
	 *
	 * First tries /v1/me/status, which any API key may call once "Own Cost and Token Usage" and
	 * "Shared Account Quota" are enabled for it in OmniRoute. When that is refused, falls back to
	 * the dashboard API (/api/providers + /api/usage/provider-limits), which needs the "manage" scope
	 * but also gives the connection names; there $refresh asks OmniRoute for fresh numbers first.
	 */
	public function _aiChatUsage($refresh = false)
	{
		$cacheFile = $this->_aiChatUsageCacheFile();
		$cache = is_file($cacheFile) ? json_decode((string)file_get_contents($cacheFile), true) : null;
		$age = is_array($cache) ? time() - (int)($cache['time'] ?? 0) : PHP_INT_MAX;
		if ($age < 60 && isset($cache['data'])) {
			return $cache['data'];
		}
		if ($this->_aiChatUsageBase() === '') {
			$this->setAPIResponse('error', 'Enter and save the OmniRoute address first', 409);
			return false;
		}
		[$code, $status, $selfError] = $this->_aiChatUsageRequest('GET', '/v1/me/status');
		if (!$selfError && isset($status['accountQuotas']) && is_array($status['accountQuotas'])) {
			$data = $this->_aiChatFormatSelfUsage($status['accountQuotas']);
		} else {
			if (!$selfError) {
				$selfError = 'turn on "Shared Account Quota" for this API key in OmniRoute';
			} elseif ($code === 401 || $code === 403) {
				$selfError = 'turn on "Own Cost and Token Usage" and "Shared Account Quota" for this API key in OmniRoute';
			}
			[$code, $providers, $error] = $this->_aiChatUsageRequest('GET', '/api/providers');
			if (!$error) {
				[$code, $limits, $error] = $this->_aiChatUsageRequest($refresh ? 'POST' : 'GET', '/api/usage/provider-limits');
			}
			if ($error) {
				$this->setAPIResponse('error', 'OmniRoute gave no usage limits: ' . $selfError . '.', 502);
				return false;
			}
			$data = $this->_aiChatFormatUsage($providers['connections'] ?? [], $limits['caches'] ?? []);
		}
		@file_put_contents($cacheFile, json_encode(['time' => time(), 'data' => $data]), LOCK_EX);
		return $data;
	}

	private function _aiChatUsageProviderWanted($provider)
	{
		$wanted = array_map('strtolower', $this->_aiChatSplitList($this->config['AICHAT-usageProviders']));
		return !$wanted || in_array(strtolower((string)$provider), $wanted, true);
	}

	/**
	 * accountQuotas of /v1/me/status: [{provider, connectionId, plan, quotas: {label: {usedPercentage, resetAt}}}]
	 */
	public function _aiChatFormatSelfUsage($accountQuotas)
	{
		$result = [];
		$perProvider = [];
		foreach ($accountQuotas as $account) {
			if (!is_array($account) || !$this->_aiChatUsageProviderWanted($account['provider'] ?? '')) {
				continue;
			}
			$provider = (string)$account['provider'];
			$windows = [];
			foreach ((array)($account['quotas'] ?? []) as $label => $quota) {
				if (is_array($quota) && is_numeric($quota['usedPercentage'] ?? null)) {
					$windows[] = [
						'label' => (string)$label,
						'percent' => round(max(0, min(100, (float)$quota['usedPercentage'])), 1),
						'resetAt' => $quota['resetAt'] ?? null,
					];
				}
			}
			// Kept even without limits (for example an OpenAI API key, which is paid per use): the chat then says that
			// the selected model's provider reports no limits, instead of only showing the other providers
			$reason = $account['reason'] ?? null;
			$message = null;
			if (!$windows) {
				$message = $reason === 'not_supported' || $reason === null
					? 'This provider reports no usage limits'
					: 'No usage limits available (' . str_replace('_', ' ', (string)$reason) . ')';
			}
			// This endpoint gives no connection names; number them per provider instead
			$perProvider[$provider] = ($perProvider[$provider] ?? 0) + 1;
			$result[] = [
				'name' => $provider,
				'number' => $perProvider[$provider],
				'provider' => $provider,
				'plan' => is_string($account['plan'] ?? null) ? $account['plan'] : null,
				'message' => $message,
				'fetchedAt' => null,
				'windows' => $windows,
			];
		}
		foreach ($result as &$item) {
			if ($perProvider[$item['provider']] > 1) {
				$item['name'] .= ' #' . $item['number'];
			}
			unset($item['number']);
		}
		unset($item);
		return $result;
	}

	public function _aiChatFormatUsage($connections, $caches)
	{
		$result = [];
		foreach ($connections as $connection) {
			$id = (string)($connection['id'] ?? '');
			$provider = (string)($connection['provider'] ?? '');
			$entry = $caches[$id] ?? null;
			if ($id === '' || ($connection['isActive'] ?? true) === false || !is_array($entry)) {
				continue;
			}
			if (!$this->_aiChatUsageProviderWanted($provider)) {
				continue;
			}
			$windows = [];
			foreach (array_merge((array)($entry['quotas'] ?? []), (array)($entry['modelQuotas'] ?? [])) as $label => $quota) {
				if (!is_array($quota) || !empty($quota['unlimited'])) {
					continue;
				}
				$total = (float)($quota['total'] ?? 0);
				if ($total <= 0 || !is_numeric($quota['used'] ?? null)) {
					continue;
				}
				$windows[] = [
					'label' => (string)$label,
					'percent' => round(max(0, min(100, (float)$quota['used'] / $total * 100)), 1),
					'resetAt' => $quota['resetAt'] ?? null,
				];
			}
			if (!$windows && empty($entry['message'])) {
				continue;
			}
			$name = $provider;
			foreach (['displayName', 'name', 'email'] as $field) {
				if (trim((string)($connection[$field] ?? '')) !== '') {
					$name = trim((string)$connection[$field]);
					break;
				}
			}
			$result[] = [
				'name' => (string)$name,
				'provider' => $provider,
				'plan' => is_string($entry['plan'] ?? null) ? $entry['plan'] : null,
				'message' => $windows ? null : (string)$entry['message'],
				'fetchedAt' => $entry['fetchedAt'] ?? null,
				'windows' => $windows,
			];
		}
		return $result;
	}

	/* ===================== preferences ===================== */

	public function _aiChatGetPrefs()
	{
		$prefs = $this->processQueries([[
			'function' => 'fetch',
			'query' => ['SELECT * FROM `AICHAT-prefs` WHERE `user_id` = ?', $this->_aiChatUserId()]
		]]);
		return [
			'default_model' => $prefs['default_model'] ?? null,
			'system_prompt' => $prefs['system_prompt'] ?? '',
			'send_on_enter' => isset($prefs['send_on_enter']) ? (bool)$prefs['send_on_enter'] : true,
			// The web button in the chat box: may the model search and read pages by itself
			'web_tools' => isset($prefs['web_tools']) ? (bool)$prefs['web_tools'] : true,
			// The Tools button: may the model use the tool servers the admin added (mcp.php)
			'mcp_tools' => isset($prefs['mcp_tools']) ? (bool)$prefs['mcp_tools'] : true,
			// privacy mode for new chats: on, off, or null for the admin's default
			'privacy' => in_array($prefs['privacy'] ?? null, ['on', 'off'], true) ? $prefs['privacy'] : null,
			'privacy_always' => $prefs['privacy_always'] ?? '',
			'privacy_never' => $prefs['privacy_never'] ?? '',
		];
	}

	public function _aiChatSavePrefs($data)
	{
		$prefs = $this->_aiChatGetPrefs();
		if (array_key_exists('default_model', $data)) {
			$prefs['default_model'] = $data['default_model'] ? mb_substr((string)$data['default_model'], 0, 200) : null;
		}
		if (array_key_exists('system_prompt', $data)) {
			$prefs['system_prompt'] = mb_substr((string)$data['system_prompt'], 0, 8000);
		}
		if (array_key_exists('send_on_enter', $data)) {
			$prefs['send_on_enter'] = filter_var($data['send_on_enter'], FILTER_VALIDATE_BOOLEAN);
		}
		if (array_key_exists('web_tools', $data)) {
			$prefs['web_tools'] = filter_var($data['web_tools'], FILTER_VALIDATE_BOOLEAN);
		}
		if (array_key_exists('mcp_tools', $data)) {
			$prefs['mcp_tools'] = filter_var($data['mcp_tools'], FILTER_VALIDATE_BOOLEAN);
		}
		if (array_key_exists('privacy', $data)) {
			$prefs['privacy'] = in_array($data['privacy'], ['on', 'off'], true) ? $data['privacy'] : null;
		}
		foreach (['privacy_always', 'privacy_never'] as $list) {
			if (array_key_exists($list, $data)) {
				$prefs[$list] = mb_substr((string)$data[$list], 0, 8000);
			}
		}
		$row = [
			'privacy' => $prefs['privacy'],
			'privacy_always' => $prefs['privacy_always'],
			'privacy_never' => $prefs['privacy_never'],
			'default_model' => $prefs['default_model'],
			'system_prompt' => $prefs['system_prompt'],
			'send_on_enter' => $prefs['send_on_enter'] ? 1 : 0,
			'web_tools' => $prefs['web_tools'] ? 1 : 0,
			'mcp_tools' => $prefs['mcp_tools'] ? 1 : 0,
		];
		$this->processQueries([
			['function' => 'query', 'query' => ['DELETE FROM `AICHAT-prefs` WHERE `user_id` = ?', $this->_aiChatUserId()]],
			['function' => 'query', 'query' => ['INSERT INTO [AICHAT-prefs]', array_merge(['user_id' => $this->_aiChatUserId()], $row)]],
		]);
		$this->setAPIResponse('success', 'Preferences saved', 200, $prefs);
		return $prefs;
	}

	/* ===================== chats ===================== */

	private function _aiChatFormatChat($chat)
	{
		return [
			'id' => (int)$chat['id'],
			'title' => $chat['title'],
			'model' => $chat['model'],
			'pinned' => (bool)$chat['pinned'],
			'keep' => (bool)($chat['keep'] ?? false),
			'folder_id' => !empty($chat['folder_id']) ? (int)$chat['folder_id'] : null,
			'privacy' => $this->_aiChatPrivate($chat),
			'created' => $this->_aiChatIsoDate($chat['created']),
			'updated' => $this->_aiChatIsoDate($chat['updated']),
		];
	}

	/* ===================== retention ===================== */

	private function _aiChatRetentionDays()
	{
		return max(0, (int)($this->config['AICHAT-retentionDays-include'] ?? 0));
	}

	/**
	 * Deletes the chats (with their messages and files) that had no activity for the retention period and are not kept.
	 * Without a user ID it does this for every user.
	 */
	private function _aiChatPurgeExpired($userId = null)
	{
		$days = $this->_aiChatRetentionDays();
		if (!$days) {
			return 0;
		}
		$cutoff = gmdate('Y-m-d H:i:s', time() - $days * 86400);
		$query = ['SELECT `id`, `user_id` FROM `AICHAT-chats` WHERE (`keep` IS NULL OR `keep` = 0) AND `updated` < ?', $cutoff];
		if ($userId !== null) {
			$query[0] .= ' AND `user_id` = ?';
			$query[] = (int)$userId;
		}
		$byUser = [];
		foreach ($this->processQueries([['function' => 'fetchAll', 'query' => $query]]) ?: [] as $chat) {
			$byUser[(int)$chat['user_id']][] = (int)$chat['id'];
		}
		foreach ($byUser as $owner => $chatIds) {
			$this->_aiChatDeleteChatRows($chatIds, $owner);
		}
		return array_sum(array_map('count', $byUser));
	}

	/**
	 * Cron job (see cron.php): removes expired chats of all users
	 */
	public function _aiChatRetentionCron()
	{
		if (!$this->_aiChatRetentionDays() || !$this->hasDB() || !$this->_aiChatTableExists('AICHAT-chats')) {
			return 'Retention is off';
		}
		$this->_aiChatEnsureTables();
		$deleted = $this->_aiChatPurgeExpired();
		if ($deleted) {
			$this->setLoggerChannel('AI Chat')->info('Deleted ' . $deleted . ' chat(s) without activity for ' . $this->_aiChatRetentionDays() . ' days');
		}
		return 'Deleted chats: ' . $deleted;
	}

	private function _aiChatFindChat($chatId)
	{
		$chat = $this->processQueries([[
			'function' => 'fetch',
			'query' => ['SELECT * FROM `AICHAT-chats` WHERE `id` = ? AND `user_id` = ?', (int)$chatId, $this->_aiChatUserId()]
		]]);
		if (!$chat) {
			$this->setAPIResponse('error', 'Chat not found', 404);
			return false;
		}
		return $chat;
	}

	public function _aiChatListChats($search = null)
	{
		$userId = $this->_aiChatUserId();
		// also here, so retention works when cron.php does not run
		$this->_aiChatPurgeExpired($userId);
		$search = trim((string)$search);
		if ($search !== '') {
			$like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
			$query = ['SELECT * FROM `AICHAT-chats` WHERE `user_id` = ? AND (`title` LIKE ? OR `id` IN (SELECT `chat_id` FROM `AICHAT-messages` WHERE `content` LIKE ?)) ORDER BY `pinned` DESC, `updated` DESC', $userId, $like, $like];
		} else {
			$query = ['SELECT * FROM `AICHAT-chats` WHERE `user_id` = ? ORDER BY `pinned` DESC, `updated` DESC', $userId];
		}
		$chats = $this->processQueries([['function' => 'fetchAll', 'query' => $query]]) ?: [];
		return array_map([$this, '_aiChatFormatChat'], $chats);
	}

	private function _aiChatMessages($chatId)
	{
		return $this->processQueries([[
			'function' => 'fetchAll',
			'query' => ['SELECT * FROM `AICHAT-messages` WHERE `chat_id` = ? ORDER BY `id` ASC', (int)$chatId]
		]]) ?: [];
	}

	private function _aiChatFormatMessage($message)
	{
		return [
			'id' => (int)$message['id'],
			'role' => $message['role'],
			'content' => $message['content'],
			'reasoning' => $message['reasoning'] ?: null,
			'attachments' => json_decode($message['attachments'] ?: '[]', true) ?: [],
			'meta' => json_decode($message['meta'] ?? '', true) ?: new stdClass(),
			'model' => $message['model'],
			'created' => $this->_aiChatIsoDate($message['created']),
		];
	}

	public function _aiChatGetChat($chatId)
	{
		$chat = $this->_aiChatFindChat($chatId);
		if (!$chat) {
			return false;
		}
		$formatted = $this->_aiChatFormatChat($chat);
		$formatted['messages'] = array_map([$this, '_aiChatFormatMessage'], $this->_aiChatMessages($chatId));
		// an answer still being written (also when the page that asked was closed)
		$live = $this->_aiChatLiveState($chatId);
		$formatted['generating'] = $live ? [
			'answer' => $live['answer'],
			'reasoning' => $live['reasoning'],
			'status' => $live['status'],
			'sources' => $live['sources'],
			'notices' => $live['notices'],
			'images' => $live['images'],
			'tools' => $live['tools'] ?? [],
			'approval' => $live['approval'] ?? null,
		] : null;
		return $formatted;
	}

	public function _aiChatCreateChat($data)
	{
		$now = $this->_aiChatNow();
		$title = trim((string)($data['title'] ?? '')) ?: self::NEW_CHAT_TITLE;
		$this->processQueries([[
			'function' => 'query',
			'query' => ['INSERT INTO [AICHAT-chats]', [
				'user_id' => $this->_aiChatUserId(),
				'title' => mb_substr($title, 0, 200),
				'model' => $this->_aiChatPickModel($data['model'] ?? null),
				'pinned' => 0,
				'privacy' => (isset($data['privacy']) ? filter_var($data['privacy'], FILTER_VALIDATE_BOOLEAN) : $this->_aiChatPrivacyDefault()) ? 1 : 0,
				'created' => $now,
				'updated' => $now,
			]]
		]]);
		$chat = $this->_aiChatGetChat($this->db->getInsertId());
		$this->setAPIResponse('success', 'Chat created', 200, $chat);
		return $chat;
	}

	/**
	 * A new chat with the messages up to and including $messageId; the original stays as it is. Both use the same files.
	 */
	public function _aiChatBranch($chatId, $messageId)
	{
		$chat = $this->_aiChatFindChat($chatId);
		if (!$chat) {
			return false;
		}
		$copy = [];
		$found = false;
		foreach ($this->_aiChatMessages($chatId) as $message) {
			// failed answers are left behind
			if (in_array($message['role'], ['user', 'assistant'], true)) {
				$copy[] = $message;
			}
			if ((int)$message['id'] === (int)$messageId) {
				$found = true;
				break;
			}
		}
		if (!$found || !$copy) {
			$this->setAPIResponse('error', 'Message not found', 404);
			return false;
		}
		$now = $this->_aiChatNow();
		$this->processQueries([[
			'function' => 'query',
			'query' => ['INSERT INTO [AICHAT-chats]', [
				'user_id' => $this->_aiChatUserId(),
				'title' => mb_substr((string)$chat['title'], 0, 190) . ' (branch)',
				'model' => $chat['model'],
				'pinned' => 0,
				'keep' => (int)$chat['keep'],
				'folder_id' => $chat['folder_id'] ?: null,
				// the setting of the original, also when that chat is from before privacy mode
				'privacy' => $this->_aiChatPrivate($chat) ? 1 : 0,
				'created' => $now,
				'updated' => $now,
			]]
		]]);
		$branchId = (int)$this->db->getInsertId();
		$summaryUntil = 0;
		foreach ($copy as $message) {
			$created = is_object($message['created']) ? $message['created']->format('Y-m-d H:i:s') : (string)$message['created'];
			$this->processQueries([[
				'function' => 'query',
				'query' => ['INSERT INTO [AICHAT-messages]', [
					'chat_id' => $branchId,
					'role' => $message['role'],
					'content' => $message['content'],
					'reasoning' => $message['reasoning'],
					'attachments' => $message['attachments'],
					'meta' => $message['meta'],
					'model' => $message['model'],
					'created' => $created,
				]]
			]]);
			if ((int)$message['id'] <= (int)($chat['summary_until'] ?? 0)) {
				$summaryUntil = (int)$this->db->getInsertId();
			}
		}
		if ($summaryUntil && (int)$messageId > (int)$chat['summary_until']) {
			// the summary covers only messages the branch has too; branched before its end, it is made again when needed
			$this->processQueries([['function' => 'query', 'query' => ['UPDATE [AICHAT-chats] SET', ['summary' => $chat['summary'], 'summary_until' => $summaryUntil], 'WHERE `id` = ?', $branchId]]]);
		}
		$branch = $this->_aiChatGetChat($branchId);
		$this->setAPIResponse('success', 'New chat made from here', 200, $branch);
		return $branch;
	}

	public function _aiChatUpdateChat($chatId, $data)
	{
		$chat = $this->_aiChatFindChat($chatId);
		if (!$chat) {
			return false;
		}
		$update = [];
		if (isset($data['title']) && trim((string)$data['title']) !== '') {
			$update['title'] = mb_substr(trim((string)$data['title']), 0, 200);
		}
		if (isset($data['pinned'])) {
			$update['pinned'] = filter_var($data['pinned'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
		}
		if (isset($data['model']) && $data['model'] !== '') {
			$update['model'] = mb_substr((string)$data['model'], 0, 200);
		}
		if (isset($data['keep'])) {
			$update['keep'] = filter_var($data['keep'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
		}
		if (isset($data['privacy'])) {
			$update['privacy'] = filter_var($data['privacy'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
		}
		if (array_key_exists('folder_id', $data)) {
			$folderId = (int)$data['folder_id'];
			if ($folderId && !$this->_aiChatFindFolder($folderId)) {
				return false;
			}
			$update['folder_id'] = $folderId ?: null;
			// a chat filed in a folder is meant to stay
			if ($folderId && !isset($data['keep'])) {
				$update['keep'] = 1;
			}
		}
		if ($update) {
			$this->processQueries([[
				'function' => 'query',
				'query' => ['UPDATE [AICHAT-chats] SET', $update, 'WHERE `id` = ?', (int)$chatId]
			]]);
		}
		$formatted = $this->_aiChatFormatChat(array_merge($chat, $update));
		$this->setAPIResponse('success', 'Chat updated', 200, $formatted);
		return $formatted;
	}

	public function _aiChatDeleteChat($chatId)
	{
		if (!$this->_aiChatFindChat($chatId)) {
			return false;
		}
		// an answer still being written for it stops instead of being stored in a deleted chat
		if ($this->_aiChatLiveState($chatId)) {
			@touch($this->_aiChatLiveFile($chatId, 'stop'));
		}
		$this->_aiChatDeleteChatRows([(int)$chatId]);
		$this->setAPIResponse('success', 'Chat deleted', 200);
		return true;
	}

	public function _aiChatDeleteAllChats()
	{
		$ids = array_map(function ($chat) {
			return $chat['id'];
		}, $this->_aiChatListChats());
		$this->_aiChatDeleteChatRows($ids);
		$this->_aiChatCleanupFiles(true);
		$this->processQueries([['function' => 'query', 'query' => ['DELETE FROM `AICHAT-folders` WHERE `user_id` = ?', $this->_aiChatUserId()]]]);
		$this->setAPIResponse('success', 'All chats deleted', 200);
		return true;
	}

	// Deletes chats, their messages and the files only those messages used (of the logged in user unless a user ID is given)
	private function _aiChatDeleteChatRows($chatIds, $userId = null)
	{
		if (!$chatIds) {
			return;
		}
		$userId = $userId ?? $this->_aiChatUserId();
		$fileIds = [];
		foreach ($chatIds as $chatId) {
			foreach ($this->_aiChatMessages($chatId) as $message) {
				foreach (json_decode($message['attachments'] ?: '[]', true) ?: [] as $attachment) {
					$fileIds[] = (int)$attachment['id'];
				}
			}
		}
		$this->processQueries([
			['function' => 'query', 'query' => ['DELETE FROM `AICHAT-messages` WHERE `chat_id` IN %in', $chatIds]],
			['function' => 'query', 'query' => ['DELETE FROM `AICHAT-chats` WHERE `id` IN %in AND `user_id` = ?', $chatIds, $userId]],
			// a deleted chat's public link stops working with it
			['function' => 'query', 'query' => ['DELETE FROM `AICHAT-shares` WHERE `chat_id` IN %in AND `user_id` = ?', $chatIds, $userId]],
		]);
		// a branch of a chat uses the same files: those stay until the last chat with them is gone
		$used = $this->_aiChatUsedFiles($userId);
		foreach (array_unique($fileIds) as $fileId) {
			if (!isset($used[$fileId])) {
				$this->_aiChatDeleteFile($fileId, $userId);
			}
		}
		$this->_aiChatCleanupFiles(false, $userId);
	}

	/** IDs of the files in this user's chats, as keys */
	private function _aiChatUsedFiles($userId)
	{
		$used = [];
		$rows = $this->processQueries([[
			'function' => 'fetchAll',
			'query' => ['SELECT m.`attachments` FROM `AICHAT-messages` m INNER JOIN `AICHAT-chats` c ON c.`id` = m.`chat_id` WHERE c.`user_id` = ? AND m.`attachments` != ?', $userId, '[]']
		]]) ?: [];
		foreach ($rows as $row) {
			foreach (json_decode($row['attachments'] ?: '[]', true) ?: [] as $attachment) {
				$used[(int)$attachment['id']] = true;
			}
		}
		return $used;
	}

	/**
	 * Removes this user's uploads that no message uses anymore (after edits, regenerates or uploads that were
	 * never sent). Fresh uploads get an hour, since they may still be waiting in the message box.
	 */
	private function _aiChatCleanupFiles($all = false, $userId = null)
	{
		$userId = $userId ?? $this->_aiChatUserId();
		$files = $this->processQueries([[
			'function' => 'fetchAll',
			'query' => ['SELECT `id`, `created` FROM `AICHAT-files` WHERE `user_id` = ?', $userId]
		]]) ?: [];
		if (!$files) {
			return;
		}
		$used = $all ? [] : $this->_aiChatUsedFiles($userId);
		$cutoff = gmdate('Y-m-d H:i:s', time() - 3600);
		foreach ($files as $file) {
			$created = is_object($file['created']) ? $file['created']->format('Y-m-d H:i:s') : (string)$file['created'];
			if (!isset($used[(int)$file['id']]) && ($all || $created < $cutoff)) {
				$this->_aiChatDeleteFile($file['id'], $userId);
			}
		}
	}

	/* ===================== folders ===================== */

	private function _aiChatFormatFolder($folder)
	{
		return [
			'id' => (int)$folder['id'],
			'name' => $folder['name'],
		];
	}

	private function _aiChatFindFolder($folderId)
	{
		$folder = $this->processQueries([[
			'function' => 'fetch',
			'query' => ['SELECT * FROM `AICHAT-folders` WHERE `id` = ? AND `user_id` = ?', (int)$folderId, $this->_aiChatUserId()]
		]]);
		if (!$folder) {
			$this->setAPIResponse('error', 'Folder not found', 404);
			return false;
		}
		return $folder;
	}

	private function _aiChatFolderName($data)
	{
		$name = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)($data['name'] ?? ''))), 0, 100);
		if ($name === '') {
			$this->setAPIResponse('error', 'Give the folder a name', 422);
			return false;
		}
		return $name;
	}

	public function _aiChatListFolders()
	{
		$folders = $this->processQueries([[
			'function' => 'fetchAll',
			'query' => ['SELECT * FROM `AICHAT-folders` WHERE `user_id` = ?', $this->_aiChatUserId()]
		]]) ?: [];
		$folders = array_map([$this, '_aiChatFormatFolder'], $folders);
		usort($folders, function ($a, $b) {
			return strnatcasecmp($a['name'], $b['name']);
		});
		return $folders;
	}

	public function _aiChatCreateFolder($data)
	{
		$name = $this->_aiChatFolderName($data);
		if ($name === false) {
			return false;
		}
		$this->processQueries([[
			'function' => 'query',
			'query' => ['INSERT INTO [AICHAT-folders]', [
				'user_id' => $this->_aiChatUserId(),
				'name' => $name,
				'created' => $this->_aiChatNow(),
			]]
		]]);
		$folder = ['id' => (int)$this->db->getInsertId(), 'name' => $name];
		$this->setAPIResponse('success', 'Folder created', 200, $folder);
		return $folder;
	}

	public function _aiChatUpdateFolder($folderId, $data)
	{
		$folder = $this->_aiChatFindFolder($folderId);
		$name = $folder ? $this->_aiChatFolderName($data) : false;
		if ($name === false) {
			return false;
		}
		$this->processQueries([[
			'function' => 'query',
			'query' => ['UPDATE [AICHAT-folders] SET', ['name' => $name], 'WHERE `id` = ?', (int)$folderId]
		]]);
		$folder = ['id' => (int)$folderId, 'name' => $name];
		$this->setAPIResponse('success', 'Folder renamed', 200, $folder);
		return $folder;
	}

	// The chats in it stay and move back to the main list
	public function _aiChatDeleteFolder($folderId)
	{
		if (!$this->_aiChatFindFolder($folderId)) {
			return false;
		}
		$this->processQueries([
			['function' => 'query', 'query' => ['UPDATE [AICHAT-chats] SET', ['folder_id' => null], 'WHERE `folder_id` = ? AND `user_id` = ?', (int)$folderId, $this->_aiChatUserId()]],
			['function' => 'query', 'query' => ['DELETE FROM `AICHAT-folders` WHERE `id` = ? AND `user_id` = ?', (int)$folderId, $this->_aiChatUserId()]],
		]);
		$this->setAPIResponse('success', 'Folder deleted', 200);
		return true;
	}

	/* ===================== files ===================== */

	private function _aiChatFileDir()
	{
		$dir = $this->root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'aichat';
		if (!is_dir($dir)) {
			mkdir($dir, 0750, true);
		}
		// Uploads are only served through the API (owner check); block direct web access on Apache
		if (!is_file($dir . DIRECTORY_SEPARATOR . '.htaccess')) {
			file_put_contents($dir . DIRECTORY_SEPARATOR . '.htaccess', "Require all denied\n");
		}
		return $dir;
	}

	private function _aiChatFileKind($name, $mime)
	{
		$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		if (isset(self::IMAGE_TYPES[$mime])) {
			return 'image';
		}
		if ($extension === 'pdf' || $mime === 'application/pdf') {
			return 'pdf';
		}
		if (in_array($extension, self::DOCUMENT_EXTENSIONS, true)) {
			return 'document';
		}
		if (in_array($extension, self::TEXT_EXTENSIONS, true) || strpos($mime, 'text/') === 0 || in_array($mime, ['application/json', 'application/xml', 'application/x-yaml'], true)) {
			return 'text';
		}
		return null;
	}

	public function _aiChatUpload($request)
	{
		if (!$this->config['AICHAT-uploads-include']) {
			$this->setAPIResponse('error', 'Uploads are turned off', 403);
			return false;
		}
		$files = $request->getUploadedFiles();
		$file = $files['file'] ?? null;
		if (!$file || $file->getError() !== UPLOAD_ERR_OK) {
			$this->setAPIResponse('error', 'Upload failed', 400);
			return false;
		}
		$maxBytes = max(1, (int)$this->config['AICHAT-maxUploadMB-include']) * 1024 * 1024;
		if ($file->getSize() > $maxBytes) {
			$this->setAPIResponse('error', 'File is larger than ' . (int)$this->config['AICHAT-maxUploadMB-include'] . ' MB', 413);
			return false;
		}
		// The name ends up in a download header, so no control characters or quotes
		$name = preg_replace('/[\x00-\x1F\x7F"]+/u', '', basename(str_replace('\\', '/', (string)$file->getClientFilename())));
		$name = mb_substr(trim($name), 0, 200) ?: 'file';
		$dir = $this->_aiChatFileDir();
		$stored = bin2hex(random_bytes(16));
		$path = $dir . DIRECTORY_SEPARATOR . $stored;
		$file->moveTo($path);
		// Trust the content, not the browser's claimed type
		$mime = (new finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream';
		if ($mime === 'text/plain' || $mime === 'application/octet-stream') {
			$claimed = $file->getClientMediaType();
			$mime = ($claimed && strpos($claimed, 'image/') !== 0) ? $claimed : $mime;
		}
		$kind = $this->_aiChatFileKind($name, $mime);
		if (!$kind) {
			unlink($path);
			$this->setAPIResponse('error', 'This file type is not supported. Use images, PDFs, Word, Excel, PowerPoint, OpenDocument or text/code files.', 415);
			return false;
		}
		if ($kind === 'image') {
			// photos can say where they were taken: only the picture itself is kept
			$bytes = file_get_contents($path);
			$stripped = AiChatImageMeta::strip($bytes, $mime);
			if ($stripped !== $bytes) {
				file_put_contents($path, $stripped);
				clearstatcache(true, $path);
			}
		}
		$this->processQueries([[
			'function' => 'query',
			'query' => ['INSERT INTO [AICHAT-files]', [
				'user_id' => $this->_aiChatUserId(),
				'name' => $name,
				'mime' => $mime,
				'size' => filesize($path),
				'path' => $stored,
				'created' => $this->_aiChatNow(),
			]]
		]]);
		$attachment = ['id' => (int)$this->db->getInsertId(), 'name' => $name, 'mime' => $mime, 'size' => filesize($path), 'kind' => $kind];
		$this->setAPIResponse('success', 'File uploaded', 200, $attachment);
		return $attachment;
	}

	public function _aiChatFindFile($fileId)
	{
		$file = $this->processQueries([[
			'function' => 'fetch',
			'query' => ['SELECT * FROM `AICHAT-files` WHERE `id` = ? AND `user_id` = ?', (int)$fileId, $this->_aiChatUserId()]
		]]);
		if (!$file || !preg_match('/^[a-f0-9]{32}$/', $file['path'])) {
			$this->setAPIResponse('error', 'File not found', 404);
			return false;
		}
		$file['fullPath'] = $this->_aiChatFileDir() . DIRECTORY_SEPARATOR . $file['path'];
		if (!is_file($file['fullPath'])) {
			$this->setAPIResponse('error', 'File not found', 404);
			return false;
		}
		return $file;
	}

	private function _aiChatDeleteFile($fileId, $userId = null)
	{
		$file = $this->processQueries([[
			'function' => 'fetch',
			'query' => ['SELECT * FROM `AICHAT-files` WHERE `id` = ? AND `user_id` = ?', (int)$fileId, $userId ?? $this->_aiChatUserId()]
		]]);
		if (!$file) {
			return;
		}
		$path = $this->_aiChatFileDir() . DIRECTORY_SEPARATOR . $file['path'];
		if (preg_match('/^[a-f0-9]{32}$/', $file['path']) && is_file($path)) {
			unlink($path);
		}
		$this->processQueries([['function' => 'query', 'query' => ['DELETE FROM `AICHAT-files` WHERE `id` = ?', (int)$fileId]]]);
	}

	private function _aiChatFileText($file)
	{
		return $this->fileTexts[(int)$file['id']] ?? ($this->fileTexts[(int)$file['id']] = $this->_aiChatReadFileText($file));
	}

	private function _aiChatReadFileText($file)
	{
		$kind = $this->_aiChatFileKind($file['name'], $file['mime']);
		try {
			if ($kind === 'pdf') {
				$text = (new \Smalot\PdfParser\Parser())->parseFile($file['fullPath'])->getText();
				if (mb_strlen(trim(preg_replace('/\s+/u', ' ', $text))) < 20) {
					return '[This PDF has no readable text. It is probably scanned or made of images, which are not sent along. Tell the user, and suggest a PDF with text or screenshots of the pages.]';
				}
			} elseif ($kind === 'document') {
				$text = $this->_aiChatDocumentText($file['fullPath'], strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)));
			} else {
				$text = file_get_contents($file['fullPath']);
				if (!mb_check_encoding($text, 'UTF-8')) {
					$text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
				}
			}
		} catch (\Throwable $e) {
			return '[Could not read ' . $file['name'] . ': ' . $e->getMessage() . ']';
		}
		if (mb_strlen($text) > self::MAX_FILE_TEXT) {
			$text = mb_substr($text, 0, self::MAX_FILE_TEXT) . "\n[... file shortened ...]";
		}
		return $text;
	}

	/**
	 * Text of a Word, Excel, PowerPoint or OpenDocument file. These are zip archives of XML; the XML is turned into
	 * text with plain string replacements (no XML parser, so no external entities): paragraphs and rows become
	 * lines, table and sheet cells are separated by tabs.
	 */
	private function _aiChatDocumentText($path, $extension)
	{
		$zip = new ZipArchive();
		if ($zip->open($path) !== true) {
			throw new RuntimeException('not a valid ' . $extension . ' file');
		}
		// read with a length limit, not by the size the zip claims (a crafted file can lie about it)
		$read = function ($name) use ($zip) {
			return (string)$zip->getFromName($name, self::MAX_DOCUMENT_XML);
		};
		// numbered parts (slide1, slide2, ..., slide10) in their real order
		$parts = function ($pattern) use ($zip) {
			$names = [];
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$name = $zip->getNameIndex($i);
				if (preg_match($pattern, $name, $match)) {
					$names[(int)$match[1]] = $name;
				}
			}
			ksort($names);
			return $names;
		};
		$text = '';
		switch ($extension) {
			case 'docx':
				foreach (['word/document.xml', 'word/footnotes.xml', 'word/endnotes.xml'] as $name) {
					// a cell's last paragraph ends with the cell, so the next cell follows on the same line
					$xml = preg_replace('#</w:p>\s*</w:tc>#', '</w:tc>', $read($name));
					$text .= $this->_aiChatXmlText($xml, ['</w:p>' => "\n", '</w:tr>' => "\n", '</w:tc>' => "\t", '<w:tab/>' => "\t", '<w:br/>' => "\n", '<w:cr/>' => "\n"]) . "\n";
				}
				break;
			case 'pptx':
				foreach ($parts('#^ppt/slides/slide(\d+)\.xml$#') as $number => $name) {
					$text .= '## Slide ' . $number . "\n" . trim($this->_aiChatXmlText($read($name), ['</a:p>' => "\n", '<a:br/>' => "\n", '</a:tc>' => "\t", '</a:tr>' => "\n"])) . "\n\n";
					$notes = trim($this->_aiChatXmlText($read('ppt/notesSlides/notesSlide' . $number . '.xml'), ['</a:p>' => "\n"]));
					if (trim($notes) !== '') {
						$text .= "Speaker notes:\n" . $notes . "\n\n";
					}
				}
				break;
			case 'xlsx':
				$strings = [];
				if (preg_match_all('#<si>(.*?)</si>#s', $read('xl/sharedStrings.xml'), $matches)) {
					foreach ($matches[1] as $item) {
						$strings[] = $this->_aiChatXmlText($item);
					}
				}
				preg_match_all('#<sheet\b[^>]*\bname="([^"]*)"#', $read('xl/workbook.xml'), $sheetNames);
				$index = 0;
				foreach ($parts('#^xl/worksheets/sheet(\d+)\.xml$#') as $name) {
					$text .= '## Sheet: ' . html_entity_decode($sheetNames[1][$index++] ?? basename($name, '.xml'), ENT_QUOTES | ENT_XML1, 'UTF-8') . "\n";
					// an empty row can be written as <row/>, which must not swallow the next row
					preg_match_all('#<row\b[^>]*(?<!/)>(.*?)</row>#s', $read($name), $rows);
					foreach ($rows[1] as $row) {
						$cells = [];
						preg_match_all('#<c\b([^>]*?)(?:/>|>(.*?)</c>)#s', $row, $found, PREG_SET_ORDER);
						foreach ($found as $cell) {
							$value = preg_match('#<v>(.*?)</v>#s', $cell[2] ?? '', $v) ? html_entity_decode($v[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : $this->_aiChatXmlText($cell[2] ?? '');
							if (preg_match('#\bt="s"#', $cell[1])) {
								$value = $strings[(int)$value] ?? '';
							} elseif ($value === '' && preg_match('#<f\b[^>]*>(.*?)</f>#s', $cell[2] ?? '', $formula)) {
								// a formula the file holds no result for
								$value = '=' . html_entity_decode($formula[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
							}
							// the cell's column (A, B, ..., AA) keeps empty cells in between in place
							$column = preg_match('#\br="([A-Z]+)\d+"#', $cell[1], $ref) ? array_reduce(str_split($ref[1]), function ($carry, $letter) {
								return $carry * 26 + ord($letter) - 64;
							}, 0) - 1 : count($cells);
							$cells[$column] = trim($value);
						}
						if ($cells) {
							$line = [];
							for ($i = 0; $i <= max(array_keys($cells)); $i++) {
								$line[] = $cells[$i] ?? '';
							}
							$text .= implode("\t", $line) . "\n";
						}
					}
					$text .= "\n";
				}
				break;
			default: // odt, ods, odp
				$xml = preg_replace('#</text:p>\s*</table:table-cell>#', '</table:table-cell>', $read('content.xml'));
				$count = 0;
				if ($extension === 'ods') {
					$xml = preg_replace_callback('#<table:table\b[^>]*\btable:name="([^"]*)"[^>]*>#', function ($match) {
						return "\n## Sheet: " . $match[1] . "\n";
					}, $xml);
				} elseif ($extension === 'odp') {
					// <draw:page-thumbnail> (in the speaker notes) is not a slide
					$xml = preg_replace_callback('#<draw:page(?=[\s>])[^>]*>#', function () use (&$count) {
						return "\n## Slide " . ++$count . "\n";
					}, $xml);
					$xml = preg_replace(['#<presentation:notes\b[^>]*>#', '#<text:page-number\b.*?</text:page-number>#s'], ["\nSpeaker notes:\n", ''], $xml);
				}
				$text = $this->_aiChatXmlText($xml, ['</text:p>' => "\n", '</text:h>' => "\n", '<text:tab/>' => "\t", '<text:line-break/>' => "\n", '<text:s/>' => ' ', '</table:table-cell>' => "\t", '</table:table-row>' => "\n", '</draw:page>' => "\n\n"]);
				// slides without notes still have an (empty) notes page
				$text = preg_replace('/Speaker notes:\s*(?=## Slide |\z)/', '', $text);
		}
		$zip->close();
		// no tabs at the end of a row, at most one empty line in a row
		return trim(preg_replace(["/[\t ]+\n/", "/\n{3,}/"], ["\n", "\n\n"], $text));
	}

	// XML to text: the given tags become line breaks or tabs first, then all tags go and entities are decoded
	private function _aiChatXmlText($xml, $replacements = [])
	{
		// line breaks may carry attributes (<w:br w:type="page"/>); tabs are left alone, since a <w:tab .../> with
		// attributes is a tab stop setting, not a tab in the text
		$xml = preg_replace('#<(\w+:(?:br|cr|s|line-break))\b[^>]*/>#', '<$1/>', (string)$xml);
		$text = strip_tags(strtr($xml, $replacements));
		return html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
	}

	/* ===================== conversation ===================== */

	/**
	 * The summary of older messages and the messages sent along with a question. Once a chat has more than "Messages
	 * Sent as Context" messages, the oldest are dropped "Messages Dropped at Once" at a time and, if switched on, folded
	 * into the summary. Dropping a block at a time keeps the start of the request the same for many questions, which
	 * servers with prompt caching charge less for. Returns [summary, messages].
	 */
	private function _aiChatHistory($chatId, $model, $preview = false)
	{
		$chat = $this->processQueries([[
			'function' => 'fetch',
			'query' => ['SELECT `summary`, `summary_until` FROM `AICHAT-chats` WHERE `id` = ?', (int)$chatId]
		]]) ?: [];
		// with summaries off, a summary made before is not sent anymore either
		$summary = $this->config['AICHAT-summarizeDropped'] ? trim((string)($chat['summary'] ?? '')) : '';
		$until = (int)($chat['summary_until'] ?? 0);
		$all = $this->_aiChatMessages($chatId);
		$history = [];
		foreach ($all as $index => $message) {
			if ((int)$message['id'] <= $until || !in_array($message['role'], ['user', 'assistant'], true)) {
				continue;
			}
			// a question that never got an answer (the AI failed or was stopped) is left out, otherwise the model
			// answers the old question along with the new one
			if ($message['role'] === 'user' && isset($all[$index + 1]) && $all[$index + 1]['role'] !== 'assistant') {
				continue;
			}
			$history[] = $message;
		}
		$limit = max(1, (int)$this->config['AICHAT-contextMessages'] ?: 40);
		if (count($history) <= $limit) {
			return [$summary, $history];
		}
		if ($preview) {
			// only looking: nothing is summarized or stored
			return [$summary, array_slice($history, -$limit)];
		}
		$block = min($limit, max(1, (int)$this->config['AICHAT-dropMessages'] ?: 20));
		$count = (int)ceil((count($history) - $limit) / $block) * $block;
		// the kept messages start with a question, not an answer
		while ($count < count($history) - 1 && $history[$count]['role'] !== 'user') {
			$count++;
		}
		$dropped = array_slice($history, 0, $count);
		if ($this->config['AICHAT-summarizeDropped']) {
			$this->_aiChatSendEvent(['type' => 'status', 'text' => 'Summarizing older messages...']);
			$newSummary = $this->_aiChatSummarize($summary, $dropped, $model);
			if ($newSummary === null) {
				// nothing is dropped until a summary works (tried again with the next question); until then the
				// latest messages go along as before
				return [$summary, array_slice($history, -$limit)];
			}
			$summary = $newSummary;
		}
		$this->processQueries([[
			'function' => 'query',
			'query' => ['UPDATE [AICHAT-chats] SET', ['summary' => $summary !== '' ? $summary : null, 'summary_until' => (int)end($dropped)['id']], 'WHERE `id` = ?', (int)$chatId]
		]]);
		return [$summary, array_slice($history, $count)];
	}

	/**
	 * Asks the chat model to fold messages into the summary so far; null when that fails
	 */
	private function _aiChatSummarize($summary, $messages, $model)
	{
		$conversation = '';
		foreach ($messages as $message) {
			$text = $this->_aiChatHide(trim((string)$message['content']), $message['role'] !== 'user');
			if (mb_strlen($text) > 3000) {
				$text = mb_substr($text, 0, 3000) . ' [...]';
			}
			$names = array_map(function ($attachment) {
				return $attachment['prompt'] ?? $attachment['name'];
			}, json_decode($message['attachments'] ?: '[]', true) ?: []);
			if ($names) {
				$text .= "\n[" . ($message['role'] === 'user' ? 'Attached: ' : 'Images created: ') . $this->_aiChatHide(implode(', ', $names), $message['role'] !== 'user') . ']';
			}
			$conversation .= strtoupper($message['role']) . ': ' . trim($text) . "\n\n";
		}
		[$code, $body, $error] = $this->_aiChatRequest('POST', 'chat/completions', [
			'model' => $model,
			'messages' => [
				['role' => 'system', 'content' => 'You keep a running summary of a conversation between a USER and an AI ASSISTANT. Combine the summary so far and the new messages into one updated summary. Keep what is needed to carry on the conversation: facts about the user and their setup, decisions, preferences, the names of files, commands and code that matter, and open questions. Leave out small talk. At most 300 words, in the language of the conversation. Answer with the summary only.' . ($this->privacyModel ? ' Copy placeholders such as SECRET_ab2cd3 or user-ab2cd3 exactly as written.' : '')],
				['role' => 'user', 'content' => ($summary !== '' ? "Summary so far:\n" . $this->_aiChatHide($summary, true) . "\n\n" : '') . "New messages:\n\n" . $conversation],
			],
			'max_tokens' => 2000,
		], max(30, (int)$this->config['AICHAT-requestTimeout']));
		$text = $body['choices'][0]['message']['content'] ?? null;
		// some reasoning models wrap their thinking in <think> tags
		$text = is_string($text) ? trim(preg_replace('/<think>.*?<\/think>/s', '', $text)) : '';
		if ($error || $text === '') {
			$this->setLoggerChannel('AI Chat')->warning('Could not summarize older messages: ' . ($error ?: 'empty answer'), ['model' => $model]);
			return null;
		}
		return mb_substr($text, 0, 8000);
	}

	/**
	 * A send that removes stored messages (edit, regenerate) from message $fromId on makes the summary wrong if it
	 * covered them; it is then made again from the start
	 */
	private function _aiChatResetSummary($chatId, $fromId)
	{
		$this->processQueries([[
			'function' => 'query',
			'query' => ['UPDATE [AICHAT-chats] SET', ['summary' => null, 'summary_until' => 0], 'WHERE `id` = ? AND `summary_until` >= ?', (int)$chatId, (int)$fromId]
		]]);
	}

	/**
	 * Builds the OpenAI "messages" array: system prompts and the summary of older messages, then the latest messages
	 * with their attachments
	 */
	private function _aiChatBuildMessages($chatId, $model, $preview = false)
	{
		$messages = [];
		[$summary, $history] = $this->_aiChatHistory($chatId, $model, $preview);
		// only the newest images go along again: each one costs tokens on every question, and Claude limits how many
		// images (and how large) one request may hold
		$setting = trim((string)($this->config['AICHAT-imageHistory'] ?? ''));
		$imagesLeft = $setting === '' ? 20 : max(0, (int)$setting);
		$sendImage = [];
		$newest = true;
		foreach (array_reverse($history) as $message) {
			if ($message['role'] !== 'user') {
				continue;
			}
			foreach (array_reverse(json_decode($message['attachments'] ?: '[]', true) ?: []) as $attachment) {
				if (($attachment['kind'] ?? '') === 'image' || preg_match('#^image/#', $attachment['mime'] ?? '')) {
					// the images of the question being asked always go along
					$sendImage[(int)$attachment['id']] = $newest || $imagesLeft-- > 0;
				}
			}
			$newest = false;
		}
		$system = trim($this->config['AICHAT-systemPrompt']);
		if ($this->config['AICHAT-fileNameHint']) {
			// the chat shows a Download button on every code block that saves it under this name
			$system = trim($system . "\n\n" . 'When a code block holds a whole file (a script, config or text file), put its file name after the language, like ```bash filename=backup.sh');
		}
		$personal = trim($this->_aiChatGetPrefs()['system_prompt'] ?? '');
		if ($personal !== '') {
			$system = trim($system . "\n\n" . 'Instructions from the user:' . "\n" . $personal);
		}
		if ($summary !== '') {
			$system = trim($system . "\n\n" . "Summary of the earlier part of this conversation (those messages are no longer shown to you):\n" . $summary);
		}
		if ($system !== '') {
			$messages[] = ['role' => 'system', 'content' => $system];
		}
		foreach ($history as $message) {
			$attachments = json_decode($message['attachments'] ?: '[]', true) ?: [];
			if ($message['role'] === 'user' && $attachments) {
				$parts = [];
				$text = (string)$message['content'];
				foreach ($attachments as $attachment) {
					$file = $this->_aiChatFindFile($attachment['id']);
					if (!$file) {
						$text .= "\n\n[Attachment " . $attachment['name'] . ' is no longer available]';
						continue;
					}
					if ($this->_aiChatFileKind($file['name'], $file['mime']) === 'image' && empty($sendImage[(int)$attachment['id']])) {
						$text .= "\n\n[Image " . $attachment['name'] . ' was shown earlier in this conversation and is no longer sent along]';
					} elseif ($this->_aiChatFileKind($file['name'], $file['mime']) === 'image' && filesize($file['fullPath']) > self::MAX_IMAGE_BYTES) {
						$text .= "\n\n[Image " . $attachment['name'] . ' was left out: it is larger than the AI server accepts]';
					} elseif ($this->_aiChatFileKind($file['name'], $file['mime']) === 'image') {
						$parts[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $file['mime'] . ';base64,' . base64_encode(AiChatImageMeta::strip(file_get_contents($file['fullPath']), $file['mime']))]];
					} else {
						$text .= "\n\n<file name=\"" . $file['name'] . "\">\n" . $this->_aiChatFileText($file) . "\n</file>";
					}
				}
				array_unshift($parts, ['type' => 'text', 'text' => $text]);
				$messages[] = ['role' => 'user', 'content' => $parts];
			} else {
				$content = (string)$message['content'];
				if ($message['role'] === 'assistant') {
					foreach ($attachments as $attachment) {
						$content .= "\n\n[Image created for the user: " . ($attachment['prompt'] ?? $attachment['name']) . ']';
					}
				}
				$messages[] = ['role' => $message['role'], 'content' => trim($content)];
			}
		}
		return $messages;
	}

	private function _aiChatInsertMessage($chatId, $role, $content, $attachments = [], $model = null, $reasoning = null, $meta = null)
	{
		$this->processQueries([[
			'function' => 'query',
			'query' => ['INSERT INTO [AICHAT-messages]', [
				'chat_id' => (int)$chatId,
				'role' => $role,
				'content' => $content,
				'reasoning' => $reasoning,
				'attachments' => json_encode(array_values($attachments)),
				'meta' => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
				'model' => $model,
				'created' => $this->_aiChatNow(),
			]]
		]]);
		$id = (int)$this->db->getInsertId();
		$this->processQueries([[
			'function' => 'query',
			'query' => ['UPDATE [AICHAT-chats] SET', ['updated' => $this->_aiChatNow()], 'WHERE `id` = ?', (int)$chatId]
		]]);
		$row = $this->processQueries([[
			'function' => 'fetch',
			'query' => ['SELECT * FROM `AICHAT-messages` WHERE `id` = ?', $id]
		]]);
		return $this->_aiChatFormatMessage($row);
	}

	/**
	 * Applies a send / edit / regenerate to the stored chat. Returns the new user message (or null for a regenerate).
	 */
	private function _aiChatPrepareTurn($chat, $data)
	{
		$chatId = (int)$chat['id'];
		$messages = $this->_aiChatMessages($chatId);
		if (!empty($data['regenerate'])) {
			// Drop the answer(s) after the last question and answer that question again
			$lastUser = null;
			foreach ($messages as $message) {
				if ($message['role'] === 'user') {
					$lastUser = (int)$message['id'];
				}
			}
			if ($lastUser === null) {
				throw new InvalidArgumentException('There is no question to answer again');
			}
			$this->processQueries([['function' => 'query', 'query' => ['DELETE FROM `AICHAT-messages` WHERE `chat_id` = ? AND `id` > ?', $chatId, $lastUser]]]);
			$this->_aiChatResetSummary($chatId, $lastUser + 1);
			return null;
		}
		$content = trim((string)($data['content'] ?? ''));
		$attachments = [];
		foreach ((array)($data['files'] ?? []) as $fileId) {
			$file = $this->_aiChatFindFile($fileId);
			if ($file) {
				$attachments[] = ['id' => (int)$file['id'], 'name' => $file['name'], 'mime' => $file['mime'], 'size' => (int)$file['size'], 'kind' => $this->_aiChatFileKind($file['name'], $file['mime'])];
			}
		}
		if ($content === '' && !$attachments) {
			throw new InvalidArgumentException('Type a message or add a file');
		}
		if (!empty($data['editFrom'])) {
			// Editing a question removes it and everything after it
			$this->processQueries([['function' => 'query', 'query' => ['DELETE FROM `AICHAT-messages` WHERE `chat_id` = ? AND `id` >= ?', $chatId, (int)$data['editFrom']]]]);
			$this->_aiChatResetSummary($chatId, (int)$data['editFrom']);
		}
		$message = $this->_aiChatInsertMessage($chatId, 'user', $content, $attachments);
		if (!empty($data['editFrom'])) {
			$this->_aiChatCleanupFiles();
		}
		return $message;
	}

	private function _aiChatSendEvent($event)
	{
		// The browser may be gone (page closed): the answer is still generated and stored, so writing here
		// only matters while someone is watching
		if (!connection_aborted()) {
			echo 'data: ' . json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
			flush();
		}
		if ($this->live !== null) {
			$this->_aiChatLiveTrack($event);
		}
	}

	/* ===================== answers that keep going without the browser ===================== */

	private function _aiChatLiveDir()
	{
		$dir = $this->_aiChatFileDir() . DIRECTORY_SEPARATOR . 'live';
		if (!is_dir($dir)) {
			@mkdir($dir, 0750, true);
		}
		return $dir;
	}

	private function _aiChatLiveFile($chatId, $type = 'json')
	{
		return $this->_aiChatLiveDir() . DIRECTORY_SEPARATOR . (int)$chatId . '.' . $type;
	}

	/**
	 * The answer being generated for a chat right now (also by another request), or null
	 */
	public function _aiChatLiveState($chatId)
	{
		$file = $this->_aiChatLiveFile($chatId);
		if (!is_file($file)) {
			return null;
		}
		$live = json_decode((string)@file_get_contents($file), true);
		if (!is_array($live) || time() - (int)($live['updated'] ?? 0) > self::LIVE_STALE_SECONDS) {
			@unlink($file);
			return null;
		}
		return $live;
	}

	private function _aiChatLiveStart($chatId)
	{
		@unlink($this->_aiChatLiveFile($chatId, 'stop'));
		$this->live = ['chatId' => (int)$chatId, 'answer' => '', 'reasoning' => '', 'status' => '', 'sources' => [], 'notices' => [], 'images' => [], 'tools' => [], 'approval' => null, 'started' => time(), 'updated' => time()];
		$this->_aiChatLiveWrite(true);
		// Also when the request ends in an unexpected way, the chat must not keep showing "answering"
		register_shutdown_function(function () use ($chatId) {
			$this->live = null;
			@unlink($this->_aiChatLiveFile($chatId));
			@unlink($this->_aiChatLiveFile($chatId, 'stop'));
			@unlink($this->_aiChatLiveFile($chatId, 'approve'));
		});
	}

	private function _aiChatLiveTrack($event)
	{
		switch ($event['type']) {
			case 'delta':
				$this->live['answer'] .= $event['content'];
				$this->live['status'] = '';
				break;
			case 'reasoning':
				$this->live['reasoning'] .= $event['content'];
				break;
			case 'status':
				$this->live['status'] = $event['text'];
				break;
			case 'sources':
				$this->live['sources'] = $event['sources'];
				break;
			case 'notice':
				$this->live['notices'] = $event['notices'];
				break;
			case 'image':
				$this->live['images'][] = $event['image'];
				$this->live['status'] = '';
				break;
			case 'tools':
				$this->live['tools'] = $event['tools'];
				break;
			case 'approval':
				$this->live['approval'] = $event['approval'];
				$this->live['status'] = '';
				break;
			default:
				return;
		}
		$this->_aiChatLiveWrite(in_array($event['type'], ['status', 'sources', 'notice', 'image', 'tools', 'approval'], true));
	}

	private function _aiChatLiveWrite($now = false)
	{
		// Text arrives in many small pieces; once a second is enough for someone following along
		if (!$now && microtime(true) - $this->liveWritten < 1) {
			return;
		}
		$this->liveWritten = microtime(true);
		$this->live['updated'] = time();
		$file = $this->_aiChatLiveFile($this->live['chatId']);
		if (@file_put_contents($file . '.tmp', json_encode($this->live, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false) {
			@rename($file . '.tmp', $file);
		}
	}

	/**
	 * True once the user pressed stop (from any page); checked at most twice a second
	 */
	private function _aiChatLiveStopRequested()
	{
		if ($this->live === null || microtime(true) - $this->liveStopChecked < 0.5) {
			return false;
		}
		$this->liveStopChecked = microtime(true);
		clearstatcache(true, $this->_aiChatLiveFile($this->live['chatId'], 'stop'));
		if (is_file($this->_aiChatLiveFile($this->live['chatId'], 'stop'))) {
			return true;
		}
		// keep the progress file fresh during long silent steps (thinking without output, slow servers)
		if (time() - (int)$this->live['updated'] >= 30) {
			$this->_aiChatLiveWrite(true);
		}
		return false;
	}

	/**
	 * Stop button: the request generating the answer sees this and stops, keeping what was written so far
	 */
	public function _aiChatStop($chatId)
	{
		if (!$this->_aiChatFindChat($chatId)) {
			return false;
		}
		if ($this->_aiChatLiveState($chatId)) {
			@touch($this->_aiChatLiveFile($chatId, 'stop'));
		}
		$this->setAPIResponse('success', 'Stopping the answer', 200);
		return true;
	}

	/* ===================== web search ===================== */

	public function _aiChatSearchEnabled()
	{
		return in_array($this->config['AICHAT-searchProvider-include'], ['searxng', 'brave', 'tavily', 'duckduckgo'], true);
	}

	/**
	 * Generic HTTP call for search and image servers: [httpCode, rawBody, errorText]
	 */
	private function _aiChatHttp($method, $url, $headers = [], $body = null, $timeout = 30)
	{
		$curl = curl_init($url);
		curl_setopt_array($curl, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_TIMEOUT => (int)$timeout,
			CURLOPT_SSL_VERIFYPEER => (bool)$this->config['AICHAT-verifySSL'],
			CURLOPT_SSL_VERIFYHOST => $this->config['AICHAT-verifySSL'] ? 2 : 0,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; Londerland AI Chat)',
		]);
		if ($method === 'POST') {
			curl_setopt($curl, CURLOPT_POST, true);
			curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
		}
		$raw = curl_exec($curl);
		$code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
		if ($raw === false) {
			return [0, null, curl_error($curl) ?: 'Could not reach ' . parse_url($url, PHP_URL_HOST)];
		}
		if ($code < 200 || $code >= 300) {
			return [$code, $raw, $this->_aiChatUpstreamError(json_decode($raw, true), $raw, $code)];
		}
		return [$code, $raw, null];
	}

	/**
	 * Searches the web with the configured provider: [results, errorText], results are [title, url, snippet]
	 */
	public function _aiChatWebSearch($query)
	{
		$provider = $this->config['AICHAT-searchProvider-include'];
		$count = min(10, max(1, (int)$this->config['AICHAT-searchResults'] ?: 5));
		$key = trim($this->config['AICHAT-searchApiKey']);
		switch ($provider) {
			case 'searxng':
				$base = rtrim(trim($this->config['AICHAT-searchUrl']), '/');
				if ($base === '') {
					return [[], 'No SearXNG address is configured'];
				}
				[$code, $raw, $error] = $this->_aiChatHttp('GET', $base . '/search?' . http_build_query(['q' => $query, 'format' => 'json', 'safesearch' => 1]), ['Accept: application/json']);
				break;
			case 'brave':
				[$code, $raw, $error] = $this->_aiChatHttp('GET', 'https://api.search.brave.com/res/v1/web/search?' . http_build_query(['q' => $query, 'count' => $count]), ['Accept: application/json', 'X-Subscription-Token: ' . $key]);
				break;
			case 'tavily':
				[$code, $raw, $error] = $this->_aiChatHttp('POST', 'https://api.tavily.com/search', ['Content-Type: application/json', 'Authorization: Bearer ' . $key], json_encode(['query' => $query, 'max_results' => $count]));
				break;
			case 'duckduckgo':
				[$code, $raw, $error] = $this->_aiChatHttp('POST', 'https://html.duckduckgo.com/html/', ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['q' => $query]));
				break;
			default:
				return [[], 'Web search is not configured'];
		}
		if ($error) {
			return [[], 'Web search failed: ' . $error];
		}
		return [array_slice($this->_aiChatParseSearchResults($provider, $raw), 0, $count), null];
	}

	public function _aiChatParseSearchResults($provider, $raw)
	{
		$results = [];
		$add = function ($title, $url, $snippet) use (&$results) {
			$url = trim((string)$url);
			if (!preg_match('#^https?://#i', $url)) {
				return;
			}
			$results[] = [
				'title' => mb_substr(trim(html_entity_decode(strip_tags((string)$title))) ?: $url, 0, 200),
				'url' => $url,
				'snippet' => mb_substr(trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string)$snippet)))), 0, 600),
			];
		};
		if ($provider === 'duckduckgo') {
			$dom = new DOMDocument();
			libxml_use_internal_errors(true);
			$dom->loadHTML('<?xml encoding="UTF-8">' . $raw);
			libxml_clear_errors();
			$xpath = new DOMXPath($dom);
			foreach ($xpath->query("//div[contains(concat(' ', normalize-space(@class), ' '), ' result ')]") as $node) {
				$link = $xpath->query(".//a[contains(@class, 'result__a')]", $node)->item(0);
				if (!$link) {
					continue;
				}
				$href = $link->getAttribute('href');
				// Result links go through a DuckDuckGo redirect that carries the real address in "uddg"
				parse_str((string)parse_url($href, PHP_URL_QUERY), $params);
				$url = $params['uddg'] ?? (strpos($href, '//') === 0 ? 'https:' . $href : $href);
				if (strpos($url, 'duckduckgo.com/y.js') !== false) {
					continue; // advertisement
				}
				$snippet = $xpath->query(".//*[contains(@class, 'result__snippet')]", $node)->item(0);
				$add($link->textContent, $url, $snippet ? $snippet->textContent : '');
			}
			return $results;
		}
		$json = json_decode((string)$raw, true) ?: [];
		$items = $provider === 'brave' ? ($json['web']['results'] ?? []) : ($json['results'] ?? []);
		foreach ($items as $item) {
			$add($item['title'] ?? '', $item['url'] ?? '', $item['content'] ?? ($item['description'] ?? ($item['snippet'] ?? '')));
		}
		return $results;
	}

	/**
	 * Asks the chat model for a good search query for the latest question; falls back to the question itself
	 */
	private function _aiChatSearchQuery($chatId, $model)
	{
		$history = array_slice($this->_aiChatMessages($chatId), -5);
		$question = '';
		$context = '';
		foreach ($history as $message) {
			$context .= strtoupper($message['role']) . ': ' . mb_substr($this->_aiChatHide((string)$message['content'], $message['role'] !== 'user'), 0, 800) . "\n";
			if ($message['role'] === 'user') {
				$question = (string)$message['content'];
			}
		}
		[$code, $body, $error] = $this->_aiChatRequest('POST', 'chat/completions', [
			'model' => $model,
			'messages' => [
				['role' => 'system', 'content' => 'You write web search queries. Today is ' . gmdate('Y-m-d') . '. Read the conversation and write one short search engine query (at most 12 words) that finds what the last USER message needs. Answer with the query only.'],
				['role' => 'user', 'content' => $context],
			],
			'max_tokens' => 40,
		], 30, false);
		$query = is_string($body['choices'][0]['message']['content'] ?? null) ? $body['choices'][0]['message']['content'] : '';
		$query = trim(preg_replace('/<think>.*?<\/think>/s', '', $query));
		$query = trim(strtok($query, "\n"), " \t\"'`");
		if ($error || $query === '') {
			$query = $this->_aiChatHide(trim(preg_replace('/\s+/', ' ', $question)));
		}
		return mb_substr($this->_aiChatSearchWords($query), 0, 200);
	}

	// Numbered results for the model; numbering continues across searches so [n] stays unique in one answer
	private function _aiChatFormatResults($results, $offset)
	{
		if (!$results) {
			return 'No results found.';
		}
		$lines = [];
		foreach ($results as $index => $result) {
			$lines[] = '[' . ($offset + $index + 1) . '] ' . $result['title'] . "\nURL: " . $result['url'] . "\n" . $result['snippet'];
		}
		return implode("\n\n", $lines);
	}

	/* ===================== reading web pages ===================== */

	/**
	 * IP addresses a host name points to (or the address itself when the host is one)
	 */
	private function _aiChatResolveHost($host)
	{
		$host = trim($host, '[]');
		if (filter_var($host, FILTER_VALIDATE_IP)) {
			return [$host];
		}
		$ips = [];
		foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
			$ips[] = $record['ip'] ?? ($record['ipv6'] ?? null);
		}
		$ips = array_merge($ips, @gethostbynamel($host) ?: []);
		return array_values(array_unique(array_filter($ips)));
	}

	private function _aiChatPublicIp($ip)
	{
		// IPv4 addresses written as IPv6 (::ffff:10.0.0.1) are checked as IPv4
		if (stripos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			$ip = substr($ip, 7);
		}
		if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
			return false;
		}
		// Ranges PHP does not count as private or reserved: carrier-grade NAT and IPv6 unique local / link local
		$packed = inet_pton($ip);
		if (strlen($packed) === 4) {
			return !(ord($packed[0]) === 100 && (ord($packed[1]) & 0xC0) === 64);
		}
		return !((ord($packed[0]) & 0xFE) === 0xFC || (ord($packed[0]) === 0xFE && (ord($packed[1]) & 0xC0) === 0x80));
	}

	/**
	 * Reads a web page and returns [title, finalUrl, text, kind]; throws RuntimeException with a message for the model.
	 * The page is downloaded directly first. When that gives (almost) no text, a "turn on JavaScript" message or an
	 * error, and the admin set up a JavaScript reader, the page is read again in a browser that runs its scripts.
	 */
	private function _aiChatFetchPage($url)
	{
		if (!$this->_aiChatRendererEnabled()) {
			return $this->_aiChatFetchDirect($url);
		}
		$page = null;
		$failure = null;
		try {
			$page = $this->_aiChatFetchDirect($url);
			if (!$this->_aiChatNeedsBrowser($page)) {
				return $page;
			}
		} catch (RuntimeException $e) {
			if ($e->getCode() === self::FETCH_REFUSED) {
				throw $e;
			}
			$failure = $e;
		}
		$this->_aiChatSendEvent(['type' => 'status', 'text' => 'Opening ' . (parse_url($url, PHP_URL_HOST) ?: $url) . ' in a browser']);
		try {
			$rendered = $this->_aiChatFetchRendered($url);
		} catch (RuntimeException $e) {
			if ($page) {
				$page[2] .= "\n\n[This page looked empty, so it was also opened in a browser to run its JavaScript, which failed: " . $e->getMessage() . ']';
				return $page;
			}
			throw new RuntimeException($failure->getMessage() . '. Reading it in a browser failed too: ' . $e->getMessage());
		}
		// a reader that also found nothing better: keep what the direct download gave
		return $page && mb_strlen($rendered[2]) <= mb_strlen($page[2]) ? $page : $rendered;
	}

	public function _aiChatRendererEnabled()
	{
		return in_array($this->config['AICHAT-renderer'] ?? 'none', ['browserless', 'jina'], true);
	}

	// A web page whose text is too short, or that asks for JavaScript, was most likely built by scripts
	private function _aiChatNeedsBrowser($page)
	{
		if (($page[3] ?? '') !== 'html') {
			return false;
		}
		$length = mb_strlen($page[2]);
		return $length < self::MIN_PAGE_TEXT
			|| ($length < 3000 && preg_match('/(enable|turn on|activate|requires?|needs?) (your )?javascript|javascript (is )?(disabled|required|needed)|without javascript/i', $page[2]));
	}

	/**
	 * Reads a page with the JavaScript reader the admin chose: [title, finalUrl, text, 'html']
	 */
	public function _aiChatFetchRendered($url)
	{
		$key = trim((string)$this->config['AICHAT-rendererKey']);
		$base = rtrim(trim((string)$this->config['AICHAT-rendererUrl']), '/');
		if ($this->config['AICHAT-renderer'] === 'jina') {
			$headers = ['Accept: application/json', 'X-Timeout: 30'];
			if ($key !== '') {
				$headers[] = 'Authorization: Bearer ' . $key;
			}
			[$code, $raw, $error] = $this->_aiChatHttp('GET', ($base !== '' ? $base : 'https://r.jina.ai') . '/' . $url, $headers, null, 60);
			if ($error) {
				throw new RuntimeException($this->_aiChatReaderError('Jina Reader', $error));
			}
			$data = json_decode((string)$raw, true)['data'] ?? null;
			if (!is_array($data)) {
				// an older or self-hosted reader answers with plain text
				return [$url, $url, trim(mb_substr((string)$raw, 0, self::MAX_FETCH_BYTES)), 'html'];
			}
			$title = trim(preg_replace('/\s+/', ' ', (string)($data['title'] ?? ''))) ?: $url;
			return [mb_substr($title, 0, 200), (string)($data['url'] ?? '') ?: $url, trim((string)($data['content'] ?? '')), 'html'];
		}
		if ($base === '') {
			throw new RuntimeException('No Browserless address is configured');
		}
		$request = [
			'url' => $url,
			'gotoOptions' => ['waitUntil' => 'networkidle2', 'timeout' => 25000],
			// Many pages fill themselves in a few seconds after loading (timers, data from a database): wait up to 10
			// seconds for an amount of text, then take what the page shows
			'waitForFunction' => ['fn' => '() => document.body && document.body.innerText.trim().length > ' . self::MIN_PAGE_TEXT, 'polling' => 500, 'timeout' => 10000],
			// what the browser has when a wait runs out, also when the page never goes quiet
			'bestAttempt' => true,
			'rejectResourceTypes' => ['image', 'media', 'font'],
		];
		if (!$this->config['AICHAT-fetchAllowPrivate']) {
			// The browser follows redirects and loads parts of the page by itself, so it is told not to open local and
			// private addresses written as such (a name that leads to one is not caught: see the README)
			$request['rejectRequestPattern'] = ['^[a-z]+://(localhost|[^/]*\.local|127\.|10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.|169\.254\.|100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.|0\.|\[(::1|f[cd]|fe[89ab]))'];
		}
		[$code, $raw, $error] = $this->_aiChatHttp('POST', $base . '/content' . ($key !== '' ? '?token=' . rawurlencode($key) : ''), ['Content-Type: application/json', 'Accept: text/html'], json_encode($request), 60);
		if ($error) {
			throw new RuntimeException($this->_aiChatReaderError('Browserless', $error));
		}
		// When the page cannot be opened (or was blocked above) the browser shows its own "This site can't be reached"
		// page, which is not the page's text
		if (strpos((string)$raw, 'id="main-frame-error"') !== false) {
			throw new RuntimeException('The browser could not open ' . $url . (preg_match('/net::(ERR_[A-Z_]+)|\b(ERR_[A-Z_]+)/', (string)$raw, $match) ? ' (' . ($match[1] ?: $match[2]) . ')' : ''));
		}
		$page = $this->_aiChatPageText($url, 'text/html', substr((string)$raw, 0, self::MAX_FETCH_BYTES));
		$page[3] = 'html';
		return $page;
	}

	// "Browserless answered 401: ..." or "Browserless: Failed to connect ..." (_aiChatHttp words errors for the AI server)
	private function _aiChatReaderError($reader, $error)
	{
		return strpos($error, 'AI server answered') === 0 ? $reader . substr($error, strlen('AI server')) : $reader . ': ' . $error;
	}

	/**
	 * Downloads a web page and returns [title, finalUrl, text, kind]; throws RuntimeException with a message for the model
	 */
	private function _aiChatFetchDirect($url)
	{
		$allowPrivate = (bool)$this->config['AICHAT-fetchAllowPrivate'];
		// Redirects are followed by hand so every hop gets the address check
		for ($hop = 0; $hop < 6; $hop++) {
			$parts = parse_url($url);
			$scheme = strtolower($parts['scheme'] ?? '');
			$host = $parts['host'] ?? '';
			if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
				throw new RuntimeException('Only http and https links can be read: ' . $url, self::FETCH_REFUSED);
			}
			$port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
			$ips = $this->_aiChatResolveHost($host);
			if (!$ips) {
				throw new RuntimeException('Could not find the server ' . $host, self::FETCH_REFUSED);
			}
			if (!$allowPrivate) {
				foreach ($ips as $ip) {
					if (!$this->_aiChatPublicIp($ip)) {
						throw new RuntimeException('Reading pages on local or private addresses (' . $host . ') is turned off by the admin', self::FETCH_REFUSED);
					}
				}
			}
			$body = '';
			$tooBig = false;
			$curl = curl_init($url);
			curl_setopt_array($curl, [
				CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml,text/plain,application/json,application/pdf;q=0.9,*/*;q=0.5', 'Accept-Language: en,*;q=0.5'],
				CURLOPT_CONNECTTIMEOUT => 15,
				CURLOPT_TIMEOUT => 30,
				CURLOPT_SSL_VERIFYPEER => (bool)$this->config['AICHAT-verifySSL'],
				CURLOPT_SSL_VERIFYHOST => $this->config['AICHAT-verifySSL'] ? 2 : 0,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
				CURLOPT_ENCODING => '',
				CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; Londerland AI Chat)',
				// Connect to the address that was checked, so DNS cannot point somewhere else in between
				CURLOPT_RESOLVE => [trim($host, '[]') . ':' . $port . ':' . (strpos($ips[0], ':') !== false ? '[' . $ips[0] . ']' : $ips[0])],
				CURLOPT_WRITEFUNCTION => function ($curl, $chunk) use (&$body, &$tooBig) {
					$body .= $chunk;
					if (strlen($body) > self::MAX_FETCH_BYTES) {
						$tooBig = true;
						return 0;
					}
					return strlen($chunk);
				},
			]);
			$ok = curl_exec($curl);
			$code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
			$type = strtolower((string)curl_getinfo($curl, CURLINFO_CONTENT_TYPE));
			$location = (string)curl_getinfo($curl, CURLINFO_REDIRECT_URL);
			if ($ok === false && !$tooBig) {
				throw new RuntimeException('Could not read ' . $url . ': ' . (curl_error($curl) ?: 'no answer'));
			}
			if ($code >= 300 && $code < 400 && $location !== '') {
				$url = $location;
				continue;
			}
			if ($code < 200 || $code >= 300) {
				throw new RuntimeException('The page ' . $url . ' answered with HTTP ' . $code);
			}
			return $this->_aiChatPageText($url, $type, $body);
		}
		throw new RuntimeException('Too many redirects for ' . $url);
	}

	/**
	 * Turns a downloaded page into [title, url, text, kind] (kind: html, pdf or text)
	 */
	private function _aiChatPageText($url, $type, $body)
	{
		$isPdf = strpos($type, 'application/pdf') !== false || strncmp($body, '%PDF', 4) === 0;
		$isHtml = !$isPdf && (strpos($type, 'html') !== false || ($type === '' && preg_match('/^\s*(<!doctype html|<html)/i', $body)));
		if ($isPdf) {
			try {
				$text = (new \Smalot\PdfParser\Parser())->parseContent($body)->getText();
			} catch (\Throwable $e) {
				throw new RuntimeException('Could not read the PDF ' . $url . ': ' . $e->getMessage());
			}
			return [basename((string)parse_url($url, PHP_URL_PATH)) ?: $url, $url, trim($text), 'pdf'];
		}
		if (!$isHtml) {
			if ($type !== '' && !preg_match('#^text/|json|xml|javascript|yaml|csv#', $type)) {
				throw new RuntimeException('The page ' . $url . ' is not text (' . $type . ')');
			}
			if (!mb_check_encoding($body, 'UTF-8')) {
				$body = mb_convert_encoding($body, 'UTF-8', 'Windows-1252');
			}
			return [$url, $url, trim($body), 'text'];
		}
		$dom = new DOMDocument();
		libxml_use_internal_errors(true);
		// Pages without a charset are read as UTF-8 instead of the libxml default (Latin-1)
		$dom->loadHTML((preg_match('/<meta[^>]+charset/i', substr($body, 0, 4096)) ? '' : '<?xml encoding="UTF-8">') . $body);
		libxml_clear_errors();
		$xpath = new DOMXPath($dom);
		$title = trim(preg_replace('/\s+/', ' ', (string)($xpath->query('//title')->item(0)->textContent ?? ''))) ?: $url;
		foreach (iterator_to_array($xpath->query('//script|//style|//noscript|//template|//svg|//iframe|//form|//nav|//header|//footer|//aside|//*[@hidden]|//*[@aria-hidden="true"]')) as $node) {
			$node->parentNode->removeChild($node);
		}
		// The main content when the page marks it, otherwise the whole body
		$root = $xpath->query('//main')->item(0) ?: ($xpath->query('//article')->item(0) ?: ($xpath->query('//body')->item(0) ?: $dom->documentElement));
		$text = $root ? $this->_aiChatNodeText($root) : '';
		$text = preg_replace("/[ \t]+\n/", "\n", $text);
		$text = trim(preg_replace("/\n{3,}/", "\n\n", $text));
		return [mb_substr($title, 0, 200), $url, $text, 'html'];
	}

	// Plain text of an HTML element, keeping headings, list items, paragraphs and table rows on their own lines
	private function _aiChatNodeText($node)
	{
		if ($node->nodeType === XML_TEXT_NODE) {
			return preg_replace('/\s+/', ' ', $node->textContent);
		}
		if ($node->nodeType !== XML_ELEMENT_NODE) {
			return '';
		}
		$name = strtolower($node->nodeName);
		if ($name === 'br') {
			return "\n";
		}
		if ($name === 'pre') {
			return "\n```\n" . rtrim($node->textContent) . "\n```\n";
		}
		$text = '';
		foreach ($node->childNodes as $child) {
			$text .= $this->_aiChatNodeText($child);
		}
		if (preg_match('/^h([1-6])$/', $name, $level)) {
			return "\n\n" . str_repeat('#', (int)$level[1]) . ' ' . trim($text) . "\n\n";
		}
		if ($name === 'li') {
			return "\n- " . trim($text);
		}
		if (in_array($name, ['td', 'th'], true)) {
			return trim($text) . ' | ';
		}
		if (in_array($name, ['p', 'div', 'section', 'article', 'main', 'ul', 'ol', 'table', 'tr', 'blockquote', 'dl', 'dt', 'dd', 'figure', 'figcaption', 'details', 'summary'], true)) {
			return "\n" . trim($text) . "\n";
		}
		return $text;
	}

	/* ===================== image generation ===================== */

	public function _aiChatImagesEnabled()
	{
		return (bool)$this->config['AICHAT-images-include'];
	}

	/**
	 * Creates an image with the OpenAI-compatible /images/generations endpoint and stores it as a file of this user
	 */
	private function _aiChatGenerateImage($prompt)
	{
		$base = trim($this->config['AICHAT-imageBaseUrl']) ?: trim($this->config['AICHAT-baseUrl']);
		$key = trim($this->config['AICHAT-imageApiKey']) ?: trim($this->config['AICHAT-apiKey']);
		$headers = ['Content-Type: application/json', 'Accept: application/json'];
		if ($key !== '') {
			$headers[] = 'Authorization: Bearer ' . $key;
		}
		$request = ['prompt' => mb_substr($prompt, 0, 4000), 'n' => 1];
		if (trim($this->config['AICHAT-imageModel']) !== '') {
			$request['model'] = trim($this->config['AICHAT-imageModel']);
		}
		if (trim($this->config['AICHAT-imageSize']) !== '') {
			$request['size'] = trim($this->config['AICHAT-imageSize']);
		}
		[$code, $raw, $error] = $this->_aiChatHttp('POST', rtrim($base, '/') . '/images/generations', $headers, json_encode($request), max(60, (int)$this->config['AICHAT-requestTimeout']));
		if ($error) {
			throw new RuntimeException('Image generation failed: ' . $error);
		}
		$data = json_decode($raw, true)['data'][0] ?? [];
		if (!empty($data['b64_json'])) {
			$bytes = base64_decode($data['b64_json'], true);
		} elseif (!empty($data['url'])) {
			// Some servers (dall-e-*) answer with a temporary link: keep a copy, the link expires
			[$code, $bytes, $error] = $this->_aiChatHttp('GET', $data['url'], [], null, 60);
			if ($error) {
				throw new RuntimeException('Could not download the created image: ' . $error);
			}
		} else {
			throw new RuntimeException('The image server returned no image');
		}
		$stored = bin2hex(random_bytes(16));
		$path = $this->_aiChatFileDir() . DIRECTORY_SEPARATOR . $stored;
		file_put_contents($path, $bytes);
		$mime = (new finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream';
		if (!isset(self::IMAGE_TYPES[$mime])) {
			unlink($path);
			throw new RuntimeException('The image server returned something that is not an image');
		}
		$name = 'image-' . gmdate('Ymd-His') . '.' . self::IMAGE_TYPES[$mime];
		$this->processQueries([[
			'function' => 'query',
			'query' => ['INSERT INTO [AICHAT-files]', [
				'user_id' => $this->_aiChatUserId(),
				'name' => $name,
				'mime' => $mime,
				'size' => filesize($path),
				'path' => $stored,
				'created' => $this->_aiChatNow(),
			]]
		]]);
		return [
			'id' => (int)$this->db->getInsertId(),
			'name' => $name,
			'mime' => $mime,
			'size' => filesize($path),
			'kind' => 'image',
			'prompt' => mb_substr($this->privacy ? $this->privacy->reveal($data['revised_prompt'] ?? $prompt) : ($data['revised_prompt'] ?? $prompt), 0, 1000),
		];
	}

	/* ===================== privacy mode ===================== */

	/** Privacy mode for this user's new chats: their own choice, else the admin's */
	private function _aiChatPrivacyDefault()
	{
		if ($this->privacyDefault === null) {
			$own = $this->_aiChatGetPrefs()['privacy'];
			$this->privacyDefault = $own === null ? filter_var($this->config['AICHAT-privacyDefault'] ?? false, FILTER_VALIDATE_BOOLEAN) : $own === 'on';
		}
		return $this->privacyDefault;
	}

	private function _aiChatPrivate($chat)
	{
		return isset($chat['privacy']) ? (bool)(int)$chat['privacy'] : $this->_aiChatPrivacyDefault();
	}

	/** What the chat window needs: the admin's default and the models that always get the real values */
	public function _aiChatPrivacyInfo($models)
	{
		return [
			'default' => filter_var($this->config['AICHAT-privacyDefault'] ?? false, FILTER_VALIDATE_BOOLEAN),
			'skip' => array_values(array_filter($models, [$this, '_aiChatPrivacySkips'])),
		];
	}

	public function _aiChatPrivacySkips($model)
	{
		$skip = $this->_aiChatSplitList($this->config['AICHAT-privacySkipModels'] ?? '');
		return $skip && $model && $this->_aiChatModelAllowed($model, $skip);
	}

	/**
	 * Turns privacy mode on for this request when the chat has it on. Reads everything the user wrote and attached
	 * first, so a password from one message is also recognised in another.
	 */
	private function _aiChatPrivacyStart($chat, $model)
	{
		$this->privacy = null;
		$this->privacyModel = false;
		if (!$this->_aiChatPrivate($chat)) {
			return;
		}
		$prefs = $this->_aiChatGetPrefs();
		$words = function ($name) use ($prefs) {
			return array_merge(AiChatPrivacy::words($this->config['AICHAT-' . $name] ?? ''), AiChatPrivacy::words($prefs[$name === 'privacyAlways' ? 'privacy_always' : 'privacy_never']));
		};
		$serverKey = trim((string)($this->config['londerlandHash'] ?? '')) ?: bin2hex(random_bytes(16));
		$this->privacy = new AiChatPrivacy(hash_hmac('sha256', 'aichat-privacy-' . (int)$chat['id'], $serverKey), $this->_aiChatPrivacyKnown(), $words('privacyAlways'), $words('privacyNever'));
		$this->privacyModel = !$this->_aiChatPrivacySkips($model);
		$this->privacyUserTexts = [];
		foreach ($this->_aiChatMessages($chat['id']) as $message) {
			$this->privacy->learn($message['content'], $message['role'] !== 'user');
			if ($message['role'] !== 'user') {
				continue;
			}
			$this->privacyUserTexts[] = (string)$message['content'];
			foreach (json_decode($message['attachments'] ?: '[]', true) ?: [] as $attachment) {
				if (($attachment['kind'] ?? '') !== 'image' && ($file = $this->_aiChatFindFile($attachment['id']))) {
					$this->privacy->learn($this->_aiChatFileText($file));
				}
			}
		}
	}

	/** Names, addresses and keys Londerland itself knows */
	private function _aiChatPrivacyKnown()
	{
		$known = ['user' => [], 'domain' => [], 'host' => [], 'secret' => [], 'ip' => [$this->userIP()]];
		foreach ($this->processQueries([['function' => 'fetchAll', 'query' => 'SELECT `username` FROM `users`']]) ?: [] as $user) {
			$known['user'][] = $user['username'];
		}
		// the address Londerland is opened with; other sites under Tabs can be anyone's (youtube.com)
		$known['domain'][] = AiChatPrivacy::ownDomain($_SERVER['HTTP_HOST'] ?? '');
		foreach ($this->processQueries([['function' => 'fetchAll', 'query' => 'SELECT `url`, `url_local` FROM `tabs`']]) ?: [] as $tab) {
			foreach ([$tab['url'], $tab['url_local']] as $url) {
				$host = strtolower((string)parse_url((string)$url, PHP_URL_HOST));
				if (preg_match('/^[a-z0-9\-.]+\.(?:lan|local|home|internal|intranet|localdomain|home\.arpa)$/', $host)) {
					$known['host'][] = $host;
				}
			}
		}
		foreach ($this->config as $name => $value) {
			if (is_string($value) && $value !== '' && preg_match('/(?:password|token|secret|api-?key|key|hash|londerlandAPI)$/i', (string)$name)) {
				$known['secret'][] = $value;
				$plain = @$this->decrypt($value);
				if (is_string($plain) && preg_match('/^[\x20-\x7E]+$/', $plain)) {
					$known['secret'][] = $plain;
				}
			}
		}
		if ($this->_aiChatTableExists('known_devices')) {
			foreach ($this->processQueries([['function' => 'fetchAll', 'query' => ['SELECT DISTINCT `ip` FROM `known_devices` WHERE `user_id` = ?', $this->_aiChatUserId()]]]) ?: [] as $device) {
				$known['ip'][] = $device['ip'];
			}
		}
		return array_map(function ($values) {
			return array_filter(array_map('strval', $values), 'strlen');
		}, $known);
	}

	// A text on its way to the chat model
	private function _aiChatHide($text, $byAi = false)
	{
		return $this->privacyModel ? $this->privacy->hide($text, $byAi) : $text;
	}

	// A text from the chat model
	private function _aiChatReveal($text)
	{
		return $this->privacyModel ? $this->privacy->reveal($text) : $text;
	}

	/** Search words without anything private: from a model with placeholders, or one that got the real values */
	private function _aiChatSearchWords($query)
	{
		if (!$this->privacy) {
			return $query;
		}
		return $this->privacy->scrub($this->privacyModel ? $query : $this->privacy->hideByAi($query));
	}

	private function _aiChatPrivacyNote()
	{
		return 'Privacy mode: some private values in this conversation were replaced by placeholders, such as SECRET_ab2cd3, user-ab2cd3, mail-ab2cd3@example.net, domain-ab2cd3.example and changed IP addresses. The user sees the real values in your answer. Use placeholders exactly as written, as if they were the real values, and do not comment on them.';
	}

	/** Calls hideByAi or reveal on the arguments (JSON) of tool calls */
	private function _aiChatMapArguments($calls, $method)
	{
		foreach ($this->privacyModel ? $calls : [] as $index => $call) {
			$arguments = json_decode($call['function']['arguments'], true);
			if (is_array($arguments) && $arguments) {
				$calls[$index]['function']['arguments'] = json_encode($this->privacy->map($arguments, $method), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			} elseif (!is_array($arguments)) {
				$calls[$index]['function']['arguments'] = $this->privacy->$method($call['function']['arguments']);
			}
		}
		return $calls;
	}

	// Answers, and the instructions because they hold the summary the AI made of older messages
	private function _aiChatByAi($message)
	{
		return in_array($message['role'], ['assistant', 'system'], true);
	}

	/** The conversation as the chat model gets it. Throws when something cannot be hidden, so it is not sent */
	private function _aiChatHideMessages($messages)
	{
		$texts = function (&$message, $callback) {
			if (is_string($message['content'] ?? null)) {
				$message['content'] = $callback($message['content']);
			} elseif (is_array($message['content'] ?? null)) {
				foreach ($message['content'] as $index => $part) {
					if (($part['type'] ?? '') === 'text') {
						$message['content'][$index]['text'] = $callback($part['text']);
					}
				}
			}
		};
		foreach ($messages as $message) {
			$byAi = $this->_aiChatByAi($message);
			$texts($message, function ($text) use ($byAi) {
				$this->privacy->learn($text, $byAi);
				return $text;
			});
		}
		foreach ($messages as $index => $message) {
			$texts($message, [$this->privacy, $this->_aiChatByAi($message) ? 'hideByAi' : 'hide']);
			if (!empty($message['tool_calls'])) {
				$message['tool_calls'] = $this->_aiChatMapArguments($message['tool_calls'], 'hideByAi');
			}
			$messages[$index] = $message;
		}
		if ($this->privacy->count()) {
			if (($messages[0]['role'] ?? '') === 'system') {
				$messages[0]['content'] .= "\n\n" . $this->_aiChatPrivacyNote();
			} else {
				array_unshift($messages, ['role' => 'system', 'content' => $this->_aiChatPrivacyNote()]);
			}
		}
		return $messages;
	}

	// Kept with the answer: how many different values were hidden in this question (with its files) and its answer
	private function _aiChatPrivacyMeta($chatId, $answer = '')
	{
		if (!$this->privacy) {
			return [];
		}
		$texts = [];
		foreach ($this->_aiChatMessages($chatId) as $message) {
			if ($message['role'] === 'user') {
				$texts = [(string)$message['content']];
				$attachments = json_decode($message['attachments'] ?: '[]', true) ?: [];
			}
		}
		foreach ($attachments ?? [] as $attachment) {
			if (($attachment['kind'] ?? '') !== 'image' && ($file = $this->_aiChatFindFile($attachment['id']))) {
				$texts[] = $file['name'];
				$texts[] = $this->_aiChatFileText($file);
			}
		}
		return ['privacy' => ['hidden' => $this->privacy->countIn($texts, $answer), 'skipped' => !$this->privacyModel]];
	}

	/**
	 * "What the AI sees": the conversation as it goes along with the next question. Each text is a list of strings
	 * and hidden parts [placeholder, real value].
	 */
	public function _aiChatPrivacyPreview($chatId)
	{
		$chat = $this->_aiChatFindChat($chatId);
		if (!$chat) {
			return false;
		}
		$this->_aiChatPrivacyStart($chat, $chat['model']);
		$messages = $this->_aiChatBuildMessages($chatId, $chat['model'], true);
		// also counts, and finds passwords in all messages before the first is shown
		$sent = $this->privacyModel ? $this->_aiChatHideMessages($messages) : $messages;
		if (count($sent) > count($messages)) {
			array_unshift($messages, ['role' => 'system', 'content' => '']);
		}
		$list = [];
		foreach ($messages as $index => $message) {
			$text = is_array($message['content']) ? $message['content'][0]['text'] : (string)$message['content'];
			$parts = $this->privacyModel ? $this->privacy->segments($text, $this->_aiChatByAi($message)) : [$text];
			if ($index === 0 && $this->privacyModel && $this->privacy->count()) {
				$parts[] = ($text !== '' ? "\n\n" : '') . $this->_aiChatPrivacyNote();
			}
			$room = 30000;
			$shown = [];
			foreach ($parts as $part) {
				if ($room <= 0) {
					break;
				}
				if (is_array($part)) {
					$shown[] = [$part['fake'], $part['real']];
					$room -= mb_strlen($part['fake']);
				} else {
					$shown[] = mb_substr($part, 0, $room);
					$room -= mb_strlen($part);
				}
			}
			$list[] = ['role' => $message['role'], 'parts' => $shown, 'shortened' => $room < 0, 'images' => is_array($message['content']) ? count($message['content']) - 1 : 0];
		}
		// a file that is gone by now is no reason to fail
		$this->setAPIResponse('success', null, 200);
		return ['on' => $this->privacy !== null, 'skipped' => $this->privacy !== null && !$this->privacyModel, 'hidden' => $this->privacyModel ? $this->privacy->count() : 0, 'messages' => $list];
	}

	/* ===================== answering ===================== */

	// Tools the model may call on its own (only when the admin allows it and the feature is set up)
	private function _aiChatTools()
	{
		$tools = [];
		// Admin switch plus the user's own Web button in the chat box
		$webTools = $this->config['AICHAT-searchAuto'] && $this->_aiChatGetPrefs()['web_tools'];
		if ($webTools && $this->_aiChatSearchEnabled()) {
			$tools[] = ['type' => 'function', 'function' => [
				'name' => 'web_search',
				'description' => 'Search the web for current or specific information. Use it for recent events, facts you are unsure about, prices, versions and documentation.',
				'parameters' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string', 'description' => 'Search engine query']], 'required' => ['query']],
			]];
		}
		if ($webTools) {
			$tools[] = ['type' => 'function', 'function' => [
				'name' => 'fetch_url',
				'description' => 'Open a web page and read its text. Use it when the user gives a link, and to read a search result in full when its snippet is not enough. Long pages come in parts: call again with the offset given at the end to read further.',
				'parameters' => ['type' => 'object', 'properties' => [
					'url' => ['type' => 'string', 'description' => 'Full http or https address of the page'],
					'offset' => ['type' => 'integer', 'description' => 'Character position to continue reading from (default 0)'],
				], 'required' => ['url']],
			]];
		}
		if ($this->_aiChatImagesEnabled() && $this->config['AICHAT-imageAuto']) {
			$tools[] = ['type' => 'function', 'function' => [
				'name' => 'generate_image',
				'description' => 'Create an image from a detailed description when the user asks for a picture, drawing, logo or other image.',
				'parameters' => ['type' => 'object', 'properties' => ['prompt' => ['type' => 'string', 'description' => 'Detailed description of the image']], 'required' => ['prompt']],
			]];
		}
		return array_merge($tools, $this->_aiChatMcpOffer());
	}

	/**
	 * One streamed request to /chat/completions. Text and thinking are forwarded to the browser as they arrive.
	 */
	private function _aiChatStreamRound($body)
	{
		$round = ['answer' => '', 'reasoning' => '', 'toolCalls' => [], 'errorBody' => '', 'aborted' => false, 'code' => 0, 'curlError' => '', 'finish' => null, 'raw' => ''];
		$buffer = '';
		if ($this->privacyModel) {
			$body['messages'] = $this->_aiChatHideMessages($body['messages']);
		}
		$curl = $this->_aiChatCurl($this->_aiChatUrl('chat/completions'), max(30, (int)$this->config['AICHAT-requestTimeout']));
		curl_setopt_array($curl, [
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => json_encode($body),
			CURLOPT_HTTPHEADER => array_merge($this->_aiChatHeaders(), ['Accept: text/event-stream']),
			// Called about once a second, also while the AI server sends nothing (a model thinking quietly)
			CURLOPT_NOPROGRESS => false,
			CURLOPT_XFERINFOFUNCTION => function () use (&$round) {
				if ($this->_aiChatLiveStopRequested()) {
					$round['aborted'] = true;
					return 1;
				}
				return 0;
			},
			CURLOPT_WRITEFUNCTION => function ($curl, $chunk) use (&$round, &$buffer) {
				// Only the stop button ends an answer: a closed page does not, so the answer is there when the user returns
				if ($round['aborted'] || $this->_aiChatLiveStopRequested()) {
					$round['aborted'] = true;
					return 0;
				}
				if ((int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE) >= 400) {
					$round['errorBody'] .= $chunk;
					return strlen($chunk);
				}
				$buffer .= $chunk;
				while (($end = strpos($buffer, "\n")) !== false) {
					$line = trim(substr($buffer, 0, $end));
					$buffer = substr($buffer, $end + 1);
					if (strpos($line, 'data:') !== 0) {
						// not server-sent events (some servers ignore "stream" or send an error as plain JSON):
						// kept to read after the request
						if ($line !== '' && $line[0] !== ':' && strpos($line, 'event:') !== 0 && strlen($round['raw']) < 1000000) {
							$round['raw'] .= $line . "\n";
						}
						continue;
					}
					$payload = trim(substr($line, 5));
					if ($payload === '[DONE]') {
						continue;
					}
					$event = json_decode($payload, true);
					if (isset($event['error'])) {
						$round['errorBody'] .= $payload;
						continue;
					}
					if (!empty($event['choices'][0]['finish_reason'])) {
						$round['finish'] = $event['choices'][0]['finish_reason'];
					}
					$delta = $event['choices'][0]['delta'] ?? [];
					// a few servers send the text as a list of parts instead of a string
					if (is_array($delta['content'] ?? null)) {
						$delta['content'] = implode('', array_map(function ($part) {
							return is_array($part) ? (string)($part['text'] ?? '') : (string)$part;
						}, $delta['content']));
					}
					// Reasoning models stream their thinking under different names depending on the server
					$thinking = $delta['reasoning_content'] ?? ($delta['reasoning'] ?? null);
					if (is_string($thinking) && $thinking !== '') {
						$this->_aiChatRoundText($round, 'reasoning', $thinking);
					}
					$text = $delta['content'] ?? null;
					if (is_string($text) && $text !== '') {
						$this->_aiChatRoundText($round, 'answer', $text);
					}
					// Tool calls arrive in pieces: the name first, the JSON arguments spread over several chunks
					foreach ($delta['tool_calls'] ?? [] as $position => $call) {
						$index = $call['index'] ?? $position;
						$current = $round['toolCalls'][$index] ?? ['id' => null, 'name' => '', 'arguments' => ''];
						$current['id'] = $call['id'] ?? $current['id'];
						$current['name'] .= $call['function']['name'] ?? '';
						$current['arguments'] .= $call['function']['arguments'] ?? '';
						$round['toolCalls'][$index] = $current;
					}
				}
				return strlen($chunk);
			},
		]);
		curl_exec($curl);
		$round['code'] = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
		$round['curlError'] = curl_error($curl);
		$this->_aiChatRoundText($round);
		$rest = trim($buffer);
		if ($rest !== '' && strpos($rest, 'data:') !== 0 && $round['code'] < 400) {
			$round['raw'] .= $rest;
		}
		if ($round['raw'] !== '' && $round['answer'] === '' && !$round['toolCalls'] && $round['errorBody'] === '') {
			$this->_aiChatReadPlainAnswer($round);
			$this->_aiChatRoundText($round);
		}
		$round['errorBody'] = $this->_aiChatReveal($round['errorBody']);
		ksort($round['toolCalls']);
		$round['toolCalls'] = array_values($round['toolCalls']);
		return $round;
	}

	/**
	 * Adds a piece of the answer or the thinking to the round and shows it. In privacy mode the real values are put
	 * back first, which can hold back the last word until more text comes; without $text the rest is shown.
	 */
	private function _aiChatRoundText(&$round, $channel = null, $text = '')
	{
		$pieces = [];
		if (!$this->privacyModel) {
			$pieces[$channel] = $text;
		} elseif ($channel === null) {
			$pieces = ['reasoning' => $this->privacy->flush('reasoning'), 'answer' => $this->privacy->flush('answer')];
		} else {
			if ($channel === 'answer') {
				$pieces['reasoning'] = $this->privacy->flush('reasoning');
			}
			$pieces[$channel] = $this->privacy->push($channel, $text);
		}
		foreach ($pieces as $name => $piece) {
			if ($piece !== '') {
				$round[$name] .= $piece;
				$this->_aiChatSendEvent(['type' => $name === 'answer' ? 'delta' : 'reasoning', 'content' => $piece]);
			}
		}
	}

	/**
	 * The server answered with one plain JSON body instead of server-sent events: a whole answer, or an error
	 */
	private function _aiChatReadPlainAnswer(&$round)
	{
		$decoded = json_decode(trim($round['raw']), true);
		if (!is_array($decoded)) {
			return;
		}
		if (isset($decoded['error'])) {
			$round['errorBody'] = trim($round['raw']);
			return;
		}
		$message = $decoded['choices'][0]['message'] ?? null;
		if (!is_array($message)) {
			return;
		}
		$round['finish'] = $decoded['choices'][0]['finish_reason'] ?? $round['finish'];
		$thinking = $message['reasoning_content'] ?? ($message['reasoning'] ?? null);
		if (is_string($thinking) && $thinking !== '') {
			$this->_aiChatRoundText($round, 'reasoning', $thinking);
		}
		$text = $message['content'] ?? null;
		if (is_array($text)) {
			$text = implode('', array_map(function ($part) {
				return is_array($part) ? (string)($part['text'] ?? '') : (string)$part;
			}, $text));
		}
		if (is_string($text) && $text !== '') {
			$this->_aiChatRoundText($round, 'answer', $text);
		}
		foreach ($message['tool_calls'] ?? [] as $call) {
			$round['toolCalls'][] = ['id' => $call['id'] ?? null, 'name' => $call['function']['name'] ?? '', 'arguments' => $call['function']['arguments'] ?? ''];
		}
	}

	private function _aiChatRoundError($round)
	{
		if ($round['errorBody'] !== '') {
			return $this->_aiChatUpstreamError(json_decode($round['errorBody'], true), $round['errorBody'], $round['code'] ?: 500);
		}
		$nothing = !$round['aborted'] && $round['answer'] === '' && !$round['toolCalls'];
		if ($nothing && $round['finish'] === 'length') {
			$limit = (int)$this->config['AICHAT-maxTokens'];
			return 'The AI reached its answer length limit before it wrote an answer' . ($round['reasoning'] !== '' ? ' (it used it all for thinking)' : '') . '. ' .
				($limit > 0 ? 'An admin can raise "Max tokens" (now ' . $limit . ') in the AI Chat settings.' : 'Try a shorter question, or a new chat.');
		}
		if ($nothing && in_array($round['finish'], ['content_filter', 'refusal'], true)) {
			// Claude's safety check stops an answer with "refusal"; OpenAI-style servers report it as "content_filter"
			return "The AI's safety check stopped this answer. Ask in other words, add why you need it, or try another model.";
		}
		if (!$round['aborted'] && $round['answer'] === '' && $round['reasoning'] === '' && !$round['toolCalls'] && ($round['code'] >= 400 || $round['curlError'])) {
			return $round['curlError'] ?: 'The AI server answered ' . $round['code'];
		}
		return null;
	}

	// Adds the search results to the latest question, so they work with every model (no tool support needed)
	private function _aiChatAddResultsToQuestion(&$messages, $query, $results)
	{
		$block = "\n\n<web_search_results query=\"" . $query . "\">\n" . $this->_aiChatFormatResults($results, 0) . "\n</web_search_results>\n" .
			'Use these web search results (searched ' . gmdate('Y-m-d') . ') where they help, and cite them inline as [1], [2] etc.';
		for ($i = count($messages) - 1; $i >= 0; $i--) {
			if ($messages[$i]['role'] !== 'user') {
				continue;
			}
			if (is_array($messages[$i]['content'])) {
				$messages[$i]['content'][0]['text'] .= $block;
			} else {
				$messages[$i]['content'] .= $block;
			}
			return;
		}
	}

	private function _aiChatLastQuestion($chatId)
	{
		$question = '';
		foreach ($this->_aiChatMessages($chatId) as $message) {
			if ($message['role'] === 'user') {
				$question = (string)$message['content'];
			}
		}
		return $question;
	}

	/**
	 * Streams an answer to the browser as server-sent events.
	 * Events: user (stored question), status, sources, image, delta / reasoning (text pieces), done (stored answer), title, error.
	 */
	public function _aiChatStream($chatId, $data)
	{
		$chat = $this->_aiChatFindChat($chatId);
		if (!$chat) {
			return false;
		}
		$imageMode = !empty($data['image']);
		$searchMode = !empty($data['search']) && !$imageMode;
		if ($imageMode && !$this->_aiChatImagesEnabled()) {
			$this->setAPIResponse('error', 'Image generation is turned off', 409);
			return false;
		}
		if ($searchMode && !$this->_aiChatSearchEnabled()) {
			$this->setAPIResponse('error', 'Web search is not set up', 409);
			return false;
		}
		$model = $this->_aiChatPickModel($data['model'] ?? $chat['model']);
		if (!$model && !$imageMode) {
			$this->setAPIResponse('error', 'No model is available. Ask an admin to check the AI Chat settings.', 409);
			return false;
		}
		if ($this->_aiChatLiveState($chatId)) {
			$this->setAPIResponse('error', 'This chat is still answering. Wait for it, or press stop.', 409);
			return false;
		}
		try {
			$userMessage = $this->_aiChatPrepareTurn($chat, $data);
		} catch (InvalidArgumentException $e) {
			$this->setAPIResponse('error', $e->getMessage(), 422);
			return false;
		}
		if (isset($data['privacy'])) {
			// what the shield button showed when the question was sent
			$chat['privacy'] = filter_var($data['privacy'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
			$this->processQueries([['function' => 'query', 'query' => ['UPDATE [AICHAT-chats] SET', ['privacy' => $chat['privacy']], 'WHERE `id` = ?', (int)$chatId]]]);
		}
		if ($model && $model !== $chat['model']) {
			$this->processQueries([['function' => 'query', 'query' => ['UPDATE [AICHAT-chats] SET', ['model' => $model], 'WHERE `id` = ?', (int)$chatId]]]);
		}

		// From here on the response is a live event stream, not Slim's JSON response
		// Release a PHP session lock (if any) right away: an answer can take minutes, and a held lock would make
		// every other request from this browser wait for it
		if (session_status() === PHP_SESSION_ACTIVE) {
			session_write_close();
		}
		set_time_limit(0);
		ignore_user_abort(true);
		while (ob_get_level() > 0) {
			ob_end_clean();
		}
		if (function_exists('apache_setenv')) {
			@apache_setenv('no-gzip', '1');
		}
		@ini_set('zlib.output_compression', '0');
		http_response_code(200);
		header('Content-Type: text/event-stream; charset=UTF-8');
		header('Cache-Control: no-cache, no-transform');
		header('X-Accel-Buffering: no');
		// a comment line large enough to push the first events through proxy and compression buffers, so the
		// question shows right away instead of with the first words of the answer
		echo ':' . str_repeat(' ', 4096) . "\n\n";
		flush();
		// The answer is followed through a progress file, so the chat can be closed and reopened while it is written
		$this->_aiChatLiveStart($chatId);
		if ($userMessage) {
			$this->_aiChatSendEvent(['type' => 'user', 'message' => $userMessage]);
		}
		try {
			$this->_aiChatAnswer($chat, $model, $imageMode, $searchMode);
		} catch (\Throwable $e) {
			// also when privacy mode could not hide something: then nothing was sent
			$this->setLoggerChannel('AI Chat')->error('The answer failed: ' . $e->getMessage(), ['model' => $model]);
			$error = 'The answer failed: ' . $e->getMessage();
			$stored = $this->_aiChatInsertMessage($chatId, 'error', $error, [], $model);
			$this->_aiChatSendEvent(['type' => 'error', 'message' => $error, 'stored' => $stored]);
		}
		exit;
	}

	/** Writes the answer to the last question of a chat into the event stream, and stores it */
	private function _aiChatAnswer($chat, $model, $imageMode, $searchMode)
	{
		$chatId = (int)$chat['id'];
		$this->_aiChatPrivacyStart($chat, $model);

		// "Create image" turns the message into an image prompt; no chat model is involved
		if ($imageMode) {
			$prompt = $this->_aiChatLastQuestion($chatId);
			$this->_aiChatSendEvent(['type' => 'status', 'text' => 'Creating image...']);
			try {
				$image = $this->_aiChatGenerateImage($this->privacy ? $this->privacy->hide($prompt) : $prompt);
			} catch (RuntimeException $e) {
				$this->setLoggerChannel('AI Chat')->warning($e->getMessage());
				$this->_aiChatSendEvent(['type' => 'error', 'message' => $e->getMessage()]);
				exit;
			}
			$this->_aiChatSendEvent(['type' => 'image', 'image' => $image]);
			$stored = $this->_aiChatInsertMessage($chatId, 'assistant', '', [$image], trim($this->config['AICHAT-imageModel']) ?: 'image', null, ['image' => true] + $this->_aiChatPrivacyMeta($chatId));
			$this->_aiChatSendEvent(['type' => 'done', 'message' => $stored]);
			$this->_aiChatFinishTitle($chat, $chatId, $model, $prompt);
			exit;
		}

		$messages = $this->_aiChatBuildMessages($chatId, $model);
		$sources = [];
		$searches = [];
		if ($searchMode) {
			$this->_aiChatSendEvent(['type' => 'status', 'text' => 'Thinking of a search...']);
			$query = $this->_aiChatSearchQuery($chatId, $model);
			$this->_aiChatSendEvent(['type' => 'status', 'text' => 'Searching the web for "' . $query . '"']);
			[$results, $error] = $query === '' ? [[], 'Nothing to search for without the hidden values'] : $this->_aiChatWebSearch($query);
			if ($error) {
				$this->setLoggerChannel('AI Chat')->warning($error);
				$this->_aiChatSendEvent(['type' => 'status', 'text' => $error . ' - answering without it']);
			} else {
				$searches[] = $query;
				$sources = $results;
				$this->_aiChatSendEvent(['type' => 'sources', 'sources' => $sources, 'query' => $query]);
				$this->_aiChatAddResultsToQuestion($messages, $query, $results);
			}
		}

		$tools = $this->_aiChatTools();
		$notices = [];
		$answer = '';
		$reasoning = '';
		$images = [];
		$aborted = false;
		$error = null;
		$toolRounds = min(20, max(1, (int)($this->config['AICHAT-toolRounds'] ?? 6) ?: 6));
		$usedTools = false;
		$retriedEmpty = false;
		$retryEmpty = false;
		$noToolChoice = false;
		for ($round = 0; $round <= $toolRounds; $round++) {
			// stop pressed while a tool ran (web search, reading a page)
			$this->liveStopChecked = 0;
			if ($round > 0 && $this->_aiChatLiveStopRequested()) {
				$aborted = true;
				break;
			}
			$lastRound = $round === $toolRounds;
			$send = $messages;
			$notes = [];
			if ($lastRound && $usedTools) {
				$notes[] = 'You have used all the tool steps for this question. Answer now with what you found so far; do not call any more tools.';
			}
			if ($retryEmpty) {
				$notes[] = "Your previous reply was empty. Answer the user's last question now, in text.";
			}
			if ($notes) {
				$send[] = ['role' => 'user', 'content' => '(Note from the chat app: ' . implode(' ', $notes) . ')'];
			}
			$body = ['model' => $model, 'messages' => $send, 'stream' => true];
			if (is_numeric($this->config['AICHAT-temperature'])) {
				$body['temperature'] = (float)$this->config['AICHAT-temperature'];
			}
			if ((int)$this->config['AICHAT-maxTokens'] > 0) {
				$body['max_tokens'] = (int)$this->config['AICHAT-maxTokens'];
			}
			$offerTools = $tools && !$lastRound;
			if ($offerTools) {
				$body['tools'] = $tools;
			} elseif ($tools && $usedTools && !$noToolChoice) {
				// The last round keeps the tool list, because the conversation holds tool calls now and some servers
				// (Claude, also through OmniRoute) answer with nothing when those come without it; tool_choice none
				// makes the model answer instead of calling another tool
				$body['tools'] = $tools;
				$body['tool_choice'] = 'none';
			}
			$result = $this->_aiChatStreamRound($body);
			$error = $this->_aiChatRoundError($result);
			$produced = $result['answer'] !== '' || $result['toolCalls'];
			if ($error && isset($body['tool_choice']) && !$produced && in_array($result['code'], [400, 404, 422, 500], true)) {
				// Server without tool_choice: the last round again without the tool list
				$noToolChoice = true;
				$round--;
				continue;
			}
			// Nothing at all came back (the model only thought, or the server says the content was empty):
			// ask once more, with a note that an answer is needed
			$empty = !$produced && !$result['aborted'] && ($error === null || preg_match('/empty (content|response|answer)/i', $error));
			if ($empty && $answer === '' && !$images && !$retriedEmpty) {
				$this->setLoggerChannel('AI Chat')->warning('The AI returned an empty answer, asking again', ['model' => $model, 'round' => $round, 'error' => $error, 'http' => $result['code'], 'finish' => $result['finish'], 'thinking' => strlen($result['reasoning']), 'other' => mb_substr($result['raw'], 0, 500)]);
				$retriedEmpty = true;
				$retryEmpty = true;
				$reasoning .= $result['reasoning'];
				$round--;
				continue;
			}
			$retryEmpty = false;
			if ($error && $offerTools && $round === 0 && $result['answer'] === '' && in_array($result['code'], [400, 404, 422, 500], true)) {
				// Model or server without tool support: ask again without tools, and say so
				$this->setLoggerChannel('AI Chat')->warning('The AI server refused the tools, retrying without them: ' . $error, ['model' => $model]);
				$notices[] = 'The AI server refused the ' . implode(' and ', array_map(function ($tool) {
						return $tool['function']['name'];
					}, $tools)) . ' tool, so this answer was made without it. Server message: ' . mb_substr($error, 0, 300);
				$this->_aiChatSendEvent(['type' => 'notice', 'notices' => $notices]);
				$tools = [];
				$round = -1;
				$error = null;
				continue;
			}
			$answer .= $result['answer'];
			$reasoning .= $result['reasoning'];
			$aborted = $result['aborted'];
			if ($error || $aborted || !$result['toolCalls']) {
				break;
			}
			// Run the tools the model asked for and give it the results
			$usedTools = true;
			$calls = [];
			foreach ($result['toolCalls'] as $index => $call) {
				$calls[] = ['id' => $call['id'] ?: 'call_' . $round . '_' . $index, 'type' => 'function', 'function' => ['name' => $call['name'], 'arguments' => $call['arguments'] !== '' ? $call['arguments'] : '{}']];
			}
			// the conversation holds real values and is hidden as a whole when it is sent; the tools below get what
			// the AI wrote, with its placeholders
			$messages[] = ['role' => 'assistant', 'content' => $result['answer'] !== '' ? $result['answer'] : null, 'tool_calls' => $this->_aiChatMapArguments($calls, 'reveal')];
			foreach ($calls as $call) {
				if ($this->_aiChatMcpIs($call['function']['name'])) {
					// stop pressed during an earlier call: this one is not started anymore
					$this->liveStopChecked = 0;
					$output = $this->_aiChatLiveStopRequested() ? 'The user stopped the answer.' : $this->_aiChatMcpRun($call['function']['name'], $call['function']['arguments']);
					$messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => $output];
					continue;
				}
				$arguments = json_decode($call['function']['arguments'], true) ?: [];
				$output = $this->_aiChatRunTool($call['function']['name'], $arguments, $sources, $searches, $images);
				$messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => $output];
			}
			if ($answer !== '' && substr($answer, -1) !== "\n") {
				$answer .= "\n\n";
				$this->_aiChatSendEvent(['type' => 'delta', 'content' => "\n\n"]);
			}
		}

		if (!$aborted && trim($answer) === '' && !$images && (!$error || preg_match('/empty (content|response|answer)/i', $error))) {
			$details = $error ? [$error] : [];
			if (isset($result) && !$error) {
				if ($result['finish']) {
					$details[] = 'stop reason: ' . $result['finish'];
				}
				if ($result['reasoning'] !== '') {
					$details[] = 'the AI only thought, ' . mb_strlen($result['reasoning']) . ' characters';
				}
				if (trim($result['raw']) !== '') {
					$details[] = 'server sent: ' . mb_substr(trim(strip_tags($result['raw'])), 0, 300);
				}
			}
			$error = 'The AI gave an empty answer, also when asked again. Use "Answer again", or ask in other words.' . ($details ? ' (' . implode('; ', $details) . ')' : '');
		}
		if ($error && trim($answer) === '' && !$images) {
			$this->setLoggerChannel('AI Chat')->warning($error, ['model' => $model]);
			// kept in the chat, so after a reload it is still clear this question got no answer (with "Answer again")
			$stored = $this->_aiChatInsertMessage($chatId, 'error', $error, [], $model);
			$this->_aiChatSendEvent(['type' => 'error', 'message' => $error, 'stored' => $stored]);
			exit;
		}
		if ($error && !$aborted) {
			// a later step failed (often after a tool call): keep what was written, and say why it stops there
			$this->setLoggerChannel('AI Chat')->warning('The answer stopped early: ' . $error, ['model' => $model]);
			$notices[] = 'The answer stopped early. ' . $error;
			$this->_aiChatSendEvent(['type' => 'notice', 'notices' => $notices]);
		}
		$meta = [];
		if ($notices) {
			$meta['notices'] = $notices;
		}
		if ($sources) {
			$meta['sources'] = $sources;
			$meta['searches'] = $searches;
		}
		if ($this->mcpCalls) {
			$meta['tools'] = $this->mcpCalls;
		}
		$meta += $this->_aiChatPrivacyMeta($chatId, $answer);
		$stored = $this->_aiChatInsertMessage($chatId, 'assistant', trim($answer), $images, $model, $reasoning !== '' ? $reasoning : null, $meta ?: null);
		$this->_aiChatSendEvent(['type' => 'done', 'message' => $stored]);
		if ($aborted) {
			exit;
		}
		$this->_aiChatFinishTitle($chat, $chatId, $model, null);
		exit;
	}

	private function _aiChatRunTool($name, $arguments, &$sources, &$searches, &$images)
	{
		switch ($name) {
			case 'web_search':
				$query = trim((string)($arguments['query'] ?? ''));
				if ($query === '' || !$this->_aiChatSearchEnabled()) {
					return 'Web search is not available.';
				}
				$query = mb_substr($this->_aiChatSearchWords($query), 0, 200);
				if ($query === '') {
					return 'These search words are private placeholders. Search with other words.';
				}
				$this->_aiChatSendEvent(['type' => 'status', 'text' => 'Searching the web for "' . $query . '"']);
				[$results, $error] = $this->_aiChatWebSearch($query);
				if ($error) {
					return $error;
				}
				$text = $this->_aiChatFormatResults($results, count($sources)) . "\n\nCite the results you use inline as [n].";
				$searches[] = $query;
				$sources = array_merge($sources, $results);
				$this->_aiChatSendEvent(['type' => 'sources', 'sources' => $sources, 'query' => $query]);
				return $text;
			case 'fetch_url':
				$url = trim((string)($arguments['url'] ?? ''));
				if ($url === '' || !$this->config['AICHAT-searchAuto']) {
					return 'Reading web pages is not available.';
				}
				if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
					$url = 'https://' . $url;
				}
				if ($this->privacy) {
					$url = $this->privacy->revealUrl($this->privacyModel ? $url : $this->privacy->hideByAi($url), $this->privacyUserTexts);
				}
				$offset = max(0, (int)($arguments['offset'] ?? 0));
				$this->_aiChatSendEvent(['type' => 'status', 'text' => 'Reading ' . (parse_url($url, PHP_URL_HOST) ?: $url)]);
				try {
					[$title, $finalUrl, $text] = $this->_aiChatFetchPage($url);
				} catch (RuntimeException $e) {
					return $e->getMessage();
				}
				if ($text === '') {
					return 'The page ' . $finalUrl . ' has no readable text (it may need JavaScript or a login' . ($this->_aiChatRendererEnabled() ? '' : '; the admin can set up a Reader for JavaScript Pages under AI Chat > Web Search') . ').';
				}
				$length = mb_strlen($text);
				$part = mb_substr($text, $offset, self::MAX_PAGE_TEXT);
				// The same page read again (next part) keeps its citation number
				$number = null;
				foreach ($sources as $index => $source) {
					if ($source['url'] === $finalUrl) {
						$number = $index + 1;
					}
				}
				if ($number === null) {
					$sources[] = ['title' => $title, 'url' => $finalUrl, 'snippet' => mb_substr(trim(preg_replace('/\s+/', ' ', $text)), 0, 300)];
					$number = count($sources);
					$this->_aiChatSendEvent(['type' => 'sources', 'sources' => $sources]);
				}
				$end = $offset + mb_strlen($part);
				$more = $end < $length ? "\n\n[Page text shortened: characters " . $offset . '-' . $end . ' of ' . $length . '. Call fetch_url with offset ' . $end . ' to read further.]' : '';
				return '[' . $number . '] ' . $title . "\nURL: " . $finalUrl . "\n\n" . ($part !== '' ? $part : '(nothing after this offset)') . $more . "\n\nCite this page inline as [" . $number . '].';
			case 'generate_image':
				$prompt = trim((string)($arguments['prompt'] ?? ''));
				if ($prompt === '' || !$this->_aiChatImagesEnabled()) {
					return 'Image generation is not available.';
				}
				$this->_aiChatSendEvent(['type' => 'status', 'text' => 'Creating image...']);
				try {
					$image = $this->_aiChatGenerateImage($this->privacy && !$this->privacyModel ? $this->privacy->hideByAi($prompt) : $prompt);
				} catch (RuntimeException $e) {
					return $e->getMessage();
				}
				$images[] = $image;
				$this->_aiChatSendEvent(['type' => 'image', 'image' => $image]);
				return 'The image was created and is already shown to the user below your message. Do not add a link or markdown image for it.';
			default:
				return 'Unknown tool ' . $name;
		}
	}

	private function _aiChatFinishTitle($chat, $chatId, $model, $fallback)
	{
		if (!$this->config['AICHAT-autoTitle'] || $chat['title'] !== self::NEW_CHAT_TITLE) {
			return;
		}
		$title = $model ? $this->_aiChatGenerateTitle($chatId, $model) : null;
		if (!$title && $fallback) {
			// No chat model (image only): name the chat after the prompt
			$title = mb_substr(trim(preg_replace('/\s+/', ' ', $fallback)), 0, 60);
			$this->processQueries([['function' => 'query', 'query' => ['UPDATE [AICHAT-chats] SET', ['title' => $title], 'WHERE `id` = ?', (int)$chatId]]]);
		}
		if ($title) {
			$this->_aiChatSendEvent(['type' => 'title', 'title' => $title]);
		}
	}

	private function _aiChatGenerateTitle($chatId, $model)
	{
		$conversation = '';
		foreach (array_slice($this->_aiChatMessages($chatId), 0, 2) as $message) {
			$conversation .= strtoupper($message['role']) . ': ' . mb_substr($this->_aiChatHide((string)$message['content'], $message['role'] !== 'user'), 0, 1500) . "\n";
		}
		[$code, $body, $error] = $this->_aiChatRequest('POST', 'chat/completions', [
			'model' => $model,
			'messages' => [
				['role' => 'system', 'content' => 'Write a short title (at most 6 words) for this conversation. Answer with the title only, without quotes or punctuation at the end.'],
				['role' => 'user', 'content' => $conversation],
			],
			'max_tokens' => 30,
		], 30);
		$title = $body['choices'][0]['message']['content'] ?? null;
		if ($error || !is_string($title)) {
			return null;
		}
		// Some reasoning models wrap their thinking in <think> tags
		$title = trim(preg_replace('/<think>.*?<\/think>/s', '', $title));
		$title = trim(strtok($title, "\n"), " \t\"'`*#.");
		if ($title === '') {
			return null;
		}
		$title = mb_substr($title, 0, 80);
		$this->processQueries([['function' => 'query', 'query' => ['UPDATE [AICHAT-chats] SET', ['title' => $title], 'WHERE `id` = ?', (int)$chatId]]]);
		return $title;
	}
}
