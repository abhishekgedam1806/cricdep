// DOM manupulations after loading the view
let setDomToss = window.setDomToss = () => {
	let match = null;
	try { match = JSON.parse(localStorage.getItem("match")); } catch(e) {}
	if (!match || !match.teams || !Array.isArray(match.teams) || match.teams.length < 2) return;

	let t1 = match.teams[0] || 'Team 1';
	let t2 = match.teams[1] || 'Team 2';

	let teams = `<option value="${t1.replace(/"/g, '&quot;')}">${t1}</option>
               <option value="${t2.replace(/"/g, '&quot;')}">${t2}</option>`;
	let tNames = document.querySelector("#teamNames");
	if (tNames) {
		tNames.innerHTML = teams;
		tNames.value = (match.tossWonBy === t2) ? t2 : t1;
	}

	let targetOvers = parseInt(match.noOfOvers) || 5;
	let overOptions = "";
	for (let i = 1; i <= 50; i++) {
		overOptions += `<option value="${i}"${i === targetOvers ? ' selected' : ''}>${i}</option>`;
	}
	let oversEl = document.querySelector("#overs");
	if (oversEl) {
		oversEl.innerHTML = overOptions;
		oversEl.value = targetOvers;
	}
	let tdOvers = document.querySelector("#toss-overs-display");
	if (tdOvers) {
		tdOvers.innerHTML = overOptions;
		tdOvers.value = targetOvers;
	}

	let targetPlayers = parseInt(match.noOfPlayers) || 11;
	let playerOptions = "";
	for (let i = 3; i <= 11; i++) {
		playerOptions += `<option value="${i}"${i === targetPlayers ? ' selected' : ''}>${i}</option>`;
	}
	let playersEl = document.querySelector("#players");
	if (playersEl) {
		playersEl.innerHTML = playerOptions;
		playersEl.value = targetPlayers;
	}
	let tdPlayers = document.querySelector("#toss-players-display");
	if (tdPlayers) {
		tdPlayers.innerHTML = playerOptions;
		tdPlayers.value = targetPlayers;
	}

	// If premium UI init function is available, run it
	if (typeof window.initTossUI === 'function') {
		window.initTossUI();
	}
};

// ═════════════════════════════════════════════════════════════════
// MODERN CRICHEROES LINEUP STATE & FUNCTIONS
// ═════════════════════════════════════════════════════════════════

let lineupModernState = {
	0: { currentTab: 'registered', search: '', selectedXi: [] },
	1: { currentTab: 'registered', search: '', selectedXi: [] }
};

let formatLineupDisplayRole = (rawRole) => {
	let r = String(rawRole || '').trim();
	let low = r.toLowerCase();
	if (!r || low === 'owner' || low === 'member' || low === 'player' || low === 'admin') {
		return 'All Rounder';
	}
	if (low === 'bat') return 'Batsman';
	if (low === 'bowl') return 'Bowler';
	if (low === 'all_r' || low === 'all rounder' || low === 'all-rounder') return 'All Rounder';
	if (low === 'wk' || low === 'wicket keeper' || low === 'wicketkeeper') return 'Wicket Keeper';
	return r;
};

let showLineupRuleToast = (msg, bgHex = '#dc2626') => {
	let old = document.getElementById("xi-limit-toast");
	if (old) old.remove();
	let t = document.createElement("div");
	t.id = "xi-limit-toast";
	t.style.cssText = `position:fixed;bottom:84px;left:50%;transform:translateX(-50%);background:${bgHex};color:#fff;padding:11px 20px;border-radius:50px;font-weight:700;font-size:12.5px;z-index:9999;box-shadow:0 6px 22px rgba(15,23,42,0.28);white-space:nowrap;display:flex;align-items:center;gap:8px;max-width:92vw;overflow:hidden;text-overflow:ellipsis;`;
	t.innerHTML = `<i class="fas fa-triangle-exclamation" style="margin:0 !important;"></i><span>${msg}</span>`;
	document.body.appendChild(t);
	setTimeout(() => { if (t.parentNode) t.remove(); }, 3200);
};

let getOpponentLineupPlayers = (match, track) => {
	let oppTrack = 1 - track;
	if (lineupModernState[oppTrack] && Array.isArray(lineupModernState[oppTrack].selectedXi) && lineupModernState[oppTrack].selectedXi.length > 0) {
		return lineupModernState[oppTrack].selectedXi;
	}
	if (match && Array.isArray(match.teamLineUp) && Array.isArray(match.teamLineUp[oppTrack])) {
		return match.teamLineUp[oppTrack];
	}
	return [];
};

let isPlayerInListByIdOrName = (playerObj, list) => {
	if (!playerObj || !Array.isArray(list)) return false;
	let pid = playerObj.player_id || playerObj.id;
	let low = String(playerObj.name || '').trim().toLowerCase();
	return list.some(item => {
		if (!item) return false;
		let itemId = item.player_id || item.id;
		if (pid && itemId && String(pid) === String(itemId)) return true;
		let itemLow = String(item.name || '').trim().toLowerCase();
		return low && itemLow && low === itemLow;
	});
};

