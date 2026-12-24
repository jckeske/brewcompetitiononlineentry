<?php

ob_start();
require('../paths.php');
require(CONFIG.'bootstrap.php');
include (LIB.'admin.lib.php');
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(0);

header('Content-Type: application/json');

/**
 * Import scores, places and Mini-BOS flags from a CSV file (Admin > Manage Scores).
 *
 * POST csv_file + uploadScope (single|all) [+ scoreTable]  imports a file.
 * GET  template=table&id=N | template=all [&numbers=judging]  downloads a
 *      ready-to-fill CSV listing the received entries at the table(s).
 *
 * Nothing is written unless every row passes validation: the score tables are
 * MyISAM on most installs, so a transaction could not undo a half-done import.
 * Only entries named in the file are changed; other scores are left alone.
 */

function csv_import_response($payload) {
    ob_end_clean();
    echo json_encode($payload);
    exit();
}

function normalize_csv_header($value) {
    $value = strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9]+/', '_', $value);
    return trim($value, '_');
}

function row_has_values($row) {
    foreach ($row as $value) {
        if (trim((string)$value) !== '') return TRUE;
    }
    return FALSE;
}

function row_value($row, $keys, &$found = FALSE) {
    foreach ($keys as $key) {
        if (array_key_exists($key, $row)) {
            $found = TRUE;
            return trim((string)$row[$key]);
        }
    }

    $found = FALSE;
    return '';
}

function parse_place_value($raw_place, $allow_hm = TRUE) {
    $place_clean = strtoupper(trim((string)$raw_place));

    if ($place_clean === '') return array('value' => NULL, 'ignored' => FALSE);
    if ($place_clean === '1' || $place_clean === '2' || $place_clean === '3') return array('value' => intval($place_clean), 'ignored' => FALSE);
    if ($place_clean === '4') {
        if ($allow_hm) return array('value' => 4, 'ignored' => FALSE);
        return array('value' => NULL, 'ignored' => TRUE, 'message' => 'Place 4 is not allowed for this competition and was ignored.');
    }

    if (in_array($place_clean, array('5', 'HM', 'HONMEN', 'HON_MEN', 'HON_MEN.', 'HONOURABLE_MENTION', 'HONORABLE_MENTION'), TRUE)) {
        if ($allow_hm) return array('value' => 5, 'ignored' => FALSE);
        return array('value' => NULL, 'ignored' => TRUE, 'message' => 'Place HM/5 is not allowed for this competition and was ignored.');
    }

    return array('value' => NULL, 'ignored' => TRUE, 'message' => 'Invalid place value "'.$raw_place.'" was ignored. Only places 1-5 (HM) are imported.');
}

function parse_minibos_value($raw_minibos) {
    $minibos_clean = strtoupper(trim((string)$raw_minibos));
    if ($minibos_clean === '' || $minibos_clean === '0' || $minibos_clean === 'N' || $minibos_clean === 'NO' || $minibos_clean === 'FALSE') return 0;
    if ($minibos_clean === '1' || $minibos_clean === 'Y' || $minibos_clean === 'YES' || $minibos_clean === 'TRUE') return 1;
    return NULL;
}

function normalize_style_pair($group, $num) {
    $group = strtoupper(trim((string)$group));
    $num = strtoupper(trim((string)$num));

    if (is_numeric($group)) $group = (string)intval($group);
    else {
        $group = ltrim($group, '0');
        if ($group === '') $group = '0';
    }

    return $group.'|'.$num;
}

// CSRF: require a same-origin Referer for this session-authenticated action.
$referrer_ok = (isset($_SERVER['HTTP_REFERER'])) && (parse_url($_SERVER['HTTP_REFERER'], PHP_URL_HOST) === $_SERVER['SERVER_NAME']);

if ((!isset($_SESSION['session_set_'.$prefix_session])) || (!isset($_SESSION['loginUsername'])) || ($_SESSION['userLevel'] > 1) || (!$referrer_ok)) {
    csv_import_response(array('status' => '9', 'message' => 'Session expired or insufficient privileges.'));
}

$db_conn = new MysqliDb($connection);
$brewing_db_table = $prefix.'brewing';
$styles_db_table = $prefix.'styles';
$scores_db_table = $prefix.'judging_scores';
$tables_db_table = $prefix.'judging_tables';

// ---- Tables, and the styles judged at each

$tables_by_id = array();
$tables_by_number = array();
$style_ids = array();

