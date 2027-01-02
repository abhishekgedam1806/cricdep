let getPlayerRoleBadge = (p) => {
	if (!p) return "";
	let badges = "";
	if (p.isCaptain) badges += ' <span class="badge-role-circle badge-c" title="Captain">C</span>';
	if (p.isViceCaptain) badges += ' <span class="badge-role-circle badge-vc" title="Vice Captain">VC</span>';
	if (p.isWicketKeeper) badges += ' <span class="badge-role-circle badge-wk" title="Wicket Keeper">WK</span>';
	return badges;
};

let getScoreboardPlayerAvatar = (p, defaultRole) => {
	if (!p) return "";
	let pName = p.name || "";
	let avatarSrc = (p.profile_image && p.profile_image.trim() !== '') ? p.profile_image : '';
	if (!avatarSrc) {
		try {
			let profiles = JSON.parse(localStorage.getItem("_playerProfiles") || "{}");
			if (profiles[pName] && profiles[pName].profile_image) {
				avatarSrc = profiles[pName].profile_image;
			}
		} catch (e) { }
	}
	if (!avatarSrc) {
		try {
			let u = JSON.parse(localStorage.getItem("user") || "{}");
			if (u && u.name && pName && u.name.trim().toLowerCase() === pName.trim().toLowerCase() && u.profile_image) {
				avatarSrc = u.profile_image;
			}
		} catch (e) { }
	}
	let fallback = (typeof window.getUniquePlayerAvatar === 'function')
		? window.getUniquePlayerAvatar(pName, p.role || defaultRole)
		: 'assets/images/avatars/player-default.webp';
	if (typeof window.cricResolvePlayerAvatar === 'function') {
		avatarSrc = window.cricResolvePlayerAvatar(avatarSrc, fallback);
	} else if (!avatarSrc) {
		avatarSrc = fallback;
	}

	return `<img src="${avatarSrc}" class="rounded-circle me-1" style="width:20px;height:20px;object-fit:cover;vertical-align:middle;display:inline-block;border:1px solid rgba(0,0,0,0.08);" onerror="this.onerror=null;this.src='${fallback}';">`;
};

window.goToMatchSummary = () => {
	let match = JSON.parse(localStorage.getItem("match") || "{}");
	let matchId = match ? (match.dbMatchId || null) : null;
	if (typeof teamFullCard === 'function') {
		teamFullCard({ track: 0, id: matchId });
	} else if (typeof view === 'function') {
		view("scorecard.html", loadFullScorecard, { track: 0, id: matchId });
	}
};

let getBallsPerOver = (match) => {
	let raw = match ? (match.ballsPerOver !== undefined ? match.ballsPerOver : (match.rules && match.rules.ballsPerOver)) : 6;
	let v = parseInt(raw, 10);
	return (!isNaN(v) && v >= 1) ? v : 6;
};

let formatOversFromBalls = (balls, ballsPerOver = 6) => {
	let b = Math.max(0, parseInt(balls, 10) || 0);
	let bpo = Math.max(1, parseInt(ballsPerOver, 10) || 6);
	return `${Math.floor(b / bpo)}.${b % bpo}`;
};

let getMatchWideRuns = (match) => {
	let v = (match && match.rules && match.rules.wideRuns !== undefined) ? parseInt(match.rules.wideRuns, 10) : 1;
	return (!isNaN(v) && v >= 0) ? v : 1;
};

let getMatchNoBallRuns = (match) => {
	let r = match && match.rules;
	if (!r) return 1;
	let raw = r.noBallRuns !== undefined ? r.noBallRuns : r.noballRuns;
	let v = raw !== undefined ? parseInt(raw, 10) : 1;
	return (!isNaN(v) && v >= 0) ? v : 1;
};

let getCurOverBallRuns = (ballVal, match) => {
	let s = String(ballVal).toLowerCase();
	let numMatch = s.match(/\d+/);
	let num = numMatch ? parseInt(numMatch[0], 10) : 0;
	if (s.includes("wd")) return getMatchWideRuns(match) + num;
	if (s.includes("nb")) return getMatchNoBallRuns(match) + num;
	return num;
};

window.getMatchBallsPerOver = getBallsPerOver;
window.formatOversFromBalls = formatOversFromBalls;
window.getMatchWideRuns = getMatchWideRuns;
window.getMatchNoBallRuns = getMatchNoBallRuns;

window.getMatchTeamPlayerCount = (match, track) => {
	if (!match) return 11;
	let idx = (track === 0 || track === 1) ? track : (match.batting == match.teams?.[0] ? 0 : 1);
	let lineup = (match.teamLineUp && Array.isArray(match.teamLineUp[idx])) ? match.teamLineUp[idx] : [];
	if (lineup.length >= 2) return lineup.length;
	let n = parseInt(match.noOfPlayers, 10);
	return (!isNaN(n) && n >= 2) ? n : 11;
};

window.isBattingTeamAllOut = (match, track) => {
	if (!match || !match.teamScoreboard) return false;
	let idx = (track === 0 || track === 1) ? track : (match.batting == match.teams?.[0] ? 0 : 1);
	let sb = match.teamScoreboard[idx] || {};
	let wickets = parseInt(sb.wicketFall, 10) || 0;
	let totalPlayers = window.getMatchTeamPlayerCount(match, idx);
	if ((wickets + 1) >= totalPlayers) return true;
	let lineup = (match.teamLineUp && Array.isArray(match.teamLineUp[idx])) ? match.teamLineUp[idx] : [];
	if (lineup.length >= 2) {
		let notOutCount = lineup.filter(p => p && !p.gotOut && !p.retiredHurt).length;
		if (notOutCount <= 1) return true;
	}
	return false;
};

let getVerdict = () => {
	// returns one of four three integers
	// 1 = first innings running
	// 2 = first innings ends
	// 3 = second innings running
	// 4 = second innings ends
	let match = JSON.parse(localStorage.getItem("match"));
	let bpo = getBallsPerOver(match);
	let track = match.batting == match.teams[0] ? 0 : 1;
	let firstInningsOver = false;
	let crr = (
		(match.teamScoreboard[track].totalRunScored /
			match.teamScoreboard[track].ballsPlayed) *
		bpo
	).toFixed(2);
	if (match.teamScoreboard[track].ballsPlayed == 0) {
		crr = "0.00";
	}

	window.openMatchEndedBS = function (msg, isAb) {
		let sheetEl = document.querySelector("#match-ended-bs");
		let overlayEl = document.querySelector("#match-ended-bs-overlay");
		if (!sheetEl) return;

		let match = JSON.parse(localStorage.getItem("match")) || {};
		let resultTextEl = document.querySelector("#match-ended-result-text");
		if (resultTextEl) {
			const vMsg = msg || match.verdict || "Match Completed";
			resultTextEl.innerHTML = window.formatMatchVerdictHighlight ? window.formatMatchVerdictHighlight(vMsg) : vMsg;
		}

		let t1Name = (match.teams && match.teams[0]) ? match.teams[0] : "Team 1";
		let t2Name = (match.teams && match.teams[1]) ? match.teams[1] : "Team 2";

		let sb0 = (match.teamScoreboard && match.teamScoreboard[0]) ? match.teamScoreboard[0] : {};
		let sb1 = (match.teamScoreboard && match.teamScoreboard[1]) ? match.teamScoreboard[1] : {};

		let bpoEnd = getBallsPerOver(match);
		let b0 = sb0.ballsPlayed || 0;
		let ov0 = formatOversFromBalls(b0, bpoEnd);
		let b1 = sb1.ballsPlayed || 0;
		let ov1 = formatOversFromBalls(b1, bpoEnd);

		let elT1N = document.querySelector("#me-team1-name");
		let elT1R = document.querySelector("#me-team1-r");
		let elT1W = document.querySelector("#me-team1-w");
		let elT1O = document.querySelector("#me-team1-o");

		let elT2N = document.querySelector("#me-team2-name");
		let elT2R = document.querySelector("#me-team2-r");
		let elT2W = document.querySelector("#me-team2-w");
		let elT2O = document.querySelector("#me-team2-o");

		if (elT1N) elT1N.textContent = t1Name;
		if (elT1R) elT1R.textContent = sb0.totalRunScored || 0;
		if (elT1W) elT1W.textContent = sb0.wicketFall || 0;
		if (elT1O) elT1O.textContent = ov0;

		if (elT2N) elT2N.textContent = t2Name;
		if (elT2R) elT2R.textContent = sb1.totalRunScored || 0;
		if (elT2W) elT2W.textContent = sb1.wicketFall || 0;
		if (elT2O) elT2O.textContent = ov1;

		let subtextEl = document.querySelector("#match-ended-subtext");
		let subtitleEl = document.querySelector("#me-subtitle");
		let titleEl = document.querySelector("#me-title");
		let viewBtnEl = document.querySelector("#match-ended-view-btn");

		if (isAb) {
			if (titleEl) titleEl.textContent = "Match Abandoned";
			if (subtitleEl) { subtitleEl.textContent = "No Result"; subtitleEl.style.color = "#64748B"; }
			if (subtextEl) subtextEl.textContent = "Match concluded with No Result.";
			if (viewBtnEl) {
				viewBtnEl.style.background = "#64748B";
				viewBtnEl.innerHTML = `View Match Summary`;
			}
		} else {
			if (titleEl) titleEl.textContent = "Match result";
			if (subtitleEl) { subtitleEl.textContent = "Match completed"; subtitleEl.style.color = "#006837"; }
			if (subtextEl) subtextEl.textContent = "Player of the Match and awards are ready";
			if (viewBtnEl) {
				viewBtnEl.style.background = "#0F9D58";
				viewBtnEl.innerHTML = `<span style="font-size:15px;">☆</span> View Player of the Match and summary`;
			}
		}

		let soBtnEl = document.querySelector("#match-ended-superover-btn");
		if (soBtnEl) {
			let verdictCheck = String(msg || match.verdict || "").toLowerCase();
			let scoresEqual = Number(sb0.totalRunScored || 0) === Number(sb1.totalRunScored || 0);
			let isTie = !isAb && scoresEqual && verdictCheck.includes("match tied") && !(match.superOver && match.superOver.winner);
			soBtnEl.style.setProperty("display", isTie ? "flex" : "none", "important");
			soBtnEl.classList.toggle("d-none", !isTie);
			soBtnEl.hidden = !isTie;
			if (isTie) {
				if (titleEl) titleEl.textContent = "Match Tied!";
				if (subtitleEl) { subtitleEl.textContent = "Super Over Available"; subtitleEl.style.color = "#F28C28"; }
			}
		}

		if (overlayEl) overlayEl.classList.add("open");
		sheetEl.classList.add("open");
	};

	window.closeMatchEndedBS = function () {
		try {
			let curM = JSON.parse(localStorage.getItem("match"));
			if (curM) {
				curM.matchEndAcknowledged = true;
				localStorage.setItem("match", JSON.stringify(curM));
			}
		} catch (e) { }
		let sheetEl = document.querySelector("#match-ended-bs");
		let overlayEl = document.querySelector("#match-ended-bs-overlay");
		if (sheetEl) sheetEl.classList.remove("open");
		if (overlayEl) overlayEl.classList.remove("open");
	};

	let showMatchEndedModal = (msg) => {
		try {
			let curM = JSON.parse(localStorage.getItem("match"));
			if (curM && (curM.matchEndAcknowledged || (curM.status === "completed" && curM.isFinalizedLocally))) {
				return;
			}
		} catch (e) { }
		setTimeout(() => {
			try {
				let curM = JSON.parse(localStorage.getItem("match"));
				if (curM && (curM.matchEndAcknowledged || (curM.status === "completed" && curM.isFinalizedLocally))) {
					return;
				}
			} catch (e) { }
			window.openMatchEndedBS(msg, false);
		}, 300);
	};

	match.verdictFlag = 1;
	if (!(match.isFinalizedLocally || match.status === "completed" || match.status === "finalized")) {
		match.matchEndAcknowledged = false;
	}
	// first innings
	if (match.runningInnings == 0 || match.runningInnings === undefined || match.runningInnings === null) {
		match.runningInnings = 0;
		match.verdict = "First innings in progress";
		let prevMsg = "";
		if (
			// if all out
			window.isBattingTeamAllOut(match, track)
		) {
			firstInningsOver = true;
			prevMsg = `All out<br>${match.lastWicketFallMessage}`;
		} else if (
			// if over is completed
			match.noOfOvers * bpo ==
			match.teamScoreboard[track].ballsPlayed
		) {
			firstInningsOver = true;
			prevMsg = `${match.noOfOvers} over is completed<br>`;
		}
		if (firstInningsOver) {
			match.verdictFlag = 2;
			match.verdict = "First innings complete";
			let simEl = document.querySelector("#second-innings-modal");
			if (simEl && window.bootstrap?.Modal) {
				(bootstrap.Modal.getInstance(simEl) || new bootstrap.Modal(simEl)).show();
			}

			// Legacy hidden field (keep for backward compat)
			let legacyMsg = document.querySelector("#second-innings-message");
			if (legacyMsg) legacyMsg.innerHTML = `${prevMsg}<br>${match.batting} - ${match.teamScoreboard[track].totalRunScored}/${match.teamScoreboard[track].wicketFall}<br>${match.fielding} Needs ${match.teamScoreboard[track].totalRunScored + 1} runs to win from ${match.noOfOvers} overs at ${((match.teamScoreboard[track].totalRunScored + 1) / match.noOfOvers).toFixed(2)} RPO`;

			// Populate new CricHeroes-style UI elements
			let sb = match.teamScoreboard[track];
			let runs = sb.totalRunScored || 0;
			let wickets = sb.wicketFall || 0;
			let balls = sb.ballsPlayed || 0;
			let overs = formatOversFromBalls(balls, bpo);
			let rr = balls > 0 ? ((runs / balls) * bpo).toFixed(2) : '0.00';
			let target = runs + 1;
			let reqRPO = match.noOfOvers > 0 ? (target / match.noOfOvers).toFixed(2) : '0.00';

			let siTeam = document.querySelector('#si-batting-team');
			let siScore = document.querySelector('#si-batting-score');
			let siTarget = document.querySelector('#si-target-text');
			let siRpo = document.querySelector('#si-rpo-text');
			let siOvers = document.querySelector('#si-overs-val');
			let siWickets = document.querySelector('#si-wickets-val');
			let siRR = document.querySelector('#si-rr-val');

			if (siTeam) siTeam.textContent = match.batting || 'Team';
			if (siScore) siScore.textContent = `${runs}/${wickets}`;
			if (siTarget) siTarget.textContent = `${match.fielding || 'Team 2'} needs ${target} runs to win`;
			if (siRpo) siRpo.textContent = `${match.noOfOvers} overs • ${reqRPO} RPO required`;
			if (siOvers) siOvers.textContent = overs;
			if (siWickets) siWickets.textContent = wickets;
			if (siRR) siRR.textContent = rr;

			let proceedAction = () => {
				console.log("proceed clicked – starting 2nd innings");
				try {
					let modalEl = document.querySelector("#second-innings-modal");
					if (modalEl) {
						let mInstance = bootstrap.Modal.getInstance(modalEl);
						if (mInstance) mInstance.hide();
					}
				} catch (e) { }
				document.querySelectorAll(".modal-backdrop").forEach(b => b.remove());
				document.body.classList.remove("modal-open");
				document.body.style.overflow = "";
				document.body.style.paddingRight = "";

				match.runningInnings = 1;
				match.pendingNewBatter = false;
				try { const _sb = document.getElementById("setnewBatsman"); if (_sb) _sb.onclick = null; } catch (e) { }
				[match.batting, match.fielding] = [match.fielding, match.batting];
				match.onStrikeBatsman = "";
				match.nonStrikeBatsman = "";
				match.onStrikeBowler = "";
				match.lastBowler = "";
				match.isFreeHit = false;

				// Determine the new batting team index AFTER the swap
				let newTrack = match.batting == match.teams[0] ? 0 : 1;

				// Dynamically set noOfPlayers to match the new batting team's actual XI size
				match.noOfPlayers = window.getMatchTeamPlayerCount(match, newTrack);

				// Reset the new batting team's scoreboard for 2nd innings
				if (!match.teamScoreboard[newTrack]) match.teamScoreboard[newTrack] = {};
				match.teamScoreboard[newTrack].runsFromBat = 0;
				match.teamScoreboard[newTrack].runsFromExtras = 0;
				match.teamScoreboard[newTrack].totalRunScored = 0;
				match.teamScoreboard[newTrack].retiredHurt = 0;
				match.teamScoreboard[newTrack].wicketFall = 0;
				match.teamScoreboard[newTrack].ballsPlayed = 0;
				match.teamScoreboard[newTrack].curOver = [];
				match.teamScoreboard[newTrack].completedOversRuns = [];
				match.teamScoreboard[newTrack].noOfBatsmanBatted = 0;
				match.teamScoreboard[newTrack].noOfBowlerBowled = 0;
				match.teamScoreboard[newTrack].currentPartnership = { runs: 0, balls: 0, batsmen: [] };
				match.teamScoreboard[newTrack].partnerships = match.teamScoreboard[newTrack].partnerships || [];

				// Reset the new bowling team's (1-newTrack) over tracking
				if (!match.teamScoreboard[1 - newTrack]) match.teamScoreboard[1 - newTrack] = {};
				match.teamScoreboard[1 - newTrack].curOver = [];
				match.teamScoreboard[1 - newTrack].completedOversRuns = match.teamScoreboard[1 - newTrack].completedOversRuns || [];
				match.teamScoreboard[1 - newTrack].noOfBowlerBowled = 0;

				// Reset all player hasBatted/hasBowled flags for 2nd innings batters (new batting team)
				match.teamLineUp[newTrack].forEach(p => {
					p.hasBatted = false;
					p.batPosition = 12;
					p.status = "yet to bat";
					p.gotOut = false;
					p.runScored = 0;
					p.ballFaced = 0;
					p.ballDotted = 0;
					p.fourHitted = 0;
					p.sixHitted = 0;
				});

				// Reset bowler stats for the new bowling team
				match.teamLineUp[1 - newTrack].forEach(p => {
					p.hasBowled = false;
					p.bowlPosition = 12;
					p.ballBowled = 0;
					p.runGiven = 0;
					p.dotGiven = 0;
					p.maidenGiven = 0;
					p.fourConsidered = 0;
					p.sixConsidered = 0;
					p.wideGiven = 0;
					p.noBallGiven = 0;
					p.wicketTaken = 0;
				});

				localStorage.setItem("match", JSON.stringify(match));
				syncMatchToDb();
				for (let yy of document.querySelectorAll(".score-counter")) {
					yy.classList.add("d-none");
				}
				view("openers.html", setDomOpeners);
			};

			window.proceedToSecondInnings = proceedAction;
			let proceedBtn = document.querySelector("#proceed");
			if (proceedBtn) proceedBtn.onclick = proceedAction;
		}
	}

	// second innings
	else if (match.runningInnings == 1) {
		match.verdictFlag = 3;
		console.log("second");
		// match running = wickets in hand and balls remaining
		// match ended = all out or ball is over
		// match results with wickets in hand and balls remaining
		let effectiveParScore = (match.revisedTarget && parseInt(match.revisedTarget) > 0)
			? (parseInt(match.revisedTarget) - 1)
			: match.teamScoreboard[1 - track].totalRunScored;
		let runsNeeded =
			effectiveParScore -
			match.teamScoreboard[track].totalRunScored +
			1;
		let remBowls =
			match.noOfOvers * bpo - match.teamScoreboard[track].ballsPlayed;
		let rr = remBowls > 0 ? ((runsNeeded / remBowls) * bpo).toFixed(2) : "0.00";

		if (
			match.teamScoreboard[track].totalRunScored ==
			effectiveParScore
		) {
			// score level, 2 possibilities either score level if match running or match tied if match ended
			if (
				!window.isBattingTeamAllOut(match, track) &&
				remBowls > 0
			) {
				//match running
				match.verdict = `current rate: ${crr} | score is level, needs 1 run from ${remBowls} balls | required rate: ${rr}`;
			} else if (
				window.isBattingTeamAllOut(match, track) ||
				remBowls == 0
			) {
				// All out or balls over
				match.verdictFlag = 4;
				for (let yy of document.querySelectorAll(".score-counter")) {
					yy.classList.add("d-none");
				}
				if (match.superOver && match.superOver.winner) {
					if (!String(match.verdict || "").toLowerCase().includes("super over")) {
						let i1 = match.superOver.inn1 || { runs: 0, wickets: 0 };
						let i2 = match.superOver.inn2 || { runs: 0, wickets: 0 };
						match.verdict = `${match.superOver.winner} won via Super Over (${i1.runs}/${i1.wickets} vs ${i2.runs}/${i2.wickets})`;
					}
				} else {
					match.verdict = "Match tied";
					showMatchEndedModal(match.verdict);
				}
			}
		} else if (
			match.teamScoreboard[track].totalRunScored <
			effectiveParScore
		) {
			// runs needed, two possibilities, either lose or to fillup target
			if (
				window.isBattingTeamAllOut(match, track) ||
				remBowls == 0
			) {
				match.verdictFlag = 4;
				match.verdict = `${match.fielding} won by ${runsNeeded - 1} runs`;
				for (let yy of document.querySelectorAll(".score-counter")) {
					yy.classList.add("d-none");
				}
				showMatchEndedModal(match.verdict);
			} else if (
				!window.isBattingTeamAllOut(match, track) &&
				remBowls > 0
			) {
				match.verdict = `current rate: ${crr} | needs ${runsNeeded} runs from ${remBowls} balls | required rate: ${rr}`;
			}
		} else if (
			match.teamScoreboard[track].totalRunScored >
			match.teamScoreboard[1 - track].totalRunScored
		) {
			// team batting second wins
			match.verdictFlag = 4;
			let activePlayers = window.getMatchTeamPlayerCount(match, track);
			let wktsRem = Math.max(1, activePlayers - 1 - match.teamScoreboard[track].wicketFall);
			match.verdict = `${match.batting} won by ${wktsRem} ${wktsRem === 1 ? 'wicket' : 'wickets'} with ${remBowls} ${remBowls === 1 ? 'ball' : 'balls'} remaining.`;
			for (let yy of document.querySelectorAll(".score-counter")) {
				yy.classList.add("d-none");
			}
			showMatchEndedModal(match.verdict);
		}
	}
	document.querySelector("#verdict").innerHTML = window.formatMatchVerdictHighlight
		? window.formatMatchVerdictHighlight(match.verdict)
		: match.verdict;
	const endedBanner = document.getElementById("match-ended-banner");
	const endedBannerVerdict = document.getElementById("match-ended-banner-verdict");
	const isMatchEndedState = match.verdictFlag == 4 || match.status === "completed" || match.status === "finalized" || match.status === "abandoned";
	if (endedBanner) {
		endedBanner.classList.toggle("d-none", !isMatchEndedState);
		if (endedBannerVerdict && isMatchEndedState) {
			const vBanner = match.verdict || "Match has ended";
			endedBannerVerdict.innerHTML = window.formatMatchVerdictHighlight ? window.formatMatchVerdictHighlight(vBanner) : vBanner;
		}
	}
	if (isMatchEndedState) {
		document.querySelectorAll(".score-counter").forEach(yy => yy.classList.add("d-none"));
	}
	localStorage.setItem("match", JSON.stringify(match));
};

