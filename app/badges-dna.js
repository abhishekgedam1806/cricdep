// CricketDep Player DNA (Style Tags), Match Awards, Career Milestones & Mini Player Card (Cricket App UI/UX)
(function () {
	if (typeof window.activeTeamId === 'undefined') window.activeTeamId = null;
	// Fix SPA refresh when URL uses ?v=tournament_view&p=20 (or p="20") without unquoted &id=
	try {
		const sp = new URLSearchParams(window.location.search);
		const v = (sp.get('v') || '').toLowerCase();
		if (v === 'tournament_view' && sp.get('enroll') === '1') {
			window._cdEnrollInvite = true;
		}
		let p = sp.get('p');
		if (p) {
			try {
				const parsed = JSON.parse(p);
				// Scorecard routes can carry the match ID and innings in a structured parameter.
				p = v === 'scorecard' && parsed && typeof parsed === 'object' ? '' : String(parsed);
			} catch (e) { p = p.replace(/^["']|["']$/g, ''); }
		}
		if ((v === 'tournament_view' || v === 'team_view' || v === 'scorecard') && p) {
			if (v === 'team_view') window.activeTeamId = p;
			if (v === 'tournament_view' && (sp.get('tab') || '').toLowerCase() === 'info') {
				sp.set('tab', 'matches');
			}
			const curId = sp.get('id') || '';
			if (!curId || /^["']/.test(curId) || sp.get('p') !== p || (v === 'tournament_view' && sp.get('tab') === 'matches')) {
				sp.set('p', p);
				sp.set('id', p);
				history.replaceState(history.state, '', window.location.pathname + '?' + sp.toString() + window.location.hash);
			}
			if (v === 'team_view') {
				window.addEventListener('DOMContentLoaded', () => {
					setTimeout(() => {
						if (!document.getElementById('tv-team-name') && typeof window.viewTeamDetail === 'function') {
							window.viewTeamDetail(p);
						}
					}, 30);
				});
			}
		}
	} catch (e) { }
	window.computePlayerStyleTags = function (player) {
		if (!player) return { batter: null, bowler: null, eligible_matches: 0 };
		if (player.style_tags && (player.style_tags.batter !== undefined || player.style_tags.bowler !== undefined)) {
			return player.style_tags;
		}
		const matches = Math.max(parseInt(player.bat_matches, 10) || 0, parseInt(player.bat_innings, 10) || 0);
		const inns = parseInt(player.bat_innings, 10) || 0;
		const notOuts = parseInt(player.bat_notouts, 10) || 0;
		const runs = parseInt(player.bat_runs, 10) || 0;
		const balls = parseInt(player.bat_balls, 10) || 0;
		const fours = parseInt(player.bat_fours, 10) || 0;
		const sixes = parseInt(player.bat_sixes, 10) || 0;
		const bowlWkts = parseInt(player.bowl_wickets, 10) || 0;
		const bowlBalls = parseInt(player.bowl_balls, 10) || 0;
		const bowlRuns = parseInt(player.bowl_runs, 10) || 0;

		let batter = null;
		if (matches >= 3 && balls > 0) {
			const sr = (runs / balls) * 100;
			const boundaryPct = runs > 0 ? (((fours * 4) + (sixes * 6)) / runs) * 100 : 0;
			const outs = Math.max(0, inns - notOuts);
			const avg = outs > 0 ? (runs / outs) : runs;
			if (sr >= 165 && (sixes >= 5 || boundaryPct >= 55)) {
				batter = { key: 'game_dominator', label: 'Game Dominator', icon: 'fa-bolt', color: '#DC2626', bg: '#FEE2E2', desc: 'High strike rate se match ka momentum badalne wala' };
			} else if (sr >= 145 || boundaryPct >= 60) {
				batter = { key: 'power_striker', label: 'Power Striker', icon: 'fa-fire', color: '#EA580C', bg: '#FFEDD5', desc: 'Zyada boundaries aur sixes maarne wala' };
			} else if (sr >= 120 && avg >= 25) {
				batter = { key: 'stroke_maker', label: 'Stroke Maker', icon: 'fa-wand-magic-sparkles', color: '#2563EB', bg: '#DBEAFE', desc: 'Timing aur placement se runs banane wala' };
			} else if (sr >= 95) {
				batter = { key: 'run_builder', label: 'Run Builder', icon: 'fa-chart-line', color: '#059669', bg: '#D1FAE5', desc: 'Consistently singles, doubles aur runs banane wala' };
			} else {
				batter = { key: 'anchor', label: 'Anchor', icon: 'fa-anchor', color: '#4F46E5', bg: '#E0E7FF', desc: 'Wicket sambhal kar innings build karne wala' };
			}
		}

		let bowler = null;
		if (bowlBalls >= 18) {
			const econ = bowlRuns / (bowlBalls / 6);
			const bowlSr = bowlWkts > 0 ? (bowlBalls / bowlWkts) : 999;
			if (bowlWkts >= 5 && econ <= 7.5 && bowlSr <= 18) {
				bowler = { key: 'strike_leader', label: 'Strike Leader', icon: 'fa-crown', color: '#7C3AED', bg: '#EDE9FE', desc: 'Team ka leading wicket-taking bowler' };
			} else if (econ <= 6.8) {
				bowler = { key: 'run_controller', label: 'Run Controller', icon: 'fa-shield-halved', color: '#006837', bg: '#CCFBF1', desc: 'Kam runs dene wala disciplined bowler' };
			} else if (bowlWkts >= 3 && bowlSr <= 20) {
				bowler = { key: 'wicket_hunter', label: 'Wicket Hunter', icon: 'fa-crosshairs', color: '#E11D48', bg: '#FFE4E6', desc: 'Wickets lene ke liye attacking bowler' };
			} else {
				bowler = { key: 'rising_talent', label: 'Rising Talent', icon: 'fa-seedling', color: '#D97706', bg: '#FEF3C7', desc: 'Potential dikhane wala bowler' };
			}
		}
		return { batter, bowler, eligible_matches: matches };
	};

	window.renderCricketStyleLine = function (player, mode = 'row') {
		const tags = window.computePlayerStyleTags(player);
		const parts = [];
		if (tags.batter) {
			const batColor = mode === 'card' ? '#FB923C' : '#EA580C';
			parts.push(`<span title="${tags.batter.desc}" style="color:${batColor};font-weight:800;">${tags.batter.label}</span>`);
		}
		if (tags.bowler) {
			const bowlColor = mode === 'card' ? '#38BDF8' : '#006837';
			parts.push(`<span title="${tags.bowler.desc}" style="color:${bowlColor};font-weight:800;">${tags.bowler.label}</span>`);
		}
		if (parts.length === 0) return '';
		const sepColor = mode === 'card' ? 'rgba(255,255,255,0.6)' : '#94A3B8';
		const sep = `<span style="color:${sepColor};margin:0 5px;">•</span>`;
		if (mode === 'card') {
			return `<div style="font-size:15.5px;font-style:italic;letter-spacing:0.3px;text-shadow:0 2px 10px rgba(0,0,0,0.85);">${parts.join(sep)}</div>`;
		}
		if (mode === 'hero') {
			return `<div style="font-size:13.5px;font-weight:800;letter-spacing:0.2px;">${parts.join(sep)}</div>`;
		}
		return `<div style="font-size:11px;line-height:1.25;margin-top:2px;">${parts.join(sep)}</div>`;
	};

	window.openMiniPlayerCard = function (playerId, playerName = '') {
		let modalEl = document.getElementById('cricketdep-mini-player-modal');
		if (!modalEl) {
			modalEl = document.createElement('div');
			modalEl.id = 'cricketdep-mini-player-modal';
			modalEl.style.cssText = 'position:fixed;inset:0;z-index:10550;background:rgba(15,23,42,0.75);backdrop-filter:blur(4px);display:none;align-items:center;justify-content:center;padding:16px;';
			modalEl.addEventListener('click', (e) => {
				if (e.target === modalEl) modalEl.style.display = 'none';
			});
			document.body.appendChild(modalEl);
		}
		modalEl.innerHTML = `<div style="width:100%;max-width:345px;background:#fff;border-radius:18px;overflow:hidden;box-shadow:0 24px 60px rgba(0,0,0,0.45);text-align:center;padding:44px 20px;"><i class="fas fa-spinner fa-spin fa-2x text-danger mb-2"></i><div class="small text-muted fw-semibold">Loading Player Card...</div></div>`;
		modalEl.style.display = 'flex';

		const query = playerId ? `id=${encodeURIComponent(playerId)}` : `name=${encodeURIComponent(playerName)}`;
		fetch(`app/api.php?action=get_player_profile&${query}&_t=${Date.now()}`)
			.then(r => r.json())
			.then(res => {
				if (!res || res.status !== 'success' || !res.player) {
					modalEl.style.display = 'none';
					if (typeof window.viewCareerProfile === 'function') window.viewCareerProfile(playerId, playerName);
					return;
				}
				const p = res.player;
				const pid = parseInt(p.id, 10) || 0;
				const hasImg = p.profile_image && String(p.profile_image).trim() !== '';
				const fallbackAvatar = (typeof window.getUniquePlayerAvatar === 'function')
					? window.getUniquePlayerAvatar(p.name, p.cricket_role || 'Batsman')
					: 'assets/images/avatars/avatar_batsman.png?v=4';
				const cardImg = (typeof window.cricResolvePlayerAvatar === 'function')
					? window.cricResolvePlayerAvatar(p.profile_image, fallbackAvatar)
					: (hasImg ? String(p.profile_image).trim() : fallbackAvatar);
				const escCardAttr = (val) => String(val ?? '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
				const styleHtml = window.renderCricketStyleLine(p, 'card');
				const matches = Math.max(parseInt(p.bat_matches, 10) || 0, parseInt(p.bat_innings, 10) || 0);
				const runs = parseInt(p.bat_runs, 10) || 0;
				const balls = parseInt(p.bat_balls, 10) || 0;
				const wkts = parseInt(p.bowl_wickets, 10) || 0;
				const highest = parseInt(p.bat_highest, 10) || 0;
				const sr = balls > 0 ? ((runs / balls) * 100).toFixed(1) : '0.0';
				const bestW = parseInt(p.bowl_best_w, 10) || 0;
				const bestR = parseInt(p.bowl_best_r, 10) || 0;
				const awardsCnt = Array.isArray(p.match_awards) ? p.match_awards.length : 0;
				const safeName = String(p.name || '').replace(/'/g, "\\'");

				modalEl.innerHTML = `
					<div style="width:100%;max-width:360px;background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 24px 64px rgba(11,11,11,0.42);position:relative;animation:fadeIn 0.18s ease;">
						<div style="position:relative;height:230px;background:radial-gradient(circle at 50% 30%,#006837 0%,#0B0B0B 88%);overflow:hidden;">
							<img src="${escCardAttr(cardImg)}" alt="${escCardAttr(p.name)}" onerror="this.onerror=null;this.src='assets/images/avatars/avatar_batsman.png?v=4';" style="width:100%;height:100%;object-fit:cover;object-position:center 20%;display:block;">
							${awardsCnt > 0 ? `<span style="position:absolute;top:12px;left:12px;display:inline-flex;align-items:center;gap:5px;padding:4px 10px;border-radius:999px;background:rgba(11,11,11,0.72);border:1px solid rgba(203,142,64,0.65);color:#F3C684;font-size:12px;font-weight:700;backdrop-filter:blur(4px);"><i class="fas fa-award" aria-hidden="true"></i><span>${awardsCnt} Award${awardsCnt > 1 ? 's' : ''}</span></span>` : ''}
							<div style="position:absolute;top:10px;right:10px;display:flex;align-items:center;gap:8px;">
								<button type="button" title="Share profile" aria-label="Share profile" onclick="navigator.clipboard && navigator.clipboard.writeText(window.location.origin + '/?v=profile&id=${pid}');this.innerHTML='<i class=\\'fas fa-check\\' style=\\'font-size:13px;color:#5EEAD4;\\'></i>'" style="width:36px;height:36px;border-radius:50%;border:1px solid rgba(255,255,255,0.35);background:rgba(11,11,11,0.62);color:#fff;display:flex;align-items:center;justify-content:center;cursor:pointer;backdrop-filter:blur(4px);"><i class="fas fa-share-nodes" style="font-size:13px;"></i></button>
								<button type="button" aria-label="Close" onclick="document.getElementById('cricketdep-mini-player-modal').style.display='none'" style="width:36px;height:36px;border-radius:50%;border:1px solid rgba(255,255,255,0.35);background:rgba(11,11,11,0.62);color:#fff;display:flex;align-items:center;justify-content:center;cursor:pointer;font-size:14px;backdrop-filter:blur(4px);"><i class="fas fa-times"></i></button>
							</div>
							<div style="position:absolute;left:0;right:0;bottom:0;padding:34px 16px 12px;background:linear-gradient(to top,rgba(11,11,11,0.92) 0%,rgba(11,11,11,0.45) 60%,transparent 100%);text-align:center;">
								${styleHtml || `<div style="font-size:12px;color:rgba(255,255,255,0.82);font-weight:600;">${p.cricket_role || 'Cricketer'}</div>`}
							</div>
						</div>
						<div style="padding:16px 16px 14px;text-align:center;">
							<div style="font-size:20px;font-weight:700;color:#0B0B0B;line-height:1.25;">${p.name}</div>
							<div style="font-size:12px;color:#64748B;margin-top:4px;line-height:1.35;">${[p.city, p.cricket_role || 'All Rounder', p.batting_style].filter(Boolean).join(' · ')}</div>
							<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-top:14px;">
								<div style="background:#F8FAFC;border:1px solid #E4E6E8;border-radius:12px;padding:10px 6px;">
									<div style="font-size:18px;font-weight:700;color:#0B0B0B;line-height:1.1;font-variant-numeric:tabular-nums;">${matches}</div>
									<div style="font-size:12px;font-weight:600;color:#64748B;margin-top:4px;">Matches</div>
								</div>
								<div style="background:#F8FAFC;border:1px solid #E4E6E8;border-radius:12px;padding:10px 6px;">
									<div style="font-size:18px;font-weight:700;color:#006837;line-height:1.1;font-variant-numeric:tabular-nums;">${runs}</div>
									<div style="font-size:12px;font-weight:600;color:#64748B;margin-top:4px;">Runs</div>
								</div>
								<div style="background:#F8FAFC;border:1px solid #E4E6E8;border-radius:12px;padding:10px 6px;">
									<div style="font-size:18px;font-weight:700;color:#0B0B0B;line-height:1.1;font-variant-numeric:tabular-nums;">${wkts}</div>
									<div style="font-size:12px;font-weight:600;color:#64748B;margin-top:4px;">Wickets</div>
								</div>
							</div>
							<div style="display:flex;justify-content:center;flex-wrap:wrap;gap:6px 10px;margin-top:12px;font-size:12px;color:#475569;font-weight:500;font-variant-numeric:tabular-nums;">
								<span>Best: <strong style="color:#0B0B0B;">${highest}</strong></span>
								<span aria-hidden="true">·</span>
								<span>SR: <strong style="color:#0B0B0B;">${sr}</strong></span>
								<span aria-hidden="true">·</span>
								<span>Bowl Best: <strong style="color:#0B0B0B;">${bestW}/${bestR}</strong></span>
							</div>
						</div>
						<div style="display:grid;grid-template-columns:1fr 1.3fr;gap:10px;padding:12px 16px 16px;border-top:1px solid #E4E6E8;background:#FFFFFF;">
							<button type="button" onclick="document.getElementById('cricketdep-mini-player-modal').style.display='none';viewCareerProfile(${pid}, '${safeName}')" style="min-height:44px;border:1px solid #CBD5E1;border-radius:10px;background:#FFFFFF;color:#0B0B0B;font-size:13px;font-weight:700;padding:8px 10px;cursor:pointer;">View profile</button>
							<button type="button" onclick="document.getElementById('cricketdep-mini-player-modal').style.display='none';window._openProfileBadgesAfterLoad=true;viewCareerProfile(${pid}, '${safeName}')" style="min-height:44px;border:0;border-radius:10px;background:#006837;color:#FFFFFF;font-size:13px;font-weight:700;padding:8px 12px;display:inline-flex;align-items:center;justify-content:center;gap:6px;cursor:pointer;"><i class="fas fa-award" aria-hidden="true"></i><span>Achievements &amp; DNA</span></button>
						</div>
					</div>`;
			})
			.catch(() => {
				modalEl.style.display = 'none';
				if (typeof window.viewCareerProfile === 'function') window.viewCareerProfile(playerId, playerName);
			});
	};

	window.renderProfileBadgesSection = function (player) {
		if (!player) return;
		const dashStyleSig = document.getElementById("dash-style-signature");
		if (dashStyleSig) {
			const sigHtml = window.renderCricketStyleLine(player, 'hero');
			dashStyleSig.innerHTML = sigHtml;
			dashStyleSig.classList.toggle("d-none", !sigHtml);
		}
		const container = document.getElementById("profile-badges-container");
		if (!container) return;

		const matches = Math.max(parseInt(player.bat_matches, 10) || 0, parseInt(player.bat_innings, 10) || 0);
		const runs = parseInt(player.bat_runs, 10) || 0;
		const balls = parseInt(player.bat_balls, 10) || 0;
		const fours = parseInt(player.bat_fours, 10) || 0;
		const sixes = parseInt(player.bat_sixes, 10) || 0;
		const highest = parseInt(player.bat_highest, 10) || 0;
		const fifties = parseInt(player.bat_fifties, 10) || 0;
		const hundreds = parseInt(player.bat_hundreds, 10) || 0;
		const sr = balls > 0 ? (runs / balls) * 100 : (parseFloat(player.bat_sr) || 0);
		const boundaryPct = runs > 0 ? Math.round((((fours * 4) + (sixes * 6)) / runs) * 100) : 0;
		const wkts = parseInt(player.bowl_wickets, 10) || 0;
		const bowlBalls = parseInt(player.bowl_balls, 10) || 0;
		const bowlRuns = parseInt(player.bowl_runs, 10) || 0;
		const maidens = parseInt(player.bowl_maidens, 10) || 0;
		const bestW = parseInt(player.bowl_best_w, 10) || 0;
		const econ = bowlBalls > 0 ? (bowlRuns / (bowlBalls / 6)) : 0;
		const styleTags = window.computePlayerStyleTags(player);
		const unlockedAwards = Array.isArray(player.match_awards) ? player.match_awards : [];
		const awardMap = {};
		unlockedAwards.forEach(aw => {
			if (!awardMap[aw.badge_key]) awardMap[aw.badge_key] = [];
			awardMap[aw.badge_key].push(aw);
		});

		const categories = [
			{
				id: "runs", title: "Runs", sub: "RUNS", kind: "bat", cur: runs, unit: "runs",
				items: [
					{ code: "10", target: 10, label: "First 10", desc: "Score 10+ total runs", unlocked: runs >= 10 },
					{ code: "100", target: 100, label: "Century Maker", desc: "Score 100+ total runs", unlocked: runs >= 100 },
					{ code: "500", target: 500, label: "Fine 500", desc: "Score 500+ total runs", unlocked: runs >= 500 },
					{ code: "1,000", target: 1000, label: "1K Club", desc: "Score 1000+ total runs", unlocked: runs >= 1000 },
					{ code: "1,500", target: 1500, label: "Run Machine", desc: "Score 1500+ total runs", unlocked: runs >= 1500 },
					{ code: "2,000", target: 2000, label: "2K Legend", desc: "Score 2000+ total runs", unlocked: runs >= 2000 }
				]
			},
			{
				id: "fours", title: "4s", sub: "FOURS", kind: "bat", cur: fours, unit: "fours",
				items: [
					{ code: "20", target: 20, label: "Boundary Spark", desc: "Hit 20+ career fours", unlocked: fours >= 20 },
					{ code: "50", target: 50, label: "Smooth Striker", desc: "Hit 50+ career fours", unlocked: fours >= 50 },
					{ code: "70", target: 70, label: "Four Hunter", desc: "Hit 70+ career fours", unlocked: fours >= 70 },
					{ code: "100", target: 100, label: "100 Fours", desc: "Hit 100+ career fours", unlocked: fours >= 100 },
					{ code: "125", target: 125, label: "Boundary King", desc: "Hit 125+ career fours", unlocked: fours >= 125 }
				]
			},
			{
				id: "sixes", title: "6s", sub: "SIXES", kind: "bat", cur: sixes, unit: "sixes",
				items: [
					{ code: "20", target: 20, label: "Power Hitter", desc: "Hit 20+ career sixes", unlocked: sixes >= 20 },
					{ code: "50", target: 50, label: "Sixer Machine", desc: "Hit 50+ career sixes", unlocked: sixes >= 50 },
					{ code: "70", target: 70, label: "Crowd Pleaser", desc: "Hit 70+ career sixes", unlocked: sixes >= 70 },
					{ code: "100", target: 100, label: "100 Sixes", desc: "Hit 100+ career sixes", unlocked: sixes >= 100 },
					{ code: "125", target: 125, label: "Maximum King", desc: "Hit 125+ career sixes", unlocked: sixes >= 125 }
				]
			},
			{
				id: "individual", title: "Individual Achievements", sub: "SPECIAL", kind: "bat", cur: highest, unit: "best",
				items: [
					{ code: "30+", target: 30, label: "Cool Thirty", desc: "Score 30+ in an innings", unlocked: highest >= 30 },
					{ code: "50", target: 50, label: "Nifty Fifty", desc: "Score a half century (50+)", unlocked: fifties >= 1 || highest >= 50 },
					{ code: "100", target: 100, label: "The Centurion", desc: "Score a century (100+)", unlocked: hundreds >= 1 || highest >= 100 },
					{ code: "50*", target: 50, label: "Fastest Fifty", desc: "50+ runs with SR 180+", unlocked: (fifties >= 1 || highest >= 50) && sr >= 180 },
					{ code: "200", target: 200, label: "Gayle Storm", desc: "20+ runs with SR 200+", unlocked: runs >= 20 && sr >= 200 }
				]
			},
			{
				id: "wickets", title: "Wickets", sub: "WKTS", kind: "bowl", cur: wkts, unit: "wkts",
				items: [
					{ code: "10", target: 10, label: "First 10 Wkts", desc: "Take 10+ career wickets", unlocked: wkts >= 10 },
					{ code: "25", target: 25, label: "Strike Bowler", desc: "Take 25+ career wickets", unlocked: wkts >= 25 },
					{ code: "50", target: 50, label: "50 Wickets", desc: "Take 50+ career wickets", unlocked: wkts >= 50 },
					{ code: "100", target: 100, label: "100 Wickets", desc: "Take 100+ career wickets", unlocked: wkts >= 100 },
					{ code: "150", target: 150, label: "Bowling Legend", desc: "Take 150+ career wickets", unlocked: wkts >= 150 }
				]
			},
			{
				id: "bowling", title: "Bowling Achievements", sub: "BOWL", kind: "bowl", cur: bestW, unit: "best wkts",
				items: [
					{ code: "3W", target: 3, label: "3-Wicket Haul", desc: "3+ wickets in an innings", unlocked: bestW >= 3 },
					{ code: "5W", target: 5, label: "5-Wicket Haul", desc: "5+ wickets in an innings", unlocked: bestW >= 5 },
					{ code: "M5", target: 5, label: "Maiden Master", desc: "Bowl 5+ maiden overs", unlocked: maidens >= 5 },
					{ code: "6.0", target: 6, label: "Economy King", desc: "Econ <= 6.0 (min 10 overs)", unlocked: bowlBalls >= 60 && econ > 0 && econ <= 6.0 }
				]
			},
			{
				id: "career", title: "Career Journey", sub: "CAREER", kind: "bat", cur: matches, unit: "matches",
				items: [
					{ code: "1", target: 1, label: "Debut Player", desc: "Play your first match", unlocked: matches >= 1 },
					{ code: "50", target: 50, label: "50 Matches", desc: "Play 50+ matches", unlocked: matches >= 50 },
					{ code: "100", target: 100, label: "100 Matches", desc: "Play 100+ matches", unlocked: matches >= 100 },
					{ code: "5K", target: 5000, label: "5,000 Runs", desc: "Score 5000+ career runs", unlocked: runs >= 5000 },
					{ code: "200W", target: 200, label: "200 Wickets", desc: "Take 200+ career wickets", unlocked: wkts >= 200 }
				]
			},
			{
				id: "match_specials", title: "Match Achievements", sub: "MATCH", kind: "bat", cur: Object.keys(awardMap).filter(k => (awardMap[k] || []).length > 0).length, unit: "awards",
				items: [
					{ code: "SR", target: 1, label: "Momentum Shifter", desc: "30+ runs @ 160+ SR or 3+ wkts @ <=7.0 Econ", unlocked: (awardMap.momentum_shifter || []).length > 0 },
					{ code: "BND", target: 1, label: "Boundary Machine", desc: "8+ boundaries or 36+ boundary runs in match", unlocked: (awardMap.boundary_machine || []).length > 0 },
					{ code: "6S", target: 1, label: "Six Shooter", desc: "Hit 5+ sixes in a match", unlocked: (awardMap.six_shooter || []).length > 0 },
					{ code: "4S", target: 1, label: "Four Specialist", desc: "Hit 8+ fours in a match", unlocked: (awardMap.four_specialist || []).length > 0 },
					{ code: "AR", target: 1, label: "All-Rounder", desc: "25+ runs and 2+ wickets in same match", unlocked: (awardMap.all_round_performer || []).length > 0 },
					{ code: "WIN", target: 1, label: "Victory Performer", desc: "30+ runs or 2+ wickets in a winning match", unlocked: (awardMap.victory_performer || []).length > 0 },
					{ code: "HAT", target: 1, label: "Hat-trick Master", desc: "3 consecutive wickets in a match", unlocked: (awardMap.hat_trick_master || []).length > 0 },
					{ code: "6W", target: 1, label: "Most Sixes", desc: "Top six-hitter in a match", unlocked: (awardMap.most_sixes_winner || []).length > 0 },
					{ code: "SR+", target: 1, label: "Highest SR", desc: "Highest strike rate in a match", unlocked: (awardMap.highest_sr_winner || []).length > 0 },
					{ code: "ECO", target: 1, label: "Best Economy", desc: "Best bowling economy in a match", unlocked: (awardMap.best_eco_winner || []).length > 0 },
					{ code: "F50", target: 1, label: "Fastest 50", desc: "Fastest fifty in a match", unlocked: (awardMap.fastest_fifty_winner || []).length > 0 },
					{ code: "CT", target: 1, label: "Safe Hands", desc: "Most catches in a match", unlocked: (awardMap.safe_hands_winner || []).length > 0 },
					{ code: "MVP", target: 1, label: "Dominator", desc: "Highest MVP points in a match", unlocked: (awardMap.dominator_winner || []).length > 0 }
				]
			}
		];

		if (bestW >= 3 && !(awardMap.three_wicket_haul || []).length) awardMap.three_wicket_haul = [{ meta_text: `${bestW} Wkts` }];
		if (bestW >= 5 && !(awardMap.five_wicket_star || []).length) awardMap.five_wicket_star = [{ meta_text: `${bestW} Wkts` }];
		if ((fifties >= 1 || highest >= 50) && !(awardMap.half_century_club || []).length) awardMap.half_century_club = [{ meta_text: `Best ${highest}` }];
		if ((hundreds >= 1 || highest >= 100) && !(awardMap.century_club || []).length) awardMap.century_club = [{ meta_text: `Best ${highest}` }];

		const matchAwardDefs = [
			{ key: "momentum_shifter", label: "Momentum Shifter", icon: "fa-bolt", color: "#DC2626", bg: "#FEF2F2", desc: "30+ runs @ 160+ SR or 3+ wkts @ <=7.0 Econ" },
			{ key: "boundary_machine", label: "Boundary Machine", icon: "fa-explosion", color: "#EA580C", bg: "#FFF7ED", desc: "8+ boundaries or 36+ boundary runs in match" },
			{ key: "victory_performer", label: "Victory Performer", icon: "fa-trophy", color: "#D97706", bg: "#FFFBEB", desc: "30+ runs or 2+ wickets in a winning match" },
			{ key: "hat_trick_master", label: "Hat-trick Master", icon: "fa-hat-wizard", color: "#7C3AED", bg: "#F5F3FF", desc: "3 consecutive wickets in a match" },
			{ key: "half_century_club", label: "Half Century Club", icon: "fa-5", color: "#2563EB", bg: "#EFF6FF", desc: "Score 50+ runs in an innings" },
			{ key: "century_club", label: "Century Club", icon: "fa-crown", color: "#B45309", bg: "#FEF3C7", desc: "Score 100+ runs in an innings" },
			{ key: "three_wicket_haul", label: "3-Wicket Haul", icon: "fa-bowling-ball", color: "#6D28D9", bg: "#F5F3FF", desc: "Take 3+ wickets in an innings" },
			{ key: "five_wicket_star", label: "5-Wicket Haul", icon: "fa-star", color: "#006837", bg: "#F0FDFA", desc: "Take 5+ wickets in an innings" },
			{ key: "six_shooter", label: "Six Shooter", icon: "fa-rocket", color: "#E11D48", bg: "#FFF1F2", desc: "Hit 5+ sixes in a match" },
			{ key: "four_specialist", label: "Four Specialist", icon: "fa-bullseye", color: "#059669", bg: "#ECFDF5", desc: "Hit 8+ fours in a match" },
			{ key: "all_round_performer", label: "All-Round Performer", icon: "fa-fire-flame-curved", color: "#4F46E5", bg: "#EEF2FF", desc: "25+ runs and 2+ wickets in same match" },
			{ key: "super_over_hero", label: "Super Over Hero", icon: "fa-medal", color: "#9333EA", bg: "#FAF5FF", desc: "Key contribution in Super Over win" },
			{ key: "most_sixes_winner", label: "Most Sixes", icon: "fa-bolt", color: "#7C3AED", bg: "#F5F3FF", desc: "Top six-hitter in a match" },
			{ key: "highest_sr_winner", label: "Highest SR", icon: "fa-fire", color: "#DC2626", bg: "#FEF2F2", desc: "Highest strike rate in a match" },
			{ key: "best_eco_winner", label: "Best Economy", icon: "fa-circle-dot", color: "#2563EB", bg: "#EFF6FF", desc: "Best bowling economy in a match" },
			{ key: "fastest_fifty_winner", label: "Fastest 50", icon: "fa-rocket", color: "#D97706", bg: "#FFFBEB", desc: "Fastest fifty in a match" },
			{ key: "boundary_king_winner", label: "Boundary King", icon: "fa-baseball-bat-ball", color: "#006837", bg: "#F0FDFA", desc: "Most boundaries in a match" },
			{ key: "safe_hands_winner", label: "Safe Hands", icon: "fa-hands", color: "#16A34A", bg: "#ECFDF5", desc: "Most catches in a match" },
			{ key: "dominator_winner", label: "Dominator (MVP)", icon: "fa-crown", color: "#EA580C", bg: "#FFF7ED", desc: "Highest MVP points in a match" },
			{ key: "golden_duck", label: "Golden Duck", icon: "fa-egg", color: "#64748B", bg: "#F8FAFC", desc: "Dismissed on first ball for 0" }
		].sort((a, b) => ((awardMap[b.key] || []).length > 0 ? 1 : 0) - ((awardMap[a.key] || []).length > 0 ? 1 : 0));

		const unlockedAwardsTotal = matchAwardDefs.filter(d => (awardMap[d.key] || []).length > 0).length;
		const dnaNeedMatches = Math.max(0, 3 - matches);

		// Stadium-style dark telemetry card for Player DNA
		const dnaCardHtml = `
			<div class="mb-3 rounded-4 p-3" style="background:linear-gradient(135deg,#0F172A 0%,#134E4A 100%);color:#fff;box-shadow:0 10px 25px rgba(15,23,42,0.18);">
				<div class="d-flex align-items-center justify-content-between mb-2">
					<div style="font-size:13.5px;font-weight:800;letter-spacing:0.3px;"><i class="fas fa-dna text-warning me-1.5"></i>PLAYER DNA <span style="font-weight:500;color:rgba(255,255,255,0.68);font-size:11px;">• Min 3 Matches</span></div>
					<span style="padding:2px 9px;border-radius:999px;background:rgba(255,255,255,0.14);font-size:10.5px;font-weight:700;">${matches} Matches</span>
				</div>
				${(styleTags.batter || styleTags.bowler) ? `
					<div class="d-flex flex-wrap gap-2">
						${styleTags.batter ? `<div class="p-2.5 px-3 rounded-3 flex-grow-1" style="background:rgba(255,255,255,0.09);border:1px solid rgba(251,146,60,0.38);min-width:140px;">
							<div style="font-size:9.5px;font-weight:700;color:#FB923C;text-transform:uppercase;letter-spacing:0.6px;">Batting Style</div>
							<div style="font-size:15px;font-weight:900;color:#fff;margin-top:2px;"><i class="fas ${styleTags.batter.icon} me-1.5" style="color:#FB923C;"></i>${styleTags.batter.label}</div>
							<div style="font-size:10.5px;color:rgba(255,255,255,0.75);margin-top:3px;">SR: <strong>${sr.toFixed(1)}</strong> • Boundary%: <strong>${boundaryPct}%</strong></div>
						</div>` : ''}
						${styleTags.bowler ? `<div class="p-2.5 px-3 rounded-3 flex-grow-1" style="background:rgba(255,255,255,0.09);border:1px solid rgba(56,189,248,0.38);min-width:140px;">
							<div style="font-size:9.5px;font-weight:700;color:#38BDF8;text-transform:uppercase;letter-spacing:0.6px;">Bowling Style</div>
							<div style="font-size:15px;font-weight:900;color:#fff;margin-top:2px;"><i class="fas ${styleTags.bowler.icon} me-1.5" style="color:#38BDF8;"></i>${styleTags.bowler.label}</div>
							<div style="font-size:10.5px;color:rgba(255,255,255,0.75);margin-top:3px;">Wkts: <strong>${wkts}</strong> • Econ: <strong>${econ.toFixed(2)}</strong></div>
						</div>` : ''}
					</div>
				` : `
					<div class="p-2.5 px-3 rounded-3 d-flex align-items-center justify-content-between" style="background:rgba(255,255,255,0.08);border:1px dashed rgba(255,255,255,0.28);">
						<span style="font-size:11.5px;color:rgba(255,255,255,0.85);">Play <strong>${dnaNeedMatches > 0 ? dnaNeedMatches + ' more match(es)' : '3+ matches & 3+ overs'}</strong> to unlock Style DNA</span>
						<span class="fw-bold" style="font-size:12px;color:#FBBF24;">${Math.min(matches, 3)}/3</span>
					</div>
				`}
			</div>`;

		const unlockedAwardDefs = matchAwardDefs.filter(d => (awardMap[d.key] || []).length > 0);
		const lockedAwardDefs = matchAwardDefs.filter(d => !(awardMap[d.key] || []).length);
		const awardsPct = matchAwardDefs.length > 0 ? Math.round((unlockedAwardsTotal / matchAwardDefs.length) * 100) : 0;

		const renderUnlockedAwardCard = (def) => {
			const hits = awardMap[def.key] || [];
			const latest = hits[0] || {};
			const dateTxt = latest.unlocked_at ? window.formatCricDateTime(latest.unlocked_at, false) : '';
			const matchLine = latest.match_title
				? `${latest.match_title}${dateTxt ? ' (' + dateTxt + ')' : ''}`
				: def.desc;
			const pillTxt = latest.meta_text || 'Unlocked';
			const rarity = hits.length > 1 ? 'RARE' : 'COMMON';
			const xpVal = hits.length > 1 ? 50 : 25;
			return `
				<div style="background:#FFFFFF;border:1px solid #E2E8F0;border-radius:14px;padding:12px 14px;display:flex;align-items:center;gap:12px;box-shadow:0 1px 3px rgba(15,23,42,0.04);">
					<div style="width:46px;height:46px;border-radius:50%;background:#006837;color:#FFFFFF;display:flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0;">
						<i class="fas ${def.icon}" style="margin:0 !important;"></i>
					</div>
					<div style="flex:1;min-width:0;text-align:left;">
						<div style="font-size:13.5px;font-weight:800;color:#0F172A;line-height:1.25;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
							${def.label}${hits.length > 1 ? ` <span style="display:inline-block;margin-left:4px;padding:1px 6px;border-radius:999px;background:#0F172A;color:#FFFFFF;font-size:9.5px;font-weight:700;">×${hits.length}</span>` : ''}
						</div>
						<div style="font-size:10px;font-weight:800;letter-spacing:0.35px;color:#006837;text-transform:uppercase;margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${pillTxt}</div>
						<div style="font-size:11.5px;color:#475569;margin-top:3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="${matchLine}">${matchLine}</div>
						<div style="font-size:10.5px;font-weight:700;color:#006837;margin-top:4px;"><i class="fas fa-check-circle me-1"></i>Unlocked</div>
					</div>
					<div style="display:flex;flex-direction:column;align-items:flex-end;justify-content:space-between;gap:10px;flex-shrink:0;">
						<div style="display:flex;align-items:center;gap:4px;">
							<span style="padding:3px 8px;border-radius:999px;background:#006837;color:#FFFFFF;font-size:9px;font-weight:800;">EARNED</span>
							<span style="padding:3px 8px;border-radius:999px;background:${rarity === 'RARE' ? '#0F172A' : '#334155'};color:#FFFFFF;font-size:9px;font-weight:800;">${rarity}</span>
						</div>
						<span style="padding:3px 9px;border-radius:999px;background:#D97706;color:#FFFFFF;font-size:10px;font-weight:800;">+${xpVal} XP</span>
					</div>
				</div>`;
		};

		const renderLockedAwardCard = (def) => `
			<div style="background:#FFFFFF;border:1px solid #E2E8F0;border-radius:14px;padding:12px 14px;display:flex;align-items:center;gap:12px;">
				<div style="width:46px;height:46px;border-radius:50%;background:#E2E8F0;color:#475569;display:flex;align-items:center;justify-content:center;font-size:17px;flex-shrink:0;">
					<i class="fas ${def.icon}" style="margin:0 !important;"></i>
				</div>
				<div style="flex:1;min-width:0;text-align:left;">
					<div style="font-size:13.5px;font-weight:700;color:#1E293B;line-height:1.25;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${def.label}</div>
					<div style="font-size:11.5px;color:#64748B;margin-top:3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="${def.desc}">${def.desc}</div>
					<div style="font-size:10.5px;font-weight:600;color:#64748B;margin-top:4px;"><i class="fas fa-lock me-1"></i>Locked</div>
				</div>
				<div style="display:flex;flex-direction:column;align-items:flex-end;justify-content:space-between;gap:10px;flex-shrink:0;">
					<span style="padding:3px 8px;border-radius:999px;background:#475569;color:#FFFFFF;font-size:9px;font-weight:800;">COMMON</span>
					<span style="padding:3px 9px;border-radius:999px;background:#64748B;color:#FFFFFF;font-size:10px;font-weight:800;">+25 XP</span>
				</div>
			</div>`;

		const matchAwardsHtml = `
			<div class="cric-card p-3 mb-3">
				<!-- Top Progress Summary Card -->
				<div class="d-flex align-items-center gap-3 mb-3" style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:12px;padding:10px 12px;">
					<div class="flex-shrink-0 d-flex align-items-center justify-content-center" style="width:38px;height:38px;border-radius:50%;background:#DCFCE7;color:#146B4A;font-size:16px;">
						<i class="fas fa-award" style="margin:0 !important;"></i>
					</div>
					<div style="min-width:0;flex:1;">
						<div class="d-flex align-items-baseline justify-content-between mb-1">
							<div>
								<span style="font-size:15px;font-weight:800;color:#0F172A;font-variant-numeric:tabular-nums;">${unlockedAwardsTotal} / ${matchAwardDefs.length}</span>
								<span style="font-size:11.5px;color:#64748B;margin-left:5px;">Awards Unlocked</span>
							</div>
							<span style="font-size:11.5px;font-weight:700;color:#146B4A;font-variant-numeric:tabular-nums;">${awardsPct}%</span>
						</div>
						<div style="height:6px;background:#E2E8F0;border-radius:999px;overflow:hidden;">
							<div style="height:100%;width:${awardsPct}%;background:#146B4A;border-radius:999px;transition:width 0.3s ease;"></div>
						</div>
					</div>
				</div>

				<!-- Unlocked Section -->
				<div class="d-flex align-items-center justify-content-between mb-2">
					<div style="font-size:11.5px;font-weight:800;color:#146B4A;text-transform:uppercase;letter-spacing:0.5px;">
						<i class="fas fa-medal me-1"></i> Unlocked (${unlockedAwardDefs.length})
					</div>
				</div>
				${unlockedAwardDefs.length ? `
					<div style="display:flex;flex-direction:column;gap:10px;margin-bottom:16px;">
						${unlockedAwardDefs.map(renderUnlockedAwardCard).join('')}
					</div>
				` : `
					<div class="text-center py-4 mb-3 rounded-3" style="background:#F8FAFC;border:1px dashed #CBD5E1;">
						<div style="font-size:13px;font-weight:700;color:#334155;">No Match Awards Yet</div>
						<div style="font-size:11.5px;color:#64748B;margin-top:2px;">Complete matches with standout batting, bowling, or fielding stats to unlock awards.</div>
					</div>
				`}

				<!-- Locked Section -->
				${lockedAwardDefs.length ? `
					<div class="d-flex align-items-center justify-content-between mb-2 pt-2" style="border-top:1px solid #F1F5F9;">
						<div style="font-size:11.5px;font-weight:800;color:#475569;text-transform:uppercase;letter-spacing:0.5px;">
							<i class="fas fa-lock me-1" style="color:#94A3B8;"></i> Locked (${lockedAwardDefs.length})
						</div>
						<div style="font-size:10.5px;color:#64748B;">Keep performing to unlock</div>
					</div>
					<div style="display:flex;flex-direction:column;gap:10px;">
						${lockedAwardDefs.map(renderLockedAwardCard).join('')}
					</div>
				` : ''}

				<!-- Bottom Motivation Strip -->
				<div class="d-flex align-items-center gap-2.5 mt-3" style="background:#F0FDF4;border:1px solid #DCFCE7;border-radius:12px;padding:10px 12px;gap:10px;">
					<div class="flex-shrink-0 d-flex align-items-center justify-content-center" style="width:32px;height:32px;border-radius:50%;background:#DCFCE7;color:#146B4A;font-size:14px;">
						<i class="fas fa-trophy" style="margin:0 !important;"></i>
					</div>
					<div style="min-width:0;flex:1;">
						<div style="font-size:12px;font-weight:700;color:#146B4A;line-height:1.25;">Keep playing, keep earning!</div>
						<div style="font-size:11px;color:#475569;line-height:1.25;">Standout performances unlock special awards.</div>
					</div>
				</div>
			</div>`;

		const renderMedalSvg = (uid, code, sub, kind, unlocked) => {
			let imgPath = "assets/images/badges/badge_runs.jpg";
			if (sub === "FOURS") imgPath = "assets/images/badges/badge_fours.jpg";
			else if (sub === "SIXES") imgPath = "assets/images/badges/badge_sixes.jpg";
			else if (kind === "bowl") imgPath = "assets/images/badges/badge_bowling.jpg";
			const numSize = code.length >= 5 ? "14px" : (code.length >= 3 ? "16.5px" : "18.5px");
			const imgFilter = unlocked
				? "drop-shadow(0 5px 10px rgba(15,23,42,0.22))"
				: "grayscale(1) contrast(0.92) brightness(1.05) drop-shadow(0 3px 6px rgba(15,23,42,0.12))";
			const ribColor = unlocked ? "#093829" : "#334155";
			return `
				<div style="position:relative;width:84px;height:84px;border-radius:50%;overflow:hidden;filter:${imgFilter};">
					<img src="${imgPath}" alt="${sub}" style="width:100%;height:100%;object-fit:cover;display:block;border-radius:50%;transform:scale(1.12);">
					<div style="position:absolute;left:0;right:0;top:42.5%;text-align:center;color:#FFFFFF;font-weight:900;font-size:${numSize};line-height:1;letter-spacing:-0.4px;text-shadow:0 1.5px 4px rgba(0,0,0,0.45);pointer-events:none;">${code}</div>
					<div style="position:absolute;left:0;right:0;top:70.5%;text-align:center;color:${ribColor};font-weight:900;font-size:6.5px;line-height:1;letter-spacing:0.4px;pointer-events:none;">${sub}</div>
				</div>`;
		};

		const overviewProEl = document.getElementById("overview-pro-sections");
		if (overviewProEl) {
			const batDnaLabel = (styleTags.batter && styleTags.batter.label) ? styleTags.batter.label : "Run Builder";
			const batDnaDesc = sr >= 150
				? "Explosive stroke-maker who dominates bowlers from ball one."
				: "Consistent performer who builds innings and keeps the scoreboard moving.";
			const bowlDnaLabel = (styleTags.bowler && styleTags.bowler.label) ? styleTags.bowler.label : "Rising Talent";
			const bowlDnaDesc = (econ > 0 && econ <= 7.0)
				? "Economical bowler who builds dot-ball pressure and breaks partnerships."
				: "Promising bowler with good control and the ability to pick crucial wickets.";

			const hexSpecs = [
				{ code: "50", label: "Half Century Club", color: "#4C1D95", count: Math.max((awardMap.half_century_club || []).length, fifties) },
				{ code: "100", label: "Century Club", color: "#1E40AF", count: Math.max((awardMap.century_club || []).length, hundreds) },
				{ code: "BND", label: "Boundary Machine", color: "#92400E", count: (awardMap.boundary_machine || []).length },
				{ code: "3W", label: "3-Wicket Haul", color: "#15803D", count: Math.max((awardMap.three_wicket_haul || []).length, bestW >= 3 ? 1 : 0) },
				{ code: "5W", label: "Five Wicket Star", color: "#991B1B", count: Math.max((awardMap.five_wicket_star || []).length, bestW >= 5 ? 1 : 0) }
			];

			overviewProEl.innerHTML = `
				<!-- PLAYER DNA -->
				<div class="cric-card p-3 mb-3 text-start">
					<div class="d-flex justify-content-between align-items-center mb-2.5" style="margin-bottom:10px;">
						<div style="font-size:12.5px;font-weight:800;color:#0F2B6B;letter-spacing:0.4px;text-transform:uppercase;">PLAYER DNA</div>
						<a href="javascript:void(0)" onclick="switchProfileSection('badges')" style="font-size:11.5px;font-weight:700;color:#475569;text-decoration:none;">View All <i class="fas fa-chevron-right ms-1" style="font-size:9.5px;"></i></a>
					</div>
					<div class="row g-2">
						<div class="col-6">
							<div style="background:#FFF7ED;border:1px solid #FFEDD5;border-radius:12px;padding:10px;height:100%;">
								<div style="font-size:10px;color:#64748B;font-weight:600;">Batting Style</div>
								<div style="font-size:12.5px;font-weight:900;color:#C2410C;text-transform:uppercase;margin:2px 0 4px;">${batDnaLabel}</div>
								<div style="font-size:10.5px;color:#475569;line-height:1.35;">${batDnaDesc}</div>
							</div>
						</div>
						<div class="col-6">
							<div style="background:#F0FDF4;border:1px solid #DCFCE7;border-radius:12px;padding:10px;height:100%;">
								<div style="font-size:10px;color:#64748B;font-weight:600;">Bowling Style</div>
								<div style="font-size:12.5px;font-weight:900;color:#15803D;text-transform:uppercase;margin:2px 0 4px;">${bowlDnaLabel}</div>
								<div style="font-size:10.5px;color:#475569;line-height:1.35;">${bowlDnaDesc}</div>
							</div>
						</div>
					</div>
				</div>

				<!-- MATCH ACHIEVEMENTS -->
				<div class="cric-card p-3 mb-3 text-start">
					<div class="d-flex justify-content-between align-items-center mb-2.5" style="margin-bottom:10px;">
						<div style="font-size:12.5px;font-weight:800;color:#0F2B6B;letter-spacing:0.4px;text-transform:uppercase;">MATCH ACHIEVEMENTS</div>
						<a href="javascript:void(0)" onclick="switchProfileSection('badges')" style="font-size:11.5px;font-weight:700;color:#475569;text-decoration:none;">View All <i class="fas fa-chevron-right ms-1" style="font-size:9.5px;"></i></a>
					</div>
					<div style="display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:6px;text-align:center;">
						${hexSpecs.map(hx => {
							const activeClr = hx.count > 0 ? hx.color : "#94A3B8";
							return `<div style="cursor:pointer;opacity:${hx.count > 0 ? '1' : '0.58'};" onclick="switchProfileSection('badges')">
								<div style="width:44px;height:48px;margin:0 auto 5px;background:${activeClr};clip-path:polygon(50% 0%,100% 25%,100% 75%,50% 100%,0% 75%,0% 25%);display:flex;align-items:center;justify-content:center;color:#ffffff;font-weight:900;font-size:13px;letter-spacing:-0.3px;">${hx.code}</div>
								<div style="font-size:10px;font-weight:700;color:#0F172A;line-height:1.2;">${hx.label}</div>
								<div style="font-size:9.5px;color:#64748B;margin-top:2px;">${hx.count} ${hx.count === 1 ? 'Time' : 'Times'}</div>
							</div>`;
						}).join("")}
					</div>
				</div>

				<!-- RECENT FORM -->
				<div class="cric-card p-3 mb-3 text-start">
					<div style="font-size:12.5px;font-weight:800;color:#0F2B6B;letter-spacing:0.4px;text-transform:uppercase;margin-bottom:8px;">RECENT FORM <span style="font-size:11px;font-weight:500;color:#64748B;text-transform:none;">(Last 10 Innings)</span></div>
					<div id="overview-recent-form-chips" class="d-flex flex-wrap gap-1.5" style="gap:6px;font-variant-numeric:tabular-nums;">
						<span class="text-muted small">Loading recent form...</span>
					</div>
				</div>`;

			if (player.id) {
				fetch(`app/api.php?action=get_player_matches&player_id=${player.id}&_t=${Date.now()}`)
					.then(r => r.json())
					.then(mRes => {
						const chipsEl = document.getElementById("overview-recent-form-chips");
						if (!chipsEl) return;
						const allM = [...(Array.isArray(mRes?.live) ? mRes.live : []), ...(Array.isArray(mRes?.recent) ? mRes.recent : [])];
						const targetNm = String(player.name || "").trim().toLowerCase();
						const innScores = [];
						allM.forEach(m => {
							let md = m;
							if (typeof m.match_data === "string") { try { md = JSON.parse(m.match_data); } catch (e) { return; } }
							else if (m.match_data && typeof m.match_data === "object") md = m.match_data;
							(md.teamLineUp || []).forEach(arr => {
								if (!Array.isArray(arr)) return;
								arr.forEach(pl => {
									if (!pl) return;
									const pMatch = (pl.player_id && Number(pl.player_id) === Number(player.id)) || (pl.name && pl.name.trim().toLowerCase() === targetNm);
									if (pMatch && (parseInt(pl.ballFaced ?? pl.ballPlayed ?? 0, 10) > 0 || parseInt(pl.runScored || 0, 10) > 0 || pl.gotOut)) {
										const r = parseInt(pl.runScored || 0, 10);
										innScores.push({ r, notOut: !pl.gotOut });
									}
								});
							});
						});
						if (!innScores.length) {
							chipsEl.innerHTML = '<span class="text-muted small">No innings recorded yet.</span>';
							return;
						}
						chipsEl.innerHTML = innScores.slice(0, 10).map(sc => {
							let bg = "#F1F5F9", clr = "#334155", bd = "#E2E8F0";
							if (sc.r >= 30) { bg = "#DCFCE7"; clr = "#15803D"; bd = "#BBF7D0"; }
							else if (sc.r <= 9) { bg = "#FEE2E2"; clr = "#DC2626"; bd = "#FECACA"; }
							return `<span style="min-width:34px;text-align:center;padding:4px 8px;border-radius:6px;background:${bg};color:${clr};border:1px solid ${bd};font-size:12px;font-weight:800;">${sc.r}${sc.notOut ? '*' : ''}</span>`;
						}).join("");
					})
					.catch(() => {});
			}
		}

		const medalsHtml = categories.map(cat => {
			const unlockedCount = cat.items.filter(it => it.unlocked).length;
			const cardsHtml = cat.items.map((it, idx) => {
				const isFirst = idx === 0;
				const badgeCorner = it.unlocked
					? `<span style="position:absolute;bottom:2px;right:2px;width:22px;height:22px;border-radius:50%;background:#16A34A;color:#fff;border:2px solid #fff;display:flex;align-items:center;justify-content:center;font-size:9.5px;box-shadow:0 2px 6px rgba(0,0,0,0.2);"><i class="fas fa-check"></i></span>`
					: `<span style="position:absolute;bottom:2px;right:2px;width:22px;height:22px;border-radius:50%;background:#64748B;color:#fff;border:2px solid #fff;display:flex;align-items:center;justify-content:center;font-size:9px;box-shadow:0 2px 6px rgba(0,0,0,0.18);"><i class="fas fa-lock"></i></span>`;
				const scale = isFirst ? 1.16 : (idx === 1 ? 0.92 : 0.8);
				const pct = it.target > 0 ? Math.min(100, Math.round((cat.cur / it.target) * 100)) : (it.unlocked ? 100 : 0);
				const statusStr = it.unlocked ? 'Unlocked ✓' : `${cat.cur} / ${it.target} (${pct}%)`;
				return `
					<div class="badge-dock-item" data-cat="${cat.id}" data-idx="${idx}" data-label="${it.label}" data-desc="${it.desc}" data-status="${statusStr}" data-unlocked="${it.unlocked ? '1' : '0'}"
						style="flex:0 0 auto;width:96px;display:flex;flex-direction:column;align-items:center;text-align:center;cursor:pointer;transform:scale(${scale});transition:transform 0.28s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.25s ease;opacity:${isFirst ? '1' : '0.88'};scroll-snap-align:center;padding:8px 0;">
						<div style="position:relative;width:84px;height:84px;">
							${renderMedalSvg(`${cat.id}-${idx}`, it.code, cat.sub, cat.kind, it.unlocked)}
							${badgeCorner}
						</div>
						<div style="font-size:11.5px;font-weight:${isFirst ? '700' : '600'};color:${it.unlocked ? '#0F172A' : '#475569'};margin-top:6px;line-height:1.2;white-space:nowrap;">${it.label}</div>
					</div>`;
			}).join("");
			const firstIt = cat.items[0];
			const firstPct = firstIt.target > 0 ? Math.min(100, Math.round((cat.cur / firstIt.target) * 100)) : 0;
			const firstStatus = firstIt.unlocked ? 'Unlocked ✓' : `${cat.cur} / ${firstIt.target} (${firstPct}%)`;
			return `
				<div class="cric-card p-3 mb-3" data-swipe-ignore="1" style="overflow:hidden;max-width:100%;">
					<div class="d-flex align-items-center justify-content-between mb-2">
						<div style="font-size:14px;font-weight:700;color:#0F172A;">${cat.title} <span style="font-weight:500;color:#64748B;font-size:12.5px;">(${unlockedCount} out of ${cat.items.length} unlocked)</span></div>
					</div>
					<div class="badge-dock-strip d-flex flex-row align-items-center gap-2 py-3 px-3" data-cat="${cat.id}" data-swipe-ignore="1" style="overflow-x:auto;overflow-y:hidden;touch-action:pan-x;-webkit-overflow-scrolling:touch;scrollbar-width:none;scroll-snap-type:x proximity;max-width:100%;overscroll-behavior-x:contain;">
						${cardsHtml}
					</div>
					<div class="badge-dock-info mt-1 px-3 py-2 rounded-3 d-flex align-items-center justify-content-between" id="badge-dock-info-${cat.id}" style="background:#F8FAFC;border:1px solid #E2E8F0;font-size:11.5px;width:100%;box-sizing:border-box;min-width:0;gap:8px;">
						<span class="fw-semibold text-dark text-truncate" style="min-width:0;flex:1;">${firstIt.label} <span class="text-muted fw-normal">• ${firstIt.desc}</span></span>
						<span class="fw-bold flex-shrink-0 ms-2" style="color:${firstIt.unlocked ? '#16A34A' : '#64748B'};">${firstStatus}</span>
					</div>
				</div>`;
		}).join("");

		const totalMedalsUnlocked = categories.reduce((sum, c) => sum + c.items.filter(i => i.unlocked).length, 0);
		const totalMedalsAll = categories.reduce((sum, c) => sum + c.items.length, 0);
		const totalUnlockedAll = totalMedalsUnlocked + unlockedAwardsTotal;
		const totalCollectionAll = totalMedalsAll + matchAwardDefs.length;
		const xpPoints = totalUnlockedAll * 25;
		const playerLevel = Math.max(1, Math.floor(xpPoints / 200) + 1);
		const levelTier = playerLevel >= 10 ? 'LEGEND' : (playerLevel >= 6 ? 'PRO' : (playerLevel >= 3 ? 'CONTENDER' : 'ROOKIE'));
		const xpInLevel = xpPoints % 200;
		const xpPct = Math.min(100, Math.round((xpInLevel / 200) * 100));
		const xpToNext = 200 - xpInLevel;

		const earnedShowcaseItems = [];
		categories.forEach(cat => {
			cat.items.forEach(it => {
				if (it.unlocked) {
					earnedShowcaseItems.push({
						label: it.label,
						sub: cat.title.toUpperCase(),
						code: it.code,
						tier: it.target >= 1000 ? 'ELITE • GOLD' : 'COMMON • EMERALD'
					});
				}
			});
		});
		const showcaseHtml = earnedShowcaseItems.length ? `
			<div style="margin-bottom:16px;">
				<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
					<div>
						<div style="font-size:10px;font-weight:800;letter-spacing:0.6px;color:#006837;text-transform:uppercase;">ACHIEVEMENT SHOWCASE</div>
						<div style="font-size:14px;font-weight:800;color:#0f172a;">All earned badges</div>
					</div>
					<span style="display:inline-flex;align-items:center;gap:5px;background:#ecfdf5;color:#006837;border:1px solid #a7f3d0;border-radius:999px;font-size:11px;font-weight:700;padding:5px 11px;">
						<i class="fas fa-sparkles"></i>${totalUnlockedAll} earned
					</span>
				</div>
				<div data-swipe-ignore="1" style="display:flex;gap:10px;overflow-x:auto;overflow-y:hidden;touch-action:pan-x;padding-bottom:4px;scrollbar-width:none;-webkit-overflow-scrolling:touch;overscroll-behavior-x:contain;">
					${earnedShowcaseItems.slice(0, 12).map(em => `
						<div style="flex:0 0 116px;background:#ffffff;text-align:center;padding:12px 8px;border-radius:14px;border:1px solid #e2e8f0;box-shadow:0 2px 6px rgba(15,23,42,0.03);">
							<div style="width:46px;height:46px;margin:0 auto 8px;display:flex;align-items:center;justify-content:center;border-radius:50%;background:#064e3b;color:#fde68a;font-size:13px;font-weight:900;border:2px solid #fbbf24;">${em.code}</div>
							<div style="font-size:11.5px;font-weight:700;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${em.label}</div>
							<div style="font-size:9px;font-weight:800;color:#006837;margin-top:3px;">${em.tier}</div>
						</div>
					`).join('')}
				</div>
			</div>` : '';

		const levelBannerHtml = `
			<div style="background:#0B2E26;border-radius:18px;padding:18px 20px;margin-bottom:12px;color:#ffffff;position:relative;overflow:hidden;box-shadow:0 6px 18px rgba(11,46,38,0.2);">
				<div style="position:absolute;top:-38px;right:-28px;width:130px;height:130px;border-radius:50%;background:#114237;pointer-events:none;"></div>
				<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;position:relative;z-index:1;">
					<div style="display:flex;align-items:center;gap:14px;">
						<div style="width:54px;height:54px;border-radius:50%;border:2.5px solid #fbbf24;background:#113A30;display:flex;flex-direction:column;align-items:center;justify-content:center;flex-shrink:0;">
							<span style="font-size:8px;font-weight:800;letter-spacing:0.6px;color:#fde68a;line-height:1;">LEVEL</span>
							<span style="font-size:20px;font-weight:900;line-height:1.1;color:#ffffff;">${playerLevel}</span>
						</div>
						<div>
							<div style="font-size:10px;font-weight:800;letter-spacing:0.7px;color:#fbbf24;margin-bottom:2px;">${levelTier}</div>
							<div style="font-size:17px;font-weight:800;line-height:1.2;color:#ffffff;">Achievements</div>
							<div style="font-size:11.5px;color:#cbd5e1;margin-top:2px;">${xpPoints} achievement points</div>
						</div>
					</div>
					<i class="fas fa-crown" style="font-size:22px;color:#fbbf24;"></i>
				</div>
				<div style="margin-top:14px;position:relative;z-index:1;">
					<div style="height:7px;background:#1A473C;border-radius:999px;overflow:hidden;">
						<div style="width:${xpPct}%;height:100%;background:#fbbf24;border-radius:999px;"></div>
					</div>
					<div style="display:flex;justify-content:space-between;margin-top:6px;font-size:10.5px;color:#cbd5e1;font-weight:600;">
						<span>${xpInLevel} XP this level</span>
						<span>${xpToNext} to next</span>
					</div>
				</div>
			</div>
			<div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));align-items:center;background:#ffffff;border:1px solid #e2e8f0;border-radius:16px;padding:14px 8px;margin-bottom:14px;text-align:center;box-shadow:0 2px 8px rgba(15,23,42,0.04);">
				<div style="padding:0 6px;"><div style="font-size:18px;font-weight:800;color:#0f172a;line-height:1.2;">${totalUnlockedAll}</div><div style="font-size:10.5px;color:#64748b;font-weight:600;margin-top:3px;">Unlocked</div></div>
				<div style="padding:0 6px;border-left:1px solid #e2e8f0;border-right:1px solid #e2e8f0;"><div style="font-size:18px;font-weight:800;color:#0f172a;line-height:1.2;">${unlockedAwardsTotal}</div><div style="font-size:10.5px;color:#64748b;font-weight:600;margin-top:3px;">Match Awards</div></div>
				<div style="padding:0 6px;"><div style="font-size:18px;font-weight:800;color:#0f172a;line-height:1.2;">${totalCollectionAll}</div><div style="font-size:10.5px;color:#64748b;font-weight:600;margin-top:3px;">Collection</div></div>
			</div>
		`;

		container.innerHTML = `
			${levelBannerHtml}
			<div style="display:grid;grid-template-columns:1fr 1fr;gap:4px;margin-bottom:14px;background:#F1F5F9;padding:4px;border-radius:12px;border:1px solid #E2E8F0;">
				<button type="button" id="ach-btn-badges" class="btn btn-sm fw-bold"
					style="background:#FFFFFF;color:#0F172A;border:none;border-radius:9px;padding:8px 12px;font-size:12.5px;box-shadow:0 1px 3px rgba(15,23,42,0.08);transition:all 0.18s ease;"
					onclick="document.getElementById('ach-sub-badges').style.display='block';document.getElementById('ach-sub-awards').style.display='none';this.style.background='#FFFFFF';this.style.color='#0F172A';this.style.boxShadow='0 1px 3px rgba(15,23,42,0.08)';var ab=document.getElementById('ach-btn-awards');ab.style.background='transparent';ab.style.color='#64748B';ab.style.boxShadow='none';">
					<i class="fas fa-medal me-1" style="color:#146B4A;"></i> Badges <span style="margin-left:4px;padding:1px 6px;border-radius:999px;background:#F1F5F9;color:#475569;font-size:11px;font-weight:700;font-variant-numeric:tabular-nums;">${totalMedalsUnlocked}/${totalMedalsAll}</span>
				</button>
				<button type="button" id="ach-btn-awards" class="btn btn-sm fw-bold"
					style="background:transparent;color:#64748B;border:none;border-radius:9px;padding:8px 12px;font-size:12.5px;box-shadow:none;transition:all 0.18s ease;"
					onclick="document.getElementById('ach-sub-badges').style.display='none';document.getElementById('ach-sub-awards').style.display='block';this.style.background='#FFFFFF';this.style.color='#0F172A';this.style.boxShadow='0 1px 3px rgba(15,23,42,0.08)';var bb=document.getElementById('ach-btn-badges');bb.style.background='transparent';bb.style.color='#64748B';bb.style.boxShadow='none';">
					<i class="fas fa-trophy me-1" style="color:#D97706;"></i> Match Awards <span style="margin-left:4px;padding:1px 6px;border-radius:999px;background:#E2E8F0;color:#475569;font-size:11px;font-weight:700;font-variant-numeric:tabular-nums;">${unlockedAwardsTotal}/${matchAwardDefs.length}</span>
				</button>
			</div>
			<div id="ach-sub-badges">${medalsHtml}</div>
			<div id="ach-sub-awards" style="display:none;">${matchAwardsHtml}</div>
		`;

		container.querySelectorAll(".badge-dock-strip").forEach(strip => {
			const items = Array.from(strip.querySelectorAll(".badge-dock-item"));
			const infoEl = document.getElementById("badge-dock-info-" + strip.dataset.cat);
			const applyMagnify = (focusIdx) => {
				items.forEach((el, i) => {
					const dist = Math.abs(i - focusIdx);
					const s = dist === 0 ? 1.16 : (dist === 1 ? 0.92 : 0.78);
					el.style.transform = `scale(${s})`;
					el.style.opacity = dist === 0 ? "1" : (dist === 1 ? "0.88" : "0.72");
					el.style.zIndex = dist === 0 ? "2" : "1";
				});
				const active = items[focusIdx];
				if (active && infoEl) {
					const isU = active.dataset.unlocked === "1";
					infoEl.innerHTML = `<span class="fw-semibold text-dark text-truncate" style="min-width:0;flex:1;">${active.dataset.label} <span class="text-muted fw-normal">• ${active.dataset.desc}</span></span><span class="fw-bold flex-shrink-0 ms-2" style="color:${isU ? '#16A34A' : '#64748B'};">${active.dataset.status}</span>`;
				}
			};
			let scrollRaf = 0;
			const syncFocusToCenter = () => {
				scrollRaf = 0;
				if (!items.length) return;
				const sr = strip.getBoundingClientRect();
				const sl = strip.scrollLeft;
				const maxSl = strip.scrollWidth - strip.clientWidth;
				if (sl <= 6) { applyMagnify(0); return; }
				if (maxSl > 6 && sl >= maxSl - 6) { applyMagnify(items.length - 1); return; }
				const midX = sr.left + sr.width / 2;
				let bestIdx = 0, bestDist = Infinity;
				items.forEach((el, i) => {
					const r = el.getBoundingClientRect();
					const d = Math.abs(midX - (r.left + r.width / 2));
					if (d < bestDist) { bestDist = d; bestIdx = i; }
				});
				applyMagnify(bestIdx);
			};
			strip.addEventListener("scroll", () => {
				if (!scrollRaf) scrollRaf = requestAnimationFrame(syncFocusToCenter);
			}, { passive: true });
			strip.addEventListener("mousemove", e => {
				let bestIdx = 0, bestDist = Infinity;
				items.forEach((el, i) => {
					const r = el.getBoundingClientRect();
					const d = Math.abs(e.clientX - (r.left + r.width / 2));
					if (d < bestDist) { bestDist = d; bestIdx = i; }
				});
				applyMagnify(bestIdx);
			});
			items.forEach((el, i) => {
				el.addEventListener("click", () => {
					applyMagnify(i);
					el.scrollIntoView({ behavior: "smooth", inline: "center", block: "nearest" });
				});
			});
		});
	};

	// Auto-hook get_player_profile & get_team_details XHR responses without editing route.js!
	const origOpen = XMLHttpRequest.prototype.open;
	XMLHttpRequest.prototype.open = function (method, url) {
		this._cricUrl = String(url || '');
		return origOpen.apply(this, arguments);
	};
	const origSend = XMLHttpRequest.prototype.send;
	XMLHttpRequest.prototype.send = function () {
		if (this._cricUrl && this._cricUrl.includes('action=get_player_profile')) {
			this.addEventListener('load', () => {
				try {
					const res = JSON.parse(this.responseText);
					if (res && res.status === 'success' && res.player) {
						setTimeout(() => {
							window.renderProfileBadgesSection(res.player);
							if (window._openProfileBadgesAfterLoad) {
								window._openProfileBadgesAfterLoad = false;
								if (typeof window.switchProfileSection === 'function') window.switchProfileSection('badges');
							}
						}, 60);
					}
				} catch (e) { }
			});
		} else if (this._cricUrl && this._cricUrl.includes('action=get_team_details')) {
			this.addEventListener('load', () => {
				try {
					const res = JSON.parse(this.responseText);
					if (res && res.status === 'success' && Array.isArray(res.members)) {
						setTimeout(() => {
							const listDiv = document.getElementById('team-view-members-list');
							if (!listDiv) return;
							const rows = listDiv.querySelectorAll('.list-group-item');
							res.members.forEach((p, idx) => {
								const row = rows[idx];
								if (!row) return;
								const titleEl = row.querySelector('h6');
								if (titleEl) {
									titleEl.onclick = (ev) => { ev.stopPropagation(); window.openMiniPlayerCard(p.id, p.name || ''); };
								}
								const lineHtml = window.renderCricketStyleLine(p, 'row');
								if (lineHtml && !row.querySelector('.cric-dna-row-line')) {
									const smallEl = row.querySelector('small');
									if (smallEl && smallEl.parentNode) {
										const div = document.createElement('div');
										div.className = 'cric-dna-row-line';
										div.innerHTML = lineHtml;
										smallEl.parentNode.appendChild(div);
									}
								}
							});
						}, 80);
					}
				} catch (e) { }
			});
		} else if (this._cricUrl && this._cricUrl.includes('action=list')) {
			this.addEventListener('load', () => {
				setTimeout(() => { if (typeof window.normalizeFinalStatusBadges === 'function') window.normalizeFinalStatusBadges(); }, 80);
			});
		} else if (this._cricUrl && this._cricUrl.includes('action=load&id=')) {
			this.addEventListener('load', () => {
				try {
					const res = JSON.parse(this.responseText);
					if (res && res.status === 'success' && res.data && document.getElementById('battingCard')) {
						const newStriker = String(res.data.onStrikeBatsman || '').trim();
						if (window._scLastPolledStriker !== undefined && window._scLastPolledStriker !== newStriker) {
							localStorage.setItem('match', JSON.stringify(res.data));
							if (typeof window.loadFullScorecard === 'function') {
								setTimeout(() => window.loadFullScorecard(window._currentScorecardTrack || 0), 30);
							}
						}
						window._scLastPolledStriker = newStriker;
					}
				} catch (e) { }
			});
		} else if (this._cricUrl && this._cricUrl.includes('action=get_tournament_details')) {
			this.addEventListener('load', () => {
				try {
					const res = JSON.parse(this.responseText);
					if (res && res.status === 'success') {
						window._tvLastTournamentRes = res;
						const applyTournamentViewEnhancements = () => {
							let localU = null;
							try {
								localU = JSON.parse(localStorage.getItem('user_data') || localStorage.getItem('user') || 'null');
							} catch (e) { }
							const role = String(res.user_role || '').toLowerCase();
							const isGlobalAdmin = !!(localU && (localU.role === 'admin' || localU.role === 'super_admin'));
							const isCreator = !!(localU && res.tournament && String(res.tournament.created_by) === String(localU.id));
							const canManage = (role === 'organizer' || role === 'admin' || isGlobalAdmin || isCreator);
							const canScore = !!(res.can_score || role === 'scorer' || canManage);
							const isTeamOwnerOrCaptain = !!(localU && Array.isArray(res.teams) && res.teams.some(tm =>
								(tm.owner_id && String(tm.owner_id) === String(localU.id)) ||
								(localU.name && tm.captain && String(tm.captain).trim().toLowerCase() === String(localU.name).trim().toLowerCase())
							));
							const isInviteEnroll = Boolean(window._cdEnrollInvite || new URLSearchParams(window.location.search).get('enroll') === '1');
							const canAddTeam = canManage || canScore || isTeamOwnerOrCaptain || isInviteEnroll;
							if (window._cdEnrollInvite && typeof window.openEnrollTeamModal === 'function') {
								window._cdEnrollInvite = false;
								setTimeout(() => {
									try { window.openEnrollTeamModal(); } catch (e) { }
								}, 180);
							}
							const addTeamBtn = document.getElementById('tv-teams-add-team-btn');
							if (addTeamBtn) {
								if (!canAddTeam) {
									addTeamBtn.classList.add('d-none');
									addTeamBtn.style.setProperty('display', 'none', 'important');
								} else {
									addTeamBtn.classList.remove('d-none');
									addTeamBtn.style.setProperty('display', 'inline-flex', 'important');
								}
							}

							document.querySelectorAll('.tv-admin-only, button[onclick*="openAutomaticFixtureModal"], button[onclick*="openManualFixtureModal"]').forEach(el => {
								if (!canManage) {
									el.classList.remove('d-inline-flex', 'd-flex', 'd-block', 'd-inline-block');
									el.classList.add('d-none');
									el.style.setProperty('display', 'none', 'important');
								} else {
									el.classList.remove('d-none');
									if (el.tagName === 'BUTTON' || el.tagName === 'A') {
										el.classList.add('d-inline-flex');
									}
									el.style.removeProperty('display');
								}
							});

							const statusBadgeEl = document.getElementById('tv-status-badge');
							if (statusBadgeEl && res.tournament) {
								const stRaw = String(res.tournament.status || 'upcoming').toLowerCase();
								const hasLiveM = Array.isArray(res.live_matches) && res.live_matches.length > 0;
								const isDoneT = /comp|finish|ended|past/.test(stRaw);
								const isOngT = /live|ongoing|running|active/.test(stRaw);
								statusBadgeEl.textContent = isDoneT ? 'COMPLETED' : (hasLiveM ? 'LIVE' : (isOngT ? 'ONGOING' : 'UPCOMING'));
							}
							if (typeof window.switchTournamentInnerTab === 'function' && !window.switchTournamentInnerTab._tvLivePatched) {
								const origSwitchTvTab = window.switchTournamentInnerTab;
								window.switchTournamentInnerTab = function (tabId) {
									const out = origSwitchTvTab.apply(this, arguments);
									if (tabId === 'matches' && window._tvLastTournamentRes) {
										setTimeout(() => window.renderTvLiveMatchesInTab(window._tvLastTournamentRes), 50);
									}
									return out;
								};
								window.switchTournamentInnerTab._tvLivePatched = true;
							}
							if (typeof window.renderTvLiveMatchesInTab === 'function') {
								window.renderTvLiveMatchesInTab(res);
							}
						};

						setTimeout(applyTournamentViewEnhancements, 90);
						setTimeout(applyTournamentViewEnhancements, 260);
					}
				} catch (e) { }
			});
		}
		return origSend.apply(this, arguments);
	};

	window.normalizeFinalStatusBadges = function () {
		document.querySelectorAll('.badge.rounded-pill.text-white.fw-bold').forEach(b => {
			if (b.textContent && b.textContent.trim() === 'FINAL') {
				b.textContent = 'COMPLETED';
				b.style.background = '#15803d';
			}
		});
	};
	if (typeof MutationObserver !== 'undefined') {
		let _nfTimer = null;
		const _nfObs = new MutationObserver(() => {
			clearTimeout(_nfTimer);
			_nfTimer = setTimeout(window.normalizeFinalStatusBadges, 60);
		});
		const startNfObs = () => {
			const root = document.getElementById('main-content') || document.body;
			if (root) _nfObs.observe(root, { childList: true, subtree: true });
			window.normalizeFinalStatusBadges();
		};
		if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', startNfObs);
		else startNfObs();
	}

	if (typeof window.mfTogglePlayerInXi === 'function' && !window.mfTogglePlayerInXi._dupChecked) {
		const origMfToggleXi = window.mfTogglePlayerInXi;
		window.mfTogglePlayerInXi = function (pid) {
			try {
				const teamKey = (typeof mfCurrentSquadTeam !== 'undefined') ? mfCurrentSquadTeam : 'A';
				const curSq = teamKey === 'A' ? mfSquadA : mfSquadB;
				const curXi = teamKey === 'A' ? mfPlayingXiA : mfPlayingXiB;
				const oppXi = teamKey === 'A' ? mfPlayingXiB : mfPlayingXiA;
				const oppName = teamKey === 'A' ? (document.getElementById('mf-team2')?.value || 'Team B') : (document.getElementById('mf-team1')?.value || 'Team A');
				const alreadyInCur = curXi.some(p => String(p.id) === String(pid));
				if (!alreadyInCur) {
					const pl = curSq.find(p => String(p.id) === String(pid));
					if (pl) {
						const plLow = String(pl.name || '').trim().toLowerCase();
						const inOpp = oppXi.some(op => (pl.id && op.id && String(op.id) === String(pl.id)) || (plLow && String(op.name || '').trim().toLowerCase() === plLow));
						if (inOpp) {
							alert(`Rule Violation: Player "${pl.name}" is already selected in ${oppName}! A player can only play for 1 team in a match.`);
							return;
						}
					}
				}
			} catch (e) { }
			return origMfToggleXi.apply(this, arguments);
		};
		window.mfTogglePlayerInXi._dupChecked = true;
	}

	if (typeof window.mfGoToStep === 'function' && !window.mfGoToStep._dupChecked) {
		const origMfGoToStep = window.mfGoToStep;
		window.mfGoToStep = function (step) {
			try {
				if (Number(step) > 3 && typeof mfPlayingXiA !== 'undefined' && typeof mfPlayingXiB !== 'undefined') {
					const t1Name = document.getElementById('mf-team1')?.value || 'Team A';
					const t2Name = document.getElementById('mf-team2')?.value || 'Team B';
					if (mfPlayingXiA.length < 2 || mfPlayingXiB.length < 2) {
						alert("Please select at least 2 players in Playing XI for both teams.");
						return;
					}
					for (const pA of mfPlayingXiA) {
						if (!pA) continue;
						const lowA = String(pA.name || '').trim().toLowerCase();
						const dupB = mfPlayingXiB.find(pB => pB && ((pA.id && pB.id && String(pA.id) === String(pB.id)) || (lowA && String(pB.name || '').trim().toLowerCase() === lowA)));
						if (dupB) {
							alert(`Rule Violation: Player "${pA.name}" is in both ${t1Name} and ${t2Name}! Please remove them from one team's Playing XI before continuing.`);
							return;
						}
					}
					if (!mfPlayingXiA.some(p => p && (p.isCaptain || p.is_captain == 1))) {
						if (typeof window.mfSwitchSquadTeam === 'function') window.mfSwitchSquadTeam('A');
						alert(`Please select a Captain (C) for ${t1Name} before continuing.`);
						return;
					}
					if (!mfPlayingXiB.some(p => p && (p.isCaptain || p.is_captain == 1))) {
						if (typeof window.mfSwitchSquadTeam === 'function') window.mfSwitchSquadTeam('B');
						alert(`Please select a Captain (C) for ${t2Name} before continuing.`);
						return;
					}
				}
			} catch (e) { }
			return origMfGoToStep.apply(this, arguments);
		};
		window.mfGoToStep._dupChecked = true;
	}

	if (typeof window.mfRenderSquadList === 'function' && !window.mfRenderSquadList._capWrapped) {
		const origMfRenderSq = window.mfRenderSquadList;
		window.mfRenderSquadList = function () {
			const out = origMfRenderSq.apply(this, arguments);
			if (typeof window.mfInjectCaptainButtons === 'function') window.mfInjectCaptainButtons();
			return out;
		};
		window.mfRenderSquadList._capWrapped = true;
	}

	window.mfSetCaptainRole = function (teamKey, playerName, kind) {
		const xi = teamKey === 'A' ? (typeof mfPlayingXiA !== 'undefined' ? mfPlayingXiA : null) : (typeof mfPlayingXiB !== 'undefined' ? mfPlayingXiB : null);
		const sq = teamKey === 'A' ? (typeof mfSquadA !== 'undefined' ? mfSquadA : []) : (typeof mfSquadB !== 'undefined' ? mfSquadB : []);
		if (!xi) return;
		const k = String(playerName || '').trim().toLowerCase();
		let target = xi.find(p => p && String(p.name || '').trim().toLowerCase() === k);
		if (!target) {
			const sqPlayer = sq.find(p => p && String(p.name || '').trim().toLowerCase() === k);
			if (!sqPlayer) return;
			target = { ...sqPlayer, isCaptain: false, isViceCaptain: false };
			xi.push(target);
			const sumA = document.getElementById('mf-summary-xi-a');
			const sumB = document.getElementById('mf-summary-xi-b');
			if (sumA && typeof mfPlayingXiA !== 'undefined') sumA.innerText = `${mfPlayingXiA.length} Players`;
			if (sumB && typeof mfPlayingXiB !== 'undefined') sumB.innerText = `${mfPlayingXiB.length} Players`;
			if (typeof mfRenderSquadList === 'function') mfRenderSquadList();
		}
		if (kind === 'C') {
			const next = !target.isCaptain;
			xi.forEach(p => { if (p) p.isCaptain = false; });
			target.isCaptain = next;
			if (next) target.isViceCaptain = false;
		} else {
			const next = !target.isViceCaptain;
			xi.forEach(p => { if (p) p.isViceCaptain = false; });
			target.isViceCaptain = next;
			if (next) target.isCaptain = false;
		}
		window.mfInjectCaptainButtons();
	};

	let _mfInjectingCaps = false;
	window.mfInjectCaptainButtons = function () {
		if (_mfInjectingCaps) return;
		const container = document.getElementById('mf-squad-list-container');
		if (!container) return;
		_mfInjectingCaps = true;
		try {
			const teamKey = (typeof mfCurrentSquadTeam !== 'undefined') ? mfCurrentSquadTeam : 'A';
			const xi = teamKey === 'A' ? (typeof mfPlayingXiA !== 'undefined' ? mfPlayingXiA : []) : (typeof mfPlayingXiB !== 'undefined' ? mfPlayingXiB : []);
			const rows = container.querySelectorAll('.player-list-item');
			rows.forEach((row) => {
				const nameEl = row.querySelector('.fw-bold.text-dark');
				if (!nameEl) return;
				const rawName = String(nameEl.childNodes[0] ? nameEl.childNodes[0].textContent : nameEl.textContent || '').trim();
				if (!rawName) return;
				const k = rawName.toLowerCase();
				const xiPlayer = xi.find(p => p && String(p.name || '').trim().toLowerCase() === k);
				const isCap = !!(xiPlayer && xiPlayer.isCaptain);
				const isVc = !!(xiPlayer && xiPlayer.isViceCaptain);
				const safeName = rawName.replace(/'/g, "\\'");

				row.querySelectorAll('.mf-cap-controls').forEach(el => el.remove());
				const btns = row.querySelectorAll('button');
				const removeBtn = btns[btns.length - 1];
				if (!removeBtn || !removeBtn.parentNode) return;
				const wrap = document.createElement('div');
				wrap.className = 'mf-cap-controls d-inline-flex align-items-center gap-1 ms-auto me-2';
				wrap.innerHTML = `
					<button type="button" class="btn btn-sm rounded-pill fw-bold px-2 py-0" style="font-size:10px;height:24px;${isCap ? 'background:#16a34a;color:#fff;border:1px solid #16a34a;' : 'background:#f8fafc;color:#475569;border:1px solid #cbd5e1;'}" onclick="event.stopPropagation();window.mfSetCaptainRole('${teamKey}', '${safeName}', 'C')" title="Select Captain">C</button>
					<button type="button" class="btn btn-sm rounded-pill fw-bold px-2 py-0" style="font-size:10px;height:24px;${isVc ? 'background:#2563eb;color:#fff;border:1px solid #2563eb;' : 'background:#f8fafc;color:#475569;border:1px solid #cbd5e1;'}" onclick="event.stopPropagation();window.mfSetCaptainRole('${teamKey}', '${safeName}', 'VC')" title="Select Vice-Captain">VC</button>
				`;
				removeBtn.parentNode.insertBefore(wrap, removeBtn);
			});
		} finally {
			_mfInjectingCaps = false;
		}
	};

	if (typeof MutationObserver !== 'undefined') {
		let _mfCapTimer = null;
		const _mfCapObs = new MutationObserver(() => {
			if (_mfInjectingCaps) return;
			if (document.getElementById('mf-squad-list-container')) {
				clearTimeout(_mfCapTimer);
				_mfCapTimer = setTimeout(window.mfInjectCaptainButtons, 30);
			}
		});
		const startMfCapObs = () => {
			const root = document.getElementById('main-content') || document.body;
			if (root) _mfCapObs.observe(root, { childList: true, subtree: true });
		};
		if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', startMfCapObs);
		else startMfCapObs();
	}

	window.renderTvLiveMatchesInTab = function (res) {
		if (!res) return;
		const container = document.getElementById('tv-matches-list-container');
		if (!container) return;

		let liveMatches = Array.isArray(res.live_matches) ? res.live_matches : [];
		if (liveMatches.length === 0 && Array.isArray(res.fixtures)) {
			liveMatches = res.fixtures.filter(m => m && (m.status === 'running' || m.status === 'live'));
		}
		if (liveMatches.length === 0) return;
		if (container.querySelector('.tv-live-matches-injected')) return;

		if (container.textContent && container.textContent.includes('No Recent Matches')) {
			container.innerHTML = '';
		}

		const escapeHtml = (s) => String(s || '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
		const getMatchParsed = (m) => {
			try {
				let md = m.parsed_data || m.match_data || {};
				if (typeof md === 'string') md = JSON.parse(md);
				return (md && typeof md === 'object') ? md : {};
			} catch (e) { return {}; }
		};
		const getCompactScore = (m, md, idx) => {
			const sb = (Array.isArray(md.teamScoreboard) && md.teamScoreboard) ||
				(Array.isArray(m.teamScoreboard) && m.teamScoreboard) ||
				(Array.isArray(md.scoreboard) && md.scoreboard) ||
				(Array.isArray(md.innings) && md.innings) || [];
			const inn = sb[idx];
			if (!inn) return '0/0 <small class="text-muted fw-normal">(0.0 Ov)</small>';
			if (inn.totalRunScored !== undefined || inn.ballsPlayed !== undefined) {
				const balls = parseInt(inn.ballsPlayed || 0, 10);
				return `${inn.totalRunScored || 0}/${inn.wicketFall || 0} <small class="text-muted fw-normal">(${Math.floor(balls / 6)}.${balls % 6} Ov)</small>`;
			}
			if (inn.runs !== undefined || inn.score !== undefined) {
				const r = inn.runs ?? inn.score ?? 0;
				const w = inn.wickets ?? 0;
				const o = inn.overs ?? '0.0';
				return `${r}/${w} <small class="text-muted fw-normal">(${o} Ov)</small>`;
			}
			return '0/0 <small class="text-muted fw-normal">(0.0 Ov)</small>';
		};
		const fmtDate = (dt) => {
			if (typeof window.formatTournDateTime === 'function') return window.formatTournDateTime(dt);
			return dt ? escapeHtml(String(dt).slice(0, 16).replace('T', ' ')) : 'Live Now';
		};

		const wrapper = document.createElement('div');
		wrapper.className = 'tv-live-matches-injected';
		wrapper.innerHTML = liveMatches.map((m, idx) => {
			const md = getMatchParsed(m);
			const matchNumber = m.match_order || (idx + 1);
			const matchRound = escapeHtml(m.round_name || m.stage || `Match #${matchNumber}`);
			const teamBadge = (name, url, color) => (typeof window.renderTeamBadge === 'function')
				? window.renderTeamBadge(name, url, color, 28, 'rounded-circle', 'border:1px solid #E2E8F0;')
				: `<img src="${escapeHtml(url || '')}" alt="" class="rounded-circle border" style="width:28px;height:28px;object-fit:cover;flex-shrink:0;">`;
			const venue = escapeHtml(m.venue || 'Venue not set');
			return `
			<div class="card tv-match-result-card rounded-4 bg-white p-3 mb-2" style="border: 1.5px solid #86EFAC !important; box-shadow: 0 4px 16px rgba(16, 185, 129, 0.08);">
				<div class="d-flex align-items-center justify-content-between gap-2 mb-1">
					<div class="small fw-bold text-dark text-truncate">${matchRound}</div>
					<span class="badge rounded-pill text-uppercase d-inline-flex align-items-center justify-content-center fw-bold" style="background:#DC2626;color:#FFFFFF;font-size:9.5px;padding:5px 11px;line-height:1;letter-spacing:0.4px;gap:5px;">
						<span style="width:6px;height:6px;border-radius:50%;background:#FFFFFF;display:inline-block;"></span>LIVE
					</span>
				</div>
				<div class="text-muted" style="font-size:10px;">Match #${matchNumber} &nbsp;|&nbsp; ${fmtDate(m.start_time)} &nbsp;|&nbsp; ${venue}</div>
				<div class="border-top mt-2 pt-2">
					<div class="d-flex align-items-center gap-2 py-1">
						${teamBadge(m.team1 || 'Team 1', m.team1_logo, m.team1_color)}
						<span class="small fw-semibold text-dark text-truncate flex-grow-1">${escapeHtml(m.team1 || 'Team 1')}</span>
						<span class="small fw-bold text-dark text-nowrap">${getCompactScore(m, md, 0)}</span>
					</div>
					<div class="d-flex align-items-center gap-2 py-1">
						${teamBadge(m.team2 || 'Team 2', m.team2_logo, m.team2_color)}
						<span class="small fw-semibold text-dark text-truncate flex-grow-1">${escapeHtml(m.team2 || 'Team 2')}</span>
						<span class="small fw-bold text-dark text-nowrap">${getCompactScore(m, md, 1)}</span>
					</div>
				</div>
				<div class="d-flex align-items-center justify-content-between gap-2 border-top mt-2 pt-2 flex-wrap">
					<span class="small fw-semibold" style="color:#DC2626;">Match in progress</span>
					<div class="ms-auto d-flex align-items-center gap-2">
						${(res.can_score || res.can_manage || String(res.user_role || '').toLowerCase() === 'organizer' || String(res.user_role || '').toLowerCase() === 'scorer' || String(res.user_role || '').toLowerCase() === 'admin') ? `<button type="button" class="btn btn-sm btn-danger rounded-pill fw-bold text-nowrap d-inline-flex align-items-center" style="gap:5px;padding:7px 14px;font-size:12px;" onclick="if(typeof resumeTournamentScoring==='function'){resumeTournamentScoring(${Number(m.id)});}else if(typeof loadAndResumeMatch==='function'){loadAndResumeMatch(${Number(m.id)});}"><i class="fas fa-pen-to-square" style="font-size:11px;"></i><span>Resume Scoring</span></button>` : ''}
						<button type="button" class="btn btn-sm rounded-pill fw-bold text-nowrap d-inline-flex align-items-center justify-content-center" style="padding:7px 20px;font-size:12.5px;background:#FFFFFF;color:#1E293B;border:1px solid #CBD5E1;" onclick="if(typeof viewTournamentMatchScorecard==='function'){viewTournamentMatchScorecard(${Number(m.id)});}else if(typeof loadAndResumeMatch==='function'){loadAndResumeMatch(${Number(m.id)});}">
							<span>View Live</span>
						</button>
					</div>
				</div>
			</div>`;
		}).join('');
		container.prepend(wrapper);
	};

	if (typeof window.switchTournamentInnerTab === 'function' && !window.switchTournamentInnerTab._tvLivePatched) {
		const origSwitchTvTab = window.switchTournamentInnerTab;
		window.switchTournamentInnerTab = function (tabId) {
			const out = origSwitchTvTab.apply(this, arguments);
			if (tabId === 'matches' && window._tvLastTournamentRes) {
				setTimeout(() => window.renderTvLiveMatchesInTab(window._tvLastTournamentRes), 50);
			}
			return out;
		};
		window.switchTournamentInnerTab._tvLivePatched = true;
	}

	// Multi-Role Tournament Responsibilities helpers & payload injection
	window.getWizSelectedRoles = function () {
		const cbs = document.querySelectorAll('.wz-role-cb:checked');
		const list = Array.from(cbs).map(cb => cb.value);
		return list.length > 0 ? list : ['organizer'];
	};
	window.onWizRoleToggle = function () {
		const cbs = document.querySelectorAll('.wz-role-cb');
		cbs.forEach(cb => {
			const card = document.getElementById('wz-role-card-' + cb.value);
			const chk = document.getElementById('wz-role-chk-' + cb.value);
			if (card) {
				card.style.borderColor = cb.checked ? '#16A34A' : '#E2E8F0';
				card.style.backgroundColor = cb.checked ? '#F0FDF4' : '#F8FAFC';
			}
			if (chk) {
				chk.style.backgroundColor = cb.checked ? '#16A34A' : '#FFFFFF';
				chk.style.borderColor = cb.checked ? '#16A34A' : '#CBD5E1';
				chk.style.color = cb.checked ? '#FFFFFF' : 'transparent';
			}
		});
		const hasOrg = Array.from(cbs).some(cb => cb.value === 'organizer' && cb.checked);
		const assignBox = document.getElementById('wz-assign-organizer-box');
		if (assignBox) assignBox.classList.toggle('d-none', hasOrg);
	};

	const origXhrSendForRoles = XMLHttpRequest.prototype.send;
	XMLHttpRequest.prototype.send = function (body) {
		if (this._cricUrl && (this._cricUrl.includes('action=create_tournament_full') || this._cricUrl.includes('action=create_tournament_client') || this._cricUrl.includes('action=save'))) {
			this.addEventListener('load', () => {
				if (this.status === 403) {
					if (this._cricUrl.includes('action=save') && window._isSpectatorMode) return;
					try {
						const err = JSON.parse(this.responseText || '{}');
						const msg = String(err.message || '');
						if (/Authentication required|Please login/i.test(msg)) {
							alert(msg + '\n\nPlease login again to continue.');
							if (typeof window.logoutUser === 'function') window.logoutUser();
						} else if (!this._cricUrl.includes('action=save')) {
							alert(msg || 'Permission denied (403).');
						}
					} catch (e) { }
				} else if (this.status === 400 && this._cricUrl.includes('action=save')) {
					try {
						const err = JSON.parse(this.responseText || '{}');
						if (err && err.message && /Rule Violation/i.test(err.message)) {
							alert(err.message);
						}
					} catch (e) { }
				}
			});
		}
		if (this._cricUrl && this._cricUrl.includes('action=add_tournament_fixture') && typeof body === 'string') {
			try {
				const parsed = JSON.parse(body);
				const attachRoles = (xiArr, srcArr) => {
					if (!Array.isArray(xiArr) || !Array.isArray(srcArr)) return xiArr;
					return xiArr.map((p, i) => {
						const s = srcArr[i] || srcArr.find(x => x && p && String(x.name || '').trim().toLowerCase() === String(p.name || '').trim().toLowerCase());
						if (s) {
							p.isCaptain = !!s.isCaptain;
							p.isViceCaptain = !!s.isViceCaptain;
						}
						return p;
					});
				};
				if (typeof mfPlayingXiA !== 'undefined') parsed.playing_xi_a = attachRoles(parsed.playing_xi_a, mfPlayingXiA);
				if (typeof mfPlayingXiB !== 'undefined') parsed.playing_xi_b = attachRoles(parsed.playing_xi_b, mfPlayingXiB);
				arguments[0] = JSON.stringify(parsed);
			} catch (e) { }
		}
		if (this._cricUrl && (this._cricUrl.includes('action=create_tournament_full') || this._cricUrl.includes('action=create_tournament_client')) && typeof body === 'string') {
			try {
				const parsed = JSON.parse(body);
				if (document.getElementById('wz-roles-container')) {
					const roles = window.getWizSelectedRoles();
					parsed.creator_roles = roles;
					if (!roles.includes('organizer')) {
						const orgMob = (document.getElementById('wz-assigned-organizer-mobile')?.value || '').trim();
						if (!orgMob) {
							alert('Please assign a registered Organizer mobile number since you did not select Organizer.');
							return;
						}
						parsed.assigned_organizer_mobile = orgMob;
					}
					body = JSON.stringify(parsed);
				}
			} catch (e) { }
		}
		return origXhrSendForRoles.call(this, body);
	};

	// Allow any authenticated user to access Create Match / Create Tournament (open cricket ecosystem)
	window.isOrganizerOrAdminUser = function () {
		try {
			const u = JSON.parse(localStorage.getItem('user') || '{}');
			return !!(u && parseInt(u.id, 10) > 0);
		} catch (e) { return false; }
	};
	window.syncTournamentOrganizerUI = function () {
		const allowed = window.isOrganizerOrAdminUser();
		const drawerBtn = document.getElementById('drawer-create-tournament-btn');
		if (drawerBtn) drawerBtn.style.display = allowed ? '' : 'none';
		const drawerMatchBtn = document.getElementById('drawer-create-match-btn');
		if (drawerMatchBtn) drawerMatchBtn.style.display = allowed ? '' : 'none';
		const homeMatchCard = document.getElementById('home-new-match-card');
		if (homeMatchCard) homeMatchCard.style.display = allowed ? '' : 'none';
		const histMatchBtn = document.getElementById('history-create-match-btn');
		if (histMatchBtn) histMatchBtn.style.display = allowed ? '' : 'none';
		const histFirstMatchBtn = document.getElementById('history-create-first-match-btn');
		if (histFirstMatchBtn) histFirstMatchBtn.style.display = allowed ? '' : 'none';
		const tournBtn = document.getElementById('tourn-create-btn');
		if (tournBtn) {
			tournBtn.classList.toggle('d-none', !allowed);
			tournBtn.classList.toggle('d-inline-flex', allowed);
		}
	};
	const origWizard = window.viewCreateTournamentWizard;
	if (typeof origWizard === 'function') {
		window.viewCreateTournamentWizard = function () {
			if (!window.isOrganizerOrAdminUser()) {
				alert('Only tournament organizers can create tournaments.');
				return;
			}
			return origWizard.apply(this, arguments);
		};
	}
	const origNewMatch = window.newMatch;
	if (typeof origNewMatch === 'function') {
		window.newMatch = function () {
			if (!window.isOrganizerOrAdminUser()) {
				alert('Only organizers/admins can access Match Settings & Create Match.');
				return;
			}
			return origNewMatch.apply(this, arguments);
		};
	}
	const origSubmitMatch = window.submitCreateMatchClient;
	if (typeof origSubmitMatch === 'function') {
		window.submitCreateMatchClient = function () {
			if (!window.isOrganizerOrAdminUser()) {
				alert('Only organizers/admins can access Match Settings.');
				return;
			}
			return origSubmitMatch.apply(this, arguments);
		};
	}
	// Global Header Search (Matches, Tournaments & Players)

	const getRecentSearches = () => {
		try { return JSON.parse(localStorage.getItem('cd_recent_searches') || '[]'); } catch (e) { return []; }
	};
	const saveRecentSearch = (label) => {
		const clean = String(label || '').trim();
		if (!clean) return;
		let list = getRecentSearches().filter(x => x.toLowerCase() !== clean.toLowerCase());
		list.unshift(clean);
		try { localStorage.setItem('cd_recent_searches', JSON.stringify(list.slice(0, 6))); } catch (e) { }
	};
	window.clearRecentSearches = () => {
		try { localStorage.removeItem('cd_recent_searches'); } catch (e) { }
		window.showHeaderSearchHome();
	};
	window.showHeaderSearchHome = () => {
		const dd = document.getElementById('header-search-dropdown');
		if (!dd) return;
		const rec = getRecentSearches();
		const recHtml = rec.length > 0 ? `
			<div class="p-3 border-bottom">
				<div class="d-flex justify-content-between align-items-center mb-2">
					<span class="fw-bold text-dark" style="font-size:13px;">Recent</span>
					<button type="button" onclick="clearRecentSearches()" style="background:none;border:0;color:#006837;font-size:12px;font-weight:700;padding:0;cursor:pointer;">Clear</button>
				</div>
				<div class="d-flex flex-wrap gap-2">
					<div data-header-search-recent></div>
				</div>
			</div>` : '';
		dd.innerHTML = `${recHtml}
			<div class="p-3">
				<div class="fw-bold text-dark mb-2" style="font-size:13px;">Go to</div>
				<div style="border:1px solid #E5E5EA;border-radius:12px;overflow:hidden;background:#FFFFFF;">
					<div onclick="document.getElementById('header-search-dropdown').style.display='none';if(typeof loadHistory==='function')loadHistory();" style="padding:11px 14px;border-bottom:1px solid #F1F5F9;display:flex;align-items:center;justify-content:space-between;cursor:pointer;">
						<span style="font-size:13px;font-weight:600;color:#0F172A;"><i class="fa-solid fa-baseball-bat-ball me-2 text-secondary"></i>Live &amp; Recent Matches</span>
						<span style="color:#64748B;">&rsaquo;</span>
					</div>
					<div onclick="document.getElementById('header-search-dropdown').style.display='none';if(typeof loadTournaments==='function'){loadTournaments();setTimeout(()=>{if(typeof switchTournMainView==='function')switchTournMainView('list');setTimeout(()=>{if(typeof switchTournListFilter==='function')switchTournListFilter('explore');},120);},180);}" style="padding:11px 14px;border-bottom:1px solid #F1F5F9;display:flex;align-items:center;justify-content:space-between;cursor:pointer;">
						<span style="font-size:13px;font-weight:600;color:#0F172A;"><i class="fas fa-trophy me-2 text-secondary"></i>Explore All Tournaments</span>
						<span style="color:#64748B;">&rsaquo;</span>
					</div>
					<div onclick="document.getElementById('header-search-dropdown').style.display='none';if(typeof window.loadSeriesHub==='function')window.loadSeriesHub();" style="padding:11px 14px;border-bottom:1px solid #F1F5F9;display:flex;align-items:center;justify-content:space-between;cursor:pointer;">
						<span style="font-size:13px;font-weight:600;color:#0F172A;"><i class="fas fa-layer-group me-2 text-secondary"></i>Bilateral Series</span>
						<span style="color:#64748B;">&rsaquo;</span>
					</div>
					<div onclick="document.getElementById('header-search-input').focus();" style="padding:11px 14px;display:flex;align-items:center;justify-content:space-between;cursor:pointer;">
						<span style="font-size:13px;font-weight:600;color:#0F172A;"><i class="fas fa-user me-2 text-secondary"></i>Find Cricketers</span>
						<span style="color:#64748B;">&rsaquo;</span>
					</div>
				</div>
			</div>`;
		const recent = dd.querySelector('[data-header-search-recent]');
		for (const query of rec) {
			const button = document.createElement('button');
			button.type = 'button';
			button.className = 'btn btn-sm btn-light border rounded-pill me-2 mb-1';
			button.textContent = query;
			button.addEventListener('click', () => {
				document.getElementById('header-search-input').value = query;
				window.handleHeaderSearch(query);
			});
			recent.append(button);
		}
		dd.style.display = 'block';
	};

	const headerSearchCategories = [
		{ label: 'Players', action: 'list_all_players', fields: [],
			title: p => p.name, detail: p => [p.cricket_id || (p.id ? `CD-P${String(p.id).padStart(4, '0')}` : ''), p.city, p.cricket_role].filter(Boolean).join(' • '),
			open: p => openMiniPlayerCard(p.id, p.name) },
		{ label: 'Teams', action: 'list_teams', fields: ['name', 'team_code'],
			title: t => t.name, detail: t => [t.team_code || (t.id ? `CD-TM${String(t.id).padStart(4, '0')}` : ''), t.captain].filter(Boolean).join(' • '), open: t => viewTeamDetail(t.id) },
		{ label: 'Tournaments', action: 'list_tournaments&filter=explore', render: appendHeaderTournamentCard,
			fields: ['name', 'city', 'venue', 'status', 'tournament_code'],
			title: t => t.name, detail: t => [t.venue || t.city, t.status].filter(Boolean).join(' • '),
			open: t => viewTournamentDetail(t.id) },
		{ label: 'Series', action: 'list_series',
			fields: ['name', 'team1', 'team2', 'series_code', 'venue'],
			title: s => s.name, detail: s => [s.team1 && s.team2 ? `${s.team1} vs ${s.team2}` : '', s.result_text || `${s.total_matches || 0}-Match Series`].filter(Boolean).join(' • '),
			open: s => typeof window.viewSeriesDetail === 'function' && window.viewSeriesDetail(s.id) },
		{ label: 'Matches', action: 'list', fields: [], render: appendHeaderMatchCard,
			open: m => viewTournamentMatchScorecard(m.id) },
		...[['Scorers', 'scorer'], ['Umpires', 'umpire']].map(([label, role]) => ({
			label, action: 'search_cricket_roles&role=' + role, query: true, fields: [],
			title: p => p.name, detail: p => [p.official_code, p.cricket_id, p.service_location, p.availability].filter(Boolean).join(' • '),
			open: p => loadMatchOfficials(p.id, p.role)
		}))
	];

	const notificationBell = document.getElementById('notification-bell');
	let notificationRequestId = 0;
	let refreshNotificationPage;

	async function requestNotificationInbox(update, includeTeamLogos = false) {
		const requestId = ++notificationRequestId;
		const response = await fetch('app/api.php?action=' + (update ? 'notification_read' : 'notification_list') +
			(includeTeamLogos ? '&include_team_logos=1' : ''), update ? {
			method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(update)
		} : { cache: 'no-store' });
		if (!response.ok) throw new Error('Notifications unavailable');
		const inbox = await response.json();
		if (inbox.status !== 'success') throw new Error('Notifications unavailable');
		if (requestId === notificationRequestId && localStorage.getItem('user')) {
			updateNotificationBadge(inbox.unread);
		}
		return inbox;
	}

	function updateNotificationBadge(unread) {
		if (!notificationBell) return;
		const badge = notificationBell.querySelector('.badge');
		badge.hidden = !unread;
		badge.textContent = unread > 99 ? '99+' : String(unread);
		notificationBell.setAttribute('aria-label', unread ? `Notifications, ${unread} unread` : 'Notifications');
	}

	window.refreshNotificationCount = async function () {
		if (!localStorage.getItem('user')) {
			notificationRequestId++;
			updateNotificationBadge(0);
			return;
		}
		if (document.getElementById('notification-inbox') && refreshNotificationPage) {
			await refreshNotificationPage();
			return;
		}
		try { await requestNotificationInbox(); } catch (error) { /* Keep the last known count. */ }
	};

	function initNotificationPage(canGoBack) {
		const page = document.getElementById('notification-inbox');
		if (!page) return;
		const list = page.querySelector('[data-notification-list]');
		const markAll = page.querySelector('[data-notification-read-all]');
		const status = page.querySelector('[role="status"]');
		const retry = page.querySelector('[data-notification-retry]');
		const unreadCount = page.querySelector('[data-notification-count]');
		const filters = page.querySelectorAll('[data-notification-filter]');
		const options = page.querySelector('.notification-options');
		const optionsTrigger = options.querySelector('summary');
		const unreadToggle = page.querySelector('[data-notification-unread]');
		const unreadBanner = page.querySelector('[data-notification-unread-banner]');
		const viewInbox = page.querySelector('[data-notification-view="inbox"]');
		const viewSettings = page.querySelector('[data-notification-view="settings"]');
		const viewCategory = page.querySelector('[data-notification-view="category"]');
		const openSettingsBtn = page.querySelector('[data-notification-open-settings]');
		const settingsBackBtn = page.querySelector('[data-settings-back]');
		const settingsMenu = page.querySelector('[data-settings-menu]');
		const settingsStatus = page.querySelector('[data-settings-status]');
		const categoryBackBtn = page.querySelector('[data-category-back]');
		const categoryTitleEl = page.querySelector('[data-category-title]');
		const categoryListEl = page.querySelector('[data-category-list]');
		const categoryApplyBtn = page.querySelector('[data-category-apply]');
		let filter = 'matches';
		let unreadOnly = false;
		let categorySelected = false;
		let inbox;
		let loading = false;
		let userPrefs = null;
		let activePrefCategory = null;
		let draftPrefs = {};
		const relativeTime = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });
		const categoryFor = item => (item.match_id || item.tournament_id) ? 'matches' : 'general';
		const prefGroups = [
			{
				id: 'tournaments',
				title: 'Tournaments',
				subtitle: 'Officials Needed, Tournaments by same organiser, Tournaments at Familiar Grounds, News, Tournaments in Your City',
				icon: 'fa-trophy',
				items: [
					{ key: 'tourn_officials', title: 'Officials Needed', desc: 'Get notified when officials are needed.' },
					{ key: 'tourn_same_organiser', title: 'Tournaments by same organiser', desc: 'Get alerts for tournaments by organisers your team has played with.' },
					{ key: 'tourn_familiar_grounds', title: 'Tournaments at Familiar Grounds', desc: 'Stay informed on tournaments at familiar grounds.' },
					{ key: 'tourn_news', title: 'News', desc: 'Stay updated on tournament news.' },
					{ key: 'tourn_in_city', title: 'Tournaments in Your City', desc: 'Get notified when new tournaments are open in your city.' }
				]
			},
			{
				id: 'connections',
				title: 'Connections',
				subtitle: 'Followed, Team Follow',
				icon: 'fa-user-group',
				items: [
					{ key: 'conn_followed', title: 'Followed', desc: 'Get notified when someone starts following you on CricketDep.' },
					{ key: 'conn_team_follow', title: 'Team Follow', desc: 'Get summary of scores of teams you are following after match ends.' }
				]
			},
			{
				id: 'cricket_feed',
				title: 'Cricket Feed',
				subtitle: 'CricketDep Promotions, CricketDep Announcements, Videos, Reply Notification',
				icon: 'fa-newspaper',
				items: [
					{ key: 'feed_promotions', title: 'CricketDep Promotions', desc: 'Get notified when an interesting tournament is coming up in your region and all such goodies from CricketDep.' },
					{ key: 'feed_announcements', title: 'CricketDep Announcements', desc: 'Get notified about new features and exciting updates from CricketDep.' },
					{ key: 'feed_videos', title: 'Videos', desc: 'Get notified when new cricket video is posted on CricketDep.' },
					{ key: 'feed_reply', title: 'Reply Notification', desc: 'Get notified when anyone left reply on your comment in CricketDep Feed.' }
				]
			},
			{
				id: 'message',
				title: 'Message',
				subtitle: 'Direct Messages',
				icon: 'fa-comment-dots',
				items: [
					{ key: 'dm_messages', title: 'Direct Messages', desc: 'Get notified when someone sends you a message on CricketDep.' }
				]
			}
		];
		const switchSubView = mode => {
			viewInbox.hidden = mode !== 'inbox';
			viewSettings.hidden = mode !== 'settings';
			viewCategory.hidden = mode !== 'category';
			if (mode === 'settings') viewSettings.querySelector('h1')?.focus({ preventScroll: true });
			else if (mode === 'category') categoryTitleEl?.focus({ preventScroll: true });
			else page.querySelector('#notification-inbox-title')?.focus({ preventScroll: true });
		};
		async function loadNotificationSettings() {
			const res = await fetch('app/api.php?action=notification_settings_get', { cache: 'no-store' });
			const json = await res.json();
			if (json?.status === 'success' && json.data) userPrefs = json.data;
			return userPrefs;
		}
		function renderSettingsMenu() {
			settingsMenu.replaceChildren();
			prefGroups.forEach(group => {
				const btn = document.createElement('button');
				btn.type = 'button';
				btn.className = 'notif-settings-card-btn';
				const icoWrap = document.createElement('span');
				icoWrap.className = 'notif-settings-card-icon';
				icoWrap.setAttribute('aria-hidden', 'true');
				const ico = document.createElement('i');
				ico.className = `fas ${group.icon}`;
				icoWrap.append(ico);
				const txt = document.createElement('span');
				txt.className = 'notif-settings-card-text';
				const ttl = document.createElement('span');
				ttl.className = 'notif-settings-card-title';
				ttl.textContent = group.title;
				const sub = document.createElement('span');
				sub.className = 'notif-settings-card-desc';
				sub.textContent = group.subtitle;
				txt.append(ttl, sub);
				const chev = document.createElement('i');
				chev.className = 'fas fa-chevron-right notif-settings-card-chevron';
				chev.setAttribute('aria-hidden', 'true');
				btn.append(icoWrap, txt, chev);
				btn.addEventListener('click', () => openPrefCategory(group));
				settingsMenu.append(btn);
			});
		}
		function updateApplyState() {
			if (!activePrefCategory || !userPrefs) return;
			const changed = activePrefCategory.items.some(it => Number(Boolean(draftPrefs[it.key])) !== Number(Boolean(userPrefs[it.key] ?? 1)));
			categoryApplyBtn.disabled = !changed;
		}
		function openPrefCategory(group) {
			activePrefCategory = group;
			categoryTitleEl.textContent = `${group.title} - Notifications`;
			draftPrefs = { ...(userPrefs || {}) };
			categoryListEl.replaceChildren();
			group.items.forEach(it => {
				const row = document.createElement('label');
				row.className = 'notif-pref-row';
				const cb = document.createElement('input');
				cb.type = 'checkbox';
				cb.className = 'notif-pref-checkbox';
				cb.checked = Number(draftPrefs[it.key] ?? 1) === 1;
				cb.addEventListener('change', () => {
					draftPrefs[it.key] = cb.checked ? 1 : 0;
					updateApplyState();
				});
				const copy = document.createElement('span');
				copy.className = 'notif-pref-copy';
				const t = document.createElement('span');
				t.className = 'notif-pref-title';
				t.textContent = it.title;
				const d = document.createElement('span');
				d.className = 'notif-pref-desc';
				d.textContent = it.desc;
				copy.append(t, d);
				row.append(cb, copy);
				categoryListEl.append(row);
			});
			updateApplyState();
			switchSubView('category');
		}
		async function dismissNotificationItem(id) {
			const res = await fetch('app/api.php?action=notification_dismiss&include_team_logos=1', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({ id: Number(id) })
			});
			const json = await res.json();
			if (json?.status === 'success') {
				inbox = json;
				updateNotificationBadge(json.unread);
				renderList();
			}
		}
		const closeOptions = () => {
			options.open = false;
			optionsTrigger.focus();
		};
		const setUnreadOnly = enabled => {
			unreadOnly = enabled;
			unreadToggle.setAttribute('aria-pressed', String(enabled));
			unreadBanner.hidden = !enabled;
			renderList();
		};

		function renderList() {
			if (!inbox) return;
			const items = inbox.data.filter(item => categoryFor(item) === filter && (!unreadOnly || !item.read_at));
			for (const button of filters) {
				const category = button.dataset.notificationFilter;
				const hasUnread = inbox.data.some(item => categoryFor(item) === category && !item.read_at);
				button.setAttribute('aria-pressed', String(category === filter));
				button.querySelector('[data-notification-tab-unread]').hidden = !hasUnread;
				button.setAttribute('aria-label', button.textContent.trim() + (hasUnread ? ', unread notifications' : ''));
			}
			unreadCount.hidden = !inbox.unread;
			unreadCount.textContent = inbox.unread > 99 ? '99+' : String(inbox.unread);
			markAll.disabled = !inbox.unread;
			status.textContent = items.length ? '' : unreadOnly
				? 'No unread notifications in this category.'
				: filter === 'matches' ? 'No match notifications yet.'
				: 'No general notifications yet.';
			const fragment = document.createDocumentFragment();
			let group;
			let previousDay;
			const now = new Date();
			const calendarDay = date => Date.UTC(date.getFullYear(), date.getMonth(), date.getDate());
			const today = calendarDay(now);
			const weekStart = today - ((now.getDay() + 6) % 7) * 86400000;
			const monthStart = Date.UTC(now.getFullYear(), now.getMonth(), 1);
			for (const item of items) {
				const createdAt = new Date(String(item.created_at || '').replace(' ', 'T'));
				const itemDay = calendarDay(createdAt);
				const day = itemDay === today ? 'Today' : itemDay >= weekStart ? 'This week'
					: itemDay >= monthStart ? 'This month' : 'Earlier';
				if (day !== previousDay) {
					const heading = document.createElement('h2');
					heading.className = 'notification-group-heading';
					heading.textContent = day;
					group = document.createElement('ul');
					group.className = 'notification-group';
					fragment.append(heading, group);
					previousDay = day;
				}

				const entry = document.createElement('li');
				const matchProfile = inbox.match_profiles?.[item.match_id];
				const teams = matchProfile?.teams || [];
				const player = inbox.player_profiles?.[inbox.notification_players?.[item.id]];
				const destination = Boolean(
					item.team_id || item.match_id || item.leaderboard || item.opportunity_id ||
					item.tournament_id || item.ground_id || item.community_tab || item.official_role || item.profile_user_id
				);
				const actionable = destination || !item.read_at;
				const rowShell = document.createElement('div');
				rowShell.className = item.read_at ? 'notification-row-card' : 'notification-row-card is-unread';
				const row = document.createElement(actionable ? 'button' : 'div');
				if (actionable) row.type = 'button';
				row.className = item.read_at ? 'notification-inbox-item' : 'notification-inbox-item is-unread';
				const category = item.team_id ? ['Team', 'fa-shield-halved', 'team'] :
					(item.opportunity_id || item.official_role) ? ['Official', 'fa-briefcase', 'team'] :
					item.match_id ? ['Match', 'fa-baseball-bat-ball', 'match'] :
					(item.tournament_id || item.leaderboard) ? ['Tournament', 'fa-trophy', 'rank'] :
					item.ground_id ? ['Ground', 'fa-location-dot', 'match'] :
					item.community_tab === 'chat' ? ['Message', 'fa-comment-dots', 'team'] :
					item.community_tab ? ['Feed', 'fa-bullhorn', 'match'] :
					item.profile_user_id ? ['Connection', 'fa-user-plus', 'team'] : ['Account', 'fa-user', 'account'];
				const icon = document.createElement('span');
				icon.className = `notification-row-icon notification-row-icon--${category[2]}`;
				icon.setAttribute('aria-hidden', 'true');
				const symbol = document.createElement('i');
				symbol.className = `fas ${category[1]}`;
				icon.append(symbol);
				const winningTeam = teams.find(team => Number(team.id) === Number(matchProfile?.winner_id)
					&& item.message.toLowerCase().startsWith(String(team.name).toLowerCase() + ' won'));
				const teamLogo = (item.team_id && inbox.team_logos?.[item.team_id]) || winningTeam?.logo || teams.find(team => team.logo)?.logo;
				const profileImage = player?.profile_image || teamLogo;
				if (typeof profileImage === 'string' && profileImage.trim()) {
					const image = document.createElement('img');
					image.className = player?.profile_image ? 'notification-team-logo notification-player-photo' : 'notification-team-logo';
					image.alt = '';
					image.loading = 'lazy';
					image.addEventListener('load', () => symbol.remove(), { once: true });
					image.addEventListener('error', () => image.remove(), { once: true });
					image.src = profileImage.trim();
					icon.append(image);
				}
				if (!item.read_at) {
					const badgeDot = document.createElement('span');
					badgeDot.className = 'notification-icon-badge';
					icon.append(badgeDot);
					const unreadLabel = document.createElement('span');
					unreadLabel.className = 'visually-hidden';
					unreadLabel.textContent = 'Unread notification';
					row.append(unreadLabel);
				}
				const content = document.createElement('span');
				content.className = 'notification-row-content';
				const message = document.createElement('span');
				message.className = 'notification-row-message';
				const legacyReceipt = item.team_id && !item.request_player_id
					? /^Your request to join (.+) is pending\.$/.exec(item.message) : null;
				message.textContent = legacyReceipt ? `You requested to join ${legacyReceipt[1]}.` : item.message;
				const metadata = document.createElement('time');
				const time = window.formatCricDateTime(item.created_at, true);
				const daysAgo = Math.round((today - itemDay) / 86400000);
				const minutesAgo = Math.floor((now - createdAt) / 60000);
				let timeLabel = time;
				if (daysAgo > 0 && daysAgo < 30) timeLabel = relativeTime.format(-daysAgo, 'day');
				else if (daysAgo === 0 && minutesAgo >= 0) {
					timeLabel = minutesAgo === 0 ? 'Just now' : minutesAgo < 60 ? relativeTime.format(-minutesAgo, 'minute')
						: relativeTime.format(-Math.floor(minutesAgo / 60), 'hour');
				}
				if (Number.isFinite(itemDay)) metadata.dateTime = String(item.created_at).replace(' ', 'T');
				metadata.title = time;
				metadata.append(timeLabel);
				content.append(message, metadata);
				row.append(icon, content);
				if (actionable) {
					row.addEventListener('click', () => renderNotificationInbox(item.read_at ? null : { id: Number(item.id) }, item));
				}
				const itemMenu = document.createElement('details');
				itemMenu.className = 'notification-item-menu';
				const itemMenuBtn = document.createElement('summary');
				itemMenuBtn.setAttribute('aria-label', 'Notification actions');
				itemMenuBtn.innerHTML = '<i class="fas fa-ellipsis-vertical" aria-hidden="true"></i>';
				const itemMenuPanel = document.createElement('div');
				itemMenuPanel.className = 'notification-item-menu-panel';
				const toggleReadBtn = document.createElement('button');
				toggleReadBtn.type = 'button';
				toggleReadBtn.innerHTML = item.read_at
					? '<i class="far fa-circle" aria-hidden="true"></i><span>Mark as unread</span>'
					: '<i class="fas fa-check" aria-hidden="true"></i><span>Mark as read</span>';
				toggleReadBtn.addEventListener('click', e => {
					e.stopPropagation();
					itemMenu.open = false;
					renderNotificationInbox({ id: Number(item.id), unread: Boolean(item.read_at) }, null);
				});
				const removeBtn = document.createElement('button');
				removeBtn.type = 'button';
				removeBtn.className = 'is-danger';
				removeBtn.innerHTML = '<i class="far fa-trash-can" aria-hidden="true"></i><span>Remove notification</span>';
				removeBtn.addEventListener('click', e => {
					e.stopPropagation();
					itemMenu.open = false;
					dismissNotificationItem(item.id);
				});
				itemMenuPanel.append(toggleReadBtn, removeBtn);
				itemMenu.append(itemMenuBtn, itemMenuPanel);
				rowShell.append(row, itemMenu);
				entry.append(rowShell);
				if (player || teams.length) {
					const related = document.createElement('div');
                    related.className = 'notification-related';
                    related.setAttribute('role', 'group');
                    related.setAttribute('aria-label', 'Related profiles');
                    const addProfileButton = (profile, isPlayer) => {
                        const button = document.createElement('button');
                        button.type = 'button';
                        const glyph = document.createElement('i');
                        glyph.className = isPlayer ? 'fas fa-user' : 'fas fa-shield-halved';
                        glyph.setAttribute('aria-hidden', 'true');
                        button.append(glyph, profile.name);
                        button.setAttribute('aria-label', (isPlayer ? 'Player profile, ' : 'Team profile, ') + profile.name);
                        button.onclick = () => {
                            itemMenu.open = false;
                            if (isPlayer) window.viewCareerProfile(Number(profile.id), profile.name);
                            else viewTeamDetail(Number(profile.id));
                        };
                        related.append(button);
                    };
                    if (player) addProfileButton(player, true);
                    teams.forEach(team => addProfileButton(team, false));
                    itemMenuPanel.prepend(related);
				}
				group.append(entry);
			}
			list.replaceChildren(fragment);
		}

		async function renderNotificationInbox(update, selected, background = false) {
			if (loading) return;
			const followDestination = () => {
				if (selected?.match_id || selected?.leaderboard || selected?.team_id || selected?.opportunity_id ||
					selected?.tournament_id || selected?.ground_id || selected?.community_tab || selected?.official_role || selected?.profile_user_id) {
					if (selected.opportunity_id) {
						if (typeof loadMatchOfficials === 'function') loadMatchOfficials(null, null, 'opportunities');
					}
					else if (selected.match_id) viewTournamentMatchScorecard(Number(selected.match_id), selected.match_tab || 'scorecard');
					else if (selected.tournament_id) {
						if (typeof viewTournamentDetail === 'function') viewTournamentDetail(Number(selected.tournament_id), selected.tournament_tab || undefined);
					}
					else if (selected.ground_id) {
						if (typeof loadMatchOfficials === 'function') loadMatchOfficials(Number(selected.ground_id), 'ground');
					}
					else if (selected.team_id) {
						const requestPlayerId = Number(selected.request_player_id) || 0;
						viewTeamDetail(Number(selected.team_id), requestPlayerId > 0, requestPlayerId);
					}
					else if (selected.community_tab) {
						window._initialCommunityTab = String(selected.community_tab);
						window.loadCommunityHub?.();
					}
					else if (selected.official_role) {
						if (typeof loadMatchOfficials === 'function') loadMatchOfficials(null, null, String(selected.official_role));
					}
					else if (selected.profile_user_id) {
						window.viewCareerProfile?.(Number(selected.profile_user_id), '');
					}
					else loadProfile(selected.leaderboard);
					return true;
				}
				return false;
			};
			if (selected && !update && followDestination()) return;
			loading = true;
			if (!background) markAll.disabled = true;
			try {
				const result = await requestNotificationInbox(update, true);
				if (!page.isConnected) return;
				if (selected && followDestination()) return;
				const unchanged = inbox && result.unread === inbox.unread && JSON.stringify(result.data) === JSON.stringify(inbox.data)
					&& ['team_logos', 'match_profiles', 'notification_players', 'player_profiles']
						.every(key => JSON.stringify(result[key]) === JSON.stringify(inbox[key]));
				const hasUnreadMatches = result.data.some(item => categoryFor(item) === 'matches' && !item.read_at);
				const hasUnreadGeneral = result.data.some(item => categoryFor(item) !== 'matches' && !item.read_at);
				if (!inbox && !categorySelected && result.data.length && ((!hasUnreadMatches && hasUnreadGeneral) || !result.data.some(item => categoryFor(item) === 'matches'))) filter = 'general';
				inbox = result;
				if (!background || !unchanged || !retry.hidden) {
					retry.hidden = true;
					renderList();
				}
				if (selected && update) page.querySelector('[data-notification-filter][aria-pressed="true"]').focus();
			} catch {
				if (!page.isConnected || (background && inbox)) return;
				status.textContent = update ? 'Could not mark notifications as read.' : 'Could not load notifications.';
				retry.hidden = false;
				retry.onclick = () => renderNotificationInbox(update, selected);
				markAll.disabled = !inbox?.unread;
			} finally {
				loading = false;
			}
		}

		page.querySelector('[data-notification-back]').addEventListener('click', () => {
			if (canGoBack) history.back();
			else loadHome();
		});
		filters.forEach(button => button.addEventListener('click', () => {
			filter = button.dataset.notificationFilter;
			categorySelected = true;
			filters.forEach(item => item.setAttribute('aria-pressed', String(item === button)));
			renderList();
		}));
		unreadToggle.addEventListener('click', () => {
			setUnreadOnly(!unreadOnly);
			closeOptions();
		});
		page.querySelector('[data-notification-clear-unread]').addEventListener('click', () => {
			setUnreadOnly(false);
			page.querySelector('[data-notification-filter][aria-pressed="true"]').focus();
		});
		page.addEventListener('click', event => {
			if (options.open && !options.contains(event.target)) options.open = false;
			page.querySelectorAll('.notification-item-menu[open]').forEach(menu => {
				if (!menu.contains(event.target)) menu.open = false;
			});
		});
		options.addEventListener('keydown', event => {
			if (event.key === 'Escape' && options.open) {
				event.preventDefault();
				closeOptions();
			}
		});
		markAll.addEventListener('click', () => {
			closeOptions();
			renderNotificationInbox({ all: true });
		});
		openSettingsBtn?.addEventListener('click', async () => {
			options.open = false;
			settingsStatus.hidden = true;
			renderSettingsMenu();
			try { await loadNotificationSettings(); } catch (_) {}
			switchSubView('settings');
		});
		settingsBackBtn?.addEventListener('click', () => switchSubView('inbox'));
		categoryBackBtn?.addEventListener('click', () => switchSubView('settings'));
		categoryApplyBtn?.addEventListener('click', async () => {
			categoryApplyBtn.disabled = true;
			categoryApplyBtn.textContent = 'Saving…';
			try {
				const res = await fetch('app/api.php?action=notification_settings_save', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify(draftPrefs)
				});
				const json = await res.json();
				if (json?.status === 'success' && json.data) {
					userPrefs = json.data;
					settingsStatus.textContent = `${activePrefCategory?.title || 'Notification'} preferences saved.`;
					settingsStatus.hidden = false;
					switchSubView('settings');
				} else {
					categoryApplyBtn.disabled = false;
				}
			} catch (_) {
				categoryApplyBtn.disabled = false;
			} finally {
				categoryApplyBtn.textContent = 'Apply';
			}
		});
		refreshNotificationPage = () => renderNotificationInbox(null, null, true);
		page.querySelector('h1').focus({ preventScroll: true });
		renderNotificationInbox();
	}

	window.openNotificationInbox = function () {
		if (!checkUserSession()) return;
		const params = new URLSearchParams(location.search);
		const onInboxRoute = params.get('v') === 'notifications';
		if (onInboxRoute && document.getElementById('notification-inbox')) return;
		const canGoBack = !onInboxRoute || history.state?.p?.back === true;
		view('notifications.html', () => initNotificationPage(canGoBack), canGoBack ? { back: true } : undefined);
	};
	document.addEventListener('visibilitychange', () => {
		if (!document.hidden) window.refreshNotificationCount();
	});
	window.addEventListener('storage', window.refreshNotificationCount);
	window.setInterval(window.refreshNotificationCount, 30000);
	window.refreshNotificationCount();
	let headerSearchRequest = null;

	function appendHeaderSearchButton(panel, title, detail, onClick, avatarUrl) {
		const button = document.createElement('button');
		button.type = 'button';
		button.className = 'btn btn-light w-100 rounded-0 border-bottom px-3 py-2';
		button.style.textAlign = 'left';
		const name = document.createElement('span');
		name.className = 'd-block fw-semibold';
		name.textContent = title;
		button.append(name);
		if (detail) {
			const subtitle = document.createElement('small');
			subtitle.className = 'd-block text-muted';
			subtitle.textContent = detail;
			button.append(subtitle);
		}
		if (avatarUrl !== undefined) {
			const avatar = document.createElement('span');
			avatar.className = 'header-search-result-avatar';
			avatar.setAttribute('aria-hidden', 'true');
			avatar.textContent = String(title || '?').charAt(0).toUpperCase();
			if (avatarUrl) {
				const photo = document.createElement('img');
				photo.alt = '';
				photo.loading = 'lazy';
				photo.addEventListener('error', () => photo.remove(), { once: true });
				photo.src = avatarUrl;
				avatar.append(photo);
			}
			button.prepend(avatar);
			button.classList.add('has-avatar');
		}
		button.addEventListener('click', onClick);
		panel.append(button);
	}

	function appendHeaderTournamentCard(panel, tournament, onClick) {
		const card = document.createElement('button');
		card.type = 'button';
		card.className = 'w-100 cd-tourn-banner-card header-search-tournament-card';
		const tCode = tournament.tournament_code || (tournament.id ? `CD-T${String(tournament.id).padStart(4, '0')}` : '');
		card.innerHTML = `
			<span class="cd-tb-media">
				<img alt="" loading="lazy">
				<span class="cd-tb-code-chip" data-code></span>
				<span class="cd-tb-pill"></span>
			</span>
			<span class="cd-tb-body">
				<span class="cd-tb-head">
					<span class="cd-tb-logo-sm" data-logo></span>
					<span style="min-width:0;flex:1;">
						<span class="d-block cd-tb-title-txt text-truncate" data-name></span>
						<span class="cd-tb-venue-row" data-venue></span>
					</span>
				</span>
				<span class="cd-tb-meta-pills" data-pills></span>
				<span class="cd-tb-footer">
					<span data-dates></span>
					<span style="color:#146B4A;font-size:12px;">View Hub <i class="fas fa-chevron-right ms-1" style="font-size:10px;"></i></span>
				</span>
			</span>`;
		const image = card.querySelector('.cd-tb-media img');
		const fallback = 'assets/images/ground.jpg';
		image.addEventListener('error', () => { image.src = fallback; }, { once: true });
		image.src = tournament.banner_url || tournament.logo_url || fallback;
		const codeEl = card.querySelector('[data-code]');
		if (codeEl) {
			codeEl.textContent = tCode;
			codeEl.hidden = !tCode;
		}
		const status = String(tournament.status || '').trim().toLowerCase();
		const pill = card.querySelector('.cd-tb-pill');
		pill.classList.add(/completed|finished|ended/.test(status) ? 'is-done'
			: /live|running|ongoing/.test(status) ? 'is-live' : 'is-up');
		pill.textContent = status ? status.charAt(0).toUpperCase() + status.slice(1) : 'Upcoming';
		const logoEl = card.querySelector('[data-logo]');
		if (logoEl) {
			if (tournament.logo_url && !String(tournament.logo_url).includes('ground.jpg')) {
				const lImg = document.createElement('img');
				lImg.src = tournament.logo_url;
				lImg.alt = '';
				lImg.addEventListener('error', () => { logoEl.innerHTML = '<i class="fas fa-trophy"></i>'; }, { once: true });
				logoEl.append(lImg);
			} else {
				logoEl.innerHTML = '<i class="fas fa-trophy"></i>';
			}
		}
		card.querySelector('[data-name]').textContent = tournament.name || 'Tournament';
		const venue = card.querySelector('[data-venue]');
		const loc = [tournament.venue, tournament.city].filter(Boolean).join(', ');
		if (loc) {
			const pin = document.createElement('i');
			pin.className = 'fas fa-location-dot text-danger';
			pin.style.fontSize = '10px';
			const txt = document.createElement('span');
			txt.className = 'text-truncate';
			txt.textContent = loc;
			venue.append(pin, txt);
		} else {
			venue.hidden = true;
		}
		const pillsWrap = card.querySelector('[data-pills]');
		const pillItems = [];
		if (Number(tournament.overs || 0) > 0) pillItems.push({ txt: `${Number(tournament.overs)} Ov`, green: true });
		if (tournament.ball_type) pillItems.push({ txt: String(tournament.ball_type) });
		if (tournament.format) pillItems.push({ txt: String(tournament.format) });
		const tCount = Number(tournament.approved_teams_count || 0);
		const mCount = Number(tournament.scheduled_matches_count || 0);
		if (tCount > 0 || mCount > 0) pillItems.push({ txt: `${tCount} Teams · ${mCount} Matches` });
		for (const item of pillItems) {
			const chip = document.createElement('span');
			chip.className = 'cd-tb-chip' + (item.green ? ' is-green' : '');
			chip.textContent = item.txt;
			pillsWrap.append(chip);
		}
		pillsWrap.hidden = pillItems.length === 0;
		const start = tournament.start_date ? window.formatCricDateTime(tournament.start_date, false) : '';
		const end = tournament.end_date ? window.formatCricDateTime(tournament.end_date, false) : '';
		const datesEl = card.querySelector('[data-dates]');
		datesEl.innerHTML = `<i class="far fa-calendar-days text-muted me-1"></i><span></span>`;
		datesEl.querySelector('span').textContent = start && end && start !== end
			? start + ' – ' + end : start || end || 'Dates TBA';
		card.addEventListener('click', onClick);
		panel.append(card);
	}

	function appendHeaderMatchCard(panel, match, onClick) {
		const card = document.createElement('button');
		card.type = 'button';
		card.className = 'w-100 header-search-match-card';
		card.innerHTML = '<span class="header-search-match-meta"><span data-date></span><span class="cd-tb-pill"></span></span><span class="header-search-match-teams"><span data-team></span><span class="header-search-match-vs">vs</span><span data-team></span></span><span class="header-search-match-footer"><span><strong data-result></strong><span data-tournament></span></span><span class="header-search-match-ground"><span data-venue></span><span class="header-search-match-arrow" aria-hidden="true">›</span></span></span>';
		const teams = card.querySelectorAll('[data-team]');
		[match.team1, match.team2].forEach((name, index) => {
			const makeInitBadge = () => {
				const b = document.createElement('span');
				b.className = 'rounded-circle d-inline-flex align-items-center justify-content-center fw-bold text-white flex-shrink-0';
				const bg = typeof window.getTeamBadgeColor === 'function' ? window.getTeamBadgeColor(name, '') : '#006837';
				const init = typeof window.getTeamInitials === 'function' ? window.getTeamInitials(name) : String(name || 'T').slice(0, 2).toUpperCase();
				b.style.cssText = `width:22px;height:22px;background:${bg};font-size:9px;`;
				b.textContent = init;
				return b;
			};
			const rawLogo = index === 0 ? match.team1_logo : match.team2_logo;
			let mediaNode;
			if (rawLogo && (!window.isDefaultTeamLogo || !window.isDefaultTeamLogo(rawLogo))) {
				const logo = document.createElement('img');
				logo.alt = '';
				logo.loading = 'lazy';
				logo.addEventListener('error', () => logo.replaceWith(makeInitBadge()), { once: true });
				logo.src = rawLogo;
				mediaNode = logo;
			} else {
				mediaNode = makeInitBadge();
			}
			const label = document.createElement('strong');
			label.textContent = name;
			if (index === 0) teams[index].append(label, mediaNode);
			else teams[index].append(mediaNode, label);
		});
		const status = String(match.status || '').trim().toLowerCase();
		const pill = card.querySelector('.cd-tb-pill');
		const live = /^(running|live|ongoing)$/.test(status);
		pill.classList.add(live ? 'is-live' : status === 'completed' ? 'is-done' : 'is-up');
		pill.textContent = live ? 'Live' : status ? status.charAt(0).toUpperCase() + status.slice(1) : 'Upcoming';
		const matchDate = match.start_time ? window.formatCricDateTime(match.start_time, true) : '';
		card.querySelector('[data-date]').textContent = [matchDate, match.match_code || '#' + match.id]
			.filter(Boolean).join(' • ');
		const result = card.querySelector('[data-result]');
		result.textContent = status === 'completed' ? formatCricketMatchResult(match) : '';
		result.hidden = !result.textContent;
		const tournament = card.querySelector('[data-tournament]');
		tournament.textContent = match.tournament_name || '';
		tournament.hidden = !tournament.textContent;
		const venue = card.querySelector('[data-venue]');
		venue.textContent = match.venue || '';
		venue.hidden = !venue.textContent;
		card.addEventListener('click', onClick);
		panel.append(card);
	}

	function openHeaderSearchResults(dropdown, category, query) {
		dropdown.style.display = 'none';
		const dialog = document.createElement('dialog');
		dialog.className = 'header-search-results';
		dialog.setAttribute('aria-label', 'Search results');
		dialog.innerHTML = '<header><button type="button" aria-label="Back to search"><i class="fas fa-arrow-left"></i></button><input type="search" aria-label="Edit search query" placeholder="Search cricket"></header><nav aria-label="Search categories"></nav><section></section>';
		const input = dialog.querySelector('input');
		input.value = query;
		dialog.querySelector('header button').addEventListener('click', () => dialog.close());
		let searchTimer;
		let activeCategory = category;
		dialog.addEventListener('close', () => {
			clearTimeout(searchTimer);
			headerSearchRequest?.abort();
			dialog.remove();
		}, { once: true });
		const tabs = dialog.querySelector('nav');
		const list = dialog.querySelector('section');
		for (const item of headerSearchCategories) {
			const tab = document.createElement('button');
			tab.type = 'button';
			tab.textContent = item.label;
			tab.setAttribute('aria-pressed', String(item === category));
			tab.addEventListener('click', () => {
				tabs.querySelector('[aria-pressed="true"]').setAttribute('aria-pressed', 'false');
				tab.setAttribute('aria-pressed', 'true');
				try { tab.scrollIntoView({ behavior: 'smooth', inline: 'center', block: 'nearest' }); } catch (e) {}
				activeCategory = item;
				clearTimeout(searchTimer);
				showHeaderSearchResults(list, item, input.value.trim());
			});
			tabs.append(tab);
		}
		input.addEventListener('input', () => {
			document.getElementById('header-search-input').value = input.value;
			headerSearchRequest?.abort();
			clearTimeout(searchTimer);
			list.replaceChildren();
			searchTimer = setTimeout(() => showHeaderSearchResults(list, activeCategory, input.value.trim()), 200);
		});
		document.body.append(dialog);
		dialog.showModal();
		try { tabs.querySelector('[aria-pressed="true"]')?.scrollIntoView({ inline: 'center', block: 'nearest' }); } catch (e) {}
		showHeaderSearchResults(list, category, query);
	}

	async function showHeaderSearchResults(panel, category, query) {
		headerSearchRequest?.abort();
		const request = new AbortController();
		headerSearchRequest = request;
		panel.replaceChildren();

		panel.scrollTop = 0;
		if (!query) {
			panel.textContent = 'Enter a search term.';
			return;
		}
		const message = document.createElement('div');
		message.className = 'px-3 py-2 small text-muted';
		message.setAttribute('role', 'status');
		message.textContent = 'Searching…';
		panel.append(message);
		const filter = query.toLowerCase();
		try {
			const suffix = (category.query || ['list', 'list_all_players'].includes(category.action)) ? '&q=' + encodeURIComponent(query) : '';
			const response = await fetch('app/api.php?action=' + category.action + suffix, { signal: request.signal });
			if (!response.ok) throw new Error('Search request failed');
			const result = await response.json();
			if (!Array.isArray(result.data)) throw new Error('Search results unavailable');
			if (request.signal.aborted) return;
			const rows = category.fields.length ? result.data.filter(row => category.fields.some(
				field => String(row[field] || '').toLowerCase().includes(filter))) : result.data;
			const seen = new Set();
			for (const row of rows) {
				if (seen.has(row.id)) continue;
				seen.add(row.id);
				const openResult = () => {
					saveRecentSearch(query);
					panel.closest('dialog').close();
					category.open(row);
				};
				if (category.render) category.render(panel, row, openResult);
				else {
					const isPlayerCategory = category.action === 'list_all_players' || category.action.startsWith('search_cricket_roles');
					const rowAvatar = row.profile_image || row.logo || row.logo_url || (isPlayerCategory
						? ((typeof window.getUniquePlayerAvatar === 'function')
							? window.getUniquePlayerAvatar(row.name, row.cricket_role || 'Batsman')
							: 'assets/images/avatars/avatar_batsman.png?v=4')
						: '');
					appendHeaderSearchButton(panel, category.title(row), category.detail(row), openResult, rowAvatar);
				}
			}
			if (seen.size) message.remove();
			else message.textContent = 'No results in ' + category.label.toLowerCase() + '.';
		} catch (error) {
			if (!request.signal.aborted) message.textContent = 'Search unavailable. Try again.';
		}
	}

	window.handleHeaderSearch = function (rawQuery) {
		headerSearchRequest?.abort();
		const dd = document.getElementById('header-search-dropdown');
		if (!dd) return;
		const q = String(rawQuery || '').trim();
		if (!q) {
			window.showHeaderSearchHome();
			return;
		}
		dd.replaceChildren();
		dd.style.display = 'block';
		for (const category of headerSearchCategories) {
			appendHeaderSearchButton(dd, q + ' in: ' + category.label, '',
				() => openHeaderSearchResults(dd, category, q));
		}
	};
	document.addEventListener('focusin', (e) => {
		const inp = document.getElementById('header-search-input');
		if (inp && e.target === inp) {
			window.handleHeaderSearch(inp.value);
		}
	});
	document.addEventListener('click', (e) => {
		const dd = document.getElementById('header-search-dropdown');
		const inp = document.getElementById('header-search-input');
		if (dd && inp && !e.composedPath().includes(dd) && e.target !== inp) {
			dd.style.display = 'none';
		}
	});

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', window.syncTournamentOrganizerUI);
	} else {
		window.syncTournamentOrganizerUI();
	}
	window.openMyOfficialReviews = function () {
		let lu = null;
		try { lu = JSON.parse(localStorage.getItem('user') || 'null'); } catch (e) { }
		if (!lu || !lu.id) return;
		window.openOfficialProfileModal(lu.id, lu.name || 'User', 'Scorer & Organizer', 'reviews');
	};
	window.refreshOrgReviewsPill = function () {
		const pill = document.getElementById('org-reviews-pill');
		if (!pill) return;
		let lu = null;
		try { lu = JSON.parse(localStorage.getItem('user') || 'null'); } catch (e) { }
		if (!lu || !lu.id) return;
		fetch(`app/api.php?action=get_official_profile&user_id=${encodeURIComponent(lu.id)}&_t=${Date.now()}`)
			.then(r => r.json())
			.then(res => {
				if (res && res.status === 'success' && res.official) {
					const avg = Number(res.official.avg_rating || 0).toFixed(1);
					const cnt = Number(res.official.review_count || 0);
					pill.innerHTML = cnt > 0
						? `<i class="fas fa-star"></i><span>${avg} · ${cnt} ${cnt === 1 ? 'Review' : 'Reviews'}</span>`
						: `<i class="fas fa-star"></i><span>0 Reviews</span>`;
				}
			}).catch(() => { });
	};

	const mainCtn = document.getElementById('main-container');
	if (mainCtn && typeof MutationObserver !== 'undefined') {
		new MutationObserver(() => {
			window.syncTournamentOrganizerUI();
			if (document.getElementById('org-reviews-pill')) window.refreshOrgReviewsPill();
		}).observe(mainCtn, { childList: true });
	}

	// ── Official / Scorer / Organizer Profile Modal (Connected to Organized Hub + Reviews) ──
	window.openOfficialProfileModal = function (userId, officialName, roleLabel, initialTab = 'about') {
		let modalEl = document.getElementById('officialProfileModal');
		if (!modalEl) {
			const html = `
			<div class="modal fade" id="officialProfileModal" tabindex="-1" aria-hidden="true">
				<div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
					<div class="modal-content border-0 shadow-lg rounded-4" style="background:#f8fafc;">
						<div class="modal-header border-0 text-white" style="background-color:#006837;">
							<h6 class="modal-title fw-bold mb-0"><i class="fas fa-id-badge me-2"></i>Official Profile</h6>
							<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
						</div>
						<div class="modal-body p-3" id="official-profile-body">
							<div class="text-center py-4 text-muted"><i class="fas fa-spinner fa-spin me-2"></i>Loading profile...</div>
						</div>
					</div>
				</div>
			</div>`;
			document.body.insertAdjacentHTML('beforeend', html);
			modalEl = document.getElementById('officialProfileModal');
		}
		const bodyEl = document.getElementById('official-profile-body');
		if (bodyEl) bodyEl.innerHTML = `<div class="text-center py-4 text-muted"><i class="fas fa-spinner fa-spin me-2"></i>Loading profile...</div>`;
		if (modalEl && typeof bootstrap !== 'undefined') bootstrap.Modal.getOrCreateInstance(modalEl).show();

		const esc = (s) => String(s || '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
		const qs = `user_id=${encodeURIComponent(userId || 0)}&name=${encodeURIComponent(officialName || '')}&_t=${Date.now()}`;
		fetch(`app/api.php?action=get_official_profile&${qs}`)
			.then(r => r.json())
			.then(res => {
				if (!res || res.status !== 'success' || !res.official) {
					if (bodyEl) bodyEl.innerHTML = `<div class="alert alert-warning mb-0">Could not load official profile.</div>`;
					return;
				}
				const o = res.official;
				const matches = Array.isArray(res.matches) ? res.matches : [];
				const tourns = Array.isArray(res.tournaments) ? res.tournaments : [];
				const reviews = Array.isArray(res.reviews) ? res.reviews : [];
				let lu = null;
				try { lu = JSON.parse(localStorage.getItem('user') || 'null'); } catch (e) { }
				const isOwn = lu && o.id && Number(lu.id) === Number(o.id);
				const ava = o.profile_image || 'assets/images/avatars/avatar_batsman.png?v=4';
				const locStr = [o.city, o.state].filter(Boolean).join(', ');
				const starsHtml = (rating) => [1, 2, 3, 4, 5].map(i => `<i class="fas fa-star" style="font-size:12px;color:${i <= Math.round(rating) ? '#f59e0b' : '#cbd5e1'};"></i>`).join('');

				window._opActiveTab = initialTab || 'about';
				window._opSelectedRating = 5;
				window._opRender = () => {
					const tab = window._opActiveTab || 'about';
					const tabBtn = (id, lbl) => `<button type="button" class="btn btn-sm flex-fill fw-bold py-2 bg-transparent ${tab === id ? 'text-danger' : 'text-secondary'}" style="border:none;border-bottom:${tab === id ? '2.5px solid #dc2626' : '2.5px solid transparent'};border-radius:0;font-size:12.5px;" onclick="window._opActiveTab='${id}';window._opRender();">${lbl}</button>`;

					let tabContent = '';
					if (tab === 'about') {
						tabContent = `
						<div class="row g-2 mb-3">
							<div class="col-6 col-sm-3"><div class="bg-white border rounded-3 p-2.5 text-center"><div class="fw-bold text-dark" style="font-size:18px;">${o.matches_scored}</div><div class="text-muted" style="font-size:10.5px;font-weight:700;">MATCHES SCORED</div></div></div>
							<div class="col-6 col-sm-3"><div class="bg-white border rounded-3 p-2.5 text-center"><div class="fw-bold text-success" style="font-size:18px;">${o.tournaments_hosted}</div><div class="text-muted" style="font-size:10.5px;font-weight:700;">TOURNS HOSTED</div></div></div>
							<div class="col-6 col-sm-3"><div class="bg-white border rounded-3 p-2.5 text-center"><div class="fw-bold text-primary" style="font-size:18px;">${o.matches_organized}</div><div class="text-muted" style="font-size:10.5px;font-weight:700;">ORGANIZED</div></div></div>
							<div class="col-6 col-sm-3"><div class="bg-white border rounded-3 p-2.5 text-center"><div class="fw-bold text-danger" style="font-size:18px;">${o.live_count}</div><div class="text-muted" style="font-size:10.5px;font-weight:700;">LIVE NOW</div></div></div>
						</div>
						<div class="bg-white border rounded-3 p-3">
							<div class="fw-bold text-dark mb-2" style="font-size:13.5px;">Scorer &amp; Organizer Details</div>
							<div class="d-flex justify-content-between py-2 border-bottom small"><span class="text-muted">Matches Scored</span><strong class="text-dark">${o.matches_scored}</strong></div>
							<div class="d-flex justify-content-between py-2 border-bottom small"><span class="text-muted">Tournaments Hosted</span><strong class="text-dark">${o.tournaments_hosted}</strong></div>
							<div class="d-flex justify-content-between py-2 border-bottom small"><span class="text-muted">Completed Matches</span><strong class="text-dark">${o.completed_count}</strong></div>
							<div class="d-flex justify-content-between py-2 border-bottom small"><span class="text-muted">Last Date of Scoring</span><strong class="text-dark">${o.last_scoring_date ? esc(window.formatCricDateTime(o.last_scoring_date, false)) : '—'}</strong></div>
							<div class="d-flex justify-content-between py-2 small"><span class="text-muted">Location</span><strong class="text-dark">${locStr ? esc(locStr) : '—'}</strong></div>
							${isOwn ? `<div class="mt-3 pt-2 border-top text-end"><button type="button" class="btn btn-sm btn-outline-success rounded-pill fw-bold px-3" data-bs-dismiss="modal" onclick="if(typeof loadProfile==='function')loadProfile('organized');">Open Organized Hub <i class="fas fa-arrow-right ms-1"></i></button></div>` : ''}
						</div>`;
					} else if (tab === 'matches') {
						tabContent = matches.length === 0
							? `<div class="bg-white border rounded-3 p-4 text-center text-muted small">No matches scored or organized yet.</div>`
							: matches.map(m => {
								const isLive = m.status === 'running' || m.status === 'live';
								const isUp = m.status === 'upcoming';
								const sb = Array.isArray(m.teamScoreboard) ? m.teamScoreboard : [];
								const ov0 = sb[0] ? `${Math.floor((sb[0].ballsPlayed || 0) / 6)}.${(sb[0].ballsPlayed || 0) % 6} Ov` : '';
								const ov1 = sb[1] ? `${Math.floor((sb[1].ballsPlayed || 0) / 6)}.${(sb[1].ballsPlayed || 0) % 6} Ov` : '';
								const s0 = sb[0] ? `${sb[0].totalRunScored || 0}/${sb[0].wicketFall || 0}` : '—';
								const s1 = sb[1] ? `${sb[1].totalRunScored || 0}/${sb[1].wicketFall || 0}` : '—';
								const dtTxt = m.start_time ? window.formatCricDateTime(m.start_time, true) : '';
								const metaTxt = [dtTxt, m.venue ? esc(m.venue) : ''].filter(Boolean).join(' &nbsp;|&nbsp; ');
								const pillCls = isLive ? 'is-live' : (isUp ? 'is-up' : 'is-done');
								const pillTxt = isLive ? '<span class="cd-vs-dot"></span>Live' : (isUp ? 'Upcoming' : 'Result');
								return `<div class="cd-compact-card" data-bs-dismiss="modal" onclick="if(typeof viewSavedScorecard==='function')viewSavedScorecard(${Number(m.id)});">
									<div class="cd-cmp-head">
										<div style="min-width:0;flex:1;">
											<div class="cd-cmp-title">${m.tournament_name ? esc(m.tournament_name) : 'Friendly Match'}${m.round_name ? `<span>, ${esc(m.round_name)}</span>` : ''}</div>
											${metaTxt ? `<div class="cd-cmp-meta">${metaTxt}</div>` : ''}
										</div>
										<span class="cd-vs-pill ${pillCls}">${pillTxt}</span>
									</div>
									<div class="cd-cmp-div"></div>
									<div class="cd-cmp-teams">
										<div class="cd-cmp-row">
											<span class="cd-cmp-name">${esc(m.team1 || 'Team A')}</span>
											<span class="cd-cmp-score">${s0}${ov0 ? `<em>(${ov0})</em>` : ''}</span>
										</div>
										<div class="cd-cmp-row">
											<span class="cd-cmp-name">${esc(m.team2 || 'Team B')}</span>
											<span class="cd-cmp-score">${s1}${ov1 ? `<em>(${ov1})</em>` : ''}</span>
										</div>
									</div>
									<div class="cd-cmp-div"></div>
									<div class="cd-cmp-foot">
										<span class="cd-cmp-verdict">${(window.formatMatchVerdictHighlight ? window.formatMatchVerdictHighlight(m.winner ? m.winner + ' won' : (isLive ? 'Match in progress' : 'Match completed')) : (m.winner ? esc(m.winner) + ' won' : (isLive ? 'Match in progress' : 'Match completed')))}</span>
										<div class="cd-cmp-links">
											<button type="button" class="cd-cmp-link" data-bs-dismiss="modal" onclick="event.stopPropagation();if(typeof viewSavedScorecard==='function')viewSavedScorecard(${Number(m.id)});">Scorecard &rsaquo;</button>
										</div>
									</div>
								</div>`;
							}).join('');
					} else if (tab === 'tournaments') {
						tabContent = tourns.length === 0
							? `<div class="bg-white border rounded-3 p-4 text-center text-muted small">No tournaments hosted yet.</div>`
							: tourns.map(t => `<div class="bg-white border rounded-3 p-3 mb-2 d-flex justify-content-between align-items-center gap-2">
								<div>
									<div class="fw-bold text-dark" style="font-size:13.5px;">${esc(t.name)}</div>
									<div class="text-muted" style="font-size:11px;">${esc(t.format || 'Tournament')} • ${t.overs || 20} Overs${t.venue ? ' • ' + esc(t.venue) : ''}</div>
								</div>
								<button type="button" class="btn btn-sm btn-outline-success rounded-pill px-3 fw-bold" style="font-size:11px;" data-bs-dismiss="modal" onclick="if(typeof viewTournament==='function')viewTournament(${Number(t.id)});">Open</button>
							</div>`).join('');
					} else {
						const formHtml = (o.id && !isOwn) ? `
						<div class="bg-white border rounded-3 p-3 mb-3">
							<div class="fw-bold text-dark mb-2" style="font-size:13px;">Rate &amp; Review ${esc(o.name)}</div>
							<div class="d-flex align-items-center gap-2 mb-2">
								${[1, 2, 3, 4, 5].map(st => `<i class="fas fa-star" style="font-size:20px;cursor:pointer;color:${st <= window._opSelectedRating ? '#f59e0b' : '#cbd5e1'};" onclick="window._opSelectedRating=${st};window._opRender();"></i>`).join('')}
							</div>
							<textarea id="op-review-comment" class="form-control form-control-sm mb-2" rows="2" placeholder="Write feedback about scoring / organizing..."></textarea>
							<button type="button" class="btn btn-sm btn-success fw-bold rounded-pill px-3" onclick="window._opSubmitReview(${o.id}, '${esc(o.name).replace(/'/g, "\\'")}', '${esc(roleLabel || '').replace(/'/g, "\\'")}')">Submit Review</button>
						</div>` : '';
						const listHtml = reviews.length === 0
							? `<div class="bg-white border rounded-3 p-4 text-center text-muted small">No reviews yet.</div>`
							: reviews.map(r => `<div class="bg-white border rounded-3 p-3 mb-2">
								<div class="d-flex justify-content-between align-items-center mb-1">
									<div>
										<strong class="text-dark small">${esc(r.reviewer_name)}</strong>
										${r.created_at ? `<span class="text-muted ms-2" style="font-size:10.5px;">${esc(window.formatCricDateTime(r.created_at, false))}</span>` : ''}
									</div>
									<span>${starsHtml(r.rating)} <strong class="small text-dark ms-1">${r.rating}/5</strong></span>
								</div>
								${r.comment ? `<div class="text-secondary small">${esc(r.comment)}</div>` : ''}
							</div>`).join('');
						tabContent = formHtml + listHtml;
					}

					bodyEl.innerHTML = `
					<div class="bg-white border rounded-4 p-3 mb-3 d-flex align-items-center gap-3 flex-wrap">
						<img src="${esc(ava)}" class="rounded-circle border flex-shrink-0" style="width:62px;height:62px;object-fit:cover;" onerror="this.src='assets/images/avatars/avatar_batsman.png?v=4'">
						<div class="flex-grow-1 min-w-0">
							<div class="fw-bold text-dark" style="font-size:17px;">${esc(o.name)}</div>
							<div class="text-muted small">${esc(roleLabel || 'Scorer & Organizer')}${locStr ? ' • ' + esc(locStr) : ''}</div>
							<div class="d-flex align-items-center gap-2 mt-1">
								<span class="fw-bold text-dark small">${o.avg_rating || '0.0'}</span>
								<span>${starsHtml(o.avg_rating || 0)}</span>
								<span class="text-muted" style="font-size:11.5px;">(${o.review_count || 0} reviews)</span>
							</div>
						</div>
						${o.id ? `<button type="button" id="op-share-rev-btn" class="btn btn-sm btn-outline-success rounded-pill fw-bold px-3 d-inline-flex align-items-center gap-1" style="font-size:11.5px;" onclick="window._opShareReviewLink(${o.id}, '${esc(o.name).replace(/'/g, "\\'")}')"><i class="fas fa-share-nodes"></i><span>Share Review Link</span></button>` : ''}
					</div>
					<div class="d-flex border-bottom bg-white rounded-top-3 mb-3">
						${tabBtn('about', 'About')}
						${tabBtn('reviews', `Reviews (${reviews.length})`)}
					</div>
					${tabContent}`;
				};

				window._opShareReviewLink = (offId, offName) => {
					const shareUrl = `${window.location.origin}/?v=home&review_official=${encodeURIComponent(offId)}`;
					const btn = document.getElementById('op-share-rev-btn');
					const markCopied = () => {
						if (btn) {
							btn.innerHTML = '<i class="fas fa-check"></i><span>Link Copied!</span>';
							setTimeout(() => { btn.innerHTML = '<i class="fas fa-share-nodes"></i><span>Share Review Link</span>'; }, 2200);
						}
					};
					if (navigator.share) {
						navigator.share({
							title: `Rate ${offName} on CricketDep`,
							text: `Share your rating & review for ${offName} (Scorer / Organizer):`,
							url: shareUrl
						}).catch(() => {
							if (navigator.clipboard) navigator.clipboard.writeText(shareUrl).then(markCopied).catch(() => prompt('Copy review link:', shareUrl));
						});
					} else if (navigator.clipboard) {
						navigator.clipboard.writeText(shareUrl).then(markCopied).catch(() => prompt('Copy review link:', shareUrl));
					} else {
						prompt('Copy review link:', shareUrl);
					}
				};

				window._opSubmitReview = (offId, offName, rLbl) => {
					const cEl = document.getElementById('op-review-comment');
					fetch('app/api.php?action=submit_official_review', {
						method: 'POST',
						headers: { 'Content-Type': 'application/json' },
						body: JSON.stringify({ official_user_id: offId, rating: window._opSelectedRating || 5, comment: cEl ? cEl.value : '' })
					}).then(r => r.json()).then(resp => {
						if (resp && resp.status === 'success') {
							window.openOfficialProfileModal(offId, offName, rLbl);
						} else {
							alert((resp && resp.message) || 'Could not submit review.');
						}
					}).catch(() => alert('Network error submitting review.'));
				};

				window._opRender();
			})
			.catch(() => {
				if (bodyEl) bodyEl.innerHTML = `<div class="alert alert-danger mb-0">Failed to load official profile.</div>`;
			});
	};

	window.formatCricDateTime = function (val, includeTime = true) {
		if (val === null || val === undefined) return '—';
		const raw = String(val).trim();
		if (!raw || raw === '—') return '—';
		const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
		const m = raw.match(/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[T\s](\d{1,2}):(\d{2})(?::(\d{2}))?)?/);
		let day, monIdx, yr2, hrs, mins, hasTime = false;
		if (m) {
			yr2 = String(m[1]).slice(-2);
			monIdx = parseInt(m[2], 10) - 1;
			day = parseInt(m[3], 10);
			if (monIdx < 0 || monIdx > 11 || isNaN(day)) return raw;
			if (includeTime && m[4] !== undefined && m[5] !== undefined) {
				hrs = parseInt(m[4], 10);
				mins = parseInt(m[5], 10);
				if (!(hrs === 0 && mins === 0 && (!m[6] || parseInt(m[6], 10) === 0))) {
					hasTime = true;
				}
			}
		} else {
			const d = new Date(raw);
			if (isNaN(d.getTime())) return raw;
			day = d.getDate();
			monIdx = d.getMonth();
			yr2 = String(d.getFullYear()).slice(-2);
			if (includeTime && /(?:T|\s)\d{1,2}:\d{2}/.test(raw)) {
				hrs = d.getHours();
				mins = d.getMinutes();
				if (!(hrs === 0 && mins === 0)) hasTime = true;
			}
		}
		const datePart = `${day} ${months[monIdx]} ${yr2}`;
		if (!hasTime) return datePart;
		const ampm = hrs >= 12 ? 'PM' : 'AM';
		const h12 = (hrs % 12) || 12;
		return `${datePart} · ${h12}:${String(mins).padStart(2, '0')} ${ampm}`;
	};

	const normalizeRawDatesInNode = (root) => {
		if (!root || root.nodeType !== 1) return;
		const skipTags = new Set(['INPUT', 'TEXTAREA', 'SELECT', 'OPTION', 'SCRIPT', 'STYLE', 'CODE', 'PRE']);
		const rawDateRe = /\b(20\d{2})-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])(?:[T\s](\d{2}):(\d{2})(?::(\d{2}))?)?\b/g;
		const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
			acceptNode: (node) => {
				if (!node.nodeValue || !/\b20\d{2}-/.test(node.nodeValue)) return NodeFilter.FILTER_REJECT;
				const p = node.parentElement;
				if (!p || skipTags.has(p.tagName) || p.isContentEditable) return NodeFilter.FILTER_REJECT;
				return NodeFilter.FILTER_ACCEPT;
			}
		});
		const nodes = [];
		let n;
		while ((n = walker.nextNode())) nodes.push(n);
		nodes.forEach((txtNode) => {
			const updated = txtNode.nodeValue.replace(rawDateRe, (full) => window.formatCricDateTime(full, true));
			if (updated !== txtNode.nodeValue) txtNode.nodeValue = updated;
		});
	};

	let _dateNormTimer = null;
	const scheduleDateNormalize = () => {
		if (_dateNormTimer) clearTimeout(_dateNormTimer);
		requestAnimationFrame(() => normalizeRawDatesInNode(document.body));
		_dateNormTimer = setTimeout(() => {
			_dateNormTimer = null;
			normalizeRawDatesInNode(document.body);
		}, 120);
	};

	const initDateNormalizer = () => {
		window.formatTournDateTime = (dt) => window.formatCricDateTime(dt, true);
		normalizeRawDatesInNode(document.body);
		const obs = new MutationObserver(scheduleDateNormalize);
		if (document.body) obs.observe(document.body, { childList: true, subtree: true, characterData: true });
		window.addEventListener('hashchange', scheduleDateNormalize);
		window.addEventListener('popstate', scheduleDateNormalize);
	};
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initDateNormalizer);
	else initDateNormalizer();

	const checkReviewDeepLink = () => {
		try {
			const params = new URLSearchParams(window.location.search);
			const revOffId = params.get('review_official');
			if (revOffId && Number(revOffId) > 0 && localStorage.getItem('user')) {
				params.delete('review_official');
				const cleanSearch = params.toString();
				history.replaceState(history.state, '', `${window.location.pathname}${cleanSearch ? '?' + cleanSearch : ''}${window.location.hash}`);
				setTimeout(() => window.openOfficialProfileModal(Number(revOffId), '', 'Scorer & Organizer', 'reviews'), 350);
			}
		} catch (e) { }
	};
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', checkReviewDeepLink);
	else checkReviewDeepLink();

	// Make Home Recent Match cards clickable anywhere on the card to open the match scorecard
	if (typeof window.renderRecentMatchCard === 'function') {
		const _origRenderRecent = window.renderRecentMatchCard;
		window.renderRecentMatchCard = function (m) {
			const html = _origRenderRecent.apply(this, arguments);
			if (!m || !m.id || typeof html !== 'string') return html;
			return html.replace(
				/<div class="mockup-recent-card"/,
				`<div class="mockup-recent-card" data-match-id="${Number(m.id)}"`
			);
		};
	}

	document.addEventListener('click', (e) => {
		const card = e.target && e.target.closest ? e.target.closest('.mockup-recent-card') : null;
		if (!card) return;
		if (e.target.closest('button, a, input, select')) return;
		let matchId = Number(card.getAttribute('data-match-id') || 0);
		if (!matchId) {
			const btn = card.querySelector('[onclick*="viewSavedScorecard("]');
			const onclickAttr = btn ? (btn.getAttribute('onclick') || '') : '';
			const m = onclickAttr.match(/viewSavedScorecard\((\d+)/);
			if (m) matchId = Number(m[1]);
		}
		if (matchId > 0 && typeof window.viewSavedScorecard === 'function') {
			window.viewSavedScorecard(matchId);
		}
	});

	// Helper to split "62/0 (5.0 Ov)" into score pill + overs line
	const splitScoreOv = (raw) => {
		const s = String(raw || '').trim();
		if (!s || s === '-' || /yet to bat/i.test(s)) return { sc: 'Yet to bat', ov: '&nbsp;', muted: true };
		const m = s.match(/^(.+?)\s*(\([^)]+\))$/);
		if (m) return { sc: m[1].trim(), ov: m[2].trim(), muted: false };
		return { sc: s, ov: '&nbsp;', muted: false };
	};

	// Clean crest helper so stale classes/margins from source cards never squish or offset team logos
	const buildCleanCrestHtml = (src, name) => {
		const cleanName = String(name || 'T').trim();
		const words = cleanName.split(/\s+/);
		const initials = words.length > 1 ? (words[0][0] + words[words.length - 1][0]).toUpperCase() : cleanName.slice(0, 2).toUpperCase();
		const safeName = cleanName.replace(/"/g, '&quot;');
		if (src && !/unsplash\.com|placeholder/i.test(src)) {
			return `<img src="${String(src).replace(/"/g, '&quot;')}" alt="${safeName}" onerror="this.style.display='none';if(this.nextElementSibling)this.nextElementSibling.style.display='flex';">`
				+ `<span style="display:none;width:100%;height:100%;align-items:center;justify-content:center;font-weight:800;font-size:14px;color:#0F172A;">${initials}</span>`;
		}
		return `<span style="display:flex;width:100%;height:100%;align-items:center;justify-content:center;font-weight:800;font-size:14px;color:#0F172A;">${initials}</span>`;
	};

	const buildHybridVsCardHtml = ({ headerTitle, metaLine, statusLabel, statusType, t1, t2, verdictText, momHtml, linksHtml, ctaText, ctaOnclick, extraTopHtml }) => {
		const s1 = splitScoreOv(t1.score);
		const s2 = splitScoreOv(t2.score);
		const pillCls = statusType === 'live' ? 'is-live' : (statusType === 'up' ? 'is-up' : 'is-done');
		const dotHtml = statusType === 'live' ? '<span class="cd-vs-dot"></span>' : '';
		return `
			<div class="cd-vs-head">
				<div style="min-width:0;flex:1;">
					<div class="cd-vs-title">${headerTitle}</div>
					<div class="cd-vs-meta">${metaLine}</div>
				</div>
				<div style="display:flex;align-items:center;gap:6px;flex-shrink:0;">
					<span class="cd-vs-pill ${pillCls}">${dotHtml}${statusLabel}</span>
					${extraTopHtml || ''}
				</div>
			</div>
			<div class="cd-vs-div"></div>
			<div class="cd-vs-body">
				<div class="cd-vs-grid">
					<div class="cd-vs-team">
						<div class="cd-vs-crest">${t1.logoHtml}</div>
						<div class="cd-vs-tname">${t1.name}</div>
						<span class="cd-vs-score ${s1.muted ? 'is-muted' : ''}"><span>${s1.sc}</span></span>
						<span class="cd-vs-ov">${s1.ov}</span>
					</div>
					<div class="cd-vs-mid">
						<div class="cd-vs-vline"></div>
						<span class="cd-vs-badge">VS</span>
						<div class="cd-vs-vline"></div>
					</div>
					<div class="cd-vs-team">
						<div class="cd-vs-crest">${t2.logoHtml}</div>
						<div class="cd-vs-tname">${t2.name}</div>
						<span class="cd-vs-score ${s2.muted ? 'is-muted' : ''}"><span>${s2.sc}</span></span>
						<span class="cd-vs-ov">${s2.ov}</span>
					</div>
				</div>
				${verdictText ? `<div class="cd-vs-strip ${statusType === 'live' ? 'is-live' : ''}"><span class="cd-vs-strip-txt">${window.formatMatchVerdictHighlight ? window.formatMatchVerdictHighlight(verdictText) : verdictText}</span>${momHtml || ''}</div>` : ''}
				${linksHtml ? `<div class="cd-vs-links">${linksHtml}</div>` : ''}
				<button type="button" class="cd-vs-cta" onclick="${ctaOnclick}">
					<span style="width:14px;"></span>
					<span>${ctaText}</span>
					<span>&rsaquo;</span>
				</button>
			</div>`;
	};

	// Unify Home .mockup-recent-card and Tournament .tv-match-result-card into the Final Hybrid Black & White Design
	const unifyHomeMatchCards = () => {
		const cards = document.querySelectorAll('.mockup-recent-card:not([data-cd-unified])');
		cards.forEach((card) => {
			card.setAttribute('data-cd-unified', '1');
			try {
				const topRow = card.querySelector('.mockup-match-top');
				const tournEl = card.querySelector('div[style*="letter-spacing: 0.5px"]');
				const titleEl = card.querySelector('.mockup-match-name');
				const venueEl = card.querySelector('.mockup-match-venue');
				const dateEl = card.querySelector('.mockup-match-date');
				const scoreBox = card.querySelector('.p-3.rounded-4');
				if (!scoreBox || !topRow) return;

				const badges = Array.from(topRow.querySelectorAll('.badge')).map(b => b.textContent.trim()).filter(Boolean);
				const statusRaw = (badges[0] || 'COMPLETED').toUpperCase();
				const isLive = /LIVE|RUNNING/.test(statusRaw);
				const isUp = /UPCOMING/.test(statusRaw);
				const statusType = isLive ? 'live' : (isUp ? 'up' : 'done');
				const statusLabel = isLive ? 'Live' : (isUp ? 'Upcoming' : 'Result');
				const roundBadge = badges.find(b => !/^(FINISH|COMPLETED|LIVE|UPCOMING|TOURNAMENT MATCH|BILATERAL SERIES|INDIVIDUAL MATCH)$/i.test(b)) || '';

				const tournName = tournEl ? tournEl.textContent.trim() : '';
				const headerTitle = tournName
					? `${tournName}${roundBadge ? `<span>, ${roundBadge}</span>` : ''}`
					: (titleEl ? titleEl.textContent.trim() : 'Cricket Match');
				const dateTxt = dateEl ? dateEl.textContent.trim() : '';
				const venueTxt = venueEl ? venueEl.textContent.trim() : '';
				const metaLine = [dateTxt, venueTxt].filter(Boolean).join(' &nbsp;|&nbsp; ');

				const teamCols = scoreBox.querySelectorAll('.d-flex.align-items-center[style*="flex: 1"]');
				if (teamCols.length < 2) return;
				const extractTeam = (col) => {
					const img = col.querySelector('img');
					const spans = col.querySelectorAll('span');
					const tName = spans[0] ? spans[0].textContent.trim() : 'Team';
					return {
						logoHtml: buildCleanCrestHtml(img ? img.getAttribute('src') : '', tName),
						name: tName,
						score: spans[1] ? spans[1].textContent.trim() : '-'
					};
				};
				const t1 = extractTeam(teamCols[0]);
				const t2 = extractTeam(teamCols[1]);

				const verdictBox = card.querySelector('.px-3.py-2.rounded-3');
				const verdictText = verdictBox && verdictBox.querySelector('span') ? verdictBox.querySelector('span').textContent.trim() : '';
				const momEl = verdictBox ? verdictBox.querySelector('.badge') : null;
				const momHtml = momEl ? `<span class="cd-vs-mom">${momEl.textContent.trim()}</span>` : '';

				const bottomBtns = Array.from(card.querySelectorAll('.d-flex.align-items-center.justify-content-between.flex-wrap button'));
				let scorecardOc = '';
				const linksHtml = bottomBtns.filter((btn) => {
					if (/scorecard/i.test(btn.textContent)) { scorecardOc = btn.getAttribute('onclick') || ''; return false; }
					return true;
				}).map((btn) => {
					const oc = (btn.getAttribute('onclick') || '').replace(/"/g, '&quot;');
					return `<button type="button" class="cd-vs-tlink" onclick="${oc}">${btn.textContent.trim()}</button>`;
				}).join('');

				card.classList.add('cd-vs-card');
				card.style.padding = '0';
				card.innerHTML = buildHybridVsCardHtml({
					headerTitle, metaLine, statusLabel, statusType, t1, t2, verdictText, momHtml, linksHtml,
					ctaText: isLive ? 'Live Scorecard' : 'Scorecard',
					ctaOnclick: scorecardOc.replace(/"/g, '&quot;')
				});
			} catch (err) { }
		});

		// Unify Tournament Matches (.tv-match-result-card)
		const tvCards = document.querySelectorAll('.tv-match-result-card:not([data-cd-unified])');
		tvCards.forEach((card) => {
			card.setAttribute('data-cd-unified', '1');
			try {
				const roundEl = card.querySelector('.small.fw-semibold.text-dark');
				const badgeEl = card.querySelector('.badge');
				const metaEl = card.querySelector('.text-muted');
				const teamRows = card.querySelectorAll('.border-top.mt-2.pt-2 > .d-flex.align-items-center');
				if (teamRows.length < 2) return;

				const statusRaw = badgeEl ? badgeEl.textContent.trim().toUpperCase() : 'COMPLETED';
				const isLive = /LIVE|RUNNING/.test(statusRaw);
				const isUp = /UPCOMING|SCHED/.test(statusRaw);
				const statusType = isLive ? 'live' : (isUp ? 'up' : 'done');
				const statusLabel = isLive ? 'Live' : (isUp ? 'Upcoming' : 'Result');

				const tTitle = document.getElementById('tv-header-name') ? document.getElementById('tv-header-name').textContent.trim() : 'Tournament';
				const roundTxt = roundEl ? roundEl.textContent.trim() : '';
				const headerTitle = roundTxt ? `${tTitle}<span>, ${roundTxt}</span>` : tTitle;
				const metaLine = metaEl ? metaEl.innerHTML : '';

				const extractTvTeam = (row) => {
					const img = row.querySelector('img');
					const nameEl = row.querySelector('.flex-grow-1');
					const scEl = row.querySelector('.text-nowrap');
					const tName = nameEl ? nameEl.textContent.trim() : 'Team';
					return {
						logoHtml: buildCleanCrestHtml(img ? img.getAttribute('src') : '', tName),
						name: tName,
						score: scEl ? scEl.textContent.trim() : '-'
					};
				};
				const t1 = extractTvTeam(teamRows[0]);
				const t2 = extractTvTeam(teamRows[1]);

				const footer = card.querySelector('.d-flex.align-items-center.justify-content-between.gap-2.border-top');
				const verdictText = footer && footer.querySelector('span') ? footer.querySelector('span').textContent.trim() : '';
				const ctaBtn = footer ? footer.querySelector('button, a') : null;
				const ctaText = ctaBtn ? ctaBtn.textContent.trim() : 'Scorecard';
				const ctaOnclickRaw = ctaBtn ? (ctaBtn.getAttribute('onclick') || '') : '';
				const ctaOnclick = ctaOnclickRaw.replace(/"/g, '&quot;');
				const s1 = splitScoreOv(t1.score);
				const s2 = splitScoreOv(t2.score);
				const pillCls = statusType === 'live' ? 'is-live' : (statusType === 'up' ? 'is-up' : 'is-done');
				const pillTxt = statusType === 'live' ? '<span class="cd-vs-dot"></span>Live' : (statusType === 'up' ? 'Upcoming' : 'Result');

				card.className = 'cd-compact-card';
				card.style.padding = '12px 14px';
				card.style.cursor = 'pointer';
				if (ctaOnclickRaw && !card.getAttribute('onclick')) {
					card.setAttribute('onclick', ctaOnclickRaw);
				}
				card.innerHTML = `
					<div class="cd-cmp-head">
						<div style="min-width:0;flex:1;">
							<div class="cd-cmp-title">${headerTitle}</div>
							${metaLine ? `<div class="cd-cmp-meta">${metaLine}</div>` : ''}
						</div>
						<span class="cd-vs-pill ${pillCls}">${pillTxt}</span>
					</div>
					<div class="cd-cmp-div"></div>
					<div class="cd-cmp-teams">
						<div class="cd-cmp-row">
							<span class="cd-cmp-name">${t1.name}</span>
							<span class="cd-cmp-score">${s1.sc}${s1.ov && s1.ov !== '&nbsp;' ? `<em>${s1.ov}</em>` : ''}</span>
						</div>
						<div class="cd-cmp-row">
							<span class="cd-cmp-name">${t2.name}</span>
							<span class="cd-cmp-score">${s2.sc}${s2.ov && s2.ov !== '&nbsp;' ? `<em>${s2.ov}</em>` : ''}</span>
						</div>
					</div>
					<div class="cd-cmp-div"></div>
					<div class="cd-cmp-foot">
						<span class="cd-cmp-verdict">${window.formatMatchVerdictHighlight ? window.formatMatchVerdictHighlight(verdictText) : verdictText}</span>
						<div class="cd-cmp-links">
							<button type="button" class="cd-cmp-link" onclick="event.stopPropagation();${ctaOnclick}">${ctaText} &rsaquo;</button>
						</div>
					</div>
				`;
			} catch (err) { }
		});

		// Unify Tournaments Dashboard Recent Results (#dash-recent-results-container)
		const dashCards = document.querySelectorAll('#dash-recent-results-container > div[onclick*="viewTournamentMatchScorecard("]:not([data-cd-unified])');
		dashCards.forEach((card) => {
			card.setAttribute('data-cd-unified', '1');
			try {
				const topBar = card.querySelector('.border-bottom');
				const leftBadges = topBar ? Array.from(topBar.querySelectorAll('.d-flex.gap-1\\.5 .badge')).map(b => b.textContent.trim()).filter(Boolean) : [];
				const dateEl = topBar ? topBar.querySelector('.text-muted.small') : null;
				const teamCols = card.querySelectorAll('.p-2\\.5.rounded-3 .d-flex.align-items-center[style*="flex: 1"]');
				if (teamCols.length < 2) return;

				const tournName = leftBadges[0] || 'Tournament';
				const roundTxt = leftBadges[1] || '';
				const headerTitle = `${tournName}${roundTxt ? `<span>, ${roundTxt}</span>` : ''}`;
				const metaLine = dateEl ? dateEl.textContent.trim() : '';

				const extractDashTeam = (col) => {
					const img = col.querySelector('img');
					const divs = col.querySelectorAll('.text-truncate > div');
					const tName = divs[0] ? divs[0].textContent.trim() : 'Team';
					return {
						logoHtml: buildCleanCrestHtml(img ? img.getAttribute('src') : '', tName),
						name: tName,
						score: divs[1] ? divs[1].textContent.trim() : '-'
					};
				};
				const t1 = extractDashTeam(teamCols[0]);
				const t2 = extractDashTeam(teamCols[1]);

				const verdictBox = card.querySelector('.p-2.rounded-3');
				const verdictText = verdictBox ? (verdictBox.querySelector('span')?.textContent.trim() || '') : '';
				const momEl = verdictBox ? verdictBox.querySelector('.badge') : null;
				const momHtml = momEl ? `<span class="cd-vs-mom">${momEl.textContent.trim()}</span>` : '';
				const oc = (card.getAttribute('onclick') || '').replace(/"/g, '&quot;');

				card.className = 'cd-vs-card mb-3';
				card.style.cssText = 'padding:0;cursor:pointer;';
				card.removeAttribute('onmouseover');
				card.removeAttribute('onmouseout');
				card.innerHTML = buildHybridVsCardHtml({
					headerTitle, metaLine, statusLabel: 'Result', statusType: 'done', t1, t2,
					verdictText, momHtml, linksHtml: '', ctaText: 'Scorecard', ctaOnclick: `event.stopPropagation(); ${oc}`
				});
			} catch (err) { }
		});

		// Unify Player Profile -> Matches (#player-matches-history-list) into Compact No-Logo Card
		const pCards = document.querySelectorAll('#player-matches-history-list > .cric-card:not([data-cd-compact]):not([data-cd-empty])');
		pCards.forEach((card) => {
			if (!card.querySelector('h5') || !card.querySelector('.bg-light .fw-bold.text-dark')) return;
			card.setAttribute('data-cd-compact', '1');
			try {
				const badgeEl = card.querySelector('.badge');
				const dtEl = card.querySelector('small.text-muted');
				const titleEl = card.querySelector('h5');
				const venueEl = card.querySelector('p.text-muted');
				const teamSpans = card.querySelectorAll('.bg-light .fw-bold.text-dark');
				const resEl = card.querySelector('.text-danger');
				const isLive = badgeEl && /LIVE/i.test(badgeEl.textContent);
				const pillCls = isLive ? 'is-live' : 'is-done';
				const pillTxt = isLive ? '<span class="cd-vs-dot"></span>Live' : 'Result';
				const t1 = teamSpans[0] ? teamSpans[0].textContent.trim() : 'Team A';
				const t2 = teamSpans[1] ? teamSpans[1].textContent.trim() : 'Team B';
				const metaLine = [dtEl ? dtEl.textContent.trim() : '', venueEl ? venueEl.textContent.trim() : ''].filter(Boolean).join(' &nbsp;|&nbsp; ');
				card.className = 'cd-compact-card';
				card.innerHTML = `
					<div class="cd-cmp-head">
						<div style="min-width:0;flex:1;">
							<div class="cd-cmp-title">${titleEl ? titleEl.textContent.trim() : 'Match'}</div>
							${metaLine ? `<div class="cd-cmp-meta">${metaLine}</div>` : ''}
						</div>
						<span class="cd-vs-pill ${pillCls}">${pillTxt}</span>
					</div>
					<div class="cd-cmp-div"></div>
					<div class="cd-cmp-teams">
						<div class="cd-cmp-row"><span class="cd-cmp-name">${t1}</span></div>
						<div class="cd-cmp-row"><span class="cd-cmp-name">${t2}</span></div>
					</div>
					${resEl ? `<div class="cd-cmp-div"></div><div class="cd-cmp-foot"><span class="cd-cmp-verdict">${window.formatMatchVerdictHighlight ? window.formatMatchVerdictHighlight(resEl.textContent.trim()) : resEl.textContent.trim()}</span><div class="cd-cmp-links"><span class="cd-cmp-link">Summary &rsaquo;</span></div></div>` : ''}
				`;
			} catch (err) { }
		});

		// Unify Tournaments List (#tournaments-cards-list .tourn-card) into Banner Card
		const tournCards = document.querySelectorAll('#tournaments-cards-list .tourn-card:not([data-cd-tourn])');
		tournCards.forEach((card) => {
			card.setAttribute('data-cd-tourn', '1');
			try {
				const topRow = card.querySelector('.d-flex.align-items-center.justify-content-between');
				const statusEl = topRow ? topRow.querySelector('.badge, span') : null;
				const dropdownEl = topRow ? topRow.querySelector('.dropdown') : null;
				const idRow = card.querySelector('.d-flex.align-items-center.px-3.pb-2.gap-3');
				const imgEl = idRow ? idRow.querySelector('img') : null;
				const nameEl = idRow ? idRow.querySelector('.fw-bold.text-dark') : null;
				const locEl = idRow ? idRow.querySelector('.text-truncate:last-child') : null;
				const chips = Array.from(card.querySelectorAll('.d-flex.flex-wrap.gap-2.px-3.pb-3 > span')).map(s => s.textContent.trim());
				const dateEl = card.querySelector('.px-3.pb-2.pt-1 .text-muted, .border-top .text-muted');

				const rawSt = statusEl ? statusEl.textContent.trim().toLowerCase() : 'upcoming';
				const isLive = /live|ongoing|running/.test(rawSt);
				const isDone = /comp|finish|ended/.test(rawSt);
				const stCls = isLive ? 'is-live' : (isDone ? 'is-done' : 'is-up');
				const stLbl = isLive ? 'Ongoing' : (isDone ? 'Completed' : 'Upcoming');

				const tName = nameEl ? nameEl.textContent.trim() : 'Tournament';
				const tVenue = locEl ? locEl.textContent.trim() : 'Cricket Ground';
				const teamsChip = chips.find(c => /team/i.test(c)) || '';
				let dateTxt = dateEl ? dateEl.textContent.trim() : '';
				if (dateTxt && typeof window.formatCricDateTime === 'function') {
					dateTxt = dateTxt.replace(/\b(20\d{2}-\d{2}-\d{2})\b/g, (m) => window.formatCricDateTime(m, false));
				}
				const bannerSrc = imgEl ? imgEl.getAttribute('src') : 'assets/images/ground.jpg';
				const menuHtml = dropdownEl ? `<div class="cd-tb-menu">${dropdownEl.outerHTML}</div>` : '';

				card.className = 'tourn-card cd-tourn-banner-card';
				card.removeAttribute('onmouseover');
				card.removeAttribute('onmouseout');
				card.innerHTML = `
					<div class="cd-tb-media">
						${menuHtml}
						<span class="cd-tb-pill ${stCls}">${isDone ? '&#10003; ' : (isLive ? '&#9679; ' : '')}${stLbl}</span>
						<img src="${String(bannerSrc).replace(/"/g, '&quot;')}" alt="${tName.replace(/"/g, '&quot;')}" onerror="this.onerror=null;this.src='assets/images/ground.jpg';">
					</div>
					<div class="cd-tb-body">
						<div class="cd-tb-idrow">
							<div class="cd-tb-logo" style="display:none;" data-cd-initial="${tName.charAt(0).toUpperCase().replace(/"/g, '&quot;')}"></div>
							<div style="min-width:0;flex:1;">
								<div class="cd-tb-title">${tName}</div>
								<div class="cd-tb-sub">${chips.slice(0, 3).join(' &nbsp;•&nbsp; ') || 'Tournament'}</div>
							</div>
						</div>
						<div class="cd-tb-action-row">
							<button type="button" class="cd-tb-cta" style="width:100%;justify-content:center;">Open Tournament &rarr;</button>
						</div>
						<div class="cd-tb-footer">
							<span><i class="fas fa-location-dot me-1"></i>${tVenue}</span>
							${dateTxt ? `<span><i class="far fa-calendar me-1"></i>${dateTxt}</span>` : ''}
						</div>
					</div>
				`;
			} catch (err) { }
		});

		// Unify Tournaments Dashboard Active Tournaments (#dash-active-tourn-progress-container) into Banner Card
		const dashTournCards = document.querySelectorAll('#dash-active-tourn-progress-container > div[onclick*="viewTournamentDetail("]:not([data-cd-tourn])');
		dashTournCards.forEach((card) => {
			card.setAttribute('data-cd-tourn', '1');
			try {
				const imgEl = card.querySelector('img');
				const nameEl = card.querySelector('h6');
				const infoSpans = card.querySelectorAll('.text-muted span');
				const teamsTxt = infoSpans[0] ? infoSpans[0].textContent.trim() : '';
				const fmtTxt = infoSpans[2] ? infoSpans[2].textContent.trim() : 'League';
				const pctBadge = card.querySelector('.text-end .badge');
				const matchCntEl = card.querySelector('.text-end small');
				const pctTxt = pctBadge ? pctBadge.textContent.trim() : '0% Done';
				const pctNum = (pctTxt.match(/\d+/) || ['0'])[0];
				const isDone = /100%/.test(pctTxt);
				const tName = nameEl ? nameEl.textContent.trim() : 'Tournament';
				const bannerSrc = imgEl ? imgEl.getAttribute('src') : 'assets/images/ground.jpg';
				const matchesTxt = matchCntEl ? matchCntEl.textContent.trim() : '';

				card.className = 'cd-tourn-banner-card';
				card.removeAttribute('onmouseover');
				card.removeAttribute('onmouseout');
				card.style.cssText = 'cursor:pointer;';
				card.innerHTML = `
					<div class="cd-tb-media">
						<span class="cd-tb-pill ${isDone ? 'is-done' : 'is-live'}">${isDone ? '&#10003; Completed' : '&#9679; Live'}</span>
						<img src="${String(bannerSrc).replace(/"/g, '&quot;')}" alt="${tName.replace(/"/g, '&quot;')}" onerror="this.onerror=null;this.src='assets/images/ground.jpg';">
					</div>
					<div class="cd-tb-body">
						<div class="cd-tb-idrow">
							<div class="cd-tb-logo" style="display:none;" data-cd-initial="${tName.charAt(0).toUpperCase().replace(/"/g, '&quot;')}"></div>
							<div style="min-width:0;flex:1;">
								<div class="cd-tb-title">${tName}</div>
								<div class="cd-tb-sub">${fmtTxt}${teamsTxt ? ' &nbsp;•&nbsp; ' + teamsTxt : ''}</div>
							</div>
						</div>
						<div class="cd-tb-action-row">
							<button type="button" class="cd-tb-cta" style="width:100%;justify-content:center;">Open Tournament &rarr;</button>
						</div>
						<div class="cd-tb-footer">
							<span><i class="fas fa-location-dot me-1"></i>Tournament Hub</span>
							<span><i class="far fa-calendar me-1"></i>${fmtTxt}</span>
						</div>
					</div>
				`;
			} catch (err) { }
		});

		// Hydrate actual tournament banner_url and logo_url onto .cd-tourn-banner-card when available
		const bannerCards = document.querySelectorAll('.cd-tourn-banner-card:not([data-cd-banner-checked])');
		if (bannerCards.length > 0) {
			bannerCards.forEach(c => c.setAttribute('data-cd-banner-checked', '1'));
			fetch('app/api.php?action=list_tournaments&filter=all')
				.then(r => r.json())
				.then(res => {
					if (!res || !Array.isArray(res.data)) return;
					const bannerMap = {};
					const logoMap = {};
					const tournMap = {};
					res.data.forEach(t => {
						tournMap[String(t.id)] = t;
						const b = String(t.banner_url || '').trim();
						if (b && !/ground\.jpg/i.test(b) && !(b.startsWith('data:image/') && b.length < 300)) bannerMap[String(t.id)] = b;
						const l = String(t.logo_url || '').trim();
						if (l && !/ground\.jpg/i.test(l) && !(l.startsWith('data:image/') && l.length < 300)) logoMap[String(t.id)] = l;
					});
					document.querySelectorAll('.cd-tourn-banner-card').forEach(c => {
						const oc = c.getAttribute('onclick') || '';
						const m = oc.match(/viewTournamentDetail\((\d+)/);
						if (!m) return;
						const tid = m[1];
						const tObj = tournMap[tid];
						if (tObj) {
							const pill = c.querySelector('.cd-tb-pill');
							if (pill) {
								const stRaw = String(tObj.status || 'upcoming').toLowerCase();
								const hasLiveM = parseInt(tObj.live_matches_count || 0, 10) > 0;
								const isDoneT = /comp|finish|ended|past/.test(stRaw);
								const isOngT = /live|ongoing|running|active/.test(stRaw);
								pill.className = 'cd-tb-pill ' + (isDoneT ? 'is-done' : (hasLiveM ? 'is-live' : 'is-up'));
								pill.innerHTML = isDoneT ? '&#10003; Completed' : (hasLiveM ? '&#9679; Live' : (isOngT ? 'Ongoing' : 'Upcoming'));
							}
						}
						if (bannerMap[tid]) {
							const img = c.querySelector('.cd-tb-media img');
							if (img) {
								img.onerror = function () { this.onerror = null; this.src = 'assets/images/ground.jpg'; };
								img.src = bannerMap[tid];
							}
						}
						const logoBox = c.querySelector('.cd-tb-logo');
						if (logoBox) {
							if (logoMap[tid]) {
								logoBox.innerHTML = '';
								logoBox.style.display = '';
								const lImg = document.createElement('img');
								lImg.alt = '';
								lImg.onerror = function () { this.onerror = null; logoBox.style.display = 'none'; };
								lImg.src = logoMap[tid];
								logoBox.appendChild(lImg);
							} else {
								logoBox.innerHTML = '';
								logoBox.style.display = 'none';
							}
						}
					});
				})
				.catch(() => { });
		}

		// Wire 100%-width slider pagination dots for #dash-active-tourn-progress-container (matching Home slider)
		const dashWrap = document.getElementById('dash-active-tourn-progress-container');
		if (dashWrap && dashWrap.children.length > 1 && !dashWrap.dataset.cdDotsInit) {
			dashWrap.dataset.cdDotsInit = '1';
			let dotsEl = document.getElementById('dash-tourn-slider-dots');
			if (!dotsEl) {
				dotsEl = document.createElement('div');
				dotsEl.id = 'dash-tourn-slider-dots';
				dotsEl.className = 'cd-slider-dots';
				dashWrap.parentNode.insertBefore(dotsEl, dashWrap.nextSibling);
			}
			const total = dashWrap.children.length;
			dotsEl.innerHTML = Array.from({ length: total }, (_, i) =>
				`<button type="button" class="cd-slider-dot ${i === 0 ? 'active' : ''}" aria-label="Slide ${i + 1}"></button>`
			).join('');
			const dotBtns = Array.from(dotsEl.querySelectorAll('.cd-slider-dot'));
			dotBtns.forEach((btn, idx) => {
				btn.onclick = () => dashWrap.scrollTo({ left: idx * (dashWrap.clientWidth + 12), behavior: 'smooth' });
			});
			dashWrap.addEventListener('scroll', () => {
				const w = dashWrap.clientWidth || 1;
				const activeIdx = Math.min(total - 1, Math.max(0, Math.round(dashWrap.scrollLeft / (w + 12))));
				dotBtns.forEach((b, i) => b.classList.toggle('active', i === activeIdx));
			}, { passive: true });
			// Enable mouse drag-to-slide on desktop (matching Home slider)
			let isDown = false, startX = 0, scrollStart = 0, dragged = false;
			dashWrap.addEventListener('mousedown', (e) => {
				isDown = true; dragged = false;
				startX = e.pageX; scrollStart = dashWrap.scrollLeft;
			});
			window.addEventListener('mousemove', (e) => {
				if (!isDown) return;
				const dx = e.pageX - startX;
				if (Math.abs(dx) > 6) dragged = true;
				if (dragged) dashWrap.scrollLeft = scrollStart - dx;
			});
			window.addEventListener('mouseup', () => {
				if (!isDown) return;
				isDown = false;
				if (dragged) {
					const w = (dashWrap.clientWidth || 1) + 12;
					const targetIdx = Math.min(total - 1, Math.max(0, Math.round(dashWrap.scrollLeft / w)));
					dashWrap.scrollTo({ left: targetIdx * w, behavior: 'smooth' });
				}
			});
			dashWrap.addEventListener('click', (e) => {
				if (dragged) { e.preventDefault(); e.stopPropagation(); dragged = false; }
			}, true);
		}

		// Show 1-click "Save Changes" button on Step 1 when editing an existing tournament
		const editIdInp = document.getElementById('wz-edit-tournament-id');
		const step1SaveBtn = document.getElementById('wz-step1-save-btn');
		if (editIdInp && step1SaveBtn) {
			if (String(editIdInp.value || '').trim()) step1SaveBtn.classList.remove('d-none');
			else step1SaveBtn.classList.add('d-none');
		}

		// Hydrate Tournament View Hero Banner, Logo, Ball Type, Dates & Follow state
		const tvBannerImg = document.getElementById('tv-banner-img');
		if (tvBannerImg) {
			const qsSp = new URLSearchParams(window.location.search);
			const rawTid = qsSp.get('id') || qsSp.get('p') || (window.currentTournamentId ? String(window.currentTournamentId) : '');
			const tid = String(rawTid || '').replace(/^["']|["']$/g, '').trim();
			if (tid && tvBannerImg.dataset.cdTid !== tid) {
				tvBannerImg.dataset.cdTid = tid;
				const followBtn = document.getElementById('tv-follow-btn');
				const syncFollowBtn = () => {
					if (!followBtn) return;
					const on = localStorage.getItem('cd_follow_tourn_' + tid) === '1';
					followBtn.classList.toggle('is-following', on);
					followBtn.innerHTML = on
						? '<i class="fas fa-star"></i><span>Following</span>'
						: '<i class="far fa-star"></i><span>Follow</span>';
				};
				syncFollowBtn();
				window.toggleFollowTournament = () => {
					const next = localStorage.getItem('cd_follow_tourn_' + tid) !== '1';
					localStorage.setItem('cd_follow_tourn_' + tid, next ? '1' : '0');
					syncFollowBtn();
				};

				fetch('app/api.php?action=list_tournaments&filter=all')
					.then(r => r.json())
					.then(res => {
						if (!res || !Array.isArray(res.data)) return;
						const t = res.data.find(x => String(x.id) === String(tid));
						if (!t) return;
						const b = String(t.banner_url || '').trim();
						if (b && !/ground\.jpg/i.test(b) && !(b.startsWith('data:image/') && b.length < 300)) {
							tvBannerImg.src = b;
						} else {
							tvBannerImg.src = 'assets/images/ground.jpg';
						}
						const logoEl = document.getElementById('tv-logo-img');
						const logoRing = document.getElementById('tv-hero-logo-ring');
						const l = String(t.logo_url || '').trim();
						const hasLogo = Boolean(l && !/ground\.jpg/i.test(l) && !(l.startsWith('data:image/') && l.length < 300));
						if (logoEl && hasLogo) {
							logoEl.src = l;
							if (logoRing) logoRing.classList.remove('d-none');
						} else if (logoRing) {
							logoRing.classList.add('d-none');
						}
						const ballEl = document.getElementById('tv-card-ball-type');
						if (ballEl) {
							const bt = String(t.ball_type || '').trim();
							ballEl.textContent = bt ? (bt.charAt(0).toUpperCase() + bt.slice(1) + (/ball/i.test(bt) ? '' : ' Ball')) : 'Leather Ball';
						}
						const datesEl = document.getElementById('tv-card-dates');
						if (datesEl && (t.start_date || t.end_date)) {
							const fmtD = (d) => (d && typeof window.formatCricDateTime === 'function') ? window.formatCricDateTime(d, false) : d;
							datesEl.textContent = (t.start_date && t.end_date) ? `${fmtD(t.start_date)} to ${fmtD(t.end_date)}` : fmtD(t.start_date || t.end_date);
						}
						const compactTitle = document.getElementById('tv-compact-title');
						if (compactTitle && t.name) compactTitle.textContent = t.name;
					})
					.catch(() => { });
			}

			// Collapse Hero Banner into compact sticky topbar when any tab != 'matches' is opened (CricHeroes style)
			const syncTvCollapseState = (tabId) => {
				const card = document.querySelector('.tv-hero-card');
				if (!card) return;
				const activeTab = tabId || new URLSearchParams(window.location.search).get('tab') || 'matches';
				const shouldCollapse = activeTab !== 'matches';
				card.classList.toggle('tv-collapsed', shouldCollapse);
				const ct = document.getElementById('tv-compact-title');
				const cn = document.getElementById('tv-card-name');
				if (ct && cn && cn.textContent.trim() && cn.textContent.trim() !== 'Tournament Title') {
					ct.textContent = cn.textContent.trim();
				}
			};
			syncTvCollapseState();
			if (typeof window.switchTournInnerTab === 'function' && !window.switchTournInnerTab._cdCollapsePatched) {
				const origSwitch = window.switchTournInnerTab;
				window.switchTournInnerTab = function (tabId) {
					if (tabId === 'info' && !document.getElementById('tv-pane-info')) {
						tabId = 'matches';
						arguments[0] = 'matches';
					}
					const out = origSwitch.apply(this, arguments);
					syncTvCollapseState(tabId);
					if (tabId && tabId !== 'matches') {
						window.scrollTo({ top: 0, behavior: 'smooth' });
					}
					return out;
				};
				window.switchTournInnerTab._cdCollapsePatched = true;
			}
			// Enforce admin-only visibility on dynamically rendered fixture/schedule buttons (e.g. Generate Automatic Schedule)
			if (window._tvLastTournamentRes) {
				let localU = null;
				try { localU = JSON.parse(localStorage.getItem('user_data') || localStorage.getItem('user') || 'null'); } catch (e) { }
				const r = window._tvLastTournamentRes;
				const role = String(r.user_role || '').toLowerCase();
				const isGlobalAdmin = !!(localU && (localU.role === 'admin' || localU.role === 'super_admin'));
				const isCreator = !!(localU && r.tournament && String(r.tournament.created_by) === String(localU.id));
				const canMgr = (role === 'organizer' || role === 'admin' || isGlobalAdmin || isCreator);
				if (!canMgr) {
					document.querySelectorAll('button[onclick*="openAutomaticFixtureModal"], button[onclick*="openManualFixtureModal"]').forEach(el => {
						el.classList.remove('d-inline-flex', 'd-flex', 'd-block', 'd-inline-block');
						el.classList.add('d-none');
						el.style.setProperty('display', 'none', 'important');
					});
				}
			}
		}

		// Upgrade Tournament Leaderboard rows (.tourn-lb-player-row) into sleek CricHeroes-style cards
		const lbWrap = document.getElementById('tourn-lb-ranked-list');
		if (lbWrap) {
			const rows = Array.from(lbWrap.querySelectorAll('article.tourn-lb-player-row:not([data-cd-lb])'));
			if (rows.length > 0) {
				lbWrap.classList.add('cd-lb-upgraded');
				let maxPrimary = 0;
				const parsed = rows.map((row, idx) => {
					const img = row.querySelector('.tourn-lb-avatar img');
					const photo = img ? img.getAttribute('src') : 'assets/images/avatars/avatar_batsman.png';
					const nameEl = row.querySelector('.fw-bold.text-dark');
					const teamEl = row.querySelector('.fst-italic');
					const rankEl = row.querySelector('span.font-monospace');
					const statsEl = row.querySelector('.tourn-lb-player-stats');
					const statsHtml = statsEl ? statsEl.innerHTML : '';
					const statSpans = Array.from(row.querySelectorAll('.tourn-lb-player-stats > span'));
					const pVal = parseFloat((statSpans[1]?.querySelector('strong')?.textContent || statSpans[0]?.querySelector('strong')?.textContent || '0').replace(/[^\d.]/g, '')) || 0;
					if (idx === 0 || pVal > maxPrimary) maxPrimary = pVal;
					return {
						row,
						photo,
						name: nameEl ? nameEl.textContent.trim() : 'Player',
						team: teamEl ? teamEl.textContent.trim().replace(/^\(|\)$/g, '') : 'Team',
						rank: rankEl ? rankEl.textContent.trim() : String(idx + 1).padStart(2, '0'),
						pVal,
						statsHtml,
						onclick: row.getAttribute('onclick') || ''
					};
				});
				const tvRes = window._tvLastTournamentRes || window.currentTournDetailsCache || null;
				const orangeCapName = (tvRes && Array.isArray(tvRes.top_batsmen) && tvRes.top_batsmen[0] && (tvRes.top_batsmen[0].runs || 0) > 0)
					? String(tvRes.top_batsmen[0].name || '').trim().toLowerCase()
					: '';
				const purpleCapName = (tvRes && Array.isArray(tvRes.top_bowlers) && tvRes.top_bowlers[0] && (tvRes.top_bowlers[0].wickets || 0) > 0)
					? String(tvRes.top_bowlers[0].name || '').trim().toLowerCase()
					: '';
				const makeCapSvg = (light, main, dark, title) => `<span title="${title}" aria-label="${title}" style="display:inline-flex;align-items:center;vertical-align:middle;flex-shrink:0;margin-left:5px;"><svg width="24" height="17" viewBox="0 0 36 26" fill="none" aria-hidden="true"><path d="M10 16.5C10 9.6 14.6 5.2 21.2 5.2C27.2 5.2 31.2 9.4 31.4 16.2C31.5 17.6 30.2 18.8 28.4 19.1C23.6 19.8 17.2 19.6 11.4 18.2L10 16.5Z" fill="${main}"/><path d="M21.2 5.2C26.2 5.4 29.8 9.2 30.1 16.5C27.5 17.4 24.4 17.8 21.8 17.9C22.4 12.6 22.1 8.1 21.2 5.2Z" fill="${dark}" opacity="0.55"/><path d="M13.2 11.2C14.8 8.3 17.5 6.8 20.6 6.7" stroke="#FFFFFF" stroke-width="1.3" stroke-linecap="round" opacity="0.55"/><path d="M15.8 16.3C11.4 15.8 6.4 16.8 2.6 19.4C1.9 19.9 2.2 21.1 3.3 21.5C7.9 23.1 14.3 22.6 18.5 19.9C19.6 19.2 19.2 16.7 15.8 16.3Z" fill="${light}"/><path d="M3.1 20.6C7.6 22.2 13.8 21.8 17.9 19.3" stroke="${dark}" stroke-width="1.2" stroke-linecap="round" opacity="0.65"/><circle cx="20.8" cy="4.4" r="1.4" fill="${dark}"/></svg></span>`;
				parsed.forEach((item, idx) => {
					item.row.setAttribute('data-cd-lb', '1');
					item.row.className = 'cd-lb-card';
					item.row.removeAttribute('style');
					if (item.onclick) item.row.setAttribute('onclick', item.onclick);
					const pct = maxPrimary > 0 ? Math.max(12, Math.min(100, Math.round((item.pVal / maxPrimary) * 100))) : 50;
					const pNameLow = item.name.trim().toLowerCase();
					const capBadges = [
						(orangeCapName && pNameLow === orangeCapName) ? makeCapSvg('#FB923C', '#F97316', '#C2410C', 'Orange Cap') : '',
						(purpleCapName && pNameLow === purpleCapName) ? makeCapSvg('#A78BFA', '#7C3AED', '#5B21B6', 'Purple Cap') : ''
					].filter(Boolean).join('');
					item.row.innerHTML = `
						<div class="cd-lb-ribbon">
							<span>${item.rank}</span>
							${idx === 0 ? '<i class="fas fa-crown" style="color:#FBBF24;font-size:10px;"></i>' : ''}
						</div>
						<div class="cd-lb-left">
							<div class="cd-lb-avatar">
								<img src="${String(item.photo).replace(/"/g, '&quot;')}" alt="${item.name.replace(/"/g, '&quot;')}" onerror="this.onerror=null;this.src='assets/images/avatars/avatar_batsman.png';">
							</div>
							<div style="min-width:0;flex:1;">
								<div class="cd-lb-name d-flex align-items-center gap-1 flex-wrap">
									<span class="text-truncate">${item.name}</span>
									${capBadges}
								</div>
								<div class="cd-lb-team text-truncate">
									<span>${item.team}</span>
								</div>
								<div class="tourn-lb-player-stats text-muted d-flex align-items-center flex-wrap mt-1" style="gap: 4px 10px; font-size: 11.5px;">
									${item.statsHtml}
								</div>
							</div>
						</div>
						<div class="cd-lb-right">
							<div class="cd-lb-rank-big">${item.rank}</div>
							<div class="cd-lb-bar"><span style="width:${pct}%;"></span></div>
						</div>
					`;
				});
				if (!lbWrap.querySelector('.cd-lb-note')) {
					const note = document.createElement('div');
					note.className = 'cd-lb-note';
					note.innerHTML = '<i class="fas fa-circle-info me-1"></i> Rankings are based on performance stats in completed matches.';
					lbWrap.appendChild(note);
				}
			}
		}
	};

	if (typeof MutationObserver !== 'undefined' && document.body) {
		const cardObs = new MutationObserver(() => setTimeout(unifyHomeMatchCards, 25));
		cardObs.observe(document.body, { childList: true, subtree: true });
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', unifyHomeMatchCards);
	else unifyHomeMatchCards();
})();
