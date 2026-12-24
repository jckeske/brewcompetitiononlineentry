<?php 

// Redirect if directly accessed without authenticated session
if ((!isset($_SESSION['loginUsername'])) || ((isset($_SESSION['loginUsername'])) && ($_SESSION['userLevel'] > 1))) {
    $redirect = "../../403.php";
    $redirect_go_to = sprintf("Location: %s", $redirect);
    header($redirect_go_to);
    exit();
}

$section = "sorting";

/**
 * Sorting sheets by judging table (go=tables): one page per table, entries in
 * the table's pull order where one has been saved (Admin > Pull Order), so
 * collected entries can be sorted straight into each table's boxes in the
 * order the stewards will pull them. Entries whose style is not at any table
 * are listed on a final page so none are missed.
 */
if ($go == "tables") {

	if (!function_exists('score_style_data')) require_once (LIB.'admin.lib.php');

	$sorting_by_flight = !((isset($_SESSION['jPrefsQueued'])) && ($_SESSION['jPrefsQueued'] == "Y"));
	$sorting_columns = "id,brewName,brewStyle,brewCategory,brewCategorySort,brewSubCategory,brewBrewerLastName,brewBrewerFirstName,brewCoBrewer,brewBrewerID,brewJudgingNumber,brewPaid,brewReceived";
	$sorting_listed = array();
	$sorting_pages = array();

	$sorting_style_order = function($a, $b) {
		return array($a['brewCategorySort'], $a['brewSubCategory'], $a['brewJudgingNumber'], $a['id']) <=> array($b['brewCategorySort'], $b['brewSubCategory'], $b['brewJudgingNumber'], $b['id']);
	};

	$db_conn->orderBy('tableNumber', 'ASC');
	$sorting_tables = $db_conn->get($prefix."judging_tables");

	if (is_array($sorting_tables)) foreach ($sorting_tables as $sorting_table) {

		$sorting_pull = table_pull_order($sorting_table['id']);
		$sorting_rows = array();

		foreach (array_unique(explode(",", (string) $sorting_table['tableStyles'])) as $sorting_style_id) {

			if (empty($sorting_style_id)) continue;
			$sorting_style = score_style_data($sorting_style_id);
			if (empty($sorting_style)) continue;
			$sorting_style = explode("^", $sorting_style);

			$db_conn->where('brewCategorySort', $sorting_style[0]);
			$db_conn->where('brewSubCategory', $sorting_style[1]);
			$sorting_found = $db_conn->get($prefix."brewing", null, $sorting_columns);

			if (is_array($sorting_found)) foreach ($sorting_found as $sorting_entry) {
				if (isset($sorting_listed[$sorting_entry['id']])) continue;
				$sorting_listed[$sorting_entry['id']] = TRUE;
				$sorting_rows[] = $sorting_entry;
			}

		}

		// Pull order first (it already runs flight by flight when not queued);
		// entries with no place in it follow in style order.
		usort($sorting_rows, function($a, $b) use ($sorting_pull, $sorting_style_order) {
			$rank_a = $sorting_pull['rank'][$a['id']] ?? PHP_INT_MAX;
			$rank_b = $sorting_pull['rank'][$b['id']] ?? PHP_INT_MAX;
			if ($rank_a !== $rank_b) return $rank_a <=> $rank_b;
			return $sorting_style_order($a, $b);
		});

		$sorting_pages[] = array(
			'title' => sprintf("%s %s: %s", $label_table, h($sorting_table['tableNumber']), h($sorting_table['tableName'])),
			'rows' => $sorting_rows,
			'pull' => $sorting_pull
		);

	}

	$db_conn->orderBy('brewCategorySort', 'ASC');
	$db_conn->orderBy('brewSubCategory', 'ASC');
	$db_conn->orderBy('id', 'ASC');
	$sorting_all = $db_conn->get($prefix."brewing", null, $sorting_columns);
	$sorting_rows = array();
	if (is_array($sorting_all)) foreach ($sorting_all as $sorting_entry) {
		if (!isset($sorting_listed[$sorting_entry['id']])) $sorting_rows[] = $sorting_entry;
	}
	if (!empty($sorting_rows)) $sorting_pages[] = array('title' => "Not Assigned to a Table", 'rows' => $sorting_rows, 'pull' => NULL);

	foreach ($sorting_pages as $sorting_page) {

		if (empty($sorting_page['rows'])) continue;

		$sorting_count = count($sorting_page['rows']);
		$sorting_ordered = (($sorting_page['pull'] !== NULL) && ($sorting_page['pull']['ordered']));
		$sorting_show_flight = (($sorting_by_flight) && ($sorting_page['pull'] !== NULL) && (count(array_unique($sorting_page['pull']['flight'])) > 1));
		?>
	<div class="page-header">
		<h2><?php echo $sorting_page['title']; ?><br><small><em class="text-muted"><?php echo $sorting_count." ".(($sorting_count == 1) ? $label_entry : $label_entries); ?></em></small></h2>
	</div>
	<table class="table table-bordered table-striped">
	<thead>
	<tr>
		<?php if ($sorting_ordered) { ?><th width="5%" nowrap><?php echo $label_pull_order; ?></th><?php } ?>
		<?php if ($sorting_show_flight) { ?><th width="5%" nowrap><?php echo $label_flight; ?></th><?php } ?>
		<th width="5%" nowrap><?php echo $label_entry; ?></th>
		<?php if ($view == "default") { ?><th width="5%" nowrap><?php echo $label_judging; ?></th><?php } ?>
		<th width="20%"><?php echo $label_brewer; ?></th>
		<th><?php echo $label_name; ?></th>
		<th width="20%"><?php echo $label_style; ?></th>
		<th width="5%"><?php echo $label_contact; ?></th>
		<th width="5%"><?php echo $label_paid; ?></th>
		<th width="5%"><?php echo $label_sorted; ?></th>
		<th width="5%"><?php echo $label_box; ?></th>
	</tr>
	</thead>
	<tbody>
	<?php foreach ($sorting_page['rows'] as $row_entries) {
		$info = brewer_info($row_entries['brewBrewerID']);
		$brewer_info = explode("^",$info);
		if ($brewer_info[14] == "United States") $phone = format_phone_us($brewer_info[2]); else $phone = $brewer_info[2];
		$entry_name = html_entity_decode((string) $row_entries['brewName'],ENT_QUOTES|ENT_XML1,"UTF-8");
		$entry_name = htmlentities($entry_name,ENT_QUOTES|ENT_SUBSTITUTE|ENT_HTML5,"UTF-8");
		?>
	<tr>
		<?php if ($sorting_ordered) { ?><td class="text-center"><strong><?php echo $sorting_page['pull']['number'][$row_entries['id']] ?? ""; ?></strong></td><?php } ?>
		<?php if ($sorting_show_flight) { ?><td class="text-center"><?php echo $sorting_page['pull']['flight'][$row_entries['id']] ?? ""; ?></td><?php } ?>
		<td><?php echo sprintf("%06s",$row_entries['id']); ?></td>
		<?php if ($view == "default") { ?><td><?php echo $row_entries['brewJudgingNumber']; ?></td><?php } ?>
		<td><?php echo $row_entries['brewBrewerLastName'].", ".$row_entries['brewBrewerFirstName']; if (!empty($row_entries['brewCoBrewer'])) echo "<br>".$row_entries['brewCoBrewer']; ?></td>
		<td><?php echo $entry_name; ?></td>
		<td><?php echo $row_entries['brewCategory'].$row_entries['brewSubCategory']." ".$row_entries['brewStyle']; ?></td>
		<td><small><?php echo $brewer_info[6]; ?><br><?php echo $phone; ?></small></td>
		<td><?php if ($row_entries['brewPaid'] == "1") echo "<p class=\"box_small\" style=\"vertical-align:middle; text-align: center;\"><span class=\"fa fa-lg fa-check\"></span></p>"; else echo "<p class='box_small'></p>"; ?></td>
		<td><p class="box_small"></p></td>
		<td><p class="box"></p></td>
	</tr>
	<?php } ?>
	</tbody>
	</table>
	<div style="page-break-after:always;"></div>
		<?php

	}

	return;

}

