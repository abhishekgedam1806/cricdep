let regularRunsCount = (x, shotInfo) => {
	let runTaken = parseInt(x);
	let match = JSON.parse(localStorage.getItem("match"));
	if (!match) return;
	let track = match.batting == match.teams[0] ? 0 : 1;
	runningInnings = match.runningInnings;

	let batsmanId = (match.teamLineUp[track] || []).findIndex(
		(playerObj) => playerObj && playerObj.name === match.onStrikeBatsman
	);
	let bowlerId = (match.teamLineUp[1 - track] || []).findIndex(
		(playerObj) => playerObj && playerObj.name === match.onStrikeBowler
	);

	if (batsmanId === -1) {
		if (typeof window.openPremiumBatsmanSheet === 'function') window.openPremiumBatsmanSheet();
		else if (typeof window.newBatsman === 'function') window.newBatsman();
		else loadScore();
		return;
	}
	if (bowlerId === -1) {
		if (match.pendingOverSummary && typeof window.showOverCompleteModal === 'function') {
			window.showOverCompleteModal(match, track, match.pendingOverSummary.overRuns, match.pendingOverSummary.balls);
		} else if (typeof window.openPremiumBowlerSheet === 'function') {
			window.openPremiumBowlerSheet();
		} else if (typeof window.newBowler === 'function') {
			window.newBowler();
		} else loadScore();
		return;
	}

	// Interactive Wagon Wheel popup check based on pre-match settings
	if (shotInfo === undefined && typeof window.openWagonWheelPopup === 'function') {
		let ww = match.wagonWheel || { dotBall: false, singles: false, boundary: true };
		let shouldAsk = (runTaken === 0 && ww.dotBall)
			|| (runTaken >= 1 && runTaken <= 3 && ww.singles)
			|| ((runTaken === 4 || runTaken === 6) && ww.boundary);
		if (shouldAsk) {
			let existingShots = match.teamLineUp[track][batsmanId].shots || [];
			window.openWagonWheelPopup(runTaken, match.onStrikeBatsman, existingShots, function (res) {
				regularRunsCount(x, res || { skipped: true });
			});
			return;
		}
	}

	// Save undo snapshot before changing state
	if (typeof window.pushUndoState === 'function') window.pushUndoState();

	// Consume Free Hit on this legal delivery
	match.isFreeHit = false;

	// batting team scoreboard
	match.teamScoreboard[track].runsFromBat += runTaken;
	match.teamScoreboard[track].totalRunScored += runTaken;
	match.teamScoreboard[track].ballsPlayed++;
	match.teamScoreboard[track].curOver.push(x);

	// batsman profile
	match.teamLineUp[track][batsmanId].runScored += runTaken;
	match.teamLineUp[track][batsmanId].ballFaced++;

	// bowler profile
	match.teamLineUp[1 - track][bowlerId].ballBowled++;
	match.teamLineUp[1 - track][bowlerId].runGiven += runTaken;

	if (runTaken == 0) {
		match.teamLineUp[track][batsmanId].ballDotted++;
		match.teamLineUp[1 - track][bowlerId].dotGiven++;
	} else if (runTaken == 4) {
		match.teamLineUp[track][batsmanId].fourHitted++;
		match.teamLineUp[1 - track][bowlerId].fourConsidered++;
	} else if (runTaken == 6) {
		match.teamLineUp[track][batsmanId].sixHitted++;
		match.teamLineUp[1 - track][bowlerId].sixConsidered++;
	}

	// change strike
	if (runTaken % 2 == 1) {
		[match.onStrikeBatsman, match.nonStrikeBatsman] = [
			match.nonStrikeBatsman,
			match.onStrikeBatsman,
		];
	}

	let type = "runs";
	if (runTaken == 4) type = "four";
	else if (runTaken == 6) type = "six";

	// Record real shot direction on batsman if chosen from Wagon Wheel popup
	if (shotInfo && !shotInfo.skipped && shotInfo.angleDeg !== undefined) {
		if (!Array.isArray(match.teamLineUp[track][batsmanId].shots)) {
			match.teamLineUp[track][batsmanId].shots = [];
		}
		match.teamLineUp[track][batsmanId].shots.push({
			angle: shotInfo.angleDeg,
			sector: shotInfo.sectorIdx,
			zone: shotInfo.zoneName,
			runs: runTaken,
			type: type
		});
		window._pendingShotTelemetry = shotInfo;
	} else {
		window._pendingShotTelemetry = null;
	}

	localStorage.setItem("match", JSON.stringify(match));
	logBallCommentaryAndTelemetry(type, runTaken, 0, false, null);
	loadScore();
	overCompletionCheck();
};

