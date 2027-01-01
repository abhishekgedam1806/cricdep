// Smart Wizard Flow Controller

if (typeof window.toTitleCase !== 'function') {
	window.toTitleCase = function (str) {
		if (!str || typeof str !== 'string') return '';
		return str.trim().replace(/\w\S*/g, function (txt) {
			return txt.charAt(0).toUpperCase() + txt.substr(1).toLowerCase();
		});
	};
}

const initialWizardState = {
	step: 1,
	maxStep: 7,
	matchData: {
		type: 'Limited Overs',
		overs: 5,
		ballsPerOver: 6,
		date: '',
		time: '',
		dayNight: false,
		teamA: null,
		teamB: null,
		squadA: [],
		squadB: [],
		playingXiA: [],
		playingXiB: [],
		powerplay: 6,
		maxOversPerBowler: 4,
		wideRebowl: true,
		noballRebowl: true,
		ballType: 'Leather',
		pitchType: 'Turf',
		venue: '',
		ground_id: null,
		ground_latitude: null,
		ground_longitude: null,
		tossWinner: null,
		tossDecision: null
	},
	currentTeamSelectionTarget: 'A',
	currentSquadTeamTab: 'A'
};
let wizState = structuredClone(initialWizardState);

function wizardDraftKey() {
	return 'draft_wizState_' + (JSON.parse(localStorage.getItem('user') || '{}')?.id || 'guest');
}

let getWizardFormValues = () => {
	let wizard = document.querySelector('.wizard-container');
	let values = {};
	if (!wizard) return values;
	wizard.querySelectorAll('input[id], select[id], textarea[id], .rules-stepper-val[id]').forEach(el => {
		if (el.matches('input[type="password"], input[type="file"]')) return;
		values[el.id] = {
			value: ('value' in el) ? el.value : el.textContent,
			checked: ('checked' in el) ? el.checked : undefined
		};
	});
	return values;
};

let restoreWizardFormValues = (values) => {
	if (!values || typeof values !== 'object') return;
	let wizard = document.querySelector('.wizard-container');
	if (!wizard) return;
	Object.entries(values).forEach(([id, saved]) => {
		let el = document.getElementById(id);
		if (!el || !wizard.contains(el) || !saved) return;
		if ('value' in el && saved.value !== undefined) el.value = saved.value;
		if ('checked' in el && saved.checked !== undefined) el.checked = saved.checked;
		if (!('value' in el) && saved.value !== undefined) el.textContent = saved.value;
	});
};
let saveWizDraft = () => {
	let md = wizState.matchData || {};
	let dateEl = document.getElementById('wiz-date');
	let timeEl = document.getElementById('wiz-time');
	let oversEl = document.getElementById('wiz-overs-input');
	let ballsEl = document.getElementById('wiz-balls-input');
	let dayNightEl = document.getElementById('wiz-day-night');
	if (dateEl) md.date = dateEl.value;
	if (timeEl) md.time = timeEl.value;
	if (oversEl && oversEl.value) md.overs = parseInt(oversEl.value) || md.overs;
	if (ballsEl && ballsEl.value) md.ballsPerOver = parseInt(ballsEl.value) || md.ballsPerOver;
	if (dayNightEl) md.dayNight = dayNightEl.checked;
	wizState.matchData = md;
	try {
		localStorage.setItem(wizardDraftKey(), JSON.stringify({ ...wizState, formValues: getWizardFormValues() }));
	} catch (e) {
		console.warn('Could not save match wizard draft:', e);
	}
};
window.saveWizDraft = saveWizDraft;

let restoreWizDraft = () => {
	let draft = localStorage.getItem(wizardDraftKey());
	if (draft) {
		try {
			let parsed = JSON.parse(draft);
			if (parsed && parsed.step) {
				let formValues = parsed.formValues || {};
				delete parsed.formValues;
				wizState = parsed;
				restoreWizardFormValues(formValues);
				return true;
			}
		} catch (e) { }
	}
	return false;
};

let restoreWizardSelectionUI = () => {
	let md = wizState.matchData || {};
	document.querySelectorAll('.wizard-card-selectable').forEach(card => {
		let click = card.getAttribute('onclick') || '';
		let selection = click.match(/selectWizardCard\(this,\s*['"]([^'"]+)['"],\s*['"]([^'"]+)['"]/);
		if (!selection) return;
		let selected = String(md[selection[1]] || '') === selection[2];
		card.classList.toggle('active', selected);
		card.classList.toggle('selected', selected);
		card.classList.toggle('selected-red', selected && selection[1] === 'matchType');
	});
	[['A', md.teamA, 'wiz-team-a-card'], ['B', md.teamB, 'wiz-team-b-card']].forEach(([teamKey, team, cardId]) => {
		let card = document.getElementById(cardId);
		if (!card || !team) return;
		card.classList.add('has-team');
		const badgeHtml = typeof window.renderTeamBadge === 'function'
			? window.renderTeamBadge(team.name || `Team ${teamKey}`, team.img, team.color, 64, 'rounded-circle shadow-sm', 'border:2px solid #E2E8F0;margin:0 auto 10px;')
			: `<img src="${team.img || ''}" class="team-logo-large shadow-sm">`;
		card.innerHTML = `${badgeHtml}
			<div class="fw-bold text-dark fs-5">${team.name || `Team ${teamKey}`}</div>
			<button class="btn btn-sm btn-outline-danger mt-2 rounded-pill px-3">Change</button>`;
	});
	if (md.ballType && typeof selectBallTypeCard === 'function') selectBallTypeCard(md.ballType);
	let powerplay = document.getElementById('wiz-powerplay-val');
	let maxOvers = document.getElementById('wiz-max-overs-val');
	if (powerplay) powerplay.innerText = md.powerplay ?? 6;
	if (maxOvers) maxOvers.innerText = md.maxOversPerBowler ?? 4;
};

// Initialize wizard when loaded
let initWizard = () => {
	if (typeof window.scrollToPageTop === 'function') {
		window.scrollToPageTop();
	} else {
		window.scrollTo(0, 0);
	}

	const pendingSeriesMatch = window._pendingSeriesMatchLaunch || null;
	window._pendingSeriesMatchLaunch = null;

	let restored = pendingSeriesMatch ? false : restoreWizDraft();
	let urlStep = parseInt(new URLSearchParams(window.location.search).get("step") || "0", 10);

	if (pendingSeriesMatch) {
		wizState = structuredClone(initialWizardState);
		const pm = pendingSeriesMatch;
		const md = wizState.matchData;
		md.dbMatchId = Number(pm.dbMatchId || pm.id || 0);
		md.seriesId = Number(pm.series_id || pm.seriesId || 0) || null;
		md.seriesName = pm.seriesName || pm.series_name || '';
		md.seriesMatchNo = pm.seriesMatchNo || pm.match_order || null;
		md.matchUuid = pm.matchUuid || '';
		md.overs = Number(pm.noOfOvers || 20);
		md.ballsPerOver = Number(pm.ballsPerOver || 6);
		md.matchType = pm.matchType || 'Limited Overs';
		md.ballType = pm.ballType || 'Leather';
		md.pitchType = pm.pitchType || 'Turf';
		md.venue = pm.venue || '';
		md.ground_id = Number(pm.ground_id || 0) || null;
		md.umpireUserId = Number(pm.umpire_user_id || 0) || null;
		const now = new Date();
		const stRaw = String(pm.startTime || pm.start_time || '').trim();
		const dtMatch = stRaw.match(/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})/);
		md.date = dtMatch ? dtMatch[1] : now.toISOString().split('T')[0];
		md.time = dtMatch ? dtMatch[2] : now.toTimeString().substring(0, 5);
		const t1Name = window.toTitleCase((pm.teams && pm.teams[0]) || 'Team A');
		const t2Name = window.toTitleCase((pm.teams && pm.teams[1]) || 'Team B');
		const t1Id = Number((pm.teamIds && pm.teamIds[0]) || 0) || null;
		const t2Id = Number((pm.teamIds && pm.teamIds[1]) || 0) || null;
		if (t1Name) {
			const imgA = (pm.teamLogos && pm.teamLogos[0] && !window.isDefaultTeamLogo?.(pm.teamLogos[0])) ? pm.teamLogos[0] : '';
			md.teamA = { id: t1Id, name: t1Name, img: imgA, canScore: true };
		}
		if (t2Name) {
			const imgB = (pm.teamLogos && pm.teamLogos[1] && !window.isDefaultTeamLogo?.(pm.teamLogos[1])) ? pm.teamLogos[1] : '';
			md.teamB = { id: t2Id, name: t2Name, img: imgB, canScore: true };
		}
		const mapPmPlayer = (p) => ({
			id: p.player_id ?? p.id,
			name: p.name || 'Player',
			role: p.role || 'All Rounder',
			profile_image: p.profile_image || '',
			isTemp: Boolean(p.isTemp),
			isCaptain: Boolean(p.isCaptain),
			isViceCaptain: Boolean(p.isViceCaptain),
			isWicketKeeper: Boolean(p.isWicketKeeper)
		});
		const pmXiA = Array.isArray(pm.teamLineUp?.[0]) ? pm.teamLineUp[0].map(mapPmPlayer) : [];
		const pmXiB = Array.isArray(pm.teamLineUp?.[1]) ? pm.teamLineUp[1].map(mapPmPlayer) : [];
		const pmSqA = Array.isArray(pm.squads?.[0]) ? pm.squads[0].map(mapPmPlayer) : [];
		const pmSqB = Array.isArray(pm.squads?.[1]) ? pm.squads[1].map(mapPmPlayer) : [];
		md.playingXiA = pmXiA;
		md.playingXiB = pmXiB;
		md.squadA = pmSqA.length > 0 ? pmSqA : pmXiA.map(p => Object.assign({}, p));
		md.squadB = pmSqB.length > 0 ? pmSqB : pmXiB.map(p => Object.assign({}, p));
		const readyXiA = md.playingXiA.length >= 2 && md.playingXiA.some(p => p.isCaptain);
		const readyXiB = md.playingXiB.length >= 2 && md.playingXiB.some(p => p.isCaptain);
		if (t1Id && t2Id && readyXiA && readyXiB && md.venue) {
			wizState.step = 6;
		} else {
			wizState.step = (t1Id && t2Id) ? 3 : 2;
		}
		let dEl = document.getElementById("wiz-date");
		let tEl = document.getElementById("wiz-time");
		if (dEl) dEl.value = md.date;
		if (tEl) tEl.value = md.time;
		if (md.overs && document.getElementById("wiz-overs-input")) document.getElementById("wiz-overs-input").value = md.overs;
		if (md.ballsPerOver && document.getElementById("wiz-balls-input")) document.getElementById("wiz-balls-input").value = md.ballsPerOver;
		if (pm.rules && typeof pm.rules === 'object') {
			const wr = document.getElementById("wide-runs-val");
			const nr = document.getElementById("noball-runs-val");
			const wc = document.getElementById("wiz-wide-counts");
			const nc = document.getElementById("wiz-noball-counts");
			const wrb = document.getElementById("wiz-wide-rebowl");
			const fh = document.getElementById("wiz-freehit");
			if (wr && pm.rules.wideRuns) wr.innerText = String(pm.rules.wideRuns);
			if (nr && pm.rules.noballRuns) nr.innerText = String(pm.rules.noballRuns);
			if (wc && pm.rules.wideCounts !== undefined) wc.checked = Boolean(pm.rules.wideCounts);
			if (nc && pm.rules.noballCounts !== undefined) nc.checked = Boolean(pm.rules.noballCounts);
			if (wrb && pm.rules.wideRebowl !== undefined) wrb.checked = Boolean(pm.rules.wideRebowl);
			if (fh && pm.rules.freehit !== undefined) fh.checked = Boolean(pm.rules.freehit);
			if (pm.rules.powerplayOvers !== undefined) md.powerplay = Number(pm.rules.powerplayOvers);
			if (pm.rules.maxOversPerBowler !== undefined) md.maxOversPerBowler = Number(pm.rules.maxOversPerBowler);
		}
		if (pm.wagonWheel && typeof pm.wagonWheel === 'object') {
			const dtEl = document.getElementById("wiz-dot-track");
			const sgEl = document.getElementById("wiz-singles-track");
			const bdEl = document.getElementById("wiz-boundary-track");
			if (dtEl && pm.wagonWheel.dotBall !== undefined) dtEl.checked = Boolean(pm.wagonWheel.dotBall);
			if (sgEl && pm.wagonWheel.singles !== undefined) sgEl.checked = Boolean(pm.wagonWheel.singles);
			if (bdEl && pm.wagonWheel.boundary !== undefined) bdEl.checked = Boolean(pm.wagonWheel.boundary);
		}
		restoreWizardSelectionUI();
	} else if (!restored) {
		wizState = structuredClone(initialWizardState);
		// Pre-fill date and time with current
		let now = new Date();
		let dEl = document.getElementById("wiz-date");
		let tEl = document.getElementById("wiz-time");
		if (dEl) dEl.value = now.toISOString().split('T')[0];
		if (tEl) tEl.value = now.toTimeString().substring(0, 5);
	} else {
		if (urlStep >= 1 && urlStep <= (wizState.maxStep || 7) && urlStep <= (wizState.step || 1)) {
			wizState.step = urlStep;
		}
		if (wizState.step === 4) {
			// Rules now lives under Match Ready -> Match Rules & Settings
			wizState.step = 5;
		}
		let md = wizState.matchData;
		let dEl = document.getElementById("wiz-date");
		let tEl = document.getElementById("wiz-time");
		if (md.date && dEl) dEl.value = md.date;
		if (md.time && tEl) tEl.value = md.time;
		if (md.overs && document.getElementById("wiz-overs-input")) document.getElementById("wiz-overs-input").value = md.overs;
		if (md.ballsPerOver && document.getElementById("wiz-balls-input")) document.getElementById("wiz-balls-input").value = md.ballsPerOver;
		if (md.dayNight !== undefined && document.getElementById("wiz-day-night")) document.getElementById("wiz-day-night").checked = md.dayNight;
		restoreWizardSelectionUI();
	}

	// Render umpire picker card on Step 7
	if (typeof renderWizardUmpireCard === 'function') renderWizardUmpireCard();
	let ctn = document.getElementById("main-container");
	if (ctn && !ctn.dataset.draftListener) {
		ctn.addEventListener("input", saveWizDraft);
		ctn.addEventListener("change", saveWizDraft);
		ctn.dataset.draftListener = "true";
	}

	// Hide main header and bottom nav to give full immersive feel
	let topHeader = document.querySelector("#cric-top-header");
	if (topHeader) topHeader.classList.add("d-none");
	let bottomNav = document.querySelector("#cric-bottom-nav");
	if (bottomNav) bottomNav.classList.add("d-none");

	updateWizardUI();

	try {
		let sp = new URLSearchParams(window.location.search);
		sp.set("v", "create_match_wizard");
		sp.set("step", String(wizState.step || 1));
		history.replaceState({ v: "create_match_wizard", step: wizState.step || 1 }, "", `${window.location.pathname}?${sp.toString()}`);
	} catch (e) { }

	if (typeof window.scrollToPageTop === 'function') {
		window.scrollToPageTop();
	}
};

let goToStep = (stepNum) => {
	if (stepNum < 1 || stepNum > wizState.maxStep) return;

	// Validation before proceeding
	if (stepNum > wizState.step) {
		if (wizState.step === 1 && !validateStep1()) return;
		if (wizState.step === 2 && !validateStep2()) return;
		if (wizState.step === 3 && !validateStep3()) return;
		if (wizState.step === 4 && !validateStep4()) return;
		if (wizState.step === 5 && !validateStep5()) return;
		if (wizState.step === 6 && !validateStep6()) return;
	}

	let prevStepNum = wizState.step;
	wizState.step = stepNum;
	saveWizDraft();
	updateWizardUI();

	if (!window._wizPopState && stepNum !== prevStepNum) {
		try {
			let sp = new URLSearchParams(window.location.search);
			sp.set("v", "create_match_wizard");
			sp.set("step", String(stepNum));
			history.pushState({ v: "create_match_wizard", step: stepNum }, "", `${window.location.pathname}?${sp.toString()}`);
			window.__cricNavDepth = (window.__cricNavDepth || 0) + 1;
		} catch (e) { }
	}

	// Always scroll to top when changing wizard steps
	if (typeof window.scrollToPageTop === 'function') {
		window.scrollToPageTop();
	} else {
		window.scrollTo(0, 0);
		if (document.documentElement) document.documentElement.scrollTop = 0;
		if (document.body) document.body.scrollTop = 0;
	}
};
window.goToStep = goToStep;

const VISIBLE_WIZARD_STEPS = [1, 2, 3, 5, 6];
let wizReturnToCommandCenter = false;

let editFromCommandCenter = (stepNum) => {
	wizReturnToCommandCenter = true;
	goToStep(stepNum);
};
window.editFromCommandCenter = editFromCommandCenter;

let handleWizardHeaderClose = () => {
	if (wizReturnToCommandCenter || wizState.step === 4) {
		wizReturnToCommandCenter = false;
		goToStep(wizState.maxStep);
		return;
	}
	if (typeof loadHome === 'function') loadHome();
};
window.handleWizardHeaderClose = handleWizardHeaderClose;