window.loadScore = () => {
	let match = JSON.parse(localStorage.getItem("match"));
	if (!match || !match.teamLineUp) return;
	let bpo = getBallsPerOver(match);

	if (match.runningInnings === undefined || match.runningInnings === null) {
		match.runningInnings = 0;
	}

	// Self-healing: ensure all players in active lineups have initialized numerical cricket stats
	[0, 1].forEach(t => {
		if (match.teamLineUp && Array.isArray(match.teamLineUp[t])) {
			match.teamLineUp[t].forEach(p => {
				if (!p) return;
				if (p.runScored === undefined || p.runScored === null) p.runScored = 0;
				if (p.ballFaced === undefined || p.ballFaced === null) p.ballFaced = 0;
				if (p.ballDotted === undefined || p.ballDotted === null) p.ballDotted = 0;
				if (p.fourHitted === undefined || p.fourHitted === null) p.fourHitted = 0;
				if (p.sixHitted === undefined || p.sixHitted === null) p.sixHitted = 0;
				if (p.ballBowled === undefined || p.ballBowled === null) p.ballBowled = 0;
				if (p.runGiven === undefined || p.runGiven === null) p.runGiven = 0;
				if (p.dotGiven === undefined || p.dotGiven === null) p.dotGiven = 0;
				if (p.maidenGiven === undefined || p.maidenGiven === null) p.maidenGiven = 0;
				if (p.fourConsidered === undefined || p.fourConsidered === null) p.fourConsidered = 0;
				if (p.sixConsidered === undefined || p.sixConsidered === null) p.sixConsidered = 0;
				if (p.wideGiven === undefined || p.wideGiven === null) p.wideGiven = 0;
				if (p.noBallGiven === undefined || p.noBallGiven === null) p.noBallGiven = 0;
				if (p.wicketTaken === undefined || p.wicketTaken === null) p.wicketTaken = 0;
			});
		}
	});

	let track = match.batting == match.teams[0] ? 0 : 1;

	let batsmanId1 = (match.teamLineUp[track] || []).findIndex(
		(playerObj) => playerObj && playerObj.name == match.onStrikeBatsman
	);
	let batsmanId2 = (match.teamLineUp[track] || []).findIndex(
		(playerObj) => playerObj && playerObj.name == match.nonStrikeBatsman
	);
	let bowlerTrack = 1 - track;
	let bowlerId = match.teamLineUp[bowlerTrack].findIndex(
		(playerObj) => playerObj && playerObj.name && match.onStrikeBowler && playerObj.name.trim().toLowerCase() === match.onStrikeBowler.trim().toLowerCase()
	);
	if (bowlerId === -1 && match.onStrikeBowler && match.onStrikeBowler.trim() !== '') {
		let altTrack = track;
		let altId = match.teamLineUp[altTrack].findIndex(
			(playerObj) => playerObj && playerObj.name && playerObj.name.trim().toLowerCase() === match.onStrikeBowler.trim().toLowerCase()
		);
		if (altId !== -1) {
			bowlerTrack = altTrack;
			bowlerId = altId;
		}
	}

	let displaybatsman1 = "";
	let displaybatsman2 = "";
	let displayBowler = "";

	let showNewBatsmanModal = false;
	let showNewBowlerModal = false;

	// Calculate strike rates
	let batsmanOneStrikeRate = "0.00";
	let batsmanTwoStrikeRate = "0.00";
	let bowler_economy = "0.00";

	if (batsmanId1 !== -1) {
		let batsman1 = match.teamLineUp[track][batsmanId1];
		match.teamLineUp[track][batsmanId1].hasBatted = true;
		batsmanOneStrikeRate = batsman1.ballFaced > 0 ? ((batsman1.runScored * 100) / batsman1.ballFaced).toFixed(2) : "0.00";

		// Table row for play.html
		displaybatsman1 = `<tr>
			<td class="ph-td-l">${batsman1.name}${getPlayerRoleBadge(batsman1)}<span class="striker-indicator-star" style="color:#ef4444;font-size:10px;margin-left:4px;">★</span></td>
			<td class="ph-td-c">${batsman1.runScored ?? 0}</td>
			<td class="ph-td-c">${batsman1.ballFaced ?? 0}</td>
			<td class="ph-td-c">${batsman1.fourHitted ?? 0}</td>
			<td class="ph-td-c">${batsman1.sixHitted ?? 0}</td>
			<td class="ph-td-r">${batsmanOneStrikeRate}</td>
		</tr>`;
	} else {
		displaybatsman1 = `<tr><td class="ph-td-l ph-sel">Select Striker*</td><td class="ph-td-c" colspan="5">—</td></tr>`;
		if (!match.verdict || (!match.verdict.includes("won") && !match.verdict.includes("tied"))) {
			showNewBatsmanModal = true;
		}
	}

	if (batsmanId2 !== -1) {
		let batsman2 = match.teamLineUp[track][batsmanId2];
		match.teamLineUp[track][batsmanId2].hasBatted = true;
		batsmanTwoStrikeRate = (batsman2.ballFaced || 0) > 0 ? (((batsman2.runScored || 0) * 100) / batsman2.ballFaced).toFixed(2) : "0.00";

		// Table row for play.html
		displaybatsman2 = `<tr>
			<td class="ph-td-l">${batsman2.name}${getPlayerRoleBadge(batsman2)}</td>
			<td class="ph-td-c">${batsman2.runScored ?? 0}</td>
			<td class="ph-td-c">${batsman2.ballFaced ?? 0}</td>
			<td class="text-center">${batsman2.fourHitted ?? 0}</td>
			<td class="text-center">${batsman2.sixHitted ?? 0}</td>
			<td class="ph-td-r">${batsmanTwoStrikeRate}</td>
		</tr>`;
	} else {
		displaybatsman2 = `<tr><td class="ph-td-l ph-sel">Select Non-Striker</td><td class="ph-td-c" colspan="5">—</td></tr>`;
		if (batsmanId1 !== -1 && (!match.verdict || (!match.verdict.includes("won") && !match.verdict.includes("tied")))) {
			showNewBatsmanModal = true;
		}
	}

	if (bowlerId !== -1) {
		let bowler = match.teamLineUp[bowlerTrack][bowlerId];
		match.teamLineUp[bowlerTrack][bowlerId].hasBowled = true;
		bowler_economy = (bowler.ballBowled || 0) > 0 ? (((bowler.runGiven || 0) * bpo) / bowler.ballBowled).toFixed(2) : "0.00";
		let curSide = (match.bowlerSides && match.bowlerSides[bowler.name]) || match.bowlingSide || 'Over the Wicket';
		let sideCode = curSide === 'Round the Wicket' ? 'RTW' : (curSide === 'Between the Wicket' ? 'BTW' : 'OTW');
		let sideBtn = !window._isSpectatorMode
			? `<button type="button" class="ph-bowl-side-pill" title="${curSide} (tap to change)" onclick="event.stopPropagation();if(typeof window.openBowlingSideBS==='function')window.openBowlingSideBS();">${sideCode}</button>`
			: `<span class="ph-bowl-side-pill" title="${curSide}" style="cursor:default;">${sideCode}</span>`;

		// Table row for play.html
		displayBowler = `<tr>
			<td class="ph-td-l">${bowler.name}${getPlayerRoleBadge(bowler)}${typeof window.getCurrentBowlerBallIcon === 'function' ? window.getCurrentBowlerBallIcon(match, bowler.name) : ''}${sideBtn}</td>
			<td class="ph-td-c">${formatOversFromBalls(bowler.ballBowled || 0, bpo)}</td>
			<td class="ph-td-c">${bowler.runGiven ?? 0}</td>
			<td class="ph-td-c">${bowler.maidenGiven ?? 0}</td>
			<td class="ph-td-c">${bowler.wicketTaken ?? 0}</td>
			<td class="ph-td-r">${bowler_economy}</td>
		</tr>`;
	} else {
		displayBowler = `<tr><td class="ph-td-l ph-sel" style="cursor:pointer;" onclick="if(typeof window.openPremiumBowlerSheet==='function')window.openPremiumBowlerSheet();else if(typeof window.newBowler==='function')window.newBowler();"><i class="fas fa-plus-circle me-1"></i>Select Bowler</td><td class="ph-td-c" colspan="5">—</td></tr>`;
		let overModalEl = document.getElementById('over-complete-modal');
		let overBsEl = document.getElementById('over-complete-bs');
		let isOverModalActive = window._isOverCompleteModalOpen || (overBsEl && overBsEl.classList.contains('open')) || (overModalEl && (overModalEl.classList.contains('show') || overModalEl.style.display === 'block'));
		let activeBallsPlayed = parseInt(match.teamScoreboard?.[track]?.ballsPlayed, 10) || 0;
		let completedOverNeedsSummary = activeBallsPlayed > 0 && activeBallsPlayed % bpo === 0 && !window._allowBowlerPickerAfterOverSummary;
		if (!window._isSpectatorMode && !isOverModalActive && !completedOverNeedsSummary && (!match.verdict || (!match.verdict.includes("won") && !match.verdict.includes("tied")))) {
			if (!match.onStrikeBowler || match.onStrikeBowler.trim() === '') {
				showNewBowlerModal = true;
			}
		}
	}

	// 1. Update Core UI elements (with safety checks for element existence)
	let teamNameEl = document.querySelector("#teamName");
	if (teamNameEl) teamNameEl.innerHTML = `${match.batting} - `;

	let scoreAndWicketEl = document.querySelector("#scoreAndWicket");
	if (scoreAndWicketEl) {
		scoreAndWicketEl.innerHTML = `${match.teamScoreboard[track].totalRunScored}/${match.teamScoreboard[track].wicketFall}`;
	}

	let showOverEl = document.querySelector("#showOver");
	if (showOverEl) {
		showOverEl.innerHTML = `Overs: ${formatOversFromBalls(match.teamScoreboard[track].ballsPlayed, bpo)} (${match.noOfOvers})`;
	}
	let b1El = document.querySelector("#batsman1");
	if (b1El) b1El.innerHTML = displaybatsman1;

	let b2El = document.querySelector("#batsman2");
	if (b2El) b2El.innerHTML = displaybatsman2;

	let bowlerEl = document.querySelector("#bowler");
	if (bowlerEl) bowlerEl.innerHTML = displayBowler;

	// Update compact CricHeroes-style edge-to-edge crease cards if present
	let ccStrikerEl = document.querySelector("#cc-striker-card");
	let ccNonStrikerEl = document.querySelector("#cc-nonstriker-card");
	let ccBowlerEl = document.querySelector("#cc-bowler-strip");

	if (ccStrikerEl) {
		if (batsmanId1 !== -1) {
			let b1 = match.teamLineUp[track][batsmanId1];
			let sr1 = b1.ballFaced > 0 ? Math.round((b1.runScored * 100) / b1.ballFaced) : 0;
			ccStrikerEl.innerHTML = `
				<div style="display:flex;align-items:center;gap:8px;min-width:0;">
					<span style="width:26px;height:26px;border-radius:50%;background:rgba(15,157,88,.12);color:#0F9D58;display:inline-flex;align-items:center;justify-content:center;font-size:11px;flex-shrink:0;"><i class="fas fa-arrow-right"></i></span>
					<div style="min-width:0;">
						<div style="font-size:12.5px;font-weight:800;color:#0F9D58;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${b1.name} <span style="color:#f59e0b;">★</span></div>
						<div style="font-size:12px;font-weight:800;color:#0f172a;">${b1.runScored ?? 0}<span style="font-weight:600;color:#64748b;font-size:11px;">(${b1.ballFaced ?? 0})</span> <span style="font-size:9.5px;font-weight:600;color:#94a3b8;margin-left:3px;">4s:${b1.fourHitted ?? 0} 6s:${b1.sixHitted ?? 0} SR:${sr1}</span></div>
					</div>
				</div>`;
		} else {
			ccStrikerEl.innerHTML = `<div onclick="event.stopPropagation();if(typeof window.openPremiumBatsmanSheet==='function')window.openPremiumBatsmanSheet();else if(typeof window.newBatsman==='function')window.newBatsman();" style="font-size:12px;font-weight:800;color:#1A73E8;"><i class="fas fa-plus-circle me-1"></i>Select Striker</div>`;
		}
	}

	if (ccNonStrikerEl) {
		if (batsmanId2 !== -1) {
			let b2 = match.teamLineUp[track][batsmanId2];
			let sr2 = (b2.ballFaced || 0) > 0 ? Math.round(((b2.runScored || 0) * 100) / b2.ballFaced) : 0;
			ccNonStrikerEl.innerHTML = `
				<div style="display:flex;align-items:center;gap:8px;min-width:0;">
					<span style="width:26px;height:26px;border-radius:50%;background:#f1f5f9;color:#64748b;display:inline-flex;align-items:center;justify-content:center;font-size:11px;flex-shrink:0;"><i class="fas fa-user"></i></span>
					<div style="min-width:0;">
						<div style="font-size:12.5px;font-weight:700;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${b2.name}</div>
						<div style="font-size:12px;font-weight:800;color:#0f172a;">${b2.runScored ?? 0}<span style="font-weight:600;color:#64748b;font-size:11px;">(${b2.ballFaced ?? 0})</span> <span style="font-size:9.5px;font-weight:600;color:#94a3b8;margin-left:3px;">4s:${b2.fourHitted ?? 0} 6s:${b2.sixHitted ?? 0} SR:${sr2}</span></div>
					</div>
				</div>`;
		} else {
			ccNonStrikerEl.innerHTML = `<div onclick="event.stopPropagation();if(typeof window.openPremiumBatsmanSheet==='function')window.openPremiumBatsmanSheet();else if(typeof window.newBatsman==='function')window.newBatsman();" style="font-size:12px;font-weight:800;color:#1A73E8;"><i class="fas fa-plus-circle me-1"></i>Select Non-Striker</div>`;
		}
	}

	if (ccBowlerEl) {
		if (bowlerId !== -1) {
			let bw = match.teamLineUp[bowlerTrack][bowlerId];
			let bOv = formatOversFromBalls(bw.ballBowled || 0, bpo);
			let bEco = (bw.ballBowled || 0) > 0 ? (((bw.runGiven || 0) * bpo) / bw.ballBowled).toFixed(2) : "0.00";
			let curSideStrip = (match.bowlerSides && match.bowlerSides[bw.name]) || match.bowlingSide || 'Over the Wicket';
			let sideCodeStrip = curSideStrip === 'Round the Wicket' ? 'RTW' : (curSideStrip === 'Between the Wicket' ? 'BTW' : 'OTW');
			ccBowlerEl.innerHTML = `
				<span style="display:inline-flex;align-items:center;gap:7px;min-width:0;">
					<i class="fas fa-baseball" style="color:#0F9D58;font-size:13px;"></i>
					<span style="font-size:12.5px;font-weight:800;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${bw.name}</span>
					<button type="button" class="ph-bowl-side-pill" title="${curSideStrip}" onclick="event.stopPropagation();if(typeof window.openBowlingSideBS==='function')window.openBowlingSideBS();">${sideCodeStrip}</button>
				</span>
				<span style="font-size:12px;font-weight:700;color:#334155;white-space:nowrap;">${bOv}-${bw.maidenGiven ?? 0}-${bw.runGiven ?? 0}-${bw.wicketTaken ?? 0} <span style="font-size:10.5px;color:#64748b;">(${bEco})</span></span>`;
		} else {
			ccBowlerEl.innerHTML = `<span style="font-size:12px;font-weight:800;color:#ea4335;"><i class="fas fa-plus-circle me-1"></i>Select Bowler</span><span style="font-size:11px;color:#94a3b8;">Tap to pick</span>`;
		}
	}

	// Populate team logos and titles
	let matchTitleEl = document.querySelector("#dash-match-title");
	if (matchTitleEl) matchTitleEl.innerText = match.title || "Live Match";

	let matchSubEl = document.querySelector("#dash-match-subtitle");
	if (matchSubEl) {
		let matchNum = match.matchNumber || (match.dbMatchId > 0 ? match.dbMatchId : 12);
		let tossWinner = match.tossWonBy || match.toss_winner || '';
		let tossDec = (match.tossDecision || match.toss_decision || '').toLowerCase();
		let tossText = tossWinner
			? ` • ${tossWinner} won the toss${tossDec ? ` & elected to ${tossDec}` : ''}`
			: '';
		matchSubEl.innerText = `Match ${matchNum}${tossText}`;
	}

	// Update Free Hit indicator badge
	let fhBadge = document.getElementById("freehit-indicator");
	if (fhBadge) {
		if (match.isFreeHit) {
			fhBadge.style.display = "flex";
		} else {
			fhBadge.style.display = "none";
		}
	}

	let getInitials = (name) => {
		if (typeof window.getTeamInitials === 'function') return window.getTeamInitials(name);
		if (!name) return "?";
		let words = String(name).trim().split(/\s+/).map(w => w.replace(/[^a-zA-Z0-9]/g, "")).filter(Boolean);
		if (words.length === 0) return String(name).trim().substring(0, 2).toUpperCase() || "?";
		if (words.length === 1) return words[0].substring(0, 2).toUpperCase();
		return (words[0][0] + words[words.length - 1][0]).toUpperCase();
	};

	let initials1 = getInitials(match.teams[0]);
	let initials2 = getInitials(match.teams[1]);

	let team1NameEl = document.querySelector("#team1-name-display");
	if (team1NameEl) team1NameEl.innerText = match.teams[0];

	let team2NameEl = document.querySelector("#team2-name-display");
	if (team2NameEl) team2NameEl.innerText = match.teams[1];

	// Helper to check valid custom logo
	let isValidLogo = (url) => {
		if (typeof window.isDefaultTeamLogo === 'function') return !window.isDefaultTeamLogo(url);
		return url && typeof url === 'string' && url.trim() !== '' &&
			!url.includes('unsplash.com') && !url.includes('placeholder') && !url.includes('placehold.co') &&
			!url.endsWith('logo.png') && !url.includes('default_team_logo.jpg');
	};

	// Fallback fetch if match.teamLogos is missing or empty
	if (!match.teamLogos || !match.teamLogos[0] || !match.teamLogos[1]) {
		match.teamLogos = match.teamLogos || ['', ''];
		let t1Name = match.teams ? match.teams[0] : '';
		let t2Name = match.teams ? match.teams[1] : '';
		if (t1Name || t2Name) {
			fetch(`app/api.php?action=get_team_logos&t1=${encodeURIComponent(t1Name)}&t2=${encodeURIComponent(t2Name)}`)
				.then(r => r.json())
				.then(res => {
					if (res.status === 'success' && res.data) {
						if (res.data[0] && (!match.teamLogos[0] || !isValidLogo(match.teamLogos[0]))) {
							match.teamLogos[0] = res.data[0];
							let l1 = document.querySelector("#team1-logo");
							let fb1 = document.querySelector("#team1-logo-fallback");
							if (l1) { l1.src = res.data[0]; l1.classList.remove("d-none"); }
							if (fb1) fb1.classList.add("d-none");
						}
						if (res.data[1] && (!match.teamLogos[1] || !isValidLogo(match.teamLogos[1]))) {
							match.teamLogos[1] = res.data[1];
							let l2 = document.querySelector("#team2-logo");
							let fb2 = document.querySelector("#team2-logo-fallback");
							if (l2) { l2.src = res.data[1]; l2.classList.remove("d-none"); }
							if (fb2) fb2.classList.add("d-none");
						}
						localStorage.setItem("match", JSON.stringify(match));
					}
				}).catch(e => { });
		}
	}

	let getFallbackColor = (name, idx) => (typeof window.getTeamBadgeColor === 'function')
		? window.getTeamBadgeColor(name, '')
		: (idx === 0 ? '#0F9D58' : '#1D4ED8');

	// Team 1 Logo / Fallback
	let logo1 = document.querySelector("#team1-logo");
	let fallback1 = document.querySelector("#team1-logo-fallback");
	if (fallback1) {
		fallback1.innerText = initials1;
		fallback1.style.background = getFallbackColor(match.teams[0], 0);
		fallback1.style.border = "2px solid #fff";
	}
	if (logo1) {
		logo1.onerror = function () {
			this.classList.add("d-none");
			if (fallback1) fallback1.classList.remove("d-none");
		};
	}

	let normPlayLogo = (u) => isValidLogo(u) ? u : "";
	if (match.teamLogos && isValidLogo(match.teamLogos[0])) {
		if (logo1) {
			logo1.src = normPlayLogo(match.teamLogos[0]);
			logo1.classList.remove("d-none");
		}
		if (fallback1) fallback1.classList.add("d-none");
	} else {
		if (logo1) logo1.classList.add("d-none");
		if (fallback1) fallback1.classList.remove("d-none");
	}

	// Team 2 Logo / Fallback
	let logo2 = document.querySelector("#team2-logo");
	let fallback2 = document.querySelector("#team2-logo-fallback");
	if (fallback2) {
		fallback2.innerText = initials2;
		fallback2.style.background = getFallbackColor(match.teams[1], 1);
		fallback2.style.border = "2px solid #fff";
	}
	if (logo2) {
		logo2.onerror = function () {
			this.classList.add("d-none");
			if (fallback2) fallback2.classList.remove("d-none");
		};
	}

	if (match.teamLogos && isValidLogo(match.teamLogos[1])) {
		if (logo2) {
			logo2.src = normPlayLogo(match.teamLogos[1]);
			logo2.classList.remove("d-none");
		}
		if (fallback2) fallback2.classList.add("d-none");
	} else {
		if (logo2) logo2.classList.add("d-none");
		if (fallback2) fallback2.classList.remove("d-none");
	}

	// Calculate and render CRR / RRR
	let crr = match.teamScoreboard[track].ballsPlayed > 0 ?
		((match.teamScoreboard[track].totalRunScored / match.teamScoreboard[track].ballsPlayed) * bpo).toFixed(2) : "0.00";

	let crrEl = document.querySelector("#val-crr");
	if (crrEl) crrEl.innerText = crr;

	let rrrEl = document.querySelector("#val-rrr");
	let rrrWrapper = document.querySelector("#rrr-display-wrapper");

	if (match.runningInnings == 1) {
		let targetVal = match.teamScoreboard[1 - track].totalRunScored + 1;
		let runsNeeded = targetVal - match.teamScoreboard[track].totalRunScored;
		let remBowls = match.noOfOvers * bpo - match.teamScoreboard[track].ballsPlayed;
		let rrr = remBowls > 0 ? ((runsNeeded / remBowls) * bpo).toFixed(2) : "0.00";

		if (rrrEl) rrrEl.innerText = rrr;
		if (rrrWrapper) rrrWrapper.classList.remove("d-none");

		// Innings 2 Batted Indication
		let teamBattedEl = document.querySelector("#teamBatted");
		if (teamBattedEl) teamBattedEl.classList.remove("d-none");
		let teamBattedScoreEl = document.querySelector("#teamBattedNameScoreWicket");
		if (teamBattedScoreEl) {
			teamBattedScoreEl.innerHTML = `${match.fielding} - ${match.teamScoreboard[1 - track].totalRunScored}/${match.teamScoreboard[1 - track].wicketFall} (${formatOversFromBalls(match.teamScoreboard[1 - track].ballsPlayed, bpo)})`;
		}
	} else {
		if (rrrWrapper) rrrWrapper.classList.add("d-none");
		let teamBattedEl = document.querySelector("#teamBatted");
		if (teamBattedEl) teamBattedEl.classList.add("d-none");
	}

	// 2. This Over Chips Timeline
	let overContainer = document.querySelector("#over");
	let overTotalEl = document.querySelector("#this-over-total");
	if (overContainer) {
		overContainer.innerHTML = "";
		let curOverList = match.teamScoreboard[track].curOver || [];
		if (curOverList.length === 0) {
			overContainer.innerHTML = `<span class="text-muted small" style="font-size: 11.5px;">Waiting for ball...</span>`;
			if (overTotalEl) overTotalEl.style.display = "none";
		} else {
			let overTotalRuns = 0;

			curOverList.forEach((j) => {
				overTotalRuns += getCurOverBallRuns(j, match);

				let chip = document.createElement("span");
				chip.className = "ball-outcome-chip";
				chip.innerText = j;
				let outcomeStr = String(j);
				let outcomeLower = outcomeStr.toLowerCase();

				// outcome styles
				if (outcomeLower.includes("w") && !outcomeLower.includes("wd")) {
					chip.classList.add("wicket");
				} else if (outcomeLower.includes("wd")) {
					chip.classList.add("wide");
				} else if (outcomeLower.includes("nb")) {
					chip.classList.add("noball");
				} else if (outcomeStr.includes("4")) {
					chip.classList.add("four");
				} else if (outcomeStr.includes("6")) {
					chip.classList.add("six");
				} else if (outcomeStr.includes("0")) {
					chip.classList.add("dot");
				} else {
					chip.classList.add("runs-123");
				}
				overContainer.appendChild(chip);
			});
			if (overTotalEl) {
				overTotalEl.innerText = `${overTotalRuns} =`;
				overTotalEl.style.display = "inline-flex";
			}
		}
	}

	// 3. Update Verdict and Situational status
	getVerdict();
	match = JSON.parse(localStorage.getItem("match"));
	let heroInningsLabel = document.querySelector("#hero-innings-label");
	if (heroInningsLabel) {
		const matchComplete = match.verdictFlag >= 4 || match.status === "completed" || match.status === "finalized";
		let inningsNo = Number(match.runningInnings || 0);
		heroInningsLabel.innerText = matchComplete ? "Result" : (inningsNo === 1 ? "2nd Innings" : "1st Innings");
	}

	let verdictCard = document.querySelector("#match-verdict-card");
	let verdictEl = document.querySelector("#verdict");
	if (verdictCard) {
		let isFirstInningsLive = Number(match.runningInnings || 0) === 0 && match.verdictFlag < 2;
		verdictCard.classList.toggle("d-none", isFirstInningsLive);
	}
	if (verdictEl) {
		if (match.runningInnings == 1 && match.verdictFlag < 4) {
			let targetVal = (match.revisedTarget && parseInt(match.revisedTarget) > 0)
				? parseInt(match.revisedTarget)
				: (match.teamScoreboard[1 - track].totalRunScored + 1);
			let runsNeeded = targetVal - match.teamScoreboard[track].totalRunScored;
			let remBowls = match.noOfOvers * bpo - match.teamScoreboard[track].ballsPlayed;
			let needText = `${match.batting} need ${runsNeeded} ${runsNeeded === 1 ? 'run' : 'runs'} in ${remBowls} ${remBowls === 1 ? 'ball' : 'balls'}`;
			verdictEl.innerHTML = window.formatMatchVerdictHighlight
				? window.formatMatchVerdictHighlight(needText)
				: `${match.batting} need <strong class="cd-hl-need-runs">${runsNeeded} runs</strong> in <strong class="cd-hl-need-balls">${remBowls} balls</strong>`;
			if (verdictCard) verdictCard.style.borderColor = "var(--live-red)";
		} else {
			verdictEl.innerHTML = window.formatMatchVerdictHighlight
				? window.formatMatchVerdictHighlight(match.verdict || "Match just started")
				: (match.verdict || "Match just started");
			if (verdictCard) {
				if (match.verdictFlag === 4) {
					verdictCard.style.borderColor = "#E2E8F0";
					verdictCard.style.background = "#F8FAFC";
					verdictEl.style.color = "#0F172A";
					let vHtml = window.formatMatchVerdictHighlight ? window.formatMatchVerdictHighlight(match.verdict) : match.verdict;
					verdictEl.innerHTML = `<div><strong>${vHtml}</strong></div>
						<div class="mt-2 text-center">
							<button type="button" class="btn btn-sm btn-success rounded-pill px-3 py-1.5 fw-bold shadow-sm" style="display: inline-flex; align-items: center; justify-content: center; gap: 5px;" onclick="goToMatchSummary()">
								<i class="fas fa-crown text-warning" aria-hidden="true" style="flex: 0 0 auto;"></i><span>View Player of the Match &amp; Awards</span>
							</button>
						</div>`;
				} else {
					verdictCard.style.borderColor = "var(--live-border)";
					verdictCard.style.background = "var(--live-surface)";
					verdictEl.style.color = "var(--live-text-primary)";
					verdictEl.innerHTML = match.verdict || "Match just started";
				}
			}
		}
	}

	// 4. Update Tabs content (Commentary, Scorecard, Info, Analytics)
	updateCommentaryTab(match, track);
	updateScorecardTab(match, window._dashScorecardTrack !== undefined ? window._dashScorecardTrack : track);
	updateAnalyticsTab(match, track);
	updateInfoTab(match, track);

	// Modal popups for next batter/bowler selection
	if (showNewBatsmanModal) {
		setTimeout(() => {
			let modalEl = document.querySelector("#new-batsman");
			if (modalEl) {
				let inst = bootstrap.Modal.getInstance(modalEl) || new bootstrap.Modal(modalEl);
				inst.show();

				let elevenOption = "";
				match.teamLineUp[track].forEach((e) => {
					if (!e.gotOut && e.name != match.onStrikeBatsman && e.name != match.nonStrikeBatsman) {
						elevenOption += `<option value="${e.name}">${e.name}</option>`;
					}
				});
				let selectEl = document.querySelector("#newBatsman");
				if (selectEl) selectEl.innerHTML = elevenOption;

				let setBtn = document.querySelector("#setnewBatsman");
				if (setBtn) {
					setBtn.onclick = () => {
						let newPickedBatsman = (document.querySelector("#newBatsman") || selectEl)?.value;
						if (newPickedBatsman) {
							let matchToUpdate = JSON.parse(localStorage.getItem("match") || "null");
							if (!matchToUpdate || !Array.isArray(matchToUpdate.teams)) return;
							let resolved = window.resolveAndMarkNewBatsman(matchToUpdate, newPickedBatsman);
							if (!resolved.ok) {
								alert("Selected batsman was not found in the active batting lineup.");
								return;
							}
							let activeTrack = resolved.track;
							let curBatsman1 = (matchToUpdate.teamLineUp[activeTrack] || []).findIndex(
								(p) => p && p.name == matchToUpdate.onStrikeBatsman && !p.gotOut
							);
							let targetField = (curBatsman1 === -1) ? "onStrikeBatsman" : "nonStrikeBatsman";
							matchToUpdate[targetField] = resolved.name;

							// Partnership tracking reset/restart
							matchToUpdate.teamScoreboard[activeTrack].currentPartnership = {
								runs: 0,
								balls: 0,
								batsmen: [matchToUpdate.onStrikeBatsman, matchToUpdate.nonStrikeBatsman]
							};

							setBtn.onclick = null;
							localStorage.setItem("match", JSON.stringify(matchToUpdate));
							if (typeof window.logNewBatterCommentary === 'function') window.logNewBatterCommentary(resolved.name, activeTrack);
							loadScore();
							overCompletionCheck();
						}
					};
				}
			}
		}, 100);
	}
	if (typeof updateUpcomingBatsmanUI === "function") {
		updateUpcomingBatsmanUI();
	}

	// ── Realtime Live Sync: Push every single ball/event to database for viewers ──
	let loggedUser = {};
	try { loggedUser = JSON.parse(localStorage.getItem("user") || "{}"); } catch (e) { }
	if (!window._isSpectatorMode && (typeof hasScoringPermission !== 'function' || hasScoringPermission(match, loggedUser))) {
		if (typeof window.syncMatchToDb === 'function') {
			window.syncMatchToDb();
		}
	} else if (window._isSpectatorMode && match.dbMatchId && !window._playLivePollInterval && typeof window.startPlayLivePolling === 'function') {
		window.startPlayLivePolling(match.dbMatchId);
	}
};

