<?php
$GLOBALS['londerlandPages'][] = 'settings_settings_logs';
function get_page_settings_settings_logs($Londerland)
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
	$logsDropdown = $Londerland->buildLogDropdown();
	$filterDropdown = $Londerland->buildFilterDropdown();
	return '
	<div class="btn-group m-b-20 float-start">' . $logsDropdown . '</div>
	<button class="btn btn-danger waves-effect waves-light float-end purgeLog" type="button" data-bs-toggle="tooltip" data-bs-placement="bottom" title="" data-bs-title="Purge Log"><i class="fa fa-trash"></i></button>
	<button onclick="shortcut(\'log-settings\')" class="btn btn-inverse waves-effect waves-light float-end m-r-5" type="button" data-bs-toggle="tooltip" data-bs-placement="bottom" title="" data-bs-title="Log Settings"><i class="fa fa-cog"></i></button>
	<button onclick="exportLogs()" class="btn btn-success waves-effect waves-light float-end m-r-5" type="button" data-bs-toggle="tooltip" data-bs-placement="bottom" title="" data-bs-title="Export Logs"><i class="fa fa-download"></i></button>
	<button onclick="londerlandLogTable.clear().draw().ajax.reload(null, false)" class="btn btn-info waves-effect waves-light float-end reloadLog m-r-5" type="button" data-bs-toggle="tooltip" data-bs-placement="bottom" title="" data-bs-title="Reload Log"><i class="fa fa-refresh"></i></button>
	<button onclick="toggleKillLonderlandLiveUpdate(' . $Londerland->config['logLiveUpdateRefresh'] . ');" class="btn btn-primary waves-effect waves-light float-end londerland-log-live-update m-r-5" type="button" data-bs-toggle="tooltip" data-bs-placement="bottom" title="" data-bs-title="Live Update"><i class="fa fa-clock-o"></i></button>
	' . $filterDropdown . '
	<div class="clearfix"></div>
	<div class="white-box bg-org logTable orgLogDiv">
		<h3 class="box-title m-b-0" lang="en">Londerland Logs</h3>
		<div class="table-responsive">
			<table id="londerlandLogTable" class="table table-striped compact nowrap">
				<thead>
					<tr>
						<th lang="en">Date</th>
						<th lang="en">Severity</th>
						<th lang="en">Function</th>
						<th lang="en">Message</th>
						<th lang="en">IP Address</th>
						<th lang="en">User</th>
						<th></th>
					</tr>
				</thead>
				<tbody></tbody>
			</table>
		</div>
	</div>
	<!-- /.container-fluid -->
	<script>
	clearTimeout(timeouts[\'londerland-log\']);
	londerlandLoadLibraries(["datatables", "moment"]).then(function() {
	$.fn.dataTable.ext.errMode = "none";
	window.londerlandLogTable = $("#londerlandLogTable")
	.on("error.dt", function(e, settings, techNote, message) {
		console.log("An error has been reported by DataTables: ", message);
		londerlandLogTable.draw();
	})
	.DataTable({
		"ajax": {
			"url": "api/v2/log/0?filter=NONE&pageSize=1000&offset=0",
			"dataSrc": function(json) {
				return json.response.data.results;
			}
		},
		"deferRender": true,
		"pageLength": ' . (int)$Londerland->config['logPageSize'] . ',
		"columns": [{
			data: "datetime",
			render: function(data, type, row) {
				if (type === "display" || type === "filter") {
					var m = moment.tz(data + "Z", activeInfo.timezone);
					return moment(m).format("LLL");
				}
				return data;
			}
		}, {
			data: "log_level",
			render: function(data, type, row) {
				if (type === "display" || type === "filter") {
					return logIcon(data);
				}
				return logIcon(data);
			}
		}, {
			data: "channel",
			render: $.fn.dataTable.render.text()
		}, {
			data: "message",
			render: $.fn.dataTable.render.text()
		}, {
			data: "remote_ip_address",
			"width": "5%",
			render: function(data, type, row) {
				return ipInfoSpan(data);
			}
		}, {
			"data": "username",
			render: $.fn.dataTable.render.text()
		}, {
			data: "context",
			render: function(data, type, row) {
				return logContext(row);
			},
			orderable: false
		}, ],
		"order": [
			[0, "desc"]
		],
	});
	});
	</script>
	';
}