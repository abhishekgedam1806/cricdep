let noBallModal = () => {
	// init
	document.querySelector("#runsTaken_nb").value = 0;
	document.querySelector("#nb_runs_from_div").classList.add("d-none");
	document.querySelector("#isRunOut").checked = false;
	document.querySelector("#nb_who_got_out_div").classList.add("d-none");
	document.querySelector("#nb_on_which_end_div").classList.add("d-none");
	document.querySelector("#nb_run_out_by").classList.add("d-none");

	let match = JSON.parse(localStorage.getItem("match"));
	let track = match.batting == match.teams[0] ? 0 : 1;
	new bootstrap.Modal(document.querySelector("#no-ball")).show();
	document.querySelector("#runsTaken_nb").onchange = function () {
		if (this.value > 0) {
			document.querySelector("#nb_runs_from_div").classList.remove("d-none");
		} else {
			document.querySelector("#nb_runs_from_div").classList.add("d-none");
		}
	};

	document.querySelector("#isRunOut").onchange = function () {
		if (this.checked) {
			document.querySelector("#nb_who_got_out_div").classList.remove("d-none");
			document.querySelector("#nb_on_which_end_div").classList.remove("d-none");
			document.querySelector("#nb_run_out_by").classList.remove("d-none");

			let elevenOption = "";
			elevenOption += `<option value="${match.onStrikeBatsman}">${match.onStrikeBatsman}</option>`;
			elevenOption += `<option value="${match.nonStrikeBatsman}">${match.nonStrikeBatsman}</option>`;
			document.querySelector("#whoGotOutOption_nb").innerHTML = elevenOption;

			elevenOption = "";
			match.teamLineUp[1 - track].forEach((e) => {
				elevenOption += `<option value="${e.name}">${e.name}</option>`;
			});
			document.querySelector("#runOutByOption_nb").innerHTML = elevenOption;
		} else {
			document.querySelector("#nb_who_got_out_div").classList.add("d-none");
			document.querySelector("#nb_on_which_end_div").classList.add("d-none");
			document.querySelector("#nb_run_out_by").classList.add("d-none");
		}
	};
};