/* ==========================================================================
   Wagon Wheel deterministic renderer
   ========================================================================== */
function hashCode(str) {
	let hash = 0;
	for (let i = 0; i < str.length; i++) {
		hash = str.charCodeAt(i) + ((hash << 5) - hash);
	}
	return Math.abs(hash);
}

let renderWagonWheel = (match, track) => {
	let card = document.getElementById("wagon-wheel-card") || (document.getElementById("wagon-wheel-container") ? document.getElementById("wagon-wheel-container").closest('.ph-chart-card') : null);
	let container = document.getElementById("wagon-wheel-container");
	if (!container) return;

	let ww = match.wagonWheel || {};
	let isWwEnabled = Boolean(ww.boundary || ww.singles || ww.dotBall);

	let teamShots = [];
	let batsmen = (match.teamLineUp && match.teamLineUp[track]) || [];
	batsmen.forEach(b => {
		if (Array.isArray(b.shots) && b.shots.length > 0) {
			teamShots = teamShots.concat(b.shots);
		}
	});

	// If Wagon Wheel was completely turned off and no shots were tracked, hide card cleanly!
	if (!isWwEnabled && teamShots.length === 0) {
		if (card) card.style.display = "none";
		container.innerHTML = "";
		return;
	}

	// Show card when enabled or has shots
	if (card) card.style.display = "";

	if (container && typeof window.renderWagonWheelStatsCard === 'function') {
		if (teamShots.length === 0) {
			container.innerHTML = `
				<div style="text-align:center;padding:18px 10px;color:#64748b;font-size:12px;">
					<i class="fas fa-bullseye fa-2x mb-2" style="color:#94a3b8;display:block;"></i>
					<span style="font-weight:600;">Wagon Wheel Active</span>
					<p class="text-muted small mt-1 mb-0" style="font-size:11px;">Shot directions will appear here as boundaries or runs are recorded.</p>
				</div>`;
			return;
		}

		window.renderWagonWheelStatsCard(container, teamShots, "Score runs with Wagon Wheel enabled to see shot map.");

		// If partial tracking (e.g. only boundaries tracked, singles skipped), show a clear note so viewers know
		let totalRunsFromBat = (match.teamScoreboard && match.teamScoreboard[track] && match.teamScoreboard[track].runsFromBat) || 0;
		let shotsRuns = teamShots.reduce((sum, s) => sum + (parseInt(s.runs) || 0), 0);
		if (shotsRuns < totalRunsFromBat && !document.getElementById("ww-partial-note")) {
			let noteEl = document.createElement("div");
			noteEl.id = "ww-partial-note";
			noteEl.style.cssText = "font-size:10.5px;color:#94a3b8;text-align:center;margin-top:6px;font-weight:600;";
			noteEl.innerHTML = `<i class="fas fa-info-circle me-1" style="color:#0F9D58;"></i>Showing tracked shots only`;
			container.appendChild(noteEl);
		}
		return;
	}

	let linesContainer = document.querySelector("#wagon-shots-lines");
	if (!linesContainer) return;
	linesContainer.innerHTML = "";

	batsmen = match.teamLineUp[track] || [];
	batsmen.forEach((b) => {
		if (!b.hasBatted || b.runScored === 0) return;

		let fours = b.fourHitted || 0;
		let sixes = b.sixHitted || 0;
		let singles = Math.max(0, b.runScored - (fours * 4 + sixes * 6));

		let shotIndex = 0;
		for (let i = 0; i < fours; i++) {
			drawShotLine(linesContainer, b.name, "four", shotIndex++);
		}
		for (let i = 0; i < sixes; i++) {
			drawShotLine(linesContainer, b.name, "six", shotIndex++);
		}
		for (let i = 0; i < singles; i++) {
			drawShotLine(linesContainer, b.name, "single", shotIndex++);
		}
	});
};

let drawShotLine = (container, batsmanName, type, index) => {
	let angleSeed = hashCode(batsmanName + "_" + type + "_" + index);
	let angle = (angleSeed % 360) * Math.PI / 180;

	let dist = 50 + (angleSeed % 40);
	let strokeColor = "#9ca3af";
	let strokeWidth = "1.5";

	if (type === "four") {
		strokeColor = "var(--live-green)";
		strokeWidth = "2";
		dist = 88;
	} else if (type === "six") {
		strokeColor = "#8b5cf6";
		strokeWidth = "2.5";
		dist = 94;
	} else if (type === "single") {
		strokeColor = "var(--live-blue)";
		strokeWidth = "1.2";
		dist = 30 + (angleSeed % 35);
	}

	let x2 = 100 + Math.cos(angle) * dist;
	let y2 = 100 + Math.sin(angle) * dist;

	let line = document.createElementNS("http://www.w3.org/2000/svg", "line");
	line.setAttribute("x1", "100");
	line.setAttribute("y1", "100");
	line.setAttribute("x2", x2.toFixed(1));
	line.setAttribute("y2", y2.toFixed(1));
	line.setAttribute("stroke", strokeColor);
	line.setAttribute("stroke-width", strokeWidth);
	line.setAttribute("opacity", "0.85");
	container.appendChild(line);
};

/* ==========================================================================
   Manhattan over-by-over graph
   ========================================================================== */
let renderManhattan = (match, track) => {
	let svgEl = document.querySelector("#manhattan-svg");
	let barsContainer = document.querySelector("#manhattan-bars");
	let legendEl = document.querySelector("#manhattan-legend");
	if (!barsContainer || !svgEl) return;
	barsContainer.innerHTML = "";

	let ns = "http://www.w3.org/2000/svg";
	let mk = (tag, attrs) => {
		let el = document.createElementNS(ns, tag);
		for (let k in attrs) el.setAttribute(k, attrs[k]);
		return el;
	};

	let extractOverData = (sb) => {
		if (!sb) return { overs: [], wickets: [] };
		let completed = sb.completedOversRuns || [];
		let curList = sb.curOver || [];
		let overs = [...completed];
		if (curList.length > 0) {
			let curRuns = 0;
			curList.forEach(ball => {
				curRuns += getCurOverBallRuns(ball, match);
			});
			overs.push(curRuns);
		}
		let wickets = new Array(overs.length).fill(0);
		(sb.fallOfWickets || []).forEach(fow => {
			if (!fow || fow.over === undefined || fow.over === null) return;
			let parts = String(fow.over).split(".");
			let ov = parseInt(parts[0], 10) || 0;
			let bl = parseInt(parts[1], 10) || 0;
			let idx = (bl === 0 && ov > 0) ? ov - 1 : ov;
			if (idx >= 0 && idx < wickets.length) wickets[idx] += 1;
		});
		return { overs, wickets };
	};

	let d0 = extractOverData(match.teamScoreboard && match.teamScoreboard[0]);
	let d1 = extractOverData(match.teamScoreboard && match.teamScoreboard[1]);
	let has0 = d0.overs.length > 0;
	let has1 = d1.overs.length > 0;
	let dualMode = has0 && has1;
	let numOvers = Math.max(d0.overs.length, d1.overs.length);

	if (legendEl) {
		let t0Name = (match.teamScoreboard && match.teamScoreboard[0] && match.teamScoreboard[0].teamName) || (match.teamName && match.teamName[0]) || "Team 1";
		let t1Name = (match.teamScoreboard && match.teamScoreboard[1] && match.teamScoreboard[1].teamName) || (match.teamName && match.teamName[1]) || "Team 2";
		let legHtml = "";
		if (has0 || !has1) {
			legHtml += `<span style="display:inline-flex;align-items:center;gap:4px;color:#0f172a;"><span style="width:9px;height:9px;border-radius:3px;background:linear-gradient(180deg,#182228,#006837);display:inline-block;"></span>${t0Name}</span>`;
		}
		if (has1) {
			legHtml += `<span style="display:inline-flex;align-items:center;gap:4px;color:#0f172a;"><span style="width:9px;height:9px;border-radius:3px;background:linear-gradient(180deg,#1d242a,#64748b);display:inline-block;"></span>${t1Name}</span>`;
		}
		legHtml += `<span style="display:inline-flex;align-items:center;gap:3px;color:#64748b;"><span style="width:8px;height:8px;border-radius:50%;background:radial-gradient(circle at 35% 35%,#ef4444,#7f1d1d);display:inline-block;"></span>W</span>`;
		legendEl.innerHTML = legHtml;
	}

	if (numOvers === 0) {
		svgEl.setAttribute("viewBox", "0 0 340 120");
		svgEl.style.width = "100%";
		let emptyTxt = mk("text", { x: "170", y: "64", "text-anchor": "middle", fill: "#94a3b8", "font-size": "11", "font-weight": "600" });
		emptyTxt.textContent = "No overs bowled yet.";
		barsContainer.appendChild(emptyTxt);
		return;
	}

	// Calculate clean Y-axis scale
	let rawMax = Math.max(6, ...d0.overs, ...d1.overs);
	let step = rawMax <= 12 ? 2 : rawMax <= 24 ? 4 : rawMax <= 36 ? 6 : Math.ceil(rawMax / 6 / 5) * 5;
	let yMax = Math.ceil(rawMax / step) * step;

	let leftPad = 26;
	let topPad = 22;
	let chartBottom = 134;
	let chartH = chartBottom - topPad; // 112px
	let colWidth = dualMode ? 52 : 42;
	let svgWidth = Math.max(340, leftPad + 12 + numOvers * colWidth);
	let svgHeight = 185;

	svgEl.setAttribute("viewBox", `0 0 ${svgWidth} ${svgHeight}`);
	svgEl.style.width = svgWidth > 340 ? `${svgWidth}px` : "100%";

	// Gradients defs
	let defs = mk("defs", {});
	let g0 = mk("linearGradient", { id: "mh-grad-t0", x1: "0", y1: "0", x2: "0", y2: "1" });
	g0.appendChild(mk("stop", { offset: "0%", "stop-color": "#182228" }));
	g0.appendChild(mk("stop", { offset: "100%", "stop-color": "#006837" }));
	defs.appendChild(g0);

	let g1 = mk("linearGradient", { id: "mh-grad-t1", x1: "0", y1: "0", x2: "0", y2: "1" });
	g1.appendChild(mk("stop", { offset: "0%", "stop-color": "#1d242a" }));
	g1.appendChild(mk("stop", { offset: "100%", "stop-color": "#6b7280" }));
	defs.appendChild(g1);

	let gBall = mk("radialGradient", { id: "mh-wicket-ball", cx: "35%", cy: "35%", r: "65%" });
	gBall.appendChild(mk("stop", { offset: "0%", "stop-color": "#f87171" }));
	gBall.appendChild(mk("stop", { offset: "55%", "stop-color": "#b91c1c" }));
	gBall.appendChild(mk("stop", { offset: "100%", "stop-color": "#450a0a" }));
	defs.appendChild(gBall);
	barsContainer.appendChild(defs);

	// Horizontal gridlines & Y-axis labels
	for (let val = 0; val <= yMax; val += step) {
		let y = chartBottom - (val / yMax) * chartH;
		barsContainer.appendChild(mk("line", {
			x1: leftPad, y1: y.toFixed(1), x2: (svgWidth - 8).toFixed(1), y2: y.toFixed(1),
			stroke: val === 0 ? "#cbd5e1" : "#e2e8f0", "stroke-width": val === 0 ? "1.2" : "0.8"
		}));
		let lbl = mk("text", {
			x: (leftPad - 5).toFixed(1), y: (y + 3).toFixed(1),
			"text-anchor": "end", fill: "#64748b", "font-size": "8.5", "font-weight": "700"
		});
		lbl.textContent = val;
		barsContainer.appendChild(lbl);
	}

	// Helper: rounded-top bar path
	let drawBar = (x, w, runs, fillId, wktCount) => {
		let h = Math.max(runs > 0 ? 4 : 0, (runs / yMax) * chartH);
		let y = chartBottom - h;
		if (h > 0) {
			let r = Math.min(4, w / 2, h);
			let d = `M ${x},${chartBottom} L ${x},${y + r} Q ${x},${y} ${x + r},${y} L ${x + w - r},${y} Q ${x + w},${y} ${x + w},${y + r} L ${x + w},${chartBottom} Z`;
			barsContainer.appendChild(mk("path", { d, fill: `url(#${fillId})` }));
		}
		if (wktCount > 0) {
			let cx = x + w / 2;
			let cy = Math.max(8, y - 9);
			barsContainer.appendChild(mk("circle", { cx: cx.toFixed(1), cy: cy.toFixed(1), r: "4.6", fill: "url(#mh-wicket-ball)" }));
			barsContainer.appendChild(mk("path", {
				d: `M ${(cx - 2).toFixed(1)},${(cy - 3.2).toFixed(1)} Q ${cx.toFixed(1)},${cy.toFixed(1)} ${(cx - 1.5).toFixed(1)},${(cy + 3.2).toFixed(1)}`,
				fill: "none", stroke: "#fecaca", "stroke-width": "0.8", "stroke-dasharray": "1.2,1"
			}));
			if (wktCount > 1) {
				let wt = mk("text", { x: (cx + 6).toFixed(1), y: (cy + 2.5).toFixed(1), fill: "#991b1b", "font-size": "7", "font-weight": "800" });
				wt.textContent = `×${wktCount}`;
				barsContainer.appendChild(wt);
			}
		}
	};

	let startX = leftPad + 10;
	for (let i = 0; i < numOvers; i++) {
		let colCenter = startX + i * colWidth + colWidth / 2;

		if (dualMode) {
			let bw = 18;
			let gap = 3;
			let x0 = colCenter - bw - gap / 2;
			let x1 = colCenter + gap / 2;
			let r0 = i < d0.overs.length ? d0.overs[i] : null;
			let r1 = i < d1.overs.length ? d1.overs[i] : null;
			let w0 = i < d0.wickets.length ? d0.wickets[i] : 0;
			let w1 = i < d1.wickets.length ? d1.wickets[i] : 0;

			if (r0 !== null) drawBar(x0, bw, r0, "mh-grad-t0", w0);
			if (r1 !== null) drawBar(x1, bw, r1, "mh-grad-t1", w1);

			// Bottom run pill
			let pillW = bw * 2 + gap + 4;
			let pillX = colCenter - pillW / 2;
			barsContainer.appendChild(mk("rect", {
				x: pillX.toFixed(1), y: "138", width: pillW.toFixed(1), height: "15", rx: "4",
				fill: "#e5e7eb", stroke: "#d1d5db", "stroke-width": "0.5"
			}));
			let txt0 = mk("text", { x: (x0 + bw / 2).toFixed(1), y: "148.5", "text-anchor": "middle", fill: "#111827", "font-size": "8.5", "font-weight": "800" });
			txt0.textContent = r0 !== null ? r0 : "-";
			barsContainer.appendChild(txt0);
			let txt1 = mk("text", { x: (x1 + bw / 2).toFixed(1), y: "148.5", "text-anchor": "middle", fill: "#111827", "font-size": "8.5", "font-weight": "800" });
			txt1.textContent = r1 !== null ? r1 : "-";
			barsContainer.appendChild(txt1);
		} else {
			let active = has0 ? d0 : d1;
			let gradId = has0 ? "mh-grad-t0" : "mh-grad-t1";
			let bw = 20;
			let bx = colCenter - bw / 2;
			let r = active.overs[i];
			let w = active.wickets[i] || 0;
			drawBar(bx, bw, r, gradId, w);

			// Bottom run pill
			let pillW = 24;
			barsContainer.appendChild(mk("rect", {
				x: (colCenter - pillW / 2).toFixed(1), y: "138", width: pillW, height: "15", rx: "4",
				fill: "#e5e7eb", stroke: "#d1d5db", "stroke-width": "0.5"
			}));
			let txt = mk("text", { x: colCenter.toFixed(1), y: "148.5", "text-anchor": "middle", fill: "#111827", "font-size": "8.5", "font-weight": "800" });
			txt.textContent = r;
			barsContainer.appendChild(txt);
		}

		// Circular Over Number Badge
		barsContainer.appendChild(mk("circle", {
			cx: colCenter.toFixed(1), cy: "168", r: "8.5",
			fill: "#d1d5db"
		}));
		let ovTxt = mk("text", {
			x: colCenter.toFixed(1), y: "171",
			"text-anchor": "middle", fill: "#1f2937", "font-size": "8.5", "font-weight": "800"
		});
		ovTxt.textContent = (i + 1);
		barsContainer.appendChild(ovTxt);
	}
};

/* ==========================================================================
   Worm Graph renderer
   ========================================================================== */
let renderWorm = (match) => {
	let lineTeam1 = document.querySelector("#worm-line-team1");
	let lineTeam2 = document.querySelector("#worm-line-team2");
	let gridEl = document.querySelector("#worm-grid");
	let wicketsEl = document.querySelector("#worm-wickets");
	let legendEl = document.querySelector("#worm-legend");
	if (!lineTeam1 || !lineTeam2) return;

	lineTeam1.setAttribute("d", "");
	lineTeam2.setAttribute("d", "");
	if (gridEl) gridEl.innerHTML = "";
	if (wicketsEl) wicketsEl.innerHTML = "";

	let ns = "http://www.w3.org/2000/svg";
	let mk = (tag, attrs) => {
		let el = document.createElementNS(ns, tag);
		for (let k in attrs) el.setAttribute(k, attrs[k]);
		return el;
	};

	let totalOvers = parseInt(match.noOfOvers, 10) || 20;
	let sb0 = match.teamScoreboard && match.teamScoreboard[0];
	let sb1 = match.teamScoreboard && match.teamScoreboard[1];
	let has0 = sb0 && ((sb0.completedOversRuns && sb0.completedOversRuns.length > 0) || (sb0.curOver && sb0.curOver.length > 0));
	let has1 = sb1 && ((sb1.completedOversRuns && sb1.completedOversRuns.length > 0) || (sb1.curOver && sb1.curOver.length > 0));

	if (legendEl) {
		let t0Name = (sb0 && sb0.teamName) || (match.teamName && match.teamName[0]) || "Team 1";
		let t1Name = (sb1 && sb1.teamName) || (match.teamName && match.teamName[1]) || "Team 2";
		let legHtml = `<span style="display:inline-flex;align-items:center;gap:5px;"><span style="width:9px;height:9px;border-radius:50%;background:#006837;display:inline-block;"></span>${t0Name}</span>`;
		legHtml += `<span style="display:inline-flex;align-items:center;gap:5px;"><span style="width:9px;height:9px;border-radius:50%;background:#6366f1;display:inline-block;"></span>${t1Name}</span>`;
		legendEl.innerHTML = legHtml;
	}

	let leftPad = 32;
	let rightPad = 328;
	let topPad = 24;
	let bottomPad = 148;
	let plotW = rightPad - leftPad;
	let plotH = bottomPad - topPad;

	let rawMax = Math.max(20, (sb0 && sb0.totalRunScored) || 0, (sb1 && sb1.totalRunScored) || 0);
	let yStep = rawMax <= 40 ? 10 : rawMax <= 100 ? 20 : rawMax <= 200 ? 40 : 50;
	let yMax = Math.ceil(rawMax / yStep) * yStep;

	if (gridEl) {
		let runsLbl = mk("text", { x: "6", y: "12", fill: "#64748b", "font-size": "8.5", "font-weight": "700" });
		runsLbl.textContent = "Runs";
		gridEl.appendChild(runsLbl);

		for (let val = 0; val <= yMax; val += yStep) {
			let y = bottomPad - (val / yMax) * plotH;
			gridEl.appendChild(mk("line", {
				x1: leftPad, y1: y.toFixed(1), x2: rightPad, y2: y.toFixed(1),
				stroke: val === 0 ? "#cbd5e1" : "#e2e8f0", "stroke-width": val === 0 ? "1.2" : "0.9"
			}));
			let lbl = mk("text", {
				x: (leftPad - 5).toFixed(1), y: (y + 3).toFixed(1),
				"text-anchor": "end", fill: "#64748b", "font-size": "8.5", "font-weight": "700"
			});
			lbl.textContent = val;
			gridEl.appendChild(lbl);
		}

		// X-axis over ticks
		let ovStep = totalOvers <= 8 ? 1 : totalOvers <= 14 ? 2 : totalOvers <= 25 ? 2 : 5;
		for (let ov = ovStep; ov <= totalOvers; ov += ovStep) {
			let x = leftPad + (ov / totalOvers) * plotW;
			gridEl.appendChild(mk("line", {
				x1: x.toFixed(1), y1: bottomPad, x2: x.toFixed(1), y2: bottomPad + 3.5,
				stroke: "#94a3b8", "stroke-width": "0.9"
			}));
			let oLbl = mk("text", {
				x: x.toFixed(1), y: bottomPad + 13,
				"text-anchor": "middle", fill: "#64748b", "font-size": "8.5", "font-weight": "700"
			});
			oLbl.textContent = ov;
			gridEl.appendChild(oLbl);
		}
		let oversLbl = mk("text", {
			x: ((leftPad + rightPad) / 2).toFixed(1), y: "178",
			"text-anchor": "middle", fill: "#64748b", "font-size": "8.5", "font-weight": "700"
		});
		oversLbl.textContent = "Overs";
		gridEl.appendChild(oversLbl);
	}

	if (!has0 && !has1) {
		if (gridEl) {
			let emptyTxt = mk("text", { x: ((leftPad + rightPad) / 2).toFixed(1), y: "88", "text-anchor": "middle", fill: "#94a3b8", "font-size": "10.5", "font-weight": "600" });
			emptyTxt.textContent = "No overs bowled yet.";
			gridEl.appendChild(emptyTxt);
		}
		return;
	}

	let bpo = getBallsPerOver(match);
	let drawWormLine = (pathEl, teamTrack, isCurrentBatting, color) => {
		let sb = match.teamScoreboard[teamTrack];
		if (!sb) return;
		let completed = sb.completedOversRuns || [];
		let curOverList = sb.curOver || [];

		let allOvers = [...completed];
		if (isCurrentBatting && curOverList.length > 0) {
			allOvers.push(sb.totalRunScored);
		}
		if (allOvers.length === 0) return;

		let cumScore = 0;
		let points = [{ x: leftPad, y: bottomPad }];

		allOvers.forEach((runs, idx) => {
			if (isCurrentBatting && idx === allOvers.length - 1) {
				cumScore = sb.totalRunScored;
			} else {
				cumScore += runs;
			}
			let xFrac = (idx === allOvers.length - 1 && isCurrentBatting && curOverList.length > 0)
				? (completed.length + Math.min(bpo, sb.ballsPlayed % bpo || bpo) / bpo)
				: (idx + 1);
			let x = leftPad + (Math.min(totalOvers, xFrac) / totalOvers) * plotW;
			let y = bottomPad - (cumScore / yMax) * plotH;
			points.push({ x, y });
		});

		let pathD = "M" + points.map(p => `${p.x.toFixed(1)},${p.y.toFixed(1)}`).join(" L");
		pathEl.setAttribute("d", pathD);

		// Wicket markers ("W" circles)
		if (wicketsEl && sb.fallOfWickets && sb.fallOfWickets.length > 0) {
			let placedPositions = [];
			sb.fallOfWickets.forEach(fow => {
				if (!fow) return;
				let parts = String(fow.over || "0.1").split(".");
				let ov = parseInt(parts[0], 10) || 0;
				let bl = parseInt(parts[1], 10) || 0;
				let ovVal = ov + (bl / bpo);
				let wx = leftPad + (Math.min(totalOvers, ovVal) / totalOvers) * plotW;
				let wy = bottomPad - ((Number(fow.score) || 0) / yMax) * plotH;

				// Stack vertically if another W marker on same team is very close
				placedPositions.forEach(p => {
					if (Math.abs(p.x - wx) < 8 && Math.abs(p.y - wy) < 11) {
						wy = p.y - 11.5;
					}
				});
				placedPositions.push({ x: wx, y: wy });

				wicketsEl.appendChild(mk("circle", {
					cx: wx.toFixed(1), cy: wy.toFixed(1), r: "5.2",
					fill: color, stroke: "#ffffff", "stroke-width": "1.2"
				}));
				let wTxt = mk("text", {
					x: wx.toFixed(1), y: (wy + 2.4).toFixed(1),
					"text-anchor": "middle", fill: "#ffffff", "font-size": "6.5", "font-weight": "900"
				});
				wTxt.textContent = "W";
				wicketsEl.appendChild(wTxt);
			});
		}
	};

	let currentBattingTrack = match.batting == match.teams[0] ? 0 : 1;
	drawWormLine(lineTeam1, 0, currentBattingTrack === 0, "#006837");
	drawWormLine(lineTeam2, 1, currentBattingTrack === 1, "#6366f1");
};

