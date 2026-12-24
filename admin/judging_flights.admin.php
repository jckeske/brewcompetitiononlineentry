<?php

// Redirect if directly accessed without authenticated session
if ((!isset($_SESSION['loginUsername'])) || ((isset($_SESSION['loginUsername'])) && ($_SESSION['userLevel'] > 1))) {
    if (function_exists('redirect_or_exit')) redirect_or_exit("../../403.php");
    else { header("Location: ../../403.php"); exit(); }
}

/**
 * Manual pull order. Two additions to this screen:
 *  - $rows_flight_counts: the flights that actually exist for the table being
 *    edited, with their entry counts (links to each flight's Pull Order view).
 *  - The Pull Order view itself (&flight=N on the Edit Flights URL): every
 *    entry in one flight, reorderable. Membership comes from judging_flights
 *    alone - the same set process_judging_flights.inc.php's "reorder" action
 *    saves against - so what is shown is always exactly what can be saved.
 *
 * Queued judging doesn't divide a table into flights, so there the view covers
 * the whole table and the saved order is the table's queue ($reorder_queued).
 */
$reorder_queued = ((isset($_SESSION['jPrefsQueued'])) && ($_SESSION['jPrefsQueued'] == "Y"));
$reorder_flight = ((isset($_GET['flight'])) && (ctype_digit((string) $_GET['flight']))) ? (int) $_GET['flight'] : 0;
if (($reorder_queued) && ($reorder_flight > 0)) $reorder_flight = 1;
$reorder_scope_label = ($reorder_queued) ? "this table" : "Flight ".$reorder_flight;
$reorder_back_url = ($reorder_queued) ? $base_url."index.php?section=admin&amp;go=judging_tables" : $base_url."index.php?section=admin&amp;go=judging_flights&amp;filter=define&amp;action=edit&amp;id=".((!empty($row_tables_edit['id'])) ? (int) $row_tables_edit['id'] : "");
$flight_reorder_view = (($filter != "default") && ($filter != "rounds") && ($action == "edit") && ($reorder_flight > 0) && (!empty($row_tables_edit['id'])));
$rows_flight_counts = array();
$rows_reorder_entries = array();
$flight_order_available = FALSE;
$flight_has_saved_order = FALSE;

if (($filter != "default") && ($filter != "rounds") && ($action == "edit") && (!empty($row_tables_edit['id']))) {

	$flight_order_available = flight_entry_order_ready();

}

if (($filter != "default") && ($filter != "rounds") && ($action == "edit") && (!empty($row_tables_edit['id'])) && (!$reorder_queued)) {

	$query_flight_counts = sprintf("SELECT flightNumber, COUNT(*) AS count FROM `%s` WHERE flightTable = ? AND flightNumber IS NOT NULL AND flightEntryID IS NOT NULL GROUP BY flightNumber ORDER BY flightNumber ASC", $judging_flights_db_table);
	$rows_flight_counts = $db_conn->rawQuery($query_flight_counts, array($row_tables_edit['id']));
	if (!$rows_flight_counts) $rows_flight_counts = array();

	// Asked for a flight with no entries (the tables screen always links to
	// Flight 1): open the table's first flight that has some instead.
	if (($flight_reorder_view) && (!empty($rows_flight_counts))) {
		$reorder_flights_in_use = array_map('intval', array_column($rows_flight_counts, 'flightNumber'));
		if (!in_array($reorder_flight, $reorder_flights_in_use, TRUE)) {
			$reorder_flight = $reorder_flights_in_use[0];
			$reorder_scope_label = "Flight ".$reorder_flight;
		}
	}

}

if (($flight_reorder_view) && ($flight_order_available)) {

	// Saved positions first (NULLs - entries flighted since the last save - after them),
	// then the same style/number order the flight has by default.
	$reorder_scope_sql = "f.flightTable = ?";
	$reorder_scope_params = array($row_tables_edit['id']);
	if (!$reorder_queued) {
		$reorder_scope_sql .= " AND f.flightNumber = ?";
		$reorder_scope_params[] = $reorder_flight;
	}

	$query_reorder_entries = sprintf("SELECT f.flightEntryID, f.flightEntryOrder, b.id, b.brewJudgingNumber, b.brewStyle, b.brewCategorySort, b.brewSubCategory, b.brewInfo, b.brewInfoOptional, b.brewMead1, b.brewMead2, b.brewMead3, b.brewABV, b.brewReceived FROM `%s` f INNER JOIN `%s` b ON b.id = f.flightEntryID WHERE ".$reorder_scope_sql." ORDER BY f.flightEntryOrder IS NULL ASC, f.flightEntryOrder ASC, b.brewCategorySort ASC, b.brewSubCategory ASC, b.brewJudgingNumber ASC, b.id ASC", $judging_flights_db_table, $brewing_db_table);
	$rows_reorder_entries = $db_conn->rawQuery($query_reorder_entries, $reorder_scope_params);
	if (!$rows_reorder_entries) $rows_reorder_entries = array();

	foreach ($rows_reorder_entries as $row_reorder_entry) {
		if ($row_reorder_entry['flightEntryOrder'] !== NULL) $flight_has_saved_order = TRUE;
	}

}