let nextStep = () => {
	if (wizReturnToCommandCenter && wizState.step < wizState.maxStep) {
		if (wizState.step === 1 && !validateStep1()) return;
		if (wizState.step === 2 && !validateStep2()) return;
		if (wizState.step === 3 && !validateStep3()) return;
		if (wizState.step === 4 && !validateStep4()) return;
		if (wizState.step === 5 && !validateStep5()) return;
		if (wizState.step === 6 && !validateStep6()) return;
		wizReturnToCommandCenter = false;
		goToStep(wizState.maxStep);
		return;
	}
	if (wizState.step === 3) {
		if (!validateStep3()) return;
		validateStep4();
		goToStep(5);
	} else if (wizState.step === 4) {
		if (!validateStep4()) return;
		goToStep(wizState.maxStep);
	} else {
		goToStep(wizState.step + 1);
	}
	if (typeof window.scrollToPageTop === 'function') {
		window.scrollToPageTop();
	}
};
let prevStep = () => {
	if (wizReturnToCommandCenter && wizState.step < wizState.maxStep) {
		wizReturnToCommandCenter = false;
		goToStep(wizState.maxStep);
		return;
	}
	if (wizState.step === 5) {
		goToStep(3);
	} else if (wizState.step === 4) {
		goToStep(wizState.maxStep);
	} else {
		goToStep(wizState.step - 1);
	}
	if (typeof window.scrollToPageTop === 'function') {
		window.scrollToPageTop();
	}
};

let updateWizardUI = () => {
	let progressWrap = document.querySelector(".wizard-progress");
	let titleEl = document.getElementById("wizard-main-title");
	let isRulesOverlay = wizState.step === 4;

	// Update progress bar & indicators (5 visible steps: Basics, Teams, Players, Venue, Toss)
	if (progressWrap) progressWrap.style.display = isRulesOverlay ? "none" : "";
	if (titleEl) titleEl.textContent = isRulesOverlay ? "Match Rules & Settings" : "Create Match";

	if (!isRulesOverlay && wizState.step <= 6) {
		let activeIdx = Math.max(0, VISIBLE_WIZARD_STEPS.indexOf(wizState.step));
		let progressPercent = (activeIdx / (VISIBLE_WIZARD_STEPS.length - 1)) * 100;
		let fillEl = document.getElementById("wizard-progress-fill");
		if (fillEl) fillEl.style.width = progressPercent + "%";

		VISIBLE_WIZARD_STEPS.forEach((stepId, idx) => {
			let ind = document.getElementById("step-ind-" + stepId);
			let col = document.getElementById("step-col-" + stepId);
			let title = col ? col.querySelector(".wizard-step-title") : null;
			if (!ind) return;

			// Reset all classes
			ind.className = "wizard-step-indicator";
			if (col) col.classList.remove("is-active", "is-completed");
			if (title) title.style.color = "";

			if (idx < activeIdx) {
				// Completed step — green filled circle + check icon
				ind.classList.add("completed");
				ind.innerHTML = '<i class="fas fa-check" style="font-size:12px;"></i>';
				if (col) col.classList.add("is-completed");
				if (title) title.style.color = "var(--cric-green)";
			} else if (idx === activeIdx) {
				// Active step
				ind.classList.add("active");
				ind.innerHTML = idx + 1;
				if (col) col.classList.add("is-active");
				if (title) title.style.color = "var(--cric-green)";
			} else {
				// Future step
				ind.innerHTML = idx + 1;
				if (title) title.style.color = "#9CA3AF";
			}
		});
	}

	// Show/hide content panes
	for (let i = 1; i <= wizState.maxStep; i++) {
		let content = document.getElementById("step-content-" + i);
		if (content) {
			if (i === wizState.step) {
				content.classList.add("active");
			} else {
				content.classList.remove("active");
			}
		}
	}

	// Update Footer / Headers based on step
	let footer = document.getElementById("wizard-footer");
	let footerSpacer = document.getElementById("wizard-footer-spacer");
	let header = document.querySelector(".wizard-header");

	if (wizState.step === wizState.maxStep) {
		if (!wizState.matchData.ballType || !wizState.matchData.pitchType) validateStep4();
		// Command Center mode
		wizReturnToCommandCenter = false;
		if (footer) footer.style.display = "none";
		if (footerSpacer) footerSpacer.style.display = "none";
		if (header) header.style.display = "none";
		prepareCommandCenter();
	} else {
		if (footer) footer.style.display = "flex";
		if (footerSpacer) footerSpacer.style.display = "block";
		if (header) header.style.display = "block";

		let prevBtn = document.getElementById("btn-wiz-prev");
		let nextBtn = document.getElementById("btn-wiz-next");

		if (wizReturnToCommandCenter || wizState.step === 4) {
			prevBtn.style.visibility = "visible";
			prevBtn.innerHTML = "<i class='fas fa-arrow-left' style='margin-right:6px !important;'></i>Back";
			nextBtn.innerHTML = "Save &amp; Return <i class='fas fa-check-circle' style='margin-left:6px !important;margin-right:0 !important;'></i>";
			nextBtn.classList.remove("btn-cric-red");
			nextBtn.classList.add("btn-cric-green");
		} else {
			prevBtn.innerHTML = "Back";
			if (wizState.step === 1) {
				prevBtn.style.visibility = "hidden";
			} else {
				prevBtn.style.visibility = "visible";
			}

			if (wizState.step === 6) {
				nextBtn.innerHTML = "Finish Setup <i class='fas fa-check-circle ms-1'></i>";
				nextBtn.classList.remove("btn-cric-red");
				nextBtn.classList.add("btn-cric-green");
			} else {
				nextBtn.innerHTML = "Continue <i class='fas fa-arrow-right ms-1'></i>";
				nextBtn.classList.remove("btn-cric-green");
				nextBtn.classList.add("btn-cric-red");
			}
		}
	}

	// Step specific hooks
	if (wizState.step === 3) {
		document.getElementById("lbl-squad-team-a").innerText = wizState.matchData.teamA ? wizState.matchData.teamA.name : "Team A";
		document.getElementById("lbl-squad-team-b").innerText = wizState.matchData.teamB ? wizState.matchData.teamB.name : "Team B";
		loadWizardPlayers(wizState.currentSquadTeamTab);
	}
	if (wizState.step === 5) {
		renderWizardVenues();
	}
	if (wizState.step === 6) {
		document.getElementById("toss-vs-text").innerText = `${wizState.matchData.teamA?.name} vs ${wizState.matchData.teamB?.name}`;

		let imgA = document.getElementById("toss-img-a");
		let imgB = document.getElementById("toss-img-b");
		let nameA = document.getElementById("toss-name-a");
		let nameB = document.getElementById("toss-name-b");

		if (imgA) imgA.src = wizState.matchData.teamA?.img || 'https://placehold.co/100x100?text=A';
		if (imgB) imgB.src = wizState.matchData.teamB?.img || 'https://placehold.co/100x100?text=B';
		if (nameA) nameA.innerText = wizState.matchData.teamA?.name || "Team A";
		if (nameB) nameB.innerText = wizState.matchData.teamB?.name || "Team B";

		selectTossWinnerCard(wizState.matchData.tossWinner);
		selectTossDecisionCard(wizState.matchData.tossDecision);
	}
};

// Generic Selectable Card logic
let selectWizardCard = (element, key, value) => {
	// Find siblings and remove active/selected
	let siblings = element.closest('.row').querySelectorAll('.wizard-card-selectable');
	siblings.forEach(el => el.classList.remove('active', 'selected', 'selected-red'));

	element.classList.add('active', 'selected');
	wizState.matchData[key] = value;

	// Special hooks
	if (key === 'matchType' && value === 'Test Match') {
		let input = document.getElementById("wiz-overs-input");
		if (input) {
			input.value = 90;
			wizState.matchData.overs = 90;
		}
	} else if (key === 'matchType' && value !== 'Test Match') {
		let input = document.getElementById("wiz-overs-input");
		if (input) {
			input.value = 5;
			wizState.matchData.overs = 5;
		}
	}
	saveWizDraft();
};

window.adjustOvers = (delta) => {
	let input = document.getElementById("wiz-overs-input");
	if (input) {
		let val = (parseInt(input.value) || 0) + delta;
		val = Math.max(1, Math.min(100, val));
		input.value = val;
		wizState.matchData.overs = val;
	}
};

window.onOversInputChange = (val) => {
	let parsed = parseInt(val) || 5;
	if (parsed < 1) parsed = 1;
	if (parsed > 100) parsed = 100;
	document.getElementById("wiz-overs-input").value = parsed;
	wizState.matchData.overs = parsed;
};

window.adjustBalls = (delta) => {
	let input = document.getElementById("wiz-balls-input");
	if (input) {
		let val = Math.max(1, (parseInt(input.value) || 0) + delta);
		input.value = val;
		wizState.matchData.ballsPerOver = val;
	}
};

window.onBallsInputChange = (val) => {
	let parsed = parseInt(val) || 6;
	if (parsed < 1) parsed = 1;
	document.getElementById("wiz-balls-input").value = parsed;
	wizState.matchData.ballsPerOver = parsed;
};

window.selectBallTypeCard = (type) => {
	let lEl = document.getElementById('wiz-ball-leather-card');
	let tEl = document.getElementById('wiz-ball-tennis-card');
	if (lEl) {
		lEl.classList.toggle('selected', type === 'Leather');
		lEl.classList.toggle('active', type === 'Leather');
	}
	if (tEl) {
		tEl.classList.toggle('selected', type === 'Tennis');
		tEl.classList.toggle('active', type === 'Tennis');
	}

	let hiddenSelect = document.getElementById("wiz-ball-type");
	if (hiddenSelect) hiddenSelect.value = type;
	wizState.matchData.ballType = type;
};

// Validations
let validateStep1 = () => {
	let dEl = document.getElementById("wiz-date");
	let tEl = document.getElementById("wiz-time");
	wizState.matchData.date = dEl ? dEl.value : new Date().toISOString().split('T')[0];
	wizState.matchData.time = tEl ? tEl.value : '10:00';

	let oversInput = document.getElementById("wiz-overs-input");
	let oversVal = oversInput ? (parseInt(oversInput.value) || 5) : 5;
	if (oversVal <= 0 || oversVal > 100) {
		alert("Please enter a valid number of overs (1-100).");
		return false;
	}
	wizState.matchData.overs = oversVal;

	let ballsInput = document.getElementById("wiz-balls-input");
	let ballsVal = ballsInput ? (parseInt(ballsInput.value) || 6) : 6;
	if (ballsVal <= 0) {
		alert("Please enter a valid number of balls per over.");
		return false;
	}
	wizState.matchData.ballsPerOver = ballsVal;

	wizState.matchData.dayNight = document.getElementById("wiz-day-night").checked;

	if (!wizState.matchData.date || !wizState.matchData.time) {
		alert("Please select date and time.");
		return false;
	}
	return true;
};

let validateStep2 = () => {
	if (!wizState.matchData.teamA || !wizState.matchData.teamB) {
		alert("Please select both teams to continue.");
		return false;
	}
	if (wizState.matchData.teamA.id === wizState.matchData.teamB.id) {
		alert("Team A and Team B cannot be the same.");
		return false;
	}
	return true;
};

let validateStep3 = () => {
	let teamAName = wizState.matchData.teamA?.name || 'Team A';
	let teamBName = wizState.matchData.teamB?.name || 'Team B';
	if (wizState.matchData.playingXiA.length < 2 || wizState.matchData.playingXiB.length < 2) {
		alert("Please select at least 2 players in Playing XI for both teams.");
		return false;
	}

	// Universal Conflict check: Ensure no player is in both Playing XIs
	let xiANames = wizState.matchData.playingXiA.map(p => (p.name || '').trim().toLowerCase());
	let xiAIds = wizState.matchData.playingXiA.map(p => String(p.id));

	for (let pB of wizState.matchData.playingXiB) {
		let bName = (pB.name || '').trim().toLowerCase();
		let bId = String(pB.id);
		if (xiAIds.includes(bId) || xiANames.includes(bName)) {
			alert(`Rule Conflict: "${pB.name}" cannot play for both teams! Please remove this player from one of the teams.`);
			return false;
		}
	}

	// Captain requirement: Both teams must designate a Captain (C)
	if (!wizState.matchData.playingXiA.some(p => p && p.isCaptain)) {
		let radA = document.getElementById("squadTeamA");
		if (radA) radA.checked = true;
		if (typeof loadWizardPlayers === 'function') loadWizardPlayers('A');
		alert(`Please select a Captain (C) for ${teamAName} before continuing.`);
		return false;
	}
	if (!wizState.matchData.playingXiB.some(p => p && p.isCaptain)) {
		let radB = document.getElementById("squadTeamB");
		if (radB) radB.checked = true;
		if (typeof loadWizardPlayers === 'function') loadWizardPlayers('B');
		alert(`Please select a Captain (C) for ${teamBName} before continuing.`);
		return false;
	}

	return true;
};

let validateStep4 = () => {
	wizState.matchData.ballType = document.getElementById("wiz-ball-type").value;
	wizState.matchData.pitchType = document.getElementById("wiz-pitch-type").value;
	return true;
};

let validateStep5 = () => {
	if (!wizState.matchData.venue || !wizState.matchData.ground_id) {
		alert("Please select a ground before continuing.");
		return false;
	}
	return true;
};

let validateStep6 = () => {
	let winA = document.getElementById("tossWinA")?.checked;
	let winB = document.getElementById("tossWinB")?.checked;
	let bat = document.getElementById("tossBat")?.checked;
	let bowl = document.getElementById("tossBowl")?.checked;

	if (!winA && !winB) {
		alert("Please flip the coin or select which team won the toss.");
		return false;
	}
	if (!bat && !bowl) {
		alert("Please select whether the winner chose Bat First or Bowl First.");
		return false;
	}

	wizState.matchData.tossWinner = winA ? 'A' : 'B';
	wizState.matchData.tossDecision = bat ? 'Bat' : 'Bowl';
	return true;
};

// Drawers
let closeDrawers = () => {
	document.querySelectorAll(".drawer-overlay").forEach(el => el.style.display = "none");
	document.querySelectorAll(".slide-drawer").forEach(el => el.style.bottom = "-100%");
};

let openTeamSelectDrawer = (teamTarget) => {
	wizState.currentTeamSelectionTarget = teamTarget;
	document.getElementById("drawer-team-select-overlay").style.display = "block";
	document.getElementById("drawer-team-select").style.bottom = "0";
	loadTeamsForWizard();
};

// --- Logo Upload and Preview for Wizard ---
let previewTeamLogoWiz = (input) => {
	if (input.files && input.files[0]) {
		let file = input.files[0];
		let warningEl = document.getElementById("new-team-logo-warning-wiz");
		if (!file.type.startsWith("image/")) {
			if (warningEl) {
				warningEl.innerText = "Please select an image file only.";
				warningEl.classList.remove("d-none");
			} else {
				alert("Please select an image file only.");
			}
			input.value = "";
			return;
		}
		if (file.size > MAX_IMAGE_SIZE) {
			if (warningEl) {
				warningEl.innerText = `Warning: Logo size is ${(file.size / (1024 * 1024)).toFixed(2)}MB, which exceeds 2MB limit. Please upload a smaller image.`;
				warningEl.classList.remove("d-none");
			}
			input.value = "";
			return;
		}
		if (warningEl) warningEl.classList.add("d-none");
		let reader = new FileReader();
		reader.onload = (e) => {
			let rawBase64 = e.target.result;
			if (typeof window.compressBase64ImageJS === 'function') {
				window.compressBase64ImageJS(rawBase64, 256, 256, 0.74, (base64) => {
					let preview = document.getElementById("new-team-logo-preview-wiz");
					if (preview) {
						preview.src = base64;
						preview.style.display = "block";
					}
					document.getElementById("new-team-logo-wiz-val").value = base64;
				});
			} else {
				let preview = document.getElementById("new-team-logo-preview-wiz");
				if (preview) {
					preview.src = rawBase64;
					preview.style.display = "block";
				}
				document.getElementById("new-team-logo-wiz-val").value = rawBase64;
			}
		};
		reader.readAsDataURL(file);
	}
};
window.previewTeamLogoWiz = previewTeamLogoWiz;

// Map logic inside wizard
let wizCreateTeamMap = null;
let wizCreateTeamMarker = null;

let initWizardCreateTeamMap = () => {
	let mapContainer = document.getElementById("drawer-ground-map-client");
	if (!mapContainer) return;

	let defaultLat = 21.1458;
	let defaultLng = 79.0882;

	document.getElementById("new-team-ground-lat").value = defaultLat;
	document.getElementById("new-team-ground-lng").value = defaultLng;

	if (wizCreateTeamMap) {
		wizCreateTeamMap.invalidateSize();
		wizCreateTeamMap.setView([defaultLat, defaultLng], 13);
		if (wizCreateTeamMarker) {
			wizCreateTeamMarker.setLatLng([defaultLat, defaultLng]);
		}
		return;
	}

	wizCreateTeamMap = L.map('drawer-ground-map-client').setView([defaultLat, defaultLng], 13);

	L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
		attribution: '&copy; OpenStreetMap'
	}).addTo(wizCreateTeamMap);

	wizCreateTeamMarker = L.marker([defaultLat, defaultLng], {
		draggable: true
	}).addTo(wizCreateTeamMap);

	wizCreateTeamMarker.on('dragend', function () {
		let position = wizCreateTeamMarker.getLatLng();
		updateWizCoordsAndGeocode(position.lat, position.lng);
	});

	wizCreateTeamMap.on('click', function (e) {
		let lat = e.latlng.lat;
		let lng = e.latlng.lng;
		wizCreateTeamMarker.setLatLng([lat, lng]);
		updateWizCoordsAndGeocode(lat, lng);
	});
};

