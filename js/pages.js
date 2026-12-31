/*
 * Settings > Tab Editor > Pages: write the site's own pages in Markdown. Fetched the first time that page is opened
 * (londerlandLoadLibrary('pages')). The preview comes from the server, so it is exactly what visitors get, with the
 * same clean-up of HTML and links.
 */
window.londerlandPages = (function () {
	'use strict';

	const API = 'api/v2/pages';
	let $root;
	let open = null; // the page being edited; { id: null } for a new one
	let saved = ''; // title and text as last saved, to notice unsaved changes
	let previewTimer = null;
	let previewRun = 0;

	function t(text) {
		return window.lang.translate(text);
	}

	function esc(value) {
		return $('<div>').text(value == null ? '' : String(value)).html().replace(/"/g, '&quot;');
	}

	function notify(text, type) {
		message(t('Pages'), esc(text), activeInfo.settings.notifications.position, '#FFF', type || 'success', '6000');
	}

	function current() {
		return JSON.stringify([$root.find('#page-editor-title').val(), $root.find('#page-editor-content').val()]);
	}

	function start() {
		$root = $('#page-editor');
		open = null;
		$root
			.on('click', '[data-page-action]', function () {
				const id = parseInt($(this).attr('data-id'), 10);
				switch ($(this).attr('data-page-action')) {
					case 'new':
						show({ id: null, title: '', content: '' });
						break;
					case 'edit':
						londerlandAPI2('GET', API + '/' + id)
							.done((data) => show(data.response.data))
							.fail((xhr) => LonderlandApiError(xhr, 'Pages'));
						break;
					case 'delete':
						remove(id, $(this).attr('data-title'));
						break;
					case 'close':
						close();
						break;
				}
			})
			.on('click', '[data-page-format]', function () {
				format($(this).attr('data-page-format'));
			})
			.on('input', '#page-editor-content', function () {
				clearTimeout(previewTimer);
				previewTimer = setTimeout(preview, 400);
			})
			.on('keydown', '#page-editor-content', function (event) {
				const key = (event.ctrlKey || event.metaKey) && !event.altKey ? event.key.toLowerCase() : '';
				if (key === 'b' || key === 'i') {
					event.preventDefault();
					format(key === 'b' ? 'bold' : 'italic');
				}
			})
			.on('submit', '.page-editor-form', function (event) {
				event.preventDefault();
				save();
			});
		list();
	}

	function list() {
		londerlandAPI2('GET', API)
			.done(function (data) {
				const rows = (data.response.data || []).map(function (page) {
					const tabs = page.tabs.length
						? page.tabs.map((tab) => tab.name + (tab.enabled ? '' : ' (' + esc(t('off')) + ')')).join(', ')
						: `<span class="text-muted">${esc(t('No tab: only admins can read it. Add a tab with address'))} <code>${esc(page.url)}</code> ${esc(t('and type Londerland.'))}</span>`;
					return `<tr><td>${esc(page.title)}</td><td>${tabs}</td><td class="text-nowrap">${esc(page.updated ? new Date(page.updated).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '-')}</td><td class="text-end text-nowrap">
						<button type="button" class="btn btn-sm btn-info" data-page-action="edit" data-id="${page.id}" title="${esc(t('Edit'))}" aria-label="${esc(t('Edit') + ' ' + page.title)}"><i class="fa fa-pencil"></i></button>
						<button type="button" class="btn btn-sm btn-danger" data-page-action="delete" data-id="${page.id}" data-title="${esc(page.title)}" title="${esc(t('Delete'))}" aria-label="${esc(t('Delete') + ' ' + page.title)}"><i class="fa fa-trash"></i></button></td></tr>`;
				});
				$root.find('.page-editor-rows').html(rows.join('') || `<tr><td colspan="4" class="text-muted">${esc(t('No pages yet. Click New page to write the first one.'))}</td></tr>`);
			})
			.fail((xhr) => LonderlandApiError(xhr, 'Pages'));
	}

	function show(page) {
		open = page;
		$root.find('#page-editor-title').val(page.title);
		$root.find('#page-editor-content').val(page.content);
		$root.find('.page-editor-new-only').prop('hidden', page.id !== null);
		$root.find('.page-editor-list').prop('hidden', true);
		$root.find('.page-editor-form').prop('hidden', false);
		saved = current();
		$root.find(page.id === null ? '#page-editor-title' : '#page-editor-content').trigger('focus');
		preview();
	}

	function close() {
		if (current() !== saved && !confirm(t('Close without saving your changes?'))) {
			return;
		}
		open = null;
		$root.find('.page-editor-form').prop('hidden', true);
		$root.find('.page-editor-list').prop('hidden', false);
		list();
	}

	function preview() {
		const run = ++previewRun;
		const content = $root.find('#page-editor-content').val();
		if (!content.trim()) {
			$root.find('.page-editor-preview').html(`<p class="text-muted">${esc(t('The preview appears here.'))}</p>`);
			return;
		}
		londerlandAPI2('POST', API + '/preview', { content: content }).done(function (data) {
			if (run === previewRun) {
				$root.find('.page-editor-preview').html('<div class="site-page-body">' + data.response.data + '</div>');
			}
		});
	}

	function save() {
		const body = { title: $root.find('#page-editor-title').val(), content: $root.find('#page-editor-content').val() };
		const isNew = open.id === null;
		if (isNew) {
			body.groupId = $root.find('#page-editor-group').val();
		} else {
			body.updated = open.updated;
		}
		const sent = current();
		const $button = $root.find('[type="submit"]').prop('disabled', true);
		londerlandAPI2(isNew ? 'POST' : 'PUT', isNew ? API : API + '/' + open.id, body)
			.done(function (data) {
				open = data.response.data;
				saved = sent;
				$root.find('.page-editor-new-only').prop('hidden', true);
				notify(data.response.message);
				refreshOpenTabs(open.url);
			})
			.fail((xhr) => LonderlandApiError(xhr, 'Pages'))
			.always(() => $button.prop('disabled', false));
	}

	// A tab that already shows this page gets the new text without reloading Londerland
	function refreshOpenTabs(url) {
		(activeInfo.tabs || []).forEach(function (tab) {
			if (tab.access_url === url && $('#internal-' + tab.id).hasClass('loaded')) {
				loadInternal(tab.id);
			}
		});
	}

	function remove(id, title) {
		if (!confirm(t('Delete this page and its tab?') + '\n' + title)) {
			return;
		}
		londerlandAPI2('DELETE', API + '/' + id)
			.done(function (data) {
				notify(data.response.message);
				list();
			})
			.fail((xhr) => LonderlandApiError(xhr, 'Pages'));
	}

	/* ===================== formatting buttons ===================== */

	function format(kind) {
		const area = $root.find('#page-editor-content')[0];
		const start = area.selectionStart;
		const end = area.selectionEnd;
		const text = area.value.slice(start, end);
		const around = { bold: ['**', t('bold')], italic: ['*', t('italic')] };
		const line = { heading: '## ', list: '- ', quote: '> ' };
		let insert;
		let from = start;
		let select = null; // the part to type over, inside the inserted text
		if (around[kind]) {
			const [mark, sample] = around[kind];
			insert = mark + (text || sample) + mark;
			select = [mark.length, insert.length - mark.length];
		} else if (kind === 'link' || kind === 'image') {
			const label = text || t(kind === 'link' ? 'text' : 'description');
			const address = kind === 'link' ? 'https://' : 'data/userTabs/';
			insert = (kind === 'image' ? '!' : '') + '[' + label + '](' + address + ')';
			select = [insert.length - 1 - address.length, insert.length - 1];
		} else if (kind === 'code') {
			insert = text.includes('\n') ? '```\n' + text + '\n```' : '`' + (text || t('code')) + '`';
		} else if (kind === 'table') {
			insert = (start && area.value[start - 1] !== '\n' ? '\n\n' : '') + '| ' + t('Name') + ' | ' + t('Value') + ' |\n| --- | --- |\n| … | … |\n';
		} else {
			// whole lines
			from = area.value.lastIndexOf('\n', start - 1) + 1;
			insert = area.value
				.slice(from, end)
				.split('\n')
				.map((row, index) => (kind === 'numbers' ? index + 1 + '. ' : line[kind]) + row)
				.join('\n');
		}
		area.focus();
		area.setSelectionRange(from, end);
		// keeps the browser's own undo (Ctrl+Z) working; setRangeText is for browsers without it
		if (!document.execCommand || !document.execCommand('insertText', false, insert)) {
			area.setRangeText(insert, from, end, 'end');
		}
		if (select) {
			area.setSelectionRange(from + select[0], from + select[1]);
		}
		$(area).trigger('input');
	}

	return { start: start };
})();
