let updateWicketModalFreeHitState = () => {
	let modal = document.getElementById("wicket-selector-modal");
	if (!modal) return;
	let match = null;
	try { match = JSON.parse(localStorage.getItem("match") || "null"); } catch (e) {}
	let isFreeHit = !!(match && match.isFreeHit);

	let body = modal.querySelector(".modal-body") || modal;
	let banner = modal.querySelector("#freehit-wicket-banner");
	if (isFreeHit) {
		if (!banner) {
			banner = document.createElement("div");
			banner.id = "freehit-wicket-banner";
			banner.className = "alert alert-warning d-flex align-items-center gap-2 py-2 px-3 mb-3 rounded-3";
			banner.style.cssText = "font-size:12px;font-weight:700;background:#FEF3C7;color:#92400E;border:1px solid #F59E0B;";
			banner.innerHTML = '<i class="fas fa-fire text-warning"></i><span>FREE HIT BALL: Bowled, Caught, LBW, Stumped &amp; Hit Wicket are blocked. Only Run Out or Retired Hurt allowed.</span>';
			body.insertBefore(banner, body.firstChild);
		}
		banner.style.display = "flex";
	} else if (banner) {
		banner.style.display = "none";
	}

	modal.querySelectorAll("[onclick]").forEach((btn) => {
		let act = btn.getAttribute("onclick") || "";
		let isBlockedOnFreeHit = /\b(dismiss|caughtOut|stumpedOut)\b/.test(act);
		if (!isBlockedOnFreeHit) return;
		if (!btn.dataset.origDismiss) {
			btn.dataset.origDismiss = btn.getAttribute("data-bs-dismiss") || "";
		}
		if (isFreeHit) {
			btn.setAttribute("aria-disabled", "true");
			btn.removeAttribute("data-bs-dismiss");
			btn.style.opacity = "0.4";
			btn.style.filter = "grayscale(1)";
			btn.style.pointerEvents = "none";
		} else {
			btn.removeAttribute("aria-disabled");
			if (btn.dataset.origDismiss) {
				btn.setAttribute("data-bs-dismiss", btn.dataset.origDismiss);
			}
			btn.style.opacity = "";
			btn.style.filter = "";
			btn.style.pointerEvents = "";
		}
	});
};
window.updateWicketModalFreeHitState = updateWicketModalFreeHitState;

if (typeof document !== "undefined") {
	document.addEventListener("show.bs.modal", (e) => {
		if (e.target && e.target.id === "wicket-selector-modal") {
			updateWicketModalFreeHitState();
		}
	});
	document.addEventListener("click", (e) => {
		let modal = document.getElementById("wicket-selector-modal");
		if (!modal || !modal.contains(e.target)) return;
		let btn = e.target.closest("[onclick]");
		if (!btn) return;
		let act = btn.getAttribute("onclick") || "";
		if (!/\b(dismiss|caughtOut|stumpedOut)\b/.test(act)) return;
		let match = null;
		try { match = JSON.parse(localStorage.getItem("match") || "null"); } catch (err) {}
		if (match && match.isFreeHit) {
			e.preventDefault();
			e.stopImmediatePropagation();
		}
	}, true);
}

let dismiss = (x) => {
	let match = JSON.parse(localStorage.getItem("match"));
	if (!match) return;
	let track = match.batting == match.teams[0] ? 0 : 1;

	// Free Hit guard: only run-outs are allowed on free hit deliveries
	if (match.isFreeHit) {
		alert("🔥 Free Hit! Bowled, Caught, LBW, Stumped & Hit Wicket are not allowed on a Free Hit ball. Only Run Out can happen.");
		return;
	}

	// Save undo snapshot before changing state
	if (typeof window.pushUndoState === 'function') window.pushUndoState();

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
	match.teamScoreboard[track].ballsPlayed++;
	match.teamScoreboard[track].wicketFall++;
	match.teamScoreboard[track].curOver.push("W");

	// batsman profile
	match.teamLineUp[track][batsmanId].hasBatted = true;
	match.teamLineUp[track][batsmanId].ballFaced++;
	match.teamLineUp[track][batsmanId].gotOut = true;

	// bowler profile
	match.teamLineUp[1 - track][bowlerId].hasBowled = true;
	match.teamLineUp[1 - track][bowlerId].ballBowled++;
	match.teamLineUp[1 - track][bowlerId].dotGiven++;
	match.teamLineUp[1 - track][bowlerId].wicketTaken++;

	match.lastBatsman = match.onStrikeBatsman;

	if (x == "bowled") {
		match.lastWicketFallMessage = `Last batsman: <b>${match.onStrikeBatsman}</b> b <b>${match.onStrikeBowler}</b>`;
		match.teamLineUp[track][batsmanId].status = `b ${match.onStrikeBowler}`;
	} else if (x == "lbw") {
		match.lastWicketFallMessage = `Last batsman: <b>${match.onStrikeBatsman}</b> lbw <b>${match.onStrikeBowler}</b>`;
		match.teamLineUp[track][batsmanId].status = `lbw ${match.onStrikeBowler}`;
	} else {
		match.lastWicketFallMessage = `Last batsman: <b>${match.onStrikeBatsman}</b> hit-wicket b <b>${match.onStrikeBowler}</b>`;
		match.teamLineUp[track][
			batsmanId
		].status = `hit-wicket b ${match.onStrikeBowler}`;
	}

	localStorage.setItem("match", JSON.stringify(match));
	logBallCommentaryAndTelemetry("wicket", 0, 0, true, match.lastWicketFallMessage);
	if (typeof window.syncMatchToDb === 'function') window.syncMatchToDb();

	let isAllOut = typeof window.isBattingTeamAllOut === 'function' ? window.isBattingTeamAllOut(match, track) : (match.teamScoreboard[track].wicketFall + 1 >= (parseInt(match.noOfPlayers, 10) || 11));
	if (typeof window.showWicketCompleteModal === 'function') {
		window.showWicketCompleteModal(match, track, batsmanId, isAllOut);
	} else {
		if (isAllOut) loadScore();
		else newBatsman();
	}
};