let updateWizCoordsAndGeocode = (lat, lng) => {
	document.getElementById("new-team-ground-lat").value = lat.toFixed(6);
	document.getElementById("new-team-ground-lng").value = lng.toFixed(6);

	document.getElementById("new-team-ground-select").value = "";

	fetch(`https://nominatim.openstreetmap.org/reverse?lat=${lat}&lon=${lng}&format=json`)
		.then(res => res.json())
		.then(data => {
			if (data) {
				let address = data.display_name || "";
				let city = data.address.city || data.address.town || data.address.village || data.address.suburb || data.address.county || "Nagpur";
				let shortAddress = address.split(',').slice(0, 3).join(',').trim();

				document.getElementById("new-team-ground-address").value = shortAddress || address;
				document.getElementById("new-team-ground-city").value = city;
			}
		})
		.catch(err => console.warn("OSM Reverse Geocode failed:", err));
};

let onWizardHomeGroundChange = (value) => {
	let groundInfo = PREDEFINED_GROUNDS[value];
	if (groundInfo) {
		document.getElementById("new-team-ground").value = groundInfo.name;
		document.getElementById("new-team-ground-address").value = groundInfo.address;
		document.getElementById("new-team-ground-city").value = groundInfo.city;
		document.getElementById("new-team-ground-lat").value = groundInfo.lat;
		document.getElementById("new-team-ground-lng").value = groundInfo.lng;

		if (wizCreateTeamMap && wizCreateTeamMarker) {
			wizCreateTeamMap.setView([groundInfo.lat, groundInfo.lng], 15);
			wizCreateTeamMarker.setLatLng([groundInfo.lat, groundInfo.lng]);
			setTimeout(() => { wizCreateTeamMap.invalidateSize(); }, 200);
		}
	} else {
		document.getElementById("new-team-ground").value = "";
		document.getElementById("new-team-ground-address").value = "";
		document.getElementById("new-team-ground-city").value = "";
		document.getElementById("new-team-ground-lat").value = "";
		document.getElementById("new-team-ground-lng").value = "";
	}
};
window.onWizardHomeGroundChange = onWizardHomeGroundChange;

let syncWizCustomColor = (value) => {
	document.querySelectorAll('input[name="team-color-wiz"]').forEach(radio => {
		radio.checked = false;
	});
};
window.syncWizCustomColor = syncWizCustomColor;

window.openCreateTeamModal = () => {
	let drawerOverlay = document.getElementById("drawer-create-team-overlay");
	let drawerEl = document.getElementById("drawer-create-team");
	if (drawerOverlay && drawerEl) {
		// Wizard context: open the slide-up team creation drawer
		drawerOverlay.style.display = "block";
		drawerEl.style.bottom = "0";

		// Wait for transition to complete, then render map
		setTimeout(() => {
			initWizardCreateTeamMap();
		}, 300);
	} else {
		// Fallback for non-wizard pages: open Bootstrap modal
		let modalEl = document.getElementById("createTeamModal");
		if (modalEl) new bootstrap.Modal(modalEl).show();
	}
};

let createTeamSubmit = () => {
	let name = window.toTitleCase(document.getElementById("new-team-name").value.trim());
	let captain = window.toTitleCase(document.getElementById("new-team-captain").value.trim());
	let abbreviation = document.getElementById("new-team-abbreviation").value.trim();

	// Determine color: check predefined dots first, fallback to hex picker
	let colorRadio = document.querySelector('input[name="team-color-wiz"]:checked');
	let color = colorRadio ? colorRadio.value : document.getElementById("new-team-color").value;

	let home_ground = document.getElementById("new-team-ground").value.trim();
	let description = document.getElementById("new-team-slogan").value.trim();
	let address = document.getElementById("new-team-ground-address").value.trim();
	let city = document.getElementById("new-team-ground-city").value.trim();
	let latitude = document.getElementById("new-team-ground-lat").value;
	let longitude = document.getElementById("new-team-ground-lng").value;
	let logo = document.getElementById("new-team-logo-wiz-val").value;

	if (!name || !captain) {
		alert("Team Name and Captain Name are required.");
		return;
	}

	let user = JSON.parse(localStorage.getItem("user") || "{}");
	let user_id = user.id || 1;

	let payload = { name, captain, abbreviation, color, home_ground, description, address, city, latitude, longitude, logo, user_id };

	fetch("app/api.php?action=create_player_team", {
		method: "POST",
		headers: { "Content-Type": "application/json" },
		body: JSON.stringify(payload)
	})
		.then(res => res.json())
		.then(res => {
			if (res.status === 'success') {
				alert("Team created successfully!");
				closeDrawers();

				// Reset wizard drawer fields
				document.getElementById("create-team-form").reset();
				let previewImg = document.getElementById("new-team-logo-preview-wiz");
				if (previewImg) {
					previewImg.src = "";
					previewImg.style.display = "none";
				}
				document.getElementById("new-team-logo-wiz-val").value = "";

				// Re-open team select drawer and refresh team list
				openTeamSelectDrawer(wizState.currentTeamSelectionTarget);
			} else {
				alert("Failed to create team: " + res.message);
			}
		})
		.catch(err => {
			console.error("Error creating team:", err);
			alert("Failed to connect to server.");
		});
};

let allWizardTeams = [];
let wizardTeamPickerMode = 'A';
let wizardTeamRequest = 0;
let wizardTeamsReady = false;
let wizardHasScoringTeam = false;
let wizardTeamTab = 'my';

window.switchWizardTeamTab = (tab) => {
	wizardTeamTab = tab || 'my';
	const tabIds = { my: 'wiz-tab-my', opponents: 'wiz-tab-opponents', all: 'wiz-tab-all', add: 'wiz-tab-add' };
	Object.entries(tabIds).forEach(([key, id]) => {
		document.getElementById(id)?.classList.toggle('active', key === wizardTeamTab);
	});
	const isAdd = wizardTeamTab === 'add';
	document.getElementById('wts-search-wrap')?.classList.toggle('d-none', isAdd);
	document.getElementById('wizard-list-panel')?.classList.toggle('d-none', isAdd);
	document.getElementById('wizard-add-new-panel')?.classList.toggle('d-none', !isAdd);
	if (!isAdd) {
		const search = document.getElementById('wizard-team-search');
		filterWizardTeams(search ? search.value : '');
	}
};

let loadTeamsForWizard = (mode = wizState.currentTeamSelectionTarget, query = '') => {
	let listContainer = document.getElementById("wizard-teams-list");
	if (!listContainer) return;
	const request = ++wizardTeamRequest;
	wizardTeamPickerMode = mode;
	wizardTeamsReady = false;
	wizardHasScoringTeam = false;
	allWizardTeams = [];
	const search = document.getElementById("wizard-team-search");
	document.getElementById("wizard-team-picker-title").textContent = mode === 'join' ? 'Join a Team' : 'Select a team';
	search.value = query;
	search.placeholder = 'Search teams or locations';
	document.getElementById("wizard-team-footer-actions")?.classList.toggle('d-none', mode === 'join');
	document.getElementById("wizard-back-to-my-teams")?.classList.toggle('d-none', mode !== 'join');
	switchWizardTeamTab(mode === 'join' ? 'all' : 'my');
	document.getElementById("wizard-team-picker-help").textContent = mode === 'join'
		? 'Choose a team to send a join request. Scoring requires owner or admin access.'
		: 'Select any team from database or nearby location, or add a new team.';
	initTeamSearchListener();
	listContainer.innerHTML = `<div class="text-center p-3"><div class="spinner-border spinner-border-sm text-danger" role="status"></div> Loading teams...</div>`;

	fetch("app/api.php?action=list_teams" + (mode === 'join' ? '' : '&scope=match'))
		.then(res => res.json())
		.then(res => {
			if (request !== wizardTeamRequest || !listContainer.isConnected) return;
			if (res.status === 'success') {
				const teams = res.data || [];
				if (mode === 'join') {
					allWizardTeams = teams;
				} else {
					const currentUser = JSON.parse(localStorage.getItem('user') || '{}');
					const userCity = String(currentUser.city || '').trim().toLowerCase();
					wizardHasScoringTeam = teams.some(team => Number(team.can_score) === 1);
					for (const side of ['teamA', 'teamB']) {
						const selected = wizState.matchData[side];
						if (selected) selected.canScore = teams.some(team => Number(team.id) === Number(selected.id) && Number(team.can_score) === 1);
					}
					const otherTeam = wizState.matchData[mode === 'A' ? 'teamB' : 'teamA'];
					allWizardTeams = teams
						.filter(team => Number(team.id) !== Number(otherTeam?.id))
						.sort((a, b) => {
							const aNear = userCity && String(a.city || '').trim().toLowerCase() === userCity ? 1 : 0;
							const bNear = userCity && String(b.city || '').trim().toLowerCase() === userCity ? 1 : 0;
							if (aNear !== bNear) return bNear - aNear;
							return Number(b.can_score || 0) - Number(a.can_score || 0);
						});
					if (!wizardHasScoringTeam) {
						switchWizardTeamTab('all');
					} else if (mode === 'B' && otherTeam) {
						switchWizardTeamTab('opponents');
					}
				}
				wizardTeamsReady = true;
				filterWizardTeams(search.value);
			} else {
				listContainer.textContent = res.message || 'Could not load teams.';
			}
		})
		.catch(err => {
			if (request !== wizardTeamRequest || !listContainer.isConnected) return;
			console.error("Error loading teams:", err);
			listContainer.innerHTML = `<div class="text-danger small p-2">Error connecting to server.</div>`;
		});
};

let renderWizardTeams = (teams) => {
	let listContainer = document.getElementById("wizard-teams-list");
	if (!listContainer) return;
	listContainer.replaceChildren();
	if (teams.length === 0) {
		listContainer.textContent = wizardTeamTab === 'my'
			? 'No owned teams found. Switch to All Teams or Opponents, or Add New.'
			: 'No matching teams.';
		return;
	}
	teams.forEach(t => {
		let logoUrl = !window.isDefaultTeamLogo?.(t.logo) ? t.logo : '';
		const row = document.createElement('button');
		row.type = 'button';
		row.className = 'wts-team-card';
		const mediaHtml = typeof window.renderTeamBadge === 'function'
			? window.renderTeamBadge(t.name, logoUrl, t.color, 46, 'rounded-circle', 'border:1px solid #E2E8F0;')
			: `<img class="rounded-circle border flex-shrink-0" width="46" height="46" style="object-fit:cover;" alt="" src="${logoUrl}">`;
		row.innerHTML = `${mediaHtml}<span class="flex-grow-1 text-start min-w-0"><strong class="d-block text-dark text-truncate" style="font-size:14px;"></strong><small class="d-block text-muted text-truncate" style="font-size:12px;"></small></span>`;
		row.querySelector('strong').textContent = t.name;
		const detail = row.querySelector('small');
		const metaParts = [];
		if (t.city) metaParts.push(t.city);
		if (t.captain) metaParts.push('Captain: ' + t.captain);
		detail.textContent = wizardTeamPickerMode === 'join' ? 'Request to join'
			: (Number(t.can_score) === 1 ? (metaParts.length ? metaParts.join(' • ') + ' • My Team' : 'You can score for this team') : (metaParts.join(' • ') || 'Registered team'));
		row.addEventListener('click', () => {
			if (wizardTeamPickerMode === 'join') requestWizardTeamJoin(t.id, row, detail);
			else confirmTeamSelection(t.id, t.name, logoUrl);
		});
		listContainer.append(row);
	});
};

async function requestWizardTeamJoin(teamId, row, detail) {
	row.disabled = true;
	try {
		const response = await fetch('app/api.php?action=request_join_team', {
			method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ team_id: teamId })
		});
		const result = await response.json();
		detail.textContent = result.message || 'Could not send join request.';
		if (result.status === 'success') {
			window.refreshNotificationCount?.();
			return;
		}
	} catch (error) {
		detail.textContent = 'Could not send join request. Try again.';
	}
	row.disabled = false;
}

function filterWizardTeams(rawQuery) {
	if (!wizardTeamsReady) return;
	const query = rawQuery.trim().toLowerCase();
	const filtered = allWizardTeams.filter(team => {
		if (wizardTeamPickerMode !== 'join') {
			if (wizardTeamTab === 'my' && Number(team.can_score) !== 1) return false;
			if (wizardTeamTab === 'opponents' && Number(team.can_score) === 1) return false;
		}
		if (!query) return true;
		return String(team.name || '').toLowerCase().includes(query) ||
			String(team.captain || '').toLowerCase().includes(query) ||
			String(team.city || '').toLowerCase().includes(query) ||
			String(team.address || '').toLowerCase().includes(query);
	});
	renderWizardTeams(filtered);
}

window.previewQuickWizardTeamLogo = (input) => {
	if (!input?.files?.[0]) return;
	const file = input.files[0];
	if (!file.type.startsWith('image/')) {
		alert('Please select an image file only.');
		input.value = '';
		return;
	}
	if (file.size > MAX_IMAGE_SIZE) {
		alert('Logo size exceeds 2MB limit.');
		input.value = '';
		return;
	}
	const reader = new FileReader();
	reader.onload = (e) => {
		const applyPreview = (src) => {
			const preview = document.getElementById('wiz-quick-team-logo-preview');
			if (preview) {
				preview.src = src;
				preview.style.display = 'block';
			}
			const valEl = document.getElementById('wiz-quick-team-logo-val');
			if (valEl) valEl.value = src;
		};
		if (typeof window.compressBase64ImageJS === 'function') {
			window.compressBase64ImageJS(e.target.result, 256, 256, 0.74, applyPreview);
		} else {
			applyPreview(e.target.result);
		}
	};
	reader.readAsDataURL(file);
};

window.submitQuickWizardTeam = async () => {
	const nameEl = document.getElementById('wiz-quick-team-name');
	const captainEl = document.getElementById('wiz-quick-team-captain');
	const mobileEl = document.getElementById('wiz-quick-team-mobile');
	const logoEl = document.getElementById('wiz-quick-team-logo-val');
	const btn = document.getElementById('wiz-quick-create-btn');

	const rawName = (nameEl?.value || '').trim();
	if (!rawName) {
		alert('Please enter team name.');
		nameEl?.focus();
		return;
	}
	const user = JSON.parse(localStorage.getItem('user') || '{}');
	const name = window.toTitleCase ? window.toTitleCase(rawName) : rawName;
	const captain = (captainEl?.value || '').trim() || user.name || 'Captain';
	const abbreviation = rawName.replace(/[^A-Za-z0-9]/g, '').slice(0, 4).toUpperCase() || 'TEAM';
	const logo = (logoEl?.value && !window.isDefaultTeamLogo?.(logoEl.value)) ? logoEl.value : '';
	const description = mobileEl?.value?.trim() ? `Captain Mobile: ${mobileEl.value.trim()}` : '';

	if (btn) { btn.disabled = true; btn.textContent = 'CREATING...'; }
	try {
		const response = await fetch('app/api.php?action=create_player_team', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({ name, captain, abbreviation, logo, description, user_id: user.id || 1 })
		});
		const res = await response.json();
		if (res.status === 'success' && res.team_id) {
			document.getElementById('wizard-add-new-panel')?.reset();
			const preview = document.getElementById('wiz-quick-team-logo-preview');
			if (preview) { preview.src = ''; preview.style.display = 'none'; }
			if (logoEl) logoEl.value = '';
			confirmTeamSelection(res.team_id, name, logo);
		} else {
			alert(res.message || 'Could not create team.');
		}
	} catch (err) {
		console.error('Quick team creation failed:', err);
		alert('Failed to connect to server.');
	} finally {
		if (btn) { btn.disabled = false; btn.textContent = 'CREATE & SELECT TEAM'; }
	}
};

let initTeamSearchListener = () => {
	let searchInput = document.getElementById("wizard-team-search");
	if (searchInput && !searchInput.dataset.listenerAdded) {
		searchInput.addEventListener("input", e => filterWizardTeams(e.target.value));
		searchInput.dataset.listenerAdded = "true";
	}
};

let openTempPlayerDrawer = () => {
	let overlay = document.getElementById("drawer-temp-player-overlay");
	let drawer = document.getElementById("drawer-temp-player");
	if (overlay && drawer) {
		overlay.style.display = "block";
		drawer.style.bottom = "0";
	} else {
		openQuickAddPlayerModal();
	}
};