let setDomLineUp = (track) => {
	let match = null;
	try { match = JSON.parse(localStorage.getItem("match")); } catch (e) {}
	if (!match || !match.teams) return;

	let teamName = match.teams[track] || `Team ${track + 1}`;
	let rawSquad = (match.squads && Array.isArray(match.squads[track])) ? [...match.squads[track]] : [];

	// Update Title if modern header exists
	let titleEl = document.getElementById(`lineup${track}-team-title`);
	if (titleEl) titleEl.innerText = `${teamName} Squad`;

	// If local squad is empty and real teamId exists, fetch latest squad from DB just like Wizard Step 3
	let teamId = (match.teamIds && match.teamIds[track]) ? parseInt(match.teamIds[track], 10) : 0;
	let fetchFlag = `_lineupFetched_${track}_${teamId}`;
	if (rawSquad.length === 0 && teamId > 0 && !window[fetchFlag]) {
		window[fetchFlag] = true;
		let container = document.getElementById(`lineup${track}-squad-container`) || document.getElementById('lineup0-squad-container');
		if (container) {
			container.innerHTML = `<div class="card border-0 shadow-sm rounded-4 p-4 text-center bg-white"><div class="spinner-border spinner-border-sm mb-2" style="color:#146B4A;" role="status"></div><div class="small text-muted fw-semibold">Loading ${teamName} squad...</div></div>`;
		}
		fetch(`app/api.php?action=get_team_details&team_id=${teamId}`)
			.then(res => res.json())
			.then(res => {
				if (res.status === 'success' && Array.isArray(res.members) && res.members.length > 0) {
					let mLatest = null;
					try { mLatest = JSON.parse(localStorage.getItem("match") || "{}"); } catch (e) {}
					if (mLatest && mLatest.teams) {
						mLatest.squads = Array.isArray(mLatest.squads) ? mLatest.squads : [[], []];
						mLatest.squads[track] = res.members.map(m => ({
							id: m.id,
							player_id: m.id,
							name: (m.name || '').trim(),
							role: m.cricket_role || 'All Rounder',
							mobile: m.mobile || '',
							profile_image: m.profile_image || '',
							isTemp: false,
							isCaptain: m.is_captain == 1,
							isViceCaptain: false,
							isWicketKeeper: String(m.cricket_role || '').toLowerCase().includes('keeper')
						}));
						localStorage.setItem("match", JSON.stringify(mLatest));
					}
				}
				setDomLineUp(track);
			})
			.catch(() => { renderModernLineupUI(track); });
		return;
	}

	// Deduplicate squad by name (case-insensitive) so the same player is never listed twice
	let seenNames = new Set();
	let currentSquad = [];
	for (let p of rawSquad) {
		let pName = (p.name || '').trim();
		if (!pName) continue;
		let lower = pName.toLowerCase();
		if (!seenNames.has(lower)) {
			seenNames.add(lower);
			currentSquad.push({
				id: p.id || p.player_id || null,
				player_id: p.player_id || p.id || null,
				name: pName,
				role: formatLineupDisplayRole(p.cricket_role || p.role),
				mobile: p.mobile || '',
				profile_image: p.profile_image || '',
				isTemp: !!p.isTemp,
				isCaptain: !!p.isCaptain,
				isViceCaptain: !!p.isViceCaptain,
				isWicketKeeper: !!(p.isWicketKeeper || String(p.cricket_role || p.role || '').toLowerCase().includes('keeper'))
			});
		}
	}
	match.squads = Array.isArray(match.squads) ? match.squads : [[], []];
	match.squads[track] = currentSquad;
	localStorage.setItem("match", JSON.stringify(match));

	// Initialize selectedXi if empty
	if (!lineupModernState[track].selectedXi || lineupModernState[track].selectedXi.length === 0) {
		let oppXi = getOpponentLineupPlayers(match, track);
		if (match.teamLineUp && Array.isArray(match.teamLineUp[track]) && match.teamLineUp[track].length > 0) {
			let xiSeen = new Set();
			lineupModernState[track].selectedXi = [];
			match.teamLineUp[track].forEach(p => {
				let pName = (p.name || '').trim();
				if (pName && !xiSeen.has(pName.toLowerCase())) {
					xiSeen.add(pName.toLowerCase());
					lineupModernState[track].selectedXi.push({
						id: p.id || p.player_id || null,
						player_id: p.player_id || p.id || null,
						name: pName,
						role: formatLineupDisplayRole(p.cricket_role || p.role),
						profile_image: p.profile_image || '',
						isCaptain: !!p.isCaptain,
						isViceCaptain: !!p.isViceCaptain,
						isWicketKeeper: !!(p.isWicketKeeper || String(p.role || '').toLowerCase().includes('keeper'))
					});
				}
			});
		} else {
			// Auto pick up to 11 non-conflicting squad players (matching Wizard Step 3)
			let autoPicked = [];
			let autoSeen = new Set();
			for (let i = 0; i < currentSquad.length && autoPicked.length < 11; i++) {
				let pObj = currentSquad[i];
				let pName = (pObj.name || '').trim();
				if (!pName || autoSeen.has(pName.toLowerCase())) continue;
				if (isPlayerInListByIdOrName(pObj, oppXi)) continue;
				autoSeen.add(pName.toLowerCase());
				autoPicked.push({
					id: pObj.id || pObj.player_id || null,
					player_id: pObj.player_id || pObj.id || null,
					name: pName,
					role: formatLineupDisplayRole(pObj.role),
					profile_image: pObj.profile_image || '',
					isCaptain: !!pObj.isCaptain,
					isViceCaptain: !!pObj.isViceCaptain,
					isWicketKeeper: !!pObj.isWicketKeeper
				});
			}
			lineupModernState[track].selectedXi = autoPicked;
		}
	}

	renderModernLineupUI(track);
};

let normalizeRoleForMatch = (r, idx) => {
	if (!r) return (idx < 5 ? 'bat' : (idx >= 8 ? 'bowl' : (idx === 5 ? 'wk' : 'all_r')));
	let low = r.toLowerCase();
	if (low.includes('bowl')) return 'bowl';
	if (low.includes('keeper') || low.includes('wk')) return 'wk';
	if (low.includes('all')) return 'all_r';
	return 'bat';
};

let switchLineupTab = (track, tab) => {
	lineupModernState[track].currentTab = tab;
	let btnReg = document.getElementById(`lineup${track}-tab-reg`) || document.getElementById('lineup0-tab-reg');
	let btnXi  = document.getElementById(`lineup${track}-tab-xi`) || document.getElementById('lineup0-tab-xi');
	if (tab === 'registered') {
		if (btnReg) btnReg.className = "nav-link active rounded-pill py-2 fw-bold";
		if (btnXi)  btnXi.className  = "nav-link rounded-pill py-2 fw-bold";
	} else {
		if (btnReg) btnReg.className = "nav-link rounded-pill py-2 fw-bold";
		if (btnXi)  btnXi.className  = "nav-link active rounded-pill py-2 fw-bold";
	}

	renderModernLineupUI(track);
};
window.switchLineupTab = switchLineupTab;

let filterLineupSquad = (track, query) => {
	lineupModernState[track].search = (query || "").toLowerCase().trim();
	renderModernLineupUI(track);
};
window.filterLineupSquad = filterLineupSquad;

window.toggleSelectAllLineupPlayers = (track) => {
	let match = JSON.parse(localStorage.getItem("match") || "{}");
	let currentSquad = (match.squads && Array.isArray(match.squads[track])) ? match.squads[track] : [];
	if (currentSquad.length === 0) return;

	let selected = lineupModernState[track].selectedXi || [];
	let oppXi = getOpponentLineupPlayers(match, track);
	let maxCap = Math.min(11, currentSquad.length);

	if (selected.length >= maxCap) {
		lineupModernState[track].selectedXi = [];
	} else {
		let skippedOpp = 0;
		let hasCapAlready = selected.some(s => s && s.isCaptain);
		for (let p of currentSquad) {
			if (selected.length >= 11) break;
			if (isPlayerInListByIdOrName(p, selected)) continue;
			if (isPlayerInListByIdOrName(p, oppXi)) {
				skippedOpp++;
				continue;
			}
			let assignCap = !hasCapAlready && !!p.isCaptain;
			if (assignCap) hasCapAlready = true;
			selected.push({
				id: p.id || p.player_id || null,
				player_id: p.player_id || p.id || null,
				name: p.name,
				role: formatLineupDisplayRole(p.role),
				profile_image: p.profile_image || '',
				isCaptain: assignCap,
				isViceCaptain: false,
				isWicketKeeper: !!(p.isWicketKeeper || String(p.role || '').toLowerCase().includes('keeper'))
			});
		}
		lineupModernState[track].selectedXi = selected;
		if (skippedOpp > 0) {
			showLineupRuleToast(`${skippedOpp} player(s) skipped (already in opponent XI)`, '#B45309');
		}
	}
	renderModernLineupUI(track);
};