if (($filter != "default") && ($filter != "rounds") && (!$flight_reorder_view))  {

	// get variables
	$entry_count = get_table_info(1,"count_total",$row_tables_edit['id'],$dbTable,"default");
	$flight_count = ceil($entry_count/$_SESSION['jPrefsFlightEntries']);

	$a = explode(",", $row_tables_edit['tableStyles']);
	$flight_table_tbody = "";

	foreach (array_unique($a) as $value) {

        $style_name = style_convert($value,"8",$base_url);

		include (DB.'admin_judging_flights.db.php');

		if ($row_entries) {

			foreach ($rows_entries as $row_entries) {

				$random = random_generator(7,2);
				$flight_number_entry = "";
				$flight_number_value = "";
				$hidden_input_id = "";
				$checked = "";

				if ($action == "edit") {
					$flight_number_entry = flight_entry_info($row_entries['id'], $row_tables_edit['id']);
					$flight_number_value = explode("^",$flight_number_entry);
				}

				if ($action == "add") $hidden_input_id = $row_entries['id'];
				elseif (($action == "edit") && (!empty($flight_number_value[0]))) $hidden_input_id = $flight_number_value[0];
				else $hidden_input_id = $random;

				$flight_table_tbody .= "<tr>\n";
				$flight_table_tbody .= "<td>";
				$flight_table_tbody .= $row_entries['brewJudgingNumber'];
				$flight_table_tbody .= "<input type=\"hidden\" name=\"id[]\" value=\"".$hidden_input_id."\">";
				$flight_table_tbody .= "<input type=\"hidden\" name=\"flightTable\" value=\"".$row_tables_edit['id']."\">";
				$flight_table_tbody .= "<input type=\"hidden\" name=\"flightEntryID".$hidden_input_id."\" value=\"".$row_entries['id']."\">";
				$flight_table_tbody .= "</td>\n";

				$flight_table_tbody .= "<td>";
				if ($_SESSION['style_set_no_numbering']) $flight_table_tbody .= h($row_entries['brewStyle']);
				elseif ($_SESSION['prefsStyleSet'] == "AABC") $flight_table_tbody .= ltrim($row_entries['brewCategorySort'],"0").".".ltrim($row_entries['brewSubCategory'],"0")." ".style_convert($row_entries['brewCategorySort'],1,$base_url).": ".h($row_entries['brewStyle']);
				else $flight_table_tbody .= $row_entries['brewCategorySort'].$row_entries['brewSubCategory']." ".style_convert($row_entries['brewCategorySort'],1,$base_url).": ".h($row_entries['brewStyle']);
				$flight_table_tbody .= "</td>\n";

				for($i=1; $i<$flight_count+1; $i++) {
					if (($action == "add") && ($i == 1)) $checked = "checked";
					elseif (($action == "edit") && (isset($flight_number_value[1])) && ($flight_number_value[1] == $i)) $checked = "checked";
					else $checked = "";
					$flight_table_tbody .= "<td>";
					$flight_table_tbody .= "<input type=\"radio\" name=\"flightNumber".$hidden_input_id."\" value=\"flight".$i."\" ".$checked.">";
					$flight_table_tbody .= "</td>\n";
				}

				$flight_table_tbody .= "<td>";
				if (($action == "edit") && (isset($flight_number_value[3]))) $flight_table_tbody .= $flight_number_value[3];
				else $flight_table_tbody .= "&nbsp;";
				$flight_table_tbody .= "</td>\n";
				$flight_table_tbody .= "<td>";
				$flight_table_tbody .= str_replace("^"," | ",$row_entries['brewInfo']);
				if (!empty($row_entries['brewInfoOptional'])) $flight_table_tbody .= $row_entries['brewInfoOptional'];
				$flight_table_tbody .= "</td>\n";
				$flight_table_tbody .= "</tr>\n";

			}

		}

	}

}