/* ==========================================================================
   Commentary Feed tab populate
   ========================================================================== */
let updateCommentaryTab = (match, track) => {
	let listEl = document.querySelector("#dashboard-commentary-list");
	if (!listEl) return;

	let history = match.commentaryHistory || [];
	if (history.length === 0) {
		listEl.innerHTML = `<div class="text-center py-5 text-muted fw-semibold small" style="font-size:12.5px;">No commentary yet — score the first ball!</div>`;
		return;
	}

	let html = "";
	// Render latest events on top
	for (let i = history.length - 1; i >= 0; i--) {
		let item = history[i];

		if (item.type === "over_summary") {
			let balls = Array.isArray(item.balls) ? item.balls : [];
			let chipsHtml = balls.map((b) => {
				let s = String(b);
				let sl = s.toLowerCase();
				let cls = "dot";
				if (sl.includes("w") && !sl.includes("wd")) cls = "wicket";
				else if (sl.includes("wd")) cls = "wide";
				else if (sl.includes("nb")) cls = "noball";
				else if (s.includes("4")) cls = "four";
				else if (s.includes("6")) cls = "six";
				else if (s.includes("0")) cls = "dot";
				else cls = "runs-123";
				return `<span class="ball-outcome-chip ${cls}">${s}</span>`;
			}).join("");
			let runsNum = parseInt(item.overRuns, 10) || 0;
			let runsLabel = `${runsNum} ${runsNum === 1 ? "Run" : "Runs"}`;

			html += `
			<div class="animate-fade-in" style="margin: 10px 0; padding: 12px 14px; background: #F8FAFC; border: 1px solid #CBD5E1; border-left: 4px solid #146B4A; border-radius: 10px;">
				<div style="display:flex; align-items:center; justify-content:space-between; gap:8px; margin-bottom:8px;">
					<div style="font-size:12.5px; font-weight:800; color:#0F172A;">
						End of Over ${item.over || ""} &bull; Bowler: <span style="color:#146B4A;">${item.bowler || "Bowler"}</span>
					</div>
					<span style="background:#146B4A; color:#fff; font-size:11px; font-weight:800; padding:3px 9px; border-radius:999px; white-space:nowrap;">Total: ${runsLabel}</span>
				</div>
				<div style="display:flex; align-items:center; flex-wrap:wrap; gap:6px;">
					${chipsHtml}
				</div>
			</div>`;
			continue;
		}

		let badgeClass = "dot";
		let outcomeText = item.event ? item.event.substring(0, 3) : "";

		if (item.event && (item.event.includes("WICKET") || (item.type && item.type.includes("wicket")))) {
			badgeClass = "wicket";
			outcomeText = "W";
		} else if (item.type === "four" || (item.event && item.event.includes("FOUR"))) {
			badgeClass = "four";
			outcomeText = "4";
		} else if (item.type === "six" || (item.event && item.event.includes("SIX"))) {
			badgeClass = "six";
			outcomeText = "6";
		} else if (item.type === "wide" || (item.event && item.event.includes("WIDE"))) {
			badgeClass = "wide";
			outcomeText = "Wd";
		} else if (item.type === "noball" || (item.event && item.event.includes("NO BALL"))) {
			badgeClass = "noball";
			outcomeText = "Nb";
		} else if (item.event && parseInt(item.event) > 0) {
			badgeClass = "runs-123";
			outcomeText = parseInt(item.event).toString();
		}

		html += `
		<div class="comm-feed-item animate-fade-in" style="padding: 14px 0; border-bottom: 1px solid var(--live-border);">
			<div class="comm-item-left" style="width: 52px;">
				<span class="comm-over-number" style="font-size: 12.5px;">${item.over}</span>
				<span class="ball-outcome-chip ${badgeClass}" style="margin-top: 5px; width: 32px; height: 32px; font-size: 12px;">${outcomeText}</span>
			</div>
			<div class="comm-item-right">
				<h6 class="comm-event-headline" style="font-size: 13.5px; font-weight: 800; margin-bottom: 4px;">${item.event}</h6>
				<p class="comm-event-desc" style="font-size: 12.5px; line-height: 1.45; color: var(--live-text-primary);">${item.desc}</p>
			</div>
		</div>`;
	}
	listEl.innerHTML = html;
};

/* ==========================================================================
   Scorecard Tab Tables populate
   ========================================================================== */
window.switchDashScorecardTeam = (idx) => {
	window._dashScorecardTrack = (idx === 1) ? 1 : 0;
	let match = null;
	try { match = JSON.parse(localStorage.getItem("match")); } catch (e) { }
	if (match) updateScorecardTab(match, window._dashScorecardTrack);
};

let updateScorecardTab = (match, track) => {
	let battingBody = document.querySelector("#dash-batting-tbody");
	let bowlingBody = document.querySelector("#dash-bowling-tbody");
	let extrasBadge = document.querySelector("#dash-extras-badge");
	let scoreSummary = document.querySelector("#dash-score-summary-text");
	let fowList = document.querySelector("#dash-fow-list");
	let partnershipsList = document.querySelector("#dash-partnerships-list");

	if (!battingBody || !bowlingBody) return;

	// Update 2-Team Switcher Pills
	[0, 1].forEach((i) => {
		let btn = document.getElementById("dash-sc-team-" + i);
		if (!btn) return;
		let tName = (match.teams && match.teams[i]) ? match.teams[i] : ("Team " + (i + 1));
		let sb = (match.teamScoreboard && match.teamScoreboard[i]) ? match.teamScoreboard[i] : {};
		let r = sb.totalRunScored || 0;
		let w = sb.wicketFall || 0;
		btn.textContent = `${tName} (${r}/${w})`;
		let isActive = (i === track);
		btn.style.background = isActive ? "#0F9D58" : "#f1f5f9";
		btn.style.color = isActive ? "#ffffff" : "#475569";
	});

	// Batting Table
	let batsmanArray = [...match.teamLineUp[track]];
	batsmanArray.sort((x, y) => (x.batPosition || 12) - (y.batPosition || 12));

	let batHtml = "";
	batsmanArray.forEach((b) => {
		if (!b.hasBatted) return;
		let sr = b.ballFaced > 0 ? ((b.runScored * 100) / b.ballFaced).toFixed(2) : "0.00";
		batHtml += `
		<tr class="border-bottom border-light">
			<td><strong>${b.name}</strong>${getPlayerRoleBadge(b)}${b.name === match.onStrikeBatsman ? '*' : ''}</td>
			<td class="text-muted text-capitalize">${b.status}</td>
			<td class="text-center fw-bold">${b.runScored}</td>
			<td class="text-center">${b.ballFaced}</td>
			<td class="text-center">${b.fourHitted}</td>
			<td class="text-center">${b.sixHitted}</td>
			<td class="text-end fw-bold text-secondary">${sr}</td>
		</tr>`;
	});
	if (batHtml === "") batHtml = `<tr><td colspan="7" class="text-center text-muted">Innings not started.</td></tr>`;
	battingBody.innerHTML = batHtml;

	let bpo = getBallsPerOver(match);
	// Bowling Table
	let bowlerArray = [...match.teamLineUp[1 - track]];
	bowlerArray.sort((x, y) => (x.bowlPosition || 12) - (y.bowlPosition || 12));

	let bowlHtml = "";
	bowlerArray.forEach((bw) => {
		if (!bw.hasBowled) return;
		let eco = bw.ballBowled > 0 ? ((bw.runGiven * bpo) / bw.ballBowled).toFixed(2) : "0.00";
		bowlHtml += `
		<tr class="border-bottom border-light">
			<td><strong>${bw.name}</strong>${getPlayerRoleBadge(bw)}${typeof window.getCurrentBowlerBallIcon === 'function' ? window.getCurrentBowlerBallIcon(match, bw.name, 1 - track) : ''}</td>
			<td class="text-center">${formatOversFromBalls(bw.ballBowled, bpo)}</td>
			<td class="text-center fw-bold">${bw.runGiven}</td>
			<td class="text-center">${bw.maidenGiven}</td>
			<td class="text-center fw-bold text-success">${bw.wicketTaken}</td>
			<td class="text-end fw-bold text-secondary">${eco}</td>
		</tr>`;
	});
	if (bowlHtml === "") bowlHtml = `<tr><td colspan="6" class="text-center text-muted">No bowlers used yet.</td></tr>`;
	bowlingBody.innerHTML = bowlHtml;

	// Extras
	let extrasVal = match.teamScoreboard[track].runsFromExtras || 0;
	if (extrasBadge) extrasBadge.innerText = `Extras: ${extrasVal}`;

	if (scoreSummary) {
		let total = match.teamScoreboard[track].totalRunScored || 0;
		let wickets = match.teamScoreboard[track].wicketFall || 0;
		let balls = match.teamScoreboard[track].ballsPlayed || 0;
		scoreSummary.innerText = `Score: ${total}/${wickets} | Overs: ${formatOversFromBalls(balls, bpo)} (${match.noOfOvers})`;
	}

	// Fall of Wickets (same table UI as Scorecard)
	let fowArray = match.teamScoreboard[track].fallOfWickets || [];
	if (fowList) {
		if (fowArray.length === 0) {
			fowList.innerHTML = `<div class="text-muted small text-center py-2">No wickets fallen yet.</div>`;
		} else {
			fowList.style.padding = '0';
			fowList.style.overflow = 'hidden';
			fowList.style.background = '#ffffff';
			fowList.style.border = '1px solid #e2e8f0';
			fowList.innerHTML = `
			<table class="table table-sm align-middle mb-0" style="font-size:12.5px;width:100%;">
				<thead style="background:#f1f5f9;">
					<tr class="text-dark border-bottom" style="font-size:12px;font-weight:600;">
						<th class="px-3 py-2" style="text-align:left;">Fall of Wickets</th>
						<th class="px-2 py-2 text-center">Score</th>
						<th class="px-3 py-2 text-end">Over</th>
					</tr>
				</thead>
				<tbody>
					${fowArray.map((fow, idx) => {
				const wNo = fow.wicketNo || (idx + 1);
				const scStr = String(fow.score ?? 0).includes('/') ? fow.score : `${fow.score ?? 0}/${wNo}`;
				return `<tr class="border-bottom" style="border-color:#f1f5f9 !important;">
							<td class="px-3 py-2 text-dark" style="text-align:left;">${fow.batsman || 'Batter'}</td>
							<td class="px-2 py-2 text-center text-dark">${scStr}</td>
							<td class="px-3 py-2 text-end text-dark">${fow.over ?? '0.0'}</td>
						</tr>`;
			}).join('')}
				</tbody>
			</table>`;
		}
	}

	// Partnerships (same UI as Scorecard)
	if (partnershipsList) {
		const partHtml = (typeof window.buildScorecardPartnershipsHtml === 'function')
			? window.buildScorecardPartnershipsHtml(match, track)
			: '';
		if (!partHtml) {
			partnershipsList.innerHTML = `<div class="text-muted small text-center py-2">No partnerships logged.</div>`;
		} else {
			partnershipsList.style.background = '#ffffff';
			partnershipsList.style.border = '1px solid #e2e8f0';
			partnershipsList.style.borderRadius = '12px';
			partnershipsList.style.padding = '4px 12px';
			partnershipsList.innerHTML = partHtml;
		}
	}
};

/* ==========================================================================
   Advanced Analytics Tab populate
   ========================================================================== */
let resolveAnalyticsAvatar = (player) => {
	const DEFAULT_AVATAR = 'assets/images/avatars/player-default.webp';
	if (!player) return DEFAULT_AVATAR;
	let direct = player.profile_image || player.avatar || player.profile_pic || player.photo || player.image || '';
	if (direct && String(direct).trim() !== '' && !String(direct).includes('placehold.co')) {
		return direct;
	}
	let pName = String(player.name || '').trim().toLowerCase();
	if (pName) {
		try {
			let lu = JSON.parse(localStorage.getItem("user") || "{}");
			if (lu && lu.name && lu.name.trim().toLowerCase() === pName && lu.profile_image && lu.profile_image.trim() !== '') {
				return lu.profile_image;
			}
		} catch (e) { }
		try {
			let cache = JSON.parse(localStorage.getItem("_playerProfiles") || "{}");
			let found = cache[player.name] || Object.values(cache).find((v, idx) => Object.keys(cache)[idx].trim().toLowerCase() === pName);
			if (found && found.profile_image && String(found.profile_image).trim() !== '') {
				return found.profile_image;
			}
		} catch (e) { }
	}
	if (typeof window.getUniquePlayerAvatar === 'function') {
		return window.getUniquePlayerAvatar(player.name || 'Player', player.role || '');
	}
	return DEFAULT_AVATAR;
};

let updateAnalyticsTab = (match, track) => {
	if (!match || !match.teams || !match.teamScoreboard || !match.teamScoreboard[track]) return;
	// Win Probability
	let winT1Label = document.querySelector("#win-team1-label");
	let winT2Label = document.querySelector("#win-team2-label");
	let probT1Bar = document.querySelector("#prob-team1");
	let probT2Bar = document.querySelector("#prob-team2");
	let probT1Val = document.querySelector("#prob-team1-val");
	let probT2Val = document.querySelector("#prob-team2-val");

	if (winT1Label && winT2Label) {
		winT1Label.innerText = match.teams[0];
		winT2Label.innerText = match.teams[1];
	}

	let bpo = getBallsPerOver(match);
	let totalOvers = parseInt(match.noOfOvers, 10) || 20;
	let totalMatchBalls = totalOvers * bpo;
	let curSb = match.teamScoreboard[track] || {};
	let ballsPlayed = parseInt(curSb.ballsPlayed || 0, 10);
	let totalRuns = parseInt(curSb.totalRunScored || 0, 10);
	let wickets = parseInt(curSb.wicketFall || 0, 10);
	let crr = ballsPlayed > 0 ? (totalRuns / ballsPlayed) * bpo : 0;
	let isSecondInnings = (match.runningInnings != 0);

	let probTeam1 = 50;
	let chaseRunsNeeded = 0;
	let chaseRemBalls = Math.max(0, totalMatchBalls - ballsPlayed);
	let chaseRrr = 0;

	if (!isSecondInnings) {
		// First Innings win prob relative to batting side (track)
		let effCrr = ballsPlayed > 0 ? crr : 6;
		let battingProb = 50 + (effCrr - 6) * 5 - wickets * 4;
		battingProb = Math.max(10, Math.min(90, Math.round(battingProb)));
		probTeam1 = (track === 0) ? battingProb : (100 - battingProb);
	} else {
		// Second Innings chase win prob
		let firstInnRuns = parseInt(match.teamScoreboard[1 - track]?.totalRunScored || 0, 10);
		let targetVal = firstInnRuns + 1;
		chaseRunsNeeded = Math.max(0, targetVal - totalRuns);

		if (chaseRunsNeeded <= 0) {
			probTeam1 = (track === 0) ? 100 : 0;
		} else if (chaseRemBalls <= 0) {
			probTeam1 = (track === 0) ? 0 : 100;
		} else {
			chaseRrr = (chaseRunsNeeded / chaseRemBalls) * bpo;
			let wicketsLeft = Math.max(1, (parseInt(match.noOfPlayers, 10) || 11) - 1 - wickets);
			let chasingProb = 50 + wicketsLeft * 6 - (chaseRrr - 6) * 10;
			chasingProb = Math.max(5, Math.min(95, Math.round(chasingProb)));
			probTeam1 = (track === 0) ? chasingProb : (100 - chasingProb);
		}
	}

	let probTeam2 = 100 - probTeam1;
	if (probT1Bar && probT2Bar && probT1Val && probT2Val) {
		probT1Bar.style.width = `${probTeam1}%`;
		probT2Bar.style.width = `${probTeam2}%`;
		probT1Val.innerText = `${probTeam1}%`;
		probT2Val.innerText = `${probTeam2}%`;
	}

	// Context-aware Projected Scores (1st Inn) or Target/RRR (2nd Inn)
	let projCrrLabelEl = document.querySelector("#projected-crr-label");
	let projCrrEl = document.querySelector("#projected-crr-val");
	let projCrrSubEl = document.querySelector("#projected-crr-sub");
	let proj8LabelEl = document.querySelector("#projected-8rpo-label");
	let proj8rpoEl = document.querySelector("#projected-8rpo-val");
	let proj8SubEl = document.querySelector("#projected-8rpo-sub");

	if (isSecondInnings) {
		if (projCrrLabelEl) projCrrLabelEl.innerText = chaseRunsNeeded <= 0 ? "Target Reached" : "Need to Win";
		if (projCrrEl) projCrrEl.innerText = `${chaseRunsNeeded}`;
		if (projCrrSubEl) projCrrSubEl.innerText = chaseRunsNeeded <= 0 ? "Match Won" : `off ${chaseRemBalls} ball${chaseRemBalls === 1 ? '' : 's'}`;
		if (proj8LabelEl) proj8LabelEl.innerText = "Required RR";
		if (proj8rpoEl) proj8rpoEl.innerText = chaseRemBalls > 0 ? chaseRrr.toFixed(2) : "—";
		if (proj8SubEl) proj8SubEl.innerText = `CRR: ${crr.toFixed(2)}`;
	} else {
		let remOvers = Math.max(0, (totalMatchBalls - ballsPlayed) / bpo);
		let projCrr = Math.round(totalRuns + (crr * remOvers));
		if (projCrrLabelEl) projCrrLabelEl.innerText = "Projected (CRR)";
		if (projCrrEl) projCrrEl.innerText = ballsPlayed > 0 ? `${projCrr}` : "—";
		if (projCrrSubEl) projCrrSubEl.innerText = ballsPlayed > 0 ? `at ${crr.toFixed(2)} RPO` : "Waiting for ball";

		if (chaseRemBalls <= 2 && ballsPlayed > 0) {
			if (proj8LabelEl) proj8LabelEl.innerText = "Current Run Rate";
			if (proj8rpoEl) proj8rpoEl.innerText = crr.toFixed(2);
			if (proj8SubEl) proj8SubEl.innerText = chaseRemBalls === 0 ? "Innings complete" : `${chaseRemBalls} ball${chaseRemBalls === 1 ? '' : 's'} left`;
		} else {
			let altRpo = ballsPlayed > 0 ? Math.max(8, Math.ceil(crr + 2)) : 8;
			let projAlt = Math.round(totalRuns + (altRpo * remOvers));
			if (projAlt === projCrr && ballsPlayed > 0 && remOvers > 0) {
				altRpo += 2;
				projAlt = Math.round(totalRuns + (altRpo * remOvers));
			}
			if (proj8LabelEl) proj8LabelEl.innerText = `Projected (@${altRpo} RPO)`;
			if (proj8rpoEl) proj8rpoEl.innerText = `${projAlt}`;
			if (proj8SubEl) proj8SubEl.innerText = `${chaseRemBalls} ball${chaseRemBalls === 1 ? '' : 's'} left`;
		}
	}

	// MVP Prediction
	let mvpNameEl = document.querySelector("#mvp-player-name");
	let mvpStatsEl = document.querySelector("#mvp-stats-desc");
	let mvpAvatarEl = document.querySelector("#mvp-avatar");

	if (mvpNameEl && mvpStatsEl) {
		let players = [...(match.teamLineUp[0] || []), ...(match.teamLineUp[1] || [])];
		let topMvp = null;
		let maxImpact = -1;

		players.forEach(p => {
			if (!p || !p.name) return;
			let runs = p.runScored || 0;
			let wickets = p.wicketTaken || 0;
			let impact = (typeof window.calcCricketPlayerMVP === 'function')
				? window.calcCricketPlayerMVP(p)
				: (runs + wickets * 20 + (p.fourHitted || 0) * 1 + (p.sixHitted || 0) * 2);
			if (impact > maxImpact) {
				maxImpact = impact;
				topMvp = p;
			}
		});

		if (topMvp) {
			mvpNameEl.innerText = topMvp.name;
			let realAvatar = resolveAnalyticsAvatar(topMvp);
			if (mvpAvatarEl) {
				mvpAvatarEl.src = realAvatar;
				mvpAvatarEl.onerror = () => { mvpAvatarEl.onerror = null; mvpAvatarEl.src = 'assets/images/avatars/player-default.webp'; };
			}
			let mvpCardEl = mvpNameEl.closest('.ph-mvp-card');
			if (mvpCardEl) {
				mvpCardEl.style.cursor = 'pointer';
				mvpCardEl.title = 'View Player Profile';
				mvpCardEl.onclick = () => {
					let pid = topMvp.player_id || topMvp.id || 0;
					if (typeof window.openMiniPlayerCard === 'function') {
						window.openMiniPlayerCard(pid, topMvp.name || '');
					} else if (typeof window.viewPlayerProfileByName === 'function') {
						window.viewPlayerProfileByName(topMvp.name || '');
					} else if (typeof window.viewCareerProfile === 'function') {
						window.viewCareerProfile(pid || null, topMvp.name || '');
					}
				};
			}

			if (topMvp.hasBowled) {
				let ovSpell = formatOversFromBalls(topMvp.ballBowled, bpo);
				mvpStatsEl.innerText = `Impact: ${maxImpact} • Runs: ${topMvp.runScored || 0} • Spell: ${ovSpell}-${topMvp.maidenGiven || 0}-${topMvp.runGiven || 0}-${topMvp.wicketTaken || 0}`;
			} else {
				let srTxt = topMvp.ballFaced > 0 ? ((topMvp.runScored * 100) / topMvp.ballFaced).toFixed(1) : "0.0";
				mvpStatsEl.innerText = `Impact: ${maxImpact} • Runs: ${topMvp.runScored || 0} (${topMvp.ballFaced || 0}b) • SR: ${srTxt}`;
			}
		}
	}

	// Render dynamic SVGs
	renderWagonWheel(match, track);
	renderManhattan(match, track);
	renderWorm(match);
};
window.updateAnalyticsTab = updateAnalyticsTab;

window.getCurrentBowlerBallIcon = function (match, bowlerName, fieldingTeamIdx) {
	if (!match || !bowlerName) return '';
	const isFinished = match.isMatchEnd === true || match.verdictFlag == 4 || match.status === 'completed' || match.status === 'finalized' || match.status === 'abandoned' || match.status === 'cancelled';
	if (isFinished) return '';
	const activeBowler = String(match.onStrikeBowler || '').trim().toLowerCase();
	if (!activeBowler || String(bowlerName).trim().toLowerCase() !== activeBowler) return '';
	if (fieldingTeamIdx !== undefined && match.teams && match.teams[fieldingTeamIdx]) {
		const batTeam = String(match.batting || '').trim().toLowerCase();
		const fldTeam = String(match.teams[fieldingTeamIdx] || '').trim().toLowerCase();
		if (batTeam && fldTeam === batTeam) return '';
	}
	return ` <svg viewBox="0 0 24 24" width="13" height="13" title="Currently Bowling" style="vertical-align:-2px;margin-left:4px;flex-shrink:0;" aria-label="Currently bowling"><circle cx="12" cy="12" r="10.5" fill="#a3e635" stroke="#65a30d" stroke-width="1.2"/><path d="M5.2 6.8C8.5 9.2 8.5 14.8 5.2 17.2M18.8 6.8C15.5 9.2 15.5 14.8 18.8 17.2" fill="none" stroke="#ffffff" stroke-width="1.7" stroke-linecap="round"/></svg>`;
};