$db_conn->orderBy('tableNumber', 'ASC');
$rows_tables = $db_conn->get($tables_db_table, null, 'id, tableNumber, tableName, tableStyles');
if (!is_array($rows_tables)) $rows_tables = array();

foreach ($rows_tables as $key => $row_table) {
    $rows_tables[$key]['tableStyleArray'] = array();
    foreach (explode(',', (string)$row_table['tableStyles']) as $style_id) {
        $style_id = (int)trim((string)$style_id);
        if ($style_id > 0) {
            $rows_tables[$key]['tableStyleArray'][] = $style_id;
            $style_ids[$style_id] = TRUE;
        }
    }
}

$style_metadata = array();
if (!empty($style_ids)) {
    $db_conn->where('id', array_keys($style_ids), 'IN');
    $rows_styles = $db_conn->get($styles_db_table, null, 'id, brewStyleGroup, brewStyleNum, brewStyleType');
    if (is_array($rows_styles)) foreach ($rows_styles as $row_style) {
        $style_metadata[(int)$row_style['id']] = array(
            'pair' => normalize_style_pair($row_style['brewStyleGroup'], $row_style['brewStyleNum']),
            'type' => $row_style['brewStyleType']
        );
    }
}

foreach ($rows_tables as $row_table) {
    // style pair => style type, for every style judged at this table
    $row_table['tableStylePairs'] = array();
    foreach ($row_table['tableStyleArray'] as $style_id) {
        if (isset($style_metadata[$style_id])) $row_table['tableStylePairs'][$style_metadata[$style_id]['pair']] = $style_metadata[$style_id]['type'];
    }
    $tables_by_id[(int)$row_table['id']] = $row_table;
    $tables_by_number[(string)$row_table['tableNumber']] = $row_table;
}

// ---- Received entries, findable by entry number or judging number

$entries_by_id = array();
$entries_by_judging = array();

$db_conn->where('brewReceived', '1');
$db_conn->orderBy('brewCategorySort', 'ASC');
$db_conn->orderBy('brewSubCategory', 'ASC');
$db_conn->orderBy('id', 'ASC');
$rows_entries = $db_conn->get($brewing_db_table, null, 'id, brewBrewerID, brewCategorySort, brewSubCategory, brewJudgingNumber');
if (!is_array($rows_entries)) $rows_entries = array();

foreach ($rows_entries as $row_entry) {
    $row_entry['pair'] = normalize_style_pair($row_entry['brewCategorySort'], $row_entry['brewSubCategory']);
    $entries_by_id[(int)$row_entry['id']] = $row_entry;
    $judging_key = strtolower(trim((string)$row_entry['brewJudgingNumber']));
    if ($judging_key !== '') {
        $entries_by_judging[$judging_key] = $row_entry;
        // also findable without leading zeros (spreadsheets strip them)
        $judging_stripped = ltrim($judging_key, '0');
        if (($judging_stripped !== '') && (!isset($entries_by_judging[$judging_stripped]))) $entries_by_judging[$judging_stripped] = $row_entry;
    }
}

// ---- Template download

if (isset($_GET['template'])) {

    $template_judging = ((isset($_GET['numbers'])) && ($_GET['numbers'] === 'judging'));
    $template_tables = array();

    if ($_GET['template'] === 'table') {
        $template_id = (isset($_GET['id'])) ? (int)$_GET['id'] : 0;
        if (!isset($tables_by_id[$template_id])) csv_import_response(array('status' => 'error', 'message' => 'The selected table could not be found.'));
        $template_tables[] = $tables_by_id[$template_id];
        $template_name = 'scores_table_'.preg_replace('/[^A-Za-z0-9]+/', '', (string)$tables_by_id[$template_id]['tableNumber']).'.csv';
        $template_header = array(($template_judging ? 'judging_number' : 'entry_number'), 'score', 'place', 'mini_bos');
    }
    else {
        $template_tables = array_values($tables_by_id);
        $template_name = 'scores_all_tables.csv';
        $template_header = array('table', ($template_judging ? 'judging_number' : 'entry_number'), 'score', 'place', 'mini_bos');
    }

    ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.$template_name.'"');

    $template_out = fopen('php://output', 'w');
    fputcsv($template_out, $template_header);
    foreach ($template_tables as $template_table) {
        foreach ($rows_entries as $row_entry) {
            if (!isset($template_table['tableStylePairs'][normalize_style_pair($row_entry['brewCategorySort'], $row_entry['brewSubCategory'])])) continue;
            $template_row = array(($template_judging ? $row_entry['brewJudgingNumber'] : sprintf('%06d', $row_entry['id'])), '', '', '');
            if (count($template_header) == 5) array_unshift($template_row, $template_table['tableNumber']);
            fputcsv($template_out, $template_row);
        }
    }
    fclose($template_out);
    exit();

}