window.selectQuickPlayerRole = (role) => {
	let targetRole = role || "All Rounder";
	let roleEl = document.getElementById("quick-player-role");
	if (roleEl) roleEl.value = targetRole;
	document.querySelectorAll('#quick-player-role-pills .quick-role-pill').forEach(btn => {
		let isMatch = (btn.getAttribute('data-role') || '').toLowerCase() === targetRole.toLowerCase();
		btn.style.borderColor = isMatch ? '#146B4A' : '#E2E8F0';
		btn.style.background = isMatch ? '#EAF3EE' : '#FFFFFF';
		btn.style.color = isMatch ? '#146B4A' : '#475569';
	});
};

window.openQuickAddPlayerModal = (options = {}) => {
	window._quickAddContext = options.context || null;
	let isLineupMounted = (options.track !== undefined) || !!(document.getElementById("lineup0-squad-container") || document.getElementById("lineup1-squad-container"));
	let isSeriesContext = options.context === 'series';
	let isWizard = !isLineupMounted && !isSeriesContext && (typeof wizState !== 'undefined' && document.getElementById("wiz-squad-list"));
	let teamName = "Team";
	let teamId = options.teamId || "";
	let track = options.track !== undefined ? options.track : (window._lineupActiveTrack || 0);
	let teamTab = options.teamTab || options.teamKey || (typeof wizState !== 'undefined' ? wizState.currentSquadTeamTab : 'A');

	if (isWizard) {
		let tData = teamTab === 'A' ? wizState.matchData.teamA : wizState.matchData.teamB;
		if (tData) {
			teamName = tData.name || (teamTab === 'A' ? 'Team A' : 'Team B');
			teamId = tData.id || "";
		}
	} else {
		let match = null;
		try { match = JSON.parse(localStorage.getItem("match") || "{}"); } catch (e) { }
		if (match && match.teams) {
			teamName = match.teams[track] || `Team ${track + 1}`;
			if (match.teamIds && match.teamIds[track]) teamId = match.teamIds[track];
		}
	}

	if (options.teamName) teamName = options.teamName;

	let subEl = document.getElementById("quick-add-player-team-sub");
	if (subEl) subEl.innerText = `Adding to: ${teamName}`;

	let tIdEl = document.getElementById("quick-player-team-id");
	if (tIdEl) tIdEl.value = teamId;

	let trkEl = document.getElementById("quick-player-track");
	if (trkEl) trkEl.value = track;

	let tabEl = document.getElementById("quick-player-team-tab");
	if (tabEl) tabEl.value = teamTab;

	let nameEl = document.getElementById("quick-player-name");
	if (nameEl) nameEl.value = "";

	let mobEl = document.getElementById("quick-player-mobile");
	if (mobEl) mobEl.value = "";

	let roleEl = document.getElementById("quick-player-role");
	if (roleEl) roleEl.value = "All Rounder";
	if (typeof window.selectQuickPlayerRole === 'function') window.selectQuickPlayerRole("All Rounder");

	let modalEl = document.getElementById("quickAddPlayerModal");
	if (modalEl) {
		let modal = bootstrap.Modal.getInstance(modalEl);
		if (!modal) modal = new bootstrap.Modal(modalEl);
		modal.show();
		setTimeout(() => {
			const backdrops = document.querySelectorAll('.modal-backdrop');
			if (backdrops.length > 1) {
				backdrops[backdrops.length - 1].style.zIndex = '1065';
			}
			let nameInput = document.getElementById("quick-player-name");
			if (nameInput) nameInput.focus();
		}, 100);

		modalEl.addEventListener('hidden.bs.modal', function handler() {
			if (document.getElementById("manualFixtureModal")?.classList.contains('show')) {
				document.body.classList.add('modal-open');
			}
			modalEl.removeEventListener('hidden.bs.modal', handler);
		});
	} else {
		// Fallback to drawer if modal not present
		openTempPlayerDrawer();
	}
};

window.submitQuickAddPlayer = () => {
	let nameInput = document.getElementById("quick-player-name");
	let name = nameInput ? nameInput.value.trim() : "";
	let role = (document.getElementById("quick-player-role")?.value) || "All Rounder";
	let mobile = (document.getElementById("quick-player-mobile")?.value || "").trim();
	let teamId = document.getElementById("quick-player-team-id")?.value || "";
	let track = parseInt(document.getElementById("quick-player-track")?.value || "0");
	let teamTab = document.getElementById("quick-player-team-tab")?.value || "A";

	if (!name) {
		alert("Please enter a player name.");
		return;
	}

	let avatar = (typeof window.getUniquePlayerAvatar === 'function')
		? window.getUniquePlayerAvatar(name, role)
		: 'assets/images/avatars/player-default.webp';

	let newPlayerObj = {
		id: 'p_' + Date.now() + '_' + Math.floor(Math.random() * 1000),
		name: name,
		role: role,
		mobile: mobile,
		profile_image: avatar,
		isTemp: true,
		isCaptain: false,
		isViceCaptain: false,
		isWicketKeeper: role.toLowerCase().includes('keeper')
	};

	let isLineupMounted = !!(document.getElementById("lineup0-squad-container") || document.getElementById("lineup1-squad-container"));
	let isSeriesWizard = (window._quickAddContext === 'series') && typeof window.addSeriesQuickPlayer === 'function';
	let isWizard = !isLineupMounted && !isSeriesWizard && (typeof wizState !== 'undefined' && document.getElementById("wiz-squad-list"));

	// 0. Bilateral Series Wizard Context
	if (isSeriesWizard) {
		window.addSeriesQuickPlayer(newPlayerObj, teamTab);
	}

	// 1. Wizard Context: update matchData squads & playing XI, save draft, re-render immediately
	if (isWizard) {
		let squad = teamTab === 'A' ? wizState.matchData.squadA : wizState.matchData.squadB;
		let playingXi = teamTab === 'A' ? wizState.matchData.playingXiA : wizState.matchData.playingXiB;

		squad.push(newPlayerObj);
		// Auto-select into playing XI if playing XI not yet full
		let maxPlayers = (wizState.matchData && wizState.matchData.playingXiCount) ? parseInt(wizState.matchData.playingXiCount) : 11;
		if (playingXi.length < maxPlayers) {
			playingXi.push(newPlayerObj);
		}

		if (typeof saveWizDraft === 'function') saveWizDraft();
		if (typeof renderSquadLists === 'function') renderSquadLists(squad, playingXi);
	}

	// 2. Tournament Modal Context
	let isTournamentModal = (document.getElementById("mf-squad-list-container") && typeof mfCurrentSquadTeam !== 'undefined');
	if (isTournamentModal) {
		if (mfCurrentSquadTeam === 'A') {
			mfSquadA.push(newPlayerObj);
			if (mfPlayingXiA.length < 11) mfPlayingXiA.push(newPlayerObj);
		} else {
			mfSquadB.push(newPlayerObj);
			if (mfPlayingXiB.length < 11) mfPlayingXiB.push(newPlayerObj);
		}
		if (typeof mfUpdateXiBadges === 'function') mfUpdateXiBadges();
		if (typeof mfRenderSquadList === 'function') mfRenderSquadList();
	}

	// 3. Lineup Context: update localStorage match squads + Playing XI and re-render lineup
	if (!isWizard && !isTournamentModal && !isSeriesWizard) {
		try {
			let match = JSON.parse(localStorage.getItem("match") || "{}");
			if (match && match.teams) {
				match.squads = Array.isArray(match.squads) ? match.squads : [[], []];
				match.squads[track] = Array.isArray(match.squads[track]) ? match.squads[track] : [];
				let lowName = name.trim().toLowerCase();
				if (!match.squads[track].some(p => String(p.name || '').trim().toLowerCase() === lowName)) {
					match.squads[track].push(newPlayerObj);
				}

				if (typeof lineupModernState !== 'undefined' && lineupModernState[track]) {
					let selXi = lineupModernState[track].selectedXi || [];
					let oppTrack = 1 - track;
					let oppXi = (lineupModernState[oppTrack]?.selectedXi?.length > 0)
						? lineupModernState[oppTrack].selectedXi
						: ((match.teamLineUp && Array.isArray(match.teamLineUp[oppTrack])) ? match.teamLineUp[oppTrack] : []);
					let inOpp = oppXi.some(op => String(op.name || '').trim().toLowerCase() === lowName);
					if (!inOpp && selXi.length < 11 && !selXi.some(s => String(s.name || '').trim().toLowerCase() === lowName)) {
						selXi.push({
							id: newPlayerObj.id,
							player_id: null,
							name: newPlayerObj.name,
							role: newPlayerObj.role,
							profile_image: newPlayerObj.profile_image,
							isTemp: true,
							isCaptain: false,
							isViceCaptain: false,
							isWicketKeeper: (newPlayerObj.role || '').toLowerCase().includes('keeper')
						});
						lineupModernState[track].selectedXi = selXi;
					}
				}
				localStorage.setItem("match", JSON.stringify(match));

				if (typeof renderModernLineupUI === 'function') {
					renderModernLineupUI(track);
				}
			}
		} catch (e) {
			console.warn("Could not sync to match lineup", e);
		}
	}

	// 3. Background DB persistence if real teamId exists
	const wizardTeam = isWizard ? wizState.matchData[teamTab === 'A' ? 'teamA' : 'teamB'] : null;
	if (teamId && parseInt(teamId) > 0 && (!isWizard || wizardTeam?.canScore)) {
		const tempId = newPlayerObj.id;
		fetch("app/api.php?action=create_guest_player", {
			method: "POST",
			headers: { "Content-Type": "application/json" },
			body: JSON.stringify({ name: name, team_id: parseInt(teamId), role: role, mobile: mobile })
		}).then(r => r.json()).then(res => {
			if (res.status === 'success' && res.player_id) {
				newPlayerObj.id = res.player_id;
				newPlayerObj.player_id = res.player_id;
				newPlayerObj.isTemp = false;
				if (isSeriesWizard && typeof window.syncSeriesQuickPlayerId === 'function') {
					window.syncSeriesQuickPlayerId(tempId, res.player_id, name, teamTab);
				}
				if (isWizard && typeof saveWizDraft === 'function') saveWizDraft();
				let m = null;
				try { m = JSON.parse(localStorage.getItem("match") || "{}"); } catch (e) { }
				if (m) {
					let lowName = name.trim().toLowerCase();
					if (Array.isArray(m.squads) && Array.isArray(m.squads[track])) {
						m.squads[track].forEach(p => {
							if (p && (String(p.id) === String(tempId) || String(p.name || '').trim().toLowerCase() === lowName)) {
								p.id = res.player_id;
								p.player_id = res.player_id;
								p.isTemp = false;
							}
						});
					}
					if (Array.isArray(m.teamLineUp) && Array.isArray(m.teamLineUp[track])) {
						m.teamLineUp[track].forEach(p => {
							if (p && (String(p.id) === String(tempId) || String(p.name || '').trim().toLowerCase() === lowName)) {
								p.id = res.player_id;
								p.player_id = res.player_id;
							}
						});
					}
					if (typeof lineupModernState !== 'undefined' && lineupModernState[track] && Array.isArray(lineupModernState[track].selectedXi)) {
						lineupModernState[track].selectedXi.forEach(p => {
							if (p && (String(p.id) === String(tempId) || String(p.name || '').trim().toLowerCase() === lowName)) {
								p.id = res.player_id;
								p.player_id = res.player_id;
								p.isTemp = false;
							}
						});
					}
					localStorage.setItem("match", JSON.stringify(m));
				}
			}
		}).catch(() => { });
	}

	// 4. Close the modal smoothly
	window._quickAddContext = null;
	let modalEl = document.getElementById("quickAddPlayerModal");
	if (modalEl) {
		let modal = bootstrap.Modal.getInstance(modalEl);
		if (modal) modal.hide();
	}
	if (typeof closeDrawers === 'function') {
		closeDrawers();
	}

	// 5. Reset inputs for the next player addition
	if (nameInput) nameInput.value = "";
	let mobInput = document.getElementById("quick-player-mobile");
	if (mobInput) mobInput.value = "";
};

let openWizardAddPlayer = () => {
	let teamData = wizState.currentSquadTeamTab === 'A' ? wizState.matchData.teamA : wizState.matchData.teamB;
	let teamName = teamData ? teamData.name : (wizState.currentSquadTeamTab === 'A' ? 'Team A' : 'Team B');
	let teamId = teamData ? teamData.id : null;
	window.openQuickAddPlayerModal({ teamName: teamName, teamId: teamId, teamTab: wizState.currentSquadTeamTab });
};
window.openWizardAddPlayer = openWizardAddPlayer;

let confirmTeamSelection = (id, name, img) => {
	const target = wizState.currentTeamSelectionTarget;
	const other = target === 'A' ? 'B' : 'A';
	const selectedTeam = allWizardTeams.find(team => Number(team.id) === Number(id));
	if (!selectedTeam || Number(wizState.matchData['team' + other]?.id) === Number(id)) return;
	if (Number(wizState.matchData['team' + target]?.id) !== Number(id)) {
		wizState.matchData['squad' + target] = [];
		wizState.matchData['playingXi' + target] = [];
		wizState.matchData.matchUuid = '';
	}
	name = window.toTitleCase(name);
	let teamObj = { id, name, img, canScore: Number(selectedTeam.can_score) === 1 };

	if (wizState.currentTeamSelectionTarget === 'A') {
		wizState.matchData.teamA = teamObj;
		let card = document.getElementById("wiz-team-a-card");
		card.classList.add("has-team");
		card.innerHTML = `<img src="${img}" class="team-logo-large shadow-sm">
						  <div class="fw-bold text-dark fs-5">${name}</div>
						  <button class="btn btn-sm btn-outline-danger mt-2 rounded-pill px-3">Change</button>`;
	} else {
		wizState.matchData.teamB = teamObj;
		let card = document.getElementById("wiz-team-b-card");
		card.classList.add("has-team");
		card.innerHTML = `<img src="${img}" class="team-logo-large shadow-sm">
						  <div class="fw-bold text-dark fs-5">${name}</div>
						  <button class="btn btn-sm btn-outline-danger mt-2 rounded-pill px-3">Change</button>`;
	}

	saveWizDraft();
	closeDrawers();
};

// Players Logic
let wizSquadSearchQuery = "";

window.filterWizardSquad = (query) => {
	wizSquadSearchQuery = String(query || '').toLowerCase().trim();
	if (typeof wizState === 'undefined') return;
	let currentTab = wizState.currentSquadTeamTab || 'A';
	let squad = currentTab === 'A' ? wizState.matchData.squadA : wizState.matchData.squadB;
	let playingXi = currentTab === 'A' ? wizState.matchData.playingXiA : wizState.matchData.playingXiB;
	if (typeof renderSquadLists === 'function') renderSquadLists(squad, playingXi);
};

let loadWizardPlayers = (teamKey) => {
	wizState.currentSquadTeamTab = teamKey;
	wizSquadSearchQuery = "";
	let searchInput = document.getElementById("wiz-squad-search");
	if (searchInput) searchInput.value = "";
	let squad = teamKey === 'A' ? wizState.matchData.squadA : wizState.matchData.squadB;
	let playingXi = teamKey === 'A' ? wizState.matchData.playingXiA : wizState.matchData.playingXiB;
	let teamData = teamKey === 'A' ? wizState.matchData.teamA : wizState.matchData.teamB;

	let listContainer = document.getElementById("wiz-squad-list");

	if (squad.length === 0 && playingXi.length === 0) {
		if (teamData && teamData.id) {
			listContainer.innerHTML = `<div class="text-center py-4"><div class="spinner-border spinner-border-sm text-danger" role="status"></div> Loading players...</div>`;
			fetch(`app/api.php?action=get_team_details&team_id=${teamData.id}`)
				.then(res => res.json())
				.then(res => {
					if (res.status === 'success' && res.members && res.members.length > 0) {
						let newSquad = res.members.map(m => ({
							id: m.id,
							name: m.name,
							role: m.cricket_role || 'All Rounder',
							profile_image: m.profile_image || '',
							isTemp: false,
							isCaptain: m.is_captain == 1,
							isViceCaptain: false,
							isWicketKeeper: false
						}));
						if (teamKey === 'A') wizState.matchData.squadA = newSquad;
						else wizState.matchData.squadB = newSquad;
						renderSquadLists(newSquad, playingXi);
					} else {
						renderSquadLists(squad, playingXi);
					}
				})
				.catch(err => {
					console.error("Failed to fetch players:", err);
					renderSquadLists(squad, playingXi);
				});
			return; // wait for fetch
		} else {
			renderSquadLists(squad, playingXi);
		}
	} else {
		renderSquadLists(squad, playingXi);
	}
};