window.buildScorecardPartnershipsHtml = function (match, trackIdx) {
	if (!match || !match.teamScoreboard || !match.teamScoreboard[trackIdx]) return '';
	const curSb = match.teamScoreboard[trackIdx];
	const lineUp = (match.teamLineUp && Array.isArray(match.teamLineUp[trackIdx])) ? match.teamLineUp[trackIdx] : [];
	const partArr = Array.isArray(curSb.partnerships) ? [...curSb.partnerships] : [];
	const isLiveInn = match.teams && String(match.batting || '').trim().toLowerCase() === String(match.teams[trackIdx] || '').trim().toLowerCase() && !match.isMatchEnd && match.verdictFlag != 4 && match.status !== 'completed' && match.status !== 'finalized';
	const curPart = curSb.currentPartnership;
	const activeBats = [match.onStrikeBatsman, match.nonStrikeBatsman].filter(Boolean);
	if (curPart && (curPart.runs > 0 || curPart.balls > 0 || (Array.isArray(curPart.batsmen) && curPart.batsmen.length > 0))) {
		const bats = (Array.isArray(curPart.batsmen) && curPart.batsmen.length > 0) ? curPart.batsmen : activeBats;
		partArr.push({ ...curPart, batsmen: bats, _isActive: isLiveInn });
	} else if (isLiveInn && activeBats.length > 0) {
		partArr.push({ runs: 0, balls: 0, batsmen: activeBats, _isActive: true });
	}
	if (partArr.length === 0) return '';

	// Count how many partnerships each batter appears in to safely show stats when unique
	const appearCount = {};
	partArr.forEach(p => {
		(Array.isArray(p.batsmen) ? p.batsmen : []).forEach(n => {
			const k = String(n || '').trim().toLowerCase();
			if (k) appearCount[k] = (appearCount[k] || 0) + 1;
		});
	});
	const findBatterStats = (name) => {
		const k = String(name || '').trim().toLowerCase();
		if (!k) return null;
		const pl = lineUp.find(x => x && String(x.name || '').trim().toLowerCase() === k);
		if (!pl) return null;
		return { runs: pl.runScored ?? 0, balls: pl.ballFaced ?? 0 };
	};
	const ord = (n) => {
		const s = ["th", "st", "nd", "rd"], v = n % 100;
		return n + (s[(v - 20) % 10] || s[v] || s[0]);
	};

	// Resolve per-partnership batter contributions accurately across wickets
	const resolved = partArr.map(p => {
		const names = Array.isArray(p.batsmen) ? p.batsmen : ['Batter 1', 'Batter 2'];
		const b1 = names[0] || 'Batter 1';
		const b2 = names[1] || 'Batter 2';
		const c1 = (p.contributions && p.contributions[b1]) ? { ...p.contributions[b1] } : null;
		const c2 = (p.contributions && p.contributions[b2]) ? { ...p.contributions[b2] } : null;
		return { p, b1, b2, c1, c2 };
	});

	// Pass 1: unique batters (appeared in only 1 partnership)
	resolved.forEach(item => {
		const k1 = String(item.b1).trim().toLowerCase();
		const k2 = String(item.b2).trim().toLowerCase();
		if (!item.c1 && appearCount[k1] === 1) item.c1 = findBatterStats(item.b1);
		if (!item.c2 && appearCount[k2] === 1) item.c2 = findBatterStats(item.b2);
	});

	// Pass 2: deduce remaining batter when partner is known in a partnership
	for (let pass = 0; pass < 3; pass++) {
		resolved.forEach(item => {
			if (item.c1 && !item.c2) {
				item.c2 = {
					runs: Math.max(0, (item.p.runs || 0) - (item.c1.runs || 0)),
					balls: Math.max(0, (item.p.balls || 0) - (item.c1.balls || 0))
				};
			} else if (item.c2 && !item.c1) {
				item.c1 = {
					runs: Math.max(0, (item.p.runs || 0) - (item.c2.runs || 0)),
					balls: Math.max(0, (item.p.balls || 0) - (item.c2.balls || 0))
				};
			}
		});
	}

	// Pass 3: for any still-unresolved batter, subtract already-attributed runs/balls from total
	resolved.forEach(item => {
		const fillFromRemaining = (name, cur) => {
			if (cur) return cur;
			const tot = findBatterStats(name);
			if (!tot) return null;
			const k = String(name).trim().toLowerCase();
			let usedR = 0, usedB = 0;
			resolved.forEach(other => {
				if (other === item) return;
				if (String(other.b1).trim().toLowerCase() === k && other.c1) { usedR += other.c1.runs || 0; usedB += other.c1.balls || 0; }
				if (String(other.b2).trim().toLowerCase() === k && other.c2) { usedR += other.c2.runs || 0; usedB += other.c2.balls || 0; }
			});
			return { runs: Math.max(0, tot.runs - usedR), balls: Math.max(0, tot.balls - usedB) };
		};
		item.c1 = fillFromRemaining(item.b1, item.c1);
		item.c2 = fillFromRemaining(item.b2, item.c2);
	});

	return resolved.map((item, idx) => {
		const { p, b1, b2, c1, c2 } = item;
		const fmtStat = (c) => c ? `<span class="fw-bold text-dark">${c.runs ?? 0}</span> <span class="text-muted">(${c.balls ?? 0})</span>` : '';
		const borderCls = idx < resolved.length - 1 ? 'border-bottom' : '';
		const activeStyle = p._isActive
			? 'background:#f4f9f6;border:1px solid #c6e2d3;border-radius:10px;margin:8px 0;padding:10px 12px !important;'
			: '';
		const activeTag = p._isActive
			? `<span class="badge rounded-pill ms-1" style="background:#e6f4ec;color:#006837;border:1px solid #b7dfc8;font-size:8.5px;font-weight:800;padding:2px 6px;vertical-align:middle;">ACTIVE</span>`
			: '';
		const r1 = c1 ? Math.max(0, Number(c1.runs || 0)) : 0;
		const r2 = c2 ? Math.max(0, Number(c2.runs || 0)) : 0;
		const rSum = r1 + r2;
		const pct1 = rSum > 0 ? Math.round((r1 / rSum) * 100) : 50;
		const shareBar = rSum > 0
			? `<div style="display:flex;gap:1px;height:3px;border-radius:999px;overflow:hidden;background:#e2e8f0;margin-top:6px;"><div style="width:${pct1}%;background:#006837;"></div><div style="width:${100 - pct1}%;background:#94a3b8;"></div></div>`
			: '';
		return `<div class="d-flex align-items-center justify-content-between py-2 ${borderCls}" style="border-color:#f1f5f9 !important; gap:12px; ${activeStyle}">
			<div style="min-width:90px; flex-shrink:0;">
				<div class="fw-bold text-dark" style="font-size:15px;line-height:1.2;font-variant-numeric:tabular-nums;">${p.runs || 0} <span class="text-muted fw-semibold" style="font-size:11.5px;">(${p.balls || 0})</span></div>
				<div class="text-muted mt-1" style="font-size:10.5px;font-weight:600;">${ord(idx + 1)} Wkt${activeTag}</div>
				${shareBar}
			</div>
			<div class="ps-3 border-start" style="border-color:#e2e8f0 !important; flex: 1 1 0%; min-width: 140px;">
				<div class="d-flex justify-content-between align-items-center py-1 border-bottom" style="font-size:12.5px;border-color:rgba(148,163,184,0.18) !important; gap:10px;">
					<span class="text-dark fw-semibold text-truncate">${b1}</span>
					<span class="text-nowrap" style="font-size:12px;font-variant-numeric:tabular-nums;">${fmtStat(c1)}</span>
				</div>
				<div class="d-flex justify-content-between align-items-center py-1" style="font-size:12.5px; gap:10px;">
					<span class="text-dark fw-semibold text-truncate">${b2}</span>
					<span class="text-nowrap" style="font-size:12px;font-variant-numeric:tabular-nums;">${fmtStat(c2)}</span>
				</div>
			</div>
		</div>`;
	}).join('');
};

/* ==========================================================================
   Match Info Tab populate
   ========================================================================== */
let updateInfoTab = (match, track) => {
	let infoTournament = document.querySelector("#dash-info-tournament");
	let infoVenue = document.querySelector("#dash-info-venue");
	let infoDatetime = document.querySelector("#dash-info-datetime");
	let infoUmpires = document.querySelector("#dash-info-umpires");
	let infoTossWon = document.querySelector("#dash-info-toss-won");
	let infoTossDecision = document.querySelector("#dash-info-toss-decision");
	let infoTarget = document.querySelector("#dash-info-target");
	let infoOrganizer = document.querySelector("#dash-info-organizer");
	let infoScorer = document.querySelector("#dash-info-scorer");
	let infoStatus = document.querySelector("#dash-info-status");

	let currentUser = {};
	try { currentUser = JSON.parse(localStorage.getItem("user") || "{}"); } catch (e) { }
	let isTournMatch = Boolean(match.tournament_id || match.tournamentId);
	let scorerName = match.scorer_name || currentUser.name || "Match Scorer";
	let organizerName = match.organizer_name || (isTournMatch ? "Tournament Committee" : (match.scorer_name || currentUser.name || "Individual Organizer"));

	if (infoTournament) infoTournament.innerText = match.title || "Summer Cup 2025";
	if (infoVenue) infoVenue.innerText = match.venue || "Turf Arena Nagpur";
	if (infoDatetime) infoDatetime.innerText = match.startTime ? match.startTime.replace("T", " ") : "2026-05-30 09:00";
	if (infoUmpires) infoUmpires.innerText = "2 Umpires (Official)";
	if (infoTossWon) infoTossWon.innerText = match.tossWonBy || "-";
	if (infoTossDecision) infoTossDecision.innerText = match.tossDecision ? (match.tossDecision === 'bat' ? 'Batting first' : 'Bowling first') : "-";
	if (infoOrganizer) infoOrganizer.innerText = organizerName;
	if (infoScorer) infoScorer.innerText = scorerName;
	if (typeof window.startMatchViewerHeartbeat === "function" && (match.dbMatchId || match.id)) {
		window.startMatchViewerHeartbeat(match.dbMatchId || match.id, "play-live-viewers");
	}

	if (infoTarget) {
		if (match.runningInnings == 1) {
			infoTarget.innerText = `${match.teamScoreboard[1 - track].totalRunScored + 1} runs`;
		} else {
			infoTarget.innerText = "N/A (Innings 1)";
		}
	}

	if (infoStatus) {
		infoStatus.innerText = match.verdictFlag === 4 ? "Completed" : "Running";
		infoStatus.className = match.verdictFlag === 4 ? "text-success fw-bold" : "text-danger fw-bold animate-pulse";
	}

	renderSquadSubTab(match);
	renderMatchCompareAndH2H(match);
};

window.switchInfoSubTab = (tabName) => {
	let btns = document.querySelectorAll("#info-subtab-bar .info-sub-btn");
	btns.forEach(b => {
		let active = b.getAttribute("data-subtab") === tabName;
		b.classList.toggle("active", active);
		b.style.background = active ? "#1e293b" : "transparent";
		b.style.color = active ? "#ffffff" : "#475569";
	});
	["info", "squad", "compare", "h2h"].forEach(k => {
		let p = document.getElementById("info-sub-" + k);
		if (p) {
			p.classList.toggle("hidden", k !== tabName);
			p.style.display = (k === tabName) ? "block" : "none";
		}
	});
};

window.openSquadPlayerProfile = (playerId, playerName) => {
	let idNum = parseInt(playerId, 10) || 0;
	if (idNum > 0 && typeof window.viewPlayerProfile === "function") {
		window.viewPlayerProfile(idNum);
	} else if (typeof window.viewPlayerProfileByName === "function" && playerName) {
		window.viewPlayerProfileByName(playerName);
	} else if (typeof window.viewCareerProfile === "function" && playerName) {
		window.viewCareerProfile(idNum || null, playerName);
	}
};

window.openSquadTeamDetail = (teamId, teamName) => {
	let idNum = parseInt(teamId, 10) || 0;
	if (idNum > 0 && typeof window.viewTeamDetail === "function") {
		window.viewTeamDetail(idNum);
		return;
	}
	if (!teamName || typeof window.viewTeamDetail !== "function") return;
	fetch("app/api.php?action=list_teams")
		.then(r => r.json())
		.then(res => {
			if (res && res.status === "success" && Array.isArray(res.data)) {
				let found = res.data.find(t => (t.name || "").trim().toLowerCase() === teamName.trim().toLowerCase());
				if (found && found.id) window.viewTeamDetail(found.id);
			}
		}).catch(() => { });
};

let renderSquadSubTab = (match) => {
	let el = document.getElementById("dash-squad-container");
	if (!el || !match) return;
	let t0 = (match.teams && match.teams[0]) || "Team 1";
	let t1 = (match.teams && match.teams[1]) || "Team 2";
	let t0Id = (match.teamIds && match.teamIds[0]) || match.team1_id || 0;
	let t1Id = (match.teamIds && match.teamIds[1]) || match.team2_id || 0;
	let l0 = (match.teamLineUp && match.teamLineUp[0]) || [];
	let l1 = (match.teamLineUp && match.teamLineUp[1]) || [];
	let cap0 = (match.teamCaptains && match.teamCaptains[0]) || "";
	let cap1 = (match.teamCaptains && match.teamCaptains[1]) || "";

	let esc = (s) => String(s || "").replace(/\\/g, "\\\\").replace(/'/g, "\\'").replace(/"/g, "&quot;");

	let paintSquad = (list0, list1) => {
		let renderList = (players, capName, accent) => {
			if (!players.length) return `<div class="text-muted small py-2 text-center">No players added</div>`;
			return players.map((p, idx) => {
				let name = p.name || `Player ${idx + 1}`;
				let pid = p.id || p.player_id || 0;
				let isCap = p.isCaptain || (capName && name.toLowerCase() === capName.toLowerCase());
				let roleBadge = p.role ? `<span style="font-size:9px;font-weight:700;color:#64748b;text-transform:uppercase;background:#f1f5f9;padding:2px 6px;border-radius:4px;">${p.role}</span>` : "";
				let capBadge = isCap ? `<span style="font-size:9px;font-weight:800;color:#fff;background:${accent};padding:1px 5px;border-radius:4px;margin-left:5px;">C</span>` : "";
				let initial = name.trim().charAt(0).toUpperCase() || "P";
				let avatar = (p.profile_image && String(p.profile_image).trim())
					? `<img src="${p.profile_image}" style="width:26px;height:26px;border-radius:50%;object-fit:cover;flex-shrink:0;border:1px solid #e2e8f0;" onerror="this.style.display='none'">`
					: `<span style="width:26px;height:26px;border-radius:50%;background:#f1f5f9;color:#475569;font-size:11px;font-weight:800;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;">${initial}</span>`;

				return `<div onclick="window.openSquadPlayerProfile('${pid}', '${esc(name)}')" style="display:flex;justify-content:space-between;align-items:center;padding:8px 10px;border-bottom:1px solid #f1f5f9;font-size:12px;cursor:pointer;transition:background .15s;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background='transparent'">
					<span style="display:flex;align-items:center;gap:8px;min-width:0;">
						${avatar}
						<span style="font-weight:700;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${name}${capBadge}</span>
					</span>
					<span style="display:flex;align-items:center;gap:6px;flex-shrink:0;">
						${roleBadge}
						<i class="fas fa-chevron-right" style="font-size:10px;color:#94a3b8;"></i>
					</span>
				</div>`;
			}).join("");
		};

		el.innerHTML = `
			<div class="row g-2">
				<div class="col-12 col-md-6">
					<div style="background:#fff;border:1px solid var(--br);border-radius:12px;overflow:hidden;">
						<div onclick="window.openSquadTeamDetail('${t0Id}', '${esc(t0)}')" style="padding:9px 12px;background:rgba(26,115,232,.08);border-bottom:1px solid var(--br);font-size:12px;font-weight:800;color:#1A73E8;display:flex;justify-content:space-between;align-items:center;cursor:pointer;">
							<span>${t0} (${list0.length})</span>
							<span style="font-size:10px;font-weight:700;">View Team <i class="fas fa-chevron-right ms-1"></i></span>
						</div>
						${renderList(list0, cap0, "#1A73E8")}
					</div>
				</div>
				<div class="col-12 col-md-6">
					<div style="background:#fff;border:1px solid var(--br);border-radius:12px;overflow:hidden;">
						<div onclick="window.openSquadTeamDetail('${t1Id}', '${esc(t1)}')" style="padding:9px 12px;background:rgba(15,157,88,.08);border-bottom:1px solid var(--br);font-size:12px;font-weight:800;color:#0F9D58;display:flex;justify-content:space-between;align-items:center;cursor:pointer;">
							<span>${t1} (${list1.length})</span>
							<span style="font-size:10px;font-weight:700;">View Team <i class="fas fa-chevron-right ms-1"></i></span>
						</div>
						${renderList(list1, cap1, "#0F9D58")}
					</div>
				</div>
			</div>`;
	};

	// Paint immediately with local lineup, then enrich player IDs/avatars from DB squad if available
	paintSquad(l0, l1);

	let mergeDb = (localList, dbList) => {
		if (!Array.isArray(dbList) || !dbList.length) return localList;
		if (!localList.length) return dbList;
		return localList.map(lp => {
			let matchDb = dbList.find(dp => (dp.name || "").trim().toLowerCase() === (lp.name || "").trim().toLowerCase());
			return matchDb ? { ...lp, id: lp.id || matchDb.id, profile_image: lp.profile_image || matchDb.profile_image, role: lp.role || matchDb.role } : lp;
		});
	};

	if (window._cachedSquadTeamKey === `${t0}|${t1}` && window._cachedSquadLists) {
		paintSquad(mergeDb(l0, window._cachedSquadLists[0]), mergeDb(l1, window._cachedSquadLists[1]));
		return;
	}

	Promise.all([
		fetch(`app/api.php?action=get_team_squad&team_id=${t0Id}&team_name=${encodeURIComponent(t0)}`).then(r => r.json()).catch(() => null),
		fetch(`app/api.php?action=get_team_squad&team_id=${t1Id}&team_name=${encodeURIComponent(t1)}`).then(r => r.json()).catch(() => null)
	]).then(([r0, r1]) => {
		let d0 = (r0 && r0.status === "success" && Array.isArray(r0.data)) ? r0.data : [];
		let d1 = (r1 && r1.status === "success" && Array.isArray(r1.data)) ? r1.data : [];
		window._cachedSquadTeamKey = `${t0}|${t1}`;
		window._cachedSquadLists = [d0, d1];
		paintSquad(mergeDb(l0, d0), mergeDb(l1, d1));
	});
};

let renderMatchCompareAndH2H = (match) => {
	let compareEl = document.getElementById("dash-compare-container");
	let h2hEl = document.getElementById("dash-h2h-container");
	if (!compareEl && !h2hEl) return;
	if (!match || !match.teams) return;

	let t0Name = (match.teams[0] || "Team 1").trim();
	let t1Name = (match.teams[1] || "Team 2").trim();
	let t0Key = t0Name.toLowerCase();
	let t1Key = t1Name.toLowerCase();

	let buildAndPaint = (allMatches) => {
		let initTeamStats = () => ({
			matches: 0, won: 0, lost: 0,
			highScore: 0, lowScore: null,
			playerRuns: {}, playerWickets: {}
		});
		let s0 = initTeamStats();
		let s1 = initTeamStats();
		let h2hList = [];
		let h2h0Wins = 0, h2h1Wins = 0, h2hTies = 0;

		let list = Array.isArray(allMatches) ? [...allMatches] : [];
		// Include current live match if not already in DB list (by matchUuid)
		let curUuid = match.matchUuid || "";
		if (!curUuid || !list.some(m => (m.match_uuid && m.match_uuid === curUuid) || (m.match_data && String(m.match_data).includes(curUuid)))) {
			list.unshift({
				team1: t0Name,
				team2: t1Name,
				venue: match.venue || "",
				start_time: match.startTime || "",
				status: match.verdictFlag === 4 ? "Completed" : "Running",
				winner: match.winner || "",
				match_data: match
			});
		}

		list.forEach(row => {
			let parsed = null;
			if (row.match_data) {
				if (typeof row.match_data === "string") {
					try { parsed = JSON.parse(row.match_data); } catch (e) { parsed = null; }
				} else if (typeof row.match_data === "object") {
					parsed = row.match_data;
				}
			}
			let mT0 = ((parsed && parsed.teams && parsed.teams[0]) || row.team1 || "").trim();
			let mT1 = ((parsed && parsed.teams && parsed.teams[1]) || row.team2 || "").trim();
			let k0 = mT0.toLowerCase();
			let k1 = mT1.toLowerCase();
			let winner = (row.winner || (parsed && parsed.winner) || "").trim().toLowerCase();
			let isDone = (row.status === "Completed") || (parsed && parsed.verdictFlag === 4) || !!winner;

			let processTeamInMatch = (statsObj, teamKey, teamIdxInRow) => {
				statsObj.matches += 1;
				if (isDone && winner) {
					if (winner === teamKey) statsObj.won += 1;
					else if (!winner.includes("tie") && !winner.includes("draw")) statsObj.lost += 1;
				}
				if (parsed && parsed.teamScoreboard && parsed.teamScoreboard[teamIdxInRow]) {
					let sb = parsed.teamScoreboard[teamIdxInRow];
					let sc = parseInt(sb.totalRunScored, 10) || 0;
					let bp = parseInt(sb.ballsPlayed, 10) || 0;
					if (bp > 0 || sc > 0) {
						if (sc > statsObj.highScore) statsObj.highScore = sc;
						if (statsObj.lowScore === null || sc < statsObj.lowScore) statsObj.lowScore = sc;
					}
				}
				if (parsed && parsed.teamLineUp && Array.isArray(parsed.teamLineUp[teamIdxInRow])) {
					parsed.teamLineUp[teamIdxInRow].forEach(p => {
						if (!p || !p.name) return;
						let r = parseInt(p.runScored, 10) || 0;
						let w = parseInt(p.wicketTaken, 10) || 0;
						statsObj.playerRuns[p.name] = (statsObj.playerRuns[p.name] || 0) + r;
						statsObj.playerWickets[p.name] = (statsObj.playerWickets[p.name] || 0) + w;
					});
				}
			};

			if (k0 === t0Key) processTeamInMatch(s0, t0Key, 0);
			else if (k1 === t0Key) processTeamInMatch(s0, t0Key, 1);

			if (k0 === t1Key) processTeamInMatch(s1, t1Key, 0);
			else if (k1 === t1Key) processTeamInMatch(s1, t1Key, 1);

			// Head-to-Head check
			if ((k0 === t0Key && k1 === t1Key) || (k0 === t1Key && k1 === t0Key)) {
				if (isDone) {
					if (winner === t0Key) h2h0Wins += 1;
					else if (winner === t1Key) h2h1Wins += 1;
					else h2hTies += 1;
				}
				let sb0 = parsed && parsed.teamScoreboard ? parsed.teamScoreboard[k0 === t0Key ? 0 : 1] : null;
				let sb1 = parsed && parsed.teamScoreboard ? parsed.teamScoreboard[k0 === t0Key ? 1 : 0] : null;
				h2hList.push({
					venue: row.venue || (parsed && parsed.venue) || "Ground",
					date: (typeof window.formatCricDateTime === 'function' ? window.formatCricDateTime(row.start_time || (parsed && parsed.startTime) || "", false) : ((row.start_time || (parsed && parsed.startTime) || "").split("T")[0])) || "Recent",
					s0: sb0 ? `${sb0.totalRunScored || 0}/${sb0.wicketFall || 0}` : "-",
					s1: sb1 ? `${sb1.totalRunScored || 0}/${sb1.wicketFall || 0}` : "-",
					winner: (row.winner || (parsed && parsed.winner) || (isDone ? "Tied" : "Live"))
				});
			}
		});

		let topOf = (mapObj, fallbackName) => {
			let bestName = fallbackName;
			let bestVal = 0;
			Object.keys(mapObj).forEach(n => {
				if (mapObj[n] > bestVal) {
					bestVal = mapObj[n];
					bestName = n;
				}
			});
			return { name: bestName, val: bestVal };
		};

		let winPct0 = s0.matches > 0 ? ((s0.won / s0.matches) * 100).toFixed(1) : "0.0";
		let winPct1 = s1.matches > 0 ? ((s1.won / s1.matches) * 100).toFixed(1) : "0.0";
		let low0 = s0.lowScore !== null ? s0.lowScore : 0;
		let low1 = s1.lowScore !== null ? s1.lowScore : 0;
		let topRun0 = topOf(s0.playerRuns, t0Name);
		let topRun1 = topOf(s1.playerRuns, t1Name);
		let topWkt0 = topOf(s0.playerWickets, t0Name);
		let topWkt1 = topOf(s1.playerWickets, t1Name);

		let mirrorRow = (label, v0, v1, disp0, disp1) => {
			let maxV = Math.max(1, parseFloat(v0) || 0, parseFloat(v1) || 0);
			let pct0 = Math.min(100, Math.round(((parseFloat(v0) || 0) / maxV) * 100));
			let pct1 = Math.min(100, Math.round(((parseFloat(v1) || 0) / maxV) * 100));
			return `
			<div style="display:grid;grid-template-columns:1fr auto 1fr;align-items:center;gap:8px;margin-bottom:10px;">
				<div style="display:flex;align-items:center;justify-content:flex-end;">
					<div style="flex:1;height:14px;display:flex;justify-content:flex-end;overflow:hidden;">
						<div style="width:${pct0}%;min-width:${pct0 > 0 ? '14%' : '0%'};height:14px;background:linear-gradient(90deg,#1d4ed8,#3b82f6);border-radius:7px 0 0 7px;transition:width .4s;"></div>
					</div>
					<span style="min-width:42px;text-align:center;background:#fff;border:1px solid #cbd5e1;border-radius:8px;padding:3px 6px;font-size:11.5px;font-weight:800;color:#0f172a;box-shadow:0 1px 3px rgba(0,0,0,.05);margin-left:-2px;z-index:1;">${disp0 !== undefined ? disp0 : v0}</span>
				</div>
				<div style="min-width:74px;text-align:center;font-size:11px;font-weight:700;color:#1e293b;">${label}</div>
				<div style="display:flex;align-items:center;justify-content:flex-start;">
					<span style="min-width:42px;text-align:center;background:#fff;border:1px solid #cbd5e1;border-radius:8px;padding:3px 6px;font-size:11.5px;font-weight:800;color:#0f172a;box-shadow:0 1px 3px rgba(0,0,0,.05);margin-right:-2px;z-index:1;">${disp1 !== undefined ? disp1 : v1}</span>
					<div style="flex:1;height:14px;display:flex;justify-content:flex-start;overflow:hidden;">
						<div style="width:${pct1}%;min-width:${pct1 > 0 ? '14%' : '0%'};height:14px;background:linear-gradient(90deg,#16a34a,#4ade80);border-radius:0 7px 7px 0;transition:width .4s;"></div>
					</div>
				</div>
			</div>`;
		};

		if (compareEl) {
			compareEl.innerHTML = `
			<div style="background:#fff;border:1px solid var(--br);border-radius:14px;padding:14px 12px;box-shadow:0 2px 8px rgba(0,0,0,.03);">
				<div style="display:flex;justify-content:space-between;align-items:center;padding-bottom:10px;margin-bottom:12px;border-bottom:1px solid #f1f5f9;">
					<span style="font-size:12px;font-weight:900;color:#1A73E8;text-transform:uppercase;">${t0Name}</span>
					<span style="font-size:12px;font-weight:900;color:#0F9D58;text-transform:uppercase;">${t1Name}</span>
				</div>
				${mirrorRow("Matches", s0.matches, s1.matches)}
				${mirrorRow("Won", s0.won, s1.won)}
				${mirrorRow("Lost", s0.lost, s1.lost)}
				${mirrorRow("Win %", winPct0, winPct1, winPct0, winPct1)}
				${mirrorRow("High Score", s0.highScore, s1.highScore)}
				${mirrorRow("Low Score", low0, low1)}

				<div style="border-top:1px solid #f1f5f9;margin-top:14px;padding-top:12px;">
					<div style="text-align:center;font-size:11.5px;font-weight:800;color:#0f172a;margin-bottom:8px;">Most Runs</div>
					${mirrorRow("", topRun0.val, topRun1.val)}
					<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:-2px;margin-bottom:12px;">
						<div onclick="window.openSquadPlayerProfile(0, '${String(topRun0.name).replace(/'/g, "\\'")}')" style="border:1px solid #e2e8f0;border-radius:7px;padding:5px 8px;text-align:center;font-size:11px;font-weight:700;color:#1e293b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;cursor:pointer;">${topRun0.name}</div>
						<div onclick="window.openSquadPlayerProfile(0, '${String(topRun1.name).replace(/'/g, "\\'")}')" style="border:1px solid #e2e8f0;border-radius:7px;padding:5px 8px;text-align:center;font-size:11px;font-weight:700;color:#1e293b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;cursor:pointer;">${topRun1.name}</div>
					</div>

					<div style="text-align:center;font-size:11.5px;font-weight:800;color:#0f172a;margin-bottom:8px;">Most Wickets</div>
					${mirrorRow("", topWkt0.val, topWkt1.val)}
					<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:-2px;">
						<div onclick="window.openSquadPlayerProfile(0, '${String(topWkt0.name).replace(/'/g, "\\'")}')" style="border:1px solid #e2e8f0;border-radius:7px;padding:5px 8px;text-align:center;font-size:11px;font-weight:700;color:#1e293b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;cursor:pointer;">${topWkt0.name}</div>
						<div onclick="window.openSquadPlayerProfile(0, '${String(topWkt1.name).replace(/'/g, "\\'")}')" style="border:1px solid #e2e8f0;border-radius:7px;padding:5px 8px;text-align:center;font-size:11px;font-weight:700;color:#1e293b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;cursor:pointer;">${topWkt1.name}</div>
					</div>
				</div>
			</div>`;
		}

		if (h2hEl) {
			let rowsHtml = h2hList.slice(0, 8).map(item => `
				<div style="display:flex;justify-content:space-between;align-items:center;padding:9px 12px;border-bottom:1px solid #f1f5f9;font-size:11.5px;">
					<div>
						<div style="font-weight:800;color:#0f172a;">${t0Name} (${item.s0}) vs ${t1Name} (${item.s1})</div>
						<div style="font-size:10px;color:#64748b;">${item.date} • ${item.venue}</div>
					</div>
					<span style="font-size:10px;font-weight:800;padding:3px 8px;border-radius:6px;background:#f1f5f9;color:#1e293b;">${item.winner}</span>
				</div>`).join("");

			h2hEl.innerHTML = `
			<div style="background:#fff;border:1px solid var(--br);border-radius:14px;padding:14px 12px;margin-bottom:12px;">
				<div style="text-align:center;font-size:11px;font-weight:800;color:#64748b;text-transform:uppercase;margin-bottom:10px;">Head to Head (${h2hList.length} Matches)</div>
				<div style="display:grid;grid-template-columns:1fr auto 1fr;align-items:center;text-align:center;gap:10px;">
					<div>
						<div style="font-size:20px;font-weight:900;color:#1A73E8;">${h2h0Wins}</div>
						<div style="font-size:11px;font-weight:800;color:#0f172a;">${t0Name}</div>
					</div>
					<div>
						<div style="font-size:14px;font-weight:800;color:#64748b;">${h2hTies}</div>
						<div style="font-size:9.5px;font-weight:700;color:#94a3b8;">TIE / NR</div>
					</div>
					<div>
						<div style="font-size:20px;font-weight:900;color:#0F9D58;">${h2h1Wins}</div>
						<div style="font-size:11px;font-weight:800;color:#0f172a;">${t1Name}</div>
					</div>
				</div>
			</div>
			<div style="background:#fff;border:1px solid var(--br);border-radius:14px;overflow:hidden;">
				<div style="padding:9px 12px;background:#f8fafc;border-bottom:1px solid var(--br);font-size:11px;font-weight:800;color:#475569;">PAST MEETINGS</div>
				${rowsHtml || '<div class="text-center py-3 text-muted small">No head-to-head matches found yet.</div>'}
			</div>`;
		}
	};

	let now = Date.now();
	if (window._cachedMatchesList && window._cachedMatchesTs && (now - window._cachedMatchesTs < 30000)) {
		buildAndPaint(window._cachedMatchesList);
		return;
	}
	fetch("app/api.php?action=list")
		.then(r => r.json())
		.then(res => {
			if (res && res.status === "success" && Array.isArray(res.data)) {
				window._cachedMatchesList = res.data;
				window._cachedMatchesTs = Date.now();
				buildAndPaint(res.data);
			} else {
				buildAndPaint([]);
			}
		})
		.catch(() => buildAndPaint([]));
};