let legByeCount = () => {
	// Save undo snapshot before changing state
	if (typeof window.pushUndoState === 'function') window.pushUndoState();

	let runTaken;
	for (const rb of document.querySelectorAll('input[name="lb_rb"]')) {
		if (rb.checked) {
			runTaken = parseInt(rb.value);
			break;
		}
	}

	let match = JSON.parse(localStorage.getItem("match"));
	let track = match.batting == match.teams[0] ? 0 : 1;
	runningInnings = match.runningInnings;

	let batsmanId = (match.teamLineUp[track] || []).findIndex(
		(playerObj) => playerObj && playerObj.name === match.onStrikeBatsman
	);
	let bowlerId = (match.teamLineUp[1 - track] || []).findIndex(
		(playerObj) => playerObj && playerObj.name === match.onStrikeBowler
	);

	if (batsmanId === -1) {
		if (typeof window.openPremiumBatsmanSheet === 'function') window.openPremiumBatsmanSheet();
		else if (typeof window.newBatsman === 'function') window.newBatsman();
		else loadScore();
		return;
	}
	if (bowlerId === -1) {
		if (match.pendingOverSummary && typeof window.showOverCompleteModal === 'function') {
			window.showOverCompleteModal(match, track, match.pendingOverSummary.overRuns, match.pendingOverSummary.balls);
		} else if (typeof window.openPremiumBowlerSheet === 'function') {
			window.openPremiumBowlerSheet();
		} else if (typeof window.newBowler === 'function') {
			window.newBowler();
		} else loadScore();
		return;
	}

	// Consume Free Hit on this legal delivery
	match.isFreeHit = false;

	// batting team scoreboard
	match.teamScoreboard[track].runsFromExtras += runTaken;
	match.teamScoreboard[track].totalRunScored += runTaken;
	match.teamScoreboard[track].ballsPlayed++;
	match.teamScoreboard[track].curOver.push(runTaken + "lb");

	// batsman profile
	match.teamLineUp[track][batsmanId].ballFaced++;

	// bowler profile
	match.teamLineUp[1 - track][bowlerId].ballBowled++;

	// change strike
	if (runTaken % 2 == 1) {
		[match.onStrikeBatsman, match.nonStrikeBatsman] = [
			match.nonStrikeBatsman,
			match.onStrikeBatsman,
		];
	}

	localStorage.setItem("match", JSON.stringify(match));
	logBallCommentaryAndTelemetry("legbye", 0, runTaken, false, null);
	loadScore();
	overCompletionCheck();
};

let byeCount = () => {
	// Save undo snapshot before changing state
	if (typeof window.pushUndoState === 'function') window.pushUndoState();

	let runTaken;
	for (const rb of document.querySelectorAll('input[name="b_rb"]')) {
		if (rb.checked) {
			typeof rb.checked;
			runTaken = parseInt(rb.value);
			typeof runTaken;
			break;
		}
	}

	let match = JSON.parse(localStorage.getItem("match"));
	let track = match.batting == match.teams[0] ? 0 : 1;
	runningInnings = match.runningInnings;

	let batsmanId = (match.teamLineUp[track] || []).findIndex(
		(playerObj) => playerObj && playerObj.name === match.onStrikeBatsman
	);
	let bowlerId = (match.teamLineUp[1 - track] || []).findIndex(
		(playerObj) => playerObj && playerObj.name === match.onStrikeBowler
	);

	if (batsmanId === -1) {
		if (typeof window.openPremiumBatsmanSheet === 'function') window.openPremiumBatsmanSheet();
		else if (typeof window.newBatsman === 'function') window.newBatsman();
		else loadScore();
		return;
	}
	if (bowlerId === -1) {
		if (match.pendingOverSummary && typeof window.showOverCompleteModal === 'function') {
			window.showOverCompleteModal(match, track, match.pendingOverSummary.overRuns, match.pendingOverSummary.balls);
		} else if (typeof window.openPremiumBowlerSheet === 'function') {
			window.openPremiumBowlerSheet();
		} else if (typeof window.newBowler === 'function') {
			window.newBowler();
		} else loadScore();
		return;
	}

	// Consume Free Hit on this legal delivery
	match.isFreeHit = false;

	// batting team scoreboard
	match.teamScoreboard[track].runsFromExtras += runTaken;
	match.teamScoreboard[track].totalRunScored += runTaken;
	match.teamScoreboard[track].ballsPlayed++;
	match.teamScoreboard[track].curOver.push(runTaken + "b");

	// batsman profile
	match.teamLineUp[track][batsmanId].ballFaced++;

	// bowler profile
	match.teamLineUp[1 - track][bowlerId].ballBowled++;

	// change strike
	if (runTaken % 2 == 1) {
		[match.onStrikeBatsman, match.nonStrikeBatsman] = [
			match.nonStrikeBatsman,
			match.onStrikeBatsman,
		];
	}

	localStorage.setItem("match", JSON.stringify(match));
	logBallCommentaryAndTelemetry("bye", 0, runTaken, false, null);
	loadScore();
	overCompletionCheck();
};

window.regularRunsCount = regularRunsCount;
window.legByeCount = legByeCount;
window.byeCount = byeCount;