let resolveWizardPlayerAvatar = (p, fallbackSrc = 'assets/images/avatars/player-default.webp') => {
	const cleanSrc = (src) => (typeof window.cricResolvePlayerAvatar === 'function')
		? window.cricResolvePlayerAvatar(src, fallbackSrc)
		: ((src && !/avatar_(?:bowler|batsman\.(?:jpg|png)|allrounder|keeper|spinner|striker)|default_player\.png/i.test(src)) ? src : fallbackSrc);
	if (!p) return fallbackSrc;
	if (p.profile_image && String(p.profile_image).trim() !== '') return cleanSrc(p.profile_image);

	let pName = String(p.name || '').trim().toLowerCase();
	if (pName) {
		try {
			let loggedInUser = JSON.parse(localStorage.getItem("user") || "{}");
			if (loggedInUser && loggedInUser.name && loggedInUser.name.trim().toLowerCase() === pName && loggedInUser.profile_image && loggedInUser.profile_image.trim() !== '') {
				return cleanSrc(loggedInUser.profile_image);
			}
		} catch (e) { }
		try {
			let cachedProfiles = JSON.parse(localStorage.getItem("_playerProfiles") || "{}");
			let prof = cachedProfiles[p.name] || Object.values(cachedProfiles).find((v, idx) => Object.keys(cachedProfiles)[idx].trim().toLowerCase() === pName);
			if (prof && prof.profile_image && prof.profile_image.trim() !== '') {
				return cleanSrc(prof.profile_image);
			}
		} catch (e) { }
	}
	return fallbackSrc;
};

let renderSquadLists = (squad, playingXi) => {
	let squadHTML = "";
	const DEFAULT_AVATAR = 'assets/images/avatars/player-default.webp';
	let fullSquad = Array.isArray(squad) ? squad : [];
	let currentXi = Array.isArray(playingXi) ? playingXi : [];
	let filteredSquad = wizSquadSearchQuery
		? fullSquad.filter(p =>
			String(p.name || '').toLowerCase().includes(wizSquadSearchQuery) ||
			String(p.mobile || '').toLowerCase().includes(wizSquadSearchQuery)
		)
		: fullSquad;

	filteredSquad.forEach(p => {
		let isSelected = currentXi.some(xi => String(xi.id) === String(p.id));
		let itemClass = isSelected ? "player-list-item rounded-3 mb-2 shadow-sm border selected-player-card" : "player-list-item rounded-3 mb-2 shadow-sm border";
		let btnClass = isSelected ? "btn-success" : "btn-cric-green";
		let iconClass = isSelected ? "fas fa-check" : "fas fa-plus";

		// Profile picture: use uploaded/stored profile_image, fallback to default
		let avatarSrc = resolveWizardPlayerAvatar(p);

		// Find role if selected
		let xiPlayer = currentXi.find(xi => String(xi.id) === String(p.id));
		let roleBadges = "";
		let isCap = !!(xiPlayer && xiPlayer.isCaptain);
		let isVc = !!(xiPlayer && xiPlayer.isViceCaptain);
		let isWk = !!(xiPlayer && xiPlayer.isWicketKeeper);
		if (xiPlayer) {
			if (isCap) roleBadges += ' <span class="badge-role-circle badge-c" title="Captain">C</span>';
			if (isVc) roleBadges += ' <span class="badge-role-circle badge-vc" title="Vice Captain">VC</span>';
			if (isWk) roleBadges += ' <span class="badge-role-circle badge-wk" title="Wicket Keeper">WK</span>';
		}

		squadHTML += `
		<div class="${itemClass}" style="display:flex;align-items:center;gap:8px;padding:8px 10px;">
			<img src="${avatarSrc}" class="rounded-circle" width="38" height="38" style="object-fit:cover;flex-shrink:0;" onerror="this.src='${DEFAULT_AVATAR}'">
			<div class="flex-grow-1" style="min-width:0;">
				<div class="fw-bold text-dark d-flex align-items-center flex-wrap" style="font-size:13.5px;line-height:1.2;">
					<span class="text-truncate" style="max-width:130px;">${p.name}</span>${roleBadges}${p.isTemp ? ' <span class="temp-badge ms-1">TEMP</span>' : ''}
				</div>
				<div class="text-muted text-truncate" style="font-size: 11px;">${p.role || 'All Rounder'}</div>
			</div>
			<div style="display:inline-flex;align-items:center;gap:4px;flex-shrink:0;">
				<button type="button" class="role-toggle-btn ${isCap ? 'active-c' : ''}" onclick="togglePlayerRole('${p.id}', 'C', event)" title="Captain">C</button>
				<button type="button" class="role-toggle-btn ${isVc ? 'active-vc' : ''}" onclick="togglePlayerRole('${p.id}', 'VC', event)" title="Vice Captain">VC</button>
				<button type="button" class="role-toggle-btn ${isWk ? 'active-wk' : ''}" onclick="togglePlayerRole('${p.id}', 'WK', event)" title="Wicket Keeper">WK</button>
			</div>
			<button class="btn btn-sm ${btnClass} player-action-btn shadow-sm" style="flex-shrink:0;" onclick="togglePlayerSelection('${p.id}')">
				<i class="${iconClass}"></i>
			</button>
		</div>`;
	});

	let emptySquadMsg = wizSquadSearchQuery
		? `<div class="text-center py-4 text-muted small">No players matching your search.</div>`
		: `<div class="text-center py-4 text-muted small">No players in squad. Add some above!</div>`;
	document.getElementById("wiz-squad-list").innerHTML = squadHTML || emptySquadMsg;

	let xiHTML = "";
	playingXi.forEach((p, index) => {
		let roleBadges = "";
		if (p.isCaptain) roleBadges += ' <span class="badge-role-circle badge-c" title="Captain">C</span>';
		if (p.isViceCaptain) roleBadges += ' <span class="badge-role-circle badge-vc" title="Vice Captain">VC</span>';
		if (p.isWicketKeeper) roleBadges += ' <span class="badge-role-circle badge-wk" title="Wicket Keeper">WK</span>';
		let avatarSrc = resolveWizardPlayerAvatar(p);

		xiHTML += `
		<div class="player-list-item rounded-3 mb-2 shadow-sm border" draggable="true" ondragstart="dragStart(event, ${index})" ondragover="dragOver(event)" ondrop="drop(event, ${index})" style="display:flex;align-items:center;gap:8px;padding:8px 10px;">
			<div class="player-drag-handle" style="flex-shrink:0;"><i class="fas fa-grip-vertical"></i></div>
			<div class="fw-bold text-muted" style="width:18px;flex-shrink:0;text-align:center;font-size:12px;">${index + 1}</div>
			<img src="${avatarSrc}" class="rounded-circle" width="36" height="36" style="object-fit:cover;flex-shrink:0;" onerror="this.src='${DEFAULT_AVATAR}'">
			<div class="flex-grow-1" style="min-width:0;">
				<div class="fw-bold text-dark text-truncate" style="font-size:13.5px;line-height:1.2;">${p.name}</div>
				<div class="text-muted text-truncate" style="font-size:10.5px;line-height:1.2;">${p.role || 'Player'}</div>
			</div>
			<div style="display:inline-flex;align-items:center;gap:5px;flex-shrink:0;">
				<button type="button" class="role-toggle-btn ${p.isCaptain ? 'active-c' : ''}" onclick="togglePlayerRole('${p.id}', 'C', event)" title="Captain">C</button>
				<button type="button" class="role-toggle-btn ${p.isViceCaptain ? 'active-vc' : ''}" onclick="togglePlayerRole('${p.id}', 'VC', event)" title="Vice Captain">VC</button>
				<button type="button" class="role-toggle-btn ${p.isWicketKeeper ? 'active-wk' : ''}" onclick="togglePlayerRole('${p.id}', 'WK', event)" title="Wicket Keeper">WK</button>
			</div>
			<button type="button" class="btn btn-sm btn-outline-danger rounded-circle player-action-btn" style="flex-shrink:0;width:28px;height:28px;padding:0;display:inline-flex;align-items:center;justify-content:center;" onclick="togglePlayerSelection('${p.id}', event)" title="Remove from Playing XI">
				<i class="fas fa-minus" style="font-size:10px;margin:0 !important;"></i>
			</button>
		</div>`;
	});

	if (xiHTML) {
		document.getElementById("wiz-playing-xi-list").innerHTML = xiHTML;
	} else {
		document.getElementById("wiz-playing-xi-list").innerHTML = `
			<div class="text-center py-5 text-muted small" id="xi-empty-state">
				<i class="fas fa-users mb-2 fs-2 text-success opacity-50"></i><br>
				No players in Playing XI yet.<br>Go to Registered tab to add players.
			</div>`;
	}

	document.getElementById("xi-count-badge").innerText = currentXi.length;

	// Sync total player count summary, Playing XI progress bar & Select All / Unselect All toggle
	let sumEl = document.getElementById("wiz-squad-selected-summary");
	let subEl = document.getElementById("wiz-squad-sub-summary");
	let allBtn = document.getElementById("wiz-select-all-btn");
	let progBar = document.getElementById("wiz-xi-progress-bar");
	let statusBadge = document.getElementById("wiz-xi-status-badge");
	let totalSquad = fullSquad.length;
	let xiCount = currentXi.length;
	let maxCap = Math.min(11, totalSquad);
	let pct = Math.min(100, Math.round((xiCount / 11) * 100));
	let capPlayer = currentXi.find(p => p && p.isCaptain);
	let hasCap = !!capPlayer;
	let isReady = xiCount >= 2 && hasCap;
	let isFull = xiCount >= 11;

	if (progBar) {
		progBar.style.width = pct + "%";
		progBar.style.background = isReady ? "#146B4A" : "#F28C28";
	}
	if (statusBadge) {
		statusBadge.textContent = `${xiCount} / 11`;
		if (isReady) {
			statusBadge.style.background = "#EAF3EE";
			statusBadge.style.color = "#146B4A";
		} else {
			statusBadge.style.background = "#FFF7ED";
			statusBadge.style.color = "#C2410C";
		}
	}
	if (sumEl) {
		sumEl.textContent = `${xiCount} / ${totalSquad} Players Selected`;
	}
	if (subEl) {
		if (xiCount < 2) {
			subEl.textContent = `Need ${2 - xiCount} more · Captain (C) required`;
			subEl.style.color = "#C2410C";
		} else if (!hasCap) {
			subEl.textContent = `Tap (C) on any player to select Captain`;
			subEl.style.color = "#C2410C";
		} else if (isFull) {
			subEl.textContent = `Playing XI Complete · C: ${capPlayer.name}`;
			subEl.style.color = "#146B4A";
		} else {
			subEl.textContent = `Ready · C: ${capPlayer.name} · Max 11`;
			subEl.style.color = "#146B4A";
		}
	}
	if (allBtn) {
		let allPicked = (totalSquad > 0 && xiCount >= maxCap);
		allBtn.textContent = allPicked ? "Unselect All" : "Select All";
		allBtn.style.background = allPicked ? "#FFF1F2" : "#F8FAFC";
		allBtn.style.color = allPicked ? "#9F1239" : "#0F172A";
		allBtn.style.borderColor = allPicked ? "#FDA4AF" : "#CBD5E1";
	}
};

window.toggleSelectAllSquadPlayers = () => {
	let currentTab = wizState.currentSquadTeamTab;
	let oppTab = currentTab === 'A' ? 'B' : 'A';
	let squad = currentTab === 'A' ? wizState.matchData.squadA : wizState.matchData.squadB;
	let playingXi = currentTab === 'A' ? wizState.matchData.playingXiA : wizState.matchData.playingXiB;
	let oppPlayingXi = oppTab === 'A' ? wizState.matchData.playingXiA : wizState.matchData.playingXiB;
	if (!Array.isArray(squad) || squad.length === 0) return;

	let maxCap = Math.min(11, squad.length);
	if (playingXi.length >= maxCap) {
		playingXi.length = 0;
	} else {
		let skippedOpp = 0;
		let hasCapAlready = playingXi.some(x => x && x.isCaptain);
		for (let p of squad) {
			if (playingXi.length >= 11) break;
			let pid = String(p.id);
			if (playingXi.some(x => String(x.id) === pid)) continue;
			let inOpp = oppPlayingXi.some(op =>
				String(op.id) === pid || (p.name && op.name && p.name.trim().toLowerCase() === op.name.trim().toLowerCase())
			);
			if (inOpp) { skippedOpp++; continue; }
			let assignCap = !hasCapAlready && !!p.isCaptain;
			if (assignCap) hasCapAlready = true;
			playingXi.push(Object.assign({}, p, { isCaptain: assignCap, isViceCaptain: false, isWicketKeeper: (p.role || '').toLowerCase().includes('keeper') }));
		}
		if (skippedOpp > 0) {
			let oldT = document.getElementById("xi-limit-toast");
			if (oldT) oldT.remove();
			let t = document.createElement("div");
			t.id = "xi-limit-toast";
			t.style.cssText = "position:fixed;bottom:80px;left:50%;transform:translateX(-50%);background:#B45309;color:#fff;padding:10px 20px;border-radius:50px;font-weight:700;font-size:12.5px;z-index:9999;box-shadow:0 6px 20px rgba(0,0,0,0.2);white-space:nowrap;";
			t.textContent = `${skippedOpp} player(s) skipped (already in opponent XI)`;
			document.body.appendChild(t);
			setTimeout(() => { if (t.parentNode) t.remove(); }, 2800);
		}
	}
	if (typeof saveWizDraft === 'function') saveWizDraft();
	renderSquadLists(squad, playingXi);
};

let togglePlayerSelection = (playerId, event) => {
	if (event) event.stopPropagation();
	// Normalize to string so numeric DB IDs ('42') and temp IDs ('temp_123') both match
	playerId = String(playerId);
	let currentTab = wizState.currentSquadTeamTab;
	let oppTab = currentTab === 'A' ? 'B' : 'A';

	let squad = currentTab === 'A' ? wizState.matchData.squadA : wizState.matchData.squadB;
	let playingXi = currentTab === 'A' ? wizState.matchData.playingXiA : wizState.matchData.playingXiB;
	let oppPlayingXi = oppTab === 'A' ? wizState.matchData.playingXiA : wizState.matchData.playingXiB;
	let oppTeamName = oppTab === 'A' ? (wizState.matchData.teamA?.name || 'Team A') : (wizState.matchData.teamB?.name || 'Team B');

	let xiIdx = playingXi.findIndex(p => String(p.id) === playerId);
	if (xiIdx > -1) {
		// Already in Playing XI — remove it
		playingXi.splice(xiIdx, 1);
	} else {
		let p = squad.find(p => String(p.id) === playerId);
		if (!p) return;

		// ── RULE 1: Player cannot play for both teams in the same match ──
		let isAlreadyInOpponentXi = oppPlayingXi.some(oppP => {
			if (String(oppP.id) === playerId) return true;
			if (p.name && oppP.name && p.name.trim().toLowerCase() === oppP.name.trim().toLowerCase()) return true;
			return false;
		});

		if (isAlreadyInOpponentXi) {
			let existingToast = document.getElementById("xi-limit-toast");
			if (existingToast) existingToast.remove();
			let toast = document.createElement("div");
			toast.id = "xi-limit-toast";
			toast.style.cssText = "position:fixed;bottom:80px;left:50%;transform:translateX(-50%);background:#dc2626;color:#fff;padding:12px 24px;border-radius:50px;font-weight:700;font-size:13px;z-index:9999;box-shadow:0 6px 25px rgba(220,38,38,0.4);white-space:nowrap;display:flex;align-items:center;gap:8px;";
			toast.innerHTML = `<i class="fas fa-triangle-exclamation"></i><span>${p.name} is already in ${oppTeamName}'s Playing XI!</span>`;
			document.body.appendChild(toast);
			setTimeout(() => { if (toast.parentNode) toast.remove(); }, 3500);
			return;
		}

		// Not in Playing XI — add it (if XI < 11 players; warn if trying to add 12th)
		if (playingXi.length >= 11) {
			// Show a brief shake / warning instead of alert so UX isn't blocked
			let badge = document.getElementById("xi-count-badge");
			if (badge) {
				badge.style.animation = "none";
				badge.offsetWidth; // reflow
				badge.style.animation = "xi-shake 0.4s ease";
			}
			// Show toast
			let existing = document.getElementById("xi-limit-toast");
			if (existing) existing.remove();
			let toast = document.createElement("div");
			toast.id = "xi-limit-toast";
			toast.style.cssText = "position:fixed;bottom:80px;left:50%;transform:translateX(-50%);background:#e51d38;color:#fff;padding:10px 20px;border-radius:50px;font-weight:700;font-size:13px;z-index:9999;box-shadow:0 4px 20px rgba(0,0,0,0.2);white-space:nowrap;";
			toast.innerHTML = '<i class="fas fa-ban me-2"></i>Playing XI is full (11 players max)';
			document.body.appendChild(toast);
			setTimeout(() => { if (toast.parentNode) toast.remove(); }, 2200);
			return;
		}

		p.isCaptain = p.isCaptain || false;
		p.isViceCaptain = p.isViceCaptain || false;
		p.isWicketKeeper = p.isWicketKeeper || false;
		playingXi.push(p);
	}
	saveWizDraft();
	renderSquadLists(squad, playingXi);
};