window.ensureTeamLineUp = (match) => {
	if (!match) return;
	if (!Array.isArray(match.teamLineUp)) match.teamLineUp = [[], []];
	if (!Array.isArray(match.teamLineUp[0])) match.teamLineUp[0] = [];
	if (!Array.isArray(match.teamLineUp[1])) match.teamLineUp[1] = [];
	const teams = match.teams || ['Team 1', 'Team 2'];
	const sb = match.teamScoreboard || [
		{ totalRunScored: 0, wicketFall: 0, ballsPlayed: 0, runsFromExtras: 0 },
		{ totalRunScored: 0, wicketFall: 0, ballsPlayed: 0, runsFromExtras: 0 }
	];

	let createdDummyLineup = [false, false];
	for (let tIdx = 0; tIdx < 2; tIdx++) {
		if (match.teamLineUp[tIdx].length > 0) continue;
		createdDummyLineup[tIdx] = true;
		const teamName = teams[tIdx] || `Team ${tIdx + 1}`;
		for (let i = 1; i <= 11; i++) {
			const role = i <= 5 ? 'bat' : (i <= 9 ? 'bowl' : (i === 10 ? 'wk' : 'all_r'));
			match.teamLineUp[tIdx].push({
				name: `${teamName} Player ${i}`,
				role: role,
				profile_image: null,
				runScored: 0,
				ballFaced: 0,
				fourHitted: 0,
				sixHitted: 0,
				wicketTaken: 0,
				ballBowled: 0,
				runGiven: 0,
				maidenGiven: 0,
				dotGiven: 0,
				fourConsidered: 0,
				sixConsidered: 0,
				wideGiven: 0,
				noBallGiven: 0,
				hasBatted: false,
				hasBowled: false,
				status: 'yet to bat',
				gotOut: false,
				batPosition: i,
				bowlPosition: 12
			});
		}
	}

	for (let tIdx = 0; tIdx < 2; tIdx++) {
		if (!createdDummyLineup[tIdx]) continue;
		const hasAnyRealBatStats = match.teamLineUp[tIdx].some(p => p && (p.hasBatted || (p.ballFaced || 0) > 0 || (p.runScored || 0) > 0));
		if (hasAnyRealBatStats) continue;
		const teamScore = sb[tIdx] || { totalRunScored: 0, wicketFall: 0, ballsPlayed: 0, runsFromExtras: 0 };
		const runs = parseInt(teamScore.totalRunScored) || 0;
		const wickets = parseInt(teamScore.wicketFall) || 0;
		const balls = parseInt(teamScore.ballsPlayed) || 0;
		const extras = parseInt(teamScore.runsFromExtras) || 0;

		const teamName = teams[tIdx] || `Team ${tIdx + 1}`;
		const oppTeamName = teams[1 - tIdx] || `Team ${2 - tIdx}`;

		const batsmenBatted = Math.min(11, wickets + 2);
		let remainingRuns = Math.max(0, runs - extras);
		let remainingBalls = balls;

		for (let i = 0; i < batsmenBatted; i++) {
			const player = match.teamLineUp[tIdx][i];
			player.hasBatted = true;

			let pRuns = 0;
			let pBalls = 0;

			if (i === batsmenBatted - 1) {
				pRuns = remainingRuns;
				pBalls = remainingBalls;
			} else {
				const share = 1 / (batsmenBatted - i);
				pRuns = Math.round(remainingRuns * share * (0.6 + Math.random() * 0.8));
				pRuns = Math.min(remainingRuns, pRuns);

				pBalls = Math.round(remainingBalls * share * (0.6 + Math.random() * 0.8));
				pBalls = Math.min(remainingBalls, pBalls);
			}

			remainingRuns -= pRuns;
			remainingBalls -= pBalls;

			player.runScored = pRuns;
			player.ballFaced = pBalls;
			player.fourHitted = Math.floor(pRuns * 0.1);
			player.sixHitted = Math.floor(pRuns * 0.05);

			if (i < wickets) {
				player.gotOut = true;
				const bowlerNum = 6 + (i % 4);
				player.status = `c ${oppTeamName} Player 10 b ${oppTeamName} Player ${bowlerNum}`;
			} else {
				player.status = 'not out';
			}
		}

		const bIndices = [5, 6, 7, 8];
		let remainingWickets = wickets;
		let remainingRunsConceded = runs;
		let remainingBallsBowled = balls;

		bIndices.forEach((bIdx, idx) => {
			const bowler = match.teamLineUp[1 - tIdx][bIdx];
			if (!bowler) return;
			bowler.hasBowled = true;
			bowler.bowlPosition = idx + 1;

			let bWkts = 0;
			let bRuns = 0;
			let bBalls = 0;

			if (idx === bIndices.length - 1) {
				bWkts = remainingWickets;
				bRuns = remainingRunsConceded;
				bBalls = remainingBallsBowled;
			} else {
				const share = 1 / (bIndices.length - idx);
				bWkts = Math.round(remainingWickets * share * (0.5 + Math.random() * 1.0));
				bWkts = Math.min(remainingWickets, bWkts);

				bRuns = Math.round(remainingRunsConceded * share * (0.6 + Math.random() * 0.8));
				bRuns = Math.min(remainingRunsConceded, bRuns);

				bBalls = Math.round(remainingBallsBowled * share * (0.7 + Math.random() * 0.6));
				bBalls = Math.min(remainingBallsBowled, bBalls);
			}

			remainingWickets -= bWkts;
			remainingRunsConceded -= bRuns;
			remainingBallsBowled -= bBalls;

			bowler.wicketTaken = bWkts;
			bowler.runGiven = bRuns;
			bowler.ballBowled = bBalls;
			bowler.dotGiven = Math.floor(bBalls * 0.45);
			bowler.fourConsidered = Math.floor(bRuns * 0.1);
			bowler.sixConsidered = Math.floor(bRuns * 0.05);
		});
	}

	localStorage.setItem("match", JSON.stringify(match));
};

let loadFullScorecard = (track) => {
	let tVal = (typeof track === 'object' && track !== null) ? (track.track !== undefined ? track.track : 0) : (parseInt(track) || 0);
	let passedId = (typeof track === 'object' && track !== null && track.id) ? track.id : null;
	let explicitMatch = (typeof track === 'object' && track !== null && track.matchData) ? track.matchData : null;
	track = tVal;
	window._currentScorecardTrack = track;
	let localMatch = null;
	try { localMatch = JSON.parse(localStorage.getItem("match")); } catch (e) { }
	let match = explicitMatch
		|| (window._scActiveViewerMatch && (!passedId || Number(window._scActiveViewerMatch.dbMatchId || window._scActiveViewerMatch.id || 0) === Number(passedId)) ? window._scActiveViewerMatch : null)
		|| localMatch;
	if (!match) return;

	let targetMatchId = passedId || match.dbMatchId || null;
	window._scFreshLoadedMap = window._scFreshLoadedMap || {};
	if (targetMatchId && !window._scFreshLoadedMap[targetMatchId]) {
		window._scFreshLoadedMap[targetMatchId] = true;
		fetch(`app/api.php?action=load&id=${targetMatchId}&_t=${Date.now()}`)
			.then(r => r.json())
			.then(res => {
				if (res && res.status === "success" && res.data) {
					window._scActiveViewerMatch = res.data;
					window._scLastRenderedMatch = res.data;
					if (typeof window._scWriteSafeLocalMatch === 'function') {
						window._scWriteSafeLocalMatch(res.data, targetMatchId);
					} else {
						localStorage.setItem("match", JSON.stringify(res.data));
					}
					loadFullScorecard({ track: window._currentScorecardTrack || track, id: targetMatchId, matchData: res.data });
				}
			}).catch(() => { });
	}
	if (!match.teams || !Array.isArray(match.teams)) return;
	window._scActiveViewerMatch = match;
	if (!window._scLastRenderedMatch || Number(window._scLastRenderedMatch.dbMatchId || window._scLastRenderedMatch.id || 0) !== Number(targetMatchId || 0)) {
		window._scLastRenderedMatch = match;
	}
	if (targetMatchId && (match.status === 'running' || match.verdictFlag < 4)) {
		if (typeof window.startScorecardLivePolling === 'function' && (!window._scorecardLivePollInterval || Number(window._scorecardLivePollId) !== Number(targetMatchId))) {
			window.startScorecardLivePolling(targetMatchId);
		}
	}

	let isFinishedMatch = match && (
		match.status === 'completed' ||
		match.status === 'finalized' ||
		match.status === 'abandoned' ||
		match.status === 'cancelled' ||
		match.verdictFlag == 4 ||
		(match.verdict && /won|tied|drawn|abandoned|cancelled|no result/i.test(match.verdict))
	);
	let isLive = !isFinishedMatch && (match.status === 'running' || match.status === 'live' || match.verdictFlag < 4);
	let sumTabItem = document.getElementById("sc-tab-summary-item");
	if (sumTabItem) sumTabItem.classList.toggle("d-none", isLive);
	if (typeof window.populateLiveMatchPanel === 'function') window.populateLiveMatchPanel(match);

	// Populate Match Hero Card (1st Image Compact Style)
	let heroCard = document.getElementById("sc-live-hero-card");
	if (heroCard) {
		let sb0 = (match.teamScoreboard && match.teamScoreboard[0]) ? match.teamScoreboard[0] : { totalRunScored: 0, wicketFall: 0, ballsPlayed: 0 };
		let sb1 = (match.teamScoreboard && match.teamScoreboard[1]) ? match.teamScoreboard[1] : { totalRunScored: 0, wicketFall: 0, ballsPlayed: 0 };
		let activeBatIdx = (match.teams && match.batting === match.teams[1]) ? 1 : 0;
		let actSb = activeBatIdx === 1 ? sb1 : sb0;
		let otherSb = activeBatIdx === 1 ? sb0 : sb1;

		let t0Name = (match.teams && match.teams[0]) || "Team 1";
		let t1Name = (match.teams && match.teams[1]) || "Team 2";
		let otherName = activeBatIdx === 1 ? t0Name : t1Name;

		let hn0 = document.getElementById("sc-hero-name-0"), hn1 = document.getElementById("sc-hero-name-1");
		if (hn0) hn0.textContent = t0Name;
		if (hn1) hn1.textContent = t1Name;

		let renderHeroLogo = (idx, name) => {
			let el = document.getElementById("sc-hero-logo-" + idx);
			if (!el) return;
			let cache = window._cachedTeamLogos || {};
			let logo = (match.teamLogos && match.teamLogos[idx]) || cache[name] || (idx === 0 ? (match.team1_logo || match.team1Logo || '') : (match.team2_logo || match.team2Logo || ''));
			if (logo && logo.trim() !== '') {
				el.innerHTML = `<img src="${logo}" style="width:100%;height:100%;object-fit:cover;border-radius:50%;" alt="${name}" onerror="this.style.display='none';">`;
			} else {
				let init = (name || 'T').trim().split(/\s+/).map(w => w[0]).join('').substring(0, 2).toUpperCase();
				el.textContent = init;
			}
		};
		renderHeroLogo(0, t0Name);
		renderHeroLogo(1, t1Name);

		if (!window._cachedTeamLogos && !window._fetchingTeamLogosForHero) {
			window._fetchingTeamLogosForHero = true;
			fetch("app/api.php?action=list_teams").then(r => r.json()).then(res => {
				if (res && res.status === "success" && Array.isArray(res.data)) {
					let map = {};
					res.data.forEach(t => { if (t.name && t.logo) map[t.name] = t.logo; });
					window._cachedTeamLogos = map;
					renderHeroLogo(0, t0Name);
					renderHeroLogo(1, t1Name);
				}
			}).catch(() => { });
		}

		let bpoHero = getBallsPerOver(match);
		let actBalls = actSb.ballsPlayed || 0;
		let actRuns = actSb.totalRunScored || 0;
		let actWkts = actSb.wicketFall || 0;
		let actOv = formatOversFromBalls(actBalls, bpoHero);
		let actCrr = actBalls > 0 ? ((actRuns / actBalls) * bpoHero).toFixed(2) : "0.00";

		let elVerdict = document.getElementById("sc-hero-verdict");
		let elMainScore = document.getElementById("sc-hero-main-score");
		let elMainOvers = document.getElementById("sc-hero-main-overs");
		let elRrr = document.getElementById("sc-hero-rrr");
		let elCrr = document.getElementById("sc-hero-crr");
		let isSecondInnings = (match.runningInnings == 1 || Number(match.inning) === 2);
		let battingName = activeBatIdx === 1 ? t1Name : t0Name;

		if (elVerdict) {
			if (isSecondInnings) {
				let ob = otherSb.ballsPlayed || 0;
				elVerdict.textContent = `${otherName} - ${otherSb.totalRunScored || 0}/${otherSb.wicketFall || 0} (${formatOversFromBalls(ob, bpoHero)})`;
			} else {
				elVerdict.textContent = isLive ? "LIVE MATCH" : (match.verdict || "MATCH COMPLETED");
			}
		}
		if (elMainScore) elMainScore.textContent = `${actRuns}/${actWkts}`;
		if (elMainOvers) elMainOvers.textContent = `Overs: ${actOv} (${match.noOfOvers || 0})`;
		if (elCrr) elCrr.textContent = `CRR ${actCrr}`;
		let elChase = document.getElementById("sc-chase-banner");
		let isSummaryActive = document.getElementById("sc-tab-summary")?.classList.contains("active");
		if (elRrr) {
			if (isLive && isSecondInnings) {
				let target = Number(match.target) > 0 ? Number(match.target) : ((otherSb.totalRunScored || 0) + 1);
				let need = Math.max(0, target - actRuns);
				let remB = Math.max(0, ((match.noOfOvers || 0) * bpoHero) - actBalls);
				let rrrVal = remB > 0 ? ((need / remB) * bpoHero).toFixed(2) : "0.00";
				elRrr.textContent = `RRR ${rrrVal}`;
			} else {
				elRrr.textContent = isLive ? "LIVE" : "COMPLETED";
			}
		}
		if (elChase) {
			if (isLive && isSecondInnings && !isSummaryActive) {
				let safeStr = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
				let target = Number(match.target) > 0 ? Number(match.target) : ((otherSb.totalRunScored || 0) + 1);
				let need = target - actRuns;
				let remB = Math.max(0, ((match.noOfOvers || 0) * bpoHero) - actBalls);
				let maxWkts = Math.max(1, (parseInt(match.noOfPlayers, 10) || 11) - 1);
				elChase.classList.remove("d-none");
				if (need <= 0) {
					let wktsLeft = Math.max(1, maxWkts - actWkts);
					elChase.style.borderColor = "#E2E8F0";
					let winTxt = `${battingName} won by ${wktsLeft} ${wktsLeft === 1 ? 'wicket' : 'wickets'}`;
					elChase.innerHTML = window.formatMatchVerdictHighlight
						? window.formatMatchVerdictHighlight(winTxt)
						: `<strong style="color:#0F172A;font-weight:800;">${safeStr(battingName)}</strong> <strong class="cd-hl-win">won by ${wktsLeft} ${wktsLeft === 1 ? 'wicket' : 'wickets'}</strong>`;
				} else {
					elChase.style.borderColor = "#F87171";
					elChase.innerHTML = `${safeStr(battingName)} need <strong class="cd-hl-need-runs">${need} ${need === 1 ? 'run' : 'runs'}</strong> in <strong class="cd-hl-need-balls">${remB} ${remB === 1 ? 'ball' : 'balls'}</strong>`;
				}
			} else if (!isLive && !isSummaryActive && ((match.verdict && String(match.verdict).trim() !== '') || match.winner || isFinishedMatch)) {
				let safeStr = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
				let displayVerdict = (typeof window.formatCricketMatchResult === 'function')
					? window.formatCricketMatchResult(match)
					: (match.verdict || 'Match Completed');
				if (!displayVerdict) displayVerdict = match.verdict || 'Match Completed';
				elChase.classList.remove("d-none");
				elChase.style.borderColor = "#E2E8F0";
				elChase.style.color = "#0F172A";
				elChase.innerHTML = window.formatMatchVerdictHighlight
					? `<strong>${window.formatMatchVerdictHighlight(displayVerdict)}</strong>`
					: `<strong style="color:#0F172A;font-weight:800;">${safeStr(displayVerdict)}</strong>`;
			} else {
				elChase.classList.add("d-none");
				elChase.textContent = "";
			}
		}

		heroCard.classList.toggle("d-none", !!isSummaryActive);
	}

	window.ensureTeamLineUp(match);
	// Re-read match in case it was updated by ensureTeamLineUp
	try {
		let refreshed = JSON.parse(localStorage.getItem("match"));
		if (refreshed) match = refreshed;
	} catch (e) { }
	if (!match) return;
	if (!match.teamLineUp) match.teamLineUp = [[], []];
	if (!Array.isArray(match.teamLineUp[0])) match.teamLineUp[0] = [];
	if (!Array.isArray(match.teamLineUp[1])) match.teamLineUp[1] = [];

	let teamOneLabel = (match.teams && match.teams[0] ? match.teams[0] : "Team 1");
	let teamTwoLabel = (match.teams && match.teams[1] ? match.teams[1] : "Team 2");
	let teamOneNameEl = document.querySelector("#teamOneName");
	let teamTwoNameEl = document.querySelector("#teamTwoName");
	if (teamOneNameEl) {
		teamOneNameEl.innerHTML = teamOneLabel;
		teamOneNameEl.title = teamOneLabel;
	}
	if (teamTwoNameEl) {
		teamTwoNameEl.innerHTML = teamTwoLabel;
		teamTwoNameEl.title = teamTwoLabel;
	}

	let t1Card = document.querySelector("#teamOneCard");
	let t2Card = document.querySelector("#teamTwoCard");
	let t1Name = document.querySelector("#teamOneName");
	let t2Name = document.querySelector("#teamTwoName");
	if (t1Card) t1Card.classList.toggle("bg-dark", track == 0);
	if (t1Name) t1Name.classList.toggle("text-white", track == 0);
	if (t2Card) t2Card.classList.toggle("bg-dark", track != 0);
	if (t2Name) t2Name.classList.toggle("text-white", track != 0);

	let displayBatsman = "";
	let displayBowler = "";
	let yetToBatNames = [];

	let batsmanArray = (match.teamLineUp && Array.isArray(match.teamLineUp[track])) ? [...match.teamLineUp[track]] : [];
	batsmanArray.sort((x, y) => {
		let posX = x && x.batPosition !== undefined ? x.batPosition : 999;
		let posY = y && y.batPosition !== undefined ? y.batPosition : 999;
		if (posX < posY) {
			return -1;
		} else if (posX > posY) {
			return 1;
		} else {
			return 0;
		}
	});

	let isFinishedMatchForStrike = match && (
		match.status === 'completed' ||
		match.status === 'finalized' ||
		match.status === 'abandoned' ||
		match.status === 'cancelled' ||
		match.verdictFlag == 4 ||
		match.isMatchEnd === true
	);
	let activeStrikerName = String(match.onStrikeBatsman || "").trim().toLowerCase();
	let isActiveInnings = !isFinishedMatchForStrike && match.teams && String(match.batting || "").trim().toLowerCase() === String(match.teams[track] || "").trim().toLowerCase();

	for (let batsman of batsmanArray) {
		let battingStatus = String(batsman.status || "").trim().toLowerCase();
		let hasBatted = batsman.hasBatted === true || Number(batsman.runScored) > 0 || Number(batsman.ballFaced) > 0 || (battingStatus !== "" && battingStatus !== "yet to bat" && battingStatus !== "did not bat");
		if (!hasBatted) {
			yetToBatNames.push(batsman.name);
			continue;
		}

		let batsmanStrikeRate = (
			(batsman.runScored * 100) /
			batsman.ballFaced
		).toFixed(2);
		if (batsman.ballFaced == 0) {
			batsmanStrikeRate = 0.0;
		}

		let isOnStrike = isActiveInnings &&
			battingStatus.startsWith("not out") &&
			activeStrikerName !== "" &&
			String(batsman.name || "").trim().toLowerCase() === activeStrikerName;
		let strikeBadgeHtml = isOnStrike
			? ` <span style="color:#16a34a;font-weight:800;">*</span>`
			: "";

		displayBatsman += `<tr>
			<td style="text-align: left; padding-top: 7px; padding-bottom: 7px;">
				<div style="font-weight: 600; color: #0f172a; line-height: 1.25;">${batsman.name}${strikeBadgeHtml}</div>
				<div style="font-size: 11px; font-weight: 400; color: #64748b; line-height: 1.25; margin-top: 2px;">${batsman.status || 'not out'}</div>
			</td>
			<td class="text-center fw-bold" style="color: #0f172a;">${batsman.runScored}</td>
			<td class="text-center text-muted">${batsman.ballFaced}</td>
			<td class="text-center text-muted">${batsman.ballDotted}</td>
			<td class="text-center text-muted">${batsman.fourHitted}</td>
			<td class="text-center text-muted">${batsman.sixHitted}</td>
			<td class="text-center" style="font-weight: 500; color: #334155;">${batsmanStrikeRate}</td>
		</tr>`;
	}
	if (displayBatsman === "") {
		displayBatsman = `<tr><td colspan="7" class="text-center text-muted py-2">No batters yet.</td></tr>`;
	}

	let bowlerArray = (match.teamLineUp && Array.isArray(match.teamLineUp[1 - track])) ? [...match.teamLineUp[1 - track]] : [];
	bowlerArray.sort((x, y) => {
		let posX = x && x.bowlPosition !== undefined ? x.bowlPosition : 999;
		let posY = y && y.bowlPosition !== undefined ? y.bowlPosition : 999;
		if (posX < posY) {
			return -1;
		} else if (posX > posY) {
			return 1;
		} else {
			return 0;
		}
	});

	let bpo = getBallsPerOver(match);
	for (let bowler of bowlerArray) {
		if (!bowler.hasBowled) {
			continue;
		}
		let bowler_economy = ((bowler.runGiven * bpo) / bowler.ballBowled).toFixed(2);
		if (bowler.ballBowled == 0) {
			bowler_economy = "0.00";
		}

		displayBowler += `<tr>
			<td style="text-align: left; font-weight: 600; white-space: nowrap; color: #0f172a;">${bowler.name}${typeof window.getCurrentBowlerBallIcon === 'function' ? window.getCurrentBowlerBallIcon(match, bowler.name, 1 - track) : ''}</td>
			<td class="text-center text-muted">${formatOversFromBalls(bowler.ballBowled, bpo)}</td>
			<td class="text-center text-muted">${bowler.runGiven}</td>
			<td class="text-center text-muted">${bowler.maidenGiven}</td>
			<td class="text-center fw-bold text-danger">${bowler.wicketTaken}</td>
			<td class="text-center" style="font-weight: 500; color: #334155;">${bowler_economy}</td>
			<td class="text-center text-muted">${bowler.dotGiven}</td>
			<td class="text-center text-muted">${bowler.fourConsidered}</td>
			<td class="text-center text-muted">${bowler.sixConsidered}</td>
			<td class="text-center text-muted">${bowler.wideGiven}</td>
			<td class="text-center text-muted">${bowler.noBallGiven}</td>
		</tr>`;
	}

	document.querySelector("#battingCard").innerHTML = displayBatsman;
	let yetToBatSection = document.querySelector("#yetToBatSection");
	let yetToBatList = document.querySelector("#yetToBatList");
	if (yetToBatSection && yetToBatList) {
		yetToBatSection.classList.toggle("d-none", yetToBatNames.length === 0);
		yetToBatList.textContent = yetToBatNames.join(", ");
	}
	if (match.teams && match.teams[track] != match.batting && match.runningInnings == 0) {
		// first innings is running & this team is fielding
		document.querySelector("#extraRuns").classList.add("d-none");
		document.querySelector("#scoreRateOver").classList.add("d-none");
		document.querySelector("#bowlingTable").classList.add("d-none");
	} else {
		if (document.querySelector("#extraRuns").classList.contains("d-none")) {
			document.querySelector("#extraRuns").classList.remove("d-none");
			document.querySelector("#scoreRateOver").classList.remove("d-none");
			document.querySelector("#bowlingTable").classList.remove("d-none");
		}
	}
	const curSb = (match.teamScoreboard && match.teamScoreboard[track]) ? match.teamScoreboard[track] : { runsFromExtras: 0, totalRunScored: 0, ballsPlayed: 0, wicketFall: 0 };
	const oppBowlers = (match.teamLineUp && Array.isArray(match.teamLineUp[1 - track])) ? match.teamLineUp[1 - track] : [];
	const wdCount = curSb.wideRuns !== undefined ? (parseInt(curSb.wideRuns) || 0) : oppBowlers.reduce((s, bw) => s + (parseInt(bw && bw.wideGiven) || 0), 0);
	const nbCount = curSb.noBallRuns !== undefined ? (parseInt(curSb.noBallRuns) || 0) : oppBowlers.reduce((s, bw) => s + (parseInt(bw && bw.noBallGiven) || 0), 0);
	const bCount = parseInt(curSb.byeRuns) || 0;
	const lbCount = parseInt(curSb.legByeRuns) || 0;
	const pCount = parseInt(curSb.penaltyRuns) || 0;
	const totalExtrasVal = parseInt(curSb.runsFromExtras) || (wdCount + nbCount + bCount + lbCount + pCount);
	const extraRunsEl = document.querySelector("#extraRuns");
	if (extraRunsEl) {
		extraRunsEl.innerHTML = `${totalExtrasVal} <span class="text-muted fw-normal">(${bCount} b, ${lbCount} lb, ${wdCount} wd, ${nbCount} nb, ${pCount} p)</span>`;
	}

	// Fall of Wickets (Image 3 style)
	const fowSec = document.getElementById("sc-fow-section");
	const fowBody = document.getElementById("sc-fow-body");
	const fowArr = Array.isArray(curSb.fallOfWickets) ? curSb.fallOfWickets : [];
	if (fowSec && fowBody) {
		fowSec.classList.toggle("d-none", fowArr.length === 0);
		if (fowArr.length > 0) {
			fowBody.innerHTML = fowArr.map((fow, idx) => {
				const wNo = fow.wicketNo || (idx + 1);
				const scStr = String(fow.score ?? 0).includes('/') ? fow.score : `${fow.score ?? 0}/${wNo}`;
				return `<tr class="border-bottom" style="border-color:#f1f5f9 !important;">
					<td class="px-3 py-2 text-dark" style="text-align:left;">${fow.batsman || 'Batter'}</td>
					<td class="px-2 py-2 text-center text-dark">${scStr}</td>
					<td class="px-3 py-2 text-end text-dark">${fow.over ?? '0.0'}</td>
				</tr>`;
			}).join('');
		}
	}

	// Partnership (Image 4 style with batter runs/balls + active highlight)
	const partSec = document.getElementById("sc-partnership-section");
	const partList = document.getElementById("sc-partnership-list");
	const partHtml = window.buildScorecardPartnershipsHtml(match, track);
	if (partSec && partList) {
		partSec.classList.toggle("d-none", !partHtml);
		if (partHtml) partList.innerHTML = partHtml;
	}

	if (typeof window.updateAnalyticsTab === 'function') {
		try { window.updateAnalyticsTab(match, track); } catch (e) { }
	}

	let crr = curSb.ballsPlayed ? ((curSb.totalRunScored / curSb.ballsPlayed) * bpo).toFixed(2) : "0.00";
	let scoreParts = [];
	scoreParts.push(`<span>Score: <strong style="color: #0f172a; font-weight: 700;">${curSb.totalRunScored || 0}/${curSb.wicketFall || 0}</strong></span>`);
	scoreParts.push(`<span>Over: <strong style="color: #0f172a; font-weight: 700;">${formatOversFromBalls(curSb.ballsPlayed || 0, bpo)}</strong><span style="color: #64748b; font-weight: 500;">(${match.noOfOvers})</span></span>`);
	scoreParts.push(`<span>Run rate: <strong style="color: #0f172a; font-weight: 700;">${crr}</strong></span>`);

	if (match.teams && match.teams[track] != match.fielding && match.runningInnings == 1) {
		// second innings is running & this team is fielding
		const oppSb = (match.teamScoreboard && match.teamScoreboard[1 - track]) ? match.teamScoreboard[1 - track] : { totalRunScored: 0 };
		let targetRuns = (oppSb.totalRunScored || 0) + 1;
		scoreParts.push(`<span>Target: <strong style="color: #2563eb; font-weight: 700;">${targetRuns}</strong></span>`);
	}

	if (
		match.teams && match.teams[track] == match.batting &&
		match.runningInnings == 1 &&
		match.verdictFlag < 4
	) {
		// second innings is running & this team is battin
		let runsNeeded =
			match.teamScoreboard[1 - track].totalRunScored -
			match.teamScoreboard[track].totalRunScored +
			1;
		let remBowls =
			match.noOfOvers * bpo - match.teamScoreboard[track].ballsPlayed;
		let rr = remBowls > 0 ? ((runsNeeded / remBowls) * bpo).toFixed(2) : "0.00";
		scoreParts.push(`<span>Req. rate: <strong style="color: #dc2626; font-weight: 700;">${rr}</strong></span>`);
	}
	let socreRateOverShow = scoreParts.join(`<span style="color: #cbd5e1; padding: 0 3px;">•</span>`);
	document.querySelector("#scoreRateOver").innerHTML = socreRateOverShow;

	document.querySelector("#bowlingCard").innerHTML = displayBowler;

	// Fetch team squads in the background to cache logos and profiles
	if (typeof populateSquadTab === 'function') {
		populateSquadTab(match);
	}
};

