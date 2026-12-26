/**
 * Shared 8-Sector HD Wagon Wheel Engine
 * Handles interactive shot-direction popup during live scoring,
 * live match analytics, player profile shot maps, and team insights.
 */
(function () {
	'use strict';

	// 8 equal 45° cricket zones starting clockwise from 12 o'clock (-90° in SVG coords)
	const ZONES = [
		{ name: 'Long-Off',    startDeg: -90,  endDeg: -45 },
		{ name: 'Cover',       startDeg: -45,  endDeg: 0   },
		{ name: 'Point',       startDeg: 0,    endDeg: 45  },
		{ name: 'Third Man',   startDeg: 45,   endDeg: 90  },
		{ name: 'Fine Leg',    startDeg: 90,   endDeg: 135 },
		{ name: 'Square Leg',  startDeg: 135,  endDeg: 180 },
		{ name: 'Mid-Wicket',  startDeg: 180,  endDeg: 225 },
		{ name: 'Long-On',     startDeg: 225,  endDeg: 270 }
	];

	function degToRad(deg) {
		return (deg * Math.PI) / 180;
	}

	// Normalize any angle into [-90, 270) so sector lookup is uniform
	function normalizeDeg(deg) {
		let d = ((deg % 360) + 360) % 360;
		if (d >= 270) d -= 360;
		return d;
	}

	function getSectorIndexFromDeg(deg) {
		let d = normalizeDeg(deg);
		let idx = Math.floor((d + 90) / 45);
		return Math.max(0, Math.min(7, idx));
	}

	function polarPoint(cx, cy, r, deg) {
		let rad = degToRad(deg);
		return {
			x: cx + Math.cos(rad) * r,
			y: cy + Math.sin(rad) * r
		};
	}

	function buildSectorWedgePath(cx, cy, rInner, rOuter, startDeg, endDeg) {
		let p1 = polarPoint(cx, cy, rOuter, startDeg);
		let p2 = polarPoint(cx, cy, rOuter, endDeg);
		let p3 = polarPoint(cx, cy, rInner, endDeg);
		let p4 = polarPoint(cx, cy, rInner, startDeg);
		return `M ${p1.x.toFixed(2)} ${p1.y.toFixed(2)} A ${rOuter} ${rOuter} 0 0 1 ${p2.x.toFixed(2)} ${p2.y.toFixed(2)} L ${p3.x.toFixed(2)} ${p3.y.toFixed(2)} A ${rInner} ${rInner} 0 0 0 ${p4.x.toFixed(2)} ${p4.y.toFixed(2)} Z`;
	}

	function getShotStrokeColor(shot) {
		let r = parseInt(shot.runs || 0, 10);
		if (shot.type === 'six' || r === 6) return '#8B5CF6';
		if (shot.type === 'four' || r === 4) return '#22C55E';
		if (r === 0) return '#CBD5E1';
		return '#2563EB';
	}

	function getShotLineDist(shot) {
		let r = parseInt(shot.runs || 0, 10);
		if (shot.type === 'six' || r === 6) return 108;
		if (shot.type === 'four' || r === 4) return 100;
		if (r === 0) return 24;
		return 54 + (Math.abs(Math.round(shot.angle || 0)) % 28);
	}

	/**
	 * Render crisp 8-sector Wagon Wheel SVG matching wagon_wheel_hd.jpg
	 */
	window.renderWagonWheelSVG = function (containerEl, shots, options) {
		if (!containerEl) return;
		options = options || {};
		shots = Array.isArray(shots) ? shots : [];

		const cx = 160, cy = 160;
		const rOuter = 152, rField = 112;
		const batX = 160, batY = 148;

		// Aggregate runs per sector (0..7)
		const sectorRuns = [0, 0, 0, 0, 0, 0, 0, 0];
		shots.forEach(s => {
			let idx = (s.sector !== undefined && s.sector !== null)
				? parseInt(s.sector, 10)
				: getSectorIndexFromDeg(parseFloat(s.angle || 0));
			if (idx >= 0 && idx < 8) {
				sectorRuns[idx] += parseInt(s.runs || 0, 10);
			}
		});

		const uid = 'ww_' + Math.random().toString(36).slice(2, 8);
		let sectorsHtml = '';
		for (let i = 0; i < 8; i++) {
			let z = ZONES[i];
			let midDeg = (z.startDeg + z.endDeg) / 2;
			let lblPos = polarPoint(cx, cy, (rField + rOuter) / 2, midDeg);
			let pathD = buildSectorWedgePath(cx, cy, rField, rOuter, z.startDeg, z.endDeg);
			let isActive = options.highlightSector === i;
			let fillAttr = isActive ? '#1D4ED8' : `url(#${uid}_ringGrad)`;

			sectorsHtml += `
			<g class="ww-sector-group" data-sector="${i}" style="${options.interactive ? 'cursor:pointer;' : ''}">
				<path d="${pathD}" fill="${fillAttr}" stroke="#FFFFFF" stroke-width="1.8" />
				<text x="${lblPos.x.toFixed(1)}" y="${(lblPos.y + 5).toFixed(1)}" text-anchor="middle"
					fill="#FFFFFF" font-family="Outfit, sans-serif" font-size="14" font-weight="800"
					style="pointer-events:none; user-select:none;">${sectorRuns[i]}</text>
			</g>`;
		}

		// Shot lines inside green field
		let linesHtml = '';
		shots.forEach(s => {
			if (s.angle === undefined || s.angle === null || isNaN(Number(s.angle))) return;
			let angleDeg = Number(s.angle);
			let dist = getShotLineDist(s);
			let endPt = polarPoint(batX, batY, dist, angleDeg);
			// Clamp endpoint safely inside green field radius (rField - 4)
			let dx = endPt.x - cx;
			let dy = endPt.y - cy;
			let len = Math.sqrt(dx * dx + dy * dy);
			let maxR = rField - 5;
			if (len > maxR && len > 0) {
				endPt.x = cx + (dx / len) * maxR;
				endPt.y = cy + (dy / len) * maxR;
			}
			let col = getShotStrokeColor(s);
			let sw = (s.type === 'six' || s.runs === 6 || s.type === 'four' || s.runs === 4) ? '2.6' : '2';
			linesHtml += `<line x1="${batX}" y1="${batY}" x2="${endPt.x.toFixed(1)}" y2="${endPt.y.toFixed(1)}" stroke="${col}" stroke-width="${sw}" stroke-linecap="round" opacity="0.92" />`;
			linesHtml += `<circle cx="${endPt.x.toFixed(1)}" cy="${endPt.y.toFixed(1)}" r="2.2" fill="${col}" />`;
		});

		containerEl.innerHTML = `
		<svg viewBox="0 0 320 320" class="ww-svg-root" style="width:100%; max-width:${options.maxWidth || 280}px; height:auto; display:block; margin:0 auto; touch-action:manipulation; user-select:none;">
			<defs>
				<linearGradient id="${uid}_ringGrad" x1="0%" y1="0%" x2="0%" y2="100%">
					<stop offset="0%" stop-color="#1E4158" />
					<stop offset="55%" stop-color="#0F2433" />
					<stop offset="100%" stop-color="#070B10" />
				</linearGradient>
			</defs>
			<!-- Outer Dark 8-Sector Ring -->
			${sectorsHtml}
			<!-- Vibrant Green Cricket Field -->
			<circle cx="${cx}" cy="${cy}" r="${rField}" fill="#04BC04" stroke="#FFFFFF" stroke-width="2" />
			<!-- Boundary Line & 30-Yard Oval -->
			<circle cx="${cx}" cy="${cy}" r="100" fill="none" stroke="#FFFFFF" stroke-width="1.6" />
			<ellipse cx="${cx}" cy="${cy}" rx="50" ry="54" fill="none" stroke="#FFFFFF" stroke-width="1.5" />
			<!-- Center Pitch -->
			<rect x="${cx - 6}" y="${cy - 18}" width="12" height="36" rx="1.5" fill="#F2C864" stroke="#D99B38" stroke-width="0.8" />
			<!-- Batsman Striker Dot -->
			<circle cx="${batX}" cy="${batY}" r="3.2" fill="#0F172A" />
			<!-- Shot Lines Layer -->
			<g class="ww-shots-layer">${linesHtml}</g>
			<!-- Interactive Click Overlay on Field -->
			${options.interactive ? `<circle class="ww-field-hit" cx="${cx}" cy="${cy}" r="${rOuter}" fill="transparent" style="cursor:crosshair;" />` : ''}
		</svg>`;

		if (options.interactive && typeof options.onSelect === 'function') {
			const svg = containerEl.querySelector('.ww-svg-root');
			if (!svg) return;
			svg.addEventListener('click', function (ev) {
				let rect = svg.getBoundingClientRect();
				let x = ((ev.clientX - rect.left) / rect.width) * 320;
				let y = ((ev.clientY - rect.top) / rect.height) * 320;
				let distFromCenter = Math.sqrt((x - cx) * (x - cx) + (y - cy) * (y - cy));
				if (distFromCenter > rOuter + 4) return;

				// Calculate angle from batsman dot (or center if clicked very close to crease)
				let dx = x - batX;
				let dy = y - batY;
				if (Math.sqrt(dx * dx + dy * dy) < 6) {
					dx = x - cx;
					dy = y - cy;
				}
				let angleDeg = (Math.atan2(dy, dx) * 180) / Math.PI;
				let sectorIdx = getSectorIndexFromDeg(angleDeg);
				let zoneName = ZONES[sectorIdx].name;

				options.onSelect({
					angleDeg: Math.round(angleDeg * 10) / 10,
					sectorIdx: sectorIdx,
					zoneName: zoneName
				});
			});
		}
	};

	/**
	 * Live Scoring Interactive Popup
	 */
	window.openWagonWheelPopup = function (runTaken, batsmanName, existingShots, onDone) {
		// Remove existing modal if any
		let old = document.getElementById('ww-popup-overlay');
		if (old) old.remove();

		let runLabel = runTaken === 4 ? 'FOUR (4 Runs)'
			: runTaken === 6 ? 'SIX (6 Runs)'
			: runTaken === 0 ? 'Dot Ball (0 Run)'
			: `${runTaken} Run${runTaken > 1 ? 's' : ''}`;

		let overlay = document.createElement('div');
		overlay.id = 'ww-popup-overlay';
		overlay.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,0.65);z-index:2050;display:flex;align-items:center;justify-content:center;padding:16px;backdrop-filter:blur(2px);';

		overlay.innerHTML = `
		<div style="background:#ffffff;border-radius:20px;width:100%;max-width:360px;padding:18px 16px 14px;box-shadow:0 20px 50px rgba(0,0,0,0.25);text-align:center;">
			<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px;">
				<span style="font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:0.6px;color:#059669;background:#ECFDF5;padding:4px 10px;border-radius:999px;">${runLabel}</span>
				<button type="button" id="ww-skip-btn" style="border:1px solid #E2E8F0;background:#F8FAFC;color:#475569;font-size:12px;font-weight:700;padding:4px 12px;border-radius:999px;cursor:pointer;">Skip</button>
			</div>
			<h6 style="font-weight:800;color:#0F172A;margin:4px 0 2px;font-size:15px;">Tap Shot Direction</h6>
			<p id="ww-popup-sub" style="font-size:12px;color:#64748B;margin:0 0 10px;">${batsmanName || 'Batsman'} • Tap any zone on the wheel</p>
			<div id="ww-popup-wheel-box" style="margin:0 auto;"></div>
			<div style="display:flex;justify-content:center;gap:12px;margin-top:10px;font-size:11px;font-weight:700;color:#475569;">
				<span><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#2563EB;margin-right:4px;"></span>1-3 Runs</span>
				<span><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#22C55E;margin-right:4px;"></span>4s</span>
				<span><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#8B5CF6;margin-right:4px;"></span>6s</span>
			</div>
		</div>`;

		document.body.appendChild(overlay);
		const wheelBox = document.getElementById('ww-popup-wheel-box');
		const subEl = document.getElementById('ww-popup-sub');
		let locked = false;

		function renderInteractive(previewShots, highlightSector) {
			window.renderWagonWheelSVG(wheelBox, previewShots, {
				interactive: true,
				maxWidth: 270,
				highlightSector: highlightSector,
				onSelect: function (res) {
					if (locked) return;
					locked = true;
					let shotType = runTaken === 4 ? 'four' : (runTaken === 6 ? 'six' : 'runs');
					let newShot = {
						angle: res.angleDeg,
						sector: res.sectorIdx,
						zone: res.zoneName,
						runs: runTaken,
						type: shotType
					};
					if (subEl) subEl.innerHTML = `<strong style="color:#059669;">${res.zoneName}</strong> selected!`;
					renderInteractive((existingShots || []).concat([newShot]), res.sectorIdx);
					setTimeout(() => {
						overlay.remove();
						if (typeof onDone === 'function') onDone(res);
					}, 220);
				}
			});
		}

		renderInteractive(existingShots || [], -1);

		document.getElementById('ww-skip-btn').addEventListener('click', function () {
			if (locked) return;
			locked = true;
			overlay.remove();
			if (typeof onDone === 'function') onDone({ skipped: true });
		});
	};

	/**
	 * Extract all recorded Wagon Wheel shots for a player across matches
	 */
	window.extractPlayerShotsFromMatches = function (matches, playerName) {
		let shots = [];
		let target = String(playerName || '').trim().toLowerCase();
		if (!target || !Array.isArray(matches)) return shots;

		matches.forEach(m => {
			let md = m;
			if (typeof m.match_data === 'string') {
				try { md = JSON.parse(m.match_data); } catch (e) { return; }
			} else if (m.match_data && typeof m.match_data === 'object') {
				md = m.match_data;
			}
			(md.teamLineUp || []).forEach(teamArr => {
				if (!Array.isArray(teamArr)) return;
				teamArr.forEach(p => {
					if (p && p.name && p.name.trim().toLowerCase() === target && Array.isArray(p.shots)) {
						shots = shots.concat(p.shots);
					}
				});
			});
		});
		return shots;
	};

	/**
	 * Extract all recorded Wagon Wheel shots for an entire team across matches
	 */
	window.extractTeamShotsFromMatches = function (matches, teamName) {
		let shots = [];
		let target = String(teamName || '').trim().toLowerCase();
		if (!target || !Array.isArray(matches)) return shots;

		matches.forEach(m => {
			let md = m;
			if (typeof m.match_data === 'string') {
				try { md = JSON.parse(m.match_data); } catch (e) { return; }
			} else if (m.match_data && typeof m.match_data === 'object') {
				md = m.match_data;
			}
			let teams = md.teams || [m.team1 || '', m.team2 || ''];
			teams.forEach((tName, trackIdx) => {
				if (String(tName || '').trim().toLowerCase() === target) {
					let teamArr = (md.teamLineUp && md.teamLineUp[trackIdx]) || [];
					teamArr.forEach(p => {
						if (p && Array.isArray(p.shots)) {
							shots = shots.concat(p.shots);
						}
					});
				}
			});
		});
		return shots;
	};

	/**
	 * Render a clean Wagon Wheel card (for Profile Stats & Team Insights)
	 */
	window.renderWagonWheelStatsCard = function (containerEl, shots, emptyText) {
		if (!containerEl) return;
		shots = Array.isArray(shots) ? shots : [];

		if (shots.length === 0) {
			containerEl.innerHTML = `
				<div id="ww-inner-svg"></div>
				<p class="text-muted small text-center mt-2 mb-0" style="font-size:11.5px;">${emptyText || 'Score runs with Wagon Wheel enabled to see shot map here.'}</p>`;
			window.renderWagonWheelSVG(containerEl.querySelector('#ww-inner-svg'), [], { maxWidth: 230 });
			return;
		}

		// Find top scoring zone
		const zoneTotals = {};
		let totalRuns = 0;
		shots.forEach(s => {
			let r = parseInt(s.runs || 0, 10);
			totalRuns += r;
			let z = s.zone || ZONES[getSectorIndexFromDeg(Number(s.angle || 0))].name;
			zoneTotals[z] = (zoneTotals[z] || 0) + r;
		});
		let topZone = Object.keys(zoneTotals).sort((a, b) => zoneTotals[b] - zoneTotals[a])[0] || '';

		containerEl.innerHTML = `
			<div id="ww-inner-svg"></div>
			<div class="d-flex justify-content-center gap-3 mt-2 pt-2 border-top small fw-semibold text-muted" style="font-size:11.5px;">
				<span>Shots: <strong class="text-dark">${shots.length}</strong></span>
				<span>Runs: <strong class="text-dark">${totalRuns}</strong></span>
				${topZone ? `<span>Strong Zone: <strong class="text-success">${topZone} (${zoneTotals[topZone]})</strong></span>` : ''}
			</div>`;
		window.renderWagonWheelSVG(containerEl.querySelector('#ww-inner-svg'), shots, { maxWidth: 245 });
	};
})();

