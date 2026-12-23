/**
 * Pull Order view (Admin > Define/Edit Flights > Pull Order).
 *
 * Lets an admin put the entries of one flight (or one queued table) in the
 * order they should be pulled. Rows can be dragged (mouse) or moved with their
 * arrow buttons (keyboard and touch).
 *
 * There are two levels, chosen with the "Move" switch above the list:
 *   - Whole Styles (default): every entry of the row's style moves as one
 *     block, stepping over the neighbouring style's block.
 *   - Single Entries: only that row moves, e.g. to order entries within a style.
 *
 * On save, the entry ids are posted in their on-screen order as a
 * comma-separated list; process_judging_flights.inc.php ("reorder") does the
 * validation and numbering.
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
	var modeSwitch = document.getElementById("flight-reorder-mode");
	var mode = "style";
	var draggedUnit = null;
	var dirty = false;
	var submitting = false;

	var titles = {
		style: { top: "Move style to first", up: "Move style up", down: "Move style down", bottom: "Move style to last" },
		entry: { top: "Move to first", up: "Move up", down: "Move down", bottom: "Move to last" }
	};

	function rows() {
		return Array.prototype.slice.call(tbody.rows);
	}

	function styleOf(row) {
		return row.getAttribute("data-style-key") || ("entry-" + row.getAttribute("data-entry-id"));
	}

	function currentOrder() {
		return rows().map(function (row) {
			return row.getAttribute("data-entry-id");
		}).filter(Boolean).join(",");
	}

	var initialOrder = currentOrder();

	// The rows a move applies to: the one row, or every row of its style.
	function unitFor(row) {
		if (mode === "entry") return [row];
		var key = styleOf(row);
		return rows().filter(function (other) {
			return styleOf(other) === key;
		});
	}

	// The neighbouring rows a move steps over: the one row, or the unbroken
	// run of same-style rows around it.
	function runAround(row) {
		var run = [row];
		if (mode === "entry") return run;
		var key = styleOf(row);
		var other = row.previousElementSibling;
		while (other && styleOf(other) === key) { run.unshift(other); other = other.previousElementSibling; }
		other = row.nextElementSibling;
		while (other && styleOf(other) === key) { run.push(other); other = other.nextElementSibling; }
		return run;
	}

	// Bring a style's entries together around the given row (they can be apart
	// after single-entry moves), keeping their relative order.
	function gather(row) {
		var unit = unitFor(row);
		var at = unit.indexOf(row);
		var i;
		for (i = 0; i < at; i++) tbody.insertBefore(unit[i], row);
		for (i = at + 1; i < unit.length; i++) tbody.insertBefore(unit[i], unit[i - 1].nextSibling);
		return unit;
	}

	// reference must not be one of the unit's own rows; null appends.
	function placeBefore(unit, reference) {
		unit.forEach(function (row) {
			tbody.insertBefore(row, reference);
		});
	}

	// Renumber the Pull Order column, mark where each style block starts,
	// disable arrows that can't do anything, and show or hide the "unsaved
	// changes" note.
	function refresh() {

		var all = rows();
		var spans = {};

		all.forEach(function (row, index) {
			var key = styleOf(row);
			if (!spans[key]) spans[key] = { first: index, last: index, count: 0 };
			spans[key].last = index;
			spans[key].count++;
		});

		var block = 0;

		all.forEach(function (row, index) {

			var cell = row.querySelector(".flight-reorder-position");
			if (cell) cell.innerHTML = "<strong>" + (index + 1) + "</strong>";

			var starts = (index > 0) && (styleOf(all[index - 1]) !== styleOf(row));
			if (starts) block++;
			row.classList.toggle("flight-reorder-style-start", starts);
			row.classList.toggle("flight-reorder-style-alt", (block % 2) === 1);

			// When moving whole styles, one set of controls per block is enough:
			// keep them on the block's first row only.
			row.classList.toggle("flight-reorder-follower", (mode === "style") && (index > 0) && !starts);

			var first = (index === 0);
			var last = (index === all.length - 1);

			if (mode === "style") {
				var span = spans[styleOf(row)];
				var together = ((span.last - span.first + 1) === span.count);
				first = together && (span.first === 0);
				last = together && (span.last === all.length - 1);
			}

			Array.prototype.forEach.call(row.querySelectorAll("[data-move]"), function (button) {
				var move = button.getAttribute("data-move");
				button.disabled = ((move === "up" || move === "top") && first) || ((move === "down" || move === "bottom") && last);
				button.title = titles[mode][move];
				button.setAttribute("aria-label", titles[mode][move]);
			});

		});

		dirty = (currentOrder() !== initialOrder);
		if (unsaved) unsaved.style.display = dirty ? "" : "none";

	}

	function flash(unit) {
		unit.forEach(function (row) {
			row.classList.add("flight-reorder-moved");
		});
		window.setTimeout(function () {
			unit.forEach(function (row) {
				row.classList.remove("flight-reorder-moved");
			});
		}, 800);
	}

	// Whole Styles / Single Entries switch
	function setMode(next) {
		mode = (next === "entry") ? "entry" : "style";
		if (modeSwitch) {
			Array.prototype.forEach.call(modeSwitch.querySelectorAll("[data-reorder-mode]"), function (button) {
				var on = (button.getAttribute("data-reorder-mode") === mode);
				button.classList.toggle("btn-primary", on);
				button.classList.toggle("btn-default", !on);
				button.setAttribute("aria-pressed", on ? "true" : "false");
			});
		}
		refresh();
	}

	if (modeSwitch) {
		modeSwitch.addEventListener("click", function (event) {
			var button = event.target.closest ? event.target.closest("[data-reorder-mode]") : null;
			if (button) setMode(button.getAttribute("data-reorder-mode"));
		});
	}

	// Arrow buttons
	tbody.addEventListener("click", function (event) {

		var button = event.target.closest ? event.target.closest("[data-move]") : null;
		if (!button || button.disabled) return;

		var row = button.closest("tr");
		if (!row || row.parentNode !== tbody) return;

		var move = button.getAttribute("data-move");
		var unit = gather(row);
		var first = unit[0];
		var last = unit[unit.length - 1];
		var run;

		if (move === "up" && first.previousElementSibling) {
			run = runAround(first.previousElementSibling);
			placeBefore(unit, run[0]);
		}
		else if (move === "down" && last.nextElementSibling) {
			run = runAround(last.nextElementSibling);
			placeBefore(unit, run[run.length - 1].nextElementSibling);
		}
		else if (move === "top" && tbody.firstElementChild !== first) placeBefore(unit, tbody.firstElementChild);
		else if (move === "bottom" && tbody.lastElementChild !== last) placeBefore(unit, null);

		refresh();
		flash(unit);

		// Keep keyboard focus on the same control so it can be pressed repeatedly.
		// The block's controls live on its first row, which may not be the row
		// that was clicked; if the control just became disabled (reached an
		// end), use its opposite.
		var holder = unit[0];
		var again = holder.querySelector('[data-move="' + move + '"]');
		if (!again || again.disabled) {
			var opposite = { up: "down", top: "down", down: "up", bottom: "up" }[move];
			again = holder.querySelector('[data-move="' + opposite + '"]');
		}
		if (again) again.focus();

	});

	// Drag and drop
	rows().forEach(function (row) {

		row.addEventListener("dragstart", function (event) {
			draggedUnit = [row];
			event.dataTransfer.effectAllowed = "move";
			// Firefox won't start a drag without data being set
			try { event.dataTransfer.setData("text/plain", row.getAttribute("data-entry-id")); } catch (e) {}
			// Rearranging rows inside dragstart can cancel the drag, so pull
			// the rest of the style alongside just after it has begun.
			window.setTimeout(function () {
				if (!draggedUnit) return;
				draggedUnit = gather(row);
				draggedUnit.forEach(function (member) {
					member.classList.add("flight-reorder-dragging");
				});
				refresh();
			}, 0);
		});

		row.addEventListener("dragend", function () {
			rows().forEach(function (member) {
				member.classList.remove("flight-reorder-dragging");
			});
			draggedUnit = null;
			refresh();
		});

	});

	tbody.addEventListener("dragover", function (event) {

		if (!draggedUnit) return;
		event.preventDefault();

		var target = event.target.closest ? event.target.closest("tr") : null;
		if (!target || target.parentNode !== tbody || draggedUnit.indexOf(target) !== -1) return;

		// Swap with the block under the pointer once the pointer is past its
		// middle; the half-way rule stops the two from flipping back and forth.
		var run = runAround(target);
		var top = run[0].getBoundingClientRect().top;
		var bottom = run[run.length - 1].getBoundingClientRect().bottom;
		var pastMiddle = event.clientY > ((top + bottom) / 2);
		var unitIsAbove = !!(draggedUnit[0].compareDocumentPosition(target) & Node.DOCUMENT_POSITION_FOLLOWING);

		if (unitIsAbove && pastMiddle) placeBefore(draggedUnit, run[run.length - 1].nextElementSibling);
		else if (!unitIsAbove && !pastMiddle) placeBefore(draggedUnit, run[0]);
		else return;

		refresh();

	});

	tbody.addEventListener("drop", function (event) {
		if (draggedUnit) event.preventDefault();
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

	setMode(mode);

})();
