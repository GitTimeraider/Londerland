<?php
$GLOBALS['londerlandPages'][] = 'settings_tab_editor_pages';
function get_page_settings_tab_editor_pages($Londerland)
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
	$groups = '';
	$default = (string)$Londerland->getDefaultGroupId();
	foreach ($Londerland->groupSelect() as $group) {
		$groups .= '<option value="' . (int)$group['value'] . '"' . ((string)$group['value'] === $default ? ' selected' : '') . '>' . htmlspecialchars((string)$group['name'], ENT_QUOTES, 'UTF-8', false) . '</option>';
	}
	return '
<div class="white-box bg-org page-editor" id="page-editor">
	<div class="page-editor-list">
		<div class="audit-log-head">
			<h3 class="box-title m-b-0" lang="en">Pages</h3>
			<button class="btn btn-sm btn-info waves-effect" type="button" data-page-action="new"><i class="fa fa-plus m-r-5"></i><span lang="en">New page</span></button>
		</div>
		<p class="text-muted" lang="en">Your own pages, written in Markdown. Each page is shown by a tab: the group, icon and place in the menu are set on that tab, under Tabs.</p>
		<div class="table-responsive">
			<table class="table table-sm align-middle">
				<thead><tr><th lang="en">Title</th><th lang="en">Tab</th><th lang="en">Changed</th><th></th></tr></thead>
				<tbody class="page-editor-rows"><tr><td colspan="4"><i class="fa fa-spin fa-spinner"></i></td></tr></tbody>
			</table>
		</div>
	</div>
	<form class="page-editor-form" hidden>
		<div class="row g-2">
			<div class="col-md-8">
				<label class="form-label" for="page-editor-title" lang="en">Title</label>
				<input class="form-control" id="page-editor-title" type="text" maxlength="50" required autocomplete="off">
			</div>
			<div class="col-md-4 page-editor-new-only">
				<label class="form-label" for="page-editor-group" lang="en">Who sees it (this group and higher)</label>
				<select class="form-select" id="page-editor-group">' . $groups . '</select>
			</div>
		</div>
		<div class="page-editor-toolbar" role="toolbar" aria-label="Formatting">
			<button type="button" class="btn btn-sm btn-secondary" data-page-format="heading" title="Heading" aria-label="Heading"><i class="fa fa-header"></i></button>
			<button type="button" class="btn btn-sm btn-secondary" data-page-format="bold" title="Bold (Ctrl+B)" aria-label="Bold"><i class="fa fa-bold"></i></button>
			<button type="button" class="btn btn-sm btn-secondary" data-page-format="italic" title="Italic (Ctrl+I)" aria-label="Italic"><i class="fa fa-italic"></i></button>
			<button type="button" class="btn btn-sm btn-secondary" data-page-format="link" title="Link" aria-label="Link"><i class="fa fa-link"></i></button>
			<button type="button" class="btn btn-sm btn-secondary" data-page-format="image" title="Picture" aria-label="Picture"><i class="fa fa-image"></i></button>
			<button type="button" class="btn btn-sm btn-secondary" data-page-format="list" title="List" aria-label="List"><i class="fa fa-list-ul"></i></button>
			<button type="button" class="btn btn-sm btn-secondary" data-page-format="numbers" title="Numbered list" aria-label="Numbered list"><i class="fa fa-list-ol"></i></button>
			<button type="button" class="btn btn-sm btn-secondary" data-page-format="quote" title="Quote" aria-label="Quote"><i class="fa fa-quote-left"></i></button>
			<button type="button" class="btn btn-sm btn-secondary" data-page-format="code" title="Code" aria-label="Code"><i class="fa fa-code"></i></button>
			<button type="button" class="btn btn-sm btn-secondary" data-page-format="table" title="Table" aria-label="Table"><i class="fa fa-table"></i></button>
		</div>
		<div class="page-editor-panes">
			<textarea class="form-control" id="page-editor-content" spellcheck="true" maxlength="200000" aria-label="Text of the page (Markdown)"></textarea>
			<div class="page-editor-preview" aria-label="Preview" aria-live="off"></div>
		</div>
		<p class="text-muted m-t-10"><small lang="en">Pictures from the Image Manager: data/userTabs/name.png. A link to another tab: #Tab-Name. HTML is shown as text.</small></p>
		<div class="page-editor-buttons">
			<button class="btn btn-info" type="submit"><i class="fa fa-save m-r-5"></i><span lang="en">Save</span></button>
			<button class="btn btn-secondary" type="button" data-page-action="close" lang="en">Close</button>
		</div>
	</form>
</div>
<script>
	londerlandLoadLibrary("pages").then(function () { londerlandPages.start(); });
</script>
';
}