$title = "";
if ($flight_reorder_view) $title = ": Pull Order for Table ".h($row_tables_edit['tableNumber'])." &ndash; ".h($row_tables_edit['tableName']).(($reorder_queued) ? "" : ", Flight ".$reorder_flight);
elseif (($action == "edit") && ($id != "default") && ($filter == "default")) $title = ": Edit Flights for Table ".h($row_tables_edit['tableNumber'])." &ndash; ".h($row_tables_edit['tableName']);
elseif (($action == "add") && ($id != "default") && ($filter == "default")) $title = ": Define Flights for Table ".h($row_tables_edit['tableNumber'])." &ndash; ".h($row_tables_edit['tableName']);
elseif (($action == "assign") && ($filter == "rounds"))  $title = ": Assign $assign_to to Rounds";
else $title =  ": Define/Edit Flights"; ?>
<p onload="updateButCount(event);" class="lead"><?php echo h($_SESSION['contestName']).$title;  ?></p>
<div class="bcoem-admin-element hidden-print">
   	<!-- Postion 1: View All Button -->
    <div class="btn-group" role="group" aria-label="...">
        <a class="btn btn-default" href="<?php echo $base_url; ?>index.php?section=admin&amp;go=judging_tables"><span class="fa fa-arrow-circle-left"></span> All Tables</a>
    </div><!-- ./button group -->
    <?php if (($action != "default") && ($_SESSION['jPrefsQueued'] == "N")) { ?>
	<!-- Postion 2: Add/Edit Button -->
    <div class="btn-group" role="group" aria-label="...">
        <a class="btn btn-default" href="<?php echo $base_url; ?>index.php?section=admin&amp;go=judging_flights"><span class="fa fa-plus-circle"></span> Add/Edit Flights</a>
    </div><!-- ./button group -->
    <?php } ?>
    <?php if ($filter == "default") { ?>
	<!-- Postion 2: Add/Edit Button -->
    <div class="btn-group" role="group" aria-label="...">
        <a class="btn btn-default" href="<?php echo $base_url; ?>index.php?section=admin&go=judging_flights&amp;action=assign&amp;filter=rounds"><span class="fa fa-check-circle"></span> Assign Flights to Rounds</a>
    </div><!-- ./button group -->
    <?php } ?>