let togglePlayerRole = (playerId, roleType, event) => {
	if (event) event.stopPropagation();
	// Normalize to string to handle numeric DB IDs passed as strings from onclick
	playerId = String(playerId);
	let currentTab = wizState.currentSquadTeamTab;
	let oppTab = currentTab === 'A' ? 'B' : 'A';
	let playingXi = currentTab === 'A' ? wizState.matchData.playingXiA : wizState.matchData.playingXiB;
	let oppPlayingXi = oppTab === 'A' ? wizState.matchData.playingXiA : wizState.matchData.playingXiB;
	let oppTeamName = oppTab === 'A' ? (wizState.matchData.teamA?.name || 'Team A') : (wizState.matchData.teamB?.name || 'Team B');
	let squad = currentTab === 'A' ? wizState.matchData.squadA : wizState.matchData.squadB;

	if (!playingXi.some(p => String(p.id) === playerId)) {
		let p = squad.find(item => String(item.id) === playerId);
		if (!p) return;
		let isOpp = oppPlayingXi.some(oppP => String(oppP.id) === playerId || (p.name && oppP.name && p.name.trim().toLowerCase() === oppP.name.trim().toLowerCase()));
		if (isOpp) {
			let old = document.getElementById("xi-limit-toast");
			if (old) old.remove();
			let toast = document.createElement("div");
			toast.id = "xi-limit-toast";
			toast.style.cssText = "position:fixed;bottom:80px;left:50%;transform:translateX(-50%);background:#dc2626;color:#fff;padding:12px 24px;border-radius:50px;font-weight:700;font-size:13px;z-index:9999;box-shadow:0 6px 25px rgba(220,38,38,0.4);white-space:nowrap;";
			toast.innerHTML = `<i class="fas fa-triangle-exclamation me-2"></i><span>${p.name} is already in ${oppTeamName}'s Playing XI!</span>`;
			document.body.appendChild(toast);
			setTimeout(() => { if (toast.parentNode) toast.remove(); }, 3000);
			return;
		}
		if (playingXi.length >= 11) {
			let old = document.getElementById("xi-limit-toast");
			if (old) old.remove();
			let toast = document.createElement("div");
			toast.id = "xi-limit-toast";
			toast.style.cssText = "position:fixed;bottom:80px;left:50%;transform:translateX(-50%);background:#e51d38;color:#fff;padding:10px 20px;border-radius:50px;font-weight:700;font-size:13px;z-index:9999;box-shadow:0 4px 20px rgba(0,0,0,0.2);white-space:nowrap;";
			toast.innerHTML = '<i class="fas fa-ban me-2"></i>Playing XI is full (11 players max)';
			document.body.appendChild(toast);
			setTimeout(() => { if (toast.parentNode) toast.remove(); }, 2200);
			return;
		}
		p.isCaptain = false;
		p.isViceCaptain = false;
		p.isWicketKeeper = !!(p.isWicketKeeper || String(p.role || '').toLowerCase().includes('keeper'));
		playingXi.push(p);
	}

	playingXi.forEach(p => {
		if (roleType === 'C') {
			if (String(p.id) === playerId) {
				p.isCaptain = !p.isCaptain;
				if (p.isCaptain) p.isViceCaptain = false;
			} else {
				p.isCaptain = false;
			}
		} else if (roleType === 'VC') {
			if (String(p.id) === playerId) {
				p.isViceCaptain = !p.isViceCaptain;
				if (p.isViceCaptain) p.isCaptain = false;
			} else {
				p.isViceCaptain = false;
			}
		} else if (roleType === 'WK') {
			if (String(p.id) === playerId) {
				p.isWicketKeeper = !p.isWicketKeeper;
			} else {
				p.isWicketKeeper = false;
			}
		}
	});

	saveWizDraft();
	renderSquadLists(squad, playingXi);
};

let moveToPlayingXi = (playerId) => {
	togglePlayerSelection(playerId);
};

let moveToSquad = (playerId) => {
	togglePlayerSelection(playerId);
};

// Basic Drag & Drop for reordering XI (HTML5 API)
let draggedIdx = null;
let dragStart = (e, idx) => {
	draggedIdx = idx;
	e.dataTransfer.effectAllowed = 'move';
	e.currentTarget.style.opacity = '0.5';
};
let dragOver = (e) => {
	e.preventDefault();
	e.dataTransfer.dropEffect = 'move';
};
let drop = (e, targetIdx) => {
	e.preventDefault();
	document.querySelectorAll('.player-list-item').forEach(el => el.style.opacity = '1');
	if (draggedIdx === null || draggedIdx === targetIdx) return;

	let playingXi = wizState.currentSquadTeamTab === 'A' ? wizState.matchData.playingXiA : wizState.matchData.playingXiB;
	let item = playingXi.splice(draggedIdx, 1)[0];
	playingXi.splice(targetIdx, 0, item);

	let squad = wizState.currentSquadTeamTab === 'A' ? wizState.matchData.squadA : wizState.matchData.squadB;
	renderSquadLists(squad, playingXi);
	draggedIdx = null;
};
document.addEventListener('dragend', (e) => {
	document.querySelectorAll('.player-list-item').forEach(el => el.style.opacity = '1');
});

let addTempPlayer = () => {
	let name = document.getElementById("temp-player-name").value;
	let role = document.getElementById("temp-player-role").value;
	if (!name) { alert("Name is required"); return; }

	let squad = wizState.currentSquadTeamTab === 'A' ? wizState.matchData.squadA : wizState.matchData.squadB;
	let playingXi = wizState.currentSquadTeamTab === 'A' ? wizState.matchData.playingXiA : wizState.matchData.playingXiB;

	let newPlayer = {
		id: 'temp_' + Date.now(),
		name: name,
		role: role,
		isTemp: true,
		isCaptain: false,
		isViceCaptain: false,
		isWicketKeeper: false
	};
	squad.push(newPlayer);
	playingXi.push(newPlayer); // Auto-add to Playing XI directly!

	saveWizDraft();
	closeDrawers();
	document.getElementById("temp-player-name").value = "";

	renderSquadLists(squad, playingXi);
};


// Rules Updates
let updatePowerplay = (delta) => {
	wizState.matchData.powerplay = Math.max(0, wizState.matchData.powerplay + delta);
	document.getElementById("wiz-powerplay-val").innerText = wizState.matchData.powerplay;
	saveWizDraft();
};
let updateMaxOvers = (delta) => {
	wizState.matchData.maxOversPerBowler = Math.max(1, wizState.matchData.maxOversPerBowler + delta);
	document.getElementById("wiz-max-overs-val").innerText = wizState.matchData.maxOversPerBowler;
	saveWizDraft();
};

// Toss Animation - Original 3D Coin Toss Animation
let flipCoin = () => {
	let coin = document.getElementById("toss-coin");
	let btn = document.getElementById("btn-flip-coin");
	if (!coin) return;

	coin.classList.remove("spin-heads", "spin-tails");
	if (btn) {
		btn.disabled = true;
		btn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i> Flipping...';
	}

	// Force reflow
	void coin.offsetWidth;

	let isHeads = Math.random() > 0.5;

	if (isHeads) {
		coin.classList.add("spin-heads");
	} else {
		coin.classList.add("spin-tails");
	}

	setTimeout(() => {
		if (btn) {
			btn.innerHTML = '<i class="fas fa-coins me-2"></i> Toss Completed';
			btn.disabled = false;
		}
		// Select winner card based on toss result
		let winnerKey = isHeads ? 'A' : 'B';
		selectTossWinnerCard(winnerKey);
	}, 2600);
};
window.flipCoin = flipCoin;

// Match Command Center helpers
let _ccToastTimer = null;
function showCommandCenterToast(msg) {
	let el = document.getElementById("cc-toast");
	if (!el) return;
	el.textContent = msg;
	el.classList.add("show");
	clearTimeout(_ccToastTimer);
	_ccToastTimer = setTimeout(() => el.classList.remove("show"), 2400);
}

function escapeWizHtml(value) {
	return String(value ?? "").replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
}

function isUmpireInPlayingXi(umpireId) {
	if (!umpireId) return false;
	let idStr = String(umpireId);
	let xiA = wizState.matchData?.playingXiA || [];
	let xiB = wizState.matchData?.playingXiB || [];
	return xiA.some(p => String(p.id) === idStr) || xiB.some(p => String(p.id) === idStr);
}

let _wizUmpiresCache = [];
let _wizUmpireSearchTimer = null;
let _wizUmpireAbort = null;

function renderWizardUmpireCard() {
	let wrap = document.getElementById("wiz-umpire-picker");
	if (!wrap) return;
	let uid = wizState.matchData?.umpireUserId || "";
	let info = wizState.matchData?.umpireInfo || null;
	if (uid && info && String(info.id) === String(uid)) {
		let conflict = isUmpireInPlayingXi(uid);
		let safeName = escapeWizHtml(info.name || "Assigned Umpire");
		let safeLoc = escapeWizHtml(info.service_location || "Registered Umpire");
		let avatarHtml = info.profile_image
			? `<img src="${escapeWizHtml(info.profile_image)}" class="cc-umpire-avatar" alt="${safeName}" onerror="this.onerror=null;this.src='assets/images/avatars/player-default.webp';">`
			: `<span class="cc-umpire-avatar"><i class="fas fa-user-tie" style="margin:0 !important;"></i></span>`;
		wrap.innerHTML = `
			<div class="cc-umpire-card" style="${conflict ? 'border-color:#F59E0B;background:#FFFBEB;' : 'border-color:rgba(20,107,74,0.35);'}" onclick="openUmpireSelectDrawer()">
				${avatarHtml}
				<div style="flex:1;min-width:0;">
					<div class="fw-bold text-truncate" style="font-size:13.5px;color:#0F172A;">${safeName}</div>
					<div class="text-truncate" style="font-size:11.5px;color:${conflict ? '#B45309' : '#64748B'};font-weight:${conflict ? '700' : '500'};">
						${conflict ? '⚠ In Playing XI — change or remove' : safeLoc}
					</div>
				</div>
				<div class="d-inline-flex align-items-center flex-shrink-0" style="gap:6px;">
					<span class="badge rounded-pill" style="background:${conflict ? '#FEF3C7' : 'var(--setup-green-soft,#E8F5EE)'};color:${conflict ? '#92400E' : 'var(--setup-green,#146B4A)'};font-size:10.5px;font-weight:700;padding:5px 10px;">Change</span>
					<button type="button" class="btn btn-sm p-0 d-inline-flex align-items-center justify-content-center rounded-circle"
						aria-label="Remove umpire" title="Remove umpire"
						style="width:28px;height:28px;background:#F1F5F9;color:#475569;border:1px solid #CBD5E1;"
						onclick="event.stopPropagation();clearWizardUmpire();">
						<i class="fas fa-times" style="font-size:11px;margin:0 !important;"></i>
					</button>
				</div>
			</div>`;
		return;
	}
	wrap.innerHTML = `
		<div class="cc-umpire-card" onclick="openUmpireSelectDrawer()">
			<span class="cc-umpire-avatar"><i class="fas fa-user-tie" style="margin:0 !important;"></i></span>
			<div style="flex:1;min-width:0;">
				<div class="fw-bold" style="font-size:13.5px;color:#0F172A;">Select Match Umpire</div>
				<div style="font-size:11.5px;color:#64748B;">Tap to pick from registered umpires</div>
			</div>
			<span class="badge rounded-pill flex-shrink-0" style="background:var(--setup-green-soft,#E8F5EE);color:var(--setup-green,#146B4A);font-size:11px;font-weight:700;padding:6px 12px;">
				<i class="fas fa-plus me-1" style="margin-right:4px !important;"></i>Select
			</span>
		</div>`;
}
window.renderWizardUmpireCard = renderWizardUmpireCard;

function renderWizardUmpireRows(list) {
	let container = document.getElementById("wiz-umpire-list");
	let statusEl = document.getElementById("wiz-umpire-status");
	if (!container) return;
	const DEFAULT_AVATAR = 'assets/images/avatars/player-default.webp';
	if (!Array.isArray(list) || list.length === 0) {
		if (statusEl) statusEl.textContent = "";
		container.innerHTML = `
			<div class="text-center py-4 px-3" style="border:1.5px dashed #CBD5E1;border-radius:14px;color:#64748B;font-size:13px;">
				<i class="fas fa-user-tie mb-2" style="font-size:24px;opacity:0.5;"></i><br>
				No registered umpires found.
			</div>`;
		return;
	}
	if (statusEl) statusEl.textContent = `${list.length} registered umpire${list.length === 1 ? '' : 's'} available`;
	let currentId = String(wizState.matchData?.umpireUserId || "");
	let html = "";
	list.forEach(u => {
		let isSelected = currentId && currentId === String(u.id);
		let inXi = isUmpireInPlayingXi(u.id);
		let avatarSrc = (u.profile_image && String(u.profile_image).trim() !== "") ? u.profile_image : DEFAULT_AVATAR;
		let metaParts = [];
		if (u.service_location) metaParts.push(u.service_location);
		if (u.fees_per_match) metaParts.push(`₹${Number(u.fees_per_match).toFixed(0)}/match`);
		if (u.completed_match_count > 0) metaParts.push(`${u.completed_match_count} matches`);
		let meta = metaParts.join(' · ') || 'Registered Umpire';
		let safeName = escapeWizHtml(u.name || "Umpire");
		let safeMeta = escapeWizHtml(meta);
		html += `
		<div class="player-list-item rounded-3 mb-2 shadow-sm border ${isSelected ? 'selected-player-card' : ''}"
			style="cursor:${inXi ? 'not-allowed' : 'pointer'};opacity:${inXi ? '0.68' : '1'};"
			onclick="selectWizardUmpire(${Number(u.id)})">
			<img src="${escapeWizHtml(avatarSrc)}" class="rounded-circle me-3" width="42" height="42" style="object-fit:cover;flex-shrink:0;" onerror="this.onerror=null;this.src='${DEFAULT_AVATAR}'">
			<div class="flex-grow-1" style="min-width:0;">
				<div class="fw-bold text-dark d-flex align-items-center flex-wrap" style="gap:6px;font-size:13.5px;">
					<span>${safeName}</span>
					${inXi ? '<span class="badge rounded-pill" style="background:#FEF3C7;color:#92400E;font-size:9.5px;font-weight:700;">In Playing XI</span>' : ''}
					${isSelected ? '<span class="badge rounded-pill" style="background:#DCFCE7;color:#166534;font-size:9.5px;font-weight:700;">Assigned</span>' : ''}
				</div>
				<div class="text-muted text-truncate" style="font-size:11.5px;">${safeMeta}</div>
			</div>
			<button type="button" class="btn btn-sm ${isSelected ? 'btn-success' : 'btn-cric-green'} player-action-btn shadow-sm flex-shrink-0"
				${inXi ? 'disabled' : ''}
				onclick="event.stopPropagation();selectWizardUmpire(${Number(u.id)});">
				<i class="fas ${isSelected ? 'fa-check' : 'fa-plus'}" style="margin:0 !important;"></i>
			</button>
		</div>`;
	});
	container.innerHTML = html;
}

async function fetchWizardUmpires(queryText = "") {
	let container = document.getElementById("wiz-umpire-list");
	let statusEl = document.getElementById("wiz-umpire-status");
	if (!container) return;
	if (_wizUmpireAbort) _wizUmpireAbort.abort();
	_wizUmpireAbort = new AbortController();
	if (statusEl) statusEl.textContent = "Loading registered umpires...";
	try {
		const params = new URLSearchParams({ action: "search_cricket_roles", role: "umpire", q: queryText.trim(), browse: "1" });
		const res = await fetch(`app/api.php?${params}`, { signal: _wizUmpireAbort.signal });
		const json = await res.json();
		if (!res.ok || !Array.isArray(json.data)) throw new Error();
		_wizUmpiresCache = json.data;
		renderWizardUmpireRows(_wizUmpiresCache);
	} catch (err) {
		if (err && err.name === "AbortError") return;
		if (statusEl) statusEl.textContent = "Unable to load umpires. Please try again.";
		container.innerHTML = "";
	}
}

window.openUmpireSelectDrawer = () => {
	let overlay = document.getElementById("drawer-umpire-select-overlay");
	let drawer = document.getElementById("drawer-umpire-select");
	let searchInput = document.getElementById("wiz-umpire-search");
	if (!overlay || !drawer) return;
	overlay.style.display = "block";
	drawer.style.bottom = "0";
	if (searchInput) searchInput.value = "";
	fetchWizardUmpires("");
};

window.filterWizardUmpires = () => {
	let q = document.getElementById("wiz-umpire-search")?.value || "";
	clearTimeout(_wizUmpireSearchTimer);
	_wizUmpireSearchTimer = setTimeout(() => fetchWizardUmpires(q), 180);
};

window.selectWizardUmpire = (umpireId) => {
	let u = _wizUmpiresCache.find(item => String(item.id) === String(umpireId));
	if (!u) return;
	if (isUmpireInPlayingXi(u.id)) {
		showCommandCenterToast(`${u.name} is in Playing XI and cannot umpire.`);
		return;
	}
	wizState.matchData.umpireUserId = String(u.id);
	wizState.matchData.umpireInfo = {
		id: String(u.id),
		name: u.name || "",
		service_location: u.service_location || "",
		profile_image: u.profile_image || ""
	};
	saveWizDraft();
	renderWizardUmpireCard();
	closeDrawers();
	showCommandCenterToast(`Umpire assigned: ${u.name}`);
};

window.clearWizardUmpire = () => {
	wizState.matchData.umpireUserId = "";
	wizState.matchData.umpireInfo = null;
	saveWizDraft();
	renderWizardUmpireCard();
};