// ---- Read the uploaded file

if (!isset($_FILES['csv_file'])) {
    csv_import_response(array('status' => 'error', 'message' => 'No CSV file was uploaded.'));
}

$upload_scope = 'single';
if (isset($_POST['uploadScope']) && !empty($_POST['uploadScope'])) $upload_scope = $_POST['uploadScope'];

if (in_array($upload_scope, array('single', 'single-table', 'table'), TRUE)) $upload_scope = 'single';
elseif (in_array($upload_scope, array('all', 'all-tables', 'competition'), TRUE)) $upload_scope = 'all';
else csv_import_response(array('status' => 'error', 'message' => 'Invalid upload scope.'));

$scoreTable = NULL;
if ($upload_scope === 'single') {
    $scoreTable = (isset($_POST['scoreTable'])) ? intval($_POST['scoreTable']) : 0;
    if ($scoreTable <= 0) csv_import_response(array('status' => 'error', 'message' => 'A table ID is required for per-table uploads.'));
    if (!isset($tables_by_id[$scoreTable])) csv_import_response(array('status' => 'error', 'message' => 'The selected table could not be found.'));
}

$file = $_FILES['csv_file'];
if ($file['error'] !== UPLOAD_ERR_OK) csv_import_response(array('status' => 'error', 'message' => 'File upload error.'));
if ($file['size'] > 2097152) csv_import_response(array('status' => 'error', 'message' => 'The file is too large. The limit is 2 MB.'));

$ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
if (!in_array($ext, array('csv', 'txt'), TRUE)) {
    csv_import_response(array('status' => 'error', 'message' => 'Invalid file type. Please upload a .csv file.'));
}

$handle = fopen($file['tmp_name'], 'r');
if ($handle === FALSE) csv_import_response(array('status' => 'error', 'message' => 'Could not read uploaded file.'));

$raw_rows = array();
$first_line = TRUE;
while (($csv_row = fgetcsv($handle)) !== FALSE) {
    if ($csv_row === NULL) continue;
    // Spreadsheets often save a byte order mark at the start of the file
    if (($first_line) && (isset($csv_row[0]))) $csv_row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$csv_row[0]);
    $first_line = FALSE;
    $csv_row = array_map('trim', array_map('strval', $csv_row));
    if (!row_has_values($csv_row)) continue;
    $raw_rows[] = $csv_row;
}
fclose($handle);

if (empty($raw_rows)) csv_import_response(array('status' => 'error', 'message' => 'The uploaded file is empty.'));

$recognized_headers = array(
    'table', 'table_id', 'table_number', 'entry', 'entry_number', 'eid',
    'judging', 'judging_number', 'jid', 'score', 'score_entry',
    'place', 'score_place', 'mini_bos', 'minibos', 'score_minibos'
);

$header_keys = array_map('normalize_csv_header', $raw_rows[0]);
$has_header = (count(array_intersect($header_keys, $recognized_headers)) > 0);

$rows = array();
if ($has_header) {
    for ($index = 1; $index < count($raw_rows); $index++) {
        $assoc_row = array();
        foreach ($header_keys as $col_index => $header_name) {
            $assoc_row[$header_name] = isset($raw_rows[$index][$col_index]) ? $raw_rows[$index][$col_index] : '';
        }
        $rows[] = $assoc_row;
    }
} else {
    $positions = ($upload_scope === 'all') ? array('table', 'entry_number', 'score', 'place', 'mini_bos') : array('entry_number', 'score', 'place', 'mini_bos');
    foreach ($raw_rows as $raw_row) {
        $assoc_row = array();
        foreach ($positions as $col_index => $header_name) $assoc_row[$header_name] = isset($raw_row[$col_index]) ? $raw_row[$col_index] : '';
        $rows[] = $assoc_row;
    }
}

if (empty($rows)) csv_import_response(array('status' => 'error', 'message' => 'No data rows were found in the file.'));

// ---- Pass 1: check every row; nothing is written here

$errors = array();
$plan = array();
$seen_entries = array();
$blank_rows = 0;
$allow_hm = !NHC;

