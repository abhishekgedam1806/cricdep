let runOutModal = () => {
	// init
	document.querySelector("#runsTaken_r").value = 0;
	document.querySelector("#r_runs_from_div").classList.add("d-none");

	let match = JSON.parse(localStorage.getItem("match"));
	let track = match.batting == match.teams[0] ? 0 : 1;
	new bootstrap.Modal(document.querySelector("#run-out")).show();
	document.querySelector("#runsTaken_r").onchange = function () {
		if (this.value > 0) {
			document.querySelector("#r_runs_from_div").classList.remove("d-none");
		} else {
			document.querySelector("#r_runs_from_div").classList.add("d-none");
		}
	};
	let elevenOption = "";
	elevenOption += `<option value="${match.onStrikeBatsman}">${match.onStrikeBatsman}</option>`;
	elevenOption += `<option value="${match.nonStrikeBatsman}">${match.nonStrikeBatsman}</option>`;
	document.querySelector("#whoGotOutOption_r").innerHTML = elevenOption;

	elevenOption = "";
	match.teamLineUp[1 - track].forEach((e) => {
		elevenOption += `<option value="${e.name}">${e.name}</option>`;
	});
	document.querySelector("#runOutByOption_r").innerHTML = elevenOption;
};

let runOut = () => {
	// Save undo snapshot before changing state
	if (typeof window.pushUndoState === 'function') window.pushUndoState();

	let match = JSON.parse(localStorage.getItem("match"));
	let track = match.batting == match.teams[0] ? 0 : 1;

	let runTaken = parseInt(document.querySelector("#runsTaken_r").value);
	let runFrom = document.querySelector("#runsFrom_r").value;

	let batsmanId = match.teamLineUp[track].findIndex(
		(playerObj) => playerObj.name == match.onStrikeBatsman
	);
	let bowlerId = match.teamLineUp[1 - track].findIndex(
		(playerObj) => playerObj.name == match.onStrikeBowler
	);

	if (batsmanId === -1 || bowlerId === -1) {
		loadScore();
		return;
	}
	// batting team scoreboard
	match.teamScoreboard[track].ballsPlayed++;
	// batsman profile
	match.teamLineUp[track][batsmanId].hasBatted = true;
	match.teamLineUp[track][batsmanId].ballFaced++;
	// bowler profile
	match.teamLineUp[1 - track][bowlerId].hasBowled = true;
	match.teamLineUp[1 - track][bowlerId].ballBowled++;

	// Consume Free Hit (run-outs ARE allowed on free hit, ball still counts)
	match.isFreeHit = false;

	localStorage.setItem("match", JSON.stringify(match));

	if (runTaken > 0) {
		match.teamScoreboard[track].totalRunScored += runTaken;
		if (runFrom === "bat") {
			match.teamScoreboard[track].runsFromBat = (match.teamScoreboard[track].runsFromBat || 0) + runTaken;
			match.teamLineUp[track][batsmanId].runScored += runTaken;
			match.teamLineUp[1 - track][bowlerId].runGiven += runTaken;
		} else {
			// Byes and leg-byes count only towards the team total and extras.
			match.teamScoreboard[track].runsFromExtras += runTaken;
		}

		if (runTaken % 2 == 1) {
			[match.onStrikeBatsman, match.nonStrikeBatsman] = [
				match.nonStrikeBatsman,
				match.onStrikeBatsman,
			];
		}

		localStorage.setItem("match", JSON.stringify(match));
	}

	match.lastBatsman = document.querySelector("#whoGotOutOption_r").value;
	console.log(match.lastBatsman);
	batsmanId = match.teamLineUp[track].findIndex(
		(playerObj) => playerObj.name == match.lastBatsman
	);

	// batting team scoreboard
	match.teamScoreboard[track].wicketFall++;
	// batsman profile
	if (batsmanId >= 0) {
		match.teamLineUp[track][batsmanId].hasBatted = true;
		match.teamLineUp[track][batsmanId].gotOut = true;
	}
	match.teamLineUp[track][batsmanId].status = `run out (${
		document.querySelector("#runOutByOption_r").value
	})`;
	match.lastWicketFallMessage = `Last batsman: <b>${
		match.lastBatsman
	}</b> run out (<b>${document.querySelector("#runOutByOption_r").value}</b>)`;

	const runSuffix = runFrom === "bye" ? "b" : runFrom === "lb" ? "lb" : "";
	match.teamScoreboard[track].curOver.push(runTaken > 0 ? `${runTaken}${runSuffix} W` : "W");
	localStorage.setItem("match", JSON.stringify(match));
	logBallCommentaryAndTelemetry("wicket", runFrom == "bat" ? runTaken : 0, runFrom != "bat" ? runTaken : 0, true, match.lastWicketFallMessage);
	match = JSON.parse(localStorage.getItem("match") || "null") || match;
	if (match.teamScoreboard[track].fallOfWickets && match.teamScoreboard[track].fallOfWickets.length > 0 && match.lastBatsman) {
		match.teamScoreboard[track].fallOfWickets[match.teamScoreboard[track].fallOfWickets.length - 1].batsman = match.lastBatsman;
		localStorage.setItem("match", JSON.stringify(match));
	}
	if (typeof window.syncMatchToDb === 'function') window.syncMatchToDb();
	let isAllOut = typeof window.isBattingTeamAllOut === 'function' ? window.isBattingTeamAllOut(match, track) : (match.teamScoreboard[track].wicketFall + 1 >= (parseInt(match.noOfPlayers, 10) || 11));

	let customNextAction = () => {
		if (isAllOut) {
			localStorage.setItem("match", JSON.stringify(match));
			loadScore();
		} else {
			if (typeof window.openPremiumBatsmanSheet === 'function') {
				window.openPremiumBatsmanSheet();
			} else {
				new bootstrap.Modal(document.querySelector("#new-batsman")).show();
			}
			document.querySelector("#batting-modal-message").innerHTML = match.lastWicketFallMessage;

			let elevenOption = "";
			match.teamLineUp[track].forEach((e) => {
				if (!e.gotOut && e.name != match.onStrikeBatsman && e.name != match.nonStrikeBatsman) {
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
							alert("Please select a new batsman.");
							return;
						}
						activeTrack = resolved.track;
						newPickedBatsman = resolved.name;
					} else {
						let newBatsmanId = (match.teamLineUp[activeTrack] || []).findIndex(
							(playerObj) => playerObj && playerObj.name == newPickedBatsman
						);
						if (newBatsmanId === -1) {
							alert("Please select a new batsman.");
							return;
						}
						match.teamScoreboard[activeTrack].noOfBatsmanBatted++;
						match.teamLineUp[activeTrack][newBatsmanId].hasBatted = true;
						match.teamLineUp[activeTrack][newBatsmanId].batPosition = match.teamScoreboard[activeTrack].noOfBatsmanBatted;
						match.teamLineUp[activeTrack][newBatsmanId].status = "not out";
					}

					if (match.lastBatsman == match.onStrikeBatsman) {
						if (document.querySelector("#onWhichEnd_r").value == "bowlerEnd") {
							[match.onStrikeBatsman, match.nonStrikeBatsman] = [
								match.nonStrikeBatsman,
								match.onStrikeBatsman,
							];
							match.nonStrikeBatsman = newPickedBatsman;
						} else {
							match.onStrikeBatsman = newPickedBatsman;
						}
					} else {
						if (document.querySelector("#onWhichEnd_r").value == "keeperEnd") {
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
					if (typeof window.logNewBatterCommentary === 'function') window.logNewBatterCommentary(newPickedBatsman, activeTrack);
					loadScore();
					overCompletionCheck();
				};
			}
		}
	};

	if (typeof window.showWicketCompleteModal === 'function') {
		window.showWicketCompleteModal(match, track, batsmanId, isAllOut, customNextAction);
	} else {
		customNextAction();
	}
};

window.runOutModal = runOutModal;
window.runOut = runOut;