</div>
<?php
if ($filter == "default") {
if ($totalRows_tables > 0) {
?>
<div class="bcoem-admin-element hidden-print">
    <div class="btn-group" role="group" aria-label="modals">
        <button type="button" class="btn btn-default dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
            Choose a Table <span class="caret"></span>
        </button>
        <ul class="dropdown-menu">
            <?php foreach ($rows_tables_edit as $row_tables_edit) {

                $table_choose = table_choose($section,$go,$action,$row_tables_edit['id'],$view,"default","flight_choose");
                $table_choose = explode("^",$table_choose);
                if ($table_choose[0] > 0) $table_choose_display = "edit&amp;id=".$table_choose[1]; else $table_choose_display = "add&amp;id=".$table_choose[1];

                ?>
            <li class="small"><a href="<?php echo $base_url; ?>index.php?section=admin&amp;go=judging_flights&amp;filter=define&amp;action=<?php echo $table_choose_display; ?>"><?php echo "Table ".h($row_tables_edit['tableNumber']).": ".h($row_tables_edit['tableName']); ?></a></li>
            <?php } ?>
        </ul>
    </div>
</div>
<?php } else echo "<p>No tables have been defined. <a href='".$base_url."index.php?section=admin&amp;go=judging_tables&amp;action=add'>Tables must be defined</a> before flights can be assigned to them.</p>";
} if ($flight_reorder_view) { ?>
<p><strong>Table Location:</strong> <?php echo table_location($row_tables_edit['id'],$_SESSION['prefsDateFormat'],$_SESSION['prefsTimeZone'],$_SESSION['prefsTimeFormat'],"default"); ?></p>
<?php if (count($rows_flight_counts) > 1) { ?>
<div class="bcoem-admin-element hidden-print">
	<div class="btn-group" role="group" aria-label="Flights at this table">
		<?php foreach ($rows_flight_counts as $row_flight_counts) { ?>
		<a class="btn btn-sm <?php echo ((int) $row_flight_counts['flightNumber'] == $reorder_flight) ? "btn-primary" : "btn-default"; ?>" href="<?php echo $base_url; ?>index.php?section=admin&amp;go=judging_flights&amp;filter=define&amp;action=edit&amp;id=<?php echo (int) $row_tables_edit['id']; ?>&amp;flight=<?php echo (int) $row_flight_counts['flightNumber']; ?>">Flight <?php echo (int) $row_flight_counts['flightNumber']; ?> <span class="badge"><?php echo (int) $row_flight_counts['count']; ?></span></a>
		<?php } ?>
	</div>
</div>
<?php } ?>
<?php if (!$flight_order_available) { ?>
<div class="alert alert-danger"><span class="fa fa-lg fa-exclamation-circle"></span> <strong>Pull order is not available yet.</strong> The database could not be updated to store it. Run the update script (or check that the database user is allowed to alter tables) and try again.</div>
<?php } elseif (empty($rows_reorder_entries)) { ?>
<?php if ($reorder_queued) { ?>
<p>No entries are assigned to this table yet. <a href="<?php echo $reorder_back_url; ?>">Back to all tables</a>.</p>
<?php } else { ?>
<p>No entries are assigned to Flight <?php echo $reorder_flight; ?> of this table. <a href="<?php echo $reorder_back_url; ?>">Edit this table&rsquo;s flights</a>.</p>
<?php } ?>
<?php } else { ?>
<?php if ($reorder_queued) { ?>
<p>Set the order in which the <?php echo count($rows_reorder_entries); ?> entries at this table are pulled and served. With queued judging this is the table&rsquo;s queue: every judge pair or team works down the same list. Drag a row, or use its arrow buttons, then choose <strong>Save Pull Order</strong>. Entries of the same style move together unless you switch to <strong>Single Entries</strong>. The pullsheet for this table will list entries in this order, numbered in the Pull Order column.</p>
<p class="small text-muted"><?php if ($flight_has_saved_order) { ?><span class="fa fa-check-circle text-success"></span> This table has a saved pull order. Entries added to the table since it was saved are listed last.<?php } else { ?><span class="fa fa-info-circle"></span> This table is in its default order (style, then number). Nothing changes on pullsheets until an order is saved.<?php } ?></p>
<?php } else { ?>
<p>Set the order in which the <?php echo count($rows_reorder_entries); ?> entries in this flight are pulled and served. Drag a row, or use its arrow buttons, then choose <strong>Save Pull Order</strong>. Entries of the same style move together unless you switch to <strong>Single Entries</strong>. Pullsheets for this flight will list entries in this order, numbered in the Pull Order column.</p>
<p class="small text-muted"><?php if ($flight_has_saved_order) { ?><span class="fa fa-check-circle text-success"></span> This flight has a saved pull order. Entries added to the flight since it was saved are listed last.<?php } else { ?><span class="fa fa-info-circle"></span> This flight is in its default order (style, then number). Nothing changes on pullsheets until an order is saved.<?php } ?></p>
<?php } ?>
<form name="flight-reorder" id="flight-reorder-form" method="post" action="<?php echo $base_url; ?>includes/process.inc.php?action=reorder&amp;dbTable=<?php echo $judging_flights_db_table; ?>">
<input type="hidden" name="user_session_token" value ="<?php if (isset($_SESSION['user_session_token'])) echo htmlspecialchars($_SESSION['user_session_token'], ENT_QUOTES, 'UTF-8'); ?>">
<input type="hidden" name="flightTable" value="<?php echo (int) $row_tables_edit['id']; ?>">
<input type="hidden" name="flightNumber" value="<?php echo $reorder_flight; ?>">
<input type="hidden" name="entry_order" id="flight-reorder-input" value="">
<div class="bcoem-admin-element hidden-print" id="flight-reorder-mode">
	<strong>Move:</strong>
	<div class="btn-group btn-group-sm" role="group" aria-label="What the arrows and dragging move">
		<button type="button" class="btn btn-primary" data-reorder-mode="style" aria-pressed="true" title="Arrows and dragging move every entry of a style together"><span class="fa fa-layer-group"></span> Whole Styles</button>
		<button type="button" class="btn btn-default" data-reorder-mode="entry" aria-pressed="false" title="Arrows and dragging move one entry, for example to change the order within a style"><span class="fa fa-minus"></span> Single Entries</button>
	</div>
</div>
<table class="table table-bordered" id="flight-reorder-table">
<thead>
	<tr>
		<th width="1%" nowrap="nowrap">Pull Order</th>
		<th width="1%" nowrap="nowrap" class="hidden-print">Move</th>
		<th width="8%">#</th>
		<th width="30%">Style</th>
		<th>Required Info</th>
	</tr>
</thead>
<tbody>
<?php
$reorder_position = 0;
foreach ($rows_reorder_entries as $row_reorder_entry) {

	$reorder_position++;

	if ($_SESSION['style_set_no_numbering']) $reorder_style = h($row_reorder_entry['brewStyle']);
	elseif ($_SESSION['prefsStyleSet'] == "AABC") $reorder_style = ltrim($row_reorder_entry['brewCategorySort'],"0").".".ltrim($row_reorder_entry['brewSubCategory'],"0")." ".style_convert($row_reorder_entry['brewCategorySort'],1,$base_url).": ".h($row_reorder_entry['brewStyle']);
	else $reorder_style = h($row_reorder_entry['brewCategorySort'].$row_reorder_entry['brewSubCategory'])." ".style_convert($row_reorder_entry['brewCategorySort'],1,$base_url).": ".h($row_reorder_entry['brewStyle']);

	$reorder_info = array();
	if (!empty($row_reorder_entry['brewInfo'])) $reorder_info[] = h(str_replace("^"," | ",$row_reorder_entry['brewInfo']));
	if (!empty($row_reorder_entry['brewInfoOptional'])) $reorder_info[] = h($row_reorder_entry['brewInfoOptional']);
	$reorder_specs = array();
	if (!empty($row_reorder_entry['brewMead3'])) $reorder_specs[] = h($row_reorder_entry['brewMead3']);
	if (!empty($row_reorder_entry['brewMead2'])) $reorder_specs[] = h($row_reorder_entry['brewMead2']);
	if (!empty($row_reorder_entry['brewMead1'])) $reorder_specs[] = h($row_reorder_entry['brewMead1']);
	if (!empty($row_reorder_entry['brewABV'])) $reorder_specs[] = h($row_reorder_entry['brewABV'])."% ABV";
	if (!empty($reorder_specs)) $reorder_info[] = "<span class=\"text-muted\">".implode(" &middot; ",$reorder_specs)."</span>";
?>
	<tr draggable="true" data-entry-id="<?php echo (int) $row_reorder_entry['id']; ?>" data-style-key="<?php echo h($row_reorder_entry['brewCategorySort']."|".$row_reorder_entry['brewSubCategory']); ?>">
		<td class="flight-reorder-position text-center"><strong><?php echo $reorder_position; ?></strong></td>
		<td nowrap="nowrap" class="hidden-print flight-reorder-move">
			<span class="fa fa-grip-vertical flight-reorder-handle" aria-hidden="true" title="Drag to move"></span>
			<div class="btn-group flight-reorder-arrows" role="group">
				<button type="button" class="btn btn-default" data-move="top" title="Move to first" aria-label="Move to first"><span class="fa fa-arrows-up-to-line" aria-hidden="true"></span></button>
				<button type="button" class="btn btn-default" data-move="up" title="Move up" aria-label="Move up"><span class="fa fa-arrow-up" aria-hidden="true"></span></button>
				<button type="button" class="btn btn-default" data-move="down" title="Move down" aria-label="Move down"><span class="fa fa-arrow-down" aria-hidden="true"></span></button>
				<button type="button" class="btn btn-default" data-move="bottom" title="Move to last" aria-label="Move to last"><span class="fa fa-arrows-down-to-line" aria-hidden="true"></span></button>
			</div>
		</td>
		<td><?php echo h($row_reorder_entry['brewJudgingNumber']); if ($row_reorder_entry['brewReceived'] != 1) echo " <span class=\"label label-warning\" title=\"Not marked as received - will not print on pullsheets until it is\">Not received</span>"; ?></td>
		<td><?php echo $reorder_style; ?></td>
		<td><?php echo implode("<br>",$reorder_info); ?></td>
	</tr>
<?php } ?>
</tbody>
</table>
<div class="hidden-print">
	<button type="submit" class="btn btn-primary" id="flight-reorder-save">Save Pull Order</button>
	<a class="btn btn-default" href="<?php echo $reorder_back_url; ?>"><?php echo ($reorder_queued) ? "Back to Tables" : "Back to Flights"; ?></a>
	<?php if ($flight_has_saved_order) { ?>
	<button type="submit" class="btn btn-warning pull-right" name="reset_order" value="1" id="flight-reorder-reset" data-confirm="Reset <?php echo $reorder_scope_label; ?> to its default order? The saved pull order will be removed.">Reset to Default Order</button>
	<?php } ?>
	<span class="text-warning" id="flight-reorder-unsaved" style="display:none; margin-left: 10px;"><span class="fa fa-exclamation-triangle"></span> Unsaved changes</span>
</div>
</form>
<style>
#flight-reorder-table tbody tr { cursor: move; }
#flight-reorder-table tbody tr.flight-reorder-dragging { opacity: 0.4; }
#flight-reorder-table tbody tr.flight-reorder-moved > td { background-color: #fcf8e3; }
#flight-reorder-table > tbody > tr > td { vertical-align: middle; }
#flight-reorder-table .flight-reorder-handle { margin-right: 6px; padding: 7px 5px; border-radius: 4px; color: #aab2bd; cursor: grab; vertical-align: middle; }
#flight-reorder-table tbody tr:hover .flight-reorder-handle { color: #56616f; background-color: rgba(0,0,0,0.06); }
#flight-reorder-table .flight-reorder-arrows { border-radius: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.08); }
#flight-reorder-table .flight-reorder-arrows > .btn { width: 30px; height: 28px; padding: 0; font-size: 12px; line-height: 26px; color: #47525f !important; background-color: #fff; border-color: #cfd6de; transition: background-color .12s, color .12s, border-color .12s; }
#flight-reorder-table .flight-reorder-arrows > .btn:first-child { border-top-left-radius: 6px; border-bottom-left-radius: 6px; }
#flight-reorder-table .flight-reorder-arrows > .btn:last-child { border-top-right-radius: 6px; border-bottom-right-radius: 6px; }
/* The end jumps are the less common action: slightly quieter than the single steps */
#flight-reorder-table .flight-reorder-arrows > .btn[data-move="top"], #flight-reorder-table .flight-reorder-arrows > .btn[data-move="bottom"] { color: #7b8794 !important; background-color: #f6f8fa; }
#flight-reorder-table .flight-reorder-arrows > .btn:hover:not([disabled]), #flight-reorder-table .flight-reorder-arrows > .btn:focus:not([disabled]) { color: #fff !important; background-color: #337ab7; border-color: #2e6da4; z-index: 2; outline: 0; }
#flight-reorder-table .flight-reorder-arrows > .btn:focus:not([disabled]) { box-shadow: 0 0 0 2px rgba(51,122,183,0.35); }
#flight-reorder-table .flight-reorder-arrows > .btn:active:not([disabled]) { background-color: #286090; }
#flight-reorder-table .flight-reorder-arrows > .btn[disabled] { color: #c5ccd3 !important; background-color: #f6f8fa; opacity: 1; box-shadow: none; }
/* Entries of one style read as a block: a heavier rule where the style changes, alternate shading per block */
#flight-reorder-table tbody tr.flight-reorder-style-start > td { border-top: 2px solid #999; }
#flight-reorder-table tbody tr.flight-reorder-style-alt > td { background-color: #f9f9f9; }
/* Whole Styles: only the first row of a block carries the controls (hidden, not removed, so the column keeps its width) */
#flight-reorder-table tbody tr.flight-reorder-follower .flight-reorder-move > * { visibility: hidden; }
#flight-reorder-table tbody tr.flight-reorder-follower > td { border-top-color: transparent; }
/* Keep the four arrow buttons on one line: Bootstrap floats them, and floats don't hold a narrow cell open */
#flight-reorder-table .flight-reorder-move { white-space: nowrap; }
#flight-reorder-table .flight-reorder-move .btn-group { display: inline-flex; flex-wrap: nowrap; vertical-align: middle; }
#flight-reorder-table .flight-reorder-move .btn-group > .btn { float: none; }
</style>
<script src="<?php echo $js_url; ?>flight_reorder.js"></script>
<?php } // end else (entries to reorder) ?>
<?php } elseif (($filter != "default") && ($filter != "rounds"))  { ?>

<script type="text/javascript">
function updateButCount(e) {

	// Get event from W3C or IE event model
	var e = e || window.event;

	// Test that appropriate features are supported
	if (!document.getElementsByTagName || !document.getElementById) return;

	// Initialise variable for keeping count
	var butCount = {
		<?php for($i=1; $i<$flight_count+1; $i++) { echo "flight".$i.":0, ";} ?>
		num:0
	};
	//var butSummary = 'Answers cleared';

	// Event may have come from load, click or reset
	// If event was from 'reset', skip counting yes/no
	if (e && 'reset' != e.type) {

	// Get a collection of the inputs inside x
	var x = document.getElementById('flightCount');
	var rButs = x.getElementsByTagName('input');
	var temp;

	// Loop over all the inputs
		for (var i=0, len=rButs.length; i<len; ++i){
		temp = rButs[i];

		// If the input is a radio button
		if ('radio' == temp.type ) {

		// Add one to the count of radio buttons
		butCount.num += 1;

		// If the button is checked
		if (temp.checked){

		// Add one to butCount.yes or butCount.no as appropriate
		butCount[temp.value] += 1;
		}
	}
}

// Build the summary string - divide butCount.num by two
// to get the number of questions
//butSummary = 'You have answered ' + (butCount.yes + butCount.no)
//+ ' of ' + (butCount.num/2) + ' questions';
}

// Write the totals for yes and no and the summary to the page
<?php for($i=1; $i<$flight_count+1; $i++) { ?>
document.getElementById('<?php echo "flight".$i; ?>').innerHTML = butCount.<?php echo "flight".$i; ?>;
<?php } ?>
// document.getElementById('summary').innerHTML = butSummary;
}
</script>
<?php
echo "<p><strong>Table Location:</strong> ".table_location($row_tables_edit['id'],$_SESSION['prefsDateFormat'],$_SESSION['prefsTimeZone'],$_SESSION['prefsTimeFormat'],"default")."</p>"; ?>
<p>Based upon your <a href="<?php echo $base_url; ?>index.php?section=admin&amp;go=judging_preferences">competition organization preferences</a>,  <?php if ($flight_count == 1) echo " this table only requires one flight."; else echo " this table can be divided into ".readable_number($flight_count)." flights.  For each entry below, designate the flight in which it will be judged."; ?></p>
<?php if (($action == "edit") && ($flight_order_available) && (!empty($rows_flight_counts))) { ?>
<p class="hidden-print">Set the pull order of entries within a flight:
<?php foreach ($rows_flight_counts as $row_flight_counts) { ?>
<a class="btn btn-default btn-xs" href="<?php echo $base_url; ?>index.php?section=admin&amp;go=judging_flights&amp;filter=define&amp;action=edit&amp;id=<?php echo (int) $row_tables_edit['id']; ?>&amp;flight=<?php echo (int) $row_flight_counts['flightNumber']; ?>"><span class="fa fa-sort"></span> Flight <?php echo (int) $row_flight_counts['flightNumber']; ?></a>
<?php } ?>
</p>
<?php } ?>
<form name="flights" method="post" action="<?php echo $base_url; ?>includes/process.inc.php?action=<?php echo $action; ?>&amp;dbTable=<?php echo $judging_flights_db_table; ?>" onreset="updateButCount(event);">
<input type="hidden" name="user_session_token" value ="<?php if (isset($_SESSION['user_session_token'])) echo htmlspecialchars($_SESSION['user_session_token'], ENT_QUOTES, 'UTF-8'); ?>">
<script type="text/javascript" language="javascript">
	 $(document).ready(function() {
		$('#flightCount').dataTable( {
			"bPaginate" : false,
			"sDom": 'frt',
			"bStateSave" : false,
			"bLengthChange" : false,
			"aaSorting": [[1,'asc'],[0,'asc']],
			"bProcessing" : false,
			"aoColumns": [
				{ "asSorting": [  ] },
				{ "asSorting": [  ] },
				<?php for($i=1; $i<$flight_count+1; $i++) { ?>
				{ "asSorting": [  ] },
				<?php } ?>
				{ "asSorting": [  ] },
				{ "asSorting": [  ] }
				]
			} );

			// Populate the initial per-flight totals on load - previously
			// only ever wired to a <p onload="..."> attribute, which isn't a
			// valid event for a <p> element and so silently never fired;
			// counts stayed blank until the user clicked a radio button and
			// hit the table's own onclick handler.
			updateButCount({type: 'load'});

		} );
</script>
<table class="table table-responsive table-striped table-bordered" id="flightCount" onclick="updateButCount(event);">
<thead>
	<tr>
    	<th>#</th>
        <th width="30%">Style</th>
        <?php for($i=1; $i<$flight_count+1; $i++) { ?>
    	<th width="1%" nowrap="nowrap">Flight <?php echo $i; ?></th>
		<?php } ?>
        <th>Round</th>
        <th>Required Info</th>
    </tr>
</thead>
<tbody>
	<?php echo $flight_table_tbody; ?>
    </tbody>
    <tfoot>
    <tr>
        <td><span style="display:none">9999999999</span></td>
        <td style="text-align:right;">Total Entries per Flight (of <?php echo $entry_count; ?>):</td>
        <?php for($i=1; $i<$flight_count+1; $i++) { ?>
    	<td id="flight<?php echo $i; ?>"></td>
        <?php } ?>
        <td>&nbsp;</td>
        <td>&nbsp;</td>
    </tr>
	</tfoot>
</table>
<input type="submit" class="btn btn-primary" value="<?php if ($action == "edit") echo "Update"; else echo "Submit"; ?>">
<?php if (isset($_SERVER['HTTP_REFERER'])) { ?>
<input type="hidden" name="relocate" value="<?php echo relocate($_SERVER['HTTP_REFERER'],"default",$msg,$id); ?>">
<?php } else { ?>
<input type="hidden" name="relocate" value="<?php echo relocate($base_url."index.php?section=admin&go=judging_tables","default",$msg,$id); ?>">
<?php } ?>
</form>
<?php } // end if ($filter !="default")
?>

