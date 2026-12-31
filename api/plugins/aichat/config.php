<?php
return array(
	'AICHAT-enabled' => false,
	// Settings ending in -include are sent to the browser; everything else (API key, prompts) stays on the server
	'AICHAT-Auth-include' => '4',
	// Older group list (comma separated IDs; 'auto' = AICHAT-Auth-include and higher groups). Each group's switch under
	// Groups (AICHAT-groupAccess-<id>-include) replaces it once saved; until then it decides
	'AICHAT-groups-include' => 'auto',
	'AICHAT-uploads-include' => true,
	'AICHAT-maxUploadMB-include' => '20',
	'AICHAT-imageMaxSide-include' => '2000',
	'AICHAT-imageHistory' => '20',
	// Chat button: name under the icon and colour (empty = theme colour)
	'AICHAT-launcherLabel-include' => 'AI',
	'AICHAT-launcherColor-include' => '',
	'AICHAT-baseUrl' => '',
	'AICHAT-apiKey' => '',
	'AICHAT-defaultModel' => '',
	'AICHAT-allowedModels' => '',
	'AICHAT-extraModels' => '',
	'AICHAT-systemPrompt' => '',
	'AICHAT-fileNameHint' => true,
	'AICHAT-temperature' => '',
	'AICHAT-maxTokens' => '',
	'AICHAT-contextMessages' => '40',
	'AICHAT-dropMessages' => '20',
	'AICHAT-summarizeDropped' => true,
	'AICHAT-autoTitle' => true,
	// Chats without activity for this many days are deleted, unless the user keeps them (0 = keep all chats)
	'AICHAT-retentionDays-include' => '0',
	// Privacy mode (privacy.php): on by default for new chats, models that get the real values, words to hide / not to hide
	'AICHAT-privacyDefault' => false,
	'AICHAT-privacySkipModels' => '',
	'AICHAT-privacyAlways' => '',
	'AICHAT-privacyNever' => '',
	// Hourly job (cron.php) that deletes the expired chats of all users
	'AICHAT-cron-cleanup-enabled' => true,
	'AICHAT-cron-cleanup-schedule' => '41 * * * *',
	'AICHAT-requestTimeout' => '300',
	'AICHAT-verifySSL' => true,
	// Web search: none, searxng, brave, tavily or duckduckgo
	'AICHAT-searchProvider-include' => 'none',
	'AICHAT-searchUrl' => '',
	'AICHAT-searchApiKey' => '',
	'AICHAT-searchResults' => '5',
	// Model may use the web by itself: fetch_url (read a page) always, web_search too when a Search Provider is set
	'AICHAT-searchAuto' => false,
	// Tool calls (search, read page, image) the model may make per answer before it has to answer
	'AICHAT-toolRounds' => '6',
	// Off = pages on private/local addresses (192.168.x, 10.x, localhost, ...) are refused
	'AICHAT-fetchAllowPrivate' => false,
	// fetch_url on pages that need JavaScript: none, browserless (self-hosted headless Chrome) or jina (Jina Reader)
	'AICHAT-renderer' => 'none',
	'AICHAT-rendererUrl' => '',
	'AICHAT-rendererKey' => '',
	// Image generation through an OpenAI-compatible /images/generations endpoint
	'AICHAT-images-include' => false,
	'AICHAT-imageBaseUrl' => '',
	'AICHAT-imageApiKey' => '',
	'AICHAT-imageModel' => 'gpt-image-1',
	'AICHAT-imageSize' => '1024x1024',
	'AICHAT-imageAuto' => false,
	// Voice: dictation off, browser or server; reading aloud off, browser (voices of the device) or server
	'AICHAT-voiceInput-include' => 'off',
	'AICHAT-voiceOutput-include' => 'browser',
	'AICHAT-voiceBaseUrl' => '',
	'AICHAT-voiceApiKey' => '',
	'AICHAT-voiceInputModel' => 'whisper-1',
	'AICHAT-voiceOutputModel' => 'tts-1',
	'AICHAT-voiceName' => 'alloy',
	// The voice server also in chats with privacy mode (nothing can be hidden in sound)
	'AICHAT-voicePrivate-include' => false,
	// Usage limits from an OmniRoute server: off, admin (admins and co-admins) or all (everyone with the chat)
	'AICHAT-usage-include' => 'off',
	'AICHAT-usageUrl' => '',
	'AICHAT-usageApiKey' => '',
	'AICHAT-usageProviders' => '',
	// Public read-only links to chats (off by default) and the groups that may make them (comma separated, '' = all with AI Chat)
	'AICHAT-share-include' => false,
	'AICHAT-shareGroups-include' => ''
);