foreach ($rows as $row_num => $row) {

    $display_row_num = $row_num + (($has_header) ? 2 : 1);

    $table_value_found = FALSE;
    $entry_value_found = FALSE;
    $judging_value_found = FALSE;
    $score_found = FALSE;
    $place_found = FALSE;
    $minibos_found = FALSE;

    $raw_table = row_value($row, array('table_id', 'table_number', 'table'), $table_value_found);
    $raw_entry = row_value($row, array('entry_number', 'entry', 'eid'), $entry_value_found);
    $raw_judging = row_value($row, array('judging_number', 'judging', 'jid'), $judging_value_found);
    $raw_score = row_value($row, array('score', 'score_entry'), $score_found);
    $raw_place = row_value($row, array('place', 'score_place'), $place_found);
    $raw_minibos = row_value($row, array('mini_bos', 'minibos', 'score_minibos'), $minibos_found);

    // A row from the template that was left unfilled is not an error - it is just not imported
    if (($raw_score === '') && ($raw_place === '') && (($raw_minibos === '') || (parse_minibos_value($raw_minibos) === 0))) {
        $blank_rows++;
        continue;
    }

    if ($upload_scope === 'single') $target_table = $tables_by_id[$scoreTable];
    else {
        $target_table = NULL;
        if ($raw_table === '') {
            $errors[] = 'Row '.$display_row_num.': A table number is required.';
            continue;
        }
        // Table number first (what the admin sees), then the internal table ID
        if (isset($tables_by_number[(string)$raw_table])) $target_table = $tables_by_number[(string)$raw_table];
        elseif ((ctype_digit((string)$raw_table)) && (isset($tables_by_number[(string)intval($raw_table)]))) $target_table = $tables_by_number[(string)intval($raw_table)];
        elseif (($table_value_found) && (array_key_exists('table_id', $row)) && (isset($tables_by_id[(int)$raw_table]))) $target_table = $tables_by_id[(int)$raw_table];
        if (!$target_table) {
            $errors[] = 'Row '.$display_row_num.': Table "'.$raw_table.'" could not be found.';
            continue;
        }
    }

    $row_entry = NULL;
    if ($raw_entry !== '') {
        $identifier_value = $raw_entry;
        if ((ctype_digit($raw_entry)) && (isset($entries_by_id[(int)$raw_entry]))) $row_entry = $entries_by_id[(int)$raw_entry];
    }
    elseif ($raw_judging !== '') {
        $identifier_value = $raw_judging;
        $judging_key = strtolower($raw_judging);
        if (isset($entries_by_judging[$judging_key])) $row_entry = $entries_by_judging[$judging_key];
        elseif ((ltrim($judging_key, '0') !== '') && (isset($entries_by_judging[ltrim($judging_key, '0')]))) $row_entry = $entries_by_judging[ltrim($judging_key, '0')];
    }
    else {
        $errors[] = 'Row '.$display_row_num.': An entry number or judging number is required.';
        continue;
    }

    if (!$row_entry) {
        $errors[] = 'Row '.$display_row_num.': Entry "'.$identifier_value.'" was not found or has not been received.';
        continue;
    }

    $eid = (int)$row_entry['id'];

    if (isset($seen_entries[$eid])) {
        $errors[] = 'Row '.$display_row_num.': Entry "'.$identifier_value.'" is already on row '.$seen_entries[$eid].'.';
        continue;
    }
    $seen_entries[$eid] = $display_row_num;

    if (!isset($target_table['tableStylePairs'][$row_entry['pair']])) {
        $errors[] = 'Row '.$display_row_num.': Entry "'.$identifier_value.'" does not belong to table '.$target_table['tableNumber'].'.';
        continue;
    }

    $score_value = NULL;
    if ($raw_score !== '') {
        if (!is_numeric($raw_score)) {
            $errors[] = 'Row '.$display_row_num.': Score "'.$raw_score.'" is not a number.';
            continue;
        }
        $score_value = (float)$raw_score;
        if (($score_value < 0) || ($score_value > 50)) {
            $errors[] = 'Row '.$display_row_num.': Score must be between 0 and 50.';
            continue;
        }
        if ($score_value == 0) $score_value = NULL;
    }

    $place_result = parse_place_value($raw_place, $allow_hm);
    if (!empty($place_result['ignored'])) {
        $errors[] = 'Row '.$display_row_num.': '.str_replace(array(' and was ignored', ' was ignored'), '', $place_result['message']);
        continue;
    }
    $place_value = $place_result['value'];

    $minibos_value = 0;
    if ($minibos_found) {
        $minibos_value = parse_minibos_value($raw_minibos);
        if ($minibos_value === NULL) {
            $errors[] = 'Row '.$display_row_num.': Mini-BOS must be Y, N, 1, or 0.';
            continue;
        }
    }

    $plan[$eid] = array(
        'row' => $display_row_num,
        'table' => (int)$target_table['id'],
        'table_number' => $target_table['tableNumber'],
        'data' => array(
            'bid' => (int)$row_entry['brewBrewerID'],
            'scoreTable' => (int)$target_table['id'],
            'scoreType' => $target_table['tableStylePairs'][$row_entry['pair']]
        )
    );
    // Columns missing from the file leave what is already stored alone
    if ($minibos_found) $plan[$eid]['data']['scoreMiniBOS'] = $minibos_value;
    if ($score_found) $plan[$eid]['data']['scoreEntry'] = $score_value;
    if ($place_found) $plan[$eid]['data']['scorePlace'] = $place_value;

}

