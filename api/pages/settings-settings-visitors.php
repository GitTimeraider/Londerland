<?php
$GLOBALS['londerlandPages'][] = 'settings_settings_visitors';
function get_page_settings_settings_visitors($Londerland)
{
	if (!$Londerland) {
		$Londerland = new Londerland();
	}
	if ((!$Londerland->hasDB())) {
		return false;
	}
	if (!$Londerland->qualifyRequest(1, true)) {
		return false;
	}
	$switch = function ($id, $setting, $label) use ($Londerland) {
		return '<div class="col-auto"><div class="form-check form-switch m-b-5">
			<input class="form-check-input" type="checkbox" role="switch" id="' . $id . '"' . (!empty($Londerland->config[$setting]) ? ' checked' : '') . '>
			<label class="form-check-label" for="' . $id . '" lang="en">' . $label . '</label>
		</div></div>';
	};
	return '
<div class="white-box bg-org visitor-stats" id="visitor-stats">
	<div class="audit-log-head">
		<h3 class="box-title m-b-0" lang="en">Visitors</h3>
		<div class="audit-log-actions">
			<select class="form-select form-select-sm" id="visitor-stats-period" aria-label="Period">
				<option value="7" lang="en">Last 7 days</option>
				<option value="30" lang="en" selected>Last 30 days</option>
				<option value="90" lang="en">Last 90 days</option>
				<option value="365" lang="en">Last year</option>
			</select>
			<button class="btn btn-sm btn-danger waves-effect text-nowrap" type="button" id="visitor-stats-clear"><i class="fa fa-trash m-r-5"></i><span lang="en">Clear</span></button>
		</div>
	</div>
	<p class="text-muted" lang="en">Counts per day, kept on this server only. No cookies, and no addresses are stored: to count someone once a day their address becomes a code with a key that is deleted the next day. Browsers that ask not to be tracked are not counted.</p>
	<form class="row g-2 align-items-end m-b-20" id="visitor-stats-options">
		' . $switch('visitor-stats-enabled', 'visitorStatsEnabled', 'Keep visitor statistics')
		. $switch('visitor-stats-members', 'visitorStatsMembers', 'Count members too')
		. $switch('visitor-stats-admins', 'visitorStatsAdmins', 'Count admins too') . '
		<div class="col-auto">
			<label class="form-label m-b-0" for="visitor-stats-days" lang="en">Keep counts (days, 0 = forever)</label>
			<input class="form-control form-control-sm" type="number" min="0" max="3650" id="visitor-stats-days" value="' . (int)($Londerland->config['visitorStatsDays'] ?? 365) . '">
		</div>
		<div class="col-auto"><button class="btn btn-sm btn-info" type="submit" lang="en">Save</button></div>
	</form>
	<div class="visitor-stats-body"><i class="fa fa-spin fa-spinner"></i></div>
</div>
<script>
	londerlandLoadLibrary("visitors").then(function () { londerlandVisitors.start(); });
</script>
';
}