let toggleLineupPlayerSelection = (track, pName, pRole, pImg) => {
	let match = JSON.parse(localStorage.getItem("match") || "{}");
	const MAX_XI = 11;
	let selected = lineupModernState[track].selectedXi;
	let squad = (match.squads && Array.isArray(match.squads[track])) ? match.squads[track] : [];
	let matchingPlayers = squad.filter(player => String(player.name || '').trim().toLowerCase() === String(pName || '').trim().toLowerCase());
	let player = matchingPlayers.length >= 1 ? matchingPlayers[0] : { name: pName, role: pRole, profile_image: pImg };

	let existingIdx = selected.findIndex(p => String(p.name || '').trim().toLowerCase() === String(pName || '').trim().toLowerCase());
	if (existingIdx >= 0) {
		selected.splice(existingIdx, 1);
	} else {
		// Rule 1: Bidirectional opponent Playing XI duplicate check
		let oppXi = getOpponentLineupPlayers(match, track);
		let oppTeamName = (match.teams && match.teams[1 - track]) ? match.teams[1 - track] : `Team ${2 - track}`;
		if (isPlayerInListByIdOrName(player, oppXi)) {
			showLineupRuleToast(`${pName} is already in ${oppTeamName}'s Playing XI!`, '#dc2626');
			return;
		}
		if (selected.length >= MAX_XI) {
			showLineupRuleToast(`Playing XI can have at most ${MAX_XI} players!`, '#B45309');
			return;
		}
		selected.push({
			id: player.id || player.player_id || null,
			player_id: player.player_id || player.id || null,
			name: pName,
			role: formatLineupDisplayRole(pRole || player.role),
			profile_image: pImg || player.profile_image || '',
			isCaptain: !!player.isCaptain,
			isViceCaptain: !!player.isViceCaptain,
			isWicketKeeper: !!(player.isWicketKeeper || String(pRole || player.role || '').toLowerCase().includes('keeper'))
		});
	}
	renderModernLineupUI(track);
};
window.toggleLineupPlayerSelection = toggleLineupPlayerSelection;

