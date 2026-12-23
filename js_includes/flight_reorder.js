/**
 * Pull Order view (Admin > Define/Edit Flights > Pull Order).
 *
 * Lets an admin put the entries of one flight in the order they should be
 * pulled. Rows can be dragged (mouse) or moved with their arrow buttons
 * (keyboard and touch). On save, the entry ids are posted in their on-screen
 * order as a comma-separated list; process_judging_flights.inc.php ("reorder")
 * does the validation and numbering.
 *
 * No dependencies.
 */
(function () {

	var table = document.getElementById("flight-reorder-table");
	var form = document.getElementById("flight-reorder-form");
	var input = document.getElementById("flight-reorder-input");
	if (!table || !form || !input || !table.tBodies.length) return;

	var tbody = table.tBodies[0];
	var unsaved = document.getElementById("flight-reorder-unsaved");
	var dragged = null;
	var dirty = false;
	var submitting = false;

	function rows() {
		return Array.prototype.slice.call(tbody.rows);
	}

	function currentOrder() {
		return rows().map(function (row) {
			return row.getAttribute("data-entry-id");
		}).filter(Boolean).join(",");
	}

	var initialOrder = currentOrder();

	// Renumber the Pull Order column, disable arrows that can't do anything,
	// and show or hide the "unsaved changes" note.
	function refresh() {

		var all = rows();

		all.forEach(function (row, index) {

			var cell = row.querySelector(".flight-reorder-position");
			if (cell) cell.innerHTML = "<strong>" + (index + 1) + "</strong>";

			var first = (index === 0);
			var last = (index === all.length - 1);

			Array.prototype.forEach.call(row.querySelectorAll("[data-move]"), function (button) {
				var move = button.getAttribute("data-move");
				button.disabled = ((move === "up" || move === "top") && first) || ((move === "down" || move === "bottom") && last);
			});

		});

		dirty = (currentOrder() !== initialOrder);
		if (unsaved) unsaved.style.display = dirty ? "" : "none";

	}

	function flash(row) {
		row.classList.add("flight-reorder-moved");
		window.setTimeout(function () {
			row.classList.remove("flight-reorder-moved");
		}, 800);
	}

	// Arrow buttons
	tbody.addEventListener("click", function (event) {

		var button = event.target.closest ? event.target.closest("[data-move]") : null;
		if (!button || button.disabled) return;

		var row = button.closest("tr");
		if (!row || row.parentNode !== tbody) return;

		var move = button.getAttribute("data-move");

		if (move === "up" && row.previousElementSibling) tbody.insertBefore(row, row.previousElementSibling);
		else if (move === "down" && row.nextElementSibling) tbody.insertBefore(row.nextElementSibling, row);
		else if (move === "top") tbody.insertBefore(row, tbody.firstElementChild);
		else if (move === "bottom") tbody.appendChild(row);

		refresh();
		flash(row);

		// Keep keyboard focus on the same control so it can be pressed repeatedly;
		// if that control just became disabled (row reached an end), use its opposite.
		if (button.disabled) {
			var opposite = { up: "down", top: "down", down: "up", bottom: "up" }[move];
			var fallback = row.querySelector('[data-move="' + opposite + '"]');
			if (fallback) fallback.focus();
		}
		else button.focus();

	});

	// Drag and drop
	rows().forEach(function (row) {

		row.addEventListener("dragstart", function (event) {
			dragged = row;
			row.classList.add("flight-reorder-dragging");
			event.dataTransfer.effectAllowed = "move";
			// Firefox won't start a drag without data being set
			try { event.dataTransfer.setData("text/plain", row.getAttribute("data-entry-id")); } catch (e) {}
		});

		row.addEventListener("dragend", function () {
			row.classList.remove("flight-reorder-dragging");
			dragged = null;
			refresh();
		});

	});

	tbody.addEventListener("dragover", function (event) {

		if (!dragged) return;
		event.preventDefault();

		var target = event.target.closest ? event.target.closest("tr") : null;
		if (!target || target.parentNode !== tbody || target === dragged) return;

		var box = target.getBoundingClientRect();
		var after = (event.clientY - box.top) > (box.height / 2);
		tbody.insertBefore(dragged, after ? target.nextSibling : target);

	});

	tbody.addEventListener("drop", function (event) {
		if (dragged) event.preventDefault();
	});

	// Which submit button was used (Save vs. Reset) - event.submitter isn't universal
	var clickedSubmit = null;
	Array.prototype.forEach.call(form.querySelectorAll('[type="submit"]'), function (button) {
		button.addEventListener("click", function () {
			clickedSubmit = button;
		});
	});

	form.addEventListener("submit", function (event) {

		var submitter = event.submitter || clickedSubmit;
		var confirmText = submitter ? submitter.getAttribute("data-confirm") : null;

		if (confirmText && !window.confirm(confirmText)) {
			event.preventDefault();
			clickedSubmit = null;
			return;
		}

		input.value = currentOrder();
		submitting = true;

	});

	// Warn before leaving with an unsaved order
	window.addEventListener("beforeunload", function (event) {
		if (dirty && !submitting) {
			event.preventDefault();
			event.returnValue = "";
		}
	});

	refresh();

})();