window.resolveAndMarkNewBatsman = (matchObj, pickedName) => {
	let cleanName = String(pickedName || "").trim();
	if (!matchObj || !Array.isArray(matchObj.teams) || !cleanName) {
		return { ok: false, track: 0, batsmanId: -1, name: cleanName };
	}
	let activeTrack = matchObj.batting == matchObj.teams[0] ? 0 : 1;
	let lineup = (matchObj.teamLineUp && Array.isArray(matchObj.teamLineUp[activeTrack])) ? matchObj.teamLineUp[activeTrack] : [];
	let batsmanId = lineup.findIndex((playerObj) => playerObj && String(playerObj.name || "").trim() === cleanName);
	if (batsmanId === -1) {
		return { ok: false, track: activeTrack, batsmanId: -1, name: cleanName };
	}
	if (!matchObj.teamScoreboard) matchObj.teamScoreboard = [{}, {}];
	if (!matchObj.teamScoreboard[activeTrack]) matchObj.teamScoreboard[activeTrack] = {};
	matchObj.teamScoreboard[activeTrack].noOfBatsmanBatted = (Number(matchObj.teamScoreboard[activeTrack].noOfBatsmanBatted) || 0) + 1;
	lineup[batsmanId].hasBatted = true;
	lineup[batsmanId].gotOut = false;
	lineup[batsmanId].batPosition = matchObj.teamScoreboard[activeTrack].noOfBatsmanBatted;
	lineup[batsmanId].status = "not out";
	return { ok: true, track: activeTrack, batsmanId, name: lineup[batsmanId].name };
};

window.newBatsman = () => {
	let match = JSON.parse(localStorage.getItem("match"));
	if (!match || !Array.isArray(match.teams)) return;
	let track = match.batting == match.teams[0] ? 0 : 1;

	if (window.isBattingTeamAllOut(match, track)) {
		// all out
		localStorage.setItem("match", JSON.stringify(match));
		loadScore();
	} else {
		if (typeof window.openPremiumBatsmanSheet === 'function') {
			window.openPremiumBatsmanSheet();
		} else {
			const nbModalEl = document.querySelector("#new-batsman");
			if (nbModalEl) new bootstrap.Modal(nbModalEl).show();
		}
		const batMsgEl = document.querySelector("#batting-modal-message");
		if (batMsgEl) batMsgEl.innerHTML = match.lastWicketFallMessage;

		let elevenOption = "";
		(match.teamLineUp[track] || []).forEach((e) => {
			if (
				e && !e.gotOut &&
				e.name != match.onStrikeBatsman &&
				e.name != match.nonStrikeBatsman
			) {
				elevenOption += `<option value="${e.name}">${e.name}</option>`;
			}
		});
		const nbSelectEl = document.querySelector("#newBatsman");
		if (nbSelectEl) nbSelectEl.innerHTML = elevenOption;

		const nbConfirmBtn = document.querySelector("#setnewBatsman");
		if (nbConfirmBtn) {
			nbConfirmBtn.onclick = () => {
				let newPickedBatsman = document.querySelector("#newBatsman")?.value || "";
				let freshMatch = JSON.parse(localStorage.getItem("match") || "null") || match;
				let resolved = window.resolveAndMarkNewBatsman(freshMatch, newPickedBatsman);
				if (!resolved.ok) {
					alert("Please select a valid batsman from the current batting team.");
					return;
				}
				let activeTrack = resolved.track;
				let strikerActive = (freshMatch.teamLineUp[activeTrack] || []).some(
					(p) => p && p.name == freshMatch.onStrikeBatsman && !p.gotOut
				);
				let nonStrikerActive = (freshMatch.teamLineUp[activeTrack] || []).some(
					(p) => p && p.name == freshMatch.nonStrikeBatsman && !p.gotOut
				);
				if (strikerActive && !nonStrikerActive) {
					freshMatch.nonStrikeBatsman = resolved.name;
				} else {
					freshMatch.onStrikeBatsman = resolved.name;
				}
				nbConfirmBtn.onclick = null;

				localStorage.setItem("match", JSON.stringify(freshMatch));
				if (typeof window.logNewBatterCommentary === 'function') window.logNewBatterCommentary(resolved.name, activeTrack);
				loadScore();
				overCompletionCheck();
			};
		}
	}
};

window.newBowler = () => {
	let match = JSON.parse(localStorage.getItem("match"));
	let track = match.fielding == match.teams[0] ? 0 : 1;

	// Persist lastBowler BEFORE opening the sheet — confirmNewBowler reads match fresh from localStorage
	match.lastBowler = match.onStrikeBowler;
	match.onStrikeBowler = ""; // Clear current bowler so loadScore shows "Select Bowler" prompt
	localStorage.setItem("match", JSON.stringify(match));

	if (typeof window.openPremiumBowlerSheet === 'function') {
		window.openPremiumBowlerSheet();
	} else {
		let modalEl = document.querySelector("#new-bowler");
		if (modalEl) new bootstrap.Modal(modalEl).show();
	}

	let elevenOneOption = "";
	match.teamLineUp[track].forEach((e) => {
		if (e.name != match.lastBowler) {
			elevenOneOption += `<option value="${e.name}">${e.name}</option>`;
		}
	});

	document.querySelector("#newBowler").innerHTML = elevenOneOption;
	document.querySelector("#setNewBowler").onclick = () => {
		// Re-read match fresh to avoid stale closure issues
		let match = JSON.parse(localStorage.getItem("match"));
		let track = match.fielding == match.teams[0] ? 0 : 1;

		let newPickedBowler = document.querySelector("#newBowler").value;
		if (!newPickedBowler) {
			alert("Please select a bowler before confirming.");
			return;
		}

		let bowlerId = (match.teamLineUp[track] || []).findIndex(
			(playerObj) => playerObj && playerObj.name == newPickedBowler
		);

		if (bowlerId === -1) {
			// Try searching across the other track (safety net for team index mismatch)
			let altTrack = 1 - track;
			let altId = (match.teamLineUp[altTrack] || []).findIndex(
				(playerObj) => playerObj && playerObj.name == newPickedBowler
			);
			if (altId !== -1) {
				track = altTrack;
				bowlerId = altId;
				console.warn("[newBowler] Bowler found on alt track:", altTrack);
			} else {
				alert(`Could not find bowler "${newPickedBowler}" in the team lineup. Please select again.`);
				console.error("[newBowler] bowlerId=-1 for:", newPickedBowler, "track:", track, "lineup:", match.teamLineUp[track]);
				return;
			}
		}

		match.onStrikeBowler = newPickedBowler;
		match.teamLineUp[track][bowlerId].hasBowled = true;
		if (match.teamLineUp[track][bowlerId].bowlPosition == 12) {
			match.teamScoreboard[track].noOfBowlerBowled++;
			match.teamLineUp[track][bowlerId].bowlPosition =
				match.teamScoreboard[track].noOfBowlerBowled;
		}
		localStorage.setItem("match", JSON.stringify(match));
		loadScore();
	};
};

let checkMaiden = () => {
	let match = JSON.parse(localStorage.getItem("match"));
	let bpo = getBallsPerOver(match);
	let track = match.batting == match.teams[0] ? 0 : 1;

	let curOver = match.teamScoreboard[track].curOver;
	if (curOver && curOver.length >= bpo) {
		for (let ballVal of curOver) {
			let s = String(ballVal).toLowerCase();

			// Wides (any ball containing 'wd') — prevent maiden
			if (s.includes("wd")) return false;

			// No-balls — prevent maiden
			if (s.includes("nb")) return false;

			// Leg-byes ('lb') — do NOT prevent maiden (not credited to bowler)
			if (s.includes("lb")) continue;

			// Byes (ends with 'b' but not 'nb', already handled above) — do NOT prevent maiden
			if (s.endsWith("b")) continue;

			// Pure wicket ball ('w') — dot ball, maiden ok
			if (s === "w") continue;

			// Bat runs > 0 — prevent maiden
			let runs = parseInt(s);
			if (!isNaN(runs) && runs > 0) return false;
		}
		return true;
	}
	return false;
};

let overCompletionCheck = () => {
	let match = JSON.parse(localStorage.getItem("match"));
	let bpo = getBallsPerOver(match);
	let track = match.batting == match.teams[0] ? 0 : 1;

	// if over is completed
	if (
		match.teamScoreboard[track].ballsPlayed % bpo == 0 &&
		match.teamScoreboard[track].ballsPlayed > 0
	) {
		let bowlerId = (match.teamLineUp[1 - track] || []).findIndex(
			(playerObj) => playerObj && playerObj.name == match.onStrikeBowler
		);
		// check maiden
		try {
			if (bowlerId !== -1 && typeof checkMaiden === 'function' && checkMaiden()) {
				match.teamLineUp[1 - track][bowlerId].maidenGiven++;
			}
		} catch (e) { }

		// Log completed over runs
		let curOverList = match.teamScoreboard[track].curOver || [];
		let overRuns = 0;
		curOverList.forEach(ball => {
			overRuns += getCurOverBallRuns(ball, match);
		});
		match.teamScoreboard[track].completedOversRuns = match.teamScoreboard[track].completedOversRuns || [];
		match.teamScoreboard[track].completedOversRuns.push(overRuns);

		try {
			if (typeof window.pushOverSummaryCommentary === 'function') {
				window.pushOverSummaryCommentary(match, track, match.onStrikeBowler, overRuns, curOverList);
			}
		} catch (e) { }

		// rotate strike
		[match.onStrikeBatsman, match.nonStrikeBatsman] = [
			match.nonStrikeBatsman,
			match.onStrikeBatsman,
		];
		match.teamScoreboard[track].curOver = [];
		match.lastBowler = match.onStrikeBowler;
		match.onStrikeBowler = ""; // Clear current bowler so next bowler must be chosen
		localStorage.setItem("match", JSON.stringify(match));

		let totalBallsLimit = (parseInt(match.noOfOvers) || 20) * bpo;
		let totalWicketsLimit = Math.max(1, window.getMatchTeamPlayerCount(match, track) - 1);
		let isInningsDone = (match.teamScoreboard[track].ballsPlayed >= totalBallsLimit) || window.isBattingTeamAllOut(match, track);
		// The current innings' ball and wicket limits decide whether to show its
		// over summary. Match status/verdict can be stale in a restored local match.
		let isInningsRunning = !isInningsDone;
		if (isInningsRunning) {
			match.pendingOverSummary = { track, overRuns, balls: curOverList, over: Math.floor(match.teamScoreboard[track].ballsPlayed / bpo) };
		} else {
			match.pendingOverSummary = null;
		}
		localStorage.setItem("match", JSON.stringify(match));

		// Set flag only when Over Complete modal will actually handle bowler transition
		window._isOverCompleteModalOpen = isInningsRunning;
		window._allowBowlerPickerAfterOverSummary = false;

		if (typeof window.loadScore === 'function') window.loadScore();

		// Show Over Complete modal when innings continues
		if (isInningsRunning) {
			if (typeof window.showOverCompleteModal === 'function') {
				window.showOverCompleteModal(match, track, overRuns, curOverList);
			} else {
				setTimeout(() => {
					if (typeof window.showOverCompleteModal === 'function') {
						window.showOverCompleteModal(match, track, overRuns, curOverList);
					}
				}, 100);
			}
		} else if (isInningsDone) {
			window._isOverCompleteModalOpen = false;
			if (match.runningInnings === 0 && typeof window.showSecondInningsModal === 'function') {
				window.showSecondInningsModal(match, track, overRuns, curOverList);
			}
		}
	}
};
window.overCompletionCheck = overCompletionCheck;

/* ==========================================================================
   Global telemetry and commentary logger
   ========================================================================== */
let logBallCommentaryAndTelemetry = (type, runs, extraVal, wicketOccurred, wicketDetails) => {
	let match = JSON.parse(localStorage.getItem("match"));
	if (!match) return;

	let bpo = getBallsPerOver(match);
	let track = match.batting == match.teams[0] ? 0 : 1;
	let ballsPlayed = match.teamScoreboard[track].ballsPlayed;

	// Use the delivery just scored: the last legal ball belongs to the previous over.
	let overIndex = Math.max(0, Math.ceil(ballsPlayed / bpo) - 1);
	let ballInOver = ballsPlayed > 0 ? (ballsPlayed % bpo || bpo) : 0;
	let overNum = `${overIndex}.${ballInOver}`;

	// Initialize history arrays if not present
	match.commentaryHistory = match.commentaryHistory || [];
	match.teamScoreboard[track].fallOfWickets = match.teamScoreboard[track].fallOfWickets || [];
	match.teamScoreboard[track].partnerships = match.teamScoreboard[track].partnerships || [];
	match.teamScoreboard[track].currentPartnership = match.teamScoreboard[track].currentPartnership || {
		runs: 0,
		balls: 0,
		batsmen: [match.onStrikeBatsman, match.nonStrikeBatsman]
	};

	let event = "";
	let desc = "";
	let angle = null;
	let shotType = "";

	if (wicketOccurred) {
		event = "WICKET!";
		let baseWicketDesc = wicketDetails || match.lastWicketFallMessage || `Wicket falls: ${match.onStrikeBatsman} is out!`;
		desc = baseWicketDesc;
		match.pendingNewBatter = match.teamScoreboard[track].wicketFall < (parseInt(match.noOfPlayers, 10) || 11) - 1;

		// Save current partnership to list and reset it
		let p = match.teamScoreboard[track].currentPartnership;
		p.runs += (runs || 0) + (extraVal || 0);
		p.balls += 1;
		match.teamScoreboard[track].partnerships.push(p);

		// Log Fall of Wicket
		match.teamScoreboard[track].fallOfWickets.push({
			wicketNo: match.teamScoreboard[track].wicketFall,
			batsman: match.onStrikeBatsman,
			score: match.teamScoreboard[track].totalRunScored,
			over: overNum
		});

		// Reset current partnership (new batsman will be selected, we will update names then)
		match.teamScoreboard[track].currentPartnership = {
			runs: 0,
			balls: 0,
			batsmen: ["", match.nonStrikeBatsman]
		};
	} else {
		// Update partnership runs and balls
		match.teamScoreboard[track].currentPartnership.runs += (runs || 0) + (extraVal || 0);
		if (type !== "wide") {
			match.teamScoreboard[track].currentPartnership.balls += 1;
		}

		if (type === "wide") {
			event = "WIDE";
			desc = `Wide ball! Bowled too far outside off stump. Bowler must bowl it again.`;
		} else if (type === "noball") {
			event = "NO BALL";
			desc = `No ball! Bowler overstepped the line. Free hit is active!`;
		} else if (type === "bye" || type === "legbye") {
			let totalRuns = (runs || 0) + (extraVal || 0);
			event = `${totalRuns} Extra${totalRuns > 1 ? 's' : ''}`;
			desc = `${totalRuns} run${totalRuns > 1 ? 's' : ''} taken as ${type}s. Sharp running by the batsmen.`;
		} else if (runs === 0) {
			event = "Dot Ball";
			desc = `No run. Excellent delivery on a length, defended solidly by ${match.onStrikeBatsman}.`;
		} else {
			// Runs or boundary
			if (type === "four") {
				event = "FOUR!";
			} else if (type === "six") {
				event = "SIX!";
			} else {
				event = `${runs} Run${runs > 1 ? 's' : ''}`;
			}

			// Generate deterministic shot type and angle
			let seed = hashCode(match.onStrikeBatsman + "_" + overNum + "_" + runs);
			let shots = [];
			if (type === "four") {
				shots = [
					{ name: "Cover Drive", angle: 310, desc: "STUNNING! ${batsman} plays a textbook cover drive through the covers for a glorious four!" },
					{ name: "Pull Shot", angle: 135, desc: "POWERFUL! Short delivery, pulled away with great authority by ${batsman} over deep mid-wicket for four." },
					{ name: "Straight Drive", angle: 270, desc: "SHOT! ${batsman} shows a straight face and punches it straight past the bowler for a beautiful boundary." },
					{ name: "Square Cut", angle: 45, desc: "CRACK! Short and wide, and ${batsman} cuts it fiercely past point for a four!" },
					{ name: "On-Drive", angle: 240, desc: "CLASSY! Overpitched on middle, flicked with elegance through mid-on to the boundary!" }
				];
			} else if (type === "six") {
				shots = [
					{ name: "Lofted Drive", angle: 290, desc: "MAMMOTH SIX! ${batsman} advances down the track and lofts it high and handsome over long-off!" },
					{ name: "Slog Sweep", angle: 120, desc: "OUT OF THE GROUND! ${batsman} gets down on one knee and slogs it over deep mid-wicket for a massive six!" },
					{ name: "Hook Shot", angle: 150, desc: "HOOKED FOR SIX! Short ball, and ${batsman} hooks it effortlessly into the stands!" },
					{ name: "Straight Loft", angle: 270, desc: "BOOM! ${batsman} stands tall and smokes it straight down the ground, clearing the sight screen with ease!" }
				];
			} else {
				shots = [
					{ name: "Push to Mid-on", angle: 240, desc: "${batsman} pushes it softly to mid-on and takes a quick single." },
					{ name: "Steer to Third Man", angle: 30, desc: "Cleverly guided! ${batsman} steers the ball down to third man for run(s)." },
					{ name: "Nudge to Mid-wicket", angle: 210, desc: "${batsman} nudges it gently into the leg side gap for run(s)." },
					{ name: "Glance to Fine Leg", angle: 160, desc: "Tucked away off the hips! ${batsman} glances it down to fine leg for run(s)." }
				];
			}
			let selectedShot = shots[seed % shots.length];
			if (window._pendingShotTelemetry && window._pendingShotTelemetry.angleDeg !== undefined) {
				angle = window._pendingShotTelemetry.angleDeg;
				shotType = window._pendingShotTelemetry.zoneName || selectedShot.name;
				window._pendingShotTelemetry = null;
			} else {
				angle = selectedShot.angle;
				shotType = selectedShot.name;
			}
			desc = selectedShot.desc.replace("${batsman}", match.onStrikeBatsman);
			if (runs > 0 && type !== "four" && type !== "six") {
				desc = desc.replace("run(s)", `${runs} run${runs > 1 ? 's' : ''}`);
			}
		}
	}

	const outBatterObj = wicketOccurred
		? (match.teamLineUp?.[track] || []).find(p => p && p.name === (match.lastBatsman || match.onStrikeBatsman || ''))
		: null;
	const outRuns = outBatterObj ? (parseInt(outBatterObj.runScored, 10) || 0) : null;
	const outBalls = outBatterObj ? (parseInt(outBatterObj.ballFaced, 10) || 0) : null;
	const outFours = outBatterObj ? (parseInt(outBatterObj.fourHitted, 10) || 0) : null;
	const outSixes = outBatterObj ? (parseInt(outBatterObj.sixHitted, 10) || 0) : null;
	const outSr = (outBatterObj && outBalls > 0) ? ((outRuns * 100) / outBalls).toFixed(2) : (outBatterObj ? '0.00' : null);
	const bowlerObj = (match.teamLineUp?.[1 - track] || []).find(p => p && p.name === (match.onStrikeBowler || match.lastBowler || ''));

	match.commentaryHistory.push({
		over: overNum,
		event: event,
		desc: desc,
		type: type,
		track: track,
		innings: parseInt(match.runningInnings, 10) || 0,
		balls: ballInOver,
		isWicket: !!wicketOccurred,
		totalRuns: (parseInt(runs, 10) || 0) + (parseInt(extraVal, 10) || 0),
		score: match.teamScoreboard[track].totalRunScored || 0,
		wickets: match.teamScoreboard[track].wicketFall || 0,
		batterName: wicketOccurred ? (match.lastBatsman || match.onStrikeBatsman || '') : (match.onStrikeBatsman || ''),
		batterId: outBatterObj ? (parseInt(outBatterObj.player_id || outBatterObj.id, 10) || 0) : 0,
		batterRuns: wicketOccurred ? outRuns : undefined,
		batterBalls: wicketOccurred ? outBalls : undefined,
		batterFours: wicketOccurred ? outFours : undefined,
		batterSixes: wicketOccurred ? outSixes : undefined,
		batterStrikeRate: wicketOccurred ? outSr : undefined,
		bowlerName: match.onStrikeBowler || match.lastBowler || '',
		bowlerId: bowlerObj ? (parseInt(bowlerObj.player_id || bowlerObj.id, 10) || 0) : 0,
		bowlingSide: (match.bowlerSides && match.bowlerSides[match.onStrikeBowler]) || match.bowlingSide || 'Over the Wicket',
		wicketDetails: wicketOccurred ? desc : '',
		angle: angle,
		shotType: shotType
	});

	localStorage.setItem("match", JSON.stringify(match));

	if (typeof window.playCricEventFX === 'function') {
		let batRunsVal = parseInt(runs, 10) || 0;
		let extraRunsVal = parseInt(extraVal, 10) || 0;
		if (wicketOccurred) window.playCricEventFX('W');
		else if (type === 'six' || batRunsVal === 6 || ((type === 'wide' || type === 'noball') && extraRunsVal === 7)) window.playCricEventFX('6');
		else if (type === 'four' || batRunsVal === 4 || (extraRunsVal === 4 && (type === 'bye' || type === 'legbye')) || (extraRunsVal === 5 && (type === 'wide' || type === 'noball'))) window.playCricEventFX('4');
	}
};

