let getWideRuleRuns = (match) => {
	if (typeof window.getMatchWideRuns === 'function') return window.getMatchWideRuns(match);
	let v = (match && match.rules && match.rules.wideRuns !== undefined) ? parseInt(match.rules.wideRuns, 10) : 1;
	return (!isNaN(v) && v >= 0) ? v : 1;
};

let wideBallModal = () => {
	new bootstrap.Modal(document.querySelector("#wide-ball")).show();
	// Reset modal fields to prevent stale selections from persisting
	document.querySelector("#wide_byes").value = 0;
	document.querySelector("#wide_dismissal").value = "no-wicket";
};

let wideAndRun = () => {
	// Save undo snapshot before changing state
	if (typeof window.pushUndoState === 'function') window.pushUndoState();

	let match = JSON.parse(localStorage.getItem("match"));
	let track = match.batting == match.teams[0] ? 0 : 1;
	let runTaken = parseInt(document.querySelector("#wide_byes").value, 10) || 0;
	let widePenalty = getWideRuleRuns(match);

	let batsmanId = (match.teamLineUp[track] || []).findIndex(
		(playerObj) => playerObj && playerObj.name == match.onStrikeBatsman
	);
	let bowlerId = (match.teamLineUp[1 - track] || []).findIndex(
		(playerObj) => playerObj && playerObj.name == match.onStrikeBowler
	);

	if (batsmanId === -1 || bowlerId === -1) {
		loadScore();
		return;
	}

	let totalWideRuns = widePenalty + runTaken;
	// batting team scoreboard
	match.teamScoreboard[track].totalRunScored += totalWideRuns;
	match.teamScoreboard[track].runsFromExtras += totalWideRuns;
	// BUG-012 FIX: Display "wd" for plain wide, not "0wd"
	match.teamScoreboard[track].curOver.push(runTaken > 0 ? runTaken + "wd" : "wd");

	// bowler profile
	match.teamLineUp[1 - track][bowlerId].wideGiven = (match.teamLineUp[1 - track][bowlerId].wideGiven || 0) + 1;
	match.teamLineUp[1 - track][bowlerId].runGiven = (match.teamLineUp[1 - track][bowlerId].runGiven || 0) + totalWideRuns;

	// Log commentary before rotating strike so batterName credits the striker who faced the delivery
	localStorage.setItem("match", JSON.stringify(match));
	logBallCommentaryAndTelemetry("wide", 0, totalWideRuns, false, null);
	match = JSON.parse(localStorage.getItem("match") || "null") || match;

	// BUG-011 FIX: Strike rotation on wide — odd extra runs rotate strike
	if (runTaken % 2 === 1) {
		[match.onStrikeBatsman, match.nonStrikeBatsman] = [match.nonStrikeBatsman, match.onStrikeBatsman];
		localStorage.setItem("match", JSON.stringify(match));
	}
	loadScore();
};

let wideAndWicket = (whichOut) => {
	// Save undo snapshot before changing state
	if (typeof window.pushUndoState === 'function') window.pushUndoState();

	let match = JSON.parse(localStorage.getItem("match"));
	let track = match.batting == match.teams[0] ? 0 : 1;
	let widePenalty = getWideRuleRuns(match);

	let batsmanId = (match.teamLineUp[track] || []).findIndex(
		(playerObj) => playerObj && playerObj.name == match.onStrikeBatsman
	);
	let bowlerId = (match.teamLineUp[1 - track] || []).findIndex(
		(playerObj) => playerObj && playerObj.name == match.onStrikeBowler
	);

	if (batsmanId === -1 || bowlerId === -1) {
		loadScore();
		return;
	}

	// batting team scoreboard
	match.teamScoreboard[track].totalRunScored += widePenalty;
	match.teamScoreboard[track].runsFromExtras += widePenalty;
	match.teamScoreboard[track].wicketFall++;
	match.teamScoreboard[track].curOver.push("0wd W");

	// batsman profile
	match.teamLineUp[track][batsmanId].gotOut = true;

	// bowler profile
	match.teamLineUp[1 - track][bowlerId].wideGiven = (match.teamLineUp[1 - track][bowlerId].wideGiven || 0) + 1;
	match.teamLineUp[1 - track][bowlerId].runGiven = (match.teamLineUp[1 - track][bowlerId].runGiven || 0) + widePenalty;
	match.teamLineUp[1 - track][bowlerId].wicketTaken = (match.teamLineUp[1 - track][bowlerId].wicketTaken || 0) + 1;

	match.lastBatsman = match.onStrikeBatsman;

	if (whichOut == "stumping") {
		new bootstrap.Modal(document.querySelector("#stumped-out")).show();
		let elevenOption = "";
		match.teamLineUp[1 - track].forEach((e) => {
			if (e.name != match.onStrikeBowler) {
				elevenOption += `<option value="${e.name}">${e.name}</option>`;
			}
		});

		document.querySelector("#stumpedByOption").innerHTML = elevenOption;
		document.querySelector("#stumpedBy").onclick = () => {
			match.lastWicketFallMessage = `Last batsman: <b>${match.onStrikeBatsman
				}</b> st <b>${document.querySelector("#stumpedByOption").value
				}</b> b <b>${match.onStrikeBowler}</b>`;
			match.teamLineUp[track][batsmanId].status = `st ${document.querySelector("#stumpedByOption").value
				} b ${match.onStrikeBowler}`;
			localStorage.setItem("match", JSON.stringify(match));
			logBallCommentaryAndTelemetry("wide-stumped", 0, widePenalty, true, match.lastWicketFallMessage);
			newBatsman();
			overCompletionCheck();
		};
	} else {
		match.lastWicketFallMessage = `Last batsman: <b>${match.onStrikeBatsman}</b> hit wicket b <b>${match.onStrikeBowler}</b>`;
		match.teamLineUp[track][batsmanId].status = `hit-wicket b ${match.onStrikeBowler}`;
		localStorage.setItem("match", JSON.stringify(match));
		logBallCommentaryAndTelemetry("wide-hitwicket", 0, widePenalty, true, match.lastWicketFallMessage);
		newBatsman();
		overCompletionCheck();
	}
};

