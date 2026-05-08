<?php

ob_start();
require('../paths.php');
require(CONFIG.'bootstrap.php');
include (LIB.'admin.lib.php');
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(0);

header('Content-Type: application/json');

$csv_import_in_transaction = FALSE;

function csv_import_response($payload) {
    global $connection, $csv_import_in_transaction;

    if ($csv_import_in_transaction && isset($connection)) {
        mysqli_rollback($connection);
        $csv_import_in_transaction = FALSE;
    }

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

if ((!isset($_SESSION['session_set_'.$prefix_session])) || (!isset($_SESSION['loginUsername'])) || ($_SESSION['userLevel'] > 1)) {
    csv_import_response(array('status' => '9', 'message' => 'Session expired or insufficient privileges.'));
}

if (!isset($_FILES['csv_file'])) {
    csv_import_response(array('status' => 'error', 'message' => 'No CSV file was uploaded.'));
}

$upload_scope = 'single';
if (isset($_POST['uploadScope']) && !empty($_POST['uploadScope'])) $upload_scope = $_POST['uploadScope'];

$single_scope_values = array('single', 'single-table', 'table');
$all_scope_values = array('all', 'all-tables', 'competition');

if (in_array($upload_scope, $single_scope_values, TRUE)) $upload_scope = 'single';
elseif (in_array($upload_scope, $all_scope_values, TRUE)) $upload_scope = 'all';
else csv_import_response(array('status' => 'error', 'message' => 'Invalid upload scope.'));

$scoreTable = NULL;
if ($upload_scope === 'single') {
    if (!isset($_POST['scoreTable']) || empty($_POST['scoreTable'])) {
        csv_import_response(array('status' => 'error', 'message' => 'A table ID is required for per-table uploads.'));
    }

    $scoreTable = intval($_POST['scoreTable']);
    if ($scoreTable <= 0) csv_import_response(array('status' => 'error', 'message' => 'Invalid table ID.'));
}

$file = $_FILES['csv_file'];
if ($file['error'] !== UPLOAD_ERR_OK) csv_import_response(array('status' => 'error', 'message' => 'File upload error.'));

$ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
if (!in_array($ext, array('csv', 'txt'), TRUE)) {
    csv_import_response(array('status' => 'error', 'message' => 'Invalid file type. Please upload a .csv file.'));
}

$handle = fopen($file['tmp_name'], 'r');
if ($handle === FALSE) csv_import_response(array('status' => 'error', 'message' => 'Could not read uploaded file.'));

$raw_rows = array();
while (($csv_row = fgetcsv($handle)) !== FALSE) {
    if ($csv_row === NULL) continue;
    $csv_row = array_map('trim', $csv_row);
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
$has_header = FALSE;
foreach ($header_keys as $header_key) {
    if (in_array($header_key, $recognized_headers, TRUE)) {
        $has_header = TRUE;
        break;
    }
}

$rows = array();
if ($has_header) {
    $headers = $header_keys;
    for ($index = 1; $index < count($raw_rows); $index++) {
        $assoc_row = array();
        foreach ($headers as $col_index => $header_name) {
            $assoc_row[$header_name] = isset($raw_rows[$index][$col_index]) ? trim((string)$raw_rows[$index][$col_index]) : '';
        }
        if (row_has_values($assoc_row)) $rows[] = $assoc_row;
    }
} else {
    foreach ($raw_rows as $raw_row) {
        if ($upload_scope === 'all') {
            $rows[] = array(
                'table' => isset($raw_row[0]) ? trim((string)$raw_row[0]) : '',
                'entry_number' => isset($raw_row[1]) ? trim((string)$raw_row[1]) : '',
                'score' => isset($raw_row[2]) ? trim((string)$raw_row[2]) : '',
                'place' => isset($raw_row[3]) ? trim((string)$raw_row[3]) : '',
                'mini_bos' => isset($raw_row[4]) ? trim((string)$raw_row[4]) : ''
            );
        } else {
            $rows[] = array(
                'entry_number' => isset($raw_row[0]) ? trim((string)$raw_row[0]) : '',
                'score' => isset($raw_row[1]) ? trim((string)$raw_row[1]) : '',
                'place' => isset($raw_row[2]) ? trim((string)$raw_row[2]) : '',
                'mini_bos' => isset($raw_row[3]) ? trim((string)$raw_row[3]) : ''
            );
        }
    }
}

if (empty($rows)) csv_import_response(array('status' => 'error', 'message' => 'No data rows were found in the file.'));

$db_conn = new MysqliDb($connection);
$brewing_db_table = $prefix.'brewing';
$styles_db_table = $prefix.'styles';
$scores_db_table = $prefix.'judging_scores';
$tables_db_table = $prefix.'judging_tables';

$query_tables = sprintf('SELECT id, tableNumber, tableName, tableStyles FROM %s', $tables_db_table);
$tables_result = mysqli_query($connection, $query_tables) or die(mysqli_error($connection));
$tables_by_id = array();
$tables_by_number = array();
$tables_raw = array();
$all_table_style_ids = array();

while ($row_table = mysqli_fetch_assoc($tables_result)) {
    $table_styles_raw = explode(',', (string)$row_table['tableStyles']);
    $table_styles_clean = array();
    foreach ($table_styles_raw as $style_id) {
        $style_id = (int)trim((string)$style_id);
        if ($style_id > 0) $table_styles_clean[] = $style_id;
    }
    $all_table_style_ids = array_merge($all_table_style_ids, $table_styles_clean);
    $row_table['tableStyleArray'] = $table_styles_clean;
    $tables_raw[] = $row_table;
}

$all_table_style_ids = array_values(array_unique($all_table_style_ids));
$style_metadata = array();

if (!empty($all_table_style_ids)) {
    $style_ids_sql = implode(',', array_map('intval', $all_table_style_ids));
    $query_style_metadata = sprintf(
        "SELECT id, brewStyleGroup, brewStyleNum, brewStyleType FROM %s WHERE id IN (%s)",
        $styles_db_table,
        $style_ids_sql
    );
    $style_metadata_result = mysqli_query($connection, $query_style_metadata) or die(mysqli_error($connection));
    while ($row_style_metadata = mysqli_fetch_assoc($style_metadata_result)) {
        $style_id = (int)$row_style_metadata['id'];
        $style_metadata[$style_id] = array(
            'pair' => normalize_style_pair($row_style_metadata['brewStyleGroup'], $row_style_metadata['brewStyleNum']),
            'type' => $row_style_metadata['brewStyleType']
        );
    }
}

foreach ($tables_raw as $row_table) {
    $row_table['tableStylePairs'] = array();
    foreach ($row_table['tableStyleArray'] as $style_id) {
        if (isset($style_metadata[$style_id])) {
            $row_table['tableStylePairs'][$style_id] = $style_metadata[$style_id]['pair'];
        }
    }

    $tables_by_id[(int)$row_table['id']] = $row_table;
    $tables_by_number[(string)$row_table['tableNumber']] = $row_table;
}

if (($upload_scope === 'single') && (!isset($tables_by_id[$scoreTable]))) {
    csv_import_response(array('status' => 'error', 'message' => 'The selected table could not be found.'));
}

$imported = 0;
$updated = 0;
$skipped = 0;
$errors = array();
$validated = 0;
$existing_place_map = array();
$allow_hm = !NHC;

if (!mysqli_begin_transaction($connection)) {
    csv_import_response(array('status' => 'error', 'message' => 'Unable to start import transaction.'));
}

$csv_import_in_transaction = TRUE;

// Overwrite behavior: clear only the target scope before import.
if ($upload_scope === 'single') {
    $query_clear_scope = sprintf(
        "DELETE FROM %s WHERE scoreTable='%s'",
        $scores_db_table,
        mysqli_real_escape_string($connection, $scoreTable)
    );
} else {
    $tables_to_clear = array();

    foreach ($rows as $pre_row) {
        $table_value_found = FALSE;
        $raw_table = row_value($pre_row, array('table_id', 'table_number', 'table'), $table_value_found);
        if (!$table_value_found || $raw_table === '') continue;

        if (isset($tables_by_id[(int)$raw_table])) {
            $tables_to_clear[(int)$tables_by_id[(int)$raw_table]['id']] = TRUE;
        } elseif (isset($tables_by_number[(string)$raw_table])) {
            $tables_to_clear[(int)$tables_by_number[(string)$raw_table]['id']] = TRUE;
        }
    }

    if (!empty($tables_to_clear)) {
        $table_ids_sql = implode(',', array_map('intval', array_keys($tables_to_clear)));
        $query_clear_scope = sprintf(
            "DELETE FROM %s WHERE scoreTable IN (%s)",
            $scores_db_table,
            $table_ids_sql
        );
    } else {
        // Nothing matched a known table, so do not clear any existing scores.
        $query_clear_scope = NULL;
    }
}

$clear_scope_result = TRUE;
if (!empty($query_clear_scope)) {
    $clear_scope_result = mysqli_query($connection, $query_clear_scope);
}

if (!$clear_scope_result) {
    csv_import_response(array('status' => 'error', 'message' => 'Unable to clear existing scores before import.'));
}

foreach ($rows as $row_num => $row) {

    $display_row_num = $row_num + 1;
    if ($has_header) $display_row_num = $row_num + 2;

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

    $target_table = NULL;
    if ($upload_scope === 'single') {
        $target_table = $tables_by_id[$scoreTable];
    } else {
        if (!$table_value_found || $raw_table === '') {
            $skipped++;
            $errors[] = 'Row '.$display_row_num.': Table value is required for full uploads.';
            continue;
        }

        if (isset($tables_by_id[(int)$raw_table])) $target_table = $tables_by_id[(int)$raw_table];
        elseif (isset($tables_by_number[(string)$raw_table])) $target_table = $tables_by_number[(string)$raw_table];

        if (!$target_table) {
            $skipped++;
            $errors[] = 'Row '.$display_row_num.': Table "'.$raw_table.'" could not be found.';
            continue;
        }
    }

    $identifier_type = 'entry';
    $identifier_value = $raw_entry;

    if (($identifier_value === '') && $judging_value_found) {
        $identifier_type = 'judging';
        $identifier_value = $raw_judging;
    }

    if ($identifier_value === '') {
        $skipped++;
        $errors[] = 'Row '.$display_row_num.': Entry number or judging number is required.';
        continue;
    }

    $identifier_num = intval(ltrim($identifier_value, '0') ?: '0');
    if ($identifier_num <= 0) {
        $skipped++;
        $errors[] = 'Row '.$display_row_num.': Invalid identifier "'.$identifier_value.'".';
        continue;
    }

    if (($score_found && trim($raw_score) !== '') && !is_numeric($raw_score)) {
        $skipped++;
        $errors[] = 'Row '.$display_row_num.': Score must be numeric.';
        continue;
    }

    $score_value = NULL;
    if ($score_found && trim($raw_score) !== '') {
        $score_value = (float)$raw_score;
        if (($score_value < 0) || ($score_value > 50)) {
            $skipped++;
            $errors[] = 'Row '.$display_row_num.': Score must be between 0 and 50.';
            continue;
        }
        if ($score_value == 0) $score_value = NULL;
    }

    $place_result = parse_place_value($raw_place, $allow_hm);
    $place_value = $place_result['value'];
    if (!empty($place_result['ignored']) && !empty(trim((string)$raw_place))) {
        $errors[] = 'Row '.$display_row_num.': '.$place_result['message'];
    }

    $minibos_value = 0;
    if ($minibos_found) {
        $minibos_value = parse_minibos_value($raw_minibos);
        if ($minibos_value === NULL) {
            $skipped++;
            $errors[] = 'Row '.$display_row_num.': Mini-BOS must be Y, N, 1, or 0.';
            continue;
        }
    }

    if (
        (!$score_found || $score_value === NULL) &&
        (!$place_found || $place_value === NULL) &&
        (!$minibos_found || $minibos_value === 0)
    ) {
        $skipped++;
        $errors[] = 'Row '.$display_row_num.': No score, place, or Mini-BOS value was provided.';
        continue;
    }

    if ($identifier_type === 'entry') {
        $query_entry = sprintf(
            "SELECT id, brewBrewerID, brewCategorySort, brewSubCategory FROM %s WHERE id='%s' AND brewReceived='1' LIMIT 1",
            $brewing_db_table,
            mysqli_real_escape_string($connection, $identifier_num)
        );
    } else {
        $query_entry = sprintf(
            "SELECT id, brewBrewerID, brewCategorySort, brewSubCategory FROM %s WHERE brewJudgingNumber='%s' AND brewReceived='1' LIMIT 1",
            $brewing_db_table,
            mysqli_real_escape_string($connection, $identifier_num)
        );
    }

    $result_entry = mysqli_query($connection, $query_entry);
    if ((!$result_entry) || (mysqli_num_rows($result_entry) === 0)) {
        $skipped++;
        $errors[] = 'Row '.$display_row_num.': Entry "'.$identifier_value.'" was not found or has not been received.';
        continue;
    }

    $row_entry = mysqli_fetch_assoc($result_entry);
    $eid = (int)$row_entry['id'];
    $bid = (int)$row_entry['brewBrewerID'];
    $entry_style_pair = normalize_style_pair($row_entry['brewCategorySort'], $row_entry['brewSubCategory']);

    $matching_style_id = 0;
    foreach ($target_table['tableStylePairs'] as $style_id => $style_pair) {
        if ($entry_style_pair === $style_pair) {
            $matching_style_id = (int)$style_id;
            break;
        }
    }

    if ($matching_style_id === 0) {
        $skipped++;
        $errors[] = 'Row '.$display_row_num.': Entry '.sprintf('%06s', $eid).' does not belong to table '.$target_table['tableNumber'].'.';
        continue;
    }

    if (!isset($style_metadata[$matching_style_id])) {
        $skipped++;
        $errors[] = 'Row '.$display_row_num.': Could not determine the style type for entry '.sprintf('%06s', $eid).'.';
        continue;
    }

    $scoreType = $style_metadata[$matching_style_id]['type'];

    $query_existing = sprintf(
        "SELECT id, eid, scoreTable, scorePlace FROM %s WHERE eid='%s' LIMIT 1",
        $scores_db_table,
        mysqli_real_escape_string($connection, $eid)
    );
    $result_existing = mysqli_query($connection, $query_existing);
    $existing_row = NULL;
    if ($result_existing && mysqli_num_rows($result_existing) > 0) $existing_row = mysqli_fetch_assoc($result_existing);

    if ($place_value !== NULL) {
        $place_table_id = (int)$target_table['id'];

        if (!isset($existing_place_map[$place_table_id])) {
            $existing_place_map[$place_table_id] = array();
            $query_places = sprintf(
                "SELECT eid, scorePlace FROM %s WHERE scoreTable='%s' AND scorePlace IS NOT NULL AND scorePlace != ''",
                $scores_db_table,
                mysqli_real_escape_string($connection, $place_table_id)
            );
            $result_places = mysqli_query($connection, $query_places);
            if ($result_places) {
                while ($row_place = mysqli_fetch_assoc($result_places)) {
                    $existing_place_map[$place_table_id][$row_place['scorePlace']] = (int)$row_place['eid'];
                }
            }
        }

        if (
            isset($existing_place_map[$place_table_id][$place_value]) &&
            ($existing_place_map[$place_table_id][$place_value] !== $eid)
        ) {
            $skipped++;
            $errors[] = 'Row '.$display_row_num.': Place '.$place_value.' is already assigned for table '.$target_table['tableNumber'].'. Duplicate places are not allowed.';
            continue;
        }
    }

    $data = array(
        'bid' => $bid,
        'scoreTable' => (int)$target_table['id'],
        'scoreType' => $scoreType,
        'scoreMiniBOS' => $minibos_value
    );

    if ($score_found) $data['scoreEntry'] = $score_value;
    if ($place_found) $data['scorePlace'] = $place_value;

    if ($existing_row) {
        $db_conn->where('id', $existing_row['id']);
        if ($db_conn->update($scores_db_table, $data)) {
            $updated++;
        } else {
            $skipped++;
            $errors[] = 'Row '.$display_row_num.': Database update failed for entry '.sprintf('%06s', $eid).'.';
            continue;
        }
    } else {
        $data['eid'] = $eid;
        if ($db_conn->insert($scores_db_table, $data)) {
            $imported++;
        } else {
            $skipped++;
            $errors[] = 'Row '.$display_row_num.': Database insert failed for entry '.sprintf('%06s', $eid).'.';
            continue;
        }
    }

    if ($place_value !== NULL) {
        $existing_place_map[(int)$target_table['id']][$place_value] = $eid;
    }

    $validated++;
}

if (!mysqli_commit($connection)) {
    csv_import_response(array('status' => 'error', 'message' => 'Import commit failed. Existing scores were not changed.'));
}

$csv_import_in_transaction = FALSE;

csv_import_response(array(
    'status' => '1',
    'scope' => $upload_scope,
    'validated' => $validated,
    'imported' => $imported,
    'updated' => $updated,
    'skipped' => $skipped,
    'errors' => $errors
));