// ---- Existing scores, and the one-entry-per-place rule

$existing_by_eid = array();
$rows_existing = $db_conn->get($scores_db_table, null, 'id, eid, scoreTable, scorePlace');
if (is_array($rows_existing)) foreach ($rows_existing as $row_existing) {
    if (!isset($existing_by_eid[(int)$row_existing['eid']])) $existing_by_eid[(int)$row_existing['eid']] = $row_existing;
}

// When winners are chosen by table, places 1-4 go to one entry each at a table
// (honorable mentions may repeat) - the same rule the score entry screen applies.
if ((isset($_SESSION['prefsWinnerMethod'])) && ($_SESSION['prefsWinnerMethod'] == "0")) {

    $places_taken = array();

    foreach ($existing_by_eid as $existing_eid => $row_existing) {
        // An entry in the file with a place column takes its place from the file, not from what is stored
        if ((isset($plan[$existing_eid])) && (array_key_exists('scorePlace', $plan[$existing_eid]['data']))) continue;
        $existing_place = (int)$row_existing['scorePlace'];
        if (($existing_place >= 1) && ($existing_place <= 4)) $places_taken[(int)$row_existing['scoreTable']][$existing_place] = 'entry '.sprintf('%06d', $existing_eid).', already saved';
    }

    foreach ($plan as $plan_eid => $plan_row) {
        if (empty($plan_row['data']['scorePlace'])) continue;
        $plan_place = (int)$plan_row['data']['scorePlace'];
        if (($plan_place < 1) || ($plan_place > 4)) continue;
        if (isset($places_taken[$plan_row['table']][$plan_place])) {
            $errors[] = 'Row '.$plan_row['row'].': Place '.$plan_place.' at table '.$plan_row['table_number'].' is already given to '.$places_taken[$plan_row['table']][$plan_place].'.';
            continue;
        }
        $places_taken[$plan_row['table']][$plan_place] = 'row '.$plan_row['row'];
    }

}

if (!empty($errors)) {
    csv_import_response(array(
        'status' => 'error',
        'message' => 'Nothing was imported. Fix the rows listed and upload the file again.',
        'errors' => $errors
    ));
}

if (empty($plan)) csv_import_response(array('status' => 'error', 'message' => 'The file has no rows with a score, place or Mini-BOS value.'));

// ---- Pass 2: write

$imported = 0;
$updated = 0;
$failed = array();

foreach ($plan as $plan_eid => $plan_row) {

    if (isset($existing_by_eid[$plan_eid])) {
        $db_conn->where('id', $existing_by_eid[$plan_eid]['id']);
        if ($db_conn->update($scores_db_table, $plan_row['data'])) $updated++;
        else $failed[] = 'Row '.$plan_row['row'].': The database update failed for entry '.sprintf('%06d', $plan_eid).'.';
    }
    else {
        $plan_row['data']['eid'] = $plan_eid;
        if (!isset($plan_row['data']['scoreMiniBOS'])) $plan_row['data']['scoreMiniBOS'] = 0;
        if ($db_conn->insert($scores_db_table, $plan_row['data'])) $imported++;
        else $failed[] = 'Row '.$plan_row['row'].': The database insert failed for entry '.sprintf('%06d', $plan_eid).'.';
    }

}

csv_import_response(array(
    'status' => '1',
    'scope' => $upload_scope,
    'validated' => count($plan),
    'imported' => $imported,
    'updated' => $updated,
    'skipped' => $blank_rows + count($failed),
    'errors' => $failed
));