let wideBallRunOutModal = () => {
	let match = JSON.parse(localStorage.getItem("match"));
	let track = match.batting == match.teams[0] ? 0 : 1;
	new bootstrap.Modal(document.querySelector("#wide-ball-run-out")).show();

	let elevenOption = "";
	elevenOption += `<option value="${match.onStrikeBatsman}">${match.onStrikeBatsman}</option>`;
	elevenOption += `<option value="${match.nonStrikeBatsman}">${match.nonStrikeBatsman}</option>`;
	document.querySelector("#whoGotOutOption_wr").innerHTML = elevenOption;

	elevenOption = "";
	match.teamLineUp[1 - track].forEach((e) => {
		elevenOption += `<option value="${e.name}">${e.name}</option>`;
	});
	document.querySelector("#runOutByOption_wr").innerHTML = elevenOption;
};

let wideAndRunOut = () => {
	// Save undo snapshot before changing state
	if (typeof window.pushUndoState === 'function') window.pushUndoState();

	let match = JSON.parse(localStorage.getItem("match"));
	let track = match.batting == match.teams[0] ? 0 : 1;

	let runTaken = parseInt(document.querySelector("#runsTaken_wr").value, 10) || 0;
	let runFrom = document.querySelector("#runsFrom_wr").value;
	let widePenalty = getWideRuleRuns(match);

	let strikerId = (match.teamLineUp[track] || []).findIndex(
		(playerObj) => playerObj && playerObj.name == match.onStrikeBatsman
	);
	let bowlerId = (match.teamLineUp[1 - track] || []).findIndex(
		(playerObj) => playerObj && playerObj.name == match.onStrikeBowler
	);

	if (strikerId === -1 || bowlerId === -1) {
		loadScore();
		return;
	}

	let totalWideExtra = widePenalty + runTaken;
	// batting team scoreboard
	match.teamScoreboard[track].totalRunScored += totalWideExtra;
	match.teamScoreboard[track].runsFromExtras += widePenalty + (runFrom !== "bat" ? runTaken : 0);
	if (runTaken > 0 && runFrom == "bat") {
		match.teamLineUp[track][strikerId].runScored = (match.teamLineUp[track][strikerId].runScored || 0) + runTaken;
	}

	// bowler profile (ball bowled not counted on wide)
	match.teamLineUp[1 - track][bowlerId].wideGiven = (match.teamLineUp[1 - track][bowlerId].wideGiven || 0) + 1;
	match.teamLineUp[1 - track][bowlerId].runGiven = (match.teamLineUp[1 - track][bowlerId].runGiven || 0) + totalWideExtra;

	if (runTaken > 0 && runTaken % 2 == 1) {
		[match.onStrikeBatsman, match.nonStrikeBatsman] = [
			match.nonStrikeBatsman,
			match.onStrikeBatsman,
		];
	}

	match.lastBatsman = document.querySelector("#whoGotOutOption_wr").value;
	let outBatsmanId = (match.teamLineUp[track] || []).findIndex(
		(playerObj) => playerObj && playerObj.name == match.lastBatsman
	);
	if (outBatsmanId === -1) outBatsmanId = strikerId;

	// batting team scoreboard
	match.teamScoreboard[track].wicketFall++;
	match.teamScoreboard[track].curOver.push(runTaken + "wd W");
	// batsman profile
	match.teamLineUp[track][outBatsmanId].gotOut = true;
	match.teamLineUp[track][outBatsmanId].status = `run out (${document.querySelector("#runOutByOption_wr").value
		})`;
	match.lastWicketFallMessage = `Last batsman: <b>${match.lastBatsman
		}</b> run out (<b>${document.querySelector("#runOutByOption_wr").value}</b>)`;

	if (typeof window.isBattingTeamAllOut === 'function' ? window.isBattingTeamAllOut(match, track) : (match.teamScoreboard[track].wicketFall + 1 >= (parseInt(match.noOfPlayers, 10) || 11))) {
		// all out
		localStorage.setItem("match", JSON.stringify(match));
		logBallCommentaryAndTelemetry("wide-runout", 0, totalWideExtra, true, match.lastWicketFallMessage);
		loadScore();
	} else {
		localStorage.setItem("match", JSON.stringify(match));
		loadScore();
		if (typeof window.openPremiumBatsmanSheet === 'function') {
			window.openPremiumBatsmanSheet();
		} else {
			new bootstrap.Modal(document.querySelector("#new-batsman")).show();
		}
		document.querySelector("#batting-modal-message").innerHTML =
			match.lastWicketFallMessage;

		let elevenOption = "";
		match.teamLineUp[track].forEach((e) => {
			if (
				!e.gotOut &&
				e.name != match.onStrikeBatsman &&
				e.name != match.nonStrikeBatsman
			) {
				elevenOption += `<option value="${e.name}">${e.name}</option>`;
			}
		});
		document.querySelector("#newBatsman").innerHTML = elevenOption;

		const nbSetBtn = document.querySelector("#setnewBatsman");
		if (nbSetBtn) {
			nbSetBtn.onclick = () => {
				let newPickedBatsman = document.querySelector("#newBatsman")?.value || "";
				match = JSON.parse(localStorage.getItem("match") || "null") || match;

				let activeTrack = match.batting == match.teams[0] ? 0 : 1;
				if (typeof window.resolveAndMarkNewBatsman === "function") {
					let resolved = window.resolveAndMarkNewBatsman(match, newPickedBatsman);
					if (!resolved.ok) {
						alert("Please select a valid batsman.");
						return;
					}
					activeTrack = resolved.track;
					newPickedBatsman = resolved.name;
				} else {
					let newBatsmanId = (match.teamLineUp[activeTrack] || []).findIndex(
						(playerObj) => playerObj && playerObj.name == newPickedBatsman
					);
					if (newBatsmanId === -1) {
						alert("Please select a valid batsman.");
						return;
					}
					match.teamScoreboard[activeTrack].noOfBatsmanBatted++;
					match.teamLineUp[activeTrack][newBatsmanId].hasBatted = true;
					match.teamLineUp[activeTrack][newBatsmanId].batPosition =
						match.teamScoreboard[activeTrack].noOfBatsmanBatted;
					match.teamLineUp[activeTrack][newBatsmanId].status = "not out";
				}

				if (match.lastBatsman == match.onStrikeBatsman) {
					if (document.querySelector("#onWhichEnd_wr").value == "bowlerEnd") {
						[match.onStrikeBatsman, match.nonStrikeBatsman] = [
							match.nonStrikeBatsman,
							match.onStrikeBatsman,
						];
						match.nonStrikeBatsman = newPickedBatsman;
					} else {
						match.onStrikeBatsman = newPickedBatsman;
					}
				} else {
					if (document.querySelector("#onWhichEnd_wr").value == "keeperEnd") {
						[match.onStrikeBatsman, match.nonStrikeBatsman] = [
							match.nonStrikeBatsman,
							match.onStrikeBatsman,
						];
						match.onStrikeBatsman = newPickedBatsman;
					} else {
						match.nonStrikeBatsman = newPickedBatsman;
					}
				}

				// Reset active partnership with selected batsmen
				match.teamScoreboard[activeTrack].currentPartnership = {
					runs: 0,
					balls: 0,
					batsmen: [match.onStrikeBatsman, match.nonStrikeBatsman]
				};

				nbSetBtn.onclick = null;
				localStorage.setItem("match", JSON.stringify(match));
				logBallCommentaryAndTelemetry("wide-runout", 0, totalWideExtra, true, match.lastWicketFallMessage);
				loadScore();
				overCompletionCheck();
			};
		}
	}
};

let wideBall = () => {
	let wideDismissal = document.querySelector("#wide_dismissal").value;
	if (wideDismissal == "no-wicket") {
		wideAndRun();
	} else if (wideDismissal == "run-out") {
		wideBallRunOutModal();
	} else {
		wideAndWicket(wideDismissal);
	}
};

window.wideBallModal = wideBallModal;
window.wideAndRun = wideAndRun;
window.wideAndWicket = wideAndWicket;
window.wideBallRunOutModal = wideBallRunOutModal;
window.wideAndRunOut = wideAndRunOut;
window.wideBall = wideBall;
