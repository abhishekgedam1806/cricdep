/**
 * Shared Custom Poster Template Engine for CricDep Admin Studio & Live App.
 * Renders admin-uploaded blank backgrounds + optional foreground overlay PNGs
 * using dynamic MVP, Team Squad, or Match Result data with zero AI generation.
 */
(() => {
	const CD_POSTER_PRESETS = {
		mvp: [
			{ key: 'mvp_circle_hero', label: 'Center Circle + Card & Stats' },
			{ key: 'mvp_left_photo', label: 'Left Portrait + Right Stats' },
			{ key: 'mvp_cric_vs', label: 'CricHeroes VS Scorecard' },
			{ key: 'mvp_bottom_strip', label: 'Hero Cutout + Bottom 5-Stat Strip' }
		],
		team: [
			{ key: 'team_grid_4col', label: '4-Column Official Squad Grid' },
			{ key: 'team_circle_grid', label: 'Circle Portraits + Dark Nameplates' },
			{ key: 'team_captain_split', label: 'Captain Split (Right Hero + Left Grid)' },
			{ key: 'team_leaders_top3', label: 'Leadership Top 3 + Squad Rows' }
		],
		match: [
			{ key: 'match_vs_poster', label: 'VS Team Crests + Verdict Card' },
			{ key: 'match_minimal_bar', label: 'Minimal Winner Focus + Score Strip' }
		]
	};

	const _cutoutCache = new WeakMap();

	/**
	 * Removes exterior near-white studio background from default avatars using edge-seeded floodfill.
	 */
	function cdExtractWhiteCutout(img) {
		if (!img || !img.naturalWidth) return img;
		if (_cutoutCache.has(img)) return _cutoutCache.get(img);
		try {
			const w = img.naturalWidth, h = img.naturalHeight;
			const cv = document.createElement('canvas');
			cv.width = w; cv.height = h;
			const c = cv.getContext('2d');
			c.drawImage(img, 0, 0, w, h);
			const id = c.getImageData(0, 0, w, h);
			const d = id.data;
			const tot = w * h;
			const vis = new Uint8Array(tot);
			const bg = new Uint8Array(tot);
			const q = new Int32Array(tot);
			let head = 0, tail = 0;

			const isWhite = (idx) => {
				const p = idx << 2;
				const r = d[p], g = d[p + 1], b = d[p + 2];
				const mn = r < g ? (r < b ? r : b) : (g < b ? g : b);
				const mx = r > g ? (r > b ? r : b) : (g > b ? g : b);
				return d[p + 3] < 40 || (mn >= 210 && (mx - mn) <= 28);
			};

			for (let x = 0; x < w; x++) {
				for (const y of [0, h - 1]) {
					const idx = y * w + x;
					if (!vis[idx] && isWhite(idx)) { vis[idx] = 1; q[tail++] = idx; }
				}
			}
			for (let y = 0; y < h; y++) {
				for (const x of [0, w - 1]) {
					const idx = y * w + x;
					if (!vis[idx] && isWhite(idx)) { vis[idx] = 1; q[tail++] = idx; }
				}
			}
			while (head < tail) {
				const idx = q[head++];
				bg[idx] = 1;
				const x = idx % w, y = (idx - x) / w;
				if (x + 1 < w) { const n = idx + 1; if (!vis[n] && isWhite(n)) { vis[n] = 1; q[tail++] = n; } }
				if (x - 1 >= 0) { const n = idx - 1; if (!vis[n] && isWhite(n)) { vis[n] = 1; q[tail++] = n; } }
				if (y + 1 < h) { const n = idx + w; if (!vis[n] && isWhite(n)) { vis[n] = 1; q[tail++] = n; } }
				if (y - 1 >= 0) { const n = idx - w; if (!vis[n] && isWhite(n)) { vis[n] = 1; q[tail++] = n; } }
			}
			for (let i = 0; i < tot; i++) {
				if (bg[i]) d[(i << 2) + 3] = 0;
			}
			c.putImageData(id, 0, 0);
			_cutoutCache.set(img, cv);
			return cv;
		} catch (_) {
			return img;
		}
	}

	function _roundRect(ctx, x, y, w, h, r) {
		const rr = Math.min(r, w / 2, h / 2);
		ctx.beginPath();
		ctx.moveTo(x + rr, y);
		ctx.lineTo(x + w - rr, y);
		ctx.quadraticCurveTo(x + w, y, x + w, y + rr);
		ctx.lineTo(x + w, y + h - rr);
		ctx.quadraticCurveTo(x + w, y + h, x + w - rr, y + h);
		ctx.lineTo(x + rr, y + h);
		ctx.quadraticCurveTo(x, y + h, x, y + h - rr);
		ctx.lineTo(x, y + rr);
		ctx.quadraticCurveTo(x, y, x + rr, y);
		ctx.closePath();
	}

	function _clipTxt(ctx, txt, maxW) {
		const s = String(txt || '');
		if (!s || maxW <= 20) return s;
		if (ctx.measureText(s).width <= maxW) return s;
		let lo = 0, hi = s.length;
		while (lo < hi) {
			const mid = (lo + hi + 1) >> 1;
			if (ctx.measureText(s.slice(0, mid) + '…').width <= maxW) lo = mid;
			else hi = mid - 1;
		}
		return lo > 0 ? s.slice(0, lo) + '…' : '…';
	}

	function _drawCover(ctx, img, x, y, w, h, topBias = 0.14) {
		const iw = img && (img.naturalWidth || img.width);
		const ih = img && (img.naturalHeight || img.height);
		if (!iw || !ih) return;
		const sc = Math.max(w / iw, h / ih);
		const sw = w / sc, sh = h / sc;
		const sx = Math.max(0, (iw - sw) / 2);
		const sy = Math.max(0, Math.min(ih - sh, (ih - sh) * topBias));
		ctx.drawImage(img, sx, sy, sw, sh, x, y, w, h);
	}

	function _drawPlayerPhoto(ctx, photoImg, x, y, w, h, shape, initStr, accentCol) {
		const src = (shape === 'cutout' && photoImg) ? cdExtractWhiteCutout(photoImg) : photoImg;
		ctx.save();
		if (shape === 'cutout') {
			if (src) {
				const iw = src.naturalWidth || src.width, ih = src.naturalHeight || src.height;
				const sc = Math.min(w / iw, h / ih);
				const dw = iw * sc, dh = ih * sc;
				ctx.drawImage(src, x + (w - dw) / 2, y + h - dh, dw, dh);
			}
			ctx.restore();
			return;
		}
		if (shape === 'circle') {
			const r = Math.min(w, h) / 2, cx = x + w / 2, cy = y + h / 2;
			ctx.beginPath(); ctx.arc(cx, cy, r, 0, Math.PI * 2); ctx.clip();
			ctx.fillStyle = '#0F172A'; ctx.fillRect(cx - r, cy - r, r * 2, r * 2);
			if (src) _drawCover(ctx, src, cx - r, cy - r, r * 2, r * 2, 0.14);
			else {
				ctx.fillStyle = accentCol; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
				ctx.font = `900 ${Math.round(r * 0.65)}px "Barlow Condensed", Impact, sans-serif`;
				ctx.fillText(initStr || 'P', cx, cy + 4);
			}
			ctx.restore();
			ctx.beginPath(); ctx.arc(cx, cy, r, 0, Math.PI * 2);
			ctx.lineWidth = Math.max(4, r * 0.032); ctx.strokeStyle = accentCol; ctx.stroke();
			return;
		}
		const rad = shape === 'rounded' ? Math.min(24, w * 0.07) : 4;
		_roundRect(ctx, x, y, w, h, rad); ctx.clip();
		ctx.fillStyle = '#0F172A'; ctx.fillRect(x, y, w, h);
		if (src) _drawCover(ctx, src, x, y, w, h, 0.14);
		else {
			ctx.fillStyle = accentCol; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
			ctx.font = `900 ${Math.round(Math.min(w, h) * 0.34)}px "Barlow Condensed", Impact, sans-serif`;
			ctx.fillText(initStr || 'P', x + w / 2, y + h / 2);
		}
		ctx.restore();
		_roundRect(ctx, x, y, w, h, rad);
		ctx.lineWidth = 4; ctx.strokeStyle = accentCol; ctx.stroke();
	}

	function _drawLogoCircle(ctx, logoImg, cx, cy, r, accentCol, fallbackInit) {
		ctx.save();
		ctx.beginPath(); ctx.arc(cx, cy, r, 0, Math.PI * 2);
		ctx.fillStyle = logoImg ? '#FFFFFF' : '#0B1220'; ctx.fill();
		if (logoImg && (logoImg.naturalWidth || logoImg.width)) {
			ctx.save(); ctx.beginPath(); ctx.arc(cx, cy, r - 3, 0, Math.PI * 2); ctx.clip();
			_drawCover(ctx, logoImg, cx - r + 3, cy - r + 3, (r - 3) * 2, (r - 3) * 2, 0.5);
			ctx.restore();
		} else {
			ctx.fillStyle = accentCol; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
			ctx.font = `900 ${Math.round(r * 0.72)}px "Barlow Condensed", Impact, sans-serif`;
			ctx.fillText((fallbackInit || 'XI').slice(0, 2).toUpperCase(), cx, cy + 2);
		}
		ctx.beginPath(); ctx.arc(cx, cy, r, 0, Math.PI * 2);
		ctx.lineWidth = 4; ctx.strokeStyle = accentCol; ctx.stroke();
		ctx.restore();
	}

	function _drawSafeZoneGuide(ctx, W, H, type, presetKey) {
		ctx.save();
		ctx.strokeStyle = 'rgba(34, 197, 94, 0.85)';
		ctx.lineWidth = 3;
		ctx.setLineDash([12, 8]);
		const box = (x, y, w, h, label) => {
			ctx.fillStyle = 'rgba(34, 197, 94, 0.10)';
			ctx.fillRect(x, y, w, h);
			ctx.strokeRect(x, y, w, h);
			ctx.fillStyle = '#22C55E';
			ctx.font = '800 22px Arial, sans-serif';
			ctx.textAlign = 'left';
			ctx.textBaseline = 'top';
			ctx.fillText(label, x + 12, y + 10);
		};
		if (type === 'team') {
			box(80, 60, W - 160, 240, 'HEADER / TEAM NAME SAFE ZONE');
			if (presetKey === 'team_captain_split') {
				box(64, 330, 650, 1280, 'SQUAD PLAYERS GRID');
				box(748, 380, 628, 920, 'CAPTAIN HERO PHOTO ZONE');
			} else {
				box(64, 330, W - 128, 1280, 'SQUAD PLAYERS GRID SAFE ZONE');
			}
			box(80, 1650, W - 160, 100, 'CRICDEP / CITY FOOTER');
		} else if (type === 'match') {
			box(70, 60, W - 140, 160, 'TOURNAMENT / HEADER');
			box(70, 260, W - 140, 560, 'TEAM LOGOS + SCORES VS ZONE');
			box(70, 860, W - 140, 320, 'VERDICT & TOP PERFORMERS');
			box(70, 1230, W - 140, 75, 'FOOTER');
		} else {
			box(60, 48, W - 120, 170, 'HEADER / TITLE SAFE ZONE');
			if (presetKey === 'mvp_left_photo') {
				box(60, 250, 480, 650, 'PLAYER PHOTO');
				box(570, 250, 450, 650, 'STATS ZONE');
			} else if (presetKey === 'mvp_cric_vs') {
				box(56, 200, 470, 710, 'TITLE + NAME + BATTING');
				box(556, 190, 468, 720, 'PLAYER PHOTO + BOWLING');
			} else if (presetKey === 'mvp_bottom_strip') {
				box(220, 210, 640, 680, 'HERO CUTOUT / PHOTO');
				box(0, 895, W, 160, 'NAME & TEAM RIBBON');
			} else {
				box(280, 240, 520, 580, 'CENTER PLAYER PHOTO + NAME');
				box(60, 880, W - 120, 190, 'STATS PODS');
			}
			box(60, 1100, W - 120, 190, 'MATCH SCORE / VERDICT / FOOTER');
		}
		ctx.restore();
	}

	/**
	 * Renders any custom Admin template onto `canvas` using dynamic app or preview data.
	 */
	function cdDrawCustomPosterTemplate(canvas, tpl, data, opts = {}) {
		if (!canvas || !tpl) return false;
		const type = String(tpl.poster_type || data?.kind || 'mvp').toLowerCase();
		const isTeam = type === 'team';
		const W = isTeam ? 1440 : 1080;
		const H = isTeam ? 1800 : 1350;
		canvas.width = W;
		canvas.height = H;
		const ctx = canvas.getContext('2d');
		ctx.clearRect(0, 0, W, H);

		let cfg = {};
		try { cfg = typeof tpl.layout_json === 'string' ? JSON.parse(tpl.layout_json || '{}') : (tpl.layout_json || {}); } catch (_) { cfg = {}; }
		const textCol = cfg.textColor || '#FFFFFF';
		const accentCol = cfg.accentColor || '#FACC15';
		const photoShape = cfg.photoShape || (tpl.preset_key === 'mvp_circle_hero' || tpl.preset_key === 'team_circle_grid' ? 'circle' : 'rounded');
		const pyOff = Number(cfg.photoY || 0);
		const tyOff = Number(cfg.textY || 0);
		const dimAlpha = Math.max(0, Math.min(0.65, Number(cfg.dimAlpha ?? 0.12)));
		const showLogo = cfg.showLogo !== false;
		const showStats = cfg.showStats !== false;
		const showVerdict = cfg.showVerdict !== false;
		const preset = tpl.preset_key || (isTeam ? 'team_grid_4col' : (type === 'match' ? 'match_vs_poster' : 'mvp_circle_hero'));

		// 1. Background image (Admin's real Photoshop/Canva graphic)
		if (opts.bgImg) {
			_drawCover(ctx, opts.bgImg, 0, 0, W, H, 0.5);
		} else {
			const g = ctx.createLinearGradient(0, 0, W, H);
			g.addColorStop(0, '#0F172A'); g.addColorStop(1, '#1E293B');
			ctx.fillStyle = g; ctx.fillRect(0, 0, W, H);
		}
		if (dimAlpha > 0) {
			ctx.fillStyle = `rgba(5, 9, 20, ${dimAlpha})`;
			ctx.fillRect(0, 0, W, H);
		}

		// 2. Render Dynamic Data Layer according to Category & Preset
		if (isTeam) {
			const tName = String(data.teamName || 'CRICKET TEAM').toUpperCase();
			const city = String(data.city || '').toUpperCase();
			const players = Array.isArray(data.players) ? data.players : [];
			const n = players.length;

			if (showLogo) _drawLogoCircle(ctx, opts.logoImg, 130, 128 + tyOff * 0.4, 56, accentCol, tName);
			ctx.textAlign = 'center'; ctx.textBaseline = 'alphabetic';
			ctx.fillStyle = textCol;
			ctx.font = 'italic 900 92px "Barlow Condensed", Impact, sans-serif';
			ctx.fillText(_clipTxt(ctx, tName, W - 360), W / 2 + (showLogo ? 40 : 0), 144 + tyOff * 0.4);
			ctx.fillStyle = accentCol;
			ctx.font = '800 34px "Ubuntu Sans", Arial, sans-serif';
			ctx.fillText(_clipTxt(ctx, city ? `OFFICIAL SQUAD  ·  ${city}` : 'OFFICIAL PLAYING SQUAD', W - 260), W / 2 + (showLogo ? 40 : 0), 202 + tyOff * 0.4);

			if (preset === 'team_captain_split' && n > 0) {
				const cap = players[0];
				const rest = players.slice(1, 13);
				_drawPlayerPhoto(ctx, cap.img, 760, 340 + pyOff, 600, 740, photoShape === 'circle' ? 'rounded' : photoShape, cap.name[0], accentCol);
				ctx.fillStyle = 'rgba(8,15,32,0.9)'; _roundRect(ctx, 760, 1105 + pyOff, 600, 150, 16); ctx.fill();
				ctx.strokeStyle = accentCol; ctx.lineWidth = 3; ctx.stroke();
				ctx.fillStyle = accentCol; ctx.font = '800 26px "Ubuntu Sans", sans-serif';
				ctx.fillText(cap.role || 'CAPTAIN', 1060, 1152 + pyOff);
				ctx.fillStyle = textCol; ctx.font = 'italic 900 54px "Barlow Condensed", Impact, sans-serif';
				ctx.fillText(_clipTxt(ctx, cap.name.toUpperCase(), 540), 1060, 1222 + pyOff);

				const cols = 2, bw = 310, bh = 250, gx = 24, gy = 22;
				rest.forEach((pl, i) => {
					const col = i % cols, row = Math.floor(i / cols);
					const bx = 64 + col * (bw + gx), by = 340 + pyOff + row * (bh + gy);
					if (by + bh > 1620) return;
					_drawPlayerPhoto(ctx, pl.img, bx + 20, by, bw - 40, bh - 68, photoShape, pl.name[0], accentCol);
					ctx.fillStyle = 'rgba(8,15,32,0.88)'; _roundRect(ctx, bx, by + bh - 64, bw, 56, 10); ctx.fill();
					ctx.fillStyle = textCol; ctx.font = '800 26px "Barlow Condensed", Impact, sans-serif';
					ctx.fillText(_clipTxt(ctx, pl.name.toUpperCase(), bw - 20), bx + bw / 2, by + bh - 26);
				});
			} else {
				const maxShow = players.slice(0, 16);
				const cols = maxShow.length <= 6 ? 3 : 4;
				const rows = Math.max(1, Math.ceil(maxShow.length / cols));
				const cardW = cols === 3 ? 360 : 292;
				const gapX = cols === 3 ? 64 : 42;
				const areaH = 1280;
				const cardH = Math.min(395, Math.floor((areaH - (rows - 1) * 32) / rows));
				const topY = 310 + pyOff + Math.max(0, (areaH - rows * cardH - (rows - 1) * 32) / 2);

				maxShow.forEach((pl, i) => {
					const r = Math.floor(i / cols), c = i % cols;
					const inRow = (r === rows - 1 && maxShow.length % cols !== 0) ? (maxShow.length % cols) : cols;
					const rowW = inRow * cardW + (inRow - 1) * gapX;
					const startX = (W - rowW) / 2;
					const bx = startX + c * (cardW + gapX);
					const by = topY + r * (cardH + 32);
					const phH = Math.max(120, cardH - 76);
					const useShape = preset === 'team_circle_grid' ? 'circle' : photoShape;
					if (useShape === 'circle') {
						const diam = Math.min(cardW - 34, phH);
						_drawPlayerPhoto(ctx, pl.img, bx + (cardW - diam) / 2, by, diam, diam, 'circle', pl.name[0], accentCol);
					} else {
						_drawPlayerPhoto(ctx, pl.img, bx + 12, by, cardW - 24, phH, useShape, pl.name[0], accentCol);
					}
					if (pl.role) {
						ctx.fillStyle = accentCol; _roundRect(ctx, bx + cardW - 64, by + 8, 52, 34, 8); ctx.fill();
						ctx.fillStyle = '#090D16'; ctx.font = '900 20px "Ubuntu Sans", sans-serif'; ctx.textAlign = 'center';
						ctx.fillText(pl.role, bx + cardW - 38, by + 32);
					}
					ctx.fillStyle = 'rgba(9,13,24,0.88)'; _roundRect(ctx, bx, by + phH + 6, cardW, 64, 12); ctx.fill();
					ctx.strokeStyle = accentCol; ctx.lineWidth = 2; ctx.stroke();
					ctx.fillStyle = textCol; ctx.textAlign = 'center';
					ctx.font = '900 32px "Barlow Condensed", Impact, sans-serif';
					ctx.fillText(_clipTxt(ctx, pl.name.toUpperCase(), cardW - 24), bx + cardW / 2, by + phH + 49);
				});
			}

			if (showVerdict) {
				ctx.textAlign = 'center'; ctx.fillStyle = textCol;
				ctx.font = 'italic 900 44px "Barlow Condensed", Impact, sans-serif';
				ctx.fillText('CRICDEP', W / 2, 1732);
			}
		} else if (type === 'match') {
			const t1 = String(data.team1Name || 'TEAM A').toUpperCase();
			const t2 = String(data.team2Name || 'TEAM B').toUpperCase();
			const s1 = String(data.team1Score || '148/5');
			const s2 = String(data.team2Score || '121/8');
			const comp = String(data.competition || 'CRICDEP MATCH').toUpperCase();
			const verdict = String(data.resultLine || 'MATCH RESULT').toUpperCase();

			ctx.textAlign = 'center'; ctx.fillStyle = accentCol;
			ctx.font = '800 34px "Ubuntu Sans", sans-serif';
			ctx.fillText(_clipTxt(ctx, comp, W - 120), W / 2, 132 + tyOff);
			ctx.fillStyle = textCol; ctx.font = 'italic 900 76px "Barlow Condensed", Impact, sans-serif';
			ctx.fillText('MATCH RESULT', W / 2, 224 + tyOff);

			[
				[t1, s1, data.team1Overs || '20.0 OV', opts.t1Img, 310 + pyOff],
				[t2, s2, data.team2Overs || '20.0 OV', opts.t2Img, 570 + pyOff]
			].forEach(([tn, sc, ov, lg, yy]) => {
				ctx.fillStyle = 'rgba(9,13,24,0.82)'; _roundRect(ctx, 72, yy, W - 144, 196, 24); ctx.fill();
				ctx.strokeStyle = accentCol; ctx.lineWidth = 3; ctx.stroke();
				if (showLogo) _drawLogoCircle(ctx, lg, 180, yy + 98, 62, accentCol, tn);
				ctx.textAlign = 'left'; ctx.fillStyle = textCol;
				ctx.font = '900 44px "Barlow Condensed", Impact, sans-serif';
				ctx.fillText(_clipTxt(ctx, tn, 480), 275, yy + 90);
				ctx.fillStyle = '#94A3B8'; ctx.font = '700 24px "Ubuntu Sans", sans-serif';
				ctx.fillText(ov, 275, yy + 132);
				ctx.textAlign = 'right'; ctx.fillStyle = accentCol;
				ctx.font = '900 84px "Barlow Condensed", Impact, sans-serif';
				ctx.fillText(sc, W - 110, yy + 126);
			});

			if (showVerdict) {
				ctx.fillStyle = accentCol; _roundRect(ctx, 90, 910 + tyOff, W - 180, 94, 47); ctx.fill();
				ctx.fillStyle = '#090D16'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
				ctx.font = '900 40px "Barlow Condensed", Impact, sans-serif';
				ctx.fillText(_clipTxt(ctx, verdict, W - 240), W / 2, 957 + tyOff);
				ctx.textBaseline = 'alphabetic';
				ctx.fillStyle = textCol; ctx.font = 'italic 900 38px "Barlow Condensed", Impact, sans-serif';
				ctx.fillText('CRICDEP VERIFIED SCORECARD', W / 2, 1285);
			}
		} else {
			// MVP / POTM Poster
			const pName = String(data.playerName || 'PLAYER NAME').toUpperCase();
			const tName = String(data.teamName || 'CRICKET CLUB').toUpperCase();
			const comp = String(data.competition || 'TOURNAMENT').toUpperCase();
			const pts = Math.round(Number(data.mvpPoints) || 0);
			const pInit = pName.split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('') || 'M';
			const batV = (data.battingStat && data.battingStat !== '—') ? data.battingStat : `${data.runs ?? 0} (${data.balls ?? 0})`;
			const bowlV = (data.bowlingStat && data.bowlingStat !== '—') ? data.bowlingStat : `${data.wkts ?? 0}/${data.runsCon ?? 0}`;
			const fldV = String(data.fieldingStat ?? ((data.catches || 0) + (data.runouts || 0)));

			ctx.textBaseline = 'alphabetic';
			if (preset === 'mvp_left_photo') {
				if (showLogo) _drawLogoCircle(ctx, opts.logoImg, 122, 108 + tyOff * 0.4, 48, accentCol, tName);
				ctx.textAlign = 'left'; ctx.fillStyle = accentCol;
				ctx.font = '800 24px "Ubuntu Sans", sans-serif';
				ctx.fillText(_clipTxt(ctx, comp, 680), showLogo ? 194 : 64, 96 + tyOff * 0.4);
				ctx.fillStyle = textCol; ctx.font = 'italic 900 72px "Barlow Condensed", Impact, sans-serif';
				ctx.fillText('PLAYER OF THE MATCH', showLogo ? 194 : 64, 162 + tyOff * 0.4);

				_drawPlayerPhoto(ctx, opts.photoImg, 64, 240 + pyOff, 470, 590, photoShape, pInit, accentCol);
				if (showStats) {
					[
						['BATTING', batV, data.battingSub || ''],
						['BOWLING', bowlV, data.bowlingSub || ''],
						['MVP POINTS', `${pts} PTS`, tName]
					].forEach(([lbl, big, sub], i) => {
						const bx = 568, by = 240 + pyOff + i * 206, bw = 448, bh = 182;
						ctx.fillStyle = 'rgba(9,13,24,0.82)'; _roundRect(ctx, bx, by, bw, bh, 18); ctx.fill();
						ctx.strokeStyle = accentCol; ctx.lineWidth = 2.5; ctx.stroke();
						ctx.textAlign = 'center'; ctx.fillStyle = accentCol;
						ctx.font = '800 20px "Ubuntu Sans", sans-serif'; ctx.fillText(lbl, bx + bw / 2, by + 44);
						ctx.fillStyle = textCol; ctx.font = '900 68px "Barlow Condensed", Impact, sans-serif';
						ctx.fillText(_clipTxt(ctx, big, bw - 36), bx + bw / 2, by + 114);
						ctx.fillStyle = '#CBD5E1'; ctx.font = '700 18px "Ubuntu Sans", sans-serif';
						ctx.fillText(_clipTxt(ctx, sub, bw - 36), bx + bw / 2, by + 154);
					});
				}
				ctx.fillStyle = accentCol; _roundRect(ctx, 64, 882 + tyOff, W - 128, 114, 16); ctx.fill();
				ctx.fillStyle = '#090D16'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
				ctx.font = 'italic 900 68px "Barlow Condensed", Impact, sans-serif';
				ctx.fillText(_clipTxt(ctx, pName, W - 180), W / 2, 939 + tyOff);
				ctx.textBaseline = 'alphabetic';
			} else if (preset === 'mvp_bottom_strip') {
				ctx.textAlign = 'center'; ctx.fillStyle = textCol;
				ctx.font = 'italic 900 84px "Barlow Condensed", Impact, sans-serif';
				ctx.fillText('PLAYER OF THE MATCH', W / 2, 146 + tyOff * 0.5);
				ctx.fillStyle = accentCol; ctx.font = '800 26px "Ubuntu Sans", sans-serif';
				ctx.fillText(_clipTxt(ctx, `${tName}  ·  ${comp}`, W - 120), W / 2, 194 + tyOff * 0.5);
				_drawPlayerPhoto(ctx, opts.photoImg, 250, 236 + pyOff, 580, 620, photoShape, pInit, accentCol);
				ctx.fillStyle = 'rgba(9,13,24,0.92)'; ctx.fillRect(0, 868 + tyOff, W, 128);
				ctx.fillStyle = accentCol; ctx.fillRect(0, 868 + tyOff, W, 6);
				ctx.textAlign = 'center'; ctx.fillStyle = textCol;
				ctx.font = 'italic 900 76px "Barlow Condensed", Impact, sans-serif';
				ctx.fillText(_clipTxt(ctx, pName, W - 120), W / 2, 956 + tyOff);
				if (showStats) {
					const st = [[String(data.runs ?? 0), 'RUNS'], [String(data.balls ?? 0), 'BALLS'], [String(data.sr ?? '0'), 'SR'], [bowlV, 'BOWL'], [`${pts}`, 'MVP PTS']];
					const sw = W / 5;
					ctx.fillStyle = accentCol; ctx.fillRect(0, 1020, W, 134);
					st.forEach(([v, l], i) => {
						ctx.textAlign = 'center'; ctx.fillStyle = '#090D16';
						ctx.font = '900 58px "Barlow Condensed", Impact, sans-serif';
						ctx.fillText(_clipTxt(ctx, v, sw - 20), i * sw + sw / 2, 1094);
						ctx.font = '800 18px "Ubuntu Sans", sans-serif';
						ctx.fillText(l, i * sw + sw / 2, 1130);
					});
				}
			} else {
				// mvp_circle_hero & mvp_cric_vs default balanced layout
				if (showLogo) _drawLogoCircle(ctx, opts.logoImg, 134, 116 + tyOff * 0.4, 54, accentCol, tName);
				ctx.textAlign = showLogo ? 'left' : 'center';
				const tx = showLogo ? 216 : W / 2;
				ctx.fillStyle = accentCol; ctx.font = '800 24px "Ubuntu Sans", sans-serif';
				ctx.fillText(_clipTxt(ctx, comp, showLogo ? 760 : 900), tx, 100 + tyOff * 0.4);
				ctx.fillStyle = textCol; ctx.font = 'italic 900 74px "Barlow Condensed", Impact, sans-serif';
				ctx.fillText('PLAYER OF THE MATCH', tx, 168 + tyOff * 0.4);

				const cx = W / 2, cy = 445 + pyOff, r = 205;
				ctx.fillStyle = 'rgba(9,13,24,0.88)';
				_roundRect(ctx, cx - 270, cy, 540, r + 225, 34); ctx.fill();
				ctx.strokeStyle = accentCol; ctx.lineWidth = 4; ctx.stroke();

				_drawPlayerPhoto(ctx, opts.photoImg, cx - r, cy - r, r * 2, r * 2, photoShape, pInit, accentCol);
				ctx.textAlign = 'center'; ctx.fillStyle = textCol;
				ctx.font = 'italic 900 62px "Barlow Condensed", Impact, sans-serif';
				ctx.fillText(_clipTxt(ctx, pName, 490), cx, cy + r + 72);
				ctx.fillStyle = accentCol; ctx.font = '800 26px "Ubuntu Sans", sans-serif';
				ctx.fillText(_clipTxt(ctx, `${tName}  ·  ${pts} MVP PTS`, 490), cx, cy + r + 122);

				if (showStats) {
					const items = [[batV, 'BATTING'], [bowlV, 'BOWLING'], [fldV, 'FIELDING']];
					const bw = 290, gap = 34, sx0 = (W - (bw * 3 + gap * 2)) / 2;
					items.forEach(([v, l], i) => {
						const bx = sx0 + i * (bw + gap), by = 928 + tyOff;
						ctx.fillStyle = 'rgba(9,13,24,0.88)'; _roundRect(ctx, bx, by, bw, 132, 24); ctx.fill();
						ctx.strokeStyle = accentCol; ctx.lineWidth = 3; ctx.stroke();
						ctx.fillStyle = textCol; ctx.font = '900 56px "Barlow Condensed", Impact, sans-serif';
						ctx.fillText(_clipTxt(ctx, v, bw - 30), bx + bw / 2, by + 72);
						ctx.fillStyle = accentCol; ctx.font = '800 18px "Ubuntu Sans", sans-serif';
						ctx.fillText(l, bx + bw / 2, by + 108);
					});
				}
			}

			if (showVerdict) {
				ctx.textAlign = 'center'; ctx.fillStyle = textCol;
				ctx.font = '700 24px "Ubuntu Sans", sans-serif';
				ctx.fillText(_clipTxt(ctx, data.resultLine || data.matchLine || '', W - 120), W / 2, 1212);
				ctx.fillStyle = accentCol; ctx.font = 'italic 900 40px "Barlow Condensed", Impact, sans-serif';
				ctx.fillText('CRICDEP', W / 2, 1286);
			}
		}

		// 3. Optional Foreground Overlay PNG (Graphic Designer's Borders / Ribbons drawn OVER photo!)
		if (opts.ovImg && (opts.ovImg.naturalWidth || opts.ovImg.width)) {
			_drawCover(ctx, opts.ovImg, 0, 0, W, H, 0.5);
		}

		// 4. Optional Safe-Zone Grid Guide (Admin Preview only)
		if (opts.showGuide) _drawSafeZoneGuide(ctx, W, H, type, preset);

		return true;
	}

	window.CD_POSTER_PRESETS = CD_POSTER_PRESETS;
	window.cdExtractWhiteCutout = cdExtractWhiteCutout;
	window.cdDrawCustomPosterTemplate = cdDrawCustomPosterTemplate;
})();
