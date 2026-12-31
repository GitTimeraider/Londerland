// AI Chat settings: "Test connection" asks the configured server for its models
$(document).on('click', '.aichatTestConnection', function () {
	const $button = $(this).prop('disabled', true);
	messageSingle(window.lang.translate('Testing connection...'), '', activeInfo.settings.notifications.position, '#FFF', 'info', '5000');
	londerlandAPI2('GET', 'api/v2/plugins/aichat/test')
		.done(function (data) {
			const models = data.response.data || [];
			const list = models.length ? '<br>' + models.slice(0, 15).map((m) => $('<div>').text(m).html()).join(', ') + (models.length > 15 ? ', ...' : '') : '';
			messageSingle(data.response.message, list, activeInfo.settings.notifications.position, '#FFF', 'success', '15000');
		})
		.fail(function (xhr) {
			LonderlandApiError(xhr, 'AI Chat');
		})
		.always(function () {
			$button.prop('disabled', false);
		});
});
// "Test search" runs one search with the saved provider
$(document).on('click', '.aichatTestSearch', function () {
	const $button = $(this).prop('disabled', true);
	londerlandAPI2('GET', 'api/v2/plugins/aichat/test/search')
		.done(function (data) {
			const results = data.response.data || [];
			const list = results.slice(0, 5).map((r) => $('<div>').text(r.title).html()).join('<br>');
			messageSingle(data.response.message, list, activeInfo.settings.notifications.position, '#FFF', 'success', '15000');
		})
		.fail(function (xhr) {
			LonderlandApiError(xhr, 'AI Chat');
		})
		.always(function () {
			$button.prop('disabled', false);
		});
});
// "Test page reader" reads a page that is built with JavaScript through the saved reader
$(document).on('click', '.aichatTestReader', function () {
	const $button = $(this).prop('disabled', true);
	messageSingle(window.lang.translate('Opening a test page in the reader...'), '', activeInfo.settings.notifications.position, '#FFF', 'info', '10000');
	londerlandAPI2('GET', 'api/v2/plugins/aichat/test/reader')
		.done(function (data) {
			messageSingle(data.response.message, $('<div>').text(data.response.data || '').html(), activeInfo.settings.notifications.position, '#FFF', 'success', '15000');
		})
		.fail(function (xhr) {
			LonderlandApiError(xhr, 'AI Chat');
		})
		.always(function () {
			$button.prop('disabled', false);
		});
});
// "Test usage" asks OmniRoute for the used percentages of its connections
$(document).on('click', '.aichatTestUsage', function () {
	const $button = $(this).prop('disabled', true);
	londerlandAPI2('GET', 'api/v2/plugins/aichat/test/usage')
		.done(function (data) {
			const list = (data.response.data || [])
				.slice(0, 10)
				.map((c) => $('<div>').text(c.name + ': ' + (c.message || c.windows.map((w) => w.label + ' ' + Math.round(w.percent) + '%').join(', '))).html())
				.join('<br>');
			messageSingle(data.response.message, list, activeInfo.settings.notifications.position, '#FFF', 'success', '15000');
		})
		.fail(function (xhr) {
			LonderlandApiError(xhr, 'AI Chat');
		})
		.always(function () {
			$button.prop('disabled', false);
		});
});
// Chat button colour: colour picker with a few presets (light and dark purple first)
$('body').arrive('#AICHAT-settings-items input.aichat-color-picker', function () {
	initColorPickers(this, {
		swatches: ['#b39ddb', '#5e35b1', '#2cabe3', '#26a69a', '#66bb6a', '#ffa726', '#ef5350', '#ec407a', '#78909c', '#212121'],
	});
});
// Sharing > Shared chats: "Stop" makes one public link stop working
$(document).on('click', '.aichatRevokeShare', function () {
	if (!confirm(window.lang.translate('Stop this public link? It stops working for everyone.'))) {
		return;
	}
	const $button = $(this).prop('disabled', true);
	londerlandAPI2('DELETE', 'api/v2/plugins/aichat/shares/' + parseInt($(this).data('id'), 10))
		.done(function (data) {
			messageSingle(data.response.message, '', activeInfo.settings.notifications.position, '#FFF', 'success', '5000');
			$button.closest('tr').remove();
		})
		.fail(function (xhr) {
			LonderlandApiError(xhr, 'AI Chat');
			$button.prop('disabled', false);
		});
});
/*
 * Tools (MCP): add tool servers, load their tools and choose which ones the AI may use. Texts from a server are only
 * ever shown as text.
 */