let stumpedOut = () => {
	let match = JSON.parse(localStorage.getItem("match"));
	let track = match.batting == match.teams[0] ? 0 : 1;

	// Free Hit guard: stumping not allowed on free hit
	if (match.isFreeHit) {
		alert("🔥 Free Hit! Stumping is not allowed on a Free Hit ball.");
		return;
	}

	// BUG-017 FIX: pushUndoState moved INSIDE the confirm callback (below)
	// so undo stack is only updated when the user actually confirms the stumping.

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

	new bootstrap.Modal(document.querySelector("#stumped-out")).show();
	let elevenOption = "";
	match.teamLineUp[1 - track].forEach((e) => {
		if (e.name != match.onStrikeBowler) {
			elevenOption += `<option value="${e.name}">${e.name}</option>`;
		}
	});

	document.querySelector("#stumpedByOption").innerHTML = elevenOption;
	document.querySelector("#stumpedBy").onclick = () => {
		// BUG-017 FIX: Undo state saved here (inside confirm callback), not before modal opens
		if (typeof window.pushUndoState === 'function') window.pushUndoState();
		match.lastWicketFallMessage = `Last batsman: <b>${match.onStrikeBatsman
			}</b> st <b>${document.querySelector("#stumpedByOption").value}</b> b <b>${match.onStrikeBowler
			}</b>`;
		match.teamLineUp[track][batsmanId].status = `st ${document.querySelector("#stumpedByOption").value
			} b ${match.onStrikeBowler}`;
		// batting team scoreboard
		match.teamScoreboard[track].ballsPlayed++;
		match.teamScoreboard[track].wicketFall++;
		match.teamScoreboard[track].curOver.push("W");

		// batsman profile
		match.teamLineUp[track][batsmanId].ballFaced++;
		match.teamLineUp[track][batsmanId].gotOut = true;

		// bowler profile
		match.teamLineUp[1 - track][bowlerId].ballBowled++;
		match.teamLineUp[1 - track][bowlerId].dotGiven++;
		match.teamLineUp[1 - track][bowlerId].wicketTaken++;

		match.lastBatsman = match.onStrikeBatsman;

		localStorage.setItem("match", JSON.stringify(match));
		logBallCommentaryAndTelemetry("wicket", 0, 0, true, match.lastWicketFallMessage);
		if (typeof window.syncMatchToDb === 'function') window.syncMatchToDb();

		let isAllOut = typeof window.isBattingTeamAllOut === 'function' ? window.isBattingTeamAllOut(match, track) : (match.teamScoreboard[track].wicketFall + 1 >= (parseInt(match.noOfPlayers, 10) || 11));
		if (typeof window.showWicketCompleteModal === 'function') {
			window.showWicketCompleteModal(match, track, batsmanId, isAllOut);
		} else {
			if (isAllOut) loadScore();
			else newBatsman();
		}
	};
};