let noBall = () => {
	// Save undo snapshot before changing state
	if (typeof window.pushUndoState === 'function') window.pushUndoState();

	let match = JSON.parse(localStorage.getItem("match"));
	let track = match.batting == match.teams[0] ? 0 : 1;

	let runTaken = parseInt(document.querySelector("#runsTaken_nb").value, 10) || 0;
	let runFrom = document.querySelector("#runsFrom_nb").value;
	let nbPenaltyRuns = (typeof window.getMatchNoBallRuns === 'function')
		? window.getMatchNoBallRuns(match)
		: (() => {
			let raw = match.rules ? (match.rules.noBallRuns !== undefined ? match.rules.noBallRuns : match.rules.noballRuns) : 1;
			let v = parseInt(raw, 10);
			return (!isNaN(v) && v >= 0) ? v : 1;
		})();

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

	// Set Free Hit for next delivery if rules allow
	if (match.rules && match.rules.freehit) {
		match.isFreeHit = true;
	}

	// Apply No-Ball base penalty + any bat or extra runs
	let isBatRuns = (runTaken > 0 && runFrom == "bat");
	let extraTotal = nbPenaltyRuns + (!isBatRuns ? runTaken : 0);
	let batRuns = isBatRuns ? runTaken : 0;

	match.teamScoreboard[track].totalRunScored += nbPenaltyRuns + runTaken;
	match.teamScoreboard[track].runsFromExtras += extraTotal;
	if (isBatRuns) {
		match.teamScoreboard[track].runsFromBat = (match.teamScoreboard[track].runsFromBat || 0) + batRuns;
		match.teamLineUp[track][strikerId].runScored = (match.teamLineUp[track][strikerId].runScored || 0) + batRuns;
		if (batRuns === 4) {
			match.teamLineUp[track][strikerId].fourHitted = (match.teamLineUp[track][strikerId].fourHitted || 0) + 1;
			match.teamLineUp[1 - track][bowlerId].fourConsidered = (match.teamLineUp[1 - track][bowlerId].fourConsidered || 0) + 1;
		} else if (batRuns === 6) {
			match.teamLineUp[track][strikerId].sixHitted = (match.teamLineUp[track][strikerId].sixHitted || 0) + 1;
			match.teamLineUp[1 - track][bowlerId].sixConsidered = (match.teamLineUp[1 - track][bowlerId].sixConsidered || 0) + 1;
		}
	}

	// Bowler profile (ball faced / bowled not counted for no-ball)
	match.teamLineUp[1 - track][bowlerId].noBallGiven = (match.teamLineUp[1 - track][bowlerId].noBallGiven || 0) + 1;
	match.teamLineUp[1 - track][bowlerId].runGiven = (match.teamLineUp[1 - track][bowlerId].runGiven || 0) + nbPenaltyRuns + batRuns;

	if (document.querySelector("#isRunOut").checked) {
		if (runTaken > 0 && runTaken % 2 == 1) {
			[match.onStrikeBatsman, match.nonStrikeBatsman] = [
				match.nonStrikeBatsman,
				match.onStrikeBatsman,
			];
		}
		match.lastBatsman = document.querySelector("#whoGotOutOption_nb").value;
		let outBatsmanId = (match.teamLineUp[track] || []).findIndex(
			(playerObj) => playerObj && playerObj.name == match.lastBatsman
		);
		if (outBatsmanId === -1) outBatsmanId = strikerId;

		// batting team scoreboard
		match.teamScoreboard[track].wicketFall++;
		match.teamScoreboard[track].curOver.push(runTaken + "nb W");
		// batsman profile
		match.teamLineUp[track][outBatsmanId].gotOut = true;
		match.teamLineUp[track][outBatsmanId].status = `run out (${
			document.querySelector("#runOutByOption_nb").value
		})`;
		match.lastWicketFallMessage = `Last batsman: <b>${
			match.lastBatsman
		}</b> run out (<b>${document.querySelector("#runOutByOption_nb").value}</b>)`;

		if (typeof window.isBattingTeamAllOut === 'function' ? window.isBattingTeamAllOut(match, track) : (match.teamScoreboard[track].wicketFall + 1 >= (parseInt(match.noOfPlayers, 10) || 11))) {
			// all out
			localStorage.setItem("match", JSON.stringify(match));
			logBallCommentaryAndTelemetry("noball-runout", batRuns, extraTotal, true, match.lastWicketFallMessage);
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
						if (document.querySelector("#onWhichEnd_nb").value == "bowlerEnd") {
							[match.onStrikeBatsman, match.nonStrikeBatsman] = [
								match.nonStrikeBatsman,
								match.onStrikeBatsman,
							];
							match.nonStrikeBatsman = newPickedBatsman;
						} else {
							match.onStrikeBatsman = newPickedBatsman;
						}
					} else {
						if (document.querySelector("#onWhichEnd_nb").value == "keeperEnd") {
							[match.onStrikeBatsman, match.nonStrikeBatsman] = [
								match.nonStrikeBatsman,
								match.onStrikeBatsman,
							];
							match.onStrikeBatsman = newPickedBatsman;
						} else {
							match.nonStrikeBatsman = newPickedBatsman;
						}
					}

					match.teamScoreboard[activeTrack].currentPartnership = {
						runs: 0,
						balls: 0,
						batsmen: [match.onStrikeBatsman, match.nonStrikeBatsman]
					};

					nbSetBtn.onclick = null;
					localStorage.setItem("match", JSON.stringify(match));
					logBallCommentaryAndTelemetry("noball-runout", batRuns, extraTotal, true, match.lastWicketFallMessage);
					loadScore();
					overCompletionCheck();
				};
			}
		}
	} else {
		match.teamScoreboard[track].curOver.push(runTaken + "nb");
		localStorage.setItem("match", JSON.stringify(match));
		logBallCommentaryAndTelemetry("noball", batRuns, extraTotal, false, null);
		match = JSON.parse(localStorage.getItem("match") || "null") || match;
		if (runTaken > 0 && runTaken % 2 == 1) {
			[match.onStrikeBatsman, match.nonStrikeBatsman] = [
				match.nonStrikeBatsman,
				match.onStrikeBatsman,
			];
			localStorage.setItem("match", JSON.stringify(match));
		}
		loadScore();
	}
};

window.noBallModal = noBallModal;
window.noBall = noBall;