let renderModernLineupUI = (track) => {
	let container = document.getElementById(`lineup${track}-squad-container`)
	             || document.getElementById(`lineup0-squad-container`);
	if (!container) return;

	let match = JSON.parse(localStorage.getItem("match") || "{}");
	const MIN_XI = 2;
	const MAX_XI = 11;
	let currentSquad = (match.squads && Array.isArray(match.squads[track])) ? match.squads[track] : [];
	let selected = lineupModernState[track].selectedXi || [];
	let state = lineupModernState[track];

	let badge          = document.getElementById(`lineup${track}-xi-badge`) || document.getElementById('lineup0-xi-badge');
	let statusBadge    = document.getElementById(`lineup${track}-status-badge`) || document.getElementById('lineup0-status-badge');
	let footerSummary  = document.getElementById(`lineup${track}-footer-summary`)
	                   || document.getElementById(`lineup${track}-footer-label`)
	                   || document.getElementById('lineup0-footer-summary');
	let progressBar    = document.getElementById(`lineup${track}-progress-bar`) || document.getElementById('lineup0-progress-bar');
	let continueBtn    = document.getElementById(`lineup${track}-continue-btn`) || document.getElementById('lineup0-continue-btn');
	let topSummaryEl   = document.getElementById(`lineup${track}-selected-summary`) || document.getElementById('lineup0-selected-summary');
	let topSubSummary  = document.getElementById(`lineup${track}-sub-summary`) || document.getElementById('lineup0-sub-summary');
	let selectAllBtn   = document.getElementById(`lineup${track}-select-all-btn`) || document.getElementById('lineup0-select-all-btn');

	let xiCount = selected.length;
	let totalSquad = currentSquad.length;
	let capPlayer = selected.find(p => p && p.isCaptain);
	let hasCap = !!capPlayer;
	let isReady = xiCount >= MIN_XI && hasCap;
	let isFull = xiCount >= MAX_XI;
	let pct = Math.min(100, Math.round((xiCount / MAX_XI) * 100));

	if (badge) {
		badge.innerText = xiCount;
		badge.style.background = '#EAF3EE';
		badge.style.color = '#146B4A';
	}

	if (topSummaryEl) {
		topSummaryEl.textContent = `${xiCount} / ${totalSquad} Players Selected`;
	}
	if (topSubSummary) {
		if (xiCount < MIN_XI) {
			topSubSummary.textContent = `Need ${MIN_XI - xiCount} more · Captain (C) required`;
			topSubSummary.style.color = '#C2410C';
		} else if (!hasCap) {
			topSubSummary.textContent = `Min 2 met · Tap (C) to select Captain`;
			topSubSummary.style.color = '#C2410C';
		} else {
			topSubSummary.textContent = isFull ? `Playing XI Complete · C: ${capPlayer.name}` : `Ready · C: ${capPlayer.name} · Max 11`;
			topSubSummary.style.color = '#146B4A';
		}
	}
	if (selectAllBtn) {
		let maxCap = Math.min(MAX_XI, totalSquad);
		let allPicked = (totalSquad > 0 && xiCount >= maxCap);
		selectAllBtn.textContent = allPicked ? "Unselect All" : "Select All";
		selectAllBtn.style.background = allPicked ? "#FFF1F2" : "#F8FAFC";
		selectAllBtn.style.color = allPicked ? "#9F1239" : "#0F172A";
		selectAllBtn.style.borderColor = allPicked ? "#FDA4AF" : "#CBD5E1";
	}

	// Status pill — matches Wizard Step 3
	if (statusBadge) {
		statusBadge.innerText = `${xiCount} / ${MAX_XI}`;
		if (isReady) {
			statusBadge.style.background = '#EAF3EE';
			statusBadge.style.color = '#146B4A';
		} else {
			statusBadge.style.background = '#FFF7ED';
			statusBadge.style.color = '#C2410C';
		}
	}

	// Footer summary text — Min 2 + Captain required
	if (footerSummary) {
		if (xiCount < MIN_XI) {
			footerSummary.style.color = '#C2410C';
			footerSummary.innerHTML = `<i class="fas fa-circle-exclamation me-1" style="font-size:11px;"></i>Need ${MIN_XI - xiCount} more (Min 2 + Captain required)`;
		} else if (!hasCap) {
			footerSummary.style.color = '#C2410C';
			footerSummary.innerHTML = '<i class="fas fa-circle-exclamation me-1" style="font-size:11px;"></i>Tap (C) to select Team Captain';
		} else if (isFull) {
			footerSummary.style.color = '#146B4A';
			footerSummary.innerHTML = `<i class="fas fa-circle-check me-1"></i>Playing XI Complete · C: ${capPlayer.name}`;
		} else {
			footerSummary.style.color = '#146B4A';
			footerSummary.innerHTML = `<i class="fas fa-circle-check me-1"></i>Ready · C: ${capPlayer.name} (${xiCount}/11)`;
		}
	}

	// Progress bar — matches Wizard Step 3 fill (#146B4A ready / #F28C28 below min)
	if (progressBar) {
		progressBar.style.width = pct + '%';
		progressBar.style.background = isReady ? '#146B4A' : '#F28C28';
	}

	// Continue button — primary CricketDep CTA (#F28C28)
	if (continueBtn) {
		continueBtn.disabled = false;
		continueBtn.style.background = '#F28C28';
		continueBtn.style.color = '#FFFFFF';
		continueBtn.style.cursor = 'pointer';
		continueBtn.style.boxShadow = isReady ? '0 4px 14px rgba(242,140,40,0.34)' : '0 2px 8px rgba(242,140,40,0.18)';
		continueBtn.style.opacity = isReady ? '1' : '0.78';
	}

	// Prepare list based on current tab
	let displayList = (state.currentTab === 'playing_xi') ? selected : currentSquad;

	if (state.search) {
		displayList = displayList.filter(p =>
			(p.name && p.name.toLowerCase().includes(state.search)) ||
			(p.mobile && String(p.mobile).toLowerCase().includes(state.search))
		);
	}

	if (displayList.length === 0) {
		container.innerHTML = `
			<div class="card border-0 shadow-sm rounded-4 p-4 text-center bg-white">
				<i class="fas fa-users-slash fa-3x text-secondary opacity-50 mb-2"></i>
				<h6 class="fw-bold text-dark mb-1">${state.currentTab === 'playing_xi' ? 'No players selected in Playing XI yet' : (state.search ? 'No players matching search' : 'No players in squad')}</h6>
				<p class="text-muted small mb-0">${state.search ? 'Try a different name or mobile number.' : 'Click "Add Player" above to add players instantly.'}</p>
			</div>`;
		return;
	}

	const DEFAULT_AVATAR = 'assets/images/avatars/player-default.webp';
	let html = "";
	displayList.forEach(p => {
		let selObj = selected.find(s => String(s.name || '').trim().toLowerCase() === String(p.name || '').trim().toLowerCase());
		let isSelected = !!selObj;
		let isCap = !!(selObj ? selObj.isCaptain : p.isCaptain);
		let isVc = !!(selObj ? selObj.isViceCaptain : p.isViceCaptain);
		let isWk = !!(selObj ? selObj.isWicketKeeper : p.isWicketKeeper);
		let role = formatLineupDisplayRole(p.role);
		let rawImg = p.profile_image || ((typeof window.getUniquePlayerAvatar === 'function') ? window.getUniquePlayerAvatar(p.name, role) : DEFAULT_AVATAR);
		let img = (typeof window.cricResolvePlayerAvatar === 'function')
			? window.cricResolvePlayerAvatar(rawImg, DEFAULT_AVATAR)
			: DEFAULT_AVATAR;
		let safeName = String(p.name || '').replace(/\\/g, '\\\\').replace(/'/g, "\\'");
		let safeRole = String(role).replace(/'/g, "\\'");
		let safeImg = String(img).replace(/'/g, "\\'");

		let roleInlineBadges = '';
		if (isSelected) {
			if (isCap) roleInlineBadges += ' <span class="badge ms-1" style="background:#146B4A;color:#fff;font-size:9.5px;border-radius:99px;padding:2px 6px;">C</span>';
			if (isVc) roleInlineBadges += ' <span class="badge ms-1" style="background:#0369A1;color:#fff;font-size:9.5px;border-radius:99px;padding:2px 6px;">VC</span>';
			if (isWk) roleInlineBadges += ' <span class="badge ms-1" style="background:#D97706;color:#fff;font-size:9.5px;border-radius:99px;padding:2px 6px;">WK</span>';
		}

		let cardBorder = isSelected ? 'border: 1.5px solid #146B4A; background: #F5FAF7;' : 'border: 1.5px solid #E2E8F0; background: #FFFFFF;';
		let actionBtnStyle = isSelected
			? 'background:#FFF1F2;color:#DC2626;border:1.5px solid #FECDD3;'
			: 'background:#146B4A;color:#FFFFFF;border:1.5px solid #146B4A;';

		html += `
			<div class="card rounded-4 p-2 mb-2 shadow-xs" style="${cardBorder}transition:all 0.15s ease;">
				<div class="d-flex align-items-center justify-content-between" style="gap: 8px; padding: 4px 6px;">
					<div class="d-flex align-items-center" style="gap: 10px; min-width: 0; flex: 1;">
						<img src="${img}" class="rounded-circle border flex-shrink-0" style="width: 42px; height: 42px; object-fit: cover;" onerror="this.src='${DEFAULT_AVATAR}'">
						<div style="min-width: 0;">
							<div class="fw-bold text-dark d-flex align-items-center flex-wrap" style="font-size: 13.5px; line-height: 1.25;">
								<span class="text-truncate" style="max-width:140px;">${p.name}</span>${roleInlineBadges}
							</div>
							<small class="text-muted d-block" style="font-size: 11px;">${role}</small>
						</div>
					</div>
					<div class="d-flex align-items-center gap-1 flex-shrink-0">
						<button type="button" class="btn btn-sm rounded-pill fw-bold" style="font-size:10px;height:26px;padding:0 7px;${isCap ? 'background:#146B4A;color:#fff;border:1px solid #146B4A;' : 'background:#F8FAFC;color:#475569;border:1px solid #CBD5E1;'}" onclick="window.toggleLineupCaptain(${track}, '${safeName}', 'C', '${safeRole}', '${safeImg}')" title="Captain">C</button>
						<button type="button" class="btn btn-sm rounded-pill fw-bold" style="font-size:10px;height:26px;padding:0 7px;${isVc ? 'background:#0369A1;color:#fff;border:1px solid #0369A1;' : 'background:#F8FAFC;color:#475569;border:1px solid #CBD5E1;'}" onclick="window.toggleLineupCaptain(${track}, '${safeName}', 'VC', '${safeRole}', '${safeImg}')" title="Vice-Captain">VC</button>
						<button type="button" class="btn btn-sm rounded-pill fw-bold" style="font-size:10px;height:26px;padding:0 7px;${isWk ? 'background:#D97706;color:#fff;border:1px solid #D97706;' : 'background:#F8FAFC;color:#475569;border:1px solid #CBD5E1;'}" onclick="window.toggleLineupCaptain(${track}, '${safeName}', 'WK', '${safeRole}', '${safeImg}')" title="Wicket Keeper">WK</button>
						<button type="button" class="btn btn-sm rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0 ms-1" style="width: 32px; height: 32px; padding: 0; ${actionBtnStyle}" onclick="toggleLineupPlayerSelection(${track}, '${safeName}', '${safeRole}', '${safeImg}')" title="${isSelected ? 'Remove from Playing XI' : 'Add to Playing XI'}">
							<i class="fas ${isSelected ? 'fa-minus' : 'fa-plus'}" style="font-size: 12px; margin: 0 !important;"></i>
						</button>
					</div>
				</div>
			</div>
		`;
	});

	container.innerHTML = html;
};

window.toggleLineupCaptain = (track, pName, kind, role, img) => {
	let match = JSON.parse(localStorage.getItem("match") || "{}");
	let xi = lineupModernState[track].selectedXi || [];
	let low = String(pName || '').trim().toLowerCase();
	let target = xi.find(s => s && String(s.name || '').trim().toLowerCase() === low);
	if (!target) {
		let oppXi = getOpponentLineupPlayers(match, track);
		let oppTeamName = (match.teams && match.teams[1 - track]) ? match.teams[1 - track] : `Team ${2 - track}`;
		if (isPlayerInListByIdOrName({ name: pName }, oppXi)) {
			showLineupRuleToast(`${pName} is already in ${oppTeamName}'s Playing XI!`, '#dc2626');
			return;
		}
		if (xi.length >= 11) {
			showLineupRuleToast(`Playing XI can have at most 11 players!`, '#B45309');
			return;
		}
		let squad = (match.squads && Array.isArray(match.squads[track])) ? match.squads[track] : [];
		let sqMatch = squad.find(p => String(p.name || '').trim().toLowerCase() === low) || {};
		target = {
			id: sqMatch.id || sqMatch.player_id || null,
			player_id: sqMatch.player_id || sqMatch.id || null,
			name: pName,
			role: formatLineupDisplayRole(role || sqMatch.role),
			profile_image: img || sqMatch.profile_image || '',
			isCaptain: false,
			isViceCaptain: false,
			isWicketKeeper: false
		};
		xi.push(target);
		lineupModernState[track].selectedXi = xi;
	}
	if (kind === 'C') {
		let next = !target.isCaptain;
		xi.forEach(s => { if (s) s.isCaptain = false; });
		target.isCaptain = next;
		if (next) target.isViceCaptain = false;
	} else if (kind === 'VC') {
		let next = !target.isViceCaptain;
		xi.forEach(s => { if (s) s.isViceCaptain = false; });
		target.isViceCaptain = next;
		if (next) target.isCaptain = false;
	} else if (kind === 'WK') {
		let next = !target.isWicketKeeper;
		xi.forEach(s => { if (s) s.isWicketKeeper = false; });
		target.isWicketKeeper = next;
	}
	renderModernLineupUI(track);
};

let confirmModernLineup = (track) => {
	let match = JSON.parse(localStorage.getItem("match") || "{}");
	let selected = lineupModernState[track].selectedXi || [];

	// Wizard Step 3 unified rule: Min 2 players required, NO fake dummy Player 7..11 auto-fill
	if (selected.length < 2) {
		alert("Please select at least 2 players in Playing XI.");
		return;
	}
	if (selected.length > 11) {
		alert("Playing XI can have at most 11 players.");
		return;
	}
	if (!selected.some(p => p && p.isCaptain)) {
		let curTeamName = (match.teams && match.teams[track]) ? match.teams[track] : `Team ${track + 1}`;
		alert(`Please select a Captain (C) for ${curTeamName} before continuing.`);
		return;
	}

	// Universal Cricket Rule: Bidirectional check (neither team may share a player)
	let oppXi = getOpponentLineupPlayers(match, track);
	let oppTeamName = (match.teams && match.teams[1 - track]) ? match.teams[1 - track] : `Team ${2 - track}`;
	for (let i = 0; i < selected.length; i++) {
		if (isPlayerInListByIdOrName(selected[i], oppXi)) {
			alert(`Rule Conflict: "${selected[i].name}" is already in ${oppTeamName}'s Playing XI! A player cannot play for both teams in the same match.`);
			return;
		}
	}

	// Build full cricket state for teamLineUp (preserve real cricket roles + C/VC/WK matching Wizard)
	match.teamLineUp = match.teamLineUp || [[], []];
	match.teamLineUp[track] = selected.map(p => ({
		name: p.name,
		player_id: p.player_id || p.id || null,
		role: formatLineupDisplayRole(p.role),
		profile_image: p.profile_image || '',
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
		wicketTaken: 0
	}));

	let t0Count = Array.isArray(match.teamLineUp[0]) ? match.teamLineUp[0].length : 0;
	let t1Count = Array.isArray(match.teamLineUp[1]) ? match.teamLineUp[1].length : 0;
	let activeBatTrack = (match.batting === match.teams[1]) ? 1 : 0;
	let activeCount = Array.isArray(match.teamLineUp[activeBatTrack]) ? match.teamLineUp[activeBatTrack].length : 0;
	match.noOfPlayers = activeCount >= 2 ? activeCount : Math.max(2, t0Count, t1Count);

	match.teamScoreboard = match.teamScoreboard || [[], []];
	match.teamScoreboard[track] = {
		runsFromBat: 0,
		runsFromExtras: 0,
		totalRunScored: 0,
		retiredHurt: 0,
		wicketFall: 0,
		ballsPlayed: 0,
		curOver: []
	};

	if (match.runningInnings === undefined || match.runningInnings === null) {
		match.runningInnings = 0;
	}

	localStorage.setItem("match", JSON.stringify(match));
	if (typeof syncMatchToDb === 'function') {
		syncMatchToDb();
	}

	// ── Tournament vs Single match routing ──
	let isTournament = !!(match.tournament_id) || !!(window._lineupIsTournament);

	if (isTournament) {
		if (track === 0) {
			switchLineupTeam(1);
		} else {
			if (!match.teamLineUp[0] || match.teamLineUp[0].length < 2) {
				alert(`Please select at least 2 players for ${match.teams?.[0] || 'Team A'} first.`);
				switchLineupTeam(0);
				return;
			}
			if (!match.teamLineUp[0].some(p => p && p.isCaptain)) {
				alert(`Please select a Captain (C) for ${match.teams?.[0] || 'Team A'} before continuing.`);
				switchLineupTeam(0);
				return;
			}
			view("openers.html", setDomOpeners);
		}
	} else {
		if (track === 0) {
			view("lineup_1.html", setDomLineUp, 1);
		} else {
			view("openers.html", setDomOpeners);
		}
	}
};
window.confirmModernLineup = confirmModernLineup;

// ═══════════════════════════════════════════════════════════════════
// TOURNAMENT LINEUP: Switch between Team A / Team B tab
// Called from lineup_0.html when user clicks team tab buttons
// ═══════════════════════════════════════════════════════════════════
let switchLineupTeam = window.switchLineupTeam = (track) => {
	window._lineupActiveTrack = track;
	let match = null;
	try { match = JSON.parse(localStorage.getItem("match")); } catch(e) {}
	if (!match) return;

	let team0Name = (match.teams && match.teams[0]) ? match.teams[0] : 'Team A';
	let team1Name = (match.teams && match.teams[1]) ? match.teams[1] : 'Team B';

	// Sync the radio button (CSS .lineup-team-pill handles #146B4A active pill cleanly)
	let radioA = document.getElementById('lineupTeamA');
	let radioB = document.getElementById('lineupTeamB');
	if (radioA) radioA.checked = (track === 0);
	if (radioB) radioB.checked = (track === 1);

	// Update team indicator bar
	let indicatorName = document.getElementById('lineup-team-indicator-name');
	let indicatorStep = document.getElementById('lineup-team-step');
	if (indicatorName) indicatorName.textContent = track === 0 ? team0Name : team1Name;
	if (indicatorStep) indicatorStep.textContent = track === 0 ? '1' : '2';

	// Update Continue button label
	let btnLabel = document.getElementById('lineup0-btn-label');
	if (btnLabel) {
		btnLabel.textContent = (track === 0)
			? 'Continue to ' + team1Name
			: 'Continue to Openers';
	}

	// Reset Registered/Playing XI sub-tabs to 'registered' for newly switched team
	lineupModernState[track].currentTab = 'registered';
	let btnReg = document.getElementById('lineup0-tab-reg');
	let btnXi  = document.getElementById('lineup0-tab-xi');
	if (btnReg) btnReg.className = 'nav-link active rounded-pill py-2 fw-bold';
	if (btnXi)  btnXi.className  = 'nav-link rounded-pill py-2 fw-bold';

	// Clear search box
	let searchBox = document.getElementById('lineup0-search-input');
	if (searchBox) { searchBox.value = ''; lineupModernState[track].search = ''; }

	// Render the newly active team's players
	setDomLineUp(track);
};

let openWizardAddPlayerForLineup = (track) => {
	let match = null;
	try { match = JSON.parse(localStorage.getItem("match") || "{}"); } catch(e){}
	let teamName = (match && match.teams) ? match.teams[track] : `Team ${track + 1}`;
	let teamId = (match && match.teamIds && match.teamIds[track]) ? match.teamIds[track] : null;

	if (typeof window.openQuickAddPlayerModal === 'function') {
		window.openQuickAddPlayerModal({ track: track, teamName: teamName, teamId: teamId });
		return;
	}

	// Dynamic prompt fallback with instant inclusion into squad
	let pName = prompt(`Enter new player name for ${teamName}:`);
	if (!pName || !pName.trim()) return;
	pName = pName.trim();

	let pRole = prompt(`Enter role (Batsman, Bowler, All Rounder, Wicket Keeper):`, "All Rounder");
	pRole = pRole ? pRole.trim() : "All Rounder";

	match.squads = match.squads || [[], []];
	match.squads[track] = match.squads[track] || [];
	let newPlayerObj = {
		name: pName,
		role: pRole,
		profile_image: (typeof window.getUniquePlayerAvatar === 'function') ? window.getUniquePlayerAvatar(pName, pRole) : 'assets/images/avatars/player-default.webp'
	};
	match.squads[track].push(newPlayerObj);

	// Also auto-select into Playing XI if slot open
	let maxPlayers = match.noOfPlayers || 11;
	if (lineupModernState[track].selectedXi.length < maxPlayers) {
		lineupModernState[track].selectedXi.push(newPlayerObj);
	}

	localStorage.setItem("match", JSON.stringify(match));
	renderModernLineupUI(track);
};
window.openWizardAddPlayerForLineup = openWizardAddPlayerForLineup;

let _isSyncingOpeners = false;
let setDomOpeners = () => {
	if (_isSyncingOpeners) return;
	_isSyncingOpeners = true;

	try {
		let match = null;
		try { match = JSON.parse(localStorage.getItem("match")); } catch (e) { }
		if (!match || !match.teams) return;

		// Opener batsman — current batting team (case-insensitive & trimmed)
		let t0 = (match.teams[0] || '').trim().toLowerCase();
		let bTeam = (match.batting || '').trim().toLowerCase();
		let track = (bTeam === t0) ? 0 : 1;
		let fieldTrack = 1 - track;

		if (!match.teamLineUp || !Array.isArray(match.teamLineUp)) {
			match.teamLineUp = [[], []];
		}

		let initCricketPlayer = (p, defaultRole, defaultName) => {
			let name = (typeof p === 'object' ? p.name : p) || defaultName;
			let role = (typeof p === 'object' ? p.role : defaultRole) || defaultRole;
			let img = (typeof p === 'object' ? p.profile_image : '') || '';
			return {
				name: name,
				player_id: p?.player_id || p?.id || null,
				role: role,
				profile_image: img,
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
				wicketTaken: 0
			};
		};

		// Ensure batting team lineup has at least 2 players
		if (!Array.isArray(match.teamLineUp[track]) || match.teamLineUp[track].length === 0) {
			if (match.squads && Array.isArray(match.squads[track]) && match.squads[track].length > 0) {
				match.teamLineUp[track] = match.squads[track].map((p, i) => initCricketPlayer(p, 'Batsman', `Player ${i + 1}`));
			} else {
				let batTeamName = match.batting || match.teams[track] || 'Batting Team';
				match.teamLineUp[track] = [
					initCricketPlayer({}, 'Batsman', `${batTeamName} Opener 1`),
					initCricketPlayer({}, 'Batsman', `${batTeamName} Opener 2`)
				];
			}
			localStorage.setItem("match", JSON.stringify(match));
		}

		// Ensure fielding team lineup has at least 1 bowler
		if (!Array.isArray(match.teamLineUp[fieldTrack]) || match.teamLineUp[fieldTrack].length === 0) {
			if (match.squads && Array.isArray(match.squads[fieldTrack]) && match.squads[fieldTrack].length > 0) {
				match.teamLineUp[fieldTrack] = match.squads[fieldTrack].map((p, i) => initCricketPlayer(p, 'Bowler', `Bowler ${i + 1}`));
			} else {
				let fieldTeamName = match.fielding || match.teams[fieldTrack] || 'Fielding Team';
				match.teamLineUp[fieldTrack] = [
					initCricketPlayer({}, 'Bowler', `${fieldTeamName} Bowler 1`)
				];
			}
			localStorage.setItem("match", JSON.stringify(match));
		}

		// Sync noOfPlayers to current batting team's actual lineup size (handles 2-player tournament teams)
		if (Array.isArray(match.teamLineUp[track]) && match.teamLineUp[track].length >= 2) {
			if (parseInt(match.noOfPlayers, 10) !== match.teamLineUp[track].length) {
				match.noOfPlayers = match.teamLineUp[track].length;
				localStorage.setItem("match", JSON.stringify(match));
			}
		}

		let onStrikeEl = document.querySelector("#onStrike");
		let nonStrikeEl = document.querySelector("#nonStrike");
		let bowlerEl = document.querySelector("#onStrikeBowler");

		// Build batsman list
		let elevenOneOption = "";
		match.teamLineUp[track].forEach((e) => {
			if (e && e.name) elevenOneOption += `<option value="${e.name}">${e.name}</option>`;
		});
		if (onStrikeEl) onStrikeEl.innerHTML = elevenOneOption;

		// Non-striker — pre-select the 2nd player
		let pc = 0;
		let nonStrikeOptions = "";
		match.teamLineUp[track].forEach((e) => {
			if (!e || !e.name) return;
			pc++;
			if (pc === 2) {
				nonStrikeOptions += `<option value="${e.name}" selected>${e.name}</option>`;
			} else {
				nonStrikeOptions += `<option value="${e.name}">${e.name}</option>`;
			}
		});
		if (nonStrikeEl) nonStrikeEl.innerHTML = nonStrikeOptions;

		// Bowler on-strike — from fielding team
		let bowlers = match.teamLineUp[fieldTrack] || [];
		let defaultBowlerName = bowlers.length > 0 ? (bowlers[bowlers.length - 1].name || "") : "";
		let bowlerOptions = "";
		bowlers.forEach((e) => {
			if (!e || !e.name) return;
			if (e.name === defaultBowlerName) {
				bowlerOptions += `<option value="${e.name}" selected>${e.name}</option>`;
			} else {
				bowlerOptions += `<option value="${e.name}">${e.name}</option>`;
			}
		});
		if (bowlerEl) bowlerEl.innerHTML = bowlerOptions;

		// Trigger UI card update if openers.html is active
		if (typeof window.initOpenersUI === 'function') {
			window.initOpenersUI();
		}
	} finally {
		_isSyncingOpeners = false;
	}
};


// set values to localstorage
let matchDetailsSetup = () => {
	// initialization
	let loggedUser = JSON.parse(localStorage.getItem("user") || "{}");
	localStorage.clear();
	if (loggedUser && loggedUser.id) {
		localStorage.setItem("user", JSON.stringify(loggedUser));
	}

	let title = document.querySelector("#matchTitle").value;
	let teamOne = document.querySelector("#teamOne").value;
	let teamTwo = document.querySelector("#teamTwo").value;
	let venue = document.querySelector("#venue").value;
	let startTime = document.querySelector("#startTime").value;

	if (title == "") {
		new bootstrap.Modal(document.querySelector("#error-modal")).show();
		document.querySelector("#error-msg").innerHTML =
			"Match title can't be empty!";
		return;
	} else if (teamOne == "" || teamTwo == "") {
		new bootstrap.Modal(document.querySelector("#error-modal")).show();
		document.querySelector("#error-msg").innerHTML =
			"Team name can't be empty!";
		return;
	} else if (teamOne == teamTwo) {
		new bootstrap.Modal(document.querySelector("#error-modal")).show();
		document.querySelector("#error-msg").innerHTML =
			"Team name can't be the same!";
		return;
	} else if (venue == "") {
		new bootstrap.Modal(document.querySelector("#error-modal")).show();
		document.querySelector("#error-msg").innerHTML =
			"Match venue can't be empty!";
		return;
	} else if (startTime == "") {
		new bootstrap.Modal(document.querySelector("#error-modal")).show();
		document.querySelector("#error-msg").innerHTML =
			"Match start time can't be empty!";
		return;
	}

	match = {
		title: title.trim(),
		teams: [teamOne.trim(), teamTwo.trim()],
		venue: venue.trim(),
		startTime: startTime.trim(),
		matchUuid: 'match_' + Date.now() + '_' + Math.random().toString(36).substr(2, 9),
		dbMatchId: 0,
		created_by: loggedUser.id ? parseInt(loggedUser.id) : null,
		primary_scorer_id: loggedUser.id ? parseInt(loggedUser.id) : null,
		assistant_scorer_ids: ""
	};

	localStorage.setItem("match", JSON.stringify(match));
	syncMatchToDb();
	view("toss.html", setDomToss);
};

let tossOverAndPlay = window.tossOverAndPlay = () => {
	try {
		let match = null;
		try { match = JSON.parse(localStorage.getItem("match")); } catch(e) {}
		if (!match) match = {};
		if (!match.teams || !Array.isArray(match.teams) || match.teams.length < 2) {
			match.teams = [match.team1 || 'Team 1', match.team2 || 'Team 2'];
		}

		let tNamesEl = document.querySelector("#teamNames");
		let tDecisionEl = document.querySelector("#tossDecision");
		let oversEl = document.querySelector("#overs");
		let playersEl = document.querySelector("#players");
		let tdOversEl = document.querySelector("#toss-overs-display");
		let tdPlayersEl = document.querySelector("#toss-players-display");

		let rawTossWinner = (tNamesEl && tNamesEl.value) ? tNamesEl.value.trim() : "";
		// Check visual card state if hidden select was empty
		if (!rawTossWinner) {
			let c2 = document.getElementById("toss-card-team2");
			if (c2 && c2.classList.contains("selected")) {
				rawTossWinner = match.teams[1];
			} else {
				rawTossWinner = match.teams[0];
			}
		}
		if (rawTossWinner !== match.teams[0] && rawTossWinner !== match.teams[1]) {
			rawTossWinner = match.teams[0];
		}

		let rawTossDecision = (tDecisionEl && tDecisionEl.value) ? tDecisionEl.value.trim() : "";
		if (!rawTossDecision) {
			let bowlCard = document.getElementById("action-bowl");
			if (bowlCard && bowlCard.classList.contains("selected")) {
				rawTossDecision = "field";
			} else {
				rawTossDecision = "bat";
			}
		}

		match.tossWonBy = rawTossWinner;
		match.tossDecision = rawTossDecision;

		if (match.tossWonBy === match.teams[0]) {
			match.tossLostBy = match.teams[1];
		} else {
			match.tossLostBy = match.teams[0];
		}

		if (match.tossDecision === "bat") {
			match.batting = match.tossWonBy;
			match.fielding = match.tossLostBy;
			match.firstBat = match.tossWonBy;
			match.secondBat = match.tossLostBy;
		} else {
			match.batting = match.tossLostBy;
			match.fielding = match.tossWonBy;
			match.firstBat = match.tossLostBy;
			match.secondBat = match.tossWonBy;
		}

		let oversVal = (tdOversEl && tdOversEl.value) ? tdOversEl.value : (oversEl && oversEl.value ? oversEl.value : (match.noOfOvers || 5));
		let playersVal = (tdPlayersEl && tdPlayersEl.value) ? tdPlayersEl.value : (playersEl && playersEl.value ? playersEl.value : (match.noOfPlayers || 11));

		let activeBatIdx = (match.batting === match.teams[1]) ? 1 : 0;
		let activeLineupLen = (Array.isArray(match.teamLineUp) && Array.isArray(match.teamLineUp[activeBatIdx])) ? match.teamLineUp[activeBatIdx].length : 0;
		match.noOfOvers = parseInt(oversVal) || 5;
		match.noOfPlayers = activeLineupLen >= 2 ? activeLineupLen : (parseInt(playersVal) || 11);

		if (!match.teamLineUp || !Array.isArray(match.teamLineUp) || match.teamLineUp.length < 2) {
			match.teamLineUp = [[], []];
		}
		if (!match.teamScoreboard || !Array.isArray(match.teamScoreboard) || match.teamScoreboard.length < 2) {
			match.teamScoreboard = [[], []];
		}

		// Update match status to running as toss is completed
		match.status = 'running';
		match.runningInnings = 0;

		localStorage.setItem("match", JSON.stringify(match));
		if (typeof syncMatchToDb === 'function') {
			syncMatchToDb();
		}
		let hasLineUp0 = match.teamLineUp && match.teamLineUp[0] && match.teamLineUp[0].length > 0;
		let hasLineUp1 = match.teamLineUp && match.teamLineUp[1] && match.teamLineUp[1].length > 0;
		if (hasLineUp0 && hasLineUp1) {
			view("openers.html", setDomOpeners);
		} else {
			view("lineup_0.html", setDomLineUp, 0);
		}
	} catch(err) {
		console.error("Error in tossOverAndPlay:", err);
		let hasLineUp0 = match.teamLineUp && match.teamLineUp[0] && match.teamLineUp[0].length > 0;
		let hasLineUp1 = match.teamLineUp && match.teamLineUp[1] && match.teamLineUp[1].length > 0;
		if (hasLineUp0 && hasLineUp1) {
			view("openers.html", setDomOpeners);
		} else {
			view("lineup_0.html", setDomLineUp, 0);
		}
	}
};

let lineUpSetup = (track) => {
	let match = JSON.parse(localStorage.getItem("match"));

	let currentPlayers = [];
	for (let i = 0; i < match.noOfPlayers; i++) {
		let val = document.querySelector(`#name_team${track}-${i + 1}`).value.trim();
		if (val == "") {
			new bootstrap.Modal(document.querySelector("#error-modal")).show();
			document.querySelector("#error-msg").innerHTML = "Player name cannot be empty (Player " + (i + 1) + ")!";
			return;
		}
		// Check duplicate within the same team
		let lowerVal = val.toLowerCase();
		if (currentPlayers.some(p => p.toLowerCase() === lowerVal)) {
			new bootstrap.Modal(document.querySelector("#error-modal")).show();
			document.querySelector("#error-msg").innerHTML = `Player "${val}" is added multiple times in this team!`;
			return;
		}
		currentPlayers.push(val);
	}

	// Universal Cricket Rule: 1 Player cannot play for both teams in the same match
	if (track == 1 && match.teamLineUp && match.teamLineUp[0] && match.teamLineUp[0].length > 0) {
		let teamOnePlayers = match.teamLineUp[0].map(p => (p.name || '').trim().toLowerCase());
		for (let i = 0; i < currentPlayers.length; i++) {
			let pName = currentPlayers[i];
			if (teamOnePlayers.includes(pName.toLowerCase())) {
				new bootstrap.Modal(document.querySelector("#error-modal")).show();
				document.querySelector("#error-msg").innerHTML = `Rule Violation: Player "${pName}" is already playing in ${match.teams[0]}! A player cannot play for both teams in the same match.`;
				return;
			}
		}
	}

	match.teamLineUp[track] = []; // Clear and re-populate
	for (let i = 0; i < match.noOfPlayers; i++) {
		match.teamLineUp[track].push({
			name: document.querySelector(`#name_team${track}-${i + 1}`).value,
			role: document.querySelector(`#role_team${track}-${i + 1}`).value,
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
		});
	}

	match.teamScoreboard[track] = {
		runsFromBat: 0,
		runsFromExtras: 0,
		totalRunScored: 0,
		retiredHurt: 0,
		wicketFall: 0,
		ballsPlayed: 0,
		curOver: [],
	};
	match.runningInnings = 0;

	localStorage.setItem("match", JSON.stringify(match));
	syncMatchToDb();
	if (track == 0) {
		view("lineup_1.html", setDomLineUp, 1);
	} else {
		view("openers.html", setDomOpeners);
	}
};

let openersSetup = () => {
	let match = JSON.parse(localStorage.getItem("match"));
	if (!match || !match.teams || !match.teamLineUp) {
		alert("No active match setup found. Please start a match from Match Wizard.");
		if (typeof window.newMatch === 'function') window.newMatch();
		return;
	}
	let track = match.batting == match.teams[0] ? 0 : 1;

	let onStrikeBatsman = document.querySelector("#onStrike") ? document.querySelector("#onStrike").value : "";
	let nonStrikeBatsman = document.querySelector("#nonStrike") ? document.querySelector("#nonStrike").value : "";
	let onStrikeBowler = document.querySelector("#onStrikeBowler") ? document.querySelector("#onStrikeBowler").value : "";

	if (!onStrikeBatsman || !nonStrikeBatsman || !onStrikeBowler) {
		alert("Please select both opening batsmen and an opening bowler before starting.");
		return;
	}

	if (onStrikeBatsman == nonStrikeBatsman) {
		new bootstrap.Modal(document.querySelector("#error-modal")).show();
		document.querySelector("#error-msg").innerHTML =
			"Choose different batsmen for both ends";
		return;
	}

	match.onStrikeBatsman = onStrikeBatsman;
	match.nonStrikeBatsman = nonStrikeBatsman;
	match.onStrikeBowler = onStrikeBowler;

	if (match.runningInnings !== 1) {
		match.runningInnings = 0;
	}

	// Safety: ensure scoreboard objects are fully initialised for both innings
	let ensureScoreboard = (t) => {
		if (!match.teamScoreboard[t]) {
			match.teamScoreboard[t] = {};
		}
		let sb = match.teamScoreboard[t];
		if (sb.runsFromBat === undefined)       sb.runsFromBat = 0;
		if (sb.runsFromExtras === undefined)     sb.runsFromExtras = 0;
		if (sb.totalRunScored === undefined)     sb.totalRunScored = 0;
		if (sb.retiredHurt === undefined)        sb.retiredHurt = 0;
		if (sb.wicketFall === undefined)         sb.wicketFall = 0;
		if (sb.ballsPlayed === undefined)        sb.ballsPlayed = 0;
		if (!sb.curOver)                         sb.curOver = [];
		if (!sb.completedOversRuns)              sb.completedOversRuns = [];
		if (sb.noOfBatsmanBatted === undefined)  sb.noOfBatsmanBatted = 0;
		if (sb.noOfBowlerBowled === undefined)   sb.noOfBowlerBowled = 0;
		if (!sb.currentPartnership)              sb.currentPartnership = { runs: 0, balls: 0, batsmen: [] };
		if (!sb.partnerships)                    sb.partnerships = [];
	};
	ensureScoreboard(track);
	ensureScoreboard(1 - track);

	if (!match.teamSubstitutes) {
		match.teamSubstitutes = [[], []];
	}

	// Ensure all players in both lineups have all required cricket stats fields initialized
	[track, 1 - track].forEach(t => {
		if (Array.isArray(match.teamLineUp[t])) {
			match.teamLineUp[t].forEach(p => {
				if (!p) return;
				if (p.runScored === undefined) p.runScored = 0;
				if (p.ballFaced === undefined) p.ballFaced = 0;
				if (p.ballDotted === undefined) p.ballDotted = 0;
				if (p.fourHitted === undefined) p.fourHitted = 0;
				if (p.sixHitted === undefined) p.sixHitted = 0;
				if (p.hasBatted === undefined) p.hasBatted = false;
				if (p.status === undefined) p.status = "yet to bat";
				if (p.gotOut === undefined) p.gotOut = false;
				if (p.gotRetiredHurt === undefined) p.gotRetiredHurt = false;
				if (p.ballBowled === undefined) p.ballBowled = 0;
				if (p.runGiven === undefined) p.runGiven = 0;
				if (p.dotGiven === undefined) p.dotGiven = 0;
				if (p.maidenGiven === undefined) p.maidenGiven = 0;
				if (p.fourConsidered === undefined) p.fourConsidered = 0;
				if (p.sixConsidered === undefined) p.sixConsidered = 0;
				if (p.wideGiven === undefined) p.wideGiven = 0;
				if (p.noBallGiven === undefined) p.noBallGiven = 0;
				if (p.wicketTaken === undefined) p.wicketTaken = 0;
				if (p.hasBowled === undefined) p.hasBowled = false;
			});
		}
	});

	let batsmanId1 = match.teamLineUp[track].findIndex(
		(playerObj) => playerObj.name == match.onStrikeBatsman
	);
	let batsmanId2 = match.teamLineUp[track].findIndex(
		(playerObj) => playerObj.name == match.nonStrikeBatsman
	);
	let bowlerId = match.teamLineUp[1 - track].findIndex(
		(playerObj) => playerObj.name == match.onStrikeBowler
	);

	match.teamLineUp[track][batsmanId1].hasBatted = true;
	match.teamLineUp[track][batsmanId1].batPosition = 1;
	match.teamLineUp[track][batsmanId1].status = "not out";

	match.teamLineUp[track][batsmanId2].hasBatted = true;
	match.teamLineUp[track][batsmanId2].batPosition = 2;
	match.teamLineUp[track][batsmanId2].status = "not out";
	match.teamScoreboard[track].noOfBatsmanBatted = 2;

	match.teamLineUp[1 - track][bowlerId].hasBowled = true;
	match.teamLineUp[1 - track][bowlerId].bowlPosition = 1;
	match.teamScoreboard[1 - track].noOfBowlerBowled = 1;

	// Set initial partnership
	match.teamScoreboard[track].currentPartnership = {
		runs: 0,
		balls: 0,
		batsmen: [onStrikeBatsman, nonStrikeBatsman]
	};

	localStorage.setItem("match", JSON.stringify(match));
	syncMatchToDb();
	document.querySelector(
		"#main-container"
	).innerHTML = `<div class="m-5 fw-bold">Processing...</div>`;
	view("play.html", loadScoreBoardAdditional);
	setTimeout(() => {
		let counters = document.querySelectorAll(".score-counter");
		if (counters && counters.length > 0 && counters[0].classList.contains("d-none")) {
			for (let yy of counters) {
				yy.classList.remove("d-none");
			}
		}
	}, 1000);
};


let newMatch = () => {
	let match = JSON.parse(localStorage.getItem("match"));
	if (!match) {
		// no match running, go to match details setup
		view("create_match_wizard.html", initWizard);
		return;
	}
	// a match is already running, so confirm before start a new one
	new bootstrap.Modal(document.querySelector("#new-match-modal")).show();
	document.querySelector("#new-match-btn").onclick = () => {
		// Clear match and keep user session
		let userStr = localStorage.getItem("user");
		localStorage.clear();
		if (userStr) localStorage.setItem("user", userStr);
		
		view("create_match_wizard.html", initWizard);
	};
};

let showHideRuns = () => {
	document.querySelector("#fiveRun").classList.toggle("d-none");
	document.querySelector("#sevenRun").classList.toggle("d-none");
};

// ── Export all setup functions to global window for inline onclick & cross-script calls ──
window.setDomToss = setDomToss;
window.setDomLineUp = setDomLineUp;
window.setDomOpeners = setDomOpeners;
window.matchDetailsSetup = matchDetailsSetup;
window.tossOverAndPlay = tossOverAndPlay;
window.chooseLineUp = typeof chooseLineUp !== 'undefined' ? chooseLineUp : null;
window.lineUpSetup = lineUpSetup;
window.openersSetup = openersSetup;
window.newMatch = newMatch;
window.showHideRuns = showHideRuns;