window.shareMatchFromCommandCenter = async () => {
	let teamA = wizState.matchData?.teamA?.name || "Team A";
	let teamB = wizState.matchData?.teamB?.name || "Team B";
	let overs = wizState.matchData?.overs || 5;
	let venue = wizState.matchData?.venue || "TBD";
	let time = wizState.matchData?.time || "";
	let date = wizState.matchData?.date || "";
	let text = `${teamA} vs ${teamB} (${overs} Overs)\nVenue: ${venue}${date || time ? `\nSchedule: ${[date, time].filter(Boolean).join(" ")}` : ""}`;
	let url = window.location.href;
	try {
		if (navigator.share) {
			await navigator.share({ title: `${teamA} vs ${teamB}`, text, url });
			return;
		}
	} catch (err) {
		if (err && err.name === "AbortError") return;
	}
	let copyStr = `${text}\n${url}`;
	try {
		if (navigator.clipboard && navigator.clipboard.writeText) {
			await navigator.clipboard.writeText(copyStr);
			showCommandCenterToast("Match details copied!");
			return;
		}
	} catch (e) { }
	try {
		let ta = document.createElement("textarea");
		ta.value = copyStr;
		ta.style.position = "fixed";
		ta.style.opacity = "0";
		document.body.appendChild(ta);
		ta.select();
		document.execCommand("copy");
		document.body.removeChild(ta);
		showCommandCenterToast("Match details copied!");
	} catch (e) {
		showCommandCenterToast("Could not copy match link.");
	}
};

window.openMatchPreviewDrawer = () => {
	let overlay = document.getElementById("drawer-match-preview-overlay");
	let drawer = document.getElementById("drawer-match-preview");
	let body = document.getElementById("wiz-match-preview-body");
	if (!overlay || !drawer || !body) return;
	const DEFAULT_AVATAR = 'assets/images/avatars/player-default.webp';
	let md = wizState.matchData || {};
	let teamAName = md.teamA?.name || "Team A";
	let teamBName = md.teamB?.name || "Team B";
	let umpireName = md.umpireInfo?.name || "Not assigned";
	let renderXi = (title, players) => {
		let rows = (players || []).map(p => {
			let badges = "";
			if (p.isCaptain) badges += ' <span class="badge-role-circle badge-c">C</span>';
			if (p.isViceCaptain) badges += ' <span class="badge-role-circle badge-vc">VC</span>';
			if (p.isWicketKeeper) badges += ' <span class="badge-role-circle badge-wk">WK</span>';
			let avatar = resolveWizardPlayerAvatar(p);
			return `
				<div class="d-flex align-items-center py-2 border-bottom" style="gap:10px;">
					<img src="${escapeWizHtml(avatar)}" width="34" height="34" class="rounded-circle" style="object-fit:cover;flex-shrink:0;" onerror="this.onerror=null;this.src='${DEFAULT_AVATAR}'">
					<div style="flex:1;min-width:0;">
						<div class="fw-bold text-dark d-flex align-items-center flex-wrap" style="font-size:13px;gap:4px;">${escapeWizHtml(p.name)}${badges}</div>
						<div class="text-muted" style="font-size:11px;">${escapeWizHtml(p.role || "Player")}</div>
					</div>
				</div>`;
		}).join("") || '<div class="text-muted small py-2">No players selected.</div>';
		return `
			<div class="mb-3 p-3 bg-white border" style="border-radius:14px;">
				<div class="d-flex align-items-center justify-content-between mb-2">
					<span class="fw-bold" style="color:#0F172A;font-size:13.5px;">${escapeWizHtml(title)}</span>
					<span class="badge rounded-pill" style="background:var(--setup-green-soft,#E8F5EE);color:var(--setup-green,#146B4A);font-size:10.5px;">${(players || []).length} Players</span>
				</div>
				${rows}
			</div>`;
	};
	body.innerHTML = `
		<div class="mb-3 p-3 bg-white border" style="border-radius:14px;">
			<div class="fw-bold mb-1" style="color:#0F172A;font-size:14.5px;">${escapeWizHtml(teamAName)} vs ${escapeWizHtml(teamBName)}</div>
			<div class="text-muted small mb-2">${escapeWizHtml(md.type || "Limited Overs")} · ${escapeWizHtml(md.overs || 5)} Overs · ${escapeWizHtml(md.ballType || "Leather")}</div>
			<div class="d-flex flex-column" style="gap:4px;font-size:12px;color:#334155;">
				<div><i class="fas fa-location-dot me-2" style="color:var(--setup-green,#146B4A);width:14px;"></i>${escapeWizHtml(md.venue || "Not set")}</div>
				<div><i class="fas fa-clock me-2" style="color:#D97706;width:14px;"></i>${escapeWizHtml([md.date, md.time].filter(Boolean).join(" ") || "Not set")}</div>
				<div><i class="fas fa-user-tie me-2" style="color:#475569;width:14px;"></i>Umpire: <b>${escapeWizHtml(umpireName)}</b></div>
			</div>
		</div>
		${renderXi(teamAName, md.playingXiA)}
		${renderXi(teamBName, md.playingXiB)}`;
	overlay.style.display = "block";
	drawer.style.bottom = "0";
};

let prepareCommandCenter = () => {
	let md = wizState.matchData || {};
	let teamAName = md.teamA?.name || "Team A";
	let teamBName = md.teamB?.name || "Team B";
	document.getElementById("cc-match-title").innerText = `${teamAName} vs ${teamBName}`;
	document.getElementById("cc-match-subtitle").innerText = `${md.type || "Limited Overs"} • ${md.overs || 5} Overs • ${md.ballType || "Leather"}`;

	const ccImgA = document.getElementById("cc-img-a");
	if (ccImgA) {
		if (typeof window.applyTeamBadgeToImg === 'function') window.applyTeamBadgeToImg(ccImgA, teamAName, md.teamA?.img, md.teamA?.color);
		else ccImgA.src = md.teamA?.img || "assets/images/covers/night_stadium.jpg";
	}
	document.getElementById("cc-name-a").innerText = teamAName;

	const ccImgB = document.getElementById("cc-img-b");
	if (ccImgB) {
		if (typeof window.applyTeamBadgeToImg === 'function') window.applyTeamBadgeToImg(ccImgB, teamBName, md.teamB?.img, md.teamB?.color);
		else ccImgB.src = md.teamB?.img || "assets/images/covers/golden_pitch.jpg";
	}
	document.getElementById("cc-name-b").innerText = teamBName;

	let winnerName = md.tossWinner === 'A' ? teamAName : teamBName;
	let decision = (md.tossDecision || "bat").toLowerCase();
	document.getElementById("cc-toss-result").innerText = `${winnerName} won the toss and elected to ${decision}`;

	document.getElementById("cc-venue").innerText = md.venue || "Not set";
	document.getElementById("cc-time").innerText = md.time || "Not set";
	document.getElementById("cc-format").innerText = `${md.overs || 5} Overs`;
	renderWizardUmpireCard();
};

let wizardMatchSaving = false;
let startMatchScoring = async () => {
	if (wizardMatchSaving) return;
	if (!wizState.matchData.teamA || !wizState.matchData.teamB) {
		alert("Teams are missing! Please restart the setup.");
		return;
	}
	if (wizState.matchData.umpireUserId && isUmpireInPlayingXi(wizState.matchData.umpireUserId)) {
		showCommandCenterToast("Assigned umpire is in Playing XI. Please change or remove.");
		renderWizardUmpireCard();
		return;
	}

	let teamAName = wizState.matchData.teamA.name;
	let teamBName = wizState.matchData.teamB.name;
	let tossWinnerName = wizState.matchData.tossWinner === 'A' ? teamAName : teamBName;
	let tossLoserName = wizState.matchData.tossWinner === 'A' ? teamBName : teamAName;

	let tossDecision = wizState.matchData.tossDecision.toLowerCase(); // 'bat' or 'bowl'

	let battingTeam, fieldingTeam;
	if (tossDecision === 'bat') {
		battingTeam = tossWinnerName;
		fieldingTeam = tossLoserName;
	} else {
		battingTeam = tossLoserName;
		fieldingTeam = tossWinnerName;
	}

	// Create player objects structured as expected by play.html & setup.js
	let buildLineup = (playingXi) => {
		return playingXi.map(p => ({
			player_id: p.id,
			name: p.name,
			role: p.role || 'Batsman',
			profile_image: resolveWizardPlayerAvatar(p, p.image || ''),
			isCaptain: !!p.isCaptain,
			isViceCaptain: !!p.isViceCaptain,
			isWicketKeeper: !!p.isWicketKeeper,
			hasBatted: false,
			batPosition: 12,
			status: "yet to bat",
			gotOut: false,
			gotRetiredHurt: false,
			runScored: 0,
			ballFaced: 0,
			ballDotted: 0,
			fourHitted: 0,
			sixHitted: 0,
			hasBowled: false,
			bowlPosition: 12,
			ballBowled: 0,
			runGiven: 0,
			dotGiven: 0,
			maidenGiven: 0,
			fourConsidered: 0,
			sixConsidered: 0,
			wideGiven: 0,
			noBallGiven: 0,
			wicketTaken: 0,
		}));
	};

	let userStr = localStorage.getItem("user");
	let loggedUser = userStr ? JSON.parse(userStr) : {};

	let match = {
		title: `${teamAName} vs ${teamBName}`,
		teams: [teamAName, teamBName],
		teamIds: [wizState.matchData.teamA?.id || null, wizState.matchData.teamB?.id || null],
		venue: wizState.matchData.venue || 'Nagpur Cricket Arena',
		ground_id: wizState.matchData.ground_id || null,
		pitchType: wizState.matchData.pitchType || 'Turf',
		ballsPerOver: parseInt(wizState.matchData.ballsPerOver) || 6,
		startTime: `${wizState.matchData.date} ${wizState.matchData.time}:00`,
		matchType: wizState.matchData.matchType || '',
		ballType: wizState.matchData.ballType || '',
		matchUuid: wizState.matchData.matchUuid || ('match_' + Date.now() + '_' + Math.random().toString(36).slice(2, 11)),
		dbMatchId: Number(wizState.matchData.dbMatchId || 0),
		series_id: Number(wizState.matchData.seriesId || 0) || null,
		seriesId: Number(wizState.matchData.seriesId || 0) || null,
		seriesName: wizState.matchData.seriesName || '',
		seriesMatchNo: wizState.matchData.seriesMatchNo || null,
		created_by: loggedUser.id ? parseInt(loggedUser.id) : null,
		primary_scorer_id: loggedUser.id ? parseInt(loggedUser.id) : null,
		umpire_user_id: wizState.matchData.umpireUserId || null,
		assistant_scorer_ids: "",
		tossWonBy: tossWinnerName,
		tossDecision: tossDecision,
		tossLostBy: tossLoserName,
		batting: battingTeam,
		fielding: fieldingTeam,
		firstBat: battingTeam,
		secondBat: fieldingTeam,
		noOfOvers: parseInt(wizState.matchData.overs) || 20,
		noOfPlayers: battingTeam === teamAName ? wizState.matchData.playingXiA.length : wizState.matchData.playingXiB.length,
		rules: {
			wideRuns: parseInt(document.getElementById("wide-runs-val")?.innerText) || 1,
			noballRuns: parseInt(document.getElementById("noball-runs-val")?.innerText) || 1,
			wideCounts: document.getElementById("wiz-wide-counts")?.checked || false,
			noballCounts: document.getElementById("wiz-noball-counts")?.checked || false,
			wideRebowl: document.getElementById("wiz-wide-rebowl")?.checked || false,
			freehit: document.getElementById("wiz-freehit")?.checked || false
		},
		wagonWheel: {
			dotBall: document.getElementById("wiz-dot-track")?.checked || false,
			singles: document.getElementById("wiz-singles-track")?.checked || false,
			boundary: document.getElementById("wiz-boundary-track") ? document.getElementById("wiz-boundary-track").checked : true
		},
		teamLineUp: [
			buildLineup(wizState.matchData.playingXiA),
			buildLineup(wizState.matchData.playingXiB)
		],
		// Substitute players: squad members not in Playing XI
		teamSubstitutes: [
			wizState.matchData.squadA
				.filter(p => !wizState.matchData.playingXiA.some(xi => String(xi.id) === String(p.id)))
				.map(p => ({ player_id: p.id, name: p.name, role: p.role || 'All Rounder', profile_image: p.profile_image || '', isTemp: !!p.isTemp })),
			wizState.matchData.squadB
				.filter(p => !wizState.matchData.playingXiB.some(xi => String(xi.id) === String(p.id)))
				.map(p => ({ player_id: p.id, name: p.name, role: p.role || 'All Rounder', profile_image: p.profile_image || '', isTemp: !!p.isTemp }))
		],
		teamScoreboard: [
			{
				runsFromBat: 0,
				runsFromExtras: 0,
				totalRunScored: 0,
				retiredHurt: 0,
				wicketFall: 0,
				ballsPlayed: 0,
				curOver: [],
				completedOversRuns: [],
				noOfBatsmanBatted: 0,
				noOfBowlerBowled: 0,
				currentPartnership: { runs: 0, balls: 0, batsmen: [] },
				partnerships: []
			},
			{
				runsFromBat: 0,
				runsFromExtras: 0,
				totalRunScored: 0,
				retiredHurt: 0,
				wicketFall: 0,
				ballsPlayed: 0,
				curOver: [],
				completedOversRuns: [],
				noOfBatsmanBatted: 0,
				noOfBowlerBowled: 0,
				currentPartnership: { runs: 0, balls: 0, batsmen: [] },
				partnerships: []
			}
		],
		runningInnings: 0,
		teamLogos: [wizState.matchData.teamA?.img || '', wizState.matchData.teamB?.img || '']
	};

	wizState.matchData.matchUuid = match.matchUuid;
	saveWizDraft();
	wizardMatchSaving = true;
	try {
		const response = await fetch('app/api.php?action=save', {
			method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(match)
		});
		const result = await response.json();
		if (!response.ok || result.status !== 'success' || !result.dbMatchId) {
			alert(result.message || 'Could not create match. Please try again.');
			return;
		}
		const saved = result.updatedJson ? JSON.parse(result.updatedJson) : { ...match, dbMatchId: result.dbMatchId };
		localStorage.setItem("match", JSON.stringify(saved));
		try {
			const q = JSON.parse(localStorage.getItem("_pendingMatchQueue") || "{}");
			if (!q || !Object.keys(q).length) localStorage.removeItem("_pendingMatchSync");
		} catch (e) { }
		localStorage.removeItem(wizardDraftKey());
	} catch (error) {
		alert('Could not save the match. Check your connection and try again.');
		return;
	} finally {
		wizardMatchSaving = false;
	}

	// Reset UI headers before leaving
	let topHeader = document.querySelector("#cric-top-header");
	if (topHeader) topHeader.classList.remove("d-none");
	let bottomNav = document.querySelector("#cric-bottom-nav");
	if (bottomNav) bottomNav.classList.remove("d-none");

	// Redirect to opener batsman & bowler selection view
	view("openers.html", setDomOpeners);
};

// ==========================================
// Step 5 (Venue) and Step 6 (Toss) Helpers
// ==========================================

let wizVenueMap = null;
let wizVenueMarker = null;
let newGroundMap = null;
let newGroundMarker = null;

let updateWizardGroundMap = (groundName, latitude, longitude) => {
	let panel = document.getElementById("wiz-ground-map-panel");
	let mapElement = document.getElementById("wiz-ground-map");
	let status = document.getElementById("wiz-ground-map-status");
	if (!panel || !mapElement || !status) return;

	panel.style.display = "block";
	let lat = latitude === null || latitude === '' ? NaN : Number(latitude);
	let lng = longitude === null || longitude === '' ? NaN : Number(longitude);
	if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
		mapElement.style.display = "none";
		status.textContent = "Location coordinates are not available for this ground yet.";
		return;
	}

	if (typeof L === "undefined") {
		mapElement.style.display = "none";
		status.textContent = "Map could not load. Please check your connection.";
		return;
	}

	mapElement.style.display = "block";
	status.textContent = groundName;
	if (!wizVenueMap) {
		wizVenueMap = L.map(mapElement, { scrollWheelZoom: false }).setView([lat, lng], 16);
		L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
			attribution: '&copy; OpenStreetMap'
		}).addTo(wizVenueMap);
		wizVenueMarker = L.marker([lat, lng]).addTo(wizVenueMap);
	} else {
		wizVenueMap.setView([lat, lng], 16);
		if (wizVenueMarker) wizVenueMarker.setLatLng([lat, lng]);
	}
	if (wizVenueMarker) wizVenueMarker.bindPopup(groundName);
	setTimeout(() => wizVenueMap && wizVenueMap.invalidateSize(), 100);
};

