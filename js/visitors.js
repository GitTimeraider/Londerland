/*
 * Settings > System Settings > Visitors: the visitor statistics. Fetched the first time that page is opened
 * (londerlandLoadLibrary('visitors')).
 */
window.londerlandVisitors = (function () {
	'use strict';

	let $root;

	function t(text) {
		return window.lang.translate(text);
	}

	function esc(value) {
		return $('<div>').text(value == null ? '' : String(value)).html().replace(/"/g, '&quot;');
	}

	function number(value) {
		return (parseInt(value, 10) || 0).toLocaleString();
	}

	function dayLabel(day, style) {
		const [year, month, date] = day.split('-').map(Number);
		return new Date(year, month - 1, date).toLocaleDateString(undefined, style || { day: 'numeric', month: 'short' });
	}

	function notify(text) {
		message(t('Visitors'), esc(text), activeInfo.settings.notifications.position, '#FFF', 'success', '5000');
	}

	function start() {
		$root = $('#visitor-stats');
		$root
			.on('change', '#visitor-stats-period', load)
			.on('submit', '#visitor-stats-options', function (event) {
				event.preventDefault();
				londerlandAPI2('PUT', 'api/v2/config', {
					visitorStatsEnabled: $root.find('#visitor-stats-enabled').prop('checked'),
					visitorStatsMembers: $root.find('#visitor-stats-members').prop('checked'),
					visitorStatsAdmins: $root.find('#visitor-stats-admins').prop('checked'),
					visitorStatsDays: String(Math.max(0, parseInt($root.find('#visitor-stats-days').val(), 10) || 0)),
				})
					.done(function (data) {
						notify(data.response.message);
						load();
					})
					.fail((xhr) => LonderlandApiError(xhr, 'Visitors'));
			})
			.on('click', '#visitor-stats-clear', function () {
				if (!confirm(t('Remove all visitor statistics? This cannot be undone.'))) {
					return;
				}
				londerlandAPI2('DELETE', 'api/v2/visitors')
					.done(function (data) {
						notify(data.response.message);
						load();
					})
					.fail((xhr) => LonderlandApiError(xhr, 'Visitors'));
			})
			.on('pointerenter focusin', '.visitor-stats-day', showTip)
			.on('pointerleave focusout', '.visitor-stats-day', () => $root.find('.visitor-stats-tip').prop('hidden', true));
		load();
	}

	function load() {
		londerlandAPI2('GET', 'api/v2/visitors?days=' + encodeURIComponent($root.find('#visitor-stats-period').val()))
			.done((data) => render(data.response.data))
			.fail((xhr) => LonderlandApiError(xhr, 'Visitors'));
	}

	function tile(label, value, note) {
		return `<div class="visitor-stats-tile"><div class="visitor-stats-label">${esc(t(label))}</div><div class="visitor-stats-value">${number(value)}</div>${note ? `<div class="visitor-stats-note">${esc(t(note))}</div>` : ''}</div>`;
	}

	// A year in days would be 365 hairlines: that period is shown per week
	function columns(perDay) {
		if (perDay.length <= 90) {
			return perDay.map((day) => ({ label: dayLabel(day.day, { weekday: 'short', day: 'numeric', month: 'long' }), short: dayLabel(day.day), visits: day.visits, visitors: day.visitors }));
		}
		const weeks = [];
		for (let index = perDay.length % 7; index < perDay.length; index += 7) {
			const week = perDay.slice(index, index + 7);
			weeks.push({
				label: dayLabel(week[0].day) + ' – ' + dayLabel(week[6].day),
				short: dayLabel(week[0].day),
				visits: week.reduce((sum, day) => sum + day.visits, 0),
				visitors: week.reduce((sum, day) => sum + day.visitors, 0),
			});
		}
		return weeks;
	}

	// The top of the scale: 1, 2 or 5 times a power of ten
	function niceMax(value) {
		const power = Math.pow(10, Math.floor(Math.log10(Math.max(1, value))));
		return [1, 2, 5, 10].map((step) => step * power).find((step) => step >= value);
	}

	function chart(stats) {
		const list = columns(stats.perDay);
		const max = Math.max(2, niceMax(Math.max(...list.map((item) => item.visits))));
		const every = Math.ceil(list.length / 6);
		return `<h4>${esc(t(stats.perDay.length > 90 ? 'Visits per week' : 'Visits per day'))}</h4>
			<div class="visitor-stats-chart">
				<div class="visitor-stats-scale" aria-hidden="true"><span>${number(max)}</span><span>${number(max / 2)}</span><span>0</span></div>
				<div class="visitor-stats-plot" role="list">
					${list.map((item) => `<div class="visitor-stats-day" role="listitem" tabindex="0" data-label="${esc(item.label)}" data-visits="${item.visits}" data-visitors="${item.visitors}" aria-label="${esc(item.label + ': ' + item.visits + ' ' + t('visits') + ', ' + item.visitors + ' ' + t('visitors'))}"><span style="height:${(item.visits / max) * 100}%"></span></div>`).join('')}
				</div>
				<div class="visitor-stats-axis" aria-hidden="true">${list.filter((item, index) => index % every === 0).map((item) => `<span style="left:${((list.indexOf(item) + 0.5) / list.length) * 100}%">${esc(item.short)}</span>`).join('')}</div>
				<div class="visitor-stats-tip" hidden></div>
			</div>`;
	}

	function showTip() {
		const $day = $(this);
		const $tip = $root.find('.visitor-stats-tip');
		$tip.html(`<strong>${esc($day.attr('data-label'))}</strong><br>${number($day.attr('data-visits'))} ${esc(t('visits'))}<br>${number($day.attr('data-visitors'))} ${esc(t('visitors'))}`).prop('hidden', false);
		const chartBox = $tip.parent()[0].getBoundingClientRect();
		const box = this.getBoundingClientRect();
		const width = $tip.outerWidth();
		$tip.css('left', Math.min(Math.max(0, box.left - chartBox.left + box.width / 2 - width / 2), chartBox.width - width) + 'px');
	}

	function bars(title, list, empty) {
		const max = Math.max(1, ...list.map((item) => item.hits));
		const rows = list.map((item) => `<li><span class="visitor-stats-name" title="${esc(item.name)}">${esc(item.name)}</span><span class="visitor-stats-hits">${number(item.hits)}</span><span class="visitor-stats-bar"><span style="width:${(item.hits / max) * 100}%"></span></span></li>`).join('');
		return `<section><h4>${esc(t(title))}</h4>${rows ? `<ul>${rows}</ul>` : `<p class="text-muted">${esc(t(empty || 'Nothing here yet.'))}</p>`}</section>`;
	}

	function render(stats) {
		const off = stats.enabled ? '' : `<p class="text-muted"><i class="fa fa-info-circle m-r-5"></i>${esc(t('The statistics are off: nothing is counted. Switch them on above and click Save.'))}</p>`;
		if (!stats.enabled && !stats.visits && !stats.tabsOpened) {
			$root.find('.visitor-stats-body').html(off);
			return;
		}
		$root.find('.visitor-stats-body').html(`${off}
			<div class="visitor-stats-tiles">
				${tile('Visits', stats.visits, 'Times the site was opened')}
				${tile('Visitors', stats.visitors, 'Different visitors per day, added up')}
				${tile('Tabs opened', stats.tabsOpened)}
			</div>
			${chart(stats)}
			<div class="visitor-stats-lists">
				${bars('Most opened tabs', stats.tabs)}
				${bars('Came from', stats.referrers, 'Nobody came from another site yet.')}
				${bars('Devices', stats.devices)}
				${bars('Browsers', stats.browsers)}
			</div>`);
	}

	return { start: start };
})();