let caughtOut = () => {
	let match = JSON.parse(localStorage.getItem("match"));
	let track = match.batting == match.teams[0] ? 0 : 1;

	// Free Hit guard: caught out not allowed on free hit
	if (match.isFreeHit) {
		alert("🔥 Free Hit! Caught out is not allowed on a Free Hit ball.");
		return;
	}

	// Save undo snapshot before changing state
	if (typeof window.pushUndoState === 'function') window.pushUndoState();

	let bowlerId = (match.teamLineUp[1 - track] || []).findIndex(
		(playerObj) => playerObj && playerObj.name == match.onStrikeBowler
	);

	let batsmanIdStriker = (match.teamLineUp[track] || []).findIndex(
		(playerObj) => playerObj && playerObj.name == match.onStrikeBatsman
	);
	if (batsmanIdStriker === -1 || bowlerId === -1) {
		loadScore();
		return;
	}

	new bootstrap.Modal(document.querySelector("#caught-out")).show();

	let elevenOption = "";
	elevenOption += `<option value="${match.onStrikeBatsman}">${match.onStrikeBatsman}</option>`;
	elevenOption += `<option value="${match.nonStrikeBatsman}">${match.nonStrikeBatsman}</option>`;
	document.querySelector("#whoGotOutOption_c").innerHTML = elevenOption;

	elevenOption = "";
	match.teamLineUp[1 - track].forEach((e) => {
		elevenOption += `<option value="${e.name}">${e.name}</option>`;
	});
	document.querySelector("#caughtByOption").innerHTML = elevenOption;

	document.querySelector("#caughtBy").onclick = () => {
		let batsmanId = (match.teamLineUp[track] || []).findIndex(
			(playerObj) =>
				playerObj && playerObj.name == document.querySelector("#whoGotOutOption_c").value
		);
		match.lastBatsman = document.querySelector("#whoGotOutOption_c").value;

		if (
			document.querySelector("#caughtByOption").value == match.onStrikeBowler
		) {
			match.lastWicketFallMessage = `Last batsman: <b>${match.lastBatsman}</b> c&b <b>${match.onStrikeBowler}</b>`;
			match.teamLineUp[track][
				batsmanId
			].status = `c & b ${match.onStrikeBowler}`;
		} else {
			match.lastWicketFallMessage = `Last batsman: <b>${match.lastBatsman
				}</b> c <b>${document.querySelector("#caughtByOption").value}</b> b <b>${match.onStrikeBowler
				}</b>`;
			match.teamLineUp[track][batsmanId].status = `c ${document.querySelector("#caughtByOption").value
				} b ${match.onStrikeBowler}`;
		}

		// batting team scoreboard
		match.teamScoreboard[track].ballsPlayed++;
		match.teamScoreboard[track].wicketFall++;
		match.teamScoreboard[track].curOver.push("W");

		// batsman profile
		match.teamLineUp[track][batsmanId].hasBatted = true;
		match.teamLineUp[track][batsmanId].ballFaced++;
		match.teamLineUp[track][batsmanId].gotOut = true;

		// bowler profile
		match.teamLineUp[1 - track][bowlerId].ballBowled++;
		match.teamLineUp[1 - track][bowlerId].dotGiven++;
		match.teamLineUp[1 - track][bowlerId].wicketTaken++;

		// Log telemetry
		localStorage.setItem("match", JSON.stringify(match));
		logBallCommentaryAndTelemetry("wicket", 0, 0, true, match.lastWicketFallMessage);
		match = JSON.parse(localStorage.getItem("match") || "null") || match;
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
						let newBatsmanId = -1;
						if (typeof window.resolveAndMarkNewBatsman === "function") {
							let resolved = window.resolveAndMarkNewBatsman(match, newPickedBatsman);
							if (!resolved.ok) {
								alert("Please select a valid batsman.");
								return;
							}
							activeTrack = resolved.track;
							newBatsmanId = resolved.batsmanId;
							newPickedBatsman = resolved.name;
						} else {
							newBatsmanId = (match.teamLineUp[activeTrack] || []).findIndex(
								(playerObj) => playerObj && playerObj.name == newPickedBatsman
							);
							if (newBatsmanId === -1) {
								alert("Please select a valid batsman.");
								return;
							}
							match.teamScoreboard[activeTrack].noOfBatsmanBatted++;
							match.teamLineUp[activeTrack][newBatsmanId].hasBatted = true;
							match.teamLineUp[activeTrack][newBatsmanId].batPosition = match.teamScoreboard[activeTrack].noOfBatsmanBatted;
							match.teamLineUp[activeTrack][newBatsmanId].status = "not out";
						}

						if (document.querySelector("#onWhichEnd_c").value == "keeperEnd") {
							match.onStrikeBatsman = newPickedBatsman;
						} else {
							match.onStrikeBatsman = match.nonStrikeBatsman;
							match.nonStrikeBatsman = newPickedBatsman;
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
};

window.dismiss = dismiss;
window.stumpedOut = stumpedOut;
window.caughtOut = caughtOut;