window.logNewBatterCommentary = (playerName, track) => {
	let match = JSON.parse(localStorage.getItem("match") || "null");
	if (!match || !match.pendingNewBatter || !playerName) return;
	let inningsTrack = Number.isInteger(track) ? track : (match.batting == match.teams?.[0] ? 0 : 1);
	let player = (match.teamLineUp?.[inningsTrack] || []).find(p => p.name === playerName);
	if (!player || !player.hasBatted || (match.onStrikeBatsman !== playerName && match.nonStrikeBatsman !== playerName)) return;
	let history = match.commentaryHistory || [];
	let wicketEvent = [...history].reverse().find(item => (item.isWicket || (item.type && String(item.type).includes('wicket'))) && (item.track === undefined || item.track === inningsTrack));
	if (!wicketEvent) return;
	let ballsFaced = parseInt(player?.ballFaced, 10) || 0;
	let runsScored = parseInt(player?.runScored, 10) || 0;
	history.push({
		over: wicketEvent.over,
		event: 'NEW BATTER',
		desc: `${playerName} is now at the crease.`,
		type: 'new_batter',
		track: inningsTrack,
		innings: wicketEvent.innings || 0,
		balls: wicketEvent.balls || 0,
		totalRuns: 0,
		score: match.teamScoreboard?.[inningsTrack]?.totalRunScored || 0,
		wickets: match.teamScoreboard?.[inningsTrack]?.wicketFall || 0,
		batterName: playerName,
		batterId: parseInt(player?.player_id || player?.id, 10) || 0,
		batterRuns: runsScored,
		batterBalls: ballsFaced,
		batterStrikeRate: ballsFaced ? ((runsScored * 100) / ballsFaced).toFixed(1) : '0.0'
	});
	match.pendingNewBatter = false;
	match.commentaryHistory = history;
	localStorage.setItem("match", JSON.stringify(match));
};

window.logNewBowlerCommentary = (bowlerName, fieldingTrack) => {
	let match = JSON.parse(localStorage.getItem("match") || "null");
	if (!match || !bowlerName) return;
	let bpo = getBallsPerOver(match);
	let inningsTrack = match.batting == match.teams?.[0] ? 0 : 1;
	let fTrack = Number.isInteger(fieldingTrack) ? fieldingTrack : (1 - inningsTrack);
	let bowlerObj = (match.teamLineUp?.[fTrack] || []).find(p => p && p.name === bowlerName);
	let ballsPlayed = parseInt(match.teamScoreboard?.[inningsTrack]?.ballsPlayed, 10) || 0;
	let overIndex = Math.floor(ballsPlayed / bpo);
	let ballInOver = ballsPlayed % bpo;
	let overNum = `${overIndex}.${ballInOver}`;
	let innings = parseInt(match.runningInnings, 10) || 0;
	let history = match.commentaryHistory || [];
	let lastEvt = history.length ? history[history.length - 1] : null;
	if (lastEvt && lastEvt.type === 'new_bowler' && lastEvt.bowlerName === bowlerName && lastEvt.innings === innings && Math.floor(parseFloat(lastEvt.over || '0')) === overIndex) {
		return;
	}
	history.push({
		over: overNum,
		event: 'NEW BOWLER',
		desc: `${bowlerName} comes into the attack.`,
		type: 'new_bowler',
		track: inningsTrack,
		innings: innings,
		balls: ballInOver,
		totalRuns: 0,
		score: match.teamScoreboard?.[inningsTrack]?.totalRunScored || 0,
		wickets: match.teamScoreboard?.[inningsTrack]?.wicketFall || 0,
		bowlerName: bowlerName,
		bowlerId: parseInt(bowlerObj?.player_id || bowlerObj?.id, 10) || 0
	});
	match.commentaryHistory = history;
	localStorage.setItem("match", JSON.stringify(match));
};

document.addEventListener('click', (event) => {
	if (!event.target.closest || !event.target.closest('#setnewBatsman')) return;
	let pickedBatter = document.querySelector('#newBatsman')?.value;
	if (!pickedBatter) return;
	let match = JSON.parse(localStorage.getItem('match') || 'null');
	let track = match?.batting === match?.teams?.[0] ? 0 : 1;
	setTimeout(() => window.logNewBatterCommentary(pickedBatter, track), 0);
});

// Global helper hooks for play.html AJAX subpage loading
window.switchDashboardTab = function (tabName) {
	document.querySelectorAll('.ph-tab-btn').forEach(b => b.classList.remove('active'));
	const activeBtn = document.getElementById('tab-btn-' + tabName);
	if (activeBtn) activeBtn.classList.add('active');

	document.querySelectorAll('.ph-panel').forEach(p => p.classList.add('hidden'));
	const activePanel = document.getElementById('panel-' + tabName);
	if (activePanel) activePanel.classList.remove('hidden');
};

window.handleUndo = function () {
	if (typeof window.undoLastBall === 'function') {
		window.undoLastBall();
	} else {
		if (typeof loadScore === 'function') loadScore();
	}
};

window.pushOverSummaryCommentary = function (match, track, bowlerName, overRuns, curOverList) {
	if (!match) return;
	let bpo = getBallsPerOver(match);
	match.commentaryHistory = match.commentaryHistory || [];
	let ballsPlayed = (match.teamScoreboard && match.teamScoreboard[track]) ? (match.teamScoreboard[track].ballsPlayed || 0) : 0;
	let overNum = Math.max(1, Math.ceil(ballsPlayed / bpo));
	match.commentaryHistory.push({
		type: "over_summary",
		over: overNum,
		bowler: bowlerName || "Bowler",
		overRuns: overRuns || 0,
		balls: Array.isArray(curOverList) ? curOverList.slice() : []
	});
};

window.triggerOverComplete = function () {
	// Delegate to play.html's triggerOverComplete which handles the full flow:
	// over summary modal → Start Next Over → bowler selection sheet
	if (typeof window._playTriggerOverComplete === 'function') {
		window._playTriggerOverComplete();
	} else if (typeof overCompletionCheck === 'function') {
		overCompletionCheck();
	}
};

/* ================================================================
   UNDO STACK — saves and restores per-match state snapshots safely
   ================================================================ */
function _getMatchUndoStorageKey() {
	try {
		const m = JSON.parse(localStorage.getItem("match") || "null");
		const keyId = m && (m.matchUuid || m.dbMatchId || m.id);
		return keyId ? `matchUndoStack_${String(keyId)}` : "matchUndoStack";
	} catch (e) {
		return "matchUndoStack";
	}
}
window._getMatchUndoStorageKey = _getMatchUndoStorageKey;

window.pushUndoState = function () {
	let matchStr = localStorage.getItem("match");
	if (!matchStr) return;
	const undoKey = _getMatchUndoStorageKey();
	let undoStack = [];
	try {
		undoStack = JSON.parse(localStorage.getItem(undoKey) || "[]");
	} catch (e) {
		undoStack = [];
	}
	undoStack.push(matchStr);
	// Keep only the last 10 states to limit localStorage usage
	if (undoStack.length > 10) undoStack.shift();

	// Evict stale per-match undo keys from other matches if storage grows near quota
	let totalBytes = 0;
	const otherUndoKeys = [];
	for (let key in localStorage) {
		if (Object.prototype.hasOwnProperty.call(localStorage, key)) {
			totalBytes += ((localStorage[key] || "").length * 2);
			if (key.startsWith("matchUndoStack") && key !== undoKey) otherUndoKeys.push(key);
		}
	}
	if (totalBytes > 3.5 * 1024 * 1024) {
		otherUndoKeys.forEach(k => localStorage.removeItem(k));
	}
	if (totalBytes > 4 * 1024 * 1024) {
		console.warn("[Storage] LocalStorage is nearly full. Trimming undo stack to free space.");
		while (undoStack.length > 1) {
			undoStack.shift();
		}
	}

	let maxTries = 5;
	while (maxTries > 0 && undoStack.length > 0) {
		try {
			localStorage.setItem(undoKey, JSON.stringify(undoStack));
			return; // success!
		} catch (e) {
			console.warn("[Undo] LocalStorage quota exceeded, reducing undo stack depth to " + (undoStack.length - 2));
			undoStack.shift();
			if (undoStack.length > 0) undoStack.shift();
			maxTries--;
		}
	}

	try {
		localStorage.setItem(undoKey, JSON.stringify([]));
	} catch (e) {
		console.error("[Undo] Critical: LocalStorage is completely full. Cannot save undo stack.", e);
	}
};

window.undoLastBall = function () {
	const undoKey = _getMatchUndoStorageKey();
	let undoStack = [];
	try {
		undoStack = JSON.parse(localStorage.getItem(undoKey) || "[]");
	} catch (e) {
		undoStack = [];
	}
	if (undoStack.length === 0) {
		alert("Nothing to undo! No ball has been recorded yet for this match.");
		return;
	}
	let prevMatchStr = undoStack.pop();
	localStorage.setItem(undoKey, JSON.stringify(undoStack));
	localStorage.setItem("match", prevMatchStr);
	console.log("[Undo] Restored previous match state. Stack depth:", undoStack.length);

	// Close any open modals
	if (typeof bootstrap !== 'undefined') {
		document.querySelectorAll('.modal.show').forEach(modalEl => {
			let mInstance = bootstrap.Modal.getInstance(modalEl);
			if (mInstance) mInstance.hide();
		});
	}

	// Close any open bottom sheets
	document.querySelectorAll('.ph-bs-overlay.open, .ph-bs.open, .cric-bs-overlay.open, .cric-bottom-sheet.open').forEach(el => {
		el.classList.remove('open');
	});
	window._isOverCompleteModalOpen = false;
	window._overFlowState = 'scoring';

	if (typeof window.loadScore === 'function') window.loadScore();
	if (typeof syncMatchToDb === 'function') syncMatchToDb();
};

/* ==========================================================================
   Swap Strike & Change / Fix Batsman
   ========================================================================== */
window.swapBatsmanStrike = function () {
	let match = JSON.parse(localStorage.getItem("match") || "null");
	if (!match) return;
	if (!match.onStrikeBatsman || !match.nonStrikeBatsman) {
		alert("Both striker and non-striker must be selected to swap strike.");
		return;
	}
	let tmp = match.onStrikeBatsman;
	match.onStrikeBatsman = match.nonStrikeBatsman;
	match.nonStrikeBatsman = tmp;
	localStorage.setItem("match", JSON.stringify(match));
	if (typeof window.loadScore === "function") window.loadScore();
	if (typeof syncMatchToDb === "function") syncMatchToDb();
};

// ── Global Match Control Actions for play.html ──
window.closeSettingsBS = function () {
	let ov = document.getElementById('settings-bs-overlay');
	let sh = document.getElementById('settings-bs');
	if (ov) ov.classList.remove('open');
	if (sh) sh.classList.remove('open');
};

window.showConfirmModal = function (title, desc, confirmCallback, isDanger = true, options = {}) {
	const opts = (options && typeof options === 'object') ? options : {};
	if (!opts.keepSheetsOpen && typeof window.closeSettingsBS === 'function') window.closeSettingsBS();
	let modalEl = document.getElementById('confirm-modal');
	if (!modalEl) {
		if (confirm(`${title}\n\n${desc}`)) {
			if (confirmCallback) confirmCallback();
		}
		return;
	}
	modalEl.style.zIndex = '1260';
	let titleEl = modalEl.querySelector('#cm-title');
	if (titleEl) titleEl.textContent = title;
	let descEl = modalEl.querySelector('#cm-desc');
	if (descEl) descEl.textContent = desc;
	let cmIcon = modalEl.querySelector('#cm-icon');
	let iconDiv = cmIcon ? cmIcon.firstElementChild : null;
	let cancelBtn = modalEl.querySelector('#cm-cancel-btn');
	let btn = modalEl.querySelector('#cm-confirm-btn');
	if (iconDiv) {
		iconDiv.className = "rounded-circle d-inline-flex align-items-center justify-content-center";
		iconDiv.style.backgroundColor = isDanger ? "rgba(220, 38, 38, 0.12)" : "rgba(217, 119, 6, 0.15)";
		iconDiv.style.color = isDanger ? "#DC2626" : "#D97706";
	}
	if (cancelBtn) cancelBtn.textContent = opts.cancelText || 'Cancel';
	if (btn) {
		btn.textContent = opts.confirmText || 'Confirm';
		btn.className = isDanger ? "btn btn-danger rounded-pill fw-bold" : "btn rounded-pill fw-bold text-white";
		btn.style.backgroundColor = isDanger ? '' : '#D97706';
		btn.style.borderColor = isDanger ? '' : '#D97706';
		btn.onclick = function () {
			let bsModal = bootstrap.Modal.getInstance(modalEl);
			if (bsModal) bsModal.hide();
			if (confirmCallback) confirmCallback();
		};
	}
	const inst = bootstrap.Modal.getOrCreateInstance(modalEl);
	const applyBackdropStyle = () => {
		const backs = document.querySelectorAll('.modal-backdrop');
		if (backs.length > 0) {
			const topBack = backs[backs.length - 1];
			topBack.style.zIndex = '1255';
			topBack.style.backgroundColor = '#0F172A';
			topBack.style.opacity = '0.62';
		}
	};
	const doShow = () => {
		inst.show();
		setTimeout(applyBackdropStyle, 0);
		modalEl.addEventListener('shown.bs.modal', applyBackdropStyle, { once: true });
	};
	if (inst._isTransitioning) {
		modalEl.addEventListener('hidden.bs.modal', doShow, { once: true });
	} else {
		doShow();
	}
};

window.endInnings = function () {
	let match = JSON.parse(localStorage.getItem("match") || "{}");
	if (!match || !match.teams) return;

	if (match.runningInnings === 1) {
		window.endMatch();
		return;
	}

	window.showConfirmModal("End 1st Innings", "Are you sure you want to end the 1st innings? This will trigger the innings break and switch to the 2nd innings.", () => {
		let m = JSON.parse(localStorage.getItem("match"));
		if (!m) return;
		if (typeof window.pushUndoState === 'function') window.pushUndoState();
		let track = m.batting == m.teams[0] ? 0 : 1;
		m.teamScoreboard[track].ballsPlayed = m.noOfOvers * getBallsPerOver(m);
		localStorage.setItem("match", JSON.stringify(m));
		if (typeof loadScore === 'function') loadScore();
	});
};

window.startNextInnings = function () {
	let match = JSON.parse(localStorage.getItem("match") || "{}");
	if (!match || !match.teams) return;
	if (match.runningInnings === 0) {
		window.showConfirmModal("Start Next Innings", "Do you want to switch to the 2nd innings right now?", () => {
			let m = JSON.parse(localStorage.getItem("match"));
			if (!m) return;
			if (typeof window.pushUndoState === 'function') window.pushUndoState();
			let track = m.batting == m.teams[0] ? 0 : 1;
			m.teamScoreboard[track].ballsPlayed = m.noOfOvers * getBallsPerOver(m);
			localStorage.setItem("match", JSON.stringify(m));
			if (typeof loadScore === 'function') loadScore();
		}, false);
	} else {
		alert("2nd innings is already in progress or the match has finished.");
	}
};

window.endMatch = function () {
	window.showConfirmModal("End Match", "Are you sure you want to forcibly end the match and conclude the results?", () => {
		let match = JSON.parse(localStorage.getItem("match"));
		if (!match || !match.teams) return;
		if (typeof window.pushUndoState === 'function') window.pushUndoState();

		let team1 = match.teams[0];
		let team2 = match.teams[1];
		let s1 = (match.teamScoreboard && match.teamScoreboard[0]) ? (parseInt(match.teamScoreboard[0].totalRunScored) || 0) : 0;
		let s2 = (match.teamScoreboard && match.teamScoreboard[1]) ? (parseInt(match.teamScoreboard[1].totalRunScored) || 0) : 0;
		let w1 = (match.teamScoreboard && match.teamScoreboard[0]) ? (parseInt(match.teamScoreboard[0].wicketFall) || 0) : 0;
		let w2 = (match.teamScoreboard && match.teamScoreboard[1]) ? (parseInt(match.teamScoreboard[1].wicketFall) || 0) : 0;
		let b1 = (match.teamScoreboard && match.teamScoreboard[0]) ? (parseInt(match.teamScoreboard[0].ballsPlayed) || 0) : 0;
		let b2 = (match.teamScoreboard && match.teamScoreboard[1]) ? (parseInt(match.teamScoreboard[1].ballsPlayed) || 0) : 0;

		let resultMsg = "";
		let isAb = false;
		if (match.runningInnings === 0 || b2 === 0) {
			isAb = true;
			resultMsg = "Match Abandoned (No Result)";
			match.status = "abandoned";
			match.winner = "abandoned";
		} else {
			if (s1 > s2) {
				resultMsg = `${team1} won by ${s1 - s2} runs`;
				match.status = "completed";
				match.winner = team1;
			} else if (s2 > s1) {
				let battingSecond = match.batting;
				let wicketsDown = battingSecond === team2 ? w2 : w1;
				let totalPlayers = match.noOfPlayers || 11;
				let wicketsRemaining = Math.max(1, totalPlayers - 1 - wicketsDown);
				resultMsg = `${battingSecond} won by ${wicketsRemaining} wickets`;
				match.status = "completed";
				match.winner = battingSecond;
			} else if (s1 === s2 && b1 > 0 && b2 > 0) {
				resultMsg = "Match Tied";
				match.status = "completed";
				match.winner = "tied";
			} else {
				isAb = true;
				resultMsg = "Match Abandoned (No Result)";
				match.status = "abandoned";
				match.winner = "abandoned";
			}
		}

		match.verdictFlag = 4;
		match.verdict = resultMsg;

		let track = match.batting == match.teams[0] ? 0 : 1;
		if (match.teamScoreboard && match.teamScoreboard[track]) {
			match.teamScoreboard[track].ballsPlayed = match.noOfOvers * getBallsPerOver(match);
		}

		document.querySelectorAll(".score-counter").forEach(yy => yy.classList.add("d-none"));
		let verdEl = document.querySelector("#verdict");
		if (verdEl) verdEl.innerHTML = resultMsg;

		localStorage.setItem("match", JSON.stringify(match));
		if (typeof syncMatchToDb === 'function') syncMatchToDb();

		if (typeof window.openMatchEndedBS === 'function') {
			window.openMatchEndedBS(resultMsg, isAb);
		}
	});
};

window.abandonMatch = function () {
	if (typeof window.closeSettingsBS === 'function') window.closeSettingsBS();
	window.showConfirmModal("Abandon Match", "Are you sure you want to declare this match as Abandoned / Cancelled (No Result)? All scoring will stop and no awards will be announced.", () => {
		let match = JSON.parse(localStorage.getItem("match"));
		if (!match || !match.teams) return;
		if (typeof window.pushUndoState === 'function') window.pushUndoState();

		const abandonReason = "Match Abandoned (No Result)";
		match.verdictFlag = 4;
		match.verdict = abandonReason;
		match.status = "abandoned";
		match.winner = "abandoned";

		document.querySelectorAll(".score-counter").forEach(yy => yy.classList.add("d-none"));
		let verdEl = document.querySelector("#verdict");
		if (verdEl) verdEl.innerHTML = abandonReason;

		localStorage.setItem("match", JSON.stringify(match));
		if (typeof syncMatchToDb === 'function') syncMatchToDb();

		if (typeof window.openMatchEndedBS === 'function') {
			window.openMatchEndedBS(abandonReason, true);
		}
	});
};

window.openReplaceBatterModal = function () {
	let match = JSON.parse(localStorage.getItem("match") || "null");
	if (!match || !match.teams) return;
	let track = match.batting == match.teams[0] ? 0 : 1;
	let lineup = (match.teamLineUp && match.teamLineUp[track]) || [];

	let slotSel = document.getElementById("rb-slot-select");
	let playerSel = document.getElementById("rb-player-select");
	if (!slotSel || !playerSel) return;

	slotSel.innerHTML = `
		<option value="striker">On-Strike: ${match.onStrikeBatsman || "Not Selected"} ★</option>
		<option value="nonstriker">Non-Strike: ${match.nonStrikeBatsman || "Not Selected"}</option>
	`;

	let curS = (match.onStrikeBatsman || "").trim().toLowerCase();
	let curNS = (match.nonStrikeBatsman || "").trim().toLowerCase();
	let optionsHtml = "";
	lineup.forEach(p => {
		if (!p || !p.name) return;
		let nm = p.name.trim();
		let low = nm.toLowerCase();
		if (low === curS || low === curNS) return;
		let tag = p.gotOut ? " (Out)" : "";
		optionsHtml += `<option value="${nm.replace(/"/g, "&quot;")}">${nm}${tag}</option>`;
	});
	if (!optionsHtml) {
		optionsHtml = `<option value="">No other players available in lineup</option>`;
	}
	playerSel.innerHTML = optionsHtml;

	let modalEl = document.getElementById("replace-batter-modal");
	if (modalEl && typeof bootstrap !== "undefined") {
		let inst = bootstrap.Modal.getInstance(modalEl) || new bootstrap.Modal(modalEl);
		inst.show();
	}
};

window.confirmReplaceBatter = function () {
	let match = JSON.parse(localStorage.getItem("match") || "null");
	if (!match || !match.teams) return;
	let track = match.batting == match.teams[0] ? 0 : 1;
	let lineup = (match.teamLineUp && match.teamLineUp[track]) || [];

	let slot = document.getElementById("rb-slot-select")?.value || "striker";
	let newName = document.getElementById("rb-player-select")?.value || "";
	let transfer = document.getElementById("rb-transfer-stats")?.checked !== false;
	if (!newName) {
		alert("Please select a valid batsman.");
		return;
	}

	let oldName = slot === "striker" ? match.onStrikeBatsman : match.nonStrikeBatsman;
	let oldIdx = lineup.findIndex(p => p && p.name && p.name.trim().toLowerCase() === String(oldName || "").trim().toLowerCase());
	let newIdx = lineup.findIndex(p => p && p.name && p.name.trim().toLowerCase() === newName.trim().toLowerCase());

	if (newIdx !== -1) {
		let np = lineup[newIdx];
		np.hasBatted = true;
		np.gotOut = false;
		np.status = "not out";

		if (oldIdx !== -1 && oldIdx !== newIdx) {
			let op = lineup[oldIdx];
			if (transfer) {
				np.runScored = (parseInt(np.runScored, 10) || 0) + (parseInt(op.runScored, 10) || 0);
				np.ballFaced = (parseInt(np.ballFaced, 10) || 0) + (parseInt(op.ballFaced, 10) || 0);
				np.fourHitted = (parseInt(np.fourHitted, 10) || 0) + (parseInt(op.fourHitted, 10) || 0);
				np.sixHitted = (parseInt(np.sixHitted, 10) || 0) + (parseInt(op.sixHitted, 10) || 0);
				np.batPosition = op.batPosition || np.batPosition;

				op.runScored = 0;
				op.ballFaced = 0;
				op.fourHitted = 0;
				op.sixHitted = 0;
				op.hasBatted = false;
				op.gotOut = false;
				op.status = "yet to bat";
			} else {
				op.hasBatted = (parseInt(op.ballFaced, 10) || 0) > 0;
				op.status = op.hasBatted ? "retired hurt" : "yet to bat";
			}
		}
	}

	if (slot === "striker") match.onStrikeBatsman = newName;
	else match.nonStrikeBatsman = newName;

	// Update current partnership batsman name
	let cp = match.teamScoreboard && match.teamScoreboard[track] && match.teamScoreboard[track].currentPartnership;
	if (cp && Array.isArray(cp.batsmen)) {
		let pIdx = cp.batsmen.findIndex(b => String(b || "").trim().toLowerCase() === String(oldName || "").trim().toLowerCase());
		if (pIdx !== -1) cp.batsmen[pIdx] = newName;
	}

	localStorage.setItem("match", JSON.stringify(match));

	let modalEl = document.getElementById("replace-batter-modal");
	if (modalEl && typeof bootstrap !== "undefined") {
		let inst = bootstrap.Modal.getInstance(modalEl);
		if (inst) inst.hide();
	}

	if (typeof window.loadScore === "function") window.loadScore();
	if (typeof syncMatchToDb === "function") syncMatchToDb();
};