include (DB.'styles.db.php');

foreach ($rows_styles as $row_styles) {
	$a[] = $row_styles['brewStyleGroup'];
}

if ($_SESSION['style_set_no_numbering']) {
	include (INCLUDES.'ba_constants.inc.php');
	$s = array_merge($a,$ba_beer_categories);
}
else $s = $a;

sort($s,SORT_NUMERIC);

// print_r($s);
 
foreach (array_unique($s) as $style) { 
include (DB.'output_sorting.db.php');
	
// echo $query_entries."<br>";
	
if ($totalRows_entries > 0) {
	if ($totalRows_entries == 1) $total_entries = $totalRows_entries." Entry"; else $total_entries = $totalRows_entries." Entries";
	
	if (($_SESSION['style_set_no_numbering']) && ($style < 28))  $title = sprintf("%s<br><small><em class=\"text-muted\">%s</em></small>", $ba_category_names[$style], $total_entries);
	elseif (($_SESSION['style_set_no_numbering']) && ($style > 28))  $title = sprintf("%s<br><small><em class=\"text-muted\">%s</em></small>", style_convert($style,1,$base_url), $total_entries);
	else $title = sprintf("%s %s: %s<br><small><em class=\"text-muted\">%s</em></small>", $label_category, ltrim($style,"0"), style_convert($style,1,$base_url), $total_entries);
	
	
?>
    <div class="page-header">
       <h2><?php echo $title; ?></h2>
	</div>
    <?php if ($go == "default") { ?>
     <script type="text/javascript" language="javascript">
	 $(document).ready(function() {
		$('#sortable<?php echo $style; ?>').dataTable( {
			"bPaginate" : false,
			"sDom": 'rt',
			"bStateSave" : false,
			"bLengthChange" : false,
			<?php if ($view == "default") { ?>
			"aaSorting": [[4,'asc'],[1,'asc']],
			<?php } ?>
			<?php if ($view == "entry") { ?>
			"aaSorting": [[4,'asc'],[0,'asc']],
			<?php } ?>
			"bProcessing" : false,
			"aoColumns": [
				{ "asSorting": [  ] },
				{ "asSorting": [  ] },
				{ "asSorting": [  ] },
				{ "asSorting": [  ] },
				{ "asSorting": [  ] },
				<?php if ($view == "default") { ?>
				{ "asSorting": [  ] },
				<?php } ?>
				{ "asSorting": [  ] },
				{ "asSorting": [  ] },
				{ "asSorting": [  ] },
				{ "asSorting": [  ] } 
				]
			} );
		} );
	</script>
    <table class="table table-bordered table-striped" id="sortable<?php echo $style; ?>">
    <thead>
    <tr>
    	<th width="5%" nowrap><?php echo $label_entry; ?></th>
    	<?php if ($view == "default") { ?>
        <th width="5%" nowrap><?php echo $label_judging; ?></th>
		<?php } ?>
        <th width="20%"><?php echo $label_brewer; ?></th>
        <th><?php echo $label_name; ?></th>
        <th width="20%"><?php echo $label_style; ?></th>
        <th width="5%"><?php echo $label_subcategory; ?></th>
        <th width="5%"><?php echo $label_contact; ?></th>
        <th width="5%"><?php echo $label_paid; ?></th>
        <th width="5%"><?php echo $label_sorted; ?></th>
        <th width="5%"><?php echo $label_box; ?></th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($rows_entries as $row_entries) {
	$info = brewer_info($row_entries['brewBrewerID']);
	$brewer_info = explode("^",$info);
	if ($brewer_info[14] == "United States") $phone = format_phone_us($brewer_info[2]); else $phone = $brewer_info[2];
	?>
    <tr>
        <td><?php echo sprintf("%06s",$row_entries['id']); ?></td>
        <?php if ($view == "default") { ?>
        <td><?php echo $row_entries['brewJudgingNumber'];  ?></td>
        <?php } ?>
        <td><?php echo $row_entries['brewBrewerLastName'].", ".$row_entries['brewBrewerFirstName']; if (isset($row_entries['brewCoBrewer'])) echo "<br>".$row_entries['brewCoBrewer']; ?></td>
        <td>
        	<?php
        	$entry_name = html_entity_decode($row_entries['brewName'],ENT_QUOTES|ENT_XML1,"UTF-8");
            $entry_name = htmlentities($entry_name,ENT_QUOTES|ENT_SUBSTITUTE|ENT_HTML5,"UTF-8");
        	echo $entry_name; 
        	?>
        </td>
        <td><span class="hidden"><?php echo $row_entries['brewCategorySort'].$row_entries['brewSubCategory']; ?></span><?php echo $row_entries['brewStyle']; ?></td>
        <td><?php echo $row_entries['brewSubCategory']; ?></td>
        <td><small><?php echo $brewer_info[6]; ?><br><?php echo $phone; ?></small></td>
        <td><?php if ($row_entries['brewPaid'] == "1") echo "<p class=\"box_small\" style=\"vertical-align:middle; text-align: center;\"><span class=\"fa fa-lg fa-check\"></span></p>"; else echo "<p class='box_small'></p>"; ?></td>
        <td><p class="box_small"></p></td>
        <td><p class="box"></p></td>
    </tr>

   <?php } ?>
    </tbody>
    </table>
<div style="page-break-after:always;"></div>
	<?php } // end if ($go == "default") ?>

	<?php if ($go == "cheat") { ?>
    <h4><?php echo $output_text_021; ?></h4>
     <script type="text/javascript" language="javascript">
	 $(document).ready(function() {
		$('#sortable<?php echo $style; ?>').dataTable( {
			"bPaginate" : false,
			"sDom": 'rt',
			"bStateSave" : false,
			"bLengthChange" : false,
			"aaSorting": [[0,'asc'],[1,'asc']],
			"bProcessing" : false,
			"aoColumns": [
				<?php if (strpos($styleSet,"BABDB") === false) { ?>{ "asSorting": [  ] },<?php } ?>
				{ "asSorting": [  ] },
				{ "asSorting": [  ] },
				{ "asSorting": [  ] }
				]
			} );
		} );
	</script>
    <table class="table table-striped table-bordered" id="sortable<?php echo $style; ?>">
    <thead>
    <tr>
		<?php if (strpos($styleSet,"BABDB") === false) { ?><th width="5%" nowrap><?php echo $label_subcategory; ?></th><?php } ?>
    	<th width="20%" nowrap><?php echo $label_entry; ?></th>
        <th width="20%" nowrap><?php echo $label_judging; ?></th>
        <th><?php echo $label_affixed; ?></th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($rows_entries as $row_entries) {
	$info = brewer_info($row_entries['brewBrewerID']);
	$brewer_info = explode("^",$info);
	?>
    <tr>
		<?php if (strpos($styleSet,"BABDB") === false) { ?><td><span class="hidden"><?php echo $row_entries['brewCategorySort'].$row_entries['brewSubCategory']; ?></span><?php echo $row_entries['brewSubCategory']; ?></td><?php } ?>
        <td><?php echo sprintf("%06s",$row_entries['id']); ?></td>
        <td><?php echo readable_judging_number($row_entries['brewCategory'],$row_entries['brewJudgingNumber']);  ?></td>
        <td><p class="box_small">&nbsp;</p></td>
    </tr>
    <?php } ?>
    </tbody>
    </table>
	<div style="page-break-after:always;"></div>  
    <?php } // end if ($go == "cheat") ?>
<?php 
  } // end if ($totalRows_entries > 0)
} // end foreach 
?>