let initNewGroundMap = () => {
	let mapElement = document.getElementById("new-ground-map");
	let status = document.getElementById("new-ground-map-status");
	if (!mapElement || typeof L === "undefined") {
		if (status) status.textContent = "Map could not load. Please check your connection.";
		return;
	}
	if (newGroundMap) {
		setTimeout(() => newGroundMap && newGroundMap.invalidateSize(), 100);
		return;
	}

	newGroundMap = L.map(mapElement, { scrollWheelZoom: false }).setView([20.5937, 78.9629], 5);
	L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
		attribution: '&copy; OpenStreetMap'
	}).addTo(newGroundMap);
	newGroundMap.on('click', event => {
		let lat = event.latlng.lat;
		let lng = event.latlng.lng;
		if (!newGroundMarker) newGroundMarker = L.marker([lat, lng]).addTo(newGroundMap);
		else newGroundMarker.setLatLng([lat, lng]);
		document.getElementById("new-ground-latitude").value = lat.toFixed(6);
		document.getElementById("new-ground-longitude").value = lng.toFixed(6);
		if (status) status.textContent = `Location pinned: ${lat.toFixed(5)}, ${lng.toFixed(5)}`;
	});
	setTimeout(() => newGroundMap && newGroundMap.invalidateSize(), 100);
};

let defaultVenues = [
	{
		name: "Nagpur Cricket Arena",
		address: "Reshimbagh, Nagpur, Maharashtra",
		img: "assets/images/covers/night_stadium.jpg"
	},
	{
		name: "VCA Stadium Civil Lines",
		address: "Civil Lines, Nagpur, Maharashtra",
		img: "https://images.unsplash.com/photo-1589487391730-58f20eb2c308?w=300&h=200&fit=crop"
	},
	{
		name: "Wankhede Stadium",
		address: "Vidyasagar Road, Churchgate, Mumbai, Maharashtra",
		img: "https://images.unsplash.com/photo-1517466787929-bc90951d0974?w=300&h=200&fit=crop"
	}
];

let getVenues = () => {
	let cached = localStorage.getItem("custom_venues");
	if (cached) {
		return JSON.parse(cached);
	}
	return defaultVenues;
};

window.clearWizardVenueSelection = () => {
	wizState.matchData.venue = '';
	wizState.matchData.ground_id = null;
	wizState.matchData.ground_latitude = null;
	wizState.matchData.ground_longitude = null;
	let mapPanel = document.getElementById("wiz-ground-map-panel");
	if (mapPanel) mapPanel.style.display = "none";
	if (typeof saveWizDraft === 'function') saveWizDraft();
	let sInput = document.getElementById("wiz-venue-search");
	if (sInput) {
		sInput.value = "";
		sInput.focus();
	}
	renderWizardVenues();
};

window.renderWizardVenues = () => {
	let listContainer = document.getElementById("wiz-venue-list");
	if (!listContainer) return;

	let searchQuery = (document.getElementById("wiz-venue-search")?.value || "").trim();
	let defaultImg = "assets/images/ground.jpg";

	// 1. If search is empty: Do NOT dump all grounds by default
	if (!searchQuery) {
		// If user has already selected a venue, show only that selected venue card
		if (wizState.matchData.venue) {
			let selName = wizState.matchData.venue;
			let selId = wizState.matchData.ground_id || 0;
			listContainer.innerHTML = `
				<div class="col-12">
					<div class="d-flex align-items-center justify-content-between mb-2 px-1">
						<span class="small fw-bold text-success"><i class="fas fa-circle-check me-1"></i> Selected Match Venue</span>
						<a href="javascript:void(0)" class="small fw-bold text-danger text-decoration-none" onclick="clearWizardVenueSelection()">
							<i class="fas fa-rotate-left me-1"></i> Change Venue
						</a>
					</div>
					<div class="venue-card selected" style="cursor: default;">
						<div style="padding: 8px 0 8px 10px; flex-shrink: 0;">
							<img src="${defaultImg}" class="venue-card-img" style="width: 68px; height: 68px; border-radius: 10px; object-fit: cover; box-shadow: 0 1px 3px rgba(0,0,0,0.1);" alt="${selName}">
						</div>
						<div class="venue-card-info">
							<div class="d-flex align-items-center justify-content-between">
								<h6 class="venue-card-title mb-0 text-success fw-bold">${selName}</h6>
								<span class="badge rounded-pill bg-success text-white" style="font-size: 10px;">Selected</span>
							</div>
							<p class="venue-card-address mb-0 mt-1">
								<i class="fas fa-location-dot me-1 text-danger"></i> Centralized Match Venue
							</p>
						</div>
						<div class="venue-card-check" style="display: block;"><i class="fas fa-check-circle"></i></div>
					</div>
				</div>`;
			updateWizardGroundMap(selName, wizState.matchData.ground_latitude, wizState.matchData.ground_longitude);
			return;
		}

		// Clean empty state with search prompt and single primary + Add New Ground button
		let createBtnWrap = document.getElementById("create-ground-btn-container");
		if (createBtnWrap) createBtnWrap.classList.add("d-none");
		listContainer.innerHTML = `
			<div class="col-12">
				<div class="text-center bg-white my-1" style="border: 1.5px solid #E2E8F0; border-radius: 18px; padding: 28px 20px; box-shadow: 0 4px 16px rgba(15, 23, 42, 0.05);">
					<div class="d-inline-flex align-items-center justify-content-center mb-3" style="width: 60px; height: 60px; border-radius: 50%; background: var(--setup-green-soft, #E8F5EE); color: var(--setup-green, #146B4A); border: 1.5px solid rgba(20, 107, 74, 0.16);">
						<i class="fas fa-magnifying-glass-location" style="font-size: 24px; margin: 0 !important;"></i>
					</div>
					<h6 class="fw-bold mb-1" style="color: #0F172A; font-size: 15.5px;">Search Cricket Ground</h6>
					<p class="mb-3" style="color: #64748B; font-size: 13px; line-height: 1.45; max-width: 260px; margin-left: auto; margin-right: auto;">Type ground name, locality or city above to choose a venue.</p>
					<button type="button" class="btn rounded-pill fw-bold d-inline-flex align-items-center justify-content-center gap-2"
						style="background: var(--setup-green, #146B4A); color: #FFFFFF; border: none; padding: 10px 22px; font-size: 13px; box-shadow: 0 4px 12px rgba(20, 107, 74, 0.22);"
						onclick="toggleCreateGroundForm(true)">
						<i class="fas fa-plus" style="margin: 0 !important;"></i> <span>Add New Ground</span>
					</button>
				</div>
			</div>`;
		return;
	}

	// 2. User has typed in the search bar: Fetch matching grounds in real-time
	clearTimeout(window._wizVenueDebounce);
	window._wizVenueDebounce = setTimeout(() => {
		fetch(`app/api.php?action=search_grounds&q=${encodeURIComponent(searchQuery)}&limit=15`)
			.then(r => r.json())
			.then(r => {
				if (r.status !== 'success') {
					listContainer.innerHTML = `<div class="text-center py-4 text-muted small">Unable to load grounds.</div>`;
					return;
				}

				let grounds = r.data || [];
				let createBtnWrap = document.getElementById("create-ground-btn-container");
				if (createBtnWrap) createBtnWrap.classList.add("d-none");
				if (grounds.length === 0) {
					let safeQuery = searchQuery.replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
					listContainer.innerHTML = `
						<div class="col-12">
							<div class="text-center bg-white my-1" style="border: 1.5px solid #E2E8F0; border-radius: 18px; padding: 24px 18px; box-shadow: 0 4px 16px rgba(15, 23, 42, 0.05);">
								<div class="d-inline-flex align-items-center justify-content-center mb-2" style="width: 48px; height: 48px; border-radius: 50%; background: #F1F5F9; color: #64748B;">
									<i class="fas fa-location-dot" style="font-size: 20px; margin: 0 !important;"></i>
								</div>
								<div class="fw-semibold mb-3" style="color: #334155; font-size: 13px;">No grounds found matching "<b style="color:#0F172A;">${safeQuery}</b>"</div>
								<button type="button" class="btn btn-sm rounded-pill fw-bold px-3 py-2 d-inline-flex align-items-center justify-content-center gap-1"
									style="background: var(--setup-green, #146B4A); color: #FFFFFF; border: none; font-size: 12.5px;"
									onclick="toggleCreateGroundForm(true)">
									<i class="fas fa-plus" style="margin: 0 !important;"></i> <span>Add "${safeQuery}" as New Ground</span>
								</button>
							</div>
						</div>`;
					return;
				}

				let html = "";
				grounds.forEach(g => {
					let isSelected = Boolean(wizState.matchData.venue && (wizState.matchData.venue === g.name || wizState.matchData.ground_id == g.id));
					let groundLat = g.latitude === null || g.latitude === '' ? 'null' : Number(g.latitude);
					let groundLng = g.longitude === null || g.longitude === '' ? 'null' : Number(g.longitude);
					if (!Number.isFinite(groundLat)) groundLat = 'null';
					if (!Number.isFinite(groundLng)) groundLng = 'null';
					let matchCount = parseInt(g.match_count || 0);
					let loc = [g.area, g.city].filter(Boolean).join(', ') || g.address || 'Nagpur';
					let groundImg = (g.photo && g.photo.trim() !== '') ? g.photo : defaultImg;

					html += `
					<div class="col-12">
						<div class="venue-card ${isSelected ? 'selected' : ''}" onclick="selectWizardVenueCard(this, '${g.name.replace(/'/g, "\\'")}', ${g.id}, ${groundLat}, ${groundLng})">
							<div style="padding: 8px 0 8px 10px; flex-shrink: 0;">
								<img src="${groundImg}" class="venue-card-img" style="width: 68px; height: 68px; border-radius: 10px; object-fit: cover; box-shadow: 0 1px 3px rgba(0,0,0,0.1);" onerror="this.onerror=null; this.src='${defaultImg}';" alt="${g.name}">
							</div>
							<div class="venue-card-info">
								<div class="d-flex align-items-center justify-content-between">
									<h6 class="venue-card-title mb-0">${g.name}</h6>
									<span class="badge rounded-pill bg-light text-success border" style="font-size: 10px;">${matchCount} Matches</span>
								</div>
								<p class="venue-card-address mb-0 mt-1">
									<i class="fas fa-location-dot me-1 text-danger"></i> ${loc} ${g.pitch_type ? `• <span class="fw-bold">${g.pitch_type}</span>` : ''}
								</p>
							</div>
							<div class="venue-card-check"><i class="fas fa-check-circle"></i></div>
						</div>
					</div>`;
				});

				// Option to add new ground at bottom of results
				html += `
					<div class="col-12 text-center pt-2 pb-1">
						<button type="button" class="btn btn-sm rounded-pill px-3 py-2 fw-semibold"
							style="background:#FFFFFF;border:1.5px solid #CBD5E1;color:#334155;font-size:12px;"
							onclick="toggleCreateGroundForm(true)">
							Can't find your ground? <span class="fw-bold" style="color:var(--setup-green,#146B4A);">+ Add New Ground</span>
						</button>
					</div>`;

				listContainer.innerHTML = html;
			})
			.catch(err => {
				console.error(err);
				listContainer.innerHTML = `<div class="text-center py-4 text-muted small">Error connecting to centralized grounds database.</div>`;
			});
	}, 150);
};

window.selectWizardVenueCard = (element, venueName, groundId, latitude = null, longitude = null) => {
	wizState.matchData.venue = venueName;
	wizState.matchData.ground_id = groundId || null;
	wizState.matchData.ground_latitude = latitude;
	wizState.matchData.ground_longitude = longitude;
	if (typeof saveWizDraft === 'function') saveWizDraft();
	updateWizardGroundMap(venueName, latitude, longitude);

	// Unselect other cards
	document.querySelectorAll("#wiz-venue-list .venue-card").forEach(c => c.classList.remove("selected"));
	element.classList.add("selected");
};

window.filterWizardVenues = () => {
	renderWizardVenues();
};

window.toggleCreateGroundForm = (show) => {
	let form = document.getElementById("create-ground-form-container");
	let btn = document.getElementById("create-ground-btn-container");
	if (form && btn) {
		if (show) {
			form.classList.remove("d-none");
			btn.classList.add("d-none");
			initNewGroundMap();
			// Prefill search term into ground name if any
			let searchVal = document.getElementById("wiz-venue-search")?.value || "";
			let nameInput = document.getElementById("new-ground-name");
			if (nameInput && !nameInput.value && searchVal) nameInput.value = searchVal.trim();
		} else {
			form.classList.add("d-none");
			const hasInnerAddBtn = Boolean(document.querySelector('#wiz-venue-list button[onclick*="toggleCreateGroundForm"]'));
			btn.classList.toggle("d-none", hasInnerAddBtn);
		}
	}
};

window.selectStadiumBannerOption = (element, imgUrl) => {
	document.querySelectorAll(".stadium-banner-option").forEach(o => o.classList.remove("active"));
	element.classList.add("active");
	document.getElementById("new-ground-img-url").value = imgUrl;
};

window.saveNewGround = () => {
	let name = document.getElementById("new-ground-name").value.trim();
	let address = document.getElementById("new-ground-address").value.trim();
	let img = document.getElementById("new-ground-img-url").value;
	let latitude = parseFloat(document.getElementById("new-ground-latitude")?.value);
	let longitude = parseFloat(document.getElementById("new-ground-longitude")?.value);

	if (!name) {
		alert("Ground name is required!");
		return;
	}
	if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) {
		alert("Please pin the ground's location on the map before saving.");
		return;
	}

	let payload = {
		name: name,
		address: address,
		area: address || 'Nagpur',
		city: 'Nagpur',
		latitude: latitude,
		longitude: longitude,
		pitch_type: 'Turf',
		photo: img
	};

	fetch('app/api.php?action=create_ground', {
		method: 'POST',
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify(payload)
	})
		.then(r => r.json())
		.then(res => {
			if (res.status === 'success' || res.status === 'exists') {
				let g = res.data || { id: res.ground_id, name: name };
				wizState.matchData.venue = g.name;
				wizState.matchData.ground_id = g.id;
				wizState.matchData.ground_latitude = g.latitude ?? null;
				wizState.matchData.ground_longitude = g.longitude ?? null;
				updateWizardGroundMap(g.name, g.latitude, g.longitude);

				if (res.status === 'exists') {
					alert(`Found existing registered ground: "${g.name}". Selected.`);
				} else {
					alert("Ground successfully added to centralized database!");
				}

				// Clear inputs & collapse form
				document.getElementById("new-ground-name").value = "";
				document.getElementById("new-ground-address").value = "";
				window.toggleCreateGroundForm(false);

				// Refresh list and select
				window.renderWizardVenues();
			} else {
				alert(res.message || "Failed to create ground.");
			}
		})
		.catch(err => {
			console.error(err);
			alert("Error creating ground on server.");
		});
};

let updateTossSummary = () => {
	let el = document.getElementById("toss-result-summary");
	let card = document.getElementById("toss-summary-card");
	if (!el) return;

	let w = wizState.matchData.tossWinner;
	let d = wizState.matchData.tossDecision;
	let teamName = w === 'A'
		? (wizState.matchData.teamA?.name || 'Team A')
		: (w === 'B' ? (wizState.matchData.teamB?.name || 'Team B') : '');

	if (w && d) {
		let choice = d === 'Bat' ? 'bat first' : 'bowl first';
		el.innerHTML = `<strong>${teamName}</strong> won the toss and elected to <strong>${choice}</strong>`;
		if (card) card.style.display = 'block';
	} else if (w) {
		el.innerHTML = `<strong>${teamName}</strong> won the toss — please choose Bat First or Bowl First`;
		if (card) card.style.display = 'block';
	} else if (d) {
		let choice = d === 'Bat' ? 'bat first' : 'bowl first';
		el.innerHTML = `Select which team won the toss to <strong>${choice}</strong>`;
		if (card) card.style.display = 'block';
	} else {
		el.innerHTML = "Select toss winner and elected choice";
	}
};

window.selectTossWinnerCard = (teamKey) => {
	wizState.matchData.tossWinner = teamKey || null;
	let cardA = document.getElementById("toss-card-a");
	let cardB = document.getElementById("toss-card-b");

	if (cardA && cardB) {
		cardA.classList.toggle("selected", teamKey === 'A');
		cardA.classList.toggle("active", teamKey === 'A');
		cardB.classList.toggle("selected", teamKey === 'B');
		cardB.classList.toggle("active", teamKey === 'B');
	}

	// Keep compatibility with radios
	let winARadio = document.getElementById("tossWinA");
	let winBRadio = document.getElementById("tossWinB");
	if (winARadio && winBRadio) {
		winARadio.checked = (teamKey === 'A');
		winBRadio.checked = (teamKey === 'B');
	}
	updateTossSummary();
};

window.selectTossDecisionCard = (decision) => {
	wizState.matchData.tossDecision = decision || null;
	let cardBat = document.getElementById("decision-card-bat");
	let cardBowl = document.getElementById("decision-card-bowl");

	if (cardBat && cardBowl) {
		cardBat.classList.toggle("selected", decision === 'Bat');
		cardBat.classList.toggle("active", decision === 'Bat');
		cardBowl.classList.toggle("selected", decision === 'Bowl');
		cardBowl.classList.toggle("active", decision === 'Bowl');
	}

	// Keep compatibility with radios
	let batRadio = document.getElementById("tossBat");
	let bowlRadio = document.getElementById("tossBowl");
	if (batRadio && bowlRadio) {
		batRadio.checked = (decision === 'Bat');
		bowlRadio.checked = (decision === 'Bowl');
	}
	updateTossSummary();
};
