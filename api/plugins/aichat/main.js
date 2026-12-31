/*
 * AI Chat: chat button (bottom left) and chat window for logged in users.
 * Talks only to api/v2/plugins/aichat/*; answers are streamed as server-sent events.
 */
(function () {
	'use strict';

	const API = 'api/v2/plugins/aichat/';
	const VENDOR = 'assets/vendor/';
	const state = {
		chats: [],
		chat: null, // { id, title, model, pinned, keep, folder_id, messages: [] }
		folders: [], // { id, name }
		collapsed: {}, // folder id => true while the folder is closed in the sidebar
		models: [],
		defaultModel: null,
		prefs: { default_model: null, system_prompt: '', send_on_enter: true, web_tools: true },
		toolServers: [], // names of the MCP servers this user can use tools of; the Tools button turns them off and on
		voice: null, // what is being read aloud: { id, stop() }
		recording: null, // the running dictation: { stop(), cancel() }
		webTools: false, // admin lets the model use the web by itself; the Web button turns it off and on per user
		privacyDefault: false, // admin's default for privacy mode; the user's own (prefs.privacy) goes first
		privacySkip: [], // models that always get the real values
		newPrivacy: null, // shield button on a chat that does not exist yet; null = the default
		pending: [], // attachments waiting to be sent: { id, name, mime, kind, uploading, localUrl }
		controller: null, // AbortController of the running answer
		watchTimer: null, // checks on an answer the server writes for a chat opened later (see watchGenerating)
		titleTimers: {}, // chat id => timer, for chats left while they were answering (see watchTitle)
		search: '',
		librariesLoaded: null,
		modelSelect: null,
		initialized: false,
		searchOn: false, // globe toggle: search the web before answering
		imageOn: false, // image toggle: the message is an image prompt
	};
	let $panel;

	$('body').arrive('#activeInfo', { onceOnly: true }, function () {
		aiChatLaunch();
	});

	function aiChatLaunch() {
		const plugins = activeInfo.plugins || {};
		const includes = plugins.includes || {};
		const user = activeInfo.user || {};
		const group = parseInt(user.groupID, 10);
		if (plugins['AICHAT-enabled'] !== true || !user.loggedin || isNaN(group) || group >= 999) {
			return;
		}
		// the server checks this too; here it only decides whether the button is shown. A group's own switch under
		// Groups decides; before it was ever saved, the older group list does
		const access = includes['AICHAT-groupAccess-' + group + '-include'];
		const groups = String(includes['AICHAT-groups-include'] ?? 'auto').trim();
		const allowed =
			access !== undefined && access !== ''
				? access === true || access === 'true' || access === 1 || access === '1'
				: groups === 'auto'
					? group <= parseInt(includes['AICHAT-Auth-include'], 10)
					: groups.split(',').map((id) => parseInt(id, 10)).includes(group);
		if (!allowed) {
			return;
		}
		buildDom();
	}

	/* ===================== helpers ===================== */

	function t(text) {
		return window.lang && typeof window.lang.translate === 'function' ? window.lang.translate(text) : text;
	}

	function trim(value) {
		return String(value == null ? '' : value).trim();
	}

	function escapeHtml(text) {
		return $('<div>').text(text == null ? '' : String(text)).html();
	}

	function headers(json = true) {
		const list = { formKey: local('g', 'formKey') };
		if (json) {
			list['Content-Type'] = 'application/json';
		}
		return list;
	}

	async function api(method, path, body) {
		const response = await fetch(API + path, {
			method: method,
			headers: headers(),
			body: body === undefined ? undefined : JSON.stringify(body),
			credentials: 'same-origin',
		});
		let json = null;
		try {
			json = await response.json();
		} catch (e) {
			// not JSON
		}
		if (!response.ok || !json || json.response.result !== 'success') {
			throw new Error((json && json.response && json.response.message) || t('Request failed') + ' (' + response.status + ')');
		}
		return json.response;
	}

	function notify(text, type = 'error') {
		if (typeof message === 'function' && activeInfo.settings) {
			message(t('AI Chat'), text, activeInfo.settings.notifications.position, '#FFF', type, '6000');
		} else {
			console.warn(text);
		}
	}

	function loadScript(src) {
		return new Promise(function (resolve, reject) {
			if (document.querySelector('script[src="' + src + '"]')) {
				resolve();
				return;
			}
			const script = document.createElement('script');
			script.src = src;
			script.onload = resolve;
			script.onerror = function () {
				reject(new Error('Could not load ' + src));
			};
			document.head.appendChild(script);
		});
	}

	// Markdown renderer, sanitizer and code highlighter are only loaded when the chat is opened
	function loadLibraries() {
		if (!state.librariesLoaded) {
			if (!document.querySelector('link[href="' + VENDOR + 'highlightjs/github-dark.min.css"]')) {
				$('<link rel="stylesheet">').attr('href', VENDOR + 'highlightjs/github-dark.min.css').appendTo('head');
			}
			state.librariesLoaded = Promise.all([
				window.marked ? null : loadScript(VENDOR + 'marked/marked.umd.js'),
				window.DOMPurify ? null : loadScript(VENDOR + 'dompurify/purify.min.js'),
				window.hljs ? null : loadScript(VENDOR + 'highlightjs/highlight.min.js'),
			]);
		}
		return state.librariesLoaded;
	}

	function renderMarkdown(text) {
		if (!window.marked || !window.DOMPurify) {
			return '<p>' + escapeHtml(text).replace(/\n/g, '<br>') + '</p>';
		}
		const options = { gfm: true, breaks: true };
		const tokens = window.marked.lexer(text || '', options);
		// the rendered HTML only keeps the first word of a code block's info string ("bash filename=backup.sh"), so
		// collect the full ones; they come in the same order as the code blocks in the HTML
		const infos = [];
		window.marked.walkTokens(tokens, function (token) {
			if (token.type === 'code') {
				infos.push(token.lang || '');
			}
		});
		const html = window.marked.parser(tokens, options);
		const clean = window.DOMPurify.sanitize(html, { ADD_ATTR: ['target'] });
		const $html = $('<div>').html(clean);
		$html.find('a').attr({ target: '_blank', rel: 'noopener noreferrer' });
		$html.find('pre > code').each(function (index) {
			const code = this;
			const info = infos[index] || '';
			const language = (info.match(/^[\w+#-]+/) || [''])[0];
			const fileName = codeFileName(info, language, $(code).parent().prev('p').text());
			if (window.hljs) {
				try {
					if (language && window.hljs.getLanguage(language)) {
						code.innerHTML = window.hljs.highlight(code.textContent, { language: language }).value;
					} else {
						code.innerHTML = window.hljs.highlightAuto(code.textContent).value;
					}
					code.classList.add('hljs');
				} catch (e) {
					// keep plain text
				}
			}
			const $pre = $(code).parent();
			const $wrap = $('<div class="aichat-code"></div>');
			$wrap.append(
				$('<div class="aichat-code-head"></div>')
					.append($('<span class="aichat-code-name"></span>').text(fileName.named ? fileName.name : language || 'code'))
					.append(
						$('<span class="aichat-code-actions"></span>')
							.append($('<button type="button" class="aichat-icon-btn aichat-download-code"><i class="fa fa-download"></i></button>').attr({ title: t('Download as') + ' ' + fileName.name, 'data-name': fileName.name }))
							.append('<button type="button" class="aichat-icon-btn aichat-copy-code" title="' + escapeHtml(t('Copy code')) + '"><i class="fa fa-copy"></i></button>')
					)
			);
			$pre.replaceWith($wrap);
			$wrap.append($pre);
		});
		return $html.html();
	}

	// file extension per code block language, for downloads without a file name
	const CODE_EXTENSIONS = {
		bash: 'sh', sh: 'sh', shell: 'sh', zsh: 'sh', console: 'sh', python: 'py', py: 'py', javascript: 'js', js: 'js',
		typescript: 'ts', ts: 'ts', jsx: 'jsx', tsx: 'tsx', json: 'json', yaml: 'yml', yml: 'yml', toml: 'toml', ini: 'ini',
		xml: 'xml', html: 'html', css: 'css', scss: 'scss', php: 'php', sql: 'sql', powershell: 'ps1', ps1: 'ps1',
		ps: 'ps1', bat: 'bat', cmd: 'bat', batch: 'bat', go: 'go', rust: 'rs', rs: 'rs', java: 'java', kotlin: 'kt',
		c: 'c', cpp: 'cpp', 'c++': 'cpp', csharp: 'cs', cs: 'cs', 'c#': 'cs', ruby: 'rb', rb: 'rb', lua: 'lua',
		perl: 'pl', swift: 'swift', markdown: 'md', md: 'md', csv: 'csv', nginx: 'conf', apache: 'conf', conf: 'conf',
		env: 'env', dotenv: 'env', vue: 'vue', svelte: 'svelte', diff: 'diff', patch: 'patch', r: 'r', dart: 'dart',
	};

	/**
	 * File name for a code block's download: from its info string ("bash filename=backup.sh", "python:run.py",
	 * "bash backup.sh"), else from a paragraph right above it that is only a file name ("**backup.sh**"), else
	 * "file.<extension of the language>". named = the model gave the name.
	 */
	function codeFileName(info, language, before) {
		const looksLikeFile = /^\w[\w.()-]*\.[a-z]\w{0,9}$|^(Dockerfile|Makefile|Caddyfile|Jenkinsfile|Vagrantfile)$/i;
		const candidates = [];
		const attribute = info.match(/\b(?:filename|file|name|title|path)\s*=\s*("([^"]+)"|'([^']+)'|(\S+))/i);
		if (attribute) {
			candidates.push(attribute[2] || attribute[3] || attribute[4]);
		}
		const colon = info.match(/^[\w+#-]+:(\S+)/);
		if (colon) {
			candidates.push(colon[1]);
		}
		const words = info.split(/\s+/);
		if (words.length === 2) {
			candidates.push(words[1]);
		}
		candidates.push(String(before || '').trim().replace(/^[`*_"']+|[`*_"':]+$/g, ''));
		for (const candidate of candidates) {
			// only the last part of a path, and nothing that could make a strange download name
			const name = String(candidate || '').split(/[\\/]/).pop().replace(/[\x00-\x1f"<>|?*:]/g, '').trim();
			if (name && name.length <= 100 && looksLikeFile.test(name)) {
				return { name: name, named: true };
			}
		}
		const lower = language.toLowerCase();
		if (lower === 'dockerfile' || lower === 'docker') {
			return { name: 'Dockerfile', named: false };
		}
		return { name: 'file.' + (CODE_EXTENSIONS[lower] || 'txt'), named: false };
	}

	function formatTime(iso) {
		if (!iso) {
			return '';
		}
		const date = new Date(iso);
		return isNaN(date) ? '' : date.toLocaleString([], { dateStyle: 'short', timeStyle: 'short' });
	}

	function formatSize(bytes) {
		if (bytes < 1024) {
			return bytes + ' B';
		}
		if (bytes < 1024 * 1024) {
			return (bytes / 1024).toFixed(0) + ' KB';
		}
		return (bytes / 1024 / 1024).toFixed(1) + ' MB';
	}

	function fileUrl(id) {
		return API + 'files/' + id;
	}

	function copyText(text) {
		const done = function () {
			notify(t('Copied to clipboard'), 'success');
		};
		if (typeof copyToClipboard === 'function') {
			copyToClipboard(text).then(done);
		} else if (navigator.clipboard) {
			navigator.clipboard.writeText(text).then(done);
		}
	}

	function download(name, content, type) {
		const url = URL.createObjectURL(new Blob([content], { type: type }));
		const link = $('<a>').attr({ href: url, download: name }).appendTo('body');
		link[0].click();
		link.remove();
		setTimeout(function () {
			URL.revokeObjectURL(url);
		}, 1000);
	}

	function confirmDialog(title, text, confirmText) {
		if (window.Swal) {
			return Swal.fire({
				title: title,
				text: text,
				icon: 'warning',
				showCancelButton: true,
				confirmButtonText: confirmText,
				cancelButtonText: t('Cancel'),
				confirmButtonColor: '#ff7676',
				customClass: { popup: 'bg-org' },
			}).then(function (result) {
				return result.isConfirmed;
			});
		}
		return Promise.resolve(window.confirm(title + '\n' + text));
	}

	/* ===================== DOM ===================== */

	function searchAvailable() {
		const provider = activeInfo.plugins.includes['AICHAT-searchProvider-include'];
		return !!provider && provider !== 'none';
	}

	// The Web button only shows when the admin allows the model to use the web by itself
	function updateWebButton() {
		const on = state.prefs.web_tools !== false;
		$panel
			.find('.aichat-toggle-web')
			.toggle(state.webTools)
			.toggleClass('active', on)
			.attr('aria-pressed', String(on))
			.attr('title', on ? t('The AI may search and read web pages by itself. Click to turn off') : t('The AI does not use the web by itself. Click to turn on'));
	}

	// The Tools button only shows when there are tool servers (MCP) for this user
	function updateToolsButton() {
		const on = state.prefs.mcp_tools !== false;
		const names = state.toolServers.join(', ');
		$panel
			.find('.aichat-toggle-tools')
			.toggle(state.toolServers.length > 0)
			.toggleClass('active', on)
			.attr('aria-pressed', String(on))
			.attr('title', (on ? t('The AI may use these tools. Click to turn off') : t('The AI does not use these tools. Click to turn on')) + ': ' + names);
	}

	// Privacy mode of the open chat, or of the new chat that starts with the next message
	function privacyOn() {
		if (state.chat) {
			return !!state.chat.privacy;
		}
		if (state.newPrivacy !== null) {
			return state.newPrivacy;
		}
		return state.prefs.privacy ? state.prefs.privacy === 'on' : state.privacyDefault;
	}

	function updatePrivacyButton() {
		const on = privacyOn();
		const skipped = on && state.privacySkip.includes(currentModel());
		$panel
			.find('.aichat-toggle-privacy')
			.toggleClass('active', on && !skipped)
			.toggleClass('aichat-privacy-skipped', skipped)
			.attr('aria-pressed', String(on))
			.attr(
				'title',
				skipped
					? t('Privacy mode is on, but the admin lets this model see the real values. Web searches and image prompts still hide them')
					: on
						? t('Privacy mode is on: passwords, keys, addresses and names are hidden from the AI. Click to turn off for this chat')
						: t('Privacy mode is off: the AI gets everything as you write it. Click to turn on for this chat')
			);
		const pictures = on && !skipped && !state.imageOn && state.pending.some((file) => file.kind === 'image');
		$panel.find('.aichat-privacy-pictures').prop('hidden', !pictures);
	}

	async function togglePrivacy() {
		const on = !privacyOn();
		if (!state.chat) {
			state.newPrivacy = on;
			updatePrivacyButton();
			return;
		}
		const chat = state.chat;
		if (!on && chat.messages.length && !(await confirmDialog(t('Turn off privacy mode for this chat?'), t('The earlier messages of this chat are sent along with your next question, then with the real values.'), t('Turn off')))) {
			return;
		}
		chat.privacy = on;
		updatePrivacyButton();
		try {
			await api('PUT', 'chats/' + chat.id, { privacy: on });
		} catch (error) {
			chat.privacy = !on;
			updatePrivacyButton();
			notify(error.message);
		}
	}

	// "What the AI sees": the conversation as it is sent, with the hidden values marked
	async function openPrivacyView() {
		if (!state.chat || !state.chat.messages.length) {
			notify(t('Send a message first; there is nothing to show yet.'), 'info');
			return;
		}
		const $body = $panel.find('.aichat-privacy-body').html('<i class="fa fa-spinner fa-pulse"></i>');
		$panel.find('.aichat-privacy-overlay').addClass('show');
		let view;
		try {
			view = (await api('GET', 'chats/' + state.chat.id + '/privacy')).data;
		} catch (error) {
			$panel.find('.aichat-privacy-overlay').removeClass('show');
			notify(error.message);
			return;
		}
		const intro = !view.on
			? t('Privacy mode is off for this chat: everything is sent as it is.')
			: view.skipped
				? t('The admin lets this model see the real values, so everything is sent to it as it is.')
				: view.hidden
					? t('This is what goes along with your next question. Marked words are placeholders: point at one to see the real value, or click it to swap. Something private you can still read here was not recognised; add it to "Always hide" under Settings.')
					: t('Nothing private was recognised in this chat, so it is sent as it is. Add words to "Always hide" under Settings to hide them.');
		const roles = { system: t('Instructions'), user: t('You'), assistant: t('AI') };
		$body.html(
			`<p>${escapeHtml(intro)}</p>` +
				view.messages
					.map(
						(msg) => `<div class="aichat-privacy-message"><strong>${escapeHtml(roles[msg.role] || msg.role)}</strong><div>${msg.parts
							.map((part) =>
								Array.isArray(part)
									? `<button type="button" class="aichat-privacy-value" title="${escapeHtml(part[1])}" data-other="${escapeHtml(part[1])}">${escapeHtml(part[0])}</button>`
									: escapeHtml(part)
							)
							.join('')}${msg.shortened ? `<em> [${escapeHtml(t('shortened here, the AI gets all of it'))}]</em>` : ''}</div>${msg.images ? `<em><i class="fa fa-image me-1"></i>${msg.images} ${escapeHtml(t('picture(s), sent as they are'))}</em>` : ''}</div>`
					)
					.join('')
		);
	}

	function imagesAvailable() {
		return activeInfo.plugins.includes['AICHAT-images-include'] === true;
	}

	// The chat uses the theme's accent colour: the colour of its .btn-info buttons (like "New chat"), so it matches
	// whatever theme is chosen. Text on the user's bubbles turns dark when that colour is light.
	function applyThemeAccent() {
		const probe = $('<button type="button" class="btn btn-info" tabindex="-1" aria-hidden="true"></button>')
			.css({ position: 'absolute', left: '-9999px', top: 0 })
			.appendTo('body');
		const color = getComputedStyle(probe[0]).backgroundColor;
		probe.remove();
		const rgb = (color.match(/[\d.]+/g) || []).map(Number);
		// no usable colour (transparent, or the theme does not style .btn-info): keep the default
		if (rgb.length < 3 || (rgb.length > 3 && rgb[3] === 0)) {
			return;
		}
		const root = document.documentElement.style;
		root.setProperty('--aichat-accent', color);
		const lum = (0.2126 * rgb[0] + 0.7152 * rgb[1] + 0.0722 * rgb[2]) / 255;
		root.setProperty('--aichat-user-text', lum > 0.6 ? '#1d1f26' : '#fff');
	}

	// Days without activity after which a chat that is not kept is deleted; 0 = never
	function retentionDays() {
		return Math.max(0, parseInt(activeInfo.plugins.includes['AICHAT-retentionDays-include'], 10) || 0);
	}

	// When the server will delete the chat, or null when it stays
	function expiresAt(chat) {
		const days = retentionDays();
		const updated = new Date(chat.updated);
		if (!days || chat.keep || isNaN(updated)) {
			return null;
		}
		return new Date(updated.getTime() + days * 86400000);
	}

	function loadCollapsed() {
		try {
			state.collapsed = JSON.parse(localStorage.getItem('aichat-collapsed-folders') || '{}') || {};
		} catch (e) {
			state.collapsed = {};
		}
	}

	function saveCollapsed() {
		try {
			localStorage.setItem('aichat-collapsed-folders', JSON.stringify(state.collapsed));
		} catch (e) {
			// only a convenience
		}
	}

	// Name and colour of the chat button come from the plugin settings
	function styleLauncher() {
		const includes = activeInfo.plugins.includes;
		const label = trim(includes['AICHAT-launcherLabel-include']);
		const $launcher = $('.aichat-launcher');
		$launcher.find('.aichat-launcher-label').text(label.slice(0, 12));
		$launcher.toggleClass('aichat-launcher-long', label.length > 6);
		// the button already says "AI": no name (or just "AI") shows only that, a bit larger
		$launcher.toggleClass('aichat-launcher-noname', !label || label.toUpperCase() === 'AI');
		const color = trim(includes['AICHAT-launcherColor-include']);
		if (!color || !window.CSS || !CSS.supports('color', color)) {
			return;
		}
		$launcher[0].style.setProperty('--aichat-launcher-bg', color);
		// dark text on light colours so the icon and name stay readable
		const probe = $('<span>').css('color', color).appendTo('body');
		const rgb = (getComputedStyle(probe[0]).color.match(/[\d.]+/g) || []).map(Number);
		probe.remove();
		if (rgb.length >= 3) {
			const lum = (0.2126 * rgb[0] + 0.7152 * rgb[1] + 0.0722 * rgb[2]) / 255;
			$launcher[0].style.setProperty('--aichat-launcher-text', lum > 0.6 ? '#1d1f26' : '#fff');
		}
	}

	function buildDom() {
		const uploads = activeInfo.plugins.includes['AICHAT-uploads-include'] !== false;
		// Big chat bubble fixed in the bottom right corner of every page
		$('body')
			.addClass('aichat-enabled')
			.append(`<button type="button" class="aichat-launcher" title="${escapeHtml(t('AI Chat'))}" aria-label="${escapeHtml(t('Open AI Chat'))}" aria-expanded="false"><span class="aichat-launcher-icon" aria-hidden="true">AI</span><i class="fa fa-times" aria-hidden="true"></i><span class="aichat-launcher-label"></span></button>`);
		applyThemeAccent();
		styleLauncher();
		$('body').append(`
			<section class="aichat-panel" role="dialog" aria-label="${escapeHtml(t('AI Chat'))}">
				<aside class="aichat-sidebar">
					<div class="aichat-sidebar-head">
						<button type="button" class="btn btn-info btn-sm aichat-new"><i class="fa fa-plus me-1"></i> <span>${escapeHtml(t('New chat'))}</span></button>
						<button type="button" class="aichat-icon-btn aichat-new-folder" title="${escapeHtml(t('New folder'))}"><i class="fa fa-folder-o"></i><i class="fa fa-plus aichat-new-folder-plus"></i></button>
					</div>
					<input type="search" class="form-control form-control-sm aichat-search" placeholder="${escapeHtml(t('Search chats'))}">
					<ul class="aichat-chat-list" role="list"></ul>
					${retentionDays() ? `<div class="aichat-retention-note"><i class="fa fa-clock-o me-1"></i>${escapeHtml(t('Chats without activity are deleted after'))} ${retentionDays()} ${escapeHtml(t('days, unless you keep them.'))}</div>` : ''}
					<div class="aichat-sidebar-foot">
						<button type="button" class="aichat-icon-btn aichat-open-settings" title="${escapeHtml(t('Chat settings'))}"><i class="fa fa-sliders"></i>&nbsp;<span>${escapeHtml(t('Settings'))}</span></button>
						<button type="button" class="aichat-icon-btn aichat-delete-all" title="${escapeHtml(t('Delete all chats'))}"><i class="fa fa-trash"></i></button>
					</div>
				</aside>
				<div class="aichat-main">
					<header class="aichat-header">
						<button type="button" class="aichat-icon-btn aichat-toggle-sidebar" title="${escapeHtml(t('Chat history'))}"><i class="fa fa-bars"></i></button>
						<div class="aichat-title" title="${escapeHtml(t('Click to rename'))}"></div>
						<div class="aichat-model-wrap">
							<select class="aichat-model" aria-label="${escapeHtml(t('Model'))}"></select>
							<button type="button" class="aichat-icon-btn aichat-set-default" title="${escapeHtml(t('Make this my default model'))}"><i class="fa fa-star"></i></button>
						</div>
						<div class="dropdown">
							<button type="button" class="aichat-icon-btn" data-bs-toggle="dropdown" aria-expanded="false" title="${escapeHtml(t('More'))}"><i class="fa fa-ellipsis-v"></i></button>
							<ul class="dropdown-menu dropdown-menu-end">
								<li><a class="dropdown-item aichat-rename" href="#"><i class="fa fa-pencil fa-fw me-2"></i>${escapeHtml(t('Rename'))}</a></li>
								<li><a class="dropdown-item aichat-pin" href="#"><i class="fa fa-thumb-tack fa-fw me-2"></i><span>${escapeHtml(t('Pin'))}</span></a></li>
								${retentionDays() ? `<li><a class="dropdown-item aichat-keep" href="#"><i class="fa fa-bookmark-o fa-fw me-2"></i><span>${escapeHtml(t('Keep permanently'))}</span></a></li>` : ''}
								<li><a class="dropdown-item aichat-move" href="#"><i class="fa fa-folder-o fa-fw me-2"></i>${escapeHtml(t('Move to folder'))}</a></li>
								${shareAllowed() ? `<li><a class="dropdown-item aichat-share" href="#"><i class="fa fa-share-alt fa-fw me-2"></i>${escapeHtml(t('Share'))}</a></li>` : ''}
								<li><a class="dropdown-item aichat-privacy-view" href="#"><i class="fa fa-shield fa-fw me-2"></i>${escapeHtml(t('What the AI sees'))}</a></li>
								<li><a class="dropdown-item aichat-export-md" href="#"><i class="fa fa-file-text-o fa-fw me-2"></i>${escapeHtml(t('Export as Markdown'))}</a></li>
								<li><a class="dropdown-item aichat-export-json" href="#"><i class="fa fa-file-code-o fa-fw me-2"></i>${escapeHtml(t('Export as JSON'))}</a></li>
								<li><hr class="dropdown-divider"></li>
								<li><a class="dropdown-item text-danger aichat-delete" href="#"><i class="fa fa-trash fa-fw me-2"></i>${escapeHtml(t('Delete chat'))}</a></li>
							</ul>
						</div>
						<button type="button" class="aichat-icon-btn aichat-expand" title="${escapeHtml(t('Larger window'))}"><i class="fa fa-expand"></i></button>
						<button type="button" class="aichat-icon-btn aichat-close" title="${escapeHtml(t('Close'))}"><i class="fa fa-times"></i></button>
					</header>
					<div class="aichat-messages" aria-live="polite"></div>
					<div class="aichat-composer">
						<div class="aichat-composer-box">
							<div class="aichat-attachments aichat-pending"></div>
							<div class="aichat-privacy-pictures" hidden><i class="fa fa-exclamation-triangle me-1"></i>${escapeHtml(t('Privacy mode cannot hide what is visible in a picture.'))}</div>
							<textarea class="aichat-input" rows="1" placeholder="${escapeHtml(t('Send a message'))}" enterkeyhint="${touchTyping() ? 'enter' : 'send'}"></textarea>
							<div class="aichat-composer-row">
								<div>
									${uploads ? `<button type="button" class="aichat-icon-btn aichat-attach" title="${escapeHtml(t('Add images or files'))}"><i class="fa fa-paperclip"></i></button>
									<input type="file" class="aichat-file" multiple hidden>` : ''}
									${searchAvailable() ? `<button type="button" class="aichat-tool-toggle aichat-toggle-search" aria-pressed="false" title="${escapeHtml(t('Search the web before answering'))}"><i class="fa fa-globe"></i><span>${escapeHtml(t('Search'))}</span></button>` : ''}
									<button type="button" class="aichat-tool-toggle aichat-toggle-web" aria-pressed="true" style="display: none" title="${escapeHtml(t('Let the AI search and read web pages by itself when it needs to'))}"><i class="fa fa-compass"></i><span>${escapeHtml(t('Web'))}</span></button>
									<button type="button" class="aichat-tool-toggle aichat-toggle-tools" aria-pressed="true" style="display: none"><i class="fa fa-plug"></i><span>${escapeHtml(t('Tools'))}</span></button>
									${imagesAvailable() ? `<button type="button" class="aichat-tool-toggle aichat-toggle-image" aria-pressed="false" title="${escapeHtml(t('Create an image from your message'))}"><i class="fa fa-image"></i><span>${escapeHtml(t('Image'))}</span></button>` : ''}
									<button type="button" class="aichat-tool-toggle aichat-toggle-privacy" aria-pressed="false"><i class="fa fa-shield"></i><span>${escapeHtml(t('Privacy'))}</span></button>
									<span class="aichat-hint"></span>
								</div>
								${voiceMode('Input') !== 'off' ? `<button type="button" class="aichat-icon-btn aichat-dictate" title="${escapeHtml(t('Dictate'))}" aria-label="${escapeHtml(t('Dictate'))}" aria-pressed="false"><i class="fa fa-microphone"></i></button>` : ''}
								<button type="button" class="aichat-send" title="${escapeHtml(t('Send'))}" disabled><i class="fa fa-arrow-up"></i></button>
							</div>
						</div>
					</div>
					<div class="aichat-drop"><i class="fa fa-upload me-2"></i>${escapeHtml(t('Drop files to add them'))}</div>
					<div class="aichat-overlay aichat-share-overlay">
						<div class="aichat-dialog" role="dialog" aria-label="${escapeHtml(t('Share'))}">
							<h4>${escapeHtml(t('Share this chat'))}</h4>
							<div class="aichat-share-body"></div>
							<div class="d-flex justify-content-end gap-2 mt-3">
								<button type="button" class="btn btn-secondary btn-sm aichat-share-close">${escapeHtml(t('Close'))}</button>
							</div>
						</div>
					</div>
					<div class="aichat-overlay aichat-privacy-overlay">
						<div class="aichat-dialog aichat-dialog-wide" role="dialog" aria-label="${escapeHtml(t('What the AI sees'))}">
							<h4>${escapeHtml(t('What the AI sees'))}</h4>
							<div class="aichat-privacy-body"></div>
							<div class="d-flex justify-content-end gap-2 mt-3">
								<button type="button" class="btn btn-secondary btn-sm aichat-privacy-close">${escapeHtml(t('Close'))}</button>
							</div>
						</div>
					</div>
					<div class="aichat-overlay aichat-settings-overlay">
						<div class="aichat-dialog">
							<h4>${escapeHtml(t('Chat settings'))}</h4>
							<div class="form-group">
								<label for="aichat-pref-model">${escapeHtml(t('My default model'))}</label>
								<select id="aichat-pref-model" class="form-select aichat-pref-model"></select>
							</div>
							<div class="form-group">
								<label for="aichat-pref-prompt">${escapeHtml(t('Custom instructions (sent with every chat)'))}</label>
								<textarea id="aichat-pref-prompt" class="form-control aichat-pref-prompt" rows="5" maxlength="8000" placeholder="${escapeHtml(t('For example: answer briefly, I work with Docker and Linux.'))}"></textarea>
							</div>
							<div class="form-check form-switch mb-3">
								<input class="form-check-input aichat-pref-enter" type="checkbox" role="switch" id="aichat-pref-enter">
								<label class="form-check-label" for="aichat-pref-enter">${escapeHtml(t('Enter sends the message (Shift+Enter for a new line)'))}</label>
							</div>
							<div class="form-group">
								<label for="aichat-pref-privacy">${escapeHtml(t('Privacy mode for new chats'))}</label>
								<select id="aichat-pref-privacy" class="form-select aichat-pref-privacy"></select>
							</div>
							<div class="form-group">
								<label for="aichat-pref-always">${escapeHtml(t('Privacy mode: always hide (names, domains, a street; one per line or separated by commas)'))}</label>
								<textarea id="aichat-pref-always" class="form-control aichat-pref-always" rows="2" maxlength="8000"></textarea>
							</div>
							<div class="form-group">
								<label for="aichat-pref-never">${escapeHtml(t('Privacy mode: never hide'))}</label>
								<textarea id="aichat-pref-never" class="form-control aichat-pref-never" rows="2" maxlength="8000"></textarea>
							</div>
							<div class="form-group aichat-usage" hidden>
								<div class="d-flex align-items-center justify-content-between mb-1">
									<label class="mb-0">${escapeHtml(t('Usage limits'))}</label>
									<button type="button" class="aichat-icon-btn aichat-usage-refresh" title="${escapeHtml(t('Refresh'))}"><i class="fa fa-refresh"></i></button>
								</div>
								<div class="aichat-usage-list"></div>
							</div>
							<div class="d-flex justify-content-end gap-2">
								<button type="button" class="btn btn-secondary btn-sm aichat-settings-cancel">${escapeHtml(t('Cancel'))}</button>
								<button type="button" class="btn btn-info btn-sm aichat-settings-save">${escapeHtml(t('Save'))}</button>
							</div>
						</div>
					</div>
				</div>
			</section>
		`);
		$panel = $('.aichat-panel');
		loadCollapsed();
		bindEvents();
		updateCompact();
	}

	/* ===================== opening ===================== */

	async function openChat() {
		applyThemeAccent();
		$('body').addClass('aichat-open');
		$('.aichat-launcher').attr({ 'aria-expanded': 'true', 'aria-label': t('Close AI Chat') });
		if (isCompact()) {
			$panel.addClass('aichat-sidebar-hidden');
		}
		fitToScreen();
		// on touch screens a focused field opens the on-screen keyboard, which covers half the chat: wait for a tap
		if (!touchTyping()) {
			$panel.find('.aichat-input').trigger('focus');
		}
		if (state.initialized) {
			return;
		}
		state.initialized = true;
		renderNotice('<i class="fa fa-spinner fa-spin"></i>');
		try {
			await loadLibraries();
			const data = (await api('GET', 'models')).data;
			state.models = data.models;
			state.modelOwners = data.owners || {};
			state.defaultModel = data.defaultModel;
			state.prefs = data.prefs;
			state.webTools = !!data.webTools;
			state.privacyDefault = !!(data.privacy && data.privacy.default);
			state.privacySkip = (data.privacy && data.privacy.skip) || [];
			state.toolServers = data.toolServers || [];
			updateWebButton();
			updateToolsButton();
			buildModelSelect();
			updateHint();
			await refreshChats();
			// start with an empty chat; the history stays one click away in the sidebar
			showWelcome();
		} catch (error) {
			state.initialized = false;
			renderNotice('<i class="fa fa-exclamation-triangle me-2"></i>' + escapeHtml(error.message));
		}
	}

	/**
	 * Full screen chat instead of the floating window: on narrow screens, and on phones held sideways (wider than
	 * 768px, but too low for the floating window, which then lost its top). Phones and tablets are told apart by the
	 * screen's short side, which the on-screen keyboard does not change. The body gets the class aichat-compact.
	 */
	function isCompact() {
		if (window.innerWidth < 768) {
			return true;
		}
		return touchTyping() && Math.min(window.screen.width, window.screen.height) < 600;
	}

	/**
	 * Sets the body classes aichat.css sizes the chat with: aichat-compact (full screen, see isCompact()) or
	 * aichat-touch (tablets: the floating window without the chat bubble under it, which only took room there).
	 */
	function updateCompact() {
		const compact = isCompact();
		const $body = $('body');
		if (compact && !$body.hasClass('aichat-compact') && $panel) {
			// the history covers the whole chat in full screen: start with it closed
			$panel.addClass('aichat-sidebar-hidden');
		}
		$body.toggleClass('aichat-compact', compact).toggleClass('aichat-touch', !compact && touchTyping());
		return compact;
	}

	/**
	 * Phones and tablets: an on-screen keyboard covers the bottom of the screen, and the browser then pushes the whole
	 * page up, so the chat's header went out of sight. The chat is fitted to the part of the screen that is still
	 * visible instead: the header stays on top, the message list gets shorter and keeps showing its latest lines.
	 * Full screen on phones; on tablets only while the keyboard is open (the floating window fits otherwise).
	 */
	function fitToScreen() {
		const viewport = window.visualViewport;
		const compact = updateCompact();
		if (!viewport || !$panel) {
			return;
		}
		const keyboard = !compact && touchTyping() && viewport.height < window.innerHeight - 80;
		if (!$('body').hasClass('aichat-open') || (!compact && !keyboard)) {
			$panel.css({ top: '', bottom: '', height: '' });
			return;
		}
		const messages = $panel.find('.aichat-messages')[0];
		const fromBottom = messages ? messages.scrollHeight - messages.scrollTop - messages.clientHeight : 0;
		const margin = compact ? 0 : 8;
		$panel.css({ top: viewport.offsetTop + margin + 'px', bottom: 'auto', height: viewport.height - margin * 2 + 'px' });
		if (messages) {
			messages.scrollTop = messages.scrollHeight - messages.clientHeight - fromBottom;
		}
	}

	function closeChat() {
		stopSpeaking();
		stopDictation(true);
		$('body').removeClass('aichat-open');
		fitToScreen();
		$('.aichat-launcher').attr({ 'aria-expanded': 'false', 'aria-label': t('Open AI Chat') });
		$('.aichat-launcher').trigger('focus');
	}

	function renderNotice(html) {
		$panel.find('.aichat-messages').html('<div class="aichat-notice">' + html + '</div>');
	}

	/* ===================== models ===================== */

	function preferredModel() {
		const candidates = [state.prefs.default_model, state.defaultModel];
		for (const model of candidates) {
			if (model && state.models.includes(model)) {
				return model;
			}
		}
		return state.models[0] || '';
	}

	function buildModelSelect() {
		const $select = $panel.find('.aichat-model');
		if (state.modelSelect) {
			state.modelSelect.destroy();
			// until Tom Select is set up again, the plain select below is used
			state.modelSelect = null;
		}
		$select.empty();
		state.models.forEach(function (model) {
			$select.append($('<option>').val(model).text(model));
		});
		if (!state.models.length) {
			$select.append($('<option value="">').text(t('No models available')));
		}
		$select.val(preferredModel());
		if (state.models.length) {
			// Tom Select is fetched after start-up; until it is set up the plain select works on its own. If the list was
			// rebuilt in the meantime, the newest call sets it up.
			$select.off('change.aichatPlain').on('change.aichatPlain', function () {
				if (!state.modelSelect) {
					onModelChange(this.value);
				}
			});
			londerlandLoadLibrary('tomselect').then(function () {
				if ($select[0].tomselect) {
					return;
				}
				state.modelSelect = new TomSelect($select[0], {
					maxOptions: null,
					allowEmptyOption: false,
					onChange: onModelChange,
				});
			});
		} else {
			$select.addClass('form-select form-select-sm').on('change', function () {
				onModelChange(this.value);
			});
		}
		updateDefaultStar();
	}

	function currentModel() {
		return state.modelSelect ? state.modelSelect.getValue() : $panel.find('.aichat-model').val();
	}

	function setModel(model) {
		if (!model || !state.models.includes(model)) {
			model = preferredModel();
		}
		if (state.modelSelect) {
			state.modelSelect.setValue(model, true);
		} else {
			$panel.find('.aichat-model').val(model);
		}
		updateDefaultStar();
	}

	function onModelChange(model) {
		updateDefaultStar();
		if (state.chat && model) {
			state.chat.model = model;
			api('PUT', 'chats/' + state.chat.id, { model: model }).catch(function (error) {
				notify(error.message);
			});
		}
	}

	function updateDefaultStar() {
		updatePrivacyButton();
		const isDefault = currentModel() && currentModel() === state.prefs.default_model;
		$panel
			.find('.aichat-set-default')
			.toggleClass('active', !!isDefault)
			.attr('title', isDefault ? t('This is your default model') : t('Make this my default model'));
	}

	async function setDefaultModel() {
		const model = currentModel();
		if (!model) {
			return;
		}
		try {
			state.prefs = (await api('PUT', 'prefs', { default_model: model })).data;
			updateDefaultStar();
			notify(t('Default model set to') + ' ' + model, 'success');
		} catch (error) {
			notify(error.message);
		}
	}

	/* ===================== chat list ===================== */

	async function refreshChats() {
		const path = 'chats' + (state.search ? '?search=' + encodeURIComponent(state.search) : '');
		const [chats, folders] = await Promise.all([api('GET', path), api('GET', 'folders')]);
		state.chats = chats.data || [];
		state.folders = folders.data || [];
		renderChatList();
	}

	function chatGroup(chat) {
		if (chat.pinned) {
			return t('Pinned');
		}
		const updated = new Date(chat.updated);
		const today = new Date();
		today.setHours(0, 0, 0, 0);
		const days = (today - new Date(updated.getFullYear(), updated.getMonth(), updated.getDate())) / 86400000;
		if (days <= 0) {
			return t('Today');
		}
		if (days <= 1) {
			return t('Yesterday');
		}
		if (days <= 7) {
			return t('Previous 7 days');
		}
		if (days <= 30) {
			return t('Previous 30 days');
		}
		return t('Older');
	}

	function chatItem(chat) {
		const $item = $('<li class="aichat-chat-item" tabindex="0" role="button" draggable="true"></li>')
			.attr('data-id', chat.id)
			.toggleClass('active', !!(state.chat && state.chat.id === chat.id));
		const expires = expiresAt(chat);
		let tooltip = chat.title;
		if (chat.keep && retentionDays()) {
			tooltip += '\n' + t('Kept permanently');
		} else if (expires) {
			tooltip += '\n' + t('Deleted on') + ' ' + expires.toLocaleDateString() + ' ' + t('without new messages');
		}
		$item.append($('<span class="aichat-chat-title"></span>').text(chat.title).attr('title', tooltip));
		if (chat.keep && retentionDays()) {
			$item.append(`<i class="fa fa-bookmark aichat-chat-kept" title="${escapeHtml(t('Kept permanently'))}"></i>`);
		} else if (expires && expires - Date.now() < 3 * 86400000) {
			$item.append(`<i class="fa fa-hourglass-end aichat-chat-expiring" title="${escapeHtml(t('Deleted on') + ' ' + expires.toLocaleString())}"></i>`);
		}
		$item.append(
			`<span class="aichat-chat-actions">
				<button type="button" class="aichat-icon-btn aichat-item-pin" title="${escapeHtml(chat.pinned ? t('Unpin') : t('Pin'))}"><i class="fa fa-thumb-tack"></i></button>
				${retentionDays() ? `<button type="button" class="aichat-icon-btn aichat-item-keep${chat.keep ? ' active' : ''}" title="${escapeHtml(chat.keep ? t('Stop keeping') : t('Keep permanently'))}"><i class="fa fa-bookmark${chat.keep ? '' : '-o'}"></i></button>` : ''}
				<button type="button" class="aichat-icon-btn aichat-item-move" title="${escapeHtml(t('Move to folder'))}"><i class="fa fa-folder-o"></i></button>
				<button type="button" class="aichat-icon-btn aichat-item-delete" title="${escapeHtml(t('Delete chat'))}"><i class="fa fa-trash"></i></button>
			</span>`
		);
		return $item;
	}

	function renderChatList() {
		const $list = $panel.find('.aichat-chat-list').empty();
		// folders first (while searching only those with matches, opened), then the other chats by date
		state.folders.forEach(function (folder) {
			const chats = state.chats.filter((chat) => chat.folder_id === folder.id);
			if (state.search && !chats.length) {
				return;
			}
			const open = state.search || !state.collapsed[folder.id];
			const $folder = $('<li class="aichat-folder"></li>').attr('data-folder', folder.id).toggleClass('open', !!open);
			const $head = $('<div class="aichat-folder-head" tabindex="0" role="button"></div>').attr('aria-expanded', String(!!open));
			$head.append(`<i class="fa fa-chevron-right aichat-folder-caret"></i><i class="fa ${open ? 'fa-folder-open-o' : 'fa-folder-o'}"></i>`);
			$head.append($('<span class="aichat-folder-name"></span>').text(folder.name).attr('title', folder.name));
			$head.append($('<span class="aichat-folder-count"></span>').text(chats.length));
			$head.append(
				`<span class="aichat-chat-actions">
					<button type="button" class="aichat-icon-btn aichat-folder-rename" title="${escapeHtml(t('Rename folder'))}"><i class="fa fa-pencil"></i></button>
					<button type="button" class="aichat-icon-btn aichat-folder-delete" title="${escapeHtml(t('Delete folder'))}"><i class="fa fa-trash"></i></button>
				</span>`
			);
			const $children = $('<ul class="aichat-folder-chats" role="list"></ul>');
			if (!chats.length) {
				$children.append($('<li class="aichat-folder-empty"></li>').text(t('Drag chats here')));
			}
			chats.forEach((chat) => $children.append(chatItem(chat)));
			$folder.append($head, $children);
			$list.append($folder);
		});
		const loose = state.chats.filter((chat) => !chat.folder_id || !state.folders.some((folder) => folder.id === chat.folder_id));
		if (!state.chats.length) {
			$list.append($('<li class="aichat-empty-list"></li>').text(state.search ? t('No chats found') : t('No chats yet')));
			return;
		}
		const $loose = $('<li class="aichat-loose" data-folder="0"></li>');
		const $looseList = $('<ul class="aichat-loose-chats" role="list"></ul>');
		let lastGroup = null;
		loose.forEach(function (chat) {
			const group = chatGroup(chat);
			if (group !== lastGroup) {
				$looseList.append($('<li class="aichat-group-label"></li>').text(group));
				lastGroup = group;
			}
			$looseList.append(chatItem(chat));
		});
		if (state.folders.length && !loose.length && !state.search) {
			$looseList.append($('<li class="aichat-folder-empty"></li>').text(t('Drag a chat here to take it out of its folder')));
		}
		$loose.append($looseList);
		$list.append($loose);
	}

	/* ===================== messages ===================== */

	// Leaving a chat while it answers (another chat, a new chat): the server keeps writing the answer, and the
	// chat shows it again when it is opened
	function detachAnswer() {
		// also the moment the chat is left: nothing keeps talking or listening
		stopSpeaking();
		stopDictation(true);
		const detached = !!state.controller;
		if (state.controller) {
			const controller = state.controller;
			controller.detached = true;
			state.controller = null;
			controller.abort();
		}
		if (state.chat && (detached || state.chat.generating)) {
			watchTitle(state.chat.id);
		}
		clearTimeout(state.watchTimer);
	}

	// A new chat gets its title after its first answer: once the server is done with a chat that was left while it
	// answered, show that title in the history
	function watchTitle(id, failures = 0) {
		clearTimeout(state.titleTimers[id]);
		state.titleTimers[id] = setTimeout(async function () {
			delete state.titleTimers[id];
			// deleted, or open again (then the chat itself keeps the title up to date)
			if (!state.chats.some((c) => c.id === id) || (state.chat && state.chat.id === id)) {
				return;
			}
			let chat;
			try {
				chat = (await api('GET', 'chats/' + id)).data;
			} catch (error) {
				if (failures < 5) {
					watchTitle(id, failures + 1);
				}
				return;
			}
			if (chat.generating) {
				watchTitle(id);
				return;
			}
			const listed = state.chats.find((c) => c.id === id);
			if (listed && listed.title !== chat.title) {
				listed.title = chat.title;
				renderChatList();
			}
		}, 3000);
	}

	function showWelcome() {
		detachAnswer();
		state.chat = null;
		state.newPrivacy = null;
		state.pending = [];
		renderPending();
		setModel(preferredModel());
		$panel.find('.aichat-title').text(t('New chat'));
		$panel.find('.aichat-pin span').text(t('Pin'));
		updateKeepLabel();
		const suggestions = [t('Explain how Docker volumes work'), t('Write a short welcome text for my homelab'), t('Help me debug a bash script'), t('Summarize the file I upload')];
		$panel.find('.aichat-messages').html(`
			<div class="aichat-welcome">
				<h3>${escapeHtml(t('Well, well. A stranger.'))}</h3>
				<p>${escapeHtml(t("Something's broken, or you wouldn't be here. Tell me what, and we'll see whether it's worth fixing."))}</p>
				<div class="aichat-suggestions">${suggestions.map((text) => `<button type="button" class="aichat-suggestion">${escapeHtml(text)}</button>`).join('')}</div>
			</div>`);
		renderChatList();
		updateSendState();
	}

	async function loadChat(id) {
		detachAnswer();
		try {
			state.chat = (await api('GET', 'chats/' + id)).data;
		} catch (error) {
			notify(error.message);
			return;
		}
		state.pending = [];
		renderPending();
		setModel(state.chat.model);
		$panel.find('.aichat-title').text(state.chat.title);
		$panel.find('.aichat-pin span').text(state.chat.pinned ? t('Unpin') : t('Pin'));
		updateKeepLabel();
		renderMessages();
		renderChatList();
		if (isCompact()) {
			$panel.addClass('aichat-sidebar-hidden');
		}
		updateSendState();
		watchGenerating();
	}

	// Word, Excel, PowerPoint and OpenDocument files (their text is sent to the model)
	const DOCUMENT_EXTENSIONS = ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'];

	function fileExtension(name) {
		return (String(name || '').match(/\.([^.]+)$/) || ['', ''])[1].toLowerCase();
	}

	function documentIcon(name) {
		const extension = fileExtension(name);
		return extension === 'xlsx' || extension === 'ods' ? 'fa-file-excel-o' : extension === 'pptx' || extension === 'odp' ? 'fa-file-powerpoint-o' : 'fa-file-word-o';
	}

	function attachmentHtml(attachment, removable) {
		const name = escapeHtml(attachment.name);
		const remove = removable ? `<button type="button" class="aichat-attachment-remove" data-id="${escapeHtml(attachment.localId || attachment.id)}" title="${escapeHtml(t('Remove'))}">&times;</button>` : '';
		const uploading = attachment.uploading ? ' uploading' : '';
		if (attachment.kind === 'image') {
			const src = attachment.localUrl || fileUrl(attachment.id);
			const open = attachment.id ? ` href="${fileUrl(attachment.id)}" target="_blank" rel="noopener"` : '';
			return `<a class="aichat-attachment image${uploading}"${open} title="${name}"><img src="${escapeHtml(src)}" alt="${name}">${remove}</a>`;
		}
		const icon = attachment.kind === 'pdf' ? 'fa-file-pdf-o' : attachment.kind === 'document' ? documentIcon(attachment.name) : 'fa-file-text-o';
		const open = attachment.id ? ` href="${fileUrl(attachment.id)}"` : '';
		const spinner = attachment.uploading ? '<i class="fa fa-spinner fa-spin"></i>' : `<i class="fa ${icon}"></i>`;
		return `<a class="aichat-attachment${uploading}"${open} title="${name}">${spinner}<span>${name}</span>${attachment.size ? `<small class="text-muted">${formatSize(attachment.size)}</small>` : ''}${remove}</a>`;
	}

	function generatedImageHtml(image) {
		const url = fileUrl(image.id);
		return `<figure class="aichat-generated">
			<a href="${url}" target="_blank" rel="noopener"><img src="${url}" alt="${escapeHtml(image.prompt || image.name)}" loading="lazy"></a>
			<figcaption><span>${escapeHtml(image.prompt || '')}</span><a href="${url}" download="${escapeHtml(image.name)}" class="aichat-icon-btn" title="${escapeHtml(t('Download'))}"><i class="fa fa-download"></i></a></figcaption>
		</figure>`;
	}

	function hostName(url) {
		try {
			return new URL(url).hostname.replace(/^www\./, '');
		} catch (e) {
			return url;
		}
	}

	function sourcesHtml(sources, searches) {
		if (!sources || !sources.length) {
			return '';
		}
		const searched = searches && searches.length ? `<span class="aichat-searched">${escapeHtml(t('Searched'))}: ${searches.map((q) => '"' + escapeHtml(q) + '"').join(', ')}</span>` : '';
		const items = sources
			.map((source, index) => `<li><a href="${escapeHtml(source.url)}" target="_blank" rel="noopener noreferrer" title="${escapeHtml(source.snippet || '')}"><span class="aichat-source-number">${index + 1}</span><span class="aichat-source-title">${escapeHtml(source.title)}</span><span class="aichat-source-host">${escapeHtml(hostName(source.url))}</span></a></li>`)
			.join('');
		return `<details class="aichat-sources"><summary><i class="fa fa-globe me-1"></i>${escapeHtml(t('Sources'))} (${sources.length}) ${searched}</summary><ol>${items}</ol></details>`;
	}

	// Turns [1], [2] in an answer into links to the matching source
	function linkCitations(html, sources) {
		if (!sources || !sources.length) {
			return html;
		}
		const $html = $('<div>').html(html);
		const walker = document.createTreeWalker($html[0], NodeFilter.SHOW_TEXT);
		const nodes = [];
		while (walker.nextNode()) {
			if (/\[\d+\]/.test(walker.currentNode.nodeValue) && !$(walker.currentNode).closest('code, pre, a').length) {
				nodes.push(walker.currentNode);
			}
		}
		nodes.forEach(function (node) {
			const fragment = document.createDocumentFragment();
			node.nodeValue.split(/(\[\d+\])/).forEach(function (part) {
				const match = part.match(/^\[(\d+)\]$/);
				const source = match ? sources[parseInt(match[1], 10) - 1] : null;
				if (source) {
					const link = $('<a class="aichat-cite" target="_blank" rel="noopener noreferrer"></a>').attr({ href: source.url, title: source.title }).text(match[1]);
					fragment.appendChild(link[0]);
				} else {
					fragment.appendChild(document.createTextNode(part));
				}
			});
			node.parentNode.replaceChild(fragment, node);
		});
		return $html.html();
	}

	// Warnings about the answer, for example when web search could not be offered to the model
	function noticesHtml(notices) {
		if (!notices || !notices.length) {
			return '';
		}
		return notices.map((n) => `<div class="aichat-answer-notice"><i class="fa fa-exclamation-triangle me-2"></i>${escapeHtml(t(n))}</div>`).join('');
	}

	// Under an answer in privacy mode: how many values were hidden in it and its question; a click shows what was sent
	function privacyHtml(privacy) {
		if (!privacy || privacy.skipped) {
			return '';
		}
		const text = privacy.hidden ? privacy.hidden + ' ' + (privacy.hidden === 1 ? t('value hidden from the AI here') : t('values hidden from the AI here')) : t('Privacy mode: nothing to hide here');
		return `<button type="button" class="aichat-privacy-chip aichat-privacy-view" title="${escapeHtml(t('What the AI sees'))}"><i class="fa fa-shield me-1"></i>${escapeHtml(text)}</button>`;
	}

	/* ===================== tools (MCP) ===================== */

	const TOOL_STATUS = { done: ['fa-check', 'used'], failed: ['fa-exclamation-triangle', 'failed'], denied: ['fa-ban', 'not allowed'] };

	// Which tools were used for an answer, with what was sent to them
	function toolsHtml(tools) {
		if (!tools || !tools.length) {
			return '';
		}
		const rows = tools.map(function (call) {
			const [icon, label] = TOOL_STATUS[call.status] || TOOL_STATUS.failed;
			return `<li><i class="fa ${icon} fa-fw" aria-hidden="true"></i> <strong>${escapeHtml(call.server)}</strong>: ${escapeHtml(call.tool)} <span class="aichat-tool-status">(${escapeHtml(t(label))})</span><pre>${escapeHtml(call.arguments)}</pre></li>`;
		});
		return `<details class="aichat-tools-used"><summary><i class="fa fa-plug me-1"></i>${escapeHtml(t('Tools'))} (${tools.length})</summary><ul>${rows.join('')}</ul></details>`;
	}

	// The question whether the AI may use a tool: exactly what will be sent, as plain text
	function approvalHtml(approval) {
		if (!approval) {
			return '';
		}
		return `<div class="aichat-approval" role="alertdialog" aria-label="${escapeHtml(t('Allow this tool?'))}" data-approval="${escapeHtml(approval.id)}">
			<div><i class="fa fa-plug me-2"></i>${escapeHtml(t('The AI wants to use'))} <strong>${escapeHtml(approval.tool)}</strong> ${escapeHtml(t('of'))} <strong>${escapeHtml(approval.server)}</strong>. ${escapeHtml(t('It sends:'))}</div>
			<pre>${escapeHtml(approval.arguments)}</pre>
			${approval.shortened ? `<div class="aichat-approval-warning"><i class="fa fa-exclamation-triangle me-1"></i>${escapeHtml(t('Shortened here: more is sent than you see.'))}</div>` : ''}
			<div class="aichat-approval-buttons">
				<button type="button" class="btn btn-info btn-sm" data-answer="once">${escapeHtml(t('Allow once'))}</button>
				<button type="button" class="btn btn-secondary btn-sm" data-answer="all">${escapeHtml(t('Allow for this answer'))}</button>
				<button type="button" class="btn btn-danger btn-sm" data-answer="no">${escapeHtml(t('Do not allow'))}</button>
			</div>
		</div>`;
	}

	async function answerApproval(element) {
		const $card = $(element).closest('.aichat-approval');
		const id = $card.attr('data-approval');
		const chat = state.chat;
		if (!chat) {
			return;
		}
		$card.find('button').prop('disabled', true);
		try {
			await api('POST', 'chats/' + chat.id + '/approve', { id: id, answer: $(element).attr('data-answer') });
			if (chat.generating && chat.generating.approval && chat.generating.approval.id === id) {
				chat.generating.approval = null;
			}
			$card.remove();
		} catch (error) {
			$card.find('button').prop('disabled', false);
			notify(error.message);
		}
	}

	/* ===================== voice ===================== */

	// off, browser or server, as the admin chose
	function voiceMode(direction) {
		const mode = activeInfo.plugins.includes['AICHAT-voice' + direction + '-include'];
		return mode === 'browser' || mode === 'server' ? mode : 'off';
	}

	// Nothing can be hidden in sound: in privacy mode the voice server is only used when the admin allows it
	function voiceServerAllowed() {
		return !privacyOn() || activeInfo.plugins.includes['AICHAT-voicePrivate-include'] === true;
	}

	function showSpeaking() {
		$panel.find('.aichat-speak').each(function () {
			const on = !!state.voice && String(state.voice.id) === $(this).closest('.aichat-message').attr('data-id');
			$(this).toggleClass('active', on).attr({ title: on ? t('Stop reading') : t('Read aloud'), 'aria-pressed': String(on) }).find('i').attr('class', on ? 'fa fa-stop' : 'fa fa-volume-up');
		});
	}

	function stopSpeaking() {
		if (state.voice) {
			const voice = state.voice;
			state.voice = null;
			voice.stop();
			showSpeaking();
		}
	}

	function speak(msg) {
		const again = state.voice && state.voice.id === msg.id;
		stopSpeaking();
		if (again) {
			return;
		}
		if (voiceMode('Output') === 'server' && voiceServerAllowed()) {
			speakByServer(msg);
		} else {
			speakByDevice(msg);
		}
	}

	async function speakByServer(msg) {
		const audio = new Audio();
		const controller = new AbortController();
		let url = null;
		const voice = {
			id: msg.id,
			stop: function () {
				controller.abort();
				audio.pause();
				if (url) {
					URL.revokeObjectURL(url);
				}
			},
		};
		state.voice = voice;
		showSpeaking();
		const fetchPart = async function (part) {
			const response = await fetch(API + 'messages/' + msg.id + '/speech', { method: 'POST', headers: headers(), body: JSON.stringify({ part: part }), credentials: 'same-origin', signal: controller.signal });
			if (!response.ok || !(response.headers.get('Content-Type') || '').includes('audio/')) {
				let text = t('Reading aloud failed');
				try {
					text = (await response.json()).response.message || text;
				} catch (e) {
					// keep the default text
				}
				throw new Error(text);
			}
			return { blob: await response.blob(), parts: parseInt(response.headers.get('X-Speech-Parts'), 10) || 1 };
		};
		try {
			let next = fetchPart(0);
			for (let part = 0, parts = 1; part < parts; part++) {
				const sound = await next;
				parts = sound.parts;
				// the next part is made while this one plays
				next = part + 1 < parts ? fetchPart(part + 1) : null;
				if (next) {
					next.catch(function () {});
				}
				if (url) {
					URL.revokeObjectURL(url);
				}
				url = URL.createObjectURL(sound.blob);
				audio.src = url;
				await new Promise(function (resolve, reject) {
					audio.onended = resolve;
					audio.onerror = () => reject(new Error(t('The sound cannot be played')));
					controller.signal.addEventListener('abort', resolve);
					audio.play().catch(reject);
				});
				if (state.voice !== voice) {
					return;
				}
			}
		} catch (error) {
			if (state.voice === voice) {
				notify(error.message);
			}
		}
		if (state.voice === voice) {
			stopSpeaking();
		}
	}

	// Voices installed on the device only: the others send the text to the browser's maker
	function deviceVoices() {
		return new Promise(function (resolve) {
			const list = () => window.speechSynthesis.getVoices().filter((voice) => voice.localService);
			if (window.speechSynthesis.getVoices().length) {
				resolve(list());
				return;
			}
			const done = () => resolve(list());
			window.speechSynthesis.addEventListener('voiceschanged', done, { once: true });
			setTimeout(done, 1500);
		});
	}

	function speakableText(msg) {
		const $text = $('<div>').html(renderMarkdown(msg.content));
		$text.find('.aichat-code, pre, table').remove();
		$text.find('p, li, h1, h2, h3, h4, h5, h6, blockquote').append('\n');
		return $text
			.text()
			.replace(/\s?\[\d+\]/g, '')
			.replace(/https?:\/\/([^\s/]+)\S*/g, '$1')
			.trim();
	}

	async function speakByDevice(msg) {
		if (!window.speechSynthesis) {
			notify(t('This browser cannot read aloud'));
			return;
		}
		const voice = { id: msg.id, stop: () => window.speechSynthesis.cancel() };
		state.voice = voice;
		showSpeaking();
		const voices = await deviceVoices();
		if (state.voice !== voice) {
			return;
		}
		const language = (navigator.language || 'en').toLowerCase();
		const chosen = voices.find((v) => v.lang.toLowerCase().replace('_', '-') === language) || voices.find((v) => v.lang.toLowerCase().startsWith(language.slice(0, 2))) || voices.find((v) => v.default) || voices[0];
		// in short pieces: some browsers stop in the middle of a long text
		const pieces = (speakableText(msg).match(/[^.!?\n]+[.!?]*|\n/g) || []).map((piece) => piece.trim()).filter(Boolean);
		if (!chosen || !pieces.length) {
			notify(chosen ? t('There is nothing to read aloud here') : t('This device has no voices installed. Add one in its speech settings.'));
			stopSpeaking();
			return;
		}
		pieces.forEach(function (piece, index) {
			const utterance = new SpeechSynthesisUtterance(piece);
			utterance.voice = chosen;
			utterance.lang = chosen.lang;
			if (index === pieces.length - 1) {
				utterance.onend = utterance.onerror = function () {
					if (state.voice === voice) {
						stopSpeaking();
					}
				};
			}
			window.speechSynthesis.speak(utterance);
		});
	}

	function showDictation(mode) {
		$panel
			.find('.aichat-dictate')
			.toggleClass('recording', mode === 'recording')
			.prop('disabled', mode === 'busy')
			.attr({ title: mode === 'recording' ? t('Stop dictating') : t('Dictate'), 'aria-pressed': String(mode === 'recording') })
			.find('i')
			.attr('class', mode === 'recording' ? 'fa fa-stop' : mode === 'busy' ? 'fa fa-spinner fa-spin' : 'fa fa-microphone');
	}

	function addDictated(text) {
		const $input = $panel.find('.aichat-composer .aichat-input');
		const before = String($input.val());
		if (trim(text)) {
			state.composerClearedAt = 0;
			$input.val(before + (before && !/\s$/.test(before) ? ' ' : '') + trim(text)).trigger('input');
		}
	}

	// Stops listening; what was said is written in the message box, unless it is cancelled
	function stopDictation(cancel) {
		if (state.recording) {
			const recording = state.recording;
			state.recording = null;
			(cancel ? recording.cancel : recording.stop)();
		}
	}

	function dictate() {
		if (state.recording) {
			stopDictation(false);
			return;
		}
		stopSpeaking();
		if (!window.isSecureContext) {
			notify(t('The microphone only works when Londerland is opened over https'));
			return;
		}
		if (voiceMode('Input') === 'server') {
			if (!voiceServerAllowed()) {
				notify(t('Privacy mode is on for this chat, and nothing can be hidden in sound. Type your question, or turn privacy mode off for this chat.'), 'info');
				return;
			}
			dictateToServer();
			return;
		}
		if (privacyOn()) {
			notify(t('Privacy mode is on for this chat, and the browser may send the sound to its maker. Type your question, or turn privacy mode off for this chat.'), 'info');
			return;
		}
		dictateToBrowser();
	}

	function dictateToBrowser() {
		const Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
		if (!Recognition) {
			notify(t('This browser cannot turn speech into text'));
			return;
		}
		const recognition = new Recognition();
		recognition.lang = navigator.language || 'en';
		recognition.continuous = true;
		recognition.interimResults = false;
		let cancelled = false;
		const recording = {
			stop: () => recognition.stop(),
			cancel: function () {
				cancelled = true;
				recognition.abort();
			},
		};
		recognition.onresult = function (event) {
			for (let index = event.resultIndex; index < event.results.length && !cancelled; index++) {
				if (event.results[index].isFinal) {
					addDictated(event.results[index][0].transcript);
				}
			}
		};
		recognition.onerror = function (event) {
			if (!cancelled && event.error !== 'aborted' && event.error !== 'no-speech') {
				notify(event.error === 'not-allowed' ? t('The browser did not allow the microphone') : t('Dictation failed') + ' (' + event.error + ')');
			}
		};
		recognition.onend = function () {
			if (state.recording === recording) {
				state.recording = null;
			}
			showDictation(null);
		};
		state.recording = recording;
		recognition.start();
		showDictation('recording');
	}

	async function dictateToServer() {
		if (!navigator.mediaDevices || !window.MediaRecorder) {
			notify(t('This browser cannot record sound'));
			return;
		}
		const recording = { stop: function () {}, cancel: function () {} };
		state.recording = recording;
		let stream;
		try {
			stream = await navigator.mediaDevices.getUserMedia({ audio: true });
		} catch (error) {
			state.recording = null;
			notify(t('The browser did not allow the microphone'));
			return;
		}
		const release = () => stream.getTracks().forEach((track) => track.stop());
		if (state.recording !== recording) {
			// closed while the browser asked for permission
			release();
			return;
		}
		const type = ['audio/webm;codecs=opus', 'audio/mp4', 'audio/ogg;codecs=opus'].find((candidate) => MediaRecorder.isTypeSupported(candidate));
		const recorder = new MediaRecorder(stream, type ? { mimeType: type, audioBitsPerSecond: 48000 } : undefined);
		const chunks = [];
		let cancelled = false;
		// five minutes at most, so a forgotten microphone does not stay on
		const limit = setTimeout(() => stopDictation(false), 5 * 60 * 1000);
		recorder.ondataavailable = (event) => chunks.push(event.data);
		recorder.onstop = async function () {
			clearTimeout(limit);
			release();
			if (state.recording === recording) {
				state.recording = null;
			}
			if (cancelled) {
				showDictation(null);
				return;
			}
			showDictation('busy');
			const form = new FormData();
			form.append('audio', new Blob(chunks, { type: recorder.mimeType }), 'recording');
			form.append('privacy', String(privacyOn()));
			if (state.chat) {
				form.append('chat', state.chat.id);
			}
			try {
				const response = await fetch(API + 'voice/transcribe', { method: 'POST', headers: headers(false), body: form, credentials: 'same-origin' });
				const json = await response.json();
				if (!response.ok || json.response.result !== 'success') {
					throw new Error(json.response.message || t('Dictation failed'));
				}
				addDictated(json.response.data.text);
			} catch (error) {
				notify(error.message);
			}
			showDictation(null);
		};
		recording.stop = () => recorder.state !== 'inactive' && recorder.stop();
		recording.cancel = function () {
			cancelled = true;
			recording.stop();
		};
		recorder.start();
		showDictation('recording');
	}

	/* ===================== branches ===================== */

	// A new chat with everything up to this message; the original stays as it is
	async function branchChat(msg) {
		if (!msg || !msg.id || !state.chat) {
			return;
		}
		try {
			const branch = (await api('POST', 'chats/' + state.chat.id + '/branch', { message: msg.id })).data;
			await refreshChats();
			await loadChat(branch.id);
			notify(t('This is a new chat with everything up to that message. The original is still in the list.'), 'success');
			$panel.find('.aichat-composer .aichat-input').trigger('focus');
		} catch (error) {
			notify(error.message);
		}
	}

	function messageHtml(msg, isLast) {
		const classes = ['aichat-message', msg.role];
		if (isLast) {
			classes.push('last');
		}
		const meta = msg.meta || {};
		let body = '';
		if (msg.role === 'user' && msg.attachments && msg.attachments.length) {
			body += `<div class="aichat-attachments">${msg.attachments.map((a) => attachmentHtml(a, false)).join('')}</div>`;
		}
		if (msg.role === 'assistant') {
			body += noticesHtml(meta.notices);
			if (msg.reasoning) {
				body += `<details class="aichat-reasoning"><summary>${escapeHtml(t('Thinking'))}</summary><div class="aichat-reasoning-body">${escapeHtml(msg.reasoning)}</div></details>`;
			}
			const images = msg.attachments || [];
			if (msg.content || !images.length) {
				body += `<div class="aichat-bubble aichat-markdown">${msg.content ? linkCitations(renderMarkdown(msg.content), meta.sources) : `<em class="text-muted">${escapeHtml(t('(empty answer)'))}</em>`}</div>`;
			}
			if (images.length) {
				body += `<div class="aichat-generated-list">${images.map(generatedImageHtml).join('')}</div>`;
			}
			body += sourcesHtml(meta.sources, meta.searches);
			body += toolsHtml(meta.tools);
			body += privacyHtml(meta.privacy);
		} else if (msg.role === 'error') {
			body += `<div class="aichat-bubble"><i class="fa fa-exclamation-triangle me-2"></i>${escapeHtml(msg.content)}</div>`;
		} else if (msg.content) {
			body += `<div class="aichat-bubble">${escapeHtml(msg.content)}</div>`;
		}
		const actions = [];
		if (msg.role !== 'error') {
			actions.push(`<button type="button" class="aichat-icon-btn aichat-copy" title="${escapeHtml(t('Copy'))}"><i class="fa fa-copy"></i></button>`);
		}
		if (msg.role === 'assistant' && msg.id && msg.content && voiceMode('Output') !== 'off') {
			actions.push(`<button type="button" class="aichat-icon-btn aichat-speak" title="${escapeHtml(t('Read aloud'))}" aria-pressed="false"><i class="fa fa-volume-up"></i></button>`);
		}
		if (msg.role !== 'error' && msg.id) {
			actions.push(`<button type="button" class="aichat-icon-btn aichat-branch" title="${escapeHtml(t('Continue in a new chat from here'))}"><i class="fa fa-code-fork"></i></button>`);
		}
		if (msg.role === 'user') {
			actions.push(`<button type="button" class="aichat-icon-btn aichat-edit" title="${escapeHtml(t('Edit and send again'))}"><i class="fa fa-pencil"></i></button>`);
		}
		if ((msg.role === 'assistant' || msg.role === 'error') && isLast) {
			actions.push(`<button type="button" class="aichat-icon-btn aichat-regenerate" title="${escapeHtml(t('Answer again'))}"><i class="fa fa-refresh"></i></button>`);
		}
		const label = msg.role === 'assistant' && msg.model ? `<span>${escapeHtml(msg.model)}</span>&middot;` : '';
		return `<div class="${classes.join(' ')}" data-id="${msg.id || ''}">${body}<div class="aichat-meta">${label}<span>${escapeHtml(formatTime(msg.created))}</span>${actions.join('')}</div></div>`;
	}

	function renderMessages() {
		const $messages = $panel.find('.aichat-messages');
		const list = state.chat ? state.chat.messages : [];
		if (!list.length) {
			$messages.html(`<div class="aichat-notice">${escapeHtml(t('Ask anything to start this chat.'))}</div>`);
			return;
		}
		$messages.html(list.map((msg, index) => messageHtml(msg, index === list.length - 1)).join(''));
		showSpeaking();
		renderGenerating();
		scrollToBottom(true);
	}

	/* ===================== answers written while the chat was closed ===================== */

	// The answer the server is still writing for this chat (asked from a page that was closed or from another tab)
	function renderGenerating() {
		const $messages = $panel.find('.aichat-messages');
		$messages.find('.aichat-live').remove();
		const gen = state.chat && state.chat.generating;
		if (!gen) {
			return;
		}
		$messages.find('.aichat-message').removeClass('last');
		$messages.find('.aichat-regenerate').remove();
		const msg = {
			id: null,
			role: 'assistant',
			content: gen.answer,
			reasoning: gen.reasoning || null,
			attachments: gen.images || [],
			meta: { sources: gen.sources || [], notices: gen.notices || [], tools: gen.tools || [] },
			model: state.chat.model,
			created: new Date().toISOString(),
		};
		const $live = $(messageHtml(msg, true)).addClass('aichat-live last');
		$live.find('.aichat-icon-btn').remove();
		if (!gen.answer) {
			$live.find('.aichat-bubble').html('<span class="aichat-typing"><span></span><span></span><span></span></span>');
		} else {
			$live.find('.aichat-bubble').addClass('aichat-cursor');
		}
		$live.append(approvalHtml(gen.approval));
		const status = gen.status || (gen.answer || gen.approval ? '' : 'Answering...');
		if (status) {
			$live.prepend(`<div class="aichat-status"><i class="fa fa-spinner fa-spin me-2"></i>${escapeHtml(t(status))}</div>`);
		}
		$messages.append($live);
		scrollToBottom();
	}

	// Checks every few seconds until the background answer is stored, then shows the chat as saved
	function watchGenerating() {
		clearTimeout(state.watchTimer);
		if (!state.chat || !state.chat.generating || state.controller) {
			return;
		}
		const id = state.chat.id;
		state.watchTimer = setTimeout(async function () {
			if (!state.chat || state.chat.id !== id || state.controller) {
				return;
			}
			let chat;
			try {
				chat = (await api('GET', 'chats/' + id)).data;
			} catch (error) {
				watchGenerating();
				return;
			}
			if (!state.chat || state.chat.id !== id || state.controller) {
				return;
			}
			if (chat.generating) {
				state.chat.generating = chat.generating;
				renderGenerating();
			} else {
				state.chat = chat;
				$panel.find('.aichat-title').text(chat.title);
				const listed = state.chats.find((c) => c.id === chat.id);
				if (listed) {
					listed.title = chat.title;
				}
				renderMessages();
				renderChatList();
			}
			updateSendState();
			watchGenerating();
		}, 1500);
	}

	function scrollToBottom(force) {
		const el = $panel.find('.aichat-messages')[0];
		// keep following the answer unless the user scrolled up to read
		if (force || el.scrollHeight - el.scrollTop - el.clientHeight < 120) {
			el.scrollTop = el.scrollHeight;
		}
	}

	/* ===================== sending ===================== */

	function updateSendState() {
		const $send = $panel.find('.aichat-send');
		if (state.controller || (state.chat && state.chat.generating)) {
			$send.prop('disabled', false).addClass('stop').attr('title', t('Stop')).html('<i class="fa fa-stop"></i>');
			return;
		}
		const hasText = trim($panel.find('.aichat-input').val()) !== '';
		const uploading = state.pending.some((file) => file.uploading);
		// image mode needs a description but no chat model
		const ready = state.imageOn ? hasText && !uploading : (hasText || state.pending.length) && !uploading && state.models.length;
		$send.prop('disabled', !ready).removeClass('stop').attr('title', t('Send')).html('<i class="fa fa-arrow-up"></i>');
	}

	/**
	 * Phones and tablets: a short tap on the text of a message selected the word under the finger (Chrome's "Touch to
	 * Search" and similar browser features do that on plain text), and the tap also took the focus from the message
	 * field, so the on-screen keyboard closed. A short tap on plain message text is cancelled here, so neither
	 * happens; a long press still selects text as usual, and scrolling, links, buttons and other controls inside the
	 * messages are left alone. While text is selected a tap is not cancelled, so it can still clear the selection.
	 */
	function guardTextTaps(container) {
		if (!container) {
			return;
		}
		const interactive = 'a, button, input, textarea, select, label, summary, img, video, audio, [role="button"], [tabindex], [contenteditable=""], [contenteditable="true"]';
		let tap = null;
		container.addEventListener(
			'touchstart',
			function (e) {
				const touch = e.touches.length === 1 ? e.touches[0] : null;
				tap = touch ? { x: touch.clientX, y: touch.clientY, time: Date.now() } : null;
			},
			{ passive: true }
		);
		container.addEventListener(
			'touchmove',
			function (e) {
				const touch = e.touches[0];
				if (tap && touch && Math.hypot(touch.clientX - tap.x, touch.clientY - tap.y) > 10) {
					tap = null;
				}
			},
			{ passive: true }
		);
		container.addEventListener(
			'touchend',
			function (e) {
				const started = tap;
				tap = null;
				if (!started || e.touches.length || !e.cancelable || Date.now() - started.time > 400) {
					return;
				}
				const target = e.target.nodeType === 1 ? e.target : e.target.parentElement;
				if (!target || target.closest(interactive)) {
					return;
				}
				const selection = window.getSelection && window.getSelection();
				if (selection && !selection.isCollapsed) {
					return;
				}
				// no click follows, so the browser neither selects the word nor moves the focus away from the message field
				e.preventDefault();
			},
			{ passive: false }
		);
		container.addEventListener('touchcancel', function () {
			tap = null;
		});
	}

	// Phones and tablets: an on-screen keyboard has no Shift+Enter, so Enter makes a new line there and the send
	// button sends
	function touchTyping() {
		return window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
	}

	function updateHint() {
		$panel
			.find('.aichat-hint')
			.text(touchTyping() ? t('Enter for a new line, tap the arrow to send') : state.prefs.send_on_enter ? t('Enter to send, Shift+Enter for a new line') : t('Ctrl+Enter to send'));
	}

	async function ensureChat() {
		if (state.chat) {
			return state.chat;
		}
		const chat = (await api('POST', 'chats', { model: currentModel(), privacy: privacyOn() })).data;
		chat.messages = [];
		state.chat = chat;
		state.chats.unshift(chat);
		$panel.find('.aichat-title').text(chat.title);
		renderChatList();
		return chat;
	}

	async function send(options = {}) {
		stopSpeaking();
		stopDictation(true);
		if (state.controller || (state.chat && state.chat.generating)) {
			return;
		}
		const $input = $panel.find('.aichat-input');
		const content = options.content !== undefined ? options.content : trim($input.val());
		const files = options.regenerate ? [] : options.files || state.pending.filter((f) => f.id).map((f) => f.id);
		if (!options.regenerate && !content && !files.length) {
			return;
		}
		// empty the box right away, before anything is awaited: a phone keyboard otherwise writes the word it was
		// still composing back into the field after it was emptied
		const clearComposer = !options.regenerate && options.content === undefined;
		const pendingFiles = state.pending;
		if (clearComposer) {
			emptyComposer($input, content);
			state.pending = [];
			renderPending();
		}
		let chat;
		try {
			chat = await ensureChat();
		} catch (error) {
			if (clearComposer) {
				// nothing was sent: give the question back
				state.composerClearedAt = 0;
				if (!trim($input.val())) {
					$input.val(content).trigger('input');
				}
				state.pending = pendingFiles;
				renderPending();
			}
			notify(error.message);
			return;
		}
		const body = { model: currentModel(), content: content, files: files, search: state.searchOn, image: state.imageOn, privacy: !!chat.privacy };
		if (options.regenerate) {
			body.regenerate = true;
			const previous = chat.messages.slice().reverse().find((m) => m.role === 'assistant');
			const previousMeta = (previous && previous.meta) || {};
			body.image = !!previousMeta.image;
			body.search = !body.image && (state.searchOn || !!(previousMeta.searches && previousMeta.searches.length));
			// remove the old answer (and a failed attempt) from the view
			while (chat.messages.length && chat.messages[chat.messages.length - 1].role !== 'user') {
				chat.messages.pop();
			}
		}
		// the question shows right away; the server's copy (with its id) replaces it once it is stored
		let preview = null;
		if (!options.regenerate) {
			const attachments = options.attachments || (clearComposer ? pendingFiles : state.pending).filter((f) => f.id);
			preview = { id: null, role: 'user', content: content, attachments: attachments, created: new Date().toISOString() };
		}
		if (options.editFrom) {
			body.editFrom = options.editFrom;
			const index = chat.messages.findIndex((m) => m.id === options.editFrom);
			if (index >= 0) {
				chat.messages.splice(index);
			}
		}
		await stream(chat, body, preview);
	}

	/**
	 * Empties the message box after a question is sent. Phone keyboards (autocorrect, word suggestions) keep the
	 * word being typed in an unfinished composition; emptying the field does not end it, and the keyboard then
	 * writes the text back. Taking the focus away first makes the keyboard finish the composition, and for a short
	 * while afterwards text the keyboard still puts back is removed again.
	 */
	function emptyComposer($input, sent) {
		const el = $input[0];
		if (!el) {
			return;
		}
		if (touchTyping() && document.activeElement === el) {
			// also closes the on-screen keyboard, so the answer has the whole screen
			el.blur();
		}
		$input.val('').trigger('input');
		state.composerClearedAt = Date.now();
		state.composerSent = sent || '';
	}

	async function stream(chat, body, preview) {
		const $messages = $panel.find('.aichat-messages');
		if (!chat.messages.length) {
			$messages.empty();
		} else {
			renderMessages();
		}
		$messages.find('.aichat-message').removeClass('last');
		$messages.find('.aichat-regenerate').remove();
		const $answer = $(`<div class="aichat-message assistant last"><div class="aichat-status"></div><div class="aichat-notice-slot"></div><div class="aichat-reasoning-slot"></div><div class="aichat-bubble aichat-markdown"><span class="aichat-typing"><span></span><span></span><span></span></span></div><div class="aichat-generated-list"></div><div class="aichat-sources-slot"></div><div class="aichat-tools-slot"></div><div class="aichat-approval-slot"></div></div>`);
		let $preview = null;
		let questionStored = false;
		if (preview) {
			$preview = $(messageHtml(preview, false)).addClass('aichat-preview');
			$preview.find('.aichat-icon-btn').remove();
			$messages.append($preview);
		}
		$messages.append($answer);
		scrollToBottom(true);
		const controller = new AbortController();
		state.controller = controller;
		clearTimeout(state.watchTimer);
		updateSendState();
		let answer = '';
		let reasoning = '';
		let sources = [];
		let renderQueued = false;
		const setStatus = function (text) {
			$answer.find('.aichat-status').html(text ? `<i class="fa fa-spinner fa-spin me-2"></i>${escapeHtml(t(text))}` : '');
		};
		const render = function () {
			renderQueued = false;
			if (reasoning) {
				let $details = $answer.find('.aichat-reasoning');
				if (!$details.length) {
					$details = $(`<details class="aichat-reasoning" open><summary>${escapeHtml(t('Thinking'))}</summary><div class="aichat-reasoning-body"></div></details>`);
					$answer.find('.aichat-reasoning-slot').append($details);
				}
				$details.find('.aichat-reasoning-body').text(reasoning);
			}
			if (answer) {
				$answer.find('.aichat-reasoning').prop('open', false);
				$answer.find('.aichat-bubble').html(linkCitations(renderMarkdown(answer), sources)).addClass('aichat-cursor');
				setStatus('');
			}
			scrollToBottom();
		};
		const queueRender = function () {
			if (!renderQueued) {
				renderQueued = true;
				requestAnimationFrame(render);
			}
		};
		let finished = false;
		let stopped = false;
		try {
			const response = await fetch(API + 'chats/' + chat.id + '/stream', {
				method: 'POST',
				headers: headers(),
				body: JSON.stringify(body),
				credentials: 'same-origin',
				signal: controller.signal,
			});
			if (!response.ok || !(response.headers.get('Content-Type') || '').includes('text/event-stream')) {
				let text = t('The answer could not be started') + ' (' + response.status + ')';
				try {
					text = (await response.json()).response.message || text;
				} catch (e) {
					// keep default text
				}
				throw new Error(text);
			}
			const reader = response.body.getReader();
			const decoder = new TextDecoder();
			let buffer = '';
			for (;;) {
				const { value, done } = await reader.read();
				if (done) {
					break;
				}
				buffer += decoder.decode(value, { stream: true });
				let split;
				while ((split = buffer.indexOf('\n\n')) >= 0) {
					const raw = buffer.slice(0, split);
					buffer = buffer.slice(split + 2);
					const line = raw.split('\n').find((l) => l.startsWith('data:'));
					if (!line) {
						continue;
					}
					const event = JSON.parse(line.slice(5));
					switch (event.type) {
						case 'user':
							questionStored = true;
							chat.messages.push(event.message);
							if ($preview) {
								$preview.remove();
								$preview = null;
							}
							$answer.before(messageHtml(event.message, false));
							scrollToBottom(true);
							break;
						case 'status':
							setStatus(event.text);
							break;
						case 'notice':
							$answer.find('.aichat-notice-slot').html(noticesHtml(event.notices));
							break;
						case 'sources':
							sources = event.sources;
							$answer.find('.aichat-sources-slot').html(sourcesHtml(sources, []));
							break;
						case 'tools':
							$answer.find('.aichat-tools-slot').html(toolsHtml(event.tools));
							break;
						case 'approval':
							setStatus('');
							$answer.find('.aichat-approval-slot').html(approvalHtml(event.approval));
							scrollToBottom(true);
							break;
						case 'image':
							setStatus('');
							if (!answer) {
								$answer.find('.aichat-bubble').remove();
							}
							$answer.find('.aichat-generated-list').append(generatedImageHtml(event.image));
							scrollToBottom(true);
							break;
						case 'reasoning':
							reasoning += event.content;
							queueRender();
							break;
						case 'delta':
							answer += event.content;
							queueRender();
							break;
						case 'done':
							finished = true;
							chat.messages.push(event.message);
							break;
						case 'title':
							chat.title = event.title;
							$panel.find('.aichat-title').text(event.title);
							break;
						case 'error': {
							// the server keeps the error in the chat; with its id "Answer again" works after a reload too
							const failure = new Error(event.message);
							failure.stored = event.stored;
							throw failure;
						}
					}
				}
			}
			if (!finished) {
				throw new Error(t('The connection to the AI server was interrupted'));
			}
		} catch (error) {
			if (error.name === 'AbortError') {
				// stopped by the user: the server keeps what was written so far
				stopped = true;
				if (!controller.detached && (answer || reasoning)) {
					chat.messages.push({ id: null, role: 'assistant', content: answer, reasoning: reasoning || null, model: body.model, created: new Date().toISOString(), attachments: [] });
				}
			} else {
				chat.messages.push(error.stored || { id: null, role: 'error', content: error.message, attachments: [] });
			}
		} finally {
			if (controller.detached) {
				// the user opened another chat; this answer is finished on the server
				return;
			}
			state.controller = null;
			updateSendState();
			// the server refused the question before storing it: give the text back, so it is not lost
			const $input = $panel.find('.aichat-input');
			if (preview && !questionStored && preview.content && !trim($input.val())) {
				state.composerClearedAt = 0;
				$input.val(preview.content).trigger('input');
			}
			renderMessages();
			const index = state.chats.findIndex((c) => c.id === chat.id);
			if (index >= 0) {
				state.chats[index].title = chat.title;
				state.chats[index].updated = new Date().toISOString();
				state.chats.unshift(state.chats.splice(index, 1)[0]);
				state.chats.sort((a, b) => b.pinned - a.pinned);
			}
			renderChatList();
			// a stopped answer gets its real id from the server on the next load (and shows the end of it, if the
			// server was still finishing)
			if (stopped || chat.messages.some((m) => !m.id && m.role === 'assistant')) {
				setTimeout(function () {
					if (state.chat && state.chat.id === chat.id && !state.controller) {
						loadChat(chat.id);
					}
				}, 800);
			}
		}
	}

	// Closing the page does not stop an answer (it is stored for when the user comes back); this button does
	function stop() {
		if (state.chat && state.chat.id) {
			api('POST', 'chats/' + state.chat.id + '/stop').catch(function (error) {
				notify(error.message);
			});
		}
		if (state.controller) {
			state.controller.abort();
		}
	}

	/* ===================== uploads ===================== */

	function renderPending() {
		$panel.find('.aichat-pending').html(state.pending.map((file) => attachmentHtml(file, true)).join(''));
		updatePrivacyButton();
		updateSendState();
	}

	// Largest image file sent on: Claude refuses images over 10 MB once base64 encoded (4/3 of the file size)
	const MAX_IMAGE_BYTES = 7 * 1024 * 1024;

	function canvasBlob(canvas, type, quality) {
		return new Promise(function (resolve) {
			canvas.toBlob(resolve, type, quality);
		});
	}

	/**
	 * Makes a photo or screenshot smaller before upload: the longest side at most "Max Image Size (pixels)" and the
	 * file under MAX_IMAGE_BYTES. Smaller images upload faster and cost fewer tokens. GIFs (maybe animated) and images
	 * that are already small enough are left as they are; so is anything the browser cannot draw.
	 */
	async function shrinkImage(file) {
		const setting = parseInt(activeInfo.plugins.includes['AICHAT-imageMaxSide-include'], 10);
		const maxSide = isNaN(setting) ? 2000 : setting;
		if (!/^image\/(png|jpeg|webp)$/.test(file.type) || typeof createImageBitmap !== 'function') {
			return file;
		}
		let bitmap;
		try {
			bitmap = await createImageBitmap(file);
		} catch (e) {
			return file;
		}
		const scale = maxSide > 0 ? Math.min(1, maxSide / Math.max(bitmap.width, bitmap.height)) : 1;
		if (scale === 1 && file.size <= MAX_IMAGE_BYTES) {
			bitmap.close();
			return file;
		}
		const canvas = document.createElement('canvas');
		canvas.width = Math.max(1, Math.round(bitmap.width * scale));
		canvas.height = Math.max(1, Math.round(bitmap.height * scale));
		const context = canvas.getContext('2d');
		// screenshots stay PNG (sharp text) when that is small enough; otherwise JPEG, which has no transparency, so
		// transparent parts become white instead of black
		let blob = null;
		if (file.type === 'image/png') {
			context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
			blob = await canvasBlob(canvas, 'image/png');
		}
		// JPEG at falling quality; still too large (a huge photo with "0" as max size) = a quarter fewer pixels per try
		for (let attempt = 0; attempt < 6 && (!blob || blob.size > (blob.type === 'image/png' ? MAX_IMAGE_BYTES / 2 : MAX_IMAGE_BYTES)); attempt++) {
			if (attempt > 0) {
				canvas.width = Math.max(1, Math.round(canvas.width * 0.75));
				canvas.height = Math.max(1, Math.round(canvas.height * 0.75));
			}
			context.fillStyle = '#fff';
			context.fillRect(0, 0, canvas.width, canvas.height);
			context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
			for (const quality of [0.9, 0.8, 0.7]) {
				blob = await canvasBlob(canvas, 'image/jpeg', quality);
				if (!blob || blob.size <= MAX_IMAGE_BYTES) {
					break;
				}
			}
		}
		bitmap.close();
		if (!blob || blob.size >= file.size) {
			// could not do better than the original (the server leaves out images that are too large)
			return file;
		}
		const name = (file.name || 'pasted-image.png').replace(/\.[^.]*$/, '') + (blob.type === 'image/png' ? '.png' : '.jpg');
		return new File([blob], name, { type: blob.type });
	}

	function addFiles(fileList) {
		if (activeInfo.plugins.includes['AICHAT-uploads-include'] === false) {
			return;
		}
		const maxBytes = (parseInt(activeInfo.plugins.includes['AICHAT-maxUploadMB-include'], 10) || 20) * 1024 * 1024;
		Array.from(fileList).forEach(async function (file) {
			file = await shrinkImage(file);
			if (file.size > maxBytes) {
				notify(file.name + ': ' + t('file is too large'));
				return;
			}
			const pending = {
				localId: 'local-' + Math.random().toString(36).slice(2),
				name: file.name || 'pasted-image.png',
				size: file.size,
				kind: file.type.startsWith('image/') ? 'image' : file.type === 'application/pdf' ? 'pdf' : DOCUMENT_EXTENSIONS.includes(fileExtension(file.name)) ? 'document' : 'text',
				uploading: true,
				localUrl: file.type.startsWith('image/') ? URL.createObjectURL(file) : null,
			};
			state.pending.push(pending);
			renderPending();
			const form = new FormData();
			form.append('file', file, pending.name);
			fetch(API + 'files', { method: 'POST', headers: headers(false), body: form, credentials: 'same-origin' })
				.then((response) => response.json().then((json) => ({ ok: response.ok, json: json })))
				.then(function (result) {
					if (!result.ok || result.json.response.result !== 'success') {
						throw new Error(result.json.response.message || t('Upload failed'));
					}
					Object.assign(pending, result.json.response.data, { uploading: false });
				})
				.catch(function (error) {
					notify(pending.name + ': ' + error.message);
					state.pending = state.pending.filter((p) => p !== pending);
				})
				.finally(renderPending);
		});
	}

	/* ===================== actions ===================== */

	async function renameChat() {
		if (!state.chat) {
			return;
		}
		let title = state.chat.title;
		if (window.Swal) {
			const result = await Swal.fire({
				title: t('Rename chat'),
				input: 'text',
				inputValue: title,
				showCancelButton: true,
				confirmButtonText: t('Save'),
				cancelButtonText: t('Cancel'),
				customClass: { popup: 'bg-org' },
			});
			if (!result.isConfirmed) {
				return;
			}
			title = result.value;
		} else {
			title = window.prompt(t('Rename chat'), title);
		}
		if (!title || !trim(title)) {
			return;
		}
		try {
			const chat = (await api('PUT', 'chats/' + state.chat.id, { title: trim(title) })).data;
			state.chat.title = chat.title;
			$panel.find('.aichat-title').text(chat.title);
			state.chats.forEach((c) => c.id === chat.id && (c.title = chat.title));
			renderChatList();
		} catch (error) {
			notify(error.message);
		}
	}

	async function togglePin(id) {
		const chat = state.chats.find((c) => c.id === id) || state.chat;
		if (!chat) {
			return;
		}
		try {
			const updated = (await api('PUT', 'chats/' + id, { pinned: !chat.pinned })).data;
			state.chats.forEach((c) => c.id === id && (c.pinned = updated.pinned));
			if (state.chat && state.chat.id === id) {
				state.chat.pinned = updated.pinned;
				$panel.find('.aichat-pin span').text(updated.pinned ? t('Unpin') : t('Pin'));
			}
			await refreshChats();
		} catch (error) {
			notify(error.message);
		}
	}

	function updateKeepLabel() {
		const keep = !!(state.chat && state.chat.keep);
		$panel.find('.aichat-keep span').text(keep ? t('Stop keeping') : t('Keep permanently'));
		$panel.find('.aichat-keep i').toggleClass('fa-bookmark', keep).toggleClass('fa-bookmark-o', !keep);
	}

	// Applies a saved chat (keep, folder) to the list and the open chat
	function applyChatUpdate(updated) {
		state.chats.forEach((c) => c.id === updated.id && Object.assign(c, { keep: updated.keep, folder_id: updated.folder_id }));
		if (state.chat && state.chat.id === updated.id) {
			Object.assign(state.chat, { keep: updated.keep, folder_id: updated.folder_id });
			updateKeepLabel();
		}
		renderChatList();
	}

	async function toggleKeep(id) {
		const chat = state.chats.find((c) => c.id === id) || state.chat;
		if (!chat) {
			return;
		}
		try {
			const updated = (await api('PUT', 'chats/' + id, { keep: !chat.keep })).data;
			applyChatUpdate(updated);
			notify(updated.keep ? t('This chat is kept permanently') : t('This chat is deleted after') + ' ' + retentionDays() + ' ' + t('days without activity'), 'success');
		} catch (error) {
			notify(error.message);
		}
	}

	async function moveChat(id, folderId) {
		try {
			applyChatUpdate((await api('PUT', 'chats/' + id, { folder_id: folderId || null })).data);
		} catch (error) {
			notify(error.message);
		}
	}

	// Asks for the folder; "New folder..." creates one on the way
	async function pickFolder(id) {
		const chat = state.chats.find((c) => c.id === id) || state.chat;
		if (!chat) {
			return;
		}
		// a Map keeps the order (object keys that are numbers would be sorted by number)
		const options = new Map([['0', t('No folder')]]);
		state.folders.forEach((folder) => options.set(String(folder.id), folder.name));
		options.set('new', t('New folder...'));
		let choice;
		if (window.Swal) {
			const result = await Swal.fire({
				title: t('Move to folder'),
				input: 'select',
				inputOptions: options,
				inputValue: String(chat.folder_id || 0),
				showCancelButton: true,
				confirmButtonText: t('Move'),
				cancelButtonText: t('Cancel'),
				customClass: { popup: 'bg-org' },
			});
			if (!result.isConfirmed) {
				return;
			}
			choice = result.value;
		} else {
			choice = window.prompt(t('Folder name (empty = no folder)'), '');
			if (choice === null) {
				return;
			}
			const existing = state.folders.find((folder) => folder.name === trim(choice));
			choice = !trim(choice) ? '0' : existing ? String(existing.id) : 'new:' + trim(choice);
		}
		if (choice === 'new' || String(choice).startsWith('new:')) {
			const folder = await createFolder(choice === 'new' ? null : choice.slice(4));
			if (!folder) {
				return;
			}
			choice = folder.id;
		}
		await moveChat(id, parseInt(choice, 10) || 0);
	}

	async function askFolderName(title, value) {
		let name = value || '';
		if (window.Swal) {
			const result = await Swal.fire({
				title: title,
				input: 'text',
				inputValue: name,
				inputAttributes: { maxlength: 100 },
				showCancelButton: true,
				confirmButtonText: t('Save'),
				cancelButtonText: t('Cancel'),
				customClass: { popup: 'bg-org' },
			});
			if (!result.isConfirmed) {
				return null;
			}
			name = result.value;
		} else {
			name = window.prompt(title, name);
		}
		return name && trim(name) ? trim(name) : null;
	}

	async function createFolder(name) {
		name = name || (await askFolderName(t('New folder')));
		if (!name) {
			return null;
		}
		try {
			const folder = (await api('POST', 'folders', { name: name })).data;
			state.folders.push(folder);
			state.folders.sort((a, b) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' }));
			renderChatList();
			return folder;
		} catch (error) {
			notify(error.message);
			return null;
		}
	}

	async function renameFolder(id) {
		const folder = state.folders.find((f) => f.id === id);
		const name = folder ? await askFolderName(t('Rename folder'), folder.name) : null;
		if (!name) {
			return;
		}
		try {
			folder.name = (await api('PUT', 'folders/' + id, { name: name })).data.name;
			state.folders.sort((a, b) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' }));
			renderChatList();
		} catch (error) {
			notify(error.message);
		}
	}

	async function deleteFolder(id) {
		const folder = state.folders.find((f) => f.id === id);
		if (!folder) {
			return;
		}
		const ok = await confirmDialog(t('Delete folder?'), folder.name + ': ' + t('the chats in it are not deleted, they move back to the list.'), t('Delete'));
		if (!ok) {
			return;
		}
		try {
			await api('DELETE', 'folders/' + id);
			state.folders = state.folders.filter((f) => f.id !== id);
			state.chats.forEach((c) => c.folder_id === id && (c.folder_id = null));
			if (state.chat && state.chat.folder_id === id) {
				state.chat.folder_id = null;
			}
			renderChatList();
		} catch (error) {
			notify(error.message);
		}
	}

	async function deleteChat(id) {
		const chat = state.chats.find((c) => c.id === id);
		const ok = await confirmDialog(t('Delete chat?'), chat ? chat.title : '', t('Delete'));
		if (!ok) {
			return;
		}
		try {
			await api('DELETE', 'chats/' + id);
			state.chats = state.chats.filter((c) => c.id !== id);
			if (state.chat && state.chat.id === id) {
				showWelcome();
			}
			renderChatList();
		} catch (error) {
			notify(error.message);
		}
	}

	async function deleteAll() {
		const ok = await confirmDialog(t('Delete all chats?'), t('This removes your whole chat history, kept chats, folders and uploaded files.'), t('Delete all'));
		if (!ok) {
			return;
		}
		try {
			await api('DELETE', 'chats');
			state.chats = [];
			state.folders = [];
			showWelcome();
		} catch (error) {
			notify(error.message);
		}
	}

	function exportChat(format) {
		if (!state.chat) {
			return;
		}
		const safe = (state.chat.title || 'chat').replace(/[^\w\- ]+/g, '').trim().replace(/\s+/g, '-') || 'chat';
		if (format === 'json') {
			download(safe + '.json', JSON.stringify(state.chat, null, 2), 'application/json');
			return;
		}
		const lines = ['# ' + state.chat.title, ''];
		state.chat.messages.forEach(function (msg) {
			if (msg.role === 'error') {
				return;
			}
			lines.push('## ' + (msg.role === 'user' ? activeInfo.user.username : msg.model || 'Assistant') + ' (' + formatTime(msg.created) + ')', '');
			(msg.attachments || []).forEach((a) => lines.push('*' + t('Attachment') + ': ' + a.name + '*'));
			lines.push(msg.content || '', '');
		});
		download(safe + '.md', lines.join('\n'), 'text/markdown');
	}

	/* ===================== public links ===================== */

	// The server checks this too; here it only decides whether Share is in the menu
	function shareAllowed() {
		const includes = activeInfo.plugins.includes || {};
		if (includes['AICHAT-share-include'] !== true) {
			return false;
		}
		const groups = String(includes['AICHAT-shareGroups-include'] || '').trim();
		return groups === '' || groups.split(',').map((id) => trim(id)).includes(String(parseInt(activeInfo.user.groupID, 10)));
	}

	function shareLink(share) {
		return new URL(share.url, location.href).href;
	}

	function renderShare(share) {
		const $body = $panel.find('.aichat-share-body');
		if (!share) {
			$body.html(`
				<p>${escapeHtml(t('Anyone with the link can read this chat, without logging in. The link shows the questions and answers as they are now; later messages are not added.'))}</p>
				<p class="aichat-share-note"><i class="fa fa-eye-slash me-1"></i>${escapeHtml(t('Not shared: attached files and pictures, your custom instructions, the AI\'s reasoning and your name.'))}</p>
				${state.chat && state.chat.privacy ? `<p class="aichat-share-note"><i class="fa fa-exclamation-triangle me-1"></i>${escapeHtml(t('Privacy mode only hides values from the AI: the shared page shows the real ones.'))}</p>` : ''}
				<div class="form-group">
					<label for="aichat-share-days">${escapeHtml(t('The link works for'))}</label>
					<select id="aichat-share-days" class="form-select form-select-sm aichat-share-days">
						<option value="1">${escapeHtml(t('1 day'))}</option>
						<option value="7" selected>${escapeHtml(t('7 days'))}</option>
						<option value="30">${escapeHtml(t('30 days'))}</option>
						<option value="90">${escapeHtml(t('90 days'))}</option>
						<option value="365">${escapeHtml(t('1 year'))}</option>
						<option value="0">${escapeHtml(t('Until I stop it'))}</option>
					</select>
				</div>
				<button type="button" class="btn btn-info btn-sm aichat-share-create"><i class="fa fa-link me-1"></i>${escapeHtml(t('Create link'))}</button>`);
			return;
		}
		const link = shareLink(share);
		const expires = share.expires ? t('Works until') + ' ' + formatTime(share.expires) : t('Works until you stop it');
		$body.html(`
			<div class="form-group">
				<label for="aichat-share-link">${escapeHtml(t('Public link'))}</label>
				<div class="input-group input-group-sm">
					<input id="aichat-share-link" class="form-control aichat-share-link" readonly value="${escapeHtml(link)}">
					<button type="button" class="btn btn-info aichat-share-copy" title="${escapeHtml(t('Copy'))}"><i class="fa fa-copy"></i></button>
					<a class="btn btn-secondary" href="${escapeHtml(link)}" target="_blank" rel="noopener noreferrer" title="${escapeHtml(t('Open'))}"><i class="fa fa-external-link"></i></a>
				</div>
			</div>
			<p class="aichat-share-note">${escapeHtml(t('Shared'))} ${escapeHtml(formatTime(share.created))} · ${escapeHtml(expires)} · ${escapeHtml(t('Opened'))} ${parseInt(share.views, 10) || 0}×</p>
			<div class="d-flex flex-wrap gap-2">
				<button type="button" class="btn btn-secondary btn-sm aichat-share-create" title="${escapeHtml(t('A new link with the chat as it is now; the old link stops working'))}"><i class="fa fa-refresh me-1"></i>${escapeHtml(t('Update with new messages'))}</button>
				<button type="button" class="btn btn-danger btn-sm aichat-share-stop"><i class="fa fa-ban me-1"></i>${escapeHtml(t('Stop sharing'))}</button>
			</div>
			<input type="hidden" class="aichat-share-days" value="${share.expires ? Math.max(1, Math.round((new Date(share.expires) - new Date(share.created)) / 86400000)) : 0}">`);
	}

	async function openShare() {
		if (!state.chat) {
			notify(t('Send a message first; there is nothing to share yet.'), 'info');
			return;
		}
		$panel.find('.aichat-share-body').html('<i class="fa fa-spinner fa-pulse"></i>');
		$panel.find('.aichat-share-overlay').addClass('show');
		try {
			renderShare((await api('GET', 'chats/' + state.chat.id + '/share')).data);
		} catch (error) {
			$panel.find('.aichat-share-overlay').removeClass('show');
			notify(error.message);
		}
	}

	async function createShare() {
		const days = parseInt($panel.find('.aichat-share-days').val(), 10) || 0;
		const $button = $panel.find('.aichat-share-create').prop('disabled', true);
		try {
			const share = (await api('POST', 'chats/' + state.chat.id + '/share', { days: days })).data;
			renderShare(share);
			copyText(shareLink(share));
		} catch (error) {
			notify(error.message);
			$button.prop('disabled', false);
		}
	}

	async function stopShare() {
		if (!(await confirmDialog(t('Stop sharing?'), t('The link stops working for everyone.'), t('Stop sharing')))) {
			return;
		}
		try {
			await api('DELETE', 'chats/' + state.chat.id + '/share');
			renderShare(null);
			notify(t('The link no longer works'), 'success');
		} catch (error) {
			notify(error.message);
		}
	}

	function openSettings() {
		const $select = $panel.find('.aichat-pref-model').empty();
		$select.append($('<option value="">').text(t('Server default') + (state.defaultModel ? ' (' + state.defaultModel + ')' : '')));
		state.models.forEach((model) => $select.append($('<option>').val(model).text(model)));
		$select.val(state.prefs.default_model || '');
		$panel.find('.aichat-pref-prompt').val(state.prefs.system_prompt || '');
		$panel.find('.aichat-pref-enter').prop('checked', state.prefs.send_on_enter !== false);
		$panel
			.find('.aichat-pref-privacy')
			.empty()
			.append($('<option value="">').text(t('Server default') + ' (' + (state.privacyDefault ? t('on') : t('off')) + ')'), $('<option value="on">').text(t('On')), $('<option value="off">').text(t('Off')))
			.val(state.prefs.privacy || '');
		$panel.find('.aichat-pref-always').val(state.prefs.privacy_always || '');
		$panel.find('.aichat-pref-never').val(state.prefs.privacy_never || '');
		$panel.find('.aichat-settings-overlay').addClass('show');
		if (usageVisible()) {
			$panel.find('.aichat-usage').prop('hidden', false);
			loadUsage(false);
		}
	}

	// The server checks this too; here it only decides whether the usage block is shown
	function usageVisible() {
		const mode = (activeInfo.plugins.includes || {})['AICHAT-usage-include'];
		return mode === 'all' || (mode === 'admin' && parseInt(activeInfo.user.groupID, 10) <= 1);
	}

	function timeUntil(iso) {
		const ms = new Date(iso).getTime() - Date.now();
		if (!iso || isNaN(ms)) {
			return '';
		}
		if (ms <= 0) {
			return t('resets now');
		}
		const minutes = Math.round(ms / 60000);
		const days = Math.floor(minutes / 1440);
		const hours = Math.floor((minutes % 1440) / 60);
		const parts = days ? [days + t('d'), hours + t('h')] : hours ? [hours + t('h'), (minutes % 60) + t('m')] : [minutes + t('m')];
		return t('resets in') + ' ' + parts.join(' ');
	}

	// OmniRoute model IDs start with the provider's short alias (cc/claude-..., cx/gpt-...)
	const PROVIDER_ALIASES = { cc: 'claude', cx: 'codex', gh: 'github', kr: 'kiro', cu: 'cursor' };
	// Providers that serve the same family of models: used when the exact provider has no connection in the list
	const PROVIDER_FAMILIES = [
		{ test: /claude|opus|sonnet|haiku|anthropic/i, providers: ['claude', 'anthropic'] },
		{ test: /gpt|codex|chatgpt|openai|(^|\/)o\d/i, providers: ['codex', 'codex-app-server', 'openai'] },
		{ test: /gemini/i, providers: ['gemini', 'gemini-cli', 'antigravity'] },
	];

	// The OmniRoute provider behind a model: owned_by from /models, else the prefix of its ID. Null when unknown,
	// for example for a combo or a model added under Extra Models without a prefix.
	function modelProvider(model) {
		const owner = String((state.modelOwners || {})[model] || '').toLowerCase();
		if (owner && owner !== 'combo' && owner !== 'system') {
			return owner;
		}
		const prefix = String(model || '').includes('/') ? String(model).split('/')[0].toLowerCase() : '';
		return prefix ? PROVIDER_ALIASES[prefix] || prefix : null;
	}

	// The usage connections that belong to a model: its own provider, else the providers of its model family
	function usageForModel(model, connections) {
		const provider = modelProvider(model);
		const providerOf = (connection) => String(connection.provider).toLowerCase();
		if (provider) {
			const own = connections.filter((connection) => providerOf(connection) === provider);
			if (own.length) {
				return { label: provider, list: own };
			}
		}
		const family = PROVIDER_FAMILIES.find((entry) => entry.test.test(String(provider || '') + ' ' + String(model || '')));
		if (family) {
			return { label: provider || family.providers[0], list: connections.filter((connection) => family.providers.includes(providerOf(connection))) };
		}
		return { label: provider, list: provider ? [] : null };
	}

	async function loadUsage(refresh) {
		const $list = $panel.find('.aichat-usage-list');
		const $button = $panel.find('.aichat-usage-refresh').prop('disabled', true);
		$list.html('<div class="aichat-usage-note"><i class="fa fa-spinner fa-spin me-1"></i>' + escapeHtml(t('Loading...')) + '</div>');
		try {
			state.usage = (await api('GET', 'usage' + (refresh ? '?refresh=1' : ''))).data || [];
			state.usageShowAll = false;
			renderUsage();
		} catch (error) {
			$list.html($('<div class="aichat-usage-note">').text(error.message));
		} finally {
			$button.prop('disabled', false);
		}
	}

	// Shows the limits of the selected model's provider; the other providers stay one click away
	function renderUsage() {
		const $list = $panel.find('.aichat-usage-list').empty();
		const all = state.usage || [];
		const model = currentModel();
		const match = usageForModel(model, all);
		const own = match.list || all;
		const others = all.length - own.length;
		const connections = state.usageShowAll ? all : own;
		$('<div class="aichat-usage-note mb-2">')
			.text(t('Selected model') + ': ' + model + (match.label ? ' (' + match.label + ')' : ' (' + t('provider unknown, showing all') + ')'))
			.appendTo($list);
		if (match.list && !own.length) {
			$('<div class="aichat-usage-note mb-2">')
				.text(t('No usage limits reported for this provider.') + ' ' + t('OmniRoute only reports them for subscriptions such as Claude Code or Codex, not for API keys that are paid per use; an admin may also have left this provider out.'))
				.appendTo($list);
		} else if (!all.length) {
			$('<div class="aichat-usage-note">').text(t('No connection reports usage limits yet.')).appendTo($list);
		}
		if (match.list && others > 0) {
			$('<button type="button" class="btn btn-link btn-sm p-0 mb-2 aichat-usage-toggle">')
				.text(state.usageShowAll ? t('Only show this model\'s provider') : t('Show all providers') + ' (' + all.length + ')')
				.appendTo($list);
		}
		connections.forEach(function (connection) {
			const $item = $('<div class="aichat-usage-item">');
			const title = connection.name + (connection.plan ? ' (' + connection.plan + ')' : '');
			$('<div class="aichat-usage-name">').text(title).attr('title', connection.provider).appendTo($item);
			if (connection.message) {
				$('<div class="aichat-usage-note">').text(connection.message).appendTo($item);
			}
			connection.windows.forEach(function (limit) {
				const level = limit.percent >= 90 ? 'high' : limit.percent >= 70 ? 'mid' : 'low';
				const $row = $('<div class="aichat-usage-row">').appendTo($item);
				$('<div class="aichat-usage-label">')
					.append($('<span>').text(limit.label))
					.append($('<span>').text(Math.round(limit.percent) + '%'))
					.appendTo($row);
				$('<div class="aichat-usage-bar">')
					.append($('<div>').addClass('aichat-usage-fill aichat-usage-' + level).css('width', limit.percent + '%'))
					.appendTo($row);
				const reset = timeUntil(limit.resetAt);
				if (reset) {
					$('<div class="aichat-usage-reset">').text(reset).appendTo($row);
				}
			});
			$list.append($item);
		});
	}

	async function saveSettings() {
		try {
			state.prefs = (
				await api('PUT', 'prefs', {
					default_model: $panel.find('.aichat-pref-model').val() || null,
					system_prompt: $panel.find('.aichat-pref-prompt').val(),
					send_on_enter: $panel.find('.aichat-pref-enter').prop('checked'),
					privacy: $panel.find('.aichat-pref-privacy').val() || null,
					privacy_always: $panel.find('.aichat-pref-always').val(),
					privacy_never: $panel.find('.aichat-pref-never').val(),
				})
			).data;
			$panel.find('.aichat-settings-overlay').removeClass('show');
			updateHint();
			updateDefaultStar();
			if (!state.chat) {
				setModel(preferredModel());
			}
			notify(t('Settings saved'), 'success');
		} catch (error) {
			notify(error.message);
		}
	}

	function findMessage(element) {
		const id = parseInt($(element).closest('.aichat-message').attr('data-id'), 10);
		const index = $(element).closest('.aichat-message').index();
		return state.chat ? state.chat.messages.find((m) => m.id === id) || state.chat.messages[index] : null;
	}

	function editMessage(msg) {
		if (!msg || !msg.id || state.controller) {
			return;
		}
		const $message = $panel.find('.aichat-message[data-id="' + msg.id + '"]');
		const $editor = $(`
			<div class="aichat-composer-box w-100">
				<textarea class="aichat-input" rows="3"></textarea>
				<div class="aichat-composer-row">
					<span class="aichat-hint">${escapeHtml(t('Sending removes the answers after this message'))}</span>
					<div class="d-flex gap-2">
						<button type="button" class="btn btn-secondary btn-sm aichat-edit-cancel">${escapeHtml(t('Cancel'))}</button>
						<button type="button" class="btn btn-info btn-sm aichat-edit-send">${escapeHtml(t('Send'))}</button>
					</div>
				</div>
			</div>`);
		$editor.find('textarea').val(msg.content);
		$message.find('.aichat-bubble, .aichat-meta').hide();
		$message.append($editor);
		$editor.find('textarea').trigger('focus');
		$editor.on('click', '.aichat-edit-cancel', function () {
			$editor.remove();
			$message.find('.aichat-bubble, .aichat-meta').show();
		});
		$editor.on('click', '.aichat-edit-send', function () {
			const text = trim($editor.find('textarea').val());
			if (!text) {
				return;
			}
			send({ content: text, editFrom: msg.id, files: (msg.attachments || []).map((a) => a.id), attachments: msg.attachments || [] });
		});
	}

	/* ===================== events ===================== */

	function bindEvents() {
		$('body').on('click', '.aichat-launcher', function () {
			if ($('body').hasClass('aichat-open')) {
				closeChat();
			} else {
				openChat();
			}
		});
		$panel.on('click', '.aichat-close', closeChat);
		$panel.on('click', '.aichat-expand', function () {
			$panel.toggleClass('aichat-expanded');
			$(this).find('i').toggleClass('fa-expand fa-compress');
		});
		$panel.on('click', '.aichat-toggle-sidebar', function () {
			$panel.toggleClass('aichat-sidebar-hidden');
		});
		// On phones the history covers the chat: a tap on the dimmed chat (the backdrop of .aichat-main) closes it
		$panel.on('click', '.aichat-main', function (e) {
			if (e.target === this && isCompact()) {
				$panel.addClass('aichat-sidebar-hidden');
			}
		});
		$panel.on('click', '.aichat-new', function () {
			// also while an answer is being written: showWelcome() leaves that one to the server
			showWelcome();
			$panel.find('.aichat-input').trigger('focus');
			if (isCompact()) {
				$panel.addClass('aichat-sidebar-hidden');
			}
		});
		$panel.on('click keydown', '.aichat-chat-item', function (e) {
			if (e.type === 'keydown' && e.key !== 'Enter') {
				return;
			}
			if ($(e.target).closest('.aichat-chat-actions').length) {
				return;
			}
			loadChat(parseInt($(this).attr('data-id'), 10));
		});
		$panel.on('click', '.aichat-item-pin', function () {
			togglePin(parseInt($(this).closest('.aichat-chat-item').attr('data-id'), 10));
		});
		$panel.on('click', '.aichat-item-delete', function () {
			deleteChat(parseInt($(this).closest('.aichat-chat-item').attr('data-id'), 10));
		});
		$panel.on('click', '.aichat-item-keep', function () {
			toggleKeep(parseInt($(this).closest('.aichat-chat-item').attr('data-id'), 10));
		});
		$panel.on('click', '.aichat-item-move', function () {
			pickFolder(parseInt($(this).closest('.aichat-chat-item').attr('data-id'), 10));
		});
		$panel.on('click', '.aichat-new-folder', function () {
			createFolder();
		});
		$panel.on('click keydown', '.aichat-folder-head', function (e) {
			if ((e.type === 'keydown' && e.key !== 'Enter') || $(e.target).closest('.aichat-chat-actions').length || state.search) {
				return;
			}
			const id = parseInt($(this).closest('.aichat-folder').attr('data-folder'), 10);
			if (state.collapsed[id]) {
				delete state.collapsed[id];
			} else {
				state.collapsed[id] = true;
			}
			saveCollapsed();
			renderChatList();
		});
		$panel.on('click', '.aichat-folder-rename', function () {
			renameFolder(parseInt($(this).closest('.aichat-folder').attr('data-folder'), 10));
		});
		$panel.on('click', '.aichat-folder-delete', function () {
			deleteFolder(parseInt($(this).closest('.aichat-folder').attr('data-folder'), 10));
		});
		// drag a chat onto a folder (or onto the other chats to take it out of its folder)
		$panel.on('dragstart', '.aichat-chat-item', function (e) {
			e.originalEvent.dataTransfer.setData('application/x-aichat-chat', $(this).attr('data-id'));
			e.originalEvent.dataTransfer.effectAllowed = 'move';
		});
		const isChatDrag = (e) => Array.from(e.originalEvent.dataTransfer.types || []).includes('application/x-aichat-chat');
		$panel.on('dragover', '.aichat-folder, .aichat-loose', function (e) {
			if (isChatDrag(e)) {
				e.preventDefault();
				e.stopPropagation();
				$panel.find('.aichat-drop-target').not(this).removeClass('aichat-drop-target');
				$(this).addClass('aichat-drop-target');
			}
		});
		$panel.on('dragleave', '.aichat-folder, .aichat-loose', function (e) {
			if (!this.contains(e.originalEvent.relatedTarget)) {
				$(this).removeClass('aichat-drop-target');
			}
		});
		$panel.on('dragend', '.aichat-chat-item', function () {
			$panel.find('.aichat-drop-target').removeClass('aichat-drop-target');
		});
		$panel.on('drop', '.aichat-folder, .aichat-loose', function (e) {
			if (!isChatDrag(e)) {
				return;
			}
			e.preventDefault();
			e.stopPropagation();
			$panel.find('.aichat-drop-target').removeClass('aichat-drop-target');
			const id = parseInt(e.originalEvent.dataTransfer.getData('application/x-aichat-chat'), 10);
			const folderId = parseInt($(this).attr('data-folder'), 10) || 0;
			const chat = state.chats.find((c) => c.id === id);
			if (chat && (chat.folder_id || 0) !== folderId) {
				moveChat(id, folderId);
			}
		});
		let searchTimer;
		$panel.on('input', '.aichat-search', function () {
			clearTimeout(searchTimer);
			const value = trim(this.value);
			searchTimer = setTimeout(function () {
				state.search = value;
				refreshChats().catch((error) => notify(error.message));
			}, 300);
		});
		$panel.on('click', '.aichat-title, .aichat-rename', function (e) {
			e.preventDefault();
			renameChat();
		});
		$panel.on('click', '.aichat-pin', function (e) {
			e.preventDefault();
			if (state.chat) {
				togglePin(state.chat.id);
			}
		});
		$panel.on('click', '.aichat-keep', function (e) {
			e.preventDefault();
			if (state.chat) {
				toggleKeep(state.chat.id);
			}
		});
		$panel.on('click', '.aichat-move', function (e) {
			e.preventDefault();
			if (state.chat) {
				pickFolder(state.chat.id);
			}
		});
		$panel.on('click', '.aichat-delete', function (e) {
			e.preventDefault();
			if (state.chat) {
				deleteChat(state.chat.id);
			}
		});
		$panel.on('click', '.aichat-export-md', function (e) {
			e.preventDefault();
			exportChat('md');
		});
		$panel.on('click', '.aichat-share', function (e) {
			e.preventDefault();
			openShare();
		});
		$panel.on('click', '.aichat-share-close', function () {
			$panel.find('.aichat-share-overlay').removeClass('show');
		});
		$panel.on('click', '.aichat-share-create', createShare);
		$panel.on('click', '.aichat-share-stop', stopShare);
		$panel.on('click', '.aichat-share-copy', function () {
			copyText($panel.find('.aichat-share-link').val());
		});
		$panel.on('click', '.aichat-export-json', function (e) {
			e.preventDefault();
			exportChat('json');
		});
		$panel.on('click', '.aichat-delete-all', deleteAll);
		$panel.on('click', '.aichat-set-default', setDefaultModel);
		$panel.on('click', '.aichat-open-settings', openSettings);
		$panel.on('click', '.aichat-settings-cancel', function () {
			$panel.find('.aichat-settings-overlay').removeClass('show');
		});
		$panel.on('click', '.aichat-settings-save', saveSettings);
		$panel.on('click', '.aichat-usage-toggle', function () {
			state.usageShowAll = !state.usageShowAll;
			renderUsage();
		});
		$panel.on('click', '.aichat-usage-refresh', function () {
			loadUsage(true);
		});
		$panel.on('click', '.aichat-suggestion', function () {
			$panel.find('.aichat-input').val($(this).text()).trigger('input').trigger('focus');
		});

		// composer
		$panel.on('input compositionend', '.aichat-composer .aichat-input', function () {
			// a phone keyboard putting back (part of) the question it just sent: remove it again
			if (state.composerClearedAt && Date.now() - state.composerClearedAt < 1500) {
				const value = trim(this.value);
				if (value && state.composerSent && state.composerSent.endsWith(value)) {
					this.value = '';
				}
			} else {
				state.composerClearedAt = 0;
			}
			this.style.height = 'auto';
			this.style.height = Math.min(this.scrollHeight, 220) + 'px';
			updateSendState();
		});
		$panel.on('keydown', '.aichat-composer .aichat-input', function (e) {
			if (e.key !== 'Enter' || e.isComposing) {
				return;
			}
			const sendKey = state.prefs.send_on_enter !== false && !touchTyping() ? !e.shiftKey : e.ctrlKey || e.metaKey;
			if (sendKey || ((e.ctrlKey || e.metaKey) && !e.shiftKey)) {
				e.preventDefault();
				if (!$panel.find('.aichat-send').prop('disabled') && !state.controller) {
					send();
				}
			}
		});
		$panel.on('click', '.aichat-send', function () {
			if (state.controller || (state.chat && state.chat.generating)) {
				stop();
			} else {
				send();
			}
		});
		$panel.on('click', '.aichat-toggle-web', async function () {
			const previous = state.prefs.web_tools !== false;
			state.prefs.web_tools = !previous;
			updateWebButton();
			try {
				state.prefs = (await api('PUT', 'prefs', { web_tools: state.prefs.web_tools })).data;
			} catch (error) {
				state.prefs.web_tools = previous;
				notify(error.message);
			}
			updateWebButton();
		});
		$panel.on('click', '.aichat-toggle-tools', async function () {
			const previous = state.prefs.mcp_tools !== false;
			state.prefs.mcp_tools = !previous;
			updateToolsButton();
			try {
				state.prefs = (await api('PUT', 'prefs', { mcp_tools: !previous })).data;
			} catch (error) {
				state.prefs.mcp_tools = previous;
				notify(error.message);
			}
			updateToolsButton();
		});
		$panel.on('click', '.aichat-approval button', function (event) {
			// only a real click or key press of the user counts, not one made by a script
			if (event.originalEvent && event.originalEvent.isTrusted) {
				answerApproval(this);
			}
		});
		$panel.on('click', '.aichat-dictate', dictate);
		$panel.on('click', '.aichat-speak', function () {
			const msg = findMessage(this);
			if (msg && msg.id) {
				speak(msg);
			}
		});
		$panel.on('click', '.aichat-branch', function () {
			branchChat(findMessage(this));
		});
		$panel.on('click', '.aichat-toggle-privacy', togglePrivacy);
		$panel.on('click', '.aichat-privacy-view', function (e) {
			e.preventDefault();
			openPrivacyView();
		});
		$panel.on('click', '.aichat-privacy-close', function () {
			$panel.find('.aichat-privacy-overlay').removeClass('show');
		});
		$panel.on('click', '.aichat-privacy-value', function () {
			const shown = $(this).text();
			$(this).text($(this).attr('data-other')).attr({ 'data-other': shown, title: shown }).toggleClass('real');
		});
		$panel.on('click', '.aichat-toggle-search, .aichat-toggle-image', function () {
			const isSearch = $(this).hasClass('aichat-toggle-search');
			if (isSearch) {
				state.searchOn = !state.searchOn;
				if (state.searchOn) {
					state.imageOn = false;
				}
			} else {
				state.imageOn = !state.imageOn;
				if (state.imageOn) {
					state.searchOn = false;
				}
			}
			updatePrivacyButton();
			$panel.find('.aichat-toggle-search').toggleClass('active', state.searchOn).attr('aria-pressed', String(state.searchOn));
			$panel.find('.aichat-toggle-image').toggleClass('active', state.imageOn).attr('aria-pressed', String(state.imageOn));
			$panel
				.find('.aichat-composer .aichat-input')
				.attr('placeholder', state.imageOn ? t('Describe the image to create') : state.searchOn ? t('Ask anything, the web is searched first') : t('Send a message'))
				.trigger('focus');
			updateSendState();
		});
		$panel.on('click', '.aichat-attach', function () {
			$panel.find('.aichat-file').trigger('click');
		});
		$panel.on('change', '.aichat-file', function () {
			addFiles(this.files);
			this.value = '';
		});
		$panel.on('click', '.aichat-attachment-remove', function (e) {
			e.preventDefault();
			e.stopPropagation();
			const id = String($(this).attr('data-id'));
			state.pending = state.pending.filter((file) => String(file.localId || file.id) !== id && String(file.id) !== id);
			renderPending();
		});
		$panel.on('paste', '.aichat-input', function (e) {
			const files = Array.from((e.originalEvent.clipboardData || {}).files || []);
			if (files.length) {
				e.preventDefault();
				addFiles(files);
			}
		});
		let dragDepth = 0;
		$panel.on('dragenter', function (e) {
			if (Array.from(e.originalEvent.dataTransfer.types || []).includes('Files')) {
				dragDepth++;
				$panel.addClass('aichat-dragging');
			}
		});
		$panel.on('dragleave', function () {
			dragDepth = Math.max(0, dragDepth - 1);
			if (!dragDepth) {
				$panel.removeClass('aichat-dragging');
			}
		});
		$panel.on('dragover', function (e) {
			e.preventDefault();
		});
		$panel.on('drop', function (e) {
			e.preventDefault();
			dragDepth = 0;
			$panel.removeClass('aichat-dragging');
			addFiles(e.originalEvent.dataTransfer.files);
		});

		// message actions
		$panel.on('click', '.aichat-copy', function () {
			const msg = findMessage(this);
			if (msg) {
				copyText(msg.content || '');
			}
		});
		$panel.on('click', '.aichat-download-code', function () {
			download($(this).attr('data-name') || 'file.txt', $(this).closest('.aichat-code').find('pre code').text(), 'text/plain;charset=utf-8');
		});
		$panel.on('click', '.aichat-copy-code', function () {
			copyText($(this).closest('.aichat-code').find('pre code').text());
		});
		$panel.on('click', '.aichat-edit', function () {
			editMessage(findMessage(this));
		});
		$panel.on('click', '.aichat-regenerate', function () {
			send({ regenerate: true, content: '' });
		});

		guardTextTaps($panel.find('.aichat-messages')[0]);

		// the on-screen keyboard opening or closing changes the visible part of the screen
		if (window.visualViewport) {
			window.visualViewport.addEventListener('resize', fitToScreen);
			window.visualViewport.addEventListener('scroll', fitToScreen);
		}
		$(window).on('resize', fitToScreen);

		$(document).on('keydown', function (e) {
			if (e.key !== 'Escape' || !$('body').hasClass('aichat-open')) {
				return;
			}
			if ($panel.find('.aichat-settings-overlay').hasClass('show')) {
				$panel.find('.aichat-settings-overlay').removeClass('show');
			} else if ($panel.find('.aichat-privacy-overlay').hasClass('show')) {
				$panel.find('.aichat-privacy-overlay').removeClass('show');
			} else if (!$('.swal2-container').length) {
				closeChat();
			}
		});
	}
})();