(function () {
	'use strict';

	const API = 'api/v2/plugins/aichat/mcp';
	const MODES = { off: 'Off', ask: 'Ask first', auto: 'Without asking' };
	let groups = [];

	function t(text) {
		return window.lang.translate(text);
	}

	function esc(value) {
		return $('<div>').text(value == null ? '' : String(value)).html().replace(/"/g, '&quot;');
	}

	function notify(text, type) {
		messageSingle(t('Tool servers'), esc(text), activeInfo.settings.notifications.position, '#FFF', type || 'success', '6000');
	}

	function fail(xhr) {
		LonderlandApiError(xhr, 'AI Chat');
	}

	function field(label, html, help) {
		return `<div class="col-md-6"><label class="form-label">${esc(t(label))}</label>${html}${help ? `<small class="text-muted d-block">${esc(t(help))}</small>` : ''}</div>`;
	}

	// data-mcp instead of name: the plugin window saves every named field of its form as a setting
	function serverHtml(server) {
		const check = (key, label, on) => `<label class="me-3"><input type="checkbox" class="form-check-input me-1" data-mcp="${key}"${on ? ' checked' : ''}>${esc(t(label))}</label>`;
		const tools = server.tools
			.map(function (tool, index) {
				return `<tr><td><strong>${esc(tool.name)}</strong>${tool.changed ? ` <span class="badge text-bg-warning">${esc(t('changed by the server, look again'))}</span>` : ''}<div class="aichat-mcp-description">${esc(tool.description || t('No description'))}</div>${tool.parameters.length ? `<small class="text-muted">${esc(t('Gets'))}: ${esc(tool.parameters.join(', '))}</small>` : ''}</td>
					<td><select class="form-select form-select-sm" data-mcp-tool="${index}" aria-label="${esc(tool.name)}">${Object.keys(MODES).map((mode) => `<option value="${mode}"${mode === tool.mode ? ' selected' : ''}>${esc(t(MODES[mode]))}</option>`).join('')}</select></td></tr>`;
			})
			.join('');
		return `<div class="card aichat-mcp-server" data-id="${server.id || ''}"><div class="card-body">
			<div class="row g-2">
				${field('Name', `<input class="form-control" type="text" maxlength="60" data-mcp="name" value="${esc(server.name)}">`)}
				${field('Address', `<input class="form-control" type="url" data-mcp="url" value="${esc(server.url)}" placeholder="https://example.com/mcp">`, server.id ? 'Another address clears the token and switches the tools off.' : '')}
				${field('Token', `<input class="form-control" type="password" autocomplete="new-password" data-mcp="token" placeholder="${esc(server.hasToken ? t('Saved. Type a new one to replace it') : t('Empty = no token'))}">`, 'Stored encrypted and never shown again.')}
				${field('Header for the token', `<input class="form-control" type="text" data-mcp="header" value="${esc(server.header || 'Authorization')}">`, 'Authorization puts "Bearer" in front by itself.')}
			</div>
			<div class="m-t-10">${check('enabled', 'On', server.enabled)}${check('realValues', 'May have the real values in privacy mode (only for your own server)', server.realValues)}${server.hasToken ? check('clearToken', 'Remove the token', false) : ''}</div>
			<div class="m-t-10"><strong>${esc(t('Groups that may use it'))}</strong> <small class="text-muted">(${esc(t('none ticked = every group with AI Chat'))})</small><br>${groups.map((group) => `<label class="me-3"><input type="checkbox" class="form-check-input me-1" data-mcp-group="${esc(group.value)}"${server.groups.includes(group.value) ? ' checked' : ''}>${esc($('<textarea>').html(group.name).text())}</label>`).join('')}</div>
			${tools ? `<table class="table table-sm m-t-10"><thead><tr><th>${esc(t('Tool'))}</th><th class="aichat-mcp-mode">${esc(t('The AI may use it'))}</th></tr></thead><tbody>${tools}</tbody></table>` : server.id ? `<p class="text-muted m-t-10">${esc(t('No tools yet: click Load tools.'))}</p>` : ''}
			<div class="d-flex flex-wrap gap-2 m-t-10">
				<button type="button" class="btn btn-info btn-sm" data-mcp-action="save">${esc(t('Save server'))}</button>
				${server.id ? `<button type="button" class="btn btn-secondary btn-sm" data-mcp-action="refresh">${esc(t('Load tools'))}</button>` : ''}
				<button type="button" class="btn btn-danger btn-sm" data-mcp-action="delete">${esc(t(server.id ? 'Delete' : 'Cancel'))}</button>
			</div>
		</div></div>`;
	}

	function put($card, server) {
		const $new = $(serverHtml(server)).data('server', server);
		if ($card) {
			$card.replaceWith($new);
		} else {
			$('.aichat-mcp-list').append($new);
		}
	}

	$(document).on('click', '.aichatMcpLoad', function () {
		const $button = $(this);
		londerlandAPI2('GET', API)
			.done(function (data) {
				groups = data.response.data.groups;
				$button.addClass('hidden');
				// These fields are not settings of the plugin window: it must not notice changes here, nor save on Enter
				$('.aichat-mcp-admin')
					.off('.mcp')
					.on('change.mcp keydown.mcp', ':input', function (event) {
						event.stopPropagation();
						if (event.type === 'keydown' && event.key === 'Enter' && !$(this).is('button')) {
							event.preventDefault();
						}
					})
					.html(`<div class="aichat-mcp-list"></div><button type="button" class="btn btn-info btn-sm" data-mcp-action="add"><i class="fa fa-plus m-r-5"></i>${esc(t('Add a tool server'))}</button>`);
				data.response.data.servers.forEach((server) => put(null, server));
			})
			.fail(fail);
	});
	$(document).on('click', '[data-mcp-action]', function () {
		const $button = $(this);
		const $card = $button.closest('.aichat-mcp-server');
		const server = $card.data('server');
		const always = () => $button.prop('disabled', false);
		switch ($button.attr('data-mcp-action')) {
			case 'add':
				put(null, { id: null, name: '', url: '', header: 'Authorization', hasToken: false, enabled: true, realValues: false, groups: [], tools: [] });
				break;
			case 'save': {
				const body = { groups: $card.find('[data-mcp-group]:checked').toArray().map((box) => $(box).attr('data-mcp-group')) };
				$card.find('[data-mcp]').each(function () {
					body[$(this).attr('data-mcp')] = this.type === 'checkbox' ? this.checked : $(this).val();
				});
				// what is chosen on the screen, by tool name
				const modes = {};
				$card.find('[data-mcp-tool]').each(function () {
					modes[server.tools[parseInt($(this).attr('data-mcp-tool'), 10)].name] = $(this).val();
				});
				$button.prop('disabled', true);
				$.ajax({ url: API + (server.id ? '/' + server.id : ''), method: server.id ? 'PUT' : 'POST', contentType: 'application/json', headers: { formKey: local('g', 'formKey') }, data: JSON.stringify(body) })
					.done(function (data) {
						const saved = data.response.data;
						if (!saved.tools.length) {
							put($card, saved);
							notify(data.response.message);
							return;
						}
						londerlandAPI2('PUT', API + '/' + saved.id + '/tools', { modes: modes })
							.done(function (result) {
								put($card, result.response.data);
								notify(data.response.message);
							})
							.fail(fail);
					})
					.fail(fail)
					.always(always);
				break;
			}
			case 'refresh':
				$button.prop('disabled', true);
				londerlandAPI2('POST', API + '/' + server.id + '/refresh', {})
					.done(function (data) {
						put($card, data.response.data);
						notify(data.response.message);
					})
					.fail(fail)
					.always(always);
				break;
			case 'delete':
				if (!server.id) {
					$card.remove();
				} else if (confirm(t('Delete this tool server?') + '\n' + server.name)) {
					londerlandAPI2('DELETE', API + '/' + server.id)
						.done(function (data) {
							$card.remove();
							notify(data.response.message);
						})
						.fail(fail);
				}
				break;
		}
	});
})();