<?php
if (($action == "assign") && ($filter == "rounds")) {
	if ($totalRows_tables > 0) {
?>
<form class="form-horizontal" name="form1" role="form" id="formfield" method="post" action="<?php echo $base_url; ?>includes/process.inc.php?action=<?php echo $action; ?>&amp;dbTable=<?php echo $judging_flights_db_table; ?>&amp;filter=<?php echo $filter; ?>">
<input type="hidden" name="user_session_token" value ="<?php if (isset($_SESSION['user_session_token'])) echo htmlspecialchars($_SESSION['user_session_token'], ENT_QUOTES, 'UTF-8'); ?>">
<?php
		foreach ($rows_tables_edit as $row_tables_edit) { $a[] = $row_tables_edit['id']; }

		//print_r($a);

		foreach (array_unique($a) as $flight_table) {

			include (DB.'admin_judging_flights.db.php');
			//echo $query_flights."<br>";
			//echo $totalRows_flights."<br>";

			$judging_location_rounds = "";
			$judging_table_name = "Table ".h($row_tables['tableNumber'])." &ndash; ".h($row_tables['tableName']);
			$judging_location_string = "";
			$location_missing = FALSE;

			if ($row_table_location) {
				if ($row_table_location['judgingRounds'] > 1) $judging_location_rounds = $row_table_location['judgingRounds']." rounds";
				else $judging_location_rounds = $judging_location_rounds = $row_table_location['judgingRounds']." round";
				if ($_SESSION['jPrefsQueued'] == "N") $judging_table_name .= " <small><a href=\"".$base_url."index.php?section=admin&amp;go=judging_flights&amp;filter=define&amp;action=edit&amp;id=".$flight_table." data-toggle=\"tooltip\" data-placement=\"top\" title=\"Define/Edit the ".h($row_tables['tableName'])." Flights\"><span class=\"fa fa-lg fa-pencil-square-o\"></span></a></small>";

				$judging_location_string = h($row_table_location['judgingLocName'])." &ndash; ".h(getTimeZoneDateTime($_SESSION['prefsTimeZone'], $row_table_location['judgingDate'], $_SESSION['prefsDateFormat'],  $_SESSION['prefsTimeFormat'], "long", "date-time"))." (".$judging_location_rounds." <a href=\"".$base_url."index.php?section=admin&amp;go=judging&amp;action=edit&amp;id=".$row_table_location['id']."\" data-toggle=\"tooltip\" data-placement=\"top\" title=\"Edit the ".h($row_table_location['judgingLocName'])." location\">defined for this location</a>)";
			} else {
				$location_missing = TRUE;
				$judging_location_string = sprintf("<span class=\"text-danger\">No location chosen.</span> <a href=\"%s%s\">Choose a location</a>.",$base_url."index.php?section=admin&amp;go=judging_tables&amp;action=edit&amp;id=",$row_tables['id']);
			}
			
?>


	<h4><?php echo $judging_table_name; ?></h4>

	<p><strong>Location:</strong> <?php echo $judging_location_string; ?></p>
	<?php

	if (($totalRows_flights > 0) && (!$location_missing)) {
		if ($_SESSION['jPrefsQueued'] == "N") $flight_no_total = $row_flights['flightNumber']; else $flight_no_total = 1;

		for($i=1; $i<$flight_no_total+1; $i++) {
			$flight_round_number = flight_round_number($flight_table,$i);
			$random = random_generator(7,2);
		?>
        <input type="hidden" name="id[]" value="<?php echo $random ?>" />
        <input type="hidden" name="flightTable<?php echo $random ?>" value="<?php echo $row_tables['id']; ?>" />
        <input type="hidden" name="flightNumber<?php echo $random ?>" value="<?php echo $i; ?>" />
        <input type="hidden" name="flightRoundPrevious<?php echo $random ?>" value="<?php echo $flight_round_number; ?>" />
		<div class="form-group"><!-- Form Group NOT REQUIRED Select -->
			<label for="table_choice" class="col-sm-2 control-label">Assign <?php if ($_SESSION['jPrefsQueued'] == "N") echo "Flight $i"; else echo "Table"; ?> to:</label>
			<div class="col-sm-3">
			<!-- Input Here -->
			<select class="selectpicker" name="flightRound<?php echo $random ?>" id="flightRound<?php echo $random ?>" data-width="auto">
				<option value="">Not Assigned to a Round</option>
				<?php for($r=1; $r<$row_table_location['judgingRounds']+1; $r++) { ?>
				<option value="<?php echo $r; ?>" <?php if ($flight_round_number == $r) echo "selected"; ?>>Round <?php echo $r; ?></option>
				<?php } ?>
			</select>
			</div>
		</div><!-- ./Form Group -->
		<?php }
	} else echo "<p>No flights have been defined.</p>";
  } ?>
<p><input type="button" name="Submit" id="submitBtn" data-toggle="modal" data-target="#confirm-submit" class="btn btn-primary" value="Assign"></p>

<!-- Form submit confirmation modal -->
<!-- Refer to bcoem_custom.js for configuration -->
<div class="modal fade" id="confirm-submit" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
            	<button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                <h4 class="modal-title">Please Confirm</h4>
            </div>
            <div class="modal-body">
                <strong><em>All</em> applicable judging/stewarding assignments will be deleted if you have changed a table&rsquo;s round assignment.</strong> Do you wish to continue? This cannot be undone.
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-danger" data-dismiss="modal">Cancel</button>
                <a href="#" id="submit" class="btn btn-success success">Yes</a>
            </div>
        </div>
    </div>
</div>
<?php if (isset($_SERVER['HTTP_REFERER'])) { ?>
<input type="hidden" name="relocate" value="<?php echo relocate($_SERVER['HTTP_REFERER'],"default",$msg,$id); ?>">
<?php } else { ?>
<input type="hidden" name="relocate" value="<?php echo relocate($base_url."index.php?section=admin&go=judging_tables","default",$msg,$id); ?>">
<?php } ?>
</form>
<?php } // end if ($totalRows_tables > 0) ?>
<?php } // end if ($action == "assign") ?>