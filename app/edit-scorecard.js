/* ============================================================
 * CricketDep — CricHeroes-style Edit Scorecard (Ball-by-Ball)
 * Works for BOTH live and completed/finalized matches.
 * Zero external libraries — plain HTML/CSS/JS.
 * ============================================================ */
(function () {
  const DEFAULT_AVATAR = 'assets/images/avatars/avatar_batsman.png?v=4';
  const ESC_MODAL_ID = 'cric-edit-scorecard-modal';

  const state = {
    match: null,
    matchId: 0,
    tab: 'balls',          // 'balls' | 'info' | 'edits'
    subView: 'main',       // 'main' | 'edit_ball' | 'swap_batter' | 'swap_bowler' | 'totals'
    openInnings: { 0: true, 1: false },
    editingBallIdx: -1,
    ballDraft: null,
    swapCtx: null,         // { role: 'batter'|'bowler', track, overNo, oldName, selectedName, scope: 'over'|'innings' }
    warnDismissed: false,
    dirty: false,
    saving: false
  };

  function esc(str) {
    return String(str == null ? '' : str)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function clone(obj) {
    return JSON.parse(JSON.stringify(obj));
  }

  function injectStyles() {
    if (document.getElementById('cric-esc-styles')) return;
    const st = document.createElement('style');
    st.id = 'cric-esc-styles';
    st.textContent = `
      #${ESC_MODAL_ID} .modal-content {
        border: none; border-radius: 20px; overflow: hidden;
        background: #F1F5F9; max-height: 92dvh; display: flex; flex-direction: column;
      }
      #${ESC_MODAL_ID} .esc-header {
        background: #B91C1C; color: #FFFFFF; padding: 12px 14px;
        display: flex; align-items: center; justify-content: space-between; gap: 10px;
        flex-shrink: 0;
      }
      #${ESC_MODAL_ID} .esc-hbtn {
        width: 34px; height: 34px; border: none; border-radius: 50%;
        background: rgba(255,255,255,0.16); color: #FFFFFF;
        display: inline-flex; align-items: center; justify-content: center;
        cursor: pointer; flex-shrink: 0;
      }
      #${ESC_MODAL_ID} .esc-hbtn i { margin: 0 !important; font-size: 14px; }
      #${ESC_MODAL_ID} .esc-title { font-size: 16.5px; font-weight: 800; margin: 0; line-height: 1.2; }
      #${ESC_MODAL_ID} .esc-sub { font-size: 11px; color: rgba(255,255,255,0.88); margin-top: 1px; }
      #${ESC_MODAL_ID} .esc-tabs {
        display: grid; grid-template-columns: repeat(3, minmax(0, 1fr));
        background: #FFFFFF; border-bottom: 1px solid #CBD5E1; flex-shrink: 0;
      }
      #${ESC_MODAL_ID} .esc-tab {
        border: none; background: transparent; color: #475569;
        padding: 10px 6px; font-size: 12px; font-weight: 800;
        border-bottom: 3px solid transparent; cursor: pointer;
        display: inline-flex; align-items: center; justify-content: center; gap: 5px;
      }
      #${ESC_MODAL_ID} .esc-tab i { margin: 0 !important; font-size: 11.5px; }
      #${ESC_MODAL_ID} .esc-tab.active { color: #B91C1C; border-bottom-color: #B91C1C; }
      #${ESC_MODAL_ID} .esc-body {
        flex: 1 1 auto; min-height: 0; overflow-y: auto; -webkit-overflow-scrolling: touch;
        padding-bottom: 14px;
      }
      #${ESC_MODAL_ID} .esc-warn-bar {
        display: flex; align-items: center; justify-content: space-between; gap: 8px;
        background: #FFFBEB; border-bottom: 1px solid #FDE68A; color: #78350F;
        padding: 8px 14px; font-size: 11.5px; font-weight: 600;
      }
      #${ESC_MODAL_ID} .esc-result-strip {
        background: #FFFFFF; padding: 10px 14px; font-size: 12.5px; font-weight: 800;
        color: #0F172A; border-bottom: 1px solid #E2E8F0;
      }
      #${ESC_MODAL_ID} .esc-inn-head {
        width: 100%; border: none; border-top: 1px solid #CBD5E1; border-bottom: 1px solid #CBD5E1;
        background: #E2E8F0; color: #0F172A; padding: 10px 14px;
        display: flex; align-items: center; justify-content: space-between; gap: 10px;
        cursor: pointer; text-align: left; margin-top: 6px;
      }
      #${ESC_MODAL_ID} .esc-inn-head i { margin: 0 !important; }
      #${ESC_MODAL_ID} .esc-inn-team { font-size: 14px; font-weight: 800; }
      #${ESC_MODAL_ID} .esc-inn-score { font-size: 16px; font-weight: 900; font-variant-numeric: tabular-nums; }
      #${ESC_MODAL_ID} .esc-inn-ov { font-size: 11.5px; font-weight: 600; color: #334155; }
      #${ESC_MODAL_ID} .esc-over-row {
        display: grid; grid-template-columns: 82px minmax(0, 1fr); gap: 10px;
        padding: 10px 12px; background: #FFFFFF; border-bottom: 1px solid #E2E8F0;
        align-items: flex-start;
      }
      #${ESC_MODAL_ID} .esc-ov-num { font-size: 11px; font-weight: 800; color: #475569; margin-bottom: 2px; }
      #${ESC_MODAL_ID} .esc-link-btn {
        border: none; background: transparent; padding: 0; margin: 0;
        color: #0F172A; font-size: 11.5px; font-weight: 700; text-decoration: underline;
        text-underline-offset: 2px; cursor: pointer; text-align: left; line-height: 1.3;
        word-break: break-word;
      }
      #${ESC_MODAL_ID} .esc-link-btn:hover { color: #B91C1C; }
      #${ESC_MODAL_ID} .esc-batters-line {
        display: flex; flex-wrap: wrap; gap: 4px 10px; margin-bottom: 7px;
      }
      #${ESC_MODAL_ID} .esc-balls-wrap {
        display: flex; flex-wrap: wrap; gap: 7px; align-items: center;
      }
      #${ESC_MODAL_ID} .esc-ball-chip {
        width: 34px; height: 34px; border-radius: 50%; border: none;
        display: inline-flex; align-items: center; justify-content: center;
        font-size: 10.5px; font-weight: 900; color: #FFFFFF;
        cursor: pointer; padding: 0; flex-shrink: 0;
        box-shadow: 0 2px 5px rgba(15,23,42,0.16);
        transition: transform 0.1s ease;
      }
      #${ESC_MODAL_ID} .esc-ball-chip:active { transform: scale(0.92); }
      #${ESC_MODAL_ID} .esc-ball-0 { background: #64748B; }
      #${ESC_MODAL_ID} .esc-ball-run { background: #0F172A; }
      #${ESC_MODAL_ID} .esc-ball-4 { background: #D97706; }
      #${ESC_MODAL_ID} .esc-ball-6 { background: #65A30D; }
      #${ESC_MODAL_ID} .esc-ball-ext { background: #9A3412; }
      #${ESC_MODAL_ID} .esc-ball-bye { background: #475569; }
      #${ESC_MODAL_ID} .esc-ball-w { background: #BE123C; font-size: 9px; letter-spacing: -0.2px; }
      #${ESC_MODAL_ID} .esc-avatar-grid {
        display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px;
      }
      #${ESC_MODAL_ID} .esc-pcard {
        position: relative; border: 2px solid #CBD5E1; border-radius: 12px;
        background: #FFFFFF; padding: 0; overflow: hidden; cursor: pointer;
        text-align: center; transition: border-color 0.15s ease, box-shadow 0.15s ease;
        display: flex !important; flex-direction: column !important;
        align-items: stretch !important; justify-content: flex-start !important;
        width: 100%; box-shadow: 0 2px 6px rgba(15,23,42,0.06);
      }
      #${ESC_MODAL_ID} .esc-pcard.active {
        border-color: #006837;
        box-shadow: 0 0 0 2px rgba(15,118,110,0.2);
      }
      #${ESC_MODAL_ID} .esc-pcard-img-wrap {
        position: relative; width: 100%; aspect-ratio: 1 / 1;
        background: #E2E8F0; overflow: hidden; flex-shrink: 0;
      }
      #${ESC_MODAL_ID} .esc-pcard-img {
        width: 100%; height: 100%; object-fit: cover; display: block;
      }
      #${ESC_MODAL_ID} .esc-pcard.active .esc-pcard-img-wrap::after {
        content: "\\f00c"; font-family: "Font Awesome 6 Free"; font-weight: 900;
        position: absolute; inset: 0; display: flex; align-items: center; justify-content: center;
        background: rgba(15, 118, 110, 0.72); color: #FFFFFF; font-size: 26px;
      }
      #${ESC_MODAL_ID} .esc-pcard-name {
        width: 100%; padding: 7px 6px; font-size: 11.5px; font-weight: 800; color: #0F172A;
        text-align: center; background: #FFFFFF; line-height: 1.25;
        white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        border-top: 1px solid #E2E8F0;
      }
      #${ESC_MODAL_ID} .esc-pill-row { display: flex; flex-wrap: wrap; gap: 7px; }
      #${ESC_MODAL_ID} .esc-pill {
        border: 1.5px solid #CBD5E1; background: #FFFFFF; color: #0F172A;
        border-radius: 999px; padding: 6px 14px; font-size: 12px; font-weight: 800; cursor: pointer;
      }
      #${ESC_MODAL_ID} .esc-pill.active { background: #006837; border-color: #006837; color: #FFFFFF; }
      #${ESC_MODAL_ID} .esc-pill.w-active { background: #BE123C; border-color: #BE123C; color: #FFFFFF; }
      #${ESC_MODAL_ID} .esc-footer {
        flex-shrink: 0; background: #FFFFFF; border-top: 1px solid #CBD5E1;
        padding: 10px 14px max(12px, env(safe-area-inset-bottom, 12px));
        display: flex; gap: 8px;
      }
      #${ESC_MODAL_ID} .esc-cta {
        width: 100%; border: none; border-radius: 12px; min-height: 44px;
        background: #006837; color: #FFFFFF; font-size: 14px; font-weight: 800;
        display: inline-flex; align-items: center; justify-content: center; gap: 7px; cursor: pointer;
      }
      #${ESC_MODAL_ID} .esc-cta i { margin: 0 !important; }
      #${ESC_MODAL_ID} .esc-cta:disabled { opacity: 0.6; cursor: not-allowed; }
      #${ESC_MODAL_ID} .esc-cta.secondary {
        background: #F1F5F9; color: #0F172A; border: 1px solid #CBD5E1; flex: 0 0 auto; width: auto; padding: 0 14px;
      }
      #${ESC_MODAL_ID} .esc-sec-title {
        font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.4px;
        color: #475569; margin: 12px 0 6px;
      }
    `;
    document.head.appendChild(st);
  }

  function ensureModal() {
    injectStyles();
    let el = document.getElementById(ESC_MODAL_ID);
    if (!el) {
      el = document.createElement('div');
      el.className = 'modal fade';
      el.id = ESC_MODAL_ID;
      el.tabIndex = -1;
      el.setAttribute('aria-hidden', 'true');
      el.innerHTML = `<div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" style="max-width:480px;margin:0.5rem auto;">
        <div class="modal-content" id="cric-esc-root"></div>
      </div>`;
      document.body.appendChild(el);
    }
    return el;
  }

  function getPlayerAvatar(match, name) {
    const all = [].concat((match.teamLineUp && match.teamLineUp[0]) || [], (match.teamLineUp && match.teamLineUp[1]) || []);
    const p = all.find(x => x && x.name === name);
    return (p && p.profile_image && String(p.profile_image).trim()) ? p.profile_image : DEFAULT_AVATAR;
  }

  function getBallBadge(b) {
    const t = String(b.type || '').toLowerCase();
    const ev = String(b.event || '').toLowerCase();
    const desc = String(b.desc || '').toLowerCase();
    const runs = parseInt(b.totalRuns, 10) || 0;
    if (b.isWicket || t.includes('wicket') || ev.includes('wicket') || ev === 'out') {
      if (ev.includes('stump') || desc.includes('stumped')) return { label: 'STP', cls: 'esc-ball-w' };
      if (ev.includes('bowl') || desc.includes('bowled')) return { label: 'BWL', cls: 'esc-ball-w' };
      if (ev.includes('run out') || ev.includes('runout') || desc.includes('run out')) return { label: 'RO', cls: 'esc-ball-w' };
      if (ev.includes('lbw') || desc.includes('lbw')) return { label: 'LBW', cls: 'esc-ball-w' };
      if (ev.includes('hit') || desc.includes('hit wicket')) return { label: 'HW', cls: 'esc-ball-w' };
      return { label: 'CAO', cls: 'esc-ball-w' };
    }
    if (t === 'wide' || ev.includes('wide')) return { label: runs > 1 ? `WD+${runs - 1}` : 'WD', cls: 'esc-ball-ext' };
    if (t === 'noball' || t === 'no_ball' || ev.includes('no ball')) return { label: runs > 1 ? `NB+${runs - 1}` : 'NB', cls: 'esc-ball-ext' };
    if (t === 'bye' || ev.includes('bye') && !ev.includes('leg')) return { label: `${runs}B`, cls: 'esc-ball-bye' };
    if (t === 'legbye' || t === 'leg_bye' || ev.includes('leg bye')) return { label: `${runs}LB`, cls: 'esc-ball-bye' };
    if (runs === 4 || t === 'four') return { label: '4', cls: 'esc-ball-4' };
    if (runs === 6 || t === 'six') return { label: '6', cls: 'esc-ball-6' };
    if (runs === 0) return { label: '0', cls: 'esc-ball-0' };
    return { label: String(runs), cls: 'esc-ball-run' };
  }

  function isLegalDelivery(b) {
    const t = String(b.type || '').toLowerCase();
    const ev = String(b.event || '').toLowerCase();
    if (t === 'wide' || t === 'noball' || t === 'no_ball' || ev.includes('wide') || ev.includes('no ball')) return false;
    return true;
  }

  function isBallEntry(b) {
    if (!b || typeof b !== 'object') return false;
    const t = String(b.type || '').toLowerCase();
    if (t === 'over_summary' || t === 'new_batter' || t === 'innings_break' || t === 'retired_hurt') return false;
    return b.over !== undefined && b.over !== null && b.over !== '';
  }

  function detectBallKind(b) {
    const t = String(b.type || '').toLowerCase();
    const ev = String(b.event || '').toLowerCase();
    if (b.isWicket || t.includes('wicket')) return 'wicket';
    if (t === 'wide' || ev.includes('wide')) return 'wide';
    if (t === 'noball' || t === 'no_ball' || ev.includes('no ball')) return 'noball';
    if (t === 'bye' || (ev.includes('bye') && !ev.includes('leg'))) return 'bye';
    if (t === 'legbye' || t === 'leg_bye' || ev.includes('leg bye')) return 'legbye';
    return 'runs';
  }

  function formatOverLabel(balls) {
    const b = Math.max(0, parseInt(balls, 10) || 0);
    return `${Math.floor(b / 6)}.${b % 6}`;
  }

  function getTrackForInnings(match, innIdx) {
    if (!match || !Array.isArray(match.teams)) return innIdx;
    if (match.firstBat) {
      const firstTrack = match.firstBat === match.teams[0] ? 0 : 1;
      return innIdx === 0 ? firstTrack : (1 - firstTrack);
    }
    return innIdx;
  }

  function recalculateMatchFromHistory(match) {
    const history = Array.isArray(match.commentaryHistory) ? match.commentaryHistory : [];
    const hasBalls = history.some(isBallEntry);
    if (!hasBalls) return match;

    // Reset player match stats on both teams before replay
    for (let t = 0; t <= 1; t++) {
      (match.teamLineUp?.[t] || []).forEach(p => {
        if (!p) return;
        p.runScored = 0; p.ballFaced = 0; p.ballDotted = 0;
        p.fourHitted = 0; p.sixHitted = 0; p.hasBatted = false;
        p.gotOut = false; p.status = 'yet to bat';
        p.hasBowled = false; p.ballBowled = 0; p.runGiven = 0;
        p.dotGiven = 0; p.maidenGiven = 0; p.fourConsidered = 0;
        p.sixConsidered = 0; p.wideGiven = 0; p.noBallGiven = 0;
        p.wicketTaken = 0;
      });
      if (!match.teamScoreboard) match.teamScoreboard = [{}, {}];
      match.teamScoreboard[t] = Object.assign({}, match.teamScoreboard[t] || {}, {
        runsFromBat: 0, runsFromExtras: 0, totalRunScored: 0,
        wicketFall: 0, ballsPlayed: 0, curOver: [], completedOversRuns: [],
        fallOfWickets: []
      });
    }

    const ensurePlayer = (teamIdx, name) => {
      if (!name) return null;
      match.teamLineUp = match.teamLineUp || [[], []];
      match.teamLineUp[teamIdx] = match.teamLineUp[teamIdx] || [];
      let p = match.teamLineUp[teamIdx].find(x => x && x.name === name);
      return p || null;
    };

    const overRunMap = { 0: {}, 1: {} };
    const overLegalMap = { 0: {}, 1: {} };
    const overBowlerMap = { 0: {}, 1: {} };

    history.forEach(item => {
      if (!isBallEntry(item)) return;
      const batTrack = (item.track === 0 || item.track === 1) ? item.track : getTrackForInnings(match, parseInt(item.innings, 10) || 0);
      const bowlTrack = 1 - batTrack;
      const sb = match.teamScoreboard[batTrack];
      const kind = detectBallKind(item);
      const totalR = Math.max(0, parseInt(item.totalRuns, 10) || 0);
      const legal = isLegalDelivery(item);

      const overNoBefore = Math.floor(sb.ballsPlayed / 6);
      const ballInOverBefore = (sb.ballsPlayed % 6) + 1;
      if (legal) {
        sb.ballsPlayed += 1;
        item.over = `${overNoBefore}.${ballInOverBefore}`;
        item.balls = ballInOverBefore;
      } else {
        item.over = `${overNoBefore}.${sb.ballsPlayed % 6}`;
        item.balls = sb.ballsPlayed % 6;
      }

      const ovKey = legal ? overNoBefore : Math.floor(Math.max(0, sb.ballsPlayed) / 6);
      overRunMap[batTrack][ovKey] = (overRunMap[batTrack][ovKey] || 0) + totalR;
      if (legal) overLegalMap[batTrack][ovKey] = (overLegalMap[batTrack][ovKey] || 0) + 1;
      if (item.bowlerName) overBowlerMap[batTrack][ovKey] = item.bowlerName;

      sb.totalRunScored += totalR;
      if (kind === 'wide' || kind === 'noball' || kind === 'bye' || kind === 'legbye') {
        sb.runsFromExtras += totalR;
      } else {
        sb.runsFromBat += totalR;
      }

      const batP = ensurePlayer(batTrack, item.batterName);
      if (batP) {
        batP.hasBatted = true;
        if (batP.status === 'yet to bat') batP.status = 'not out';
        if (kind === 'runs' || kind === 'wicket') {
          if (legal) batP.ballFaced += 1;
          batP.runScored += totalR;
          if (totalR === 0 && kind === 'runs' && legal) batP.ballDotted += 1;
          if (totalR === 4) batP.fourHitted += 1;
          if (totalR === 6) batP.sixHitted += 1;
        } else if (kind === 'bye' || kind === 'legbye') {
          if (legal) batP.ballFaced += 1;
          if (legal) batP.ballDotted += 1;
        }
      }

      const bowlP = ensurePlayer(bowlTrack, item.bowlerName);
      if (bowlP) {
        bowlP.hasBowled = true;
        if (legal) bowlP.ballBowled += 1;
        if (kind === 'wide') { bowlP.wideGiven += 1; bowlP.runGiven += totalR; }
        else if (kind === 'noball') { bowlP.noBallGiven += 1; bowlP.runGiven += totalR; }
        else if (kind === 'bye' || kind === 'legbye') { /* not charged to bowler */ }
        else {
          bowlP.runGiven += totalR;
          if (totalR === 0 && legal) bowlP.dotGiven += 1;
          if (totalR === 4) bowlP.fourConsidered += 1;
          if (totalR === 6) bowlP.sixConsidered += 1;
        }
      }

      if (kind === 'wicket' || item.isWicket) {
        sb.wicketFall += 1;
        if (batP) {
          batP.gotOut = true;
          batP.status = item.wicketDetails || item.event || 'out';
        }
        const evLow = String(item.event || '').toLowerCase();
        if (bowlP && !evLow.includes('run out') && !evLow.includes('runout')) {
          bowlP.wicketTaken += 1;
        }
        sb.fallOfWickets.push({
          score: sb.totalRunScored,
          wicket: sb.wicketFall,
          over: item.over,
          batter: item.batterName || ''
        });
      }

      item.score = sb.totalRunScored;
      item.wickets = sb.wicketFall;
    });

    // Rebuild completedOversRuns and maidens
    for (let t = 0; t <= 1; t++) {
      const sb = match.teamScoreboard[t];
      const keys = Object.keys(overRunMap[t]).map(Number).sort((a, b) => a - b);
      sb.completedOversRuns = [];
      keys.forEach(k => {
        const legalInOv = overLegalMap[t][k] || 0;
        const rInOv = overRunMap[t][k] || 0;
        if (legalInOv >= 6) {
          sb.completedOversRuns.push(rInOv);
          if (rInOv === 0 && overBowlerMap[t][k]) {
            const bp = ensurePlayer(1 - t, overBowlerMap[t][k]);
            if (bp) bp.maidenGiven = (bp.maidenGiven || 0) + 1;
          }
        }
      });
      // Mark active batters as playing/not out if innings started
      if (match.onStrikeBatsman) {
        const sp = ensurePlayer(match.batting === match.teams?.[0] ? 0 : 1, match.onStrikeBatsman);
        if (sp && !sp.gotOut) { sp.hasBatted = true; sp.status = 'not out'; }
      }
      if (match.nonStrikeBatsman) {
        const nsp = ensurePlayer(match.batting === match.teams?.[0] ? 0 : 1, match.nonStrikeBatsman);
        if (nsp && !nsp.gotOut) { nsp.hasBatted = true; nsp.status = 'not out'; }
      }
    }

    // Recompute verdict/winner if match is completed or has 2nd innings balls
    const firstTrack = getTrackForInnings(match, 0);
    const secondTrack = 1 - firstTrack;
    const sb1 = match.teamScoreboard[firstTrack];
    const sb2 = match.teamScoreboard[secondTrack];
    const maxBalls = (parseInt(match.noOfOvers, 10) || 0) * 6;
    const maxWkts = Math.max(1, (parseInt(match.noOfPlayers, 10) || 11) - 1);
    const isFinished = match.status === 'completed' || match.status === 'finalized' || match.verdictFlag == 4
      || (sb2 && sb2.ballsPlayed >= maxBalls && maxBalls > 0)
      || (sb2 && sb2.wicketFall >= maxWkts)
      || (sb2 && sb1 && sb2.ballsPlayed > 0 && sb2.totalRunScored > sb1.totalRunScored);
    if (isFinished && sb1 && sb2 && (sb2.ballsPlayed > 0 || sb1.ballsPlayed > 0)) {
      if (sb2.totalRunScored > sb1.totalRunScored) {
        match.verdict = `${match.teams[secondTrack]} won by ${Math.max(1, maxWkts - sb2.wicketFall)} wickets`;
        match.verdictFlag = 4;
      } else if (sb1.totalRunScored > sb2.totalRunScored && (sb2.ballsPlayed >= maxBalls || sb2.wicketFall >= maxWkts || match.status === 'completed')) {
        match.verdict = `${match.teams[firstTrack]} won by ${sb1.totalRunScored - sb2.totalRunScored} runs`;
        match.verdictFlag = 4;
      } else if (sb1.totalRunScored === sb2.totalRunScored && (sb2.ballsPlayed >= maxBalls || sb2.wicketFall >= maxWkts)) {
        if (!(match.superOver && match.superOver.winner)) {
          match.verdict = 'Match tied';
          match.verdictFlag = 4;
        }
      }
    }
    return match;
  }

  function addAuditEntry(summary) {
    if (!state.match) return;
    let lu = {};
    try { lu = JSON.parse(localStorage.getItem('user') || '{}'); } catch (e) {}
    state.match.scoreEdits = Array.isArray(state.match.scoreEdits) ? state.match.scoreEdits : [];
    state.match.scoreEdits.unshift({
      at: new Date().toISOString(),
      by: lu.name || 'Organizer',
      summary: summary
    });
    if (state.match.scoreEdits.length > 100) state.match.scoreEdits = state.match.scoreEdits.slice(0, 100);
    state.dirty = true;
  }

  function renderHeader(title, subtitle, onBack) {
    return `<div class="esc-header">
      <div class="d-flex align-items-center gap-2 min-w-0">
        <button type="button" class="esc-hbtn" id="esc-back-btn" aria-label="Back">
          <i class="fas fa-arrow-left"></i>
        </button>
        <div class="min-w-0">
          <div class="esc-title text-truncate">${esc(title)}</div>
          ${subtitle ? `<div class="esc-sub text-truncate">${esc(subtitle)}</div>` : ''}
        </div>
      </div>
      <button type="button" class="esc-hbtn" data-bs-dismiss="modal" aria-label="Close">
        <i class="fas fa-times"></i>
      </button>
    </div>`;
  }

  function groupOversForTrack(match, track) {
    const history = Array.isArray(match.commentaryHistory) ? match.commentaryHistory : [];
    const groups = {};
    history.forEach((item, idx) => {
      if (!isBallEntry(item)) return;
      const bTrack = (item.track === 0 || item.track === 1) ? item.track : getTrackForInnings(match, parseInt(item.innings, 10) || 0);
      if (bTrack !== track) return;
      const ovParts = String(item.over || '0.1').split('.');
      const ovBase = parseInt(ovParts[0], 10) || 0;
      const ballNum = parseInt(ovParts[1], 10) || 0;
      // Put completed ball ".6" inside that over (not next over)
      const overNo = (ballNum >= 1 && ballNum <= 6 && isLegalDelivery(item)) ? (ovBase + 1) : (ballNum === 6 && !isLegalDelivery(item) ? ovBase : (ovBase + 1));
      if (!groups[overNo]) groups[overNo] = { overNo, balls: [], bowlers: [], batters: [] };
      groups[overNo].balls.push({ idx, item });
      if (item.bowlerName && !groups[overNo].bowlers.includes(item.bowlerName)) groups[overNo].bowlers.push(item.bowlerName);
      if (item.batterName && !groups[overNo].batters.includes(item.batterName)) groups[overNo].batters.push(item.batterName);
    });
    return Object.values(groups).sort((a, b) => b.overNo - a.overNo);
  }

  function renderMainView() {
    const m = state.match;
    const htmlTabs = `<div class="esc-tabs">
      <button type="button" class="esc-tab ${state.tab === 'balls' ? 'active' : ''}" data-esc-tab="balls"><i class="fas fa-list-ol"></i><span>Balls</span></button>
      <button type="button" class="esc-tab ${state.tab === 'info' ? 'active' : ''}" data-esc-tab="info"><i class="fas fa-circle-info"></i><span>Match Info</span></button>
      <button type="button" class="esc-tab ${state.tab === 'edits' ? 'active' : ''}" data-esc-tab="edits"><i class="fas fa-clock-rotate-left"></i><span>Edits (${(m.scoreEdits || []).length})</span></button>
    </div>`;

    let bodyHtml = '';
    if (state.tab === 'balls') {
      if (!state.warnDismissed) {
        bodyHtml += `<div class="esc-warn-bar">
          <span><i class="fas fa-circle-info me-1"></i>Use only to fix genuine scoring mistakes. All edits log under <strong>Edits</strong>.</span>
          <button type="button" id="esc-dismiss-warn" style="border:none;background:#FDE68A;color:#78350F;border-radius:999px;padding:2px 10px;font-size:11px;font-weight:800;cursor:pointer;">Ok</button>
        </div>`;
      }
      bodyHtml += `<div class="esc-result-strip d-flex align-items-center justify-content-between gap-2">
        <span class="text-truncate">${esc(m.verdict || (m.status === 'running' ? 'Match in progress' : 'Match completed'))}</span>
        <button type="button" id="esc-open-totals-btn" class="btn btn-sm btn-outline-secondary rounded-pill fw-bold" style="font-size:10.5px;padding:3px 10px;white-space:nowrap;">Edit Totals</button>
      </div>`;

      const firstTrack = getTrackForInnings(m, 0);
      const innTracks = [firstTrack, 1 - firstTrack];
      let anyBalls = false;

      innTracks.forEach((track, innIdx) => {
        const teamName = (m.teams && m.teams[track]) || `Team ${track + 1}`;
        const sb = (m.teamScoreboard && m.teamScoreboard[track]) || {};
        const overs = groupOversForTrack(m, track);
        if (overs.length > 0) anyBalls = true;
        const isOpen = !!state.openInnings[innIdx];
        bodyHtml += `<button type="button" class="esc-inn-head" data-esc-inn="${innIdx}">
          <span class="esc-inn-team text-truncate">${esc(teamName)}</span>
          <span class="d-inline-flex align-items-center gap-2 flex-shrink-0">
            <span class="esc-inn-score">${sb.totalRunScored || 0}/${sb.wicketFall || 0}</span>
            <span class="esc-inn-ov">(${formatOverLabel(sb.ballsPlayed)} Ov)</span>
            <i class="fas ${isOpen ? 'fa-chevron-up' : 'fa-chevron-down'}"></i>
          </span>
        </button>`;
        if (isOpen) {
          if (overs.length === 0) {
            bodyHtml += `<div class="p-3 text-center text-muted small bg-white border-bottom">No ball-by-ball history found for this innings. Use <strong>Edit Totals</strong> above to edit score directly.</div>`;
          } else {
            overs.forEach(ov => {
              const bowlerName = ov.bowlers[0] || 'Bowler';
              const batterLinks = ov.batters.map(bn => `<button type="button" class="esc-link-btn" data-esc-swap-bat="${track}" data-esc-ov="${ov.overNo}" data-esc-name="${esc(bn)}">${esc(bn)}</button>`).join(', ');
              const ballChips = ov.balls.map(({ idx, item }) => {
                const bg = getBallBadge(item);
                return `<button type="button" class="esc-ball-chip ${bg.cls}" data-esc-ball="${idx}" title="Ov ${esc(item.over)} — ${esc(item.bowlerName)} to ${esc(item.batterName)}">${esc(bg.label)}</button>`;
              }).join('');
              bodyHtml += `<div class="esc-over-row">
                <div>
                  <div class="esc-ov-num">Ov ${ov.overNo}</div>
                  <button type="button" class="esc-link-btn" data-esc-swap-bowl="${track}" data-esc-ov="${ov.overNo}" data-esc-name="${esc(bowlerName)}">${esc(bowlerName)}</button>
                </div>
                <div class="min-w-0">
                  <div class="esc-batters-line">${batterLinks || '<span class="text-muted small">—</span>'}</div>
                  <div class="esc-balls-wrap">${ballChips}</div>
                </div>
              </div>`;
            });
          }
        }
      });

      if (!anyBalls) {
        bodyHtml += `<div class="p-3"><div class="alert alert-warning py-2 px-3 small fw-semibold mb-0" style="border-radius:12px;">Tap <strong>Edit Totals</strong> above to directly adjust runs, wickets, overs, and player stats.</div></div>`;
      }
    } else if (state.tab === 'info') {
      bodyHtml += `<div class="p-3 bg-white m-2 rounded-3 border">
        <div class="mb-2">
          <label class="form-label small fw-bold text-dark mb-1">Match Title</label>
          <input type="text" id="esc-info-title" class="form-control form-control-sm fw-semibold" value="${esc(m.title || '')}">
        </div>
        <div class="mb-2">
          <label class="form-label small fw-bold text-dark mb-1">Venue / Ground</label>
          <input type="text" id="esc-info-venue" class="form-control form-control-sm fw-semibold" value="${esc(m.venue || '')}">
        </div>
        <div class="row g-2 mb-2">
          <div class="col-6">
            <label class="form-label small fw-bold text-dark mb-1">Total Overs</label>
            <input type="number" min="1" max="100" id="esc-info-overs" class="form-control form-control-sm fw-semibold" value="${esc(m.noOfOvers || '')}">
          </div>
          <div class="col-6">
            <label class="form-label small fw-bold text-dark mb-1">Ball Type</label>
            <select id="esc-info-ball" class="form-select form-select-sm fw-semibold">
              ${['Tennis', 'Leather', 'Other'].map(bt => `<option value="${bt}" ${(m.ballType || 'Tennis') === bt ? 'selected' : ''}>${bt}</option>`).join('')}
            </select>
          </div>
        </div>
        <div class="mb-2">
          <label class="form-label small fw-bold text-dark mb-1">Start Date / Time</label>
          <input type="text" id="esc-info-time" class="form-control form-control-sm fw-semibold" value="${esc(m.startTime || '')}">
        </div>
        <div class="mb-2">
          <label class="form-label small fw-bold text-dark mb-1">Result / Verdict Text</label>
          <input type="text" id="esc-info-verdict" class="form-control form-control-sm fw-semibold" value="${esc(m.verdict || '')}">
        </div>
        <button type="button" id="esc-apply-info-btn" class="btn btn-dark btn-sm w-100 rounded-pill fw-bold mt-2 py-2">Apply Match Info Changes</button>
      </div>`;
    } else {
      const edits = Array.isArray(m.scoreEdits) ? m.scoreEdits : [];
      if (edits.length === 0) {
        bodyHtml += `<div class="p-4 text-center text-muted small">No score edits recorded yet for this match.</div>`;
      } else {
        bodyHtml += `<div class="p-2 d-flex flex-column gap-2">${edits.map(ed => `<div class="bg-white border rounded-3 p-2 px-3">
          <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
            <span class="fw-bold text-dark" style="font-size:12px;">${esc(ed.by || 'Organizer')}</span>
            <span class="text-muted" style="font-size:10.5px;">${esc(new Date(ed.at).toLocaleString())}</span>
          </div>
          <div class="text-secondary" style="font-size:12px;font-weight:600;">${esc(ed.summary || 'Score updated')}</div>
        </div>`).join('')}</div>`;
      }
    }

    const footerHtml = `<div class="esc-footer">
      <button type="button" class="esc-cta" id="esc-save-all-btn" ${state.saving ? 'disabled' : ''}>
        <i class="fas fa-floppy-disk"></i><span>${state.saving ? 'Saving...' : (state.dirty ? 'Save Changes to Server' : 'Save & Close')}</span>
      </button>
    </div>`;

    return `${renderHeader('Edit scorecard', `${m.teams?.[0] || ''} vs ${m.teams?.[1] || ''}`, null)}${htmlTabs}<div class="esc-body">${bodyHtml}</div>${footerHtml}`;
  }

  function renderEditBallView() {
    const m = state.match;
    const d = state.ballDraft;
    if (!d) return renderMainView();
    const batTrack = d.track;
    const bowlTrack = 1 - batTrack;
    const batPlayers = m.teamLineUp?.[batTrack] || [];
    const bowlPlayers = m.teamLineUp?.[bowlTrack] || [];
    const wTypes = ['Caught', 'Bowled', 'Run Out', 'Stumped', 'LBW', 'Hit Wicket'];

    const batCreaseNames = [];
    const targetOvNo = (() => {
      const ovParts = String(d.over || '0.1').split('.');
      const ovBase = parseInt(ovParts[0], 10) || 0;
      const bNum = parseInt(ovParts[1], 10) || 0;
      const curItem = m.commentaryHistory[state.editingBallIdx];
      return (bNum >= 1 && bNum <= 6 && (!curItem || isLegalDelivery(curItem))) ? (ovBase + 1) : (bNum === 6 && curItem && !isLegalDelivery(curItem) ? ovBase : (ovBase + 1));
    })();
    (m.commentaryHistory || []).forEach(it => {
      if (!isBallEntry(it)) return;
      const t = (it.track === 0 || it.track === 1) ? it.track : getTrackForInnings(m, parseInt(it.innings, 10) || 0);
      if (t !== batTrack) return;
      const p = String(it.over || '0.1').split('.');
      const oNo = ((parseInt(p[1], 10) || 0) === 6 && !isLegalDelivery(it)) ? (parseInt(p[0], 10) || 0) : ((parseInt(p[0], 10) || 0) + 1);
      if (oNo === targetOvNo && it.batterName && !batCreaseNames.includes(it.batterName)) {
        batCreaseNames.push(it.batterName);
      }
    });
    if (d.batterName && !batCreaseNames.includes(d.batterName)) batCreaseNames.unshift(d.batterName);
    if (batCreaseNames.length < 2) {
      // Fallback: also include active batters if this over only recorded 1 striker
      [m.onStrikeBatsman, m.nonStrikeBatsman].forEach(nm => {
        if (nm && !batCreaseNames.includes(nm) && batPlayers.some(bp => bp && bp.name === nm)) batCreaseNames.push(nm);
      });
    }
    const ebBatList = batPlayers.filter(p => p && batCreaseNames.includes(p.name));

    const batGrid = (ebBatList.length ? ebBatList : batPlayers).map(p => `<button type="button" class="esc-pcard ${d.batterName === p.name ? 'active' : ''}" data-esc-eb-bat="${esc(p.name)}">
      <div class="esc-pcard-img-wrap"><img class="esc-pcard-img" src="${esc(getPlayerAvatar(m, p.name))}" alt="" onerror="this.onerror=null;this.src='${DEFAULT_AVATAR}'"></div>
      <div class="esc-pcard-name">${esc(p.name)}</div>
    </button>`).join('');

    const bowlGrid = bowlPlayers.map(p => `<button type="button" class="esc-pcard ${d.bowlerName === p.name ? 'active' : ''}" data-esc-eb-bowl="${esc(p.name)}">
      <div class="esc-pcard-img-wrap"><img class="esc-pcard-img" src="${esc(getPlayerAvatar(m, p.name))}" alt="" onerror="this.onerror=null;this.src='${DEFAULT_AVATAR}'"></div>
      <div class="esc-pcard-name">${esc(p.name)}</div>
    </button>`).join('');

    const bodyHtml = `<div class="esc-result-strip d-flex justify-content-between align-items-center" style="font-size:12px;">
      <span><strong>${esc(d.over)}</strong> &nbsp; ${esc(d.bowlerName)} to ${esc(d.batterName)}</span>
      <span class="badge bg-dark">${d.kind === 'wicket' ? 'WICKET' : `${d.runs} Runs`}</span>
    </div>
    <div class="p-3">
      <div class="esc-sec-title mt-0">Runs</div>
      <div class="d-flex align-items-center gap-2 mb-2">
        <input type="number" min="0" max="12" id="esc-eb-runs" class="form-control fw-bold" style="max-width:110px;font-size:16px;" value="${d.runs}">
        <div class="d-flex gap-1 flex-wrap">
          ${[0, 1, 2, 3, 4, 6].map(r => `<button type="button" class="esc-pill ${d.runs === r ? 'active' : ''}" style="padding:5px 11px;" data-esc-eb-qrun="${r}">${r}</button>`).join('')}
        </div>
      </div>

      <div class="esc-sec-title">Change delivery type</div>
      <div class="esc-pill-row mb-2">
        ${[['runs', 'Legal'], ['wide', 'WD'], ['noball', 'NB'], ['bye', 'Bye'], ['legbye', 'LB'], ['wicket', 'Wicket']].map(([k, lbl]) => {
          const cls = d.kind === k ? (k === 'wicket' ? 'w-active' : 'active') : '';
          return `<button type="button" class="esc-pill ${cls}" data-esc-eb-kind="${k}">${lbl}</button>`;
        }).join('')}
      </div>

      ${d.kind === 'wicket' ? `<div class="bg-white border rounded-3 p-2 mb-2">
        <div class="esc-sec-title mt-0">Dismissal type</div>
        <div class="esc-pill-row mb-2">
          ${wTypes.map(wt => `<button type="button" class="esc-pill ${d.wType === wt ? 'w-active' : ''}" data-esc-eb-wtype="${wt}">${wt}</button>`).join('')}
        </div>
        <input type="text" id="esc-eb-wdesc" class="form-control form-control-sm fw-semibold" placeholder="Wicket note (optional)" value="${esc(d.wDesc || '')}">
      </div>` : ''}

      <div class="esc-sec-title">Who scored these runs? <span class="text-muted fw-semibold" style="text-transform:none;font-size:10px;">(crease batters only)</span></div>
      <div class="esc-avatar-grid mb-1">${batGrid}</div>
      <div class="text-muted mb-3" style="font-size:10.5px;">To replace a player's name across the entire innings, tap their name on the main <strong>Balls</strong> list (<strong>Swap batter</strong>).</div>

      <div class="esc-sec-title">Change bowler</div>
      <div class="esc-avatar-grid">${bowlGrid}</div>
    </div>`;

    return `${renderHeader('Edit ball', `Over ${d.over}`, null)}<div class="esc-body">${bodyHtml}</div><div class="esc-footer">
      <button type="button" class="esc-cta secondary" id="esc-eb-delete-btn" style="color:#B91C1C;border-color:#FECACA;background:#FEF2F2;" title="Delete this ball"><i class="fas fa-trash"></i></button>
      <button type="button" class="esc-cta" id="esc-eb-done-btn"><i class="fas fa-check"></i><span>Done</span></button>
    </div>`;
  }

  function getUsedBattersInTrack(match, track, excludeName) {
    const used = new Set();
    (match.commentaryHistory || []).forEach(it => {
      if (!isBallEntry(it)) return;
      const t = (it.track === 0 || it.track === 1) ? it.track : getTrackForInnings(match, parseInt(it.innings, 10) || 0);
      if (t === track && it.batterName && it.batterName !== excludeName) used.add(it.batterName);
    });
    const isBattingNow = (match.batting === match.teams?.[track]);
    if (isBattingNow) {
      if (match.onStrikeBatsman && match.onStrikeBatsman !== excludeName) used.add(match.onStrikeBatsman);
      if (match.nonStrikeBatsman && match.nonStrikeBatsman !== excludeName) used.add(match.nonStrikeBatsman);
    }
    return used;
  }

  function renderSwapView() {
    const m = state.match;
    const ctx = state.swapCtx;
    const teamIdx = ctx.role === 'batter' ? ctx.track : (1 - ctx.track);
    const players = m.teamLineUp?.[teamIdx] || [];
    const title = ctx.role === 'batter' ? 'Swap batter' : 'Swap bowler';
    const usedBatters = ctx.role === 'batter' ? getUsedBattersInTrack(m, ctx.track, ctx.oldName) : new Set();

    const gridHtml = players.map(p => {
      const isTaken = ctx.role === 'batter' && usedBatters.has(p.name);
      return `<button type="button" class="esc-pcard ${ctx.selectedName === p.name ? 'active' : ''}" data-esc-sw-pick="${esc(p.name)}" ${isTaken ? 'data-esc-sw-blocked="1" style="opacity:0.48;"' : ''}>
        <div class="esc-pcard-img-wrap"><img class="esc-pcard-img" src="${esc(getPlayerAvatar(m, p.name))}" alt="" onerror="this.onerror=null;this.src='${DEFAULT_AVATAR}'"></div>
        <div class="esc-pcard-name">${esc(p.name)}${isTaken ? ' (Played)' : ''}</div>
      </button>`;
    }).join('');

    const scopeBar = ctx.role === 'batter'
      ? `<div class="alert alert-info py-2 px-3 small fw-semibold mb-3" style="border-radius:12px;font-size:11.5px;">
          <i class="fas fa-shield-halved me-1"></i><strong>CricHeroes Rule:</strong> Batter identity swaps across the <strong>Whole Innings</strong> (all overs, runs, balls, 4s, 6s &amp; wicket continuity stay accurate).
        </div>`
      : `<div class="d-flex gap-2 mb-3">
          <button type="button" class="esc-pill ${ctx.scope === 'over' ? 'active' : ''}" data-esc-sw-scope="over">This Over (Ov ${ctx.overNo})</button>
          <button type="button" class="esc-pill ${ctx.scope === 'innings' ? 'active' : ''}" data-esc-sw-scope="innings">Whole Innings</button>
        </div>`;

    const bodyHtml = `<div class="esc-result-strip fw-semibold" style="font-size:12.5px;">
      Select a new ${ctx.role} in place of <strong>${esc(ctx.oldName)}</strong>.
    </div>
    <div class="p-3">
      ${scopeBar}
      <div class="esc-sec-title mt-0">Playing squad</div>
      <div class="esc-avatar-grid">${gridHtml}</div>
    </div>`;

    return `${renderHeader(title, ctx.role === 'batter' ? 'Whole Innings Swap' : `Over ${ctx.overNo}`, null)}<div class="esc-body">${bodyHtml}</div><div class="esc-footer">
      <button type="button" class="esc-cta" id="esc-sw-done-btn"><i class="fas fa-check"></i><span>Done</span></button>
    </div>`;
  }

  function renderTotalsView() {
    const m = state.match;
    const firstTrack = getTrackForInnings(m, 0);
    const bodyHtml = [firstTrack, 1 - firstTrack].map(track => {
      const sb = m.teamScoreboard?.[track] || {};
      const tName = m.teams?.[track] || `Team ${track + 1}`;
      const pRows = (m.teamLineUp?.[track] || []).map((p, pi) => `<div class="bg-white border rounded-3 p-2 mb-2">
        <div class="fw-bold text-dark mb-1" style="font-size:12px;">${esc(p.name)}</div>
        <div class="row g-1">
          <div class="col-3"><label class="small text-muted" style="font-size:10px;">R</label><input type="number" class="form-control form-control-sm" data-esc-tp="${track}:${pi}:runScored" value="${p.runScored || 0}"></div>
          <div class="col-3"><label class="small text-muted" style="font-size:10px;">B</label><input type="number" class="form-control form-control-sm" data-esc-tp="${track}:${pi}:ballFaced" value="${p.ballFaced || 0}"></div>
          <div class="col-3"><label class="small text-muted" style="font-size:10px;">4s</label><input type="number" class="form-control form-control-sm" data-esc-tp="${track}:${pi}:fourHitted" value="${p.fourHitted || 0}"></div>
          <div class="col-3"><label class="small text-muted" style="font-size:10px;">6s</label><input type="number" class="form-control form-control-sm" data-esc-tp="${track}:${pi}:sixHitted" value="${p.sixHitted || 0}"></div>
        </div>
        <div class="row g-1 mt-1">
          <div class="col-4"><label class="small text-muted" style="font-size:10px;">Bowl R</label><input type="number" class="form-control form-control-sm" data-esc-tp="${track}:${pi}:runGiven" value="${p.runGiven || 0}"></div>
          <div class="col-4"><label class="small text-muted" style="font-size:10px;">Bowl B</label><input type="number" class="form-control form-control-sm" data-esc-tp="${track}:${pi}:ballBowled" value="${p.ballBowled || 0}"></div>
          <div class="col-4"><label class="small text-muted" style="font-size:10px;">Wkts</label><input type="number" class="form-control form-control-sm" data-esc-tp="${track}:${pi}:wicketTaken" value="${p.wicketTaken || 0}"></div>
        </div>
      </div>`).join('');
      return `<div class="p-3 border-bottom">
        <div class="fw-bold text-dark mb-2" style="font-size:14px;">${esc(tName)} — Totals</div>
        <div class="row g-2 mb-3">
          <div class="col-4"><label class="small fw-bold text-muted">Runs</label><input type="number" class="form-control form-control-sm fw-bold" data-esc-ts="${track}:totalRunScored" value="${sb.totalRunScored || 0}"></div>
          <div class="col-4"><label class="small fw-bold text-muted">Wickets</label><input type="number" class="form-control form-control-sm fw-bold" data-esc-ts="${track}:wicketFall" value="${sb.wicketFall || 0}"></div>
          <div class="col-4"><label class="small fw-bold text-muted">Balls</label><input type="number" class="form-control form-control-sm fw-bold" data-esc-ts="${track}:ballsPlayed" value="${sb.ballsPlayed || 0}"></div>
        </div>
        <div class="esc-sec-title mt-0">Players</div>
        ${pRows}
      </div>`;
    }).join('');
    return `${renderHeader('Edit totals', 'Direct innings & player stats', null)}<div class="esc-body">${bodyHtml}</div><div class="esc-footer">
      <button type="button" class="esc-cta" id="esc-totals-done-btn"><i class="fas fa-check"></i><span>Apply Totals</span></button>
    </div>`;
  }

  function render() {
    const root = document.getElementById('cric-esc-root');
    if (!root || !state.match) return;
    if (state.subView === 'edit_ball') root.innerHTML = renderEditBallView();
    else if (state.subView === 'swap_batter' || state.subView === 'swap_bowler') root.innerHTML = renderSwapView();
    else if (state.subView === 'totals') root.innerHTML = renderTotalsView();
    else root.innerHTML = renderMainView();
    bindEvents(root);
  }

  function saveToServer() {
    if (!state.match || state.saving) return;
    if (!state.dirty) {
      const mEl = document.getElementById(ESC_MODAL_ID);
      if (mEl && window.bootstrap) bootstrap.Modal.getInstance(mEl)?.hide();
      return;
    }
    state.saving = true;
    render();
    let lu = {};
    try { lu = JSON.parse(localStorage.getItem('user') || '{}'); } catch (e) {}
    fetch('app/api.php?action=edit_scorecard', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({
        match_id: state.matchId || state.match.dbMatchId || 0,
        match_data: state.match,
        user_id: lu.id || 0
      })
    })
      .then(r => r.json())
      .then(res => {
        state.saving = false;
        if (res && res.status === 'success') {
          state.dirty = false;
          localStorage.setItem('match', JSON.stringify(state.match));
          const mEl = document.getElementById(ESC_MODAL_ID);
          if (mEl && window.bootstrap) bootstrap.Modal.getInstance(mEl)?.hide();
          // Refresh whichever view is active
          if (document.getElementById('sc-live-hero-card') && typeof window.viewSavedScorecard === 'function' && (state.matchId || state.match.dbMatchId)) {
            window.viewSavedScorecard(state.matchId || state.match.dbMatchId);
          } else if (document.querySelector('.ld') && typeof window.loadScore === 'function') {
            window.loadScore();
          }
          if (typeof window.showToast === 'function') window.showToast('Scorecard updated successfully!');
        } else {
          alert((res && res.message) || 'Failed to save scorecard edits.');
          render();
        }
      })
      .catch(() => {
        state.saving = false;
        alert('Network error while saving scorecard.');
        render();
      });
  }

  function bindEvents(root) {
    const backBtn = root.querySelector('#esc-back-btn');
    if (backBtn) {
      backBtn.onclick = () => {
        if (state.subView !== 'main') { state.subView = 'main'; state.ballDraft = null; state.swapCtx = null; render(); }
        else { bootstrap.Modal.getInstance(document.getElementById(ESC_MODAL_ID))?.hide(); }
      };
    }
    const warnBtn = root.querySelector('#esc-dismiss-warn');
    if (warnBtn) warnBtn.onclick = () => { state.warnDismissed = true; render(); };

    const totalsBtn = root.querySelector('#esc-open-totals-btn');
    if (totalsBtn) totalsBtn.onclick = () => { state.subView = 'totals'; render(); };

    root.querySelectorAll('[data-esc-tab]').forEach(btn => {
      btn.onclick = () => { state.tab = btn.getAttribute('data-esc-tab'); render(); };
    });
    root.querySelectorAll('[data-esc-inn]').forEach(btn => {
      btn.onclick = () => {
        const idx = parseInt(btn.getAttribute('data-esc-inn'), 10);
        state.openInnings[idx] = !state.openInnings[idx];
        render();
      };
    });
    root.querySelectorAll('[data-esc-ball]').forEach(btn => {
      btn.onclick = () => {
        const idx = parseInt(btn.getAttribute('data-esc-ball'), 10);
        const b = state.match.commentaryHistory[idx];
        if (!b) return;
        const track = (b.track === 0 || b.track === 1) ? b.track : getTrackForInnings(state.match, parseInt(b.innings, 10) || 0);
        state.editingBallIdx = idx;
        state.ballDraft = {
          over: b.over,
          track: track,
          runs: parseInt(b.totalRuns, 10) || 0,
          kind: detectBallKind(b),
          batterName: b.batterName || '',
          bowlerName: b.bowlerName || '',
          wType: String(b.event || '').match(/stump/i) ? 'Stumped' : String(b.event || '').match(/bowl/i) ? 'Bowled' : String(b.event || '').match(/run\s*out/i) ? 'Run Out' : String(b.event || '').match(/lbw/i) ? 'LBW' : String(b.event || '').match(/hit/i) ? 'Hit Wicket' : 'Caught',
          wDesc: b.wicketDetails || ''
        };
        state.subView = 'edit_ball';
        render();
      };
    });
    root.querySelectorAll('[data-esc-swap-bat]').forEach(btn => {
      btn.onclick = () => {
        state.swapCtx = {
          role: 'batter',
          track: parseInt(btn.getAttribute('data-esc-swap-bat'), 10),
          overNo: parseInt(btn.getAttribute('data-esc-ov'), 10),
          oldName: btn.getAttribute('data-esc-name'),
          selectedName: btn.getAttribute('data-esc-name'),
          scope: 'innings'
        };
        state.subView = 'swap_batter';
        render();
      };
    });
    root.querySelectorAll('[data-esc-swap-bowl]').forEach(btn => {
      btn.onclick = () => {
        state.swapCtx = {
          role: 'bowler',
          track: parseInt(btn.getAttribute('data-esc-swap-bowl'), 10),
          overNo: parseInt(btn.getAttribute('data-esc-ov'), 10),
          oldName: btn.getAttribute('data-esc-name'),
          selectedName: btn.getAttribute('data-esc-name'),
          scope: 'over'
        };
        state.subView = 'swap_bowler';
        render();
      };
    });

    const saveAllBtn = root.querySelector('#esc-save-all-btn');
    if (saveAllBtn) saveAllBtn.onclick = saveToServer;

    const infoBtn = root.querySelector('#esc-apply-info-btn');
    if (infoBtn) {
      infoBtn.onclick = () => {
        state.match.title = root.querySelector('#esc-info-title').value.trim();
        state.match.venue = root.querySelector('#esc-info-venue').value.trim();
        const ov = parseInt(root.querySelector('#esc-info-overs').value, 10);
        if (ov > 0) state.match.noOfOvers = ov;
        state.match.ballType = root.querySelector('#esc-info-ball').value;
        state.match.startTime = root.querySelector('#esc-info-time').value.trim();
        state.match.verdict = root.querySelector('#esc-info-verdict').value.trim();
        addAuditEntry('Updated Match Info (title/venue/overs/ball/verdict)');
        state.tab = 'balls';
        render();
      };
    }

    // Edit Ball events
    const runsInp = root.querySelector('#esc-eb-runs');
    if (runsInp) runsInp.oninput = () => { state.ballDraft.runs = Math.max(0, parseInt(runsInp.value, 10) || 0); };
    root.querySelectorAll('[data-esc-eb-qrun]').forEach(b => {
      b.onclick = () => { state.ballDraft.runs = parseInt(b.getAttribute('data-esc-eb-qrun'), 10); render(); };
    });
    root.querySelectorAll('[data-esc-eb-kind]').forEach(b => {
      b.onclick = () => {
        const k = b.getAttribute('data-esc-eb-kind');
        state.ballDraft.kind = k;
        if ((k === 'wide' || k === 'noball') && state.ballDraft.runs < 1) state.ballDraft.runs = 1;
        render();
      };
    });
    root.querySelectorAll('[data-esc-eb-wtype]').forEach(b => {
      b.onclick = () => { state.ballDraft.wType = b.getAttribute('data-esc-eb-wtype'); render(); };
    });
    root.querySelectorAll('[data-esc-eb-bat]').forEach(b => {
      b.onclick = () => { state.ballDraft.batterName = b.getAttribute('data-esc-eb-bat'); render(); };
    });
    root.querySelectorAll('[data-esc-eb-bowl]').forEach(b => {
      b.onclick = () => { state.ballDraft.bowlerName = b.getAttribute('data-esc-eb-bowl'); render(); };
    });
    const ebDone = root.querySelector('#esc-eb-done-btn');
    if (ebDone) {
      ebDone.onclick = () => {
        const item = state.match.commentaryHistory[state.editingBallIdx];
        if (!item) return;
        const d = state.ballDraft;
        const wdEl = root.querySelector('#esc-eb-wdesc');
        const oldDesc = `${item.over} ${item.bowlerName} to ${item.batterName} (${item.totalRuns}r ${item.type})`;
        item.totalRuns = d.runs;
        item.batterName = d.batterName;
        item.bowlerName = d.bowlerName;
        item.isWicket = (d.kind === 'wicket');
        item.type = d.kind === 'wicket' ? 'wicket' : (d.kind === 'runs' ? (d.runs === 4 ? 'four' : d.runs === 6 ? 'six' : 'runs') : d.kind);
        item.event = d.kind === 'wicket' ? d.wType : (d.kind === 'wide' ? 'Wide' : d.kind === 'noball' ? 'No Ball' : d.kind === 'bye' ? `${d.runs} Bye` : d.kind === 'legbye' ? `${d.runs} Leg Bye` : (d.runs === 0 ? 'Dot Ball' : d.runs === 4 ? 'Four' : d.runs === 6 ? 'Six' : `${d.runs} Run${d.runs > 1 ? 's' : ''}`));
        item.wicketDetails = d.kind === 'wicket' ? ((wdEl && wdEl.value.trim()) || d.wType) : '';
        item.desc = d.kind === 'wicket' ? `${d.batterName} — ${item.wicketDetails}` : `${d.bowlerName} to ${d.batterName}, ${item.event}`;
        recalculateMatchFromHistory(state.match);
        addAuditEntry(`Edited ball ${oldDesc} → ${d.bowlerName} to ${d.batterName} (${d.runs}r ${item.event})`);
        state.subView = 'main';
        state.ballDraft = null;
        render();
      };
    }
    const ebDel = root.querySelector('#esc-eb-delete-btn');
    if (ebDel) {
      ebDel.onclick = () => {
        if (!confirm('Delete this ball delivery and recalculate scorecard?')) return;
        const item = state.match.commentaryHistory[state.editingBallIdx];
        const label = item ? `${item.over} (${item.bowlerName} to ${item.batterName})` : 'ball';
        state.match.commentaryHistory.splice(state.editingBallIdx, 1);
        recalculateMatchFromHistory(state.match);
        addAuditEntry(`Deleted ball ${label}`);
        state.subView = 'main';
        state.ballDraft = null;
        render();
      };
    }

    // Swap Batter / Bowler events
    root.querySelectorAll('[data-esc-sw-pick]').forEach(b => {
      b.onclick = () => {
        if (b.getAttribute('data-esc-sw-blocked') === '1') {
          alert('This player has already batted in this innings. Choose another player to avoid duplicate batting entries.');
          return;
        }
        state.swapCtx.selectedName = b.getAttribute('data-esc-sw-pick');
        render();
      };
    });
    root.querySelectorAll('[data-esc-sw-scope]').forEach(b => {
      b.onclick = () => { state.swapCtx.scope = b.getAttribute('data-esc-sw-scope'); render(); };
    });
    const swDone = root.querySelector('#esc-sw-done-btn');
    if (swDone) {
      swDone.onclick = () => {
        const ctx = state.swapCtx;
        if (ctx.selectedName && ctx.selectedName !== ctx.oldName) {
          if (ctx.role === 'batter') {
            const used = getUsedBattersInTrack(state.match, ctx.track, ctx.oldName);
            if (used.has(ctx.selectedName)) {
              alert(`${ctx.selectedName} has already batted in this innings. Cannot create a duplicate batter.`);
              return;
            }
          }
          const effectiveScope = ctx.role === 'batter' ? 'innings' : ctx.scope;
          let changed = 0;
          state.match.commentaryHistory.forEach(item => {
            if (!item || typeof item !== 'object') return;
            const bTrack = (item.track === 0 || item.track === 1) ? item.track : getTrackForInnings(state.match, parseInt(item.innings, 10) || 0);
            if (bTrack !== ctx.track) return;
            if (item.type === 'new_batter' && ctx.role === 'batter' && item.batterName === ctx.oldName) {
              item.batterName = ctx.selectedName;
              item.desc = String(item.desc || '').replaceAll(ctx.oldName, ctx.selectedName);
              return;
            }
            if (!isBallEntry(item)) return;
            const ovBase = parseInt(String(item.over || '0.1').split('.')[0], 10) || 0;
            const bNum = parseInt(String(item.over || '0.1').split('.')[1], 10) || 0;
            const overNo = (bNum >= 1 && bNum <= 6 && isLegalDelivery(item)) ? (ovBase + 1) : (bNum === 6 && !isLegalDelivery(item) ? ovBase : (ovBase + 1));
            if (effectiveScope === 'over' && overNo !== ctx.overNo) return;
            if (ctx.role === 'batter' && item.batterName === ctx.oldName) {
              item.batterName = ctx.selectedName;
              item.desc = String(item.desc || '').replaceAll(ctx.oldName, ctx.selectedName);
              if (item.wicketDetails) item.wicketDetails = String(item.wicketDetails).replaceAll(ctx.oldName, ctx.selectedName);
              changed++;
            }
            if (ctx.role === 'bowler' && item.bowlerName === ctx.oldName) {
              item.bowlerName = ctx.selectedName;
              item.desc = String(item.desc || '').replaceAll(ctx.oldName, ctx.selectedName);
              changed++;
            }
          });
          // Sync active crease pointers so recalculateMatchFromHistory never resurrects oldName
          if (ctx.role === 'batter') {
            if (state.match.onStrikeBatsman === ctx.oldName) state.match.onStrikeBatsman = ctx.selectedName;
            if (state.match.nonStrikeBatsman === ctx.oldName) state.match.nonStrikeBatsman = ctx.selectedName;
            if (state.match.lastBatsman === ctx.oldName) state.match.lastBatsman = ctx.selectedName;
            if (state.match.upcomingBatsman === ctx.oldName) state.match.upcomingBatsman = ctx.selectedName;
          } else if (ctx.role === 'bowler' && (effectiveScope === 'innings' || state.match.onStrikeBowler === ctx.oldName)) {
            if (state.match.onStrikeBowler === ctx.oldName) state.match.onStrikeBowler = ctx.selectedName;
            if (state.match.lastBowler === ctx.oldName) state.match.lastBowler = ctx.selectedName;
          }
          if (changed > 0) {
            recalculateMatchFromHistory(state.match);
            addAuditEntry(`Swapped ${ctx.role} ${ctx.oldName} → ${ctx.selectedName} (${effectiveScope === 'over' ? `Ov ${ctx.overNo}` : 'Whole Innings'}, ${changed} balls)`);
          }
        }
        state.subView = 'main';
        state.swapCtx = null;
        render();
      };
    }

    // Edit Totals Apply
    const totDone = root.querySelector('#esc-totals-done-btn');
    if (totDone) {
      totDone.onclick = () => {
        root.querySelectorAll('[data-esc-ts]').forEach(inp => {
          const [t, key] = inp.getAttribute('data-esc-ts').split(':');
          state.match.teamScoreboard[Number(t)][key] = Math.max(0, parseInt(inp.value, 10) || 0);
        });
        root.querySelectorAll('[data-esc-tp]').forEach(inp => {
          const [t, pi, key] = inp.getAttribute('data-esc-tp').split(':');
          const p = state.match.teamLineUp[Number(t)][Number(pi)];
          if (p) {
            p[key] = Math.max(0, parseInt(inp.value, 10) || 0);
            if (key === 'ballFaced' && p[key] > 0) p.hasBatted = true;
            if (key === 'ballBowled' && p[key] > 0) p.hasBowled = true;
          }
        });
        addAuditEntry('Edited team/player totals directly');
        state.subView = 'main';
        render();
      };
    }
  }

  window.canEditScorecardMatch = function (m, lu) {
    if (!m || !lu || !lu.id) return false;
    const role = String(lu.role || '').trim().toLowerCase();
    if (role === 'admin' || role === 'super_admin') return true;
    const uid = parseInt(lu.id, 10);
    if (!uid) return false;
    if (m.can_score_fixture === true) return true;
    const createdBy = parseInt(m.created_by || 0, 10);
    const primaryId = parseInt(m.primary_scorer_id || 0, 10);
    const tournOwner = parseInt(m.tournament_created_by || 0, 10);
    const assistants = String(m.assistant_scorer_ids || '')
      .replace(/[\[\]"]/g, '')
      .split(',')
      .map(x => parseInt(x.trim(), 10))
      .filter(n => !isNaN(n) && n > 0);
    // Strict fail-closed check: if ownership fields are missing, hide/deny Edit Scorecard
    if (!createdBy && !primaryId && !tournOwner && assistants.length === 0) return false;
    return uid === createdBy || uid === primaryId || uid === tournOwner || assistants.includes(uid);
  };

  window.openEditScorecard = function (matchId) {
    let m = null, lu = null;
    try { m = JSON.parse(localStorage.getItem('match') || 'null'); } catch (e) {}
    try { lu = JSON.parse(localStorage.getItem('user') || 'null'); } catch (e) {}
    const id = parseInt(matchId || (m && m.dbMatchId) || 0, 10);

    const launch = (obj) => {
      if (!window.canEditScorecardMatch(obj, lu)) {
        alert('Only the organizer, assigned scorer, or admin can edit this scorecard.');
        return;
      }
      state.match = clone(obj);
      state.matchId = id || parseInt(obj.dbMatchId || 0, 10);
      state.tab = 'balls';
      state.subView = 'main';
      state.openInnings = { 0: true, 1: true };
      state.dirty = false;
      state.saving = false;
      const modalEl = ensureModal();
      render();
      if (window.bootstrap && bootstrap.Modal) {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
      }
    };

    if (id > 0) {
      const isLiveConsole = !!document.querySelector('.ld');
      fetch(`app/api.php?action=load&id=${id}&_t=${Date.now()}`, { credentials: 'same-origin' })
        .then(r => r.json())
        .then(res => {
          if (res && res.status === 'success' && res.data) {
            const dbObj = res.data;
            // On live scoring console, keep local match if it has fresher balls than DB while preserving DB ownership
            if (isLiveConsole && m && String(m.dbMatchId) === String(id)) {
              const localLen = Array.isArray(m.commentaryHistory) ? m.commentaryHistory.length : 0;
              const dbLen = Array.isArray(dbObj.commentaryHistory) ? dbObj.commentaryHistory.length : 0;
              if (localLen > dbLen) {
                const merged = Object.assign({}, m, {
                  dbMatchId: dbObj.dbMatchId,
                  created_by: dbObj.created_by,
                  primary_scorer_id: dbObj.primary_scorer_id,
                  assistant_scorer_ids: dbObj.assistant_scorer_ids,
                  tournament_created_by: dbObj.tournament_created_by,
                  can_score_fixture: dbObj.can_score_fixture
                });
                launch(merged);
                return;
              }
            }
            launch(dbObj);
          } else if (m) launch(m);
          else alert('Could not load match scorecard.');
        })
        .catch(() => { if (m) launch(m); });
    } else if (m) {
      launch(m);
    } else {
      alert('No match loaded.');
    }
  };

  window.syncScorecardEditMenuPermission = function () {
    const item = document.getElementById('sc-menu-edit-scorecard');
    if (!item) return;
    let m = null, lu = null;
    try { m = JSON.parse(localStorage.getItem('match') || 'null'); } catch (e) {}
    try { lu = JSON.parse(localStorage.getItem('user') || 'null'); } catch (e) {}
    const ok = window.canEditScorecardMatch(m, lu);
    item.classList.toggle('d-none', !ok);
  };
})();
