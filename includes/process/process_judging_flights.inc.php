<?php
/*
 * Module:      process_judging_flights.inc.php
 * Description: This module does all the heavy lifting for adding/editing info in the "judging_flights" table
 */

$errors = FALSE;
$error_output = array();
$_SESSION['error_output'] = "";

if ((isset($_SERVER['HTTP_REFERER'])) && ((isset($_SESSION['loginUsername'])) && ($_SESSION['userLevel'] <= 1))) {

	 if ($action == "add") {
		
		foreach($_POST['id'] as $id) {

			// Set up vars
			$flightTable = sterilize($_POST['flightTable']);
			$flightNumber = sterilize($_POST['flightNumber'.$id]);
			$flightNumber = ltrim($flightNumber,"flight");
			$flightEntryID = sterilize($id);
			$flightRound = 1;

			/**
			 * GitHub issue #1751: a blank/missing id[] value here (cause not fully
			 * pinned down - a stray form row is the leading suspect) used to fall
			 * through to a real INSERT every time: the dedup check just below matches
			 * on `WHERE flightEntryID = ?`, and MysqliDb renders a null value as the
			 * literal `= NULL`, which never matches any row (not even other NULL rows)
			 * under standard SQL - so it always looked like "no existing row" and
			 * inserted a fresh flightEntryID-less row instead of ever finding/reusing
			 * one it had already created. Each of those phantom rows still counts
			 * toward flight_entry_count()'s "N entries in this flight" display, quietly
			 * inflating it with entries that don't exist. Skip rather than insert junk.
			 */
			if (empty($flightEntryID)) continue;

			$update_table = $prefix."judging_flights";
			$data = array(
				'flightTable' => blank_to_null($flightTable),
				'flightNumber' => blank_to_null($flightNumber),
				'flightEntryID' => blank_to_null($flightEntryID),
				'flightRound' => blank_to_null($flightRound),
			);

			// This table is being flighted for the first time (that's what makes this the
			// "add" action rather than "edit" - see table_choose() in admin.lib.php), but the
			// entry itself may already have a row from a previous table assignment (e.g. its
			// style/category was later moved here from a table that already had flights
			// defined). Update that row instead of blindly inserting a second one for the
			// same entry - see GitHub issue #1641.
			$db_conn->where('flightEntryID', $flightEntryID);
			$db_conn->orderBy('id', 'DESC');
			$row_existing_flight = $db_conn->getOne($prefix."judging_flights", "id");

			if ($row_existing_flight) {
				// Entry is moving here from another table/flight - drop its saved pull order position
				flight_entry_order_clear_if_moved('id', $row_existing_flight['id'], $flightTable, $flightNumber);
				$db_conn->where('id', $row_existing_flight['id']);
				$result = $db_conn->update ($update_table, $data);
			} else {
				$result = $db_conn->insert ($update_table, $data);
			}

			if (!$result) {
				$error_output[] = $db_conn->getLastError();
				$errors = TRUE;
			}

		} // end foreach

		if ($errors) $insertGoTo = $_POST['relocate']."&msg=3";
		$insertGoTo = prep_redirect_link($insertGoTo);
		$redirect_go_to = sprintf("Location: %s", $insertGoTo);
	
	} // end if ($action == "add")

	if ($action == "edit") {

		foreach($_POST['id'] as $id) {

			$flightTable = sterilize($_POST['flightTable']);
			$flightNumber = sterilize($_POST['flightNumber'.$id]);
			$flightNumber = ltrim($flightNumber,"flight");
			

			if ($id <= "999999") {

				$update_table = $prefix."judging_flights";
				$data = array(
					'flightTable' => blank_to_null($flightTable),
					'flightNumber' => blank_to_null($flightNumber)
				);
				// Only when the entry actually changes flights - drop its saved pull order position
				flight_entry_order_clear_if_moved('id', $id, $flightTable, $flightNumber);
				$db_conn->where ('id', $id);
				$result = $db_conn->update ($update_table, $data);
				if (!$result) {
					$error_output[] = $db_conn->getLastError();
					$errors = TRUE;
				}

			}
			
			if ($id > "999999") {

				$flightEntryID = sterilize($_POST['flightEntryID'.$id]);

				// See the matching guard in the "add" action above (GitHub issue #1751) -
				// a blank/missing flightEntryID here would insert the same kind of
				// entry-less phantom row via the insert() path further down.
				if (empty($flightEntryID)) continue;

				/**
				 * GitHub issue #1751: this branch never set flightRound, unlike the "add"
				 * action above - a brand-new row (no existing flightEntryID match, so it
				 * falls through to insert() below) silently defaulted to NULL. Every
				 * round-scoped lookup on the judge/steward assignment screen (table_round(),
				 * unassign(), already_assigned(), judge_alert(), etc.) does an exact
				 * WHERE ...Round = ? comparison, which never matches NULL in SQL - so a table
				 * with even one such row ends up with broken shading, "already assigned"
				 * state always showing unchecked, and both new assignments and role updates
				 * silently failing to save for that table. Inherit the round already in use
				 * for this table's flight (or the table generally) instead of leaving it unset.
				 */
				$db_conn->where('flightTable', $flightTable);
				$db_conn->where('flightNumber', $flightNumber);
				$db_conn->where('flightRound', NULL, 'IS NOT');
				$db_conn->orderBy('id', 'DESC');
				$row_existing_round = $db_conn->getOne($prefix."judging_flights", "flightRound");

				if (empty($row_existing_round)) {
					$db_conn->where('flightTable', $flightTable);
					$db_conn->where('flightRound', NULL, 'IS NOT');
					$db_conn->orderBy('id', 'DESC');
					$row_existing_round = $db_conn->getOne($prefix."judging_flights", "flightRound");
				}

				if (!empty($row_existing_round)) $flightRound = $row_existing_round['flightRound'];
				else {
					// No other flighted round to inherit from (this is the table's very
					// first flight row) - fall back to the same single-round default
					// process_judging_tables.inc.php already uses.
					$db_conn->where('id', $flightTable);
					$row_table_location = $db_conn->getOne($prefix."judging_tables", "tableLocation");
					$db_conn->where('id', $row_table_location['tableLocation']);
					$row_table_rounds = $db_conn->getOne($prefix."judging_locations", "judgingRounds");
					$flightRound = ($row_table_rounds['judgingRounds'] == 1) ? 1 : null;
				}

				$update_table = $prefix."judging_flights";
				$data = array(
					'flightTable' => blank_to_null($flightTable),
					'flightNumber' => blank_to_null($flightNumber),
					'flightEntryID' => blank_to_null($flightEntryID),
					'flightRound' => blank_to_null($flightRound)
				);

				// $id > 999999 means flight_entry_info() (admin/judging_flights.admin.php)
				// found no existing row for this entry when the page was rendered, but check
				// again here rather than trust that - it's possible for one to exist under a
				// different table by now (e.g. a concurrent edit). Same reasoning as the "add"
				// action above - see GitHub issue #1641.
				$db_conn->where('flightEntryID', $flightEntryID);
				$db_conn->orderBy('id', 'DESC');
				$row_existing_flight = $db_conn->getOne($prefix."judging_flights", "id");

				if ($row_existing_flight) {
					// Entry is moving here from another table/flight - drop its saved pull order position
					flight_entry_order_clear_if_moved('id', $row_existing_flight['id'], $flightTable, $flightNumber);
					$db_conn->where('id', $row_existing_flight['id']);
					$result = $db_conn->update ($update_table, $data);
				} else {
					$result = $db_conn->insert ($update_table, $data);
				}

				if (!$result) {
					$error_output[] = $db_conn->getLastError();
					$errors = TRUE;
				}

			}

		} // end foreach

		if ($errors) $updateGoTo = $_POST['relocate']."&msg=3";
		$updateGoTo = prep_redirect_link($updateGoTo);
		$redirect_go_to = sprintf("Location: %s", $updateGoTo);

	} // end if ($action == "edit")

	if ($action == "assign") {
		
		foreach (array_unique($_POST['id']) as $a) {

			// Check to see if round has changed for the table/flight.
			if ($_POST['flightRound'.$a] != $_POST['flightRoundPrevious'.$a]) {

				// If so, delete all judging/steward assignments for the "old" round
				$db_conn->where("assignTable", $_POST['flightTable'.$a]);
				$db_conn->where("assignFlight", $_POST['flightNumber'.$a]);
				$db_conn->where("assignRound", $_POST['flightRoundPrevious'.$a]);
				$db_conn->orderBy("id", "ASC");
				$rows_assignments = $db_conn->get($judging_assignments_db_table, null, "id");
				$totalRows_assignments = $db_conn->count;

				if ($totalRows_assignments > 0) {

					foreach ($rows_assignments as $row_assignments) {

						$update_table = $prefix."judging_assignments";
						$db_conn->where ('id', $row_assignments['id']);
						$result = $db_conn->delete($update_table);
						if (!$result) {
							$error_output[] = $db_conn->getLastError();
							$errors = TRUE;
						}

					}

				} // end if ($totalRows_assignments > 0)

				// Change the rounds for all affected table/flight assignments.
				$db_conn->where("flightTable", $_POST['flightTable'.$a]);
				$db_conn->where("flightNumber", $_POST['flightNumber'.$a]);
				$db_conn->orderBy("id", "ASC");
				$rows_flights = $db_conn->get($judging_flights_db_table, null, "id");

				foreach ($rows_flights as $row_flights) {

					// Update with single WHERE
					$update_table = $prefix."judging_flights";
					$data = array('flightRound' => sterilize($_POST['flightRound'.$a]));
					$db_conn->where ('id', $row_flights['id']);
					$result = $db_conn->update ($update_table, $data);
					if (!$result) {
						$error_output[] = $db_conn->getLastError();
						$errors = TRUE;
					}

				}
			
			} // end if ($_POST['flightRound'.$a] != $_POST['flightRoundPrevious'.$a])

		} // end foreach

		if ($errors) $updateGoTo = $_POST['relocate']."&msg=3";
		$updateGoTo = prep_redirect_link($updateGoTo);
		$redirect_go_to = sprintf("Location: %s", $updateGoTo);

	}

	/**
	 * Manual pull order: save (or reset) the order in which the entries of one
	 * flight are pulled. Posted from the reorder view in judging_flights.admin.php.
	 *
	 * The flight's membership is always read from the database, never trusted from
	 * the form: posted ids that don't belong to the flight are ignored, and any
	 * member the form didn't send (e.g. an entry flighted in another tab while this
	 * screen was open) is appended after the posted ones in its current order. That
	 * keeps the save from ever failing just because the screen was slightly stale,
	 * and every member always ends up with a unique position 1..N.
	 *
	 * Queued judging doesn't divide a table into flights, so there the order is the
	 * table's queue: it covers every entry at the table, whatever flight number its
	 * row happens to carry (rows left over from before a switch to queued judging
	 * can still say flight 2 or 3).
	 */
	if ($action == "reorder") {

		$reorder_whole_table = ((isset($_SESSION['jPrefsQueued'])) && ($_SESSION['jPrefsQueued'] == "Y"));

		$flightTable = (isset($_POST['flightTable'])) ? (int) sterilize($_POST['flightTable']) : 0;
		$flightNumber = (isset($_POST['flightNumber'])) ? (int) sterilize($_POST['flightNumber']) : 0;
		if ($reorder_whole_table) $flightNumber = 1;
		$update_table = $prefix."judging_flights";

		// Which rows this save covers
		$scope_sql = "flightTable = ?";
		$scope_params = array($flightTable);
		if (!$reorder_whole_table) {
			$scope_sql .= " AND flightNumber = ?";
			$scope_params[] = $flightNumber;
		}

		if (($flightTable < 1) || ($flightNumber < 1) || (!flight_entry_order_ready())) $errors = TRUE;

		elseif (isset($_POST['reset_order'])) {

			// Back to the default (style, then judging/entry number) order
			try {
				$db_conn->rawQuery(sprintf("UPDATE `%s` SET flightEntryOrder = NULL WHERE %s", $update_table, $scope_sql), $scope_params);
				if ($db_conn->getLastErrno() !== 0) $errors = TRUE;
			} catch (Exception $e) {
				$errors = TRUE;
			}

			if ($errors) $error_output[] = $db_conn->getLastError();

		}

		else {

			// Current members of the flight, in their current effective order
			$query_members = sprintf("SELECT flightEntryID FROM `%s` WHERE %s AND flightEntryID IS NOT NULL ORDER BY flightEntryOrder IS NULL ASC, flightEntryOrder ASC, id ASC", $update_table, $scope_sql);
			$rows_members = $db_conn->rawQuery($query_members, $scope_params);

			$member_ids = array();
			if ($rows_members) {
				foreach ($rows_members as $row_members) $member_ids[(int) $row_members['flightEntryID']] = TRUE;
			}

			// Posted order ("12,3,7"), reduced to this flight's members, first occurrence wins
			$ordered_ids = array();
			$posted_ids = (isset($_POST['entry_order'])) ? explode(",", (string) $_POST['entry_order']) : array();
			foreach ($posted_ids as $posted_id) {
				$posted_id = (int) trim($posted_id);
				if ((isset($member_ids[$posted_id])) && (!isset($ordered_ids[$posted_id]))) $ordered_ids[$posted_id] = TRUE;
			}

			// Nothing usable was posted (script didn't run, or the flight is empty) -
			// report it rather than silently freezing whatever order is on file.
			if (empty($ordered_ids)) $errors = TRUE;

			else {

				// Members the form didn't know about go after the posted ones
				foreach ($member_ids as $member_id => $member_flag) {
					if (!isset($ordered_ids[$member_id])) $ordered_ids[$member_id] = TRUE;
				}

				// One statement for the whole flight, so a failure can't leave it half-renumbered
				$case_sql = "";
				$case_params = array();
				$in_params = array();
				$position = 0;

				foreach ($ordered_ids as $ordered_id => $ordered_flag) {
					$position++;
					$case_sql .= " WHEN ? THEN ?";
					$case_params[] = $ordered_id;
					$case_params[] = $position;
					$in_params[] = $ordered_id;
				}

				$query_reorder = sprintf("UPDATE `%s` SET flightEntryOrder = CASE flightEntryID%s ELSE flightEntryOrder END WHERE %s AND flightEntryID IN (%s)", $update_table, $case_sql, $scope_sql, implode(",", array_fill(0, count($in_params), "?")));

				try {
					$db_conn->rawQuery($query_reorder, array_merge($case_params, $scope_params, $in_params));
					if ($db_conn->getLastErrno() !== 0) $errors = TRUE;
				} catch (Exception $e) {
					$errors = TRUE;
				}

				if ($errors) $error_output[] = $db_conn->getLastError();

			}

		}

		// Back to the reorder view for this flight (or the flights list if the post was unusable)
		if (($flightTable > 0) && ($flightNumber > 0)) $updateGoTo = $base_url."index.php?section=admin&go=judging_flights&filter=define&action=edit&id=".$flightTable."&flight=".$flightNumber;
		else $updateGoTo = $base_url."index.php?section=admin&go=judging_flights";
		$updateGoTo .= ($errors) ? "&msg=3" : "&msg=2";
		$updateGoTo = prep_redirect_link($updateGoTo);
		$redirect_go_to = sprintf("Location: %s", $updateGoTo);

	}
	
} else {

	$redirect = $base_url."index.php?msg=98";
	$redirect = prep_redirect_link($redirect);
	$redirect_go_to = sprintf("Location: %s", $redirect);
	
}

?>