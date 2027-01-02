<?php
if (session_status() === PHP_SESSION_NONE) {
    $sessDir = __DIR__ . '/sessions';
    if (!is_dir($sessDir)) {
        @mkdir($sessDir, 0700, true);
    }
    if (is_dir($sessDir) && is_writable($sessDir)) {
        session_save_path($sessDir);
    }
    ini_set('session.gc_maxlifetime', 2592000);
    session_set_cookie_params([
        'lifetime' => 2592000,
        'path' => '/',
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax'
    ]);
    session_start();
}
header("Content-Type: application/json");
require_once "db.php"; // Connect to DB and auto-initialize tables
require_once "notify-helper.php";

define('APP_ENV', 'development');
// Older admin sessions must complete the new second-factor check.
if (in_array(strtolower((string)($_SESSION['role'] ?? '')), ['admin', 'super_admin'], true)
    && empty($_SESSION['admin_mfa'])) {
    unset($_SESSION['user_id'], $_SESSION['role']);
}

function getAuthenticatedSessionUser($pdo) {
    $sid = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
    if ($sid <= 0) return null;
    $stmt = $pdo->prepare("SELECT id, name, role, status FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$sid]);
    $u = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($u && in_array(strtolower((string)($u['role'] ?? '')), ['admin', 'super_admin'], true)
        && empty($_SESSION['admin_mfa'])) return null;
    return $u ?: null;
}

function requireAuthenticatedUser($pdo, $message = 'Forbidden: Authentication required.') {
    $authUser = getAuthenticatedSessionUser($pdo);
    if (!$authUser) {
        http_response_code(403);
        echo json_encode(["status" => "error", "message" => $message]);
        exit();
    }
    return $authUser;
}

function normalizePlayerLocation($value): ?string {
    if ($value === null || $value === '') return null;
    if (!is_string($value)) throw new InvalidArgumentException('Enter a valid country, state or city.');
    $location = preg_replace('/\s+/u', ' ', trim($value));
    if ($location === null || mb_strlen($location, 'UTF-8') > 100 || preg_match('/[<>\p{Cc}]/u', $location)) {
        throw new InvalidArgumentException('Enter a valid location of up to 100 characters.');
    }
    return trim($location) !== '' ? trim($location) : null;
}

function scoringTeamPermissionSql($userId) {
    $userId = (int)$userId;
    return "(t.owner_id = $userId OR EXISTS (
        SELECT 1 FROM team_players tp WHERE tp.team_id = t.id AND tp.player_id = $userId
        AND tp.status = 'approved' AND tp.role IN ('owner', 'admin')
    ))";
}

function hasTournamentScorerRole($pdo, $tournamentId, $user) {
    if (in_array(strtolower($user['role'] ?? ''), ['admin', 'super_admin'], true)) return true;
    $uid = (int)($user['id'] ?? 0);
    if ($uid <= 0 || $tournamentId <= 0) return false;
    $tRole = getTournamentRole($pdo, $tournamentId, $uid);
    return in_array($tRole, ['admin', 'organizer', 'scorer'], true);
}

function canScoreTournamentFixture($pdo, $fixture, $user) {
    if (!$user) return false;
    $userId = (int)$user['id'];
    if (in_array(strtolower(trim((string)($user['role'] ?? ''))), ['admin', 'super_admin'], true)) return true;
    $tournId = (int)($fixture['tournament_id'] ?? 0);
    if ($tournId > 0) {
        $stmtTO = $pdo->prepare("SELECT created_by FROM tournaments WHERE id = ? LIMIT 1");
        $stmtTO->execute([$tournId]);
        if ((int)$stmtTO->fetchColumn() === $userId) return true;
    }
    $raw = (string)($fixture['assistant_scorer_ids'] ?? '');
    $assistantIds = json_decode($raw, true);
    $assistantIds = array_map('intval', is_array($assistantIds) ? $assistantIds : explode(',', $raw));
    return $userId === (int)($fixture['primary_scorer_id'] ?? 0)
        || $userId === (int)($fixture['created_by'] ?? 0)
        || in_array($userId, $assistantIds, true)
        || hasTournamentScorerRole($pdo, $tournId, $user);
}

function findActiveFixtureScorer($pdo, $mobile) {
    $stmt = $pdo->prepare("SELECT id FROM users WHERE mobile = ? AND status = 'active' LIMIT 1");
    $stmt->execute([$mobile]);
    return (int)$stmt->fetchColumn();
}

function resolveMatchUmpire($pdo, $value, $lineups = []) {
    if ($value === null || $value === '') return null;
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id) throw new InvalidArgumentException('Select a valid umpire from the directory.');
    $stmt = $pdo->prepare("SELECT 1 FROM cricket_role_profiles r JOIN users u ON u.id = r.user_id
        WHERE r.user_id = ? AND r.role = 'umpire' AND r.status = 'approved' AND u.status = 'active' AND u.privacy_profile = 'public'");
    $stmt->execute([$id]);
    if (!$stmt->fetchColumn()) throw new InvalidArgumentException('The selected umpire is no longer listed. Choose another umpire.');
    ensureUmpireOutsidePlayingXi($id, $lineups);
    return $id;
}

function ensureUmpireOutsidePlayingXi($id, $lineups) {
    foreach ((array)$lineups as $lineup) {
        if (!is_array($lineup)) continue;
        foreach ($lineup as $player) {
            if (is_array($player) && (int)($player['player_id'] ?? $player['id'] ?? 0) === $id) {
                throw new InvalidArgumentException('A player in the playing XI cannot be the umpire for the same match.');
            }
        }
    }
}

function formatSeriesCode($id) {
    $num = (int)$id;
    return $num > 0 ? 'CD-SR' . str_pad((string)$num, 4, '0', STR_PAD_LEFT) : '';
}

function normalizeSeriesPlayerRows($rows) {
    if (!is_array($rows)) return [];
    $out = [];
    foreach ($rows as $p) {
        if (!is_array($p)) continue;
        $pName = trim((string)($p['name'] ?? ''));
        if ($pName === '') continue;
        $pid = $p['player_id'] ?? $p['id'] ?? ('p_' . bin2hex(random_bytes(4)));
        $out[] = [
            'id' => $pid,
            'player_id' => $pid,
            'name' => $pName,
            'role' => trim((string)($p['role'] ?? 'All Rounder')) ?: 'All Rounder',
            'profile_image' => trim((string)($p['profile_image'] ?? ($p['image'] ?? ''))),
            'isTemp' => !empty($p['isTemp']),
            'isCaptain' => !empty($p['isCaptain']) || !empty($p['is_captain']),
            'isViceCaptain' => !empty($p['isViceCaptain']) || !empty($p['is_vice_captain']),
            'isWicketKeeper' => !empty($p['isWicketKeeper']) || !empty($p['is_wicket_keeper'])
        ];
    }
    return $out;
}

function buildSeriesLineupEntries($xiRows) {
    $norm = normalizeSeriesPlayerRows($xiRows);
    $lineup = [];
    foreach ($norm as $p) {
        $lineup[] = [
            'id' => $p['id'],
            'player_id' => $p['id'],
            'name' => $p['name'],
            'role' => $p['role'],
            'profile_image' => $p['profile_image'],
            'isTemp' => $p['isTemp'],
            'isCaptain' => $p['isCaptain'],
            'isViceCaptain' => $p['isViceCaptain'],
            'isWicketKeeper' => $p['isWicketKeeper'],
            'hasBatted' => false,
            'batPosition' => 12,
            'status' => 'yet to bat',
            'gotOut' => false,
            'gotRetiredHurt' => false,
            'runScored' => 0,
            'ballFaced' => 0,
            'ballDotted' => 0,
            'fourHitted' => 0,
            'sixHitted' => 0,
            'hasBowled' => false,
            'bowlPosition' => 12,
            'ballBowled' => 0,
            'runGiven' => 0,
            'dotGiven' => 0,
            'maidenGiven' => 0,
            'fourConsidered' => 0,
            'sixConsidered' => 0,
            'wideGiven' => 0,
            'noBallGiven' => 0,
            'wicketTaken' => 0
        ];
    }
    return $lineup;
}

function resolveAnySeriesTeams($pdo, $team1Name, $team2Name, $team1Id = 0, $team2Id = 0) {
    $ids = resolveFixtureTeams($pdo, [$team1Name, $team2Name], [(int)$team1Id, (int)$team2Id], null);
    if (count($ids) === 2) {
        $stmt = $pdo->prepare("SELECT id, name, logo FROM teams WHERE id IN (?, ?)");
        $stmt->execute([$ids[0], $ids[1]]);
        $byId = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byId[(int)$row['id']] = $row;
        }
        if (isset($byId[$ids[0]], $byId[$ids[1]])) {
            return [$byId[$ids[0]], $byId[$ids[1]]];
        }
    }
    return [];
}

function summarizeSeriesMatches($series, $matches, $authUser = null) {
    $t1Name = trim((string)($series['team1'] ?? ''));
    $t2Name = trim((string)($series['team2'] ?? ''));
    if ($t1Name === '' || $t2Name === '') {
        $foundTeams = [];
        foreach ($matches as $m) {
            $a = trim((string)($m['team1'] ?? ''));
            $b = trim((string)($m['team2'] ?? ''));
            if ($a !== '' && !in_array($a, $foundTeams, true)) $foundTeams[] = $a;
            if ($b !== '' && !in_array($b, $foundTeams, true)) $foundTeams[] = $b;
        }
        if ($t1Name === '' && isset($foundTeams[0])) $t1Name = $foundTeams[0];
        if ($t2Name === '' && isset($foundTeams[1])) $t2Name = $foundTeams[1];
    }

    $t1Wins = 0;
    $t2Wins = 0;
    $ties = 0;
    $completed = 0;
    $live = 0;
    $upcoming = 0;
    $batters = [];
    $bowlers = [];
    $fielders = [];
    $uid = (int)($authUser['id'] ?? 0);
    $uRole = strtolower(trim((string)($authUser['role'] ?? '')));
    $isSeriesAdmin = $uid > 0 && (in_array($uRole, ['admin', 'super_admin'], true) || (int)($series['created_by'] ?? 0) === $uid);

    $enrichedMatches = [];
    foreach ($matches as $idx => $m) {
        $md = json_decode($m['match_data'] ?? '{}', true) ?: [];
        $m['parsed_data'] = $md;
        $m['match_code'] = formatMatchCode($m['id']);
        $m['series_code'] = formatSeriesCode($series['id'] ?? 0);
        $m['series_match_no'] = ((int)($m['match_order'] ?? 0) > 0)
            ? (int)$m['match_order']
            : ((int)($md['seriesMatchNo'] ?? 0) > 0 ? (int)$md['seriesMatchNo'] : ($idx + 1));

        $assistants = array_filter(array_map('intval', explode(',', (string)($m['assistant_scorer_ids'] ?? ''))));
        $m['can_score'] = $uid > 0 && (
            $isSeriesAdmin
            || (int)($m['created_by'] ?? 0) === $uid
            || (int)($m['primary_scorer_id'] ?? 0) === $uid
            || in_array($uid, $assistants, true)
        );

        $st = strtolower((string)($m['status'] ?? 'upcoming'));
        if ($st === 'running' || $st === 'live') {
            $live++;
        } elseif ($st === 'completed' || $st === 'finished') {
            $completed++;
            $win = trim((string)($m['winner'] ?? ($md['winner'] ?? '')));
            if ($win !== '' && $t1Name !== '' && strcasecmp($win, $t1Name) === 0) {
                $t1Wins++;
            } elseif ($win !== '' && $t2Name !== '' && strcasecmp($win, $t2Name) === 0) {
                $t2Wins++;
            } elseif ($win === '' || strcasecmp($win, 'Tied') === 0 || strcasecmp($win, 'Tie') === 0 || strcasecmp($win, 'Draw') === 0) {
                $ties++;
            }
        } else {
            $upcoming++;
        }

        // Aggregate series top batting, bowling & fielding stats from match lineups
        if (($st === 'completed' || $st === 'finished' || $st === 'running') && !empty($md['teamLineUp']) && is_array($md['teamLineUp'])) {
            $teamsArr = $md['teams'] ?? [$m['team1'] ?? 'Team 1', $m['team2'] ?? 'Team 2'];
            foreach ([0, 1] as $tIdx) {
                $teamLabel = (string)($teamsArr[$tIdx] ?? ($tIdx === 0 ? ($m['team1'] ?? '') : ($m['team2'] ?? '')));
                $oppLabel = (string)($teamsArr[1 - $tIdx] ?? '');
                foreach (($md['teamLineUp'][$tIdx] ?? []) as $pl) {
                    $pName = trim((string)($pl['name'] ?? ''));
                    if ($pName === '') continue;
                    $pid = (int)($pl['player_id'] ?? 0);
                    $key = $pid > 0 ? "id:$pid" : 'nm:' . strtolower($pName);

                    $runs = (int)($pl['runScored'] ?? 0);
                    $balls = (int)($pl['ballFaced'] ?? 0);
                    $fours = (int)($pl['fourHitted'] ?? 0);
                    $sixes = (int)($pl['sixHitted'] ?? 0);
                    $isOut = !empty($pl['gotOut']) || !empty($pl['dismissalType']) || strtolower(trim((string)($pl['status'] ?? ''))) === 'out';
                    $hasBat = ($balls > 0 || $runs > 0 || $isOut);
                    if ($hasBat) {
                        if (!isset($batters[$key])) {
                            $batters[$key] = ['player_id' => $pid, 'name' => $pName, 'team' => $teamLabel, 'profile_image' => $pl['profile_image'] ?? '', 'innings' => 0, 'notouts' => 0, 'runs' => 0, 'balls' => 0, 'fours' => 0, 'sixes' => 0, 'hs' => 0, 'fifties' => 0, 'hundreds' => 0];
                        }
                        if ($pid > 0 && empty($batters[$key]['player_id'])) $batters[$key]['player_id'] = $pid;
                        if (empty($batters[$key]['profile_image']) && !empty($pl['profile_image'])) $batters[$key]['profile_image'] = $pl['profile_image'];
                        $batters[$key]['innings']++;
                        if (!$isOut) $batters[$key]['notouts']++;
                        $batters[$key]['runs'] += $runs;
                        $batters[$key]['balls'] += $balls;
                        $batters[$key]['fours'] += $fours;
                        $batters[$key]['sixes'] += $sixes;
                        if ($runs > $batters[$key]['hs']) $batters[$key]['hs'] = $runs;
                        if ($runs >= 100) $batters[$key]['hundreds']++;
                        elseif ($runs >= 50) $batters[$key]['fifties']++;
                    }

                    $bBowled = (int)($pl['ballBowled'] ?? 0);
                    $wkts = (int)($pl['wicketTaken'] ?? 0);
                    $rGiven = (int)($pl['runGiven'] ?? 0);
                    $maidens = (int)($pl['maidenGiven'] ?? 0);
                    $dots = (int)($pl['dotGiven'] ?? 0);
                    if ($bBowled > 0 || $wkts > 0 || $rGiven > 0) {
                        if (!isset($bowlers[$key])) {
                            $bowlers[$key] = ['player_id' => $pid, 'name' => $pName, 'team' => $teamLabel ?: $oppLabel, 'profile_image' => $pl['profile_image'] ?? '', 'innings' => 0, 'wickets' => 0, 'runs' => 0, 'balls' => 0, 'maidens' => 0, 'dot_balls' => 0, 'best_wkts' => 0, 'best_runs' => 999];
                        }
                        if ($pid > 0 && empty($bowlers[$key]['player_id'])) $bowlers[$key]['player_id'] = $pid;
                        if (empty($bowlers[$key]['profile_image']) && !empty($pl['profile_image'])) $bowlers[$key]['profile_image'] = $pl['profile_image'];
                        $bowlers[$key]['innings']++;
                        $bowlers[$key]['wickets'] += $wkts;
                        $bowlers[$key]['runs'] += $rGiven;
                        $bowlers[$key]['balls'] += $bBowled;
                        $bowlers[$key]['maidens'] += $maidens;
                        $bowlers[$key]['dot_balls'] += $dots;
                        if ($wkts > $bowlers[$key]['best_wkts'] || ($wkts === $bowlers[$key]['best_wkts'] && $rGiven < $bowlers[$key]['best_runs'])) {
                            $bowlers[$key]['best_wkts'] = $wkts;
                            $bowlers[$key]['best_runs'] = $rGiven;
                        }
                    }

                    $catches = (int)($pl['catches'] ?? 0);
                    $runOuts = (int)($pl['runOuts'] ?? 0);
                    $stumpings = (int)($pl['stumpings'] ?? 0);
                    if ($catches > 0 || $runOuts > 0 || $stumpings > 0) {
                        if (!isset($fielders[$key])) {
                            $fielders[$key] = ['player_id' => $pid, 'name' => $pName, 'team' => $teamLabel, 'profile_image' => $pl['profile_image'] ?? '', 'matches' => 0, 'catches' => 0, 'run_outs' => 0, 'stumpings' => 0, 'dismissals' => 0];
                        }
                        if ($pid > 0 && empty($fielders[$key]['player_id'])) $fielders[$key]['player_id'] = $pid;
                        if (empty($fielders[$key]['profile_image']) && !empty($pl['profile_image'])) $fielders[$key]['profile_image'] = $pl['profile_image'];
                        $fielders[$key]['matches']++;
                        $fielders[$key]['catches'] += $catches;
                        $fielders[$key]['run_outs'] += $runOuts;
                        $fielders[$key]['stumpings'] += $stumpings;
                        $fielders[$key]['dismissals'] += ($catches + $runOuts + $stumpings);
                    }
                }
            }
        }
        $enrichedMatches[] = $m;
    }

    $topBatters = array_values($batters);
    usort($topBatters, function ($a, $b) {
        if ($b['runs'] !== $a['runs']) return $b['runs'] <=> $a['runs'];
        return $a['balls'] <=> $b['balls'];
    });
    foreach ($topBatters as &$tb) {
        $tb['sr'] = $tb['balls'] > 0 ? round(($tb['runs'] * 100) / $tb['balls'], 1) : 0;
        $outs = max(0, (int)$tb['innings'] - (int)$tb['notouts']);
        $tb['outs'] = $outs;
        $tb['avg'] = $outs > 0 ? round($tb['runs'] / $outs, 2) : ($tb['innings'] > 0 ? (float)$tb['runs'] : 0);
    }
    unset($tb);

    $topBowlers = array_values($bowlers);
    usort($topBowlers, function ($a, $b) {
        if ($b['wickets'] !== $a['wickets']) return $b['wickets'] <=> $a['wickets'];
        return $a['runs'] <=> $b['runs'];
    });
    foreach ($topBowlers as &$bw) {
        $bw['overs'] = intdiv($bw['balls'], 6) . '.' . ($bw['balls'] % 6);
        $bw['econ'] = $bw['balls'] > 0 ? round(($bw['runs'] * 6) / $bw['balls'], 2) : 0;
        $bw['avg'] = $bw['wickets'] > 0 ? round($bw['runs'] / $bw['wickets'], 2) : 0;
        $bw['best_figures'] = $bw['best_wkts'] . '/' . ($bw['best_runs'] === 999 ? 0 : $bw['best_runs']);
    }
    unset($bw);

    $topFielders = array_values($fielders);
    usort($topFielders, function ($a, $b) {
        if ($b['dismissals'] !== $a['dismissals']) return $b['dismissals'] <=> $a['dismissals'];
        return $b['catches'] <=> $a['catches'];
    });

    $mvpKeys = array_unique(array_merge(array_keys($batters), array_keys($bowlers), array_keys($fielders)));
    $mvpLeaders = [];
    foreach ($mvpKeys as $k) {
        $b = $batters[$k] ?? [];
        $w = $bowlers[$k] ?? [];
        $f = $fielders[$k] ?? [];
        $pRuns = (int)($b['runs'] ?? 0);
        $pBounds = (int)(($b['fours'] ?? 0) + ($b['sixes'] ?? 0));
        $pWkts = (int)($w['wickets'] ?? 0);
        $pMaidens = (int)($w['maidens'] ?? 0);
        $pDots = (int)($w['dot_balls'] ?? 0);
        $pCatch = (int)($f['catches'] ?? 0);
        $pRo = (int)($f['run_outs'] ?? 0);
        $pSt = (int)($f['stumpings'] ?? 0);
        $pts = ($pRuns * 1) + ($pBounds * 1) + ($pWkts * 20) + ($pMaidens * 10) + round($pDots * 0.5) + ($pCatch * 10) + ($pRo * 10) + ($pSt * 10);
        if ($pts > 0) {
            $mvpLeaders[] = [
                'player_id' => (int)($b['player_id'] ?? ($w['player_id'] ?? ($f['player_id'] ?? 0))),
                'name' => (string)($b['name'] ?? ($w['name'] ?? ($f['name'] ?? ''))),
                'team' => (string)($b['team'] ?? ($w['team'] ?? ($f['team'] ?? ''))),
                'profile_image' => (string)($b['profile_image'] ?? ($w['profile_image'] ?? ($f['profile_image'] ?? ''))),
                'points' => $pts,
                'runs' => $pRuns,
                'balls' => (int)($b['balls'] ?? 0),
                'wickets' => $pWkts,
                'overs' => isset($w['balls']) ? (intdiv((int)$w['balls'], 6) . '.' . ((int)$w['balls'] % 6)) : '0.0',
                'catches' => $pCatch + $pRo + $pSt,
                'innings' => max((int)($b['innings'] ?? 0), (int)($w['innings'] ?? 0))
            ];
        }
    }
    usort($mvpLeaders, function ($a, $b) {
        if ($b['points'] !== $a['points']) return $b['points'] <=> $a['points'];
        if ($b['runs'] !== $a['runs']) return $b['runs'] <=> $a['runs'];
        return $b['wickets'] <=> $a['wickets'];
    });

    $plannedTotal = max((int)($series['total_matches'] ?? 0), count($enrichedMatches));
    $resultText = $plannedTotal > 0 ? "$plannedTotal-Match Series" : 'Bilateral Series';
    $effectiveStatus = $series['status'] ?? 'active';
    if ($completed > 0) {
        if ($plannedTotal > 0 && $completed >= $plannedTotal) {
            $effectiveStatus = 'completed';
            if ($t1Wins > $t2Wins && $t1Name !== '') {
                $resultText = "$t1Name won series $t1Wins-$t2Wins";
            } elseif ($t2Wins > $t1Wins && $t2Name !== '') {
                $resultText = "$t2Name won series $t2Wins-$t1Wins";
            } else {
                $resultText = "Series drawn $t1Wins-$t2Wins";
            }
        } else {
            if ($t1Wins > $t2Wins && $t1Name !== '') {
                $resultText = "$t1Name leads $t1Wins-$t2Wins";
                if ($plannedTotal > 0 && $t1Wins > ($plannedTotal / 2)) {
                    $resultText .= ' (Clinched)';
                }
            } elseif ($t2Wins > $t1Wins && $t2Name !== '') {
                $resultText = "$t2Name leads $t2Wins-$t1Wins";
                if ($plannedTotal > 0 && $t2Wins > ($plannedTotal / 2)) {
                    $resultText .= ' (Clinched)';
                }
            } else {
                $resultText = "Series tied $t1Wins-$t2Wins";
            }
        }
    } elseif ($live > 0) {
        $resultText = 'Series Live Now';
    } else {
        $resultText = $plannedTotal > 0 ? "Upcoming $plannedTotal-Match Series" : 'Fixtures Not Added';
    }

    return [
        'team1' => $t1Name,
        'team2' => $t2Name,
        'total_matches' => $plannedTotal,
        'scheduled_matches' => count($enrichedMatches),
        'completed_matches' => $completed,
        'live_matches' => $live,
        'upcoming_matches' => $upcoming,
        'team1_wins' => $t1Wins,
        'team2_wins' => $t2Wins,
        'ties' => $ties,
        'effective_status' => $effectiveStatus,
        'result_text' => $resultText,
        'can_manage' => $isSeriesAdmin,
        'series_code' => formatSeriesCode($series['id'] ?? 0),
        'matches' => $enrichedMatches,
        'top_batters' => array_slice($topBatters, 0, 10),
        'top_bowlers' => array_slice($topBowlers, 0, 10),
        'all_batting' => $topBatters,
        'all_bowling' => $topBowlers,
        'all_fielding' => $topFielders,
        'mvp_leaders' => $mvpLeaders
    ];
}

function resolveFixtureTeams($pdo, $names, $ids = [], $tournamentId = null) {
    $resolved = [];
    foreach ($names as $index => $name) {
        $id = (int)($ids[$index] ?? 0);
        $filter = $id > 0 ? 't.id = ? AND LOWER(TRIM(t.name)) = LOWER(TRIM(?))' : 'LOWER(TRIM(t.name)) = LOWER(TRIM(?))';
        $params = $id > 0 ? [$id, $name] : [$name];
        if ($tournamentId) {
            $filter .= " AND EXISTS (SELECT 1 FROM tournament_teams tt
                WHERE tt.team_id = t.id AND tt.tournament_id = ? AND tt.status = 'approved')";
            $params[] = $tournamentId;
        }
        $stmt = $pdo->prepare("SELECT t.id FROM teams t WHERE t.status = 'active' AND $filter LIMIT 2");
        $stmt->execute($params);
        $matches = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (count($matches) !== 1) return [];
        $resolved[] = (int)$matches[0];
    }
    return count($resolved) === 2 && $resolved[0] !== $resolved[1] ? $resolved : [];
}

function requirePrivilegedRole($pdo, $allowedRoles = ['organizer', 'admin', 'super_admin'], $message = 'Forbidden: Organizer or Admin role required.') {
    $authUser = requireAuthenticatedUser($pdo, $message);
    $role = strtolower(trim((string)($authUser['role'] ?? '')));
    if (!in_array($role, $allowedRoles, true)) {
        http_response_code(403);
        echo json_encode(["status" => "error", "message" => $message]);
        exit();
    }
    return $authUser;
}

function requireTournamentOwnerOrAdmin($pdo, $tournamentId, $message = 'Forbidden: Only the tournament creator or admin can perform this action.') {
    $authUser = requireAuthenticatedUser($pdo, $message);
    $tRole = getTournamentRole($pdo, (int)$tournamentId, (int)$authUser['id']);
    if (!in_array($tRole, ['admin', 'organizer'], true)) {
        http_response_code(403);
        echo json_encode(["status" => "error", "message" => $message]);
        exit();
    }
    return $authUser;
}

function ensurePlayerBadgesTable($pdo) {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS player_badges (
            id INT AUTO_INCREMENT PRIMARY KEY,
            player_id INT NOT NULL,
            badge_key VARCHAR(64) NOT NULL,
            badge_name VARCHAR(100) NOT NULL,
            category VARCHAR(32) NOT NULL DEFAULT 'match_award',
            match_id INT NOT NULL DEFAULT 0,
            match_title VARCHAR(255) DEFAULT NULL,
            meta_text VARCHAR(255) DEFAULT NULL,
            unlocked_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_player_badge_match (player_id, badge_key, match_id),
            INDEX idx_player_id (player_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (PDOException $e) {
        // Ignore if table already exists or cannot be created
    }
}

function computePlayerStyleTags($p) {
    if (!is_array($p)) return ['batter' => null, 'bowler' => null, 'eligible_matches' => 0];
    $matches = max((int)($p['bat_matches'] ?? 0), (int)($p['bat_innings'] ?? 0));
    $inns = (int)($p['bat_innings'] ?? 0);
    $notOuts = (int)($p['bat_notouts'] ?? 0);
    $runs = (int)($p['bat_runs'] ?? 0);
    $balls = (int)($p['bat_balls'] ?? 0);
    $fours = (int)($p['bat_fours'] ?? 0);
    $sixes = (int)($p['bat_sixes'] ?? 0);

    $bowlWkts = (int)($p['bowl_wickets'] ?? 0);
    $bowlBalls = (int)($p['bowl_balls'] ?? 0);
    $bowlRuns = (int)($p['bowl_runs'] ?? 0);

    $batterTag = null;
    if ($matches >= 3 && $balls > 0) {
        $sr = ($runs / $balls) * 100.0;
        $boundaryRuns = ($fours * 4) + ($sixes * 6);
        $boundaryPct = $runs > 0 ? ($boundaryRuns / $runs) * 100.0 : 0.0;
        $outs = max(0, $inns - $notOuts);
        $avg = $outs > 0 ? ($runs / $outs) : (float)$runs;

        if ($sr >= 165 && ($sixes >= 5 || $boundaryPct >= 55)) {
            $batterTag = ['key' => 'game_dominator', 'label' => 'Game Dominator', 'icon' => 'fa-bolt', 'color' => '#DC2626', 'bg' => '#FEE2E2', 'desc' => 'High strike rate se match ka momentum badalne wala'];
        } else if ($sr >= 145 || $boundaryPct >= 60) {
            $batterTag = ['key' => 'power_striker', 'label' => 'Power Striker', 'icon' => 'fa-fire', 'color' => '#EA580C', 'bg' => '#FFEDD5', 'desc' => 'Zyada boundaries aur sixes maarne wala'];
        } else if ($sr >= 120 && $avg >= 25) {
            $batterTag = ['key' => 'stroke_maker', 'label' => 'Stroke Maker', 'icon' => 'fa-wand-magic-sparkles', 'color' => '#2563EB', 'bg' => '#DBEAFE', 'desc' => 'Timing aur placement se runs banane wala'];
        } else if ($sr >= 95) {
            $batterTag = ['key' => 'run_builder', 'label' => 'Run Builder', 'icon' => 'fa-chart-line', 'color' => '#059669', 'bg' => '#D1FAE5', 'desc' => 'Consistently singles, doubles aur runs banane wala'];
        } else {
            $batterTag = ['key' => 'anchor', 'label' => 'Anchor', 'icon' => 'fa-anchor', 'color' => '#4F46E5', 'bg' => '#E0E7FF', 'desc' => 'Wicket sambhal kar innings build karne wala'];
        }
    }

    $bowlerTag = null;
    if ($bowlBalls >= 18) {
        $econ = $bowlRuns / ($bowlBalls / 6.0);
        $bowlSr = $bowlWkts > 0 ? ($bowlBalls / $bowlWkts) : 999.0;

        if ($bowlWkts >= 5 && $econ <= 7.5 && $bowlSr <= 18) {
            $bowlerTag = ['key' => 'strike_leader', 'label' => 'Strike Leader', 'icon' => 'fa-crown', 'color' => '#7C3AED', 'bg' => '#EDE9FE', 'desc' => 'Team ka leading wicket-taking bowler'];
        } else if ($econ <= 6.8) {
            $bowlerTag = ['key' => 'run_controller', 'label' => 'Run Controller', 'icon' => 'fa-shield-halved', 'color' => '#006837', 'bg' => '#CCFBF1', 'desc' => 'Kam runs dene wala disciplined bowler'];
        } else if ($bowlWkts >= 3 && $bowlSr <= 20) {
            $bowlerTag = ['key' => 'wicket_hunter', 'label' => 'Wicket Hunter', 'icon' => 'fa-crosshairs', 'color' => '#E11D48', 'bg' => '#FFE4E6', 'desc' => 'Wickets lene ke liye attacking bowler'];
        } else {
            $bowlerTag = ['key' => 'rising_talent', 'label' => 'Rising Talent', 'icon' => 'fa-seedling', 'color' => '#D97706', 'bg' => '#FEF3C7', 'desc' => 'Potential dikhane wala bowler'];
        }
    }

    return [
        'batter' => $batterTag,
        'bowler' => $bowlerTag,
        'eligible_matches' => $matches
    ];
}

function detectHatTrickBowlers($matchData) {
    $hatTrickPlayers = [];
    if (!is_array($matchData)) return $hatTrickPlayers;
    $inningsList = [];
    if (!empty($matchData['innings']) && is_array($matchData['innings'])) {
        $inningsList = $matchData['innings'];
    }
    foreach ($inningsList as $inn) {
        $overs = $inn['overs'] ?? ($inn['overHistory'] ?? []);
        if (!is_array($overs)) continue;
        $bowlerStreaks = [];
        foreach ($overs as $ov) {
            $balls = is_array($ov) && isset($ov['balls']) ? $ov['balls'] : (is_array($ov) ? $ov : []);
            foreach ($balls as $b) {
                if (!is_array($b)) continue;
                $bName = trim((string)($b['bowler'] ?? ($ov['bowler'] ?? '')));
                $bId = (int)($b['bowlerId'] ?? ($b['bowler_id'] ?? ($ov['bowlerId'] ?? 0)));
                $key = $bId > 0 ? "id:$bId" : strtolower($bName);
                if ($key === '' || $key === 'id:0') continue;
                $extra = strtolower((string)($b['extraType'] ?? ($b['extra'] ?? '')));
                if ($extra === 'wide' || $extra === 'wd' || $extra === 'noball' || $extra === 'nb') continue;
                $isWkt = !empty($b['isWicket']) || !empty($b['wicket']) || strtolower((string)($b['type'] ?? '')) === 'w';
                $wType = strtolower((string)($b['wicketType'] ?? ($b['outType'] ?? '')));
                if ($wType === 'run out' || $wType === 'runout' || $wType === 'retired hurt') $isWkt = false;
                $bowlerStreaks[$key] = $isWkt ? (($bowlerStreaks[$key] ?? 0) + 1) : 0;
                if ($bowlerStreaks[$key] >= 3) {
                    $hatTrickPlayers[$key] = true;
                }
            }
        }
    }
    return $hatTrickPlayers;
}

function evaluateAndStoreMatchAwards($pdo, $matchId, $matchData, $winner = null, $matchTitle = '', $matchDate = null, $notifyUsers = false) {
    if (!$matchId || !is_array($matchData) || empty($matchData['teamLineUp']) || !is_array($matchData['teamLineUp'])) return;
    ensurePlayerBadgesTable($pdo);
    $teams = $matchData['teams'] ?? [];
    if ($matchTitle === '' && count($teams) >= 2) {
        $matchTitle = trim(($teams[0] ?? 'Team A') . ' vs ' . ($teams[1] ?? 'Team B'));
    }
    $unlockedAt = $matchDate ? date('Y-m-d H:i:s', strtotime($matchDate)) : date('Y-m-d H:i:s');
    $hatTricks = detectHatTrickBowlers($matchData);
    $superOverWinner = trim((string)($matchData['superOver']['winner'] ?? ''));

    $insertStmt = $pdo->prepare("INSERT IGNORE INTO player_badges (player_id, badge_key, badge_name, category, match_id, match_title, meta_text, unlocked_at) VALUES (?, ?, ?, 'match_award', ?, ?, ?, ?)");
    $playerNamesById = [];
    $notableBadgeAlerts = [];

    foreach ($matchData['teamLineUp'] as $teamIdx => $team) {
        if (!is_array($team)) continue;
        $playerTeamName = trim((string)($teams[$teamIdx] ?? ''));
        $isWinningTeam = ($winner && $winner !== 'tied' && $playerTeamName !== '' && strcasecmp(trim((string)$winner), $playerTeamName) === 0);
        $isSuperOverWinnerTeam = ($superOverWinner !== '' && $playerTeamName !== '' && strcasecmp($superOverWinner, $playerTeamName) === 0);

        foreach ($team as $p) {
            if (!is_array($p)) continue;
            $pid = (int)($p['player_id'] ?? ($p['id'] ?? 0));
            if ($pid <= 0) continue;
            if ($pid <= 0) continue;

            $bRuns = (int)($p['runScored'] ?? 0);
            $bBalls = (int)($p['ballFaced'] ?? 0);
            $bFours = (int)($p['fourHitted'] ?? 0);
            $bSixes = (int)($p['sixHitted'] ?? 0);
            $hasBatted = !empty($p['hasBatted']);
            $statusLower = strtolower(trim((string)($p['status'] ?? '')));
            $isOut = $hasBatted && !in_array($statusLower, ['not out', 'playing', 'dnb', '']);

            $bwlBalls = (int)($p['ballBowled'] ?? 0);
            $bwlRuns = (int)($p['runGiven'] ?? 0);
            $bwlWkts = (int)($p['wicketTaken'] ?? 0);
            $sr = $bBalls > 0 ? ($bRuns / $bBalls) * 100.0 : 0.0;
            $econ = $bwlBalls > 0 ? ($bwlRuns / ($bwlBalls / 6.0)) : 99.0;

            $awards = [];
            if ($bRuns >= 100) {
                $awards[] = ['century_club', 'Century Club', "{$bRuns} runs ({$bBalls}b)"];
            } else if ($bRuns >= 50) {
                $awards[] = ['half_century_club', 'Half Century Club', "{$bRuns} runs ({$bBalls}b)"];
            }
            if ($bwlWkts >= 5) {
                $awards[] = ['five_wicket_star', 'Five-Wicket Star', "{$bwlWkts}/{$bwlRuns} bowling"];
            }
            if ($bSixes >= 5) {
                $awards[] = ['six_shooter', 'Six Shooter', "{$bSixes} sixes in match"];
            }
            if ($bFours >= 8) {
                $awards[] = ['four_specialist', 'Four Specialist', "{$bFours} fours in match"];
            }
            if (($bFours + $bSixes) >= 8 || ($bFours * 4 + $bSixes * 6) >= 36) {
                $awards[] = ['boundary_machine', 'Boundary Machine', "{$bFours}x4, {$bSixes}x6"];
            }
            if ($isOut && $bRuns === 0 && $bBalls === 1) {
                $awards[] = ['golden_duck', 'Golden Duck', "Out 0 (1 ball)"];
            }
            if ($bRuns >= 25 && $bwlWkts >= 2) {
                $awards[] = ['all_round_performer', 'All-Round Performer', "{$bRuns} runs & {$bwlWkts} wkts"];
            }
            if ($isWinningTeam && ($bRuns >= 30 || $bwlWkts >= 2)) {
                $meta = $bRuns >= 30 ? "{$bRuns} runs in win" : "{$bwlWkts}/{$bwlRuns} in win";
                $awards[] = ['victory_performer', 'Victory Performer', $meta];
            }
            if (($bRuns >= 30 && $sr >= 160) || ($bwlWkts >= 3 && $econ <= 7.0)) {
                $meta = ($bRuns >= 30 && $sr >= 160) ? "{$bRuns} ({$bBalls}b) @ SR " . round($sr) : "{$bwlWkts}/{$bwlRuns} @ Econ " . round($econ, 1);
                $awards[] = ['momentum_shifter', 'Momentum Shifter', $meta];
            }
            if ($isSuperOverWinnerTeam && ($bRuns >= 15 || $bwlWkts >= 1)) {
                $awards[] = ['super_over_hero', 'Super Over Hero', "Super Over winner"];
            }
            $pNameKey = strtolower(trim((string)($p['name'] ?? '')));
            if (isset($hatTricks["id:$pid"]) || ($pNameKey !== '' && isset($hatTricks[$pNameKey]))) {
                $awards[] = ['hat_trick_master', 'Hat-trick Master', "3 consecutive wickets"];
            }

            foreach ($awards as $aw) {
                $insertStmt->execute([$pid, $aw[0], $aw[1], $matchId, $matchTitle, $aw[2], $unlockedAt]);
                if ($notifyUsers && in_array($aw[0], ['century_club', 'half_century_club', 'five_wicket_star', 'hat_trick_master'], true)) {
                    $notableBadgeAlerts[] = [$pid, $aw[0], $aw[1], $aw[2]];
                }
            }
            $playerNamesById[$pid] = trim((string)($p['name'] ?? ($p['playerName'] ?? 'Player')));
        }
    }

    // Also award Match-Level Top Category Winners using canonical CricHeroes MVP + fielding parser + Winning Team Top-3 rule
    $fieldingCounts = [];
    foreach ($matchData['teamLineUp'] as $tIdx => $team) {
        if (!is_array($team)) continue;
        foreach ($team as $p) {
            if (!is_array($p) || empty($p['status'])) continue;
            $st = trim((string)$p['status']);
            $fielderName = '';
            $ftype = '';
            if (stripos($st, 'st ') === 0) {
                $parts = explode(' b ', substr($st, 3), 2);
                $fielderName = trim($parts[0] ?? '');
                $ftype = 'stumpings';
            } elseif (stripos($st, 'c & b ') === 0) {
                $fielderName = trim(substr($st, 6));
                $ftype = 'catches';
            } elseif (stripos($st, 'c ') === 0) {
                $parts = explode(' b ', substr($st, 2), 2);
                $fielderName = trim($parts[0] ?? '');
                $ftype = 'catches';
            } elseif (stripos($st, 'run out (') === 0) {
                $parts = explode(')', substr($st, 9), 2);
                $fielderName = trim($parts[0] ?? '');
                $ftype = 'runouts';
            }
            if ($fielderName !== '' && $ftype !== '') {
                $fKey = (1 - (int)$tIdx) . '|' . strtolower($fielderName);
                if (!isset($fieldingCounts[$fKey])) $fieldingCounts[$fKey] = ['catches' => 0, 'runouts' => 0, 'stumpings' => 0];
                $fieldingCounts[$fKey][$ftype]++;
            }
        }
    }

    $allPlayersFlat = [];
    foreach ($matchData['teamLineUp'] as $tIdx => $team) {
        if (!is_array($team)) continue;
        $playerTeamName = trim((string)($teams[$tIdx] ?? ''));
        $isWinTeam = ($winner && $winner !== 'tied' && $playerTeamName !== '' && strcasecmp(trim((string)$winner), $playerTeamName) === 0);
        foreach ($team as $p) {
            if (!is_array($p)) continue;
            $pid = (int)($p['player_id'] ?? ($p['id'] ?? 0));
            $pName = trim((string)($p['name'] ?? ($p['playerName'] ?? '')));
            if ($pName === '' && $pid <= 0) continue;
            $r = (int)($p['runScored'] ?? 0);
            $b = (int)($p['ballFaced'] ?? ($p['ballPlayed'] ?? 0));
            $f4 = (int)($p['fourHitted'] ?? ($p['four'] ?? 0));
            $s6 = (int)($p['sixHitted'] ?? ($p['six'] ?? 0));
            $wk = (int)($p['wicketTaken'] ?? 0);
            $bb = (int)($p['ballBowled'] ?? 0);
            $rg = (int)($p['runGiven'] ?? 0);
            $mdn = (int)($p['maidenGiven'] ?? ($p['maidenOver'] ?? 0));
            $fKey = (int)$tIdx . '|' . strtolower($pName);
            $ct = max((int)($p['catches'] ?? 0), (int)($fieldingCounts[$fKey]['catches'] ?? 0));
            $ro = max((int)($p['runouts'] ?? 0), (int)($fieldingCounts[$fKey]['runouts'] ?? 0));
            $stump = max((int)($p['stumpings'] ?? 0), (int)($fieldingCounts[$fKey]['stumpings'] ?? 0));
            $srVal = $b > 0 ? ($r * 100) / $b : 0;
            $ecoVal = $bb > 0 ? ($rg * 6) / $bb : 999;

            $mvpVal = $r + ($f4 * 1) + ($s6 * 2);
            if ($r >= 100) $mvpVal += 25;
            elseif ($r >= 50) $mvpVal += 10;
            if ($b > 0 && $r >= 10) {
                if ($srVal >= 200) $mvpVal += 8;
                elseif ($srVal >= 150) $mvpVal += 5;
                elseif ($srVal >= 120) $mvpVal += 2;
            }
            $mvpVal += ($wk * 20) + ($mdn * 12);
            if ($bb >= 6) {
                if ($ecoVal < 4) $mvpVal += 15;
                elseif ($ecoVal < 6) $mvpVal += 10;
                elseif ($ecoVal < 8) $mvpVal += 5;
            }
            $mvpVal += ($ct * 8) + ($ro * 12) + ($stump * 12);
            $mvpVal = round($mvpVal, 1);

            $allPlayersFlat[] = [
                'pid' => $pid, 'name' => $pName, 'team_idx' => (int)$tIdx, 'is_win' => $isWinTeam,
                'r' => $r, 'b' => $b, 's6' => $s6, 'bnd' => ($f4 + $s6), 'sr' => $srVal,
                'wk' => $wk, 'bb' => $bb, 'eco' => $ecoVal, 'ct' => $ct, 'mvp' => $mvpVal
            ];
        }
    }
    if (!empty($allPlayersFlat)) {
        $topSix = null; $topSr = null; $bestEco = null; $fast50 = null; $topBnd = null; $topCt = null; $topMvp = null;
        foreach ($allPlayersFlat as $pl) {
            if ((int)$pl['pid'] <= 0) continue;
            if ($pl['s6'] > 0 && (!$topSix || $pl['s6'] > $topSix['s6'])) $topSix = $pl;
            if ($pl['b'] >= 5 && $pl['sr'] > 0 && (!$topSr || $pl['sr'] > $topSr['sr'])) $topSr = $pl;
            if ($pl['bb'] >= 6 && (!$bestEco || $pl['eco'] < $bestEco['eco'])) $bestEco = $pl;
            if ($pl['r'] >= 50 && $pl['b'] > 0 && (!$fast50 || $pl['b'] < $fast50['b'])) $fast50 = $pl;
            if ($pl['bnd'] > 0 && (!$topBnd || $pl['bnd'] > $topBnd['bnd'])) $topBnd = $pl;
            if ($pl['ct'] > 0 && (!$topCt || $pl['ct'] > $topCt['ct'])) $topCt = $pl;
        }
        $mvpSorted = $allPlayersFlat;
        usort($mvpSorted, function ($a, $b) {
            if ($a['mvp'] == $b['mvp']) return 0;
            return ($a['mvp'] < $b['mvp']) ? 1 : -1;
        });
        $top3 = array_slice($mvpSorted, 0, 3);
        foreach ($top3 as $cand) {
            if ($cand['is_win'] && ($cand['mvp'] > 0 || $cand['r'] > 0 || $cand['wk'] > 0)) {
                $topMvp = $cand;
                break;
            }
        }
        if (!$topMvp && !empty($mvpSorted[0]) && ($mvpSorted[0]['mvp'] > 0 || $mvpSorted[0]['r'] > 0 || $mvpSorted[0]['wk'] > 0)) {
            $topMvp = $mvpSorted[0];
        }
        if ($topMvp && (int)$topMvp['pid'] <= 0) {
            $topMvp = null;
        }
        if ($topSix) $insertStmt->execute([$topSix['pid'], 'most_sixes_winner', 'Most Sixes', $matchId, $matchTitle, "{$topSix['s6']} Sixes", $unlockedAt]);
        if ($topSr) $insertStmt->execute([$topSr['pid'], 'highest_sr_winner', 'Highest SR', $matchId, $matchTitle, "SR " . round($topSr['sr'], 1), $unlockedAt]);
        if ($bestEco) $insertStmt->execute([$bestEco['pid'], 'best_eco_winner', 'Best Eco.', $matchId, $matchTitle, "Econ " . round($bestEco['eco'], 2), $unlockedAt]);
        if ($fast50) $insertStmt->execute([$fast50['pid'], 'fastest_fifty_winner', 'Fastest 50', $matchId, $matchTitle, "{$fast50['b']} Balls", $unlockedAt]);
        if ($topBnd) $insertStmt->execute([$topBnd['pid'], 'boundary_king_winner', 'Boundary King', $matchId, $matchTitle, "{$topBnd['bnd']} Boundaries", $unlockedAt]);
        if ($topCt) $insertStmt->execute([$topCt['pid'], 'safe_hands_winner', 'Safe Hands', $matchId, $matchTitle, "{$topCt['ct']} Catches", $unlockedAt]);
        if ($topMvp) $insertStmt->execute([$topMvp['pid'], 'dominator_winner', 'Dominator', $matchId, $matchTitle, "{$topMvp['mvp']} MVP", $unlockedAt]);

        if ($notifyUsers) {
            foreach ($notableBadgeAlerts as $nba) {
                cricNotifyInbox($pdo, [$nba[0]], "award:{$matchId}:{$nba[0]}:{$nba[1]}", "Badge unlocked: {$nba[2]} ({$nba[3]}) in {$matchTitle}.", ['match_id' => $matchId]);
            }
            if ($topMvp && (int)$topMvp['pid'] > 0) {
                $potmId = (int)$topMvp['pid'];
                $potmName = $playerNamesById[$potmId] ?? 'Player';
                cricNotifyInbox($pdo, [$potmId], "potm:{$matchId}:{$potmId}", "Player of the Match! You won POTM in {$matchTitle} ({$topMvp['mvp']} MVP pts).", [
                    'match_id' => $matchId,
                    'meta' => ['match_id' => $matchId, 'match_tab' => 'summary'],
                ]);
                try {
                    $fStmt = $pdo->prepare("SELECT follower_id FROM user_followers WHERE following_id = ?");
                    $fStmt->execute([$potmId]);
                    $fIds = array_map('intval', $fStmt->fetchAll(PDO::FETCH_COLUMN));
                    if ($fIds) {
                        cricNotifyInbox($pdo, $fIds, "potm_follow:{$matchId}:{$potmId}", "{$potmName} won Player of the Match in {$matchTitle}!", [
                            'match_id' => $matchId,
                            'pref_key' => 'conn_followed',
                            'meta' => ['match_id' => $matchId, 'match_tab' => 'summary'],
                        ]);
                    }
                } catch (Throwable $ignore) {}
            }
        }
    }
}

function syncPlayerMatchAwards($pdo, $playerId) {
    $playerId = (int)$playerId;
    if ($playerId <= 0) return [];
    ensurePlayerBadgesTable($pdo);
    try {
        $stmtCnt = $pdo->prepare("SELECT COUNT(*) FROM player_badges WHERE player_id = ?");
        $stmtCnt->execute([$playerId]);
        $existingCnt = (int)$stmtCnt->fetchColumn();
        if ($existingCnt === 0) {
            $mStmt = $pdo->query("SELECT id, title, winner, match_data, created_at FROM matches WHERE is_finalized = 1 OR status = 'completed' ORDER BY id DESC LIMIT 150");
            while ($m = $mStmt->fetch(PDO::FETCH_ASSOC)) {
                $md = json_decode($m['match_data'] ?? '{}', true);
                if (!is_array($md) || empty($md['teamLineUp'])) continue;
                $found = false;
                foreach ($md['teamLineUp'] as $team) {
                    if (!is_array($team)) continue;
                    foreach ($team as $p) {
                        if ((int)($p['player_id'] ?? ($p['id'] ?? 0)) === $playerId) {
                            $found = true;
                            break 2;
                        }
                    }
                }
                if ($found) {
                    evaluateAndStoreMatchAwards($pdo, (int)$m['id'], $md, $m['winner'] ?? null, $m['title'] ?? '', $m['created_at'] ?? null);
                }
            }
        }
        $stmt = $pdo->prepare("SELECT badge_key, badge_name, match_id, match_title, meta_text, unlocked_at FROM player_badges WHERE player_id = ? ORDER BY unlocked_at DESC, id DESC");
        $stmt->execute([$playerId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

function checkTeamPermission($pdo, $team_id, $user_id, $allowed_roles) {
    try {
        $user_id = (int)($_SESSION['user_id'] ?? 0);
        if ($user_id <= 0) return false;
        if ($user_id > 0) {
            $stmtUser = $pdo->prepare("SELECT role FROM users WHERE id = ?");
            $stmtUser->execute([(int)$user_id]);
            $uRole = $stmtUser->fetchColumn();
            if ($uRole === 'super_admin' || $uRole === 'admin') {
                return true;
            }
        }
        
        $stmt = $pdo->prepare("SELECT owner_id FROM teams WHERE id = ?");
        $stmt->execute([$team_id]);
        $owner_id = $stmt->fetchColumn();
        
        if ((int)$owner_id === $user_id && in_array('owner', $allowed_roles, true)) {
            return true;
        }
        
        if ($user_id > 0) {
            $stmt = $pdo->prepare("SELECT role FROM team_players WHERE team_id = ? AND player_id = ? AND status = 'approved'");
            $stmt->execute([$team_id, $user_id]);
            $role = $stmt->fetchColumn();
            
            if ($role && in_array($role, $allowed_roles)) {
                return true;
            }
        }

    } catch (PDOException $e) {
        return false;
    }
    return false;
}

function ensureTournamentRolesTable($pdo) {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS tournament_roles (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tournament_id INT NOT NULL,
            user_id INT NOT NULL,
            roles VARCHAR(100) NOT NULL DEFAULT 'organizer',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_tourn_user (tournament_id, user_id),
            INDEX idx_tourn_id (tournament_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (PDOException $e) { }
}

function getTournamentRole($pdo, $tournament_id, $user_id) {
    if (!$user_id) return 'viewer';
    try {
        // 1. Check if user is platform administrator
        $stmtUser = $pdo->prepare("SELECT role FROM users WHERE id = ?");
        $stmtUser->execute([(int)$user_id]);
        $uRole = $stmtUser->fetchColumn();
        if ($uRole && in_array(strtolower($uRole), ['admin', 'super_admin'], true)) {
            return 'admin';
        }

        // 2. Check tournament_roles table for tournament-specific multi-roles
        ensureTournamentRolesTable($pdo);
        $stmtTR = $pdo->prepare("SELECT roles FROM tournament_roles WHERE tournament_id = ? AND user_id = ? LIMIT 1");
        $stmtTR->execute([(int)$tournament_id, (int)$user_id]);
        $rolesCsv = $stmtTR->fetchColumn();
        if ($rolesCsv) {
            $roleArr = array_map('trim', explode(',', strtolower($rolesCsv)));
            if (in_array('organizer', $roleArr, true)) return 'organizer';
            if (in_array('scorer', $roleArr, true)) return 'scorer';
            if (in_array('player', $roleArr, true)) return 'player';
        }

        // 3. Fallback: Check if user is the creator/organizer of this tournament
        $stmtT = $pdo->prepare("SELECT created_by FROM tournaments WHERE id = ?");
        $stmtT->execute([(int)$tournament_id]);
        $createdBy = $stmtT->fetchColumn();
        if ($createdBy && (int)$createdBy === (int)$user_id) {
            return 'organizer';
        }

        // 4. Check if user is an official scorer for any match in this tournament
        $stmtScorer = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE tournament_id = ? AND (primary_scorer_id = ? OR assistant_scorer_ids LIKE ?)");
        $stmtScorer->execute([(int)$tournament_id, (int)$user_id, '%"' . (int)$user_id . '"%']);
        if ((int)$stmtScorer->fetchColumn() > 0) {
            return 'scorer';
        }
    } catch (PDOException $e) {
        // Fallback safely to viewer
    }
    return 'viewer';
}
function getTournamentQualificationStandings($pdo, $tournamentId, $teams, $tournament) {
    $table = [];
    $isGroupFormat = strpos(strtolower($tournament['format'] ?? ''), 'group') !== false;
    foreach ($teams as $team) {
        $name = trim($team['name']);
        $table[$name] = [
            'team' => $name,
            'group' => $isGroupFormat ? (trim($team['group_name'] ?? '') ?: 'Group A') : 'League',
            'points' => 0,
            'won' => 0,
            'played' => 0,
            'runs_for' => 0,
            'balls_for' => 0,
            'runs_against' => 0,
            'balls_against' => 0,
            'nrr' => 0
        ];
    }

    $stmt = $pdo->prepare("SELECT team1, team2, status, winner, stage, round_name, match_data FROM matches WHERE tournament_id = ? AND status = 'completed'");
    $stmt->execute([(int)$tournamentId]);
    $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $winPoints = (int)($tournament['win_points'] ?? 2);
    $tiePoints = (int)($tournament['tie_points'] ?? 1);
    $noResultPoints = (int)($tournament['nr_points'] ?? 1);
    $lossPoints = (int)($tournament['loss_points'] ?? 0);
    $defaultOvers = max(1, (int)($tournament['overs'] ?? 20));

    foreach ($matches as $match) {
        $stageName = strtolower(trim(($match['stage'] ?? '') . ' ' . ($match['round_name'] ?? '')));
        // Include all completed tournament matches (league + playoffs) in Points Table totals

        $team1 = trim($match['team1']);
        $team2 = trim($match['team2']);
        if (!isset($table[$team1], $table[$team2])) continue;
        $table[$team1]['played']++;
        $table[$team2]['played']++;
        $winner = trim($match['winner'] ?? '');
        $isNoResult = $winner === '' || in_array(strtolower($winner), ['abandoned', 'cancelled', 'no result'], true);
        $isTie = strtolower($winner) === 'tied' || stripos($winner, 'tied') !== false;
        if ($isNoResult) {
            $table[$team1]['points'] += $noResultPoints;
            $table[$team2]['points'] += $noResultPoints;
        } elseif ($isTie) {
            $table[$team1]['points'] += $tiePoints;
            $table[$team2]['points'] += $tiePoints;
        } elseif ($winner === $team1) {
            $table[$team1]['points'] += $winPoints;
            $table[$team1]['won']++;
            $table[$team2]['points'] += $lossPoints;
        } elseif ($winner === $team2) {
            $table[$team2]['points'] += $winPoints;
            $table[$team2]['won']++;
            $table[$team1]['points'] += $lossPoints;
        }

        if ($isNoResult) continue;
        $data = json_decode($match['match_data'] ?? '{}', true) ?: [];
        $scoreboard = $data['teamScoreboard'] ?? [];
        if (count($scoreboard) < 2) continue;
        $quotaBalls = max(1, (int)($data['noOfOvers'] ?? $defaultOvers)) * 6;
        $players = max(2, (int)($data['noOfPlayers'] ?? 11));
        $runs1 = (int)($scoreboard[0]['totalRunScored'] ?? 0);
        $balls1 = (int)($scoreboard[0]['ballsPlayed'] ?? 0);
        $wickets1 = (int)($scoreboard[0]['wicketFall'] ?? 0);
        $runs2 = (int)($scoreboard[1]['totalRunScored'] ?? 0);
        $balls2 = (int)($scoreboard[1]['ballsPlayed'] ?? 0);
        $wickets2 = (int)($scoreboard[1]['wicketFall'] ?? 0);
        if ($wickets1 >= $players - 1) $balls1 = $quotaBalls;
        if ($wickets2 >= $players - 1) $balls2 = $quotaBalls;
        $table[$team1]['runs_for'] += $runs1;
        $table[$team1]['balls_for'] += $balls1;
        $table[$team1]['runs_against'] += $runs2;
        $table[$team1]['balls_against'] += $balls2;
        $table[$team2]['runs_for'] += $runs2;
        $table[$team2]['balls_for'] += $balls2;
        $table[$team2]['runs_against'] += $runs1;
        $table[$team2]['balls_against'] += $balls1;
    }

    foreach ($table as &$row) {
        $rateFor = $row['balls_for'] > 0 ? $row['runs_for'] / ($row['balls_for'] / 6) : 0;
        $rateAgainst = $row['balls_against'] > 0 ? $row['runs_against'] / ($row['balls_against'] / 6) : 0;
        $row['nrr'] = round($rateFor - $rateAgainst, 3);
    }
    unset($row);

    $sortStandings = function (&$rows) {
        usort($rows, function ($a, $b) {
            if ($a['points'] !== $b['points']) return $b['points'] <=> $a['points'];
            if ($a['nrr'] !== $b['nrr']) return $b['nrr'] <=> $a['nrr'];
            if ($a['won'] !== $b['won']) return $b['won'] <=> $a['won'];
            return strcasecmp($a['team'], $b['team']);
        });
    };
    $overall = array_values($table);
    $sortStandings($overall);
    $byGroup = [];
    foreach ($overall as $row) $byGroup[$row['group']][] = $row;
    foreach ($byGroup as &$groupRows) $sortStandings($groupRows);
    unset($groupRows);

    return ['overall' => $overall, 'groups' => $byGroup];
}

function formatMatchCode($matchId) {
    $id = (int)$matchId;
    return $id > 0 ? ('CD-M' . str_pad((string)$id, 5, '0', STR_PAD_LEFT)) : '';
}

function formatTournamentCode($tournamentId) {
    $id = (int)$tournamentId;
    return $id > 0 ? ('CD-T' . str_pad((string)$id, 4, '0', STR_PAD_LEFT)) : '';
}

function formatPlayerCode($playerId) {
    $id = (int)$playerId;
    return $id > 0 ? ('CD-P' . str_pad((string)$id, 4, '0', STR_PAD_LEFT)) : '';
}

function parsePlayerCricketId($raw) {
    $val = trim((string)$raw);
    if ($val === '') return 0;
    if (preg_match('/^(?:CD-?P)?0*([1-9]\d*)$/i', $val, $m)) {
        return (int)$m[1];
    }
    return 0;
}

function formatTeamCode($teamId) {
    $id = (int)$teamId;
    return $id > 0 ? ('CD-TM' . str_pad((string)$id, 4, '0', STR_PAD_LEFT)) : '';
}

function formatGroundCode($groundId) {
    $id = (int)$groundId;
    return $id > 0 ? ('CD-G' . str_pad((string)$id, 4, '0', STR_PAD_LEFT)) : '';
}

function ensureViewTrackingSchema($pdo) {
    static $done = false;
    if ($done) return;
    $done = true;
    ensureTournamentViewsColumn($pdo);
    $checks = [
        ['matches', 'views'],
        ['users', 'profile_views'],
    ];
    foreach ($checks as [$table, $col]) {
        try {
            $exists = $pdo->query("SHOW COLUMNS FROM `$table` LIKE '$col'")->fetchAll(PDO::FETCH_ASSOC);
            if (empty($exists)) {
                $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` INT UNSIGNED NOT NULL DEFAULT 0");
            }
        } catch (Exception $e) {}
    }
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS live_match_viewers (
            match_id INT NOT NULL,
            viewer_key VARCHAR(64) NOT NULL,
            last_seen INT UNSIGNED NOT NULL,
            PRIMARY KEY (match_id, viewer_key),
            INDEX idx_lmv_last_seen (last_seen)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS entity_view_events (
            entity_type ENUM('match', 'profile', 'tournament') NOT NULL,
            entity_id INT NOT NULL,
            viewer_key VARCHAR(64) NOT NULL,
            last_viewed INT UNSIGNED NOT NULL,
            PRIMARY KEY (entity_type, entity_id, viewer_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e) {}
}

function ensureTournamentViewsColumn($pdo) {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM tournaments LIKE 'views'")->fetchAll(PDO::FETCH_ASSOC);
        if (empty($cols)) {
            $pdo->exec("ALTER TABLE tournaments ADD COLUMN views INT UNSIGNED NOT NULL DEFAULT 0");
        }
    } catch (Exception $e) {
    }
}

function computeTournamentQualityScore($pdo, $tournament, $teams = [], $fixtures = [], $awardsCount = 0, $announcementsCount = 0) {
    $tid = (int)($tournament['id'] ?? 0);
    $views = (int)($tournament['views'] ?? 0);

    // 1. Tournament Views (20%)
    $viewsScore = 0;
    if ($views >= 50) $viewsScore = 20;
    elseif ($views >= 20) $viewsScore = 16;
    elseif ($views >= 10) $viewsScore = 12;
    elseif ($views >= 3) $viewsScore = 8;
    elseif ($views >= 1) $viewsScore = 4;

    // 2. Advance Scheduling (20%)
    $totalFx = count($fixtures);
    $scheduledFx = 0;
    $completedFx = 0;
    $liveFx = 0;
    $officialsFx = 0;
    foreach ($fixtures as $fx) {
        $st = strtolower(trim((string)($fx['status'] ?? '')));
        if ($st === 'completed' || $st === 'finalized') $completedFx++;
        elseif ($st === 'running' || $st === 'live') $liveFx++;
        $hasTime = !empty($fx['start_time']) && $fx['start_time'] !== '0000-00-00 00:00:00';
        $hasVenue = trim((string)($fx['venue'] ?? '')) !== '';
        if ($hasTime || $hasVenue) $scheduledFx++;
        $hasScorer = ((int)($fx['primary_scorer_id'] ?? 0)) > 0;
        $md = is_array($fx['parsed_data'] ?? null) ? $fx['parsed_data'] : (json_decode((string)($fx['match_data'] ?? ''), true) ?: []);
        $hasMatchOfficials = $hasScorer || !empty($md['umpires']) || !empty($md['officials']) || !empty($md['scorer_name']);
        if ($hasMatchOfficials) $officialsFx++;
    }
    $schedulingScore = 0;
    if ($totalFx > 0) {
        $schedRatio = $scheduledFx / $totalFx;
        if ($schedRatio >= 0.75) $schedulingScore = 20;
        elseif ($schedRatio >= 0.4) $schedulingScore = 14;
        else $schedulingScore = 8;
    }

    // 3. Player Experience (20%)
    $approvedTeams = 0;
    foreach ($teams as $tm) {
        $rs = strtolower(trim((string)($tm['registration_status'] ?? $tm['status'] ?? 'approved')));
        if ($rs === 'approved' || $rs === '') $approvedTeams++;
    }
    $expScore = 0;
    if ($completedFx >= 3) $expScore += 12;
    elseif ($completedFx >= 1) $expScore += 8;
    elseif ($approvedTeams >= 2) $expScore += 4;
    if ($approvedTeams >= 4) $expScore += 4;
    elseif ($approvedTeams >= 2) $expScore += 2;
    if ((int)$awardsCount > 0 || !empty($tournament['champion_team_id'])) $expScore += 4;
    $expScore = min(20, $expScore);

    // 4. Match Officials (20%)
    $roleCount = 0;
    if ($tid > 0) {
        try {
            ensureTournamentRolesTable($pdo);
            $rStmt = $pdo->prepare("SELECT COUNT(*) FROM tournament_roles WHERE tournament_id = ? AND (roles LIKE '%admin%' OR roles LIKE '%organizer%' OR roles LIKE '%scorer%' OR roles LIKE '%umpire%')");
            $rStmt->execute([$tid]);
            $roleCount = (int)$rStmt->fetchColumn();
        } catch (Exception $e) {
            $roleCount = 0;
        }
    }
    $officialsScore = 0;
    if ($roleCount >= 2 || ($totalFx > 0 && ($officialsFx / $totalFx) >= 0.5)) $officialsScore = 20;
    elseif ($roleCount >= 1 || $officialsFx > 0) $officialsScore = 12;

    // 5. Live Coverage & Presentation (20%)
    $covScore = 0;
    if (trim((string)($tournament['banner_url'] ?? '')) !== '' || trim((string)($tournament['logo_url'] ?? '')) !== '') $covScore += 6;
    if (trim((string)($tournament['description'] ?? '')) !== '') $covScore += 4;
    if ($liveFx > 0 || $completedFx > 0) $covScore += 6;
    if ((int)$announcementsCount > 0 || trim((string)($tournament['rules'] ?? '')) !== '') $covScore += 4;
    $covScore = min(20, $covScore);

    $totalScore = $viewsScore + $schedulingScore + $expScore + $officialsScore + $covScore;
    return [
        'score' => $totalScore,
        'is_golden_standard' => ($totalScore >= 60),
        'views' => $views,
        'breakdown' => [
            'views' => $viewsScore,
            'scheduling' => $schedulingScore,
            'player_experience' => $expScore,
            'officials' => $officialsScore,
            'coverage' => $covScore
        ]
    ];
}

function enrichMatchIdentity(&$row) {
    $id = (int)($row['id'] ?? $row['dbMatchId'] ?? 0);
    $tid = (int)($row['tournament_id'] ?? 0);
    $mOrder = (int)($row['match_order'] ?? 0);
    $row['match_code'] = formatMatchCode($id);
    $row['tournament_code'] = $tid > 0 ? formatTournamentCode($tid) : '';
    $row['tournament_match_no'] = ($tid > 0 && $mOrder > 0) ? $mOrder : ($tid > 0 ? $id : null);
    $orgName = trim((string)($row['tourn_organizer_name'] ?? ''));
    if ($orgName === '') $orgName = trim((string)($row['creator_name'] ?? ''));
    $row['organizer_name'] = $orgName !== '' ? $orgName : 'Guest';
    $orgEmail = trim((string)($row['tourn_organizer_email'] ?? ''));
    if ($orgEmail === '') $orgEmail = trim((string)($row['creator_email'] ?? ''));
    $row['organizer_email'] = $orgEmail;
    $orgContact = trim((string)($row['tourn_organizer_contact'] ?? ''));
    if ($orgContact === '') $orgContact = trim((string)($row['creator_phone'] ?? ''));
    $row['organizer_contact'] = $orgContact;
    $row['organizer_role'] = trim((string)($row['creator_role'] ?? '')) ?: (!empty($row['created_by']) ? 'user' : 'guest');
    $scName = trim((string)($row['scorer_name'] ?? ''));
    $row['scorer_name'] = $scName !== '' ? $scName : $row['organizer_name'];
}

function advanceTournamentProgression($pdo, $matchId) {
    if (!$matchId) return;
    try {
        $stmt = $pdo->prepare("SELECT id, tournament_id, title, team1, team2, status, winner, stage, round_name, match_order FROM matches WHERE id = ?");
        $stmt->execute([(int)$matchId]);
        $match = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$match || empty($match['tournament_id'])) return;

        $tournamentId = (int)$match['tournament_id'];
        $winner = trim($match['winner'] ?? '');
        $status = $match['status'] ?? '';

        if ($status !== 'completed' || empty($winner) || in_array(strtolower($winner), ['tied', 'abandoned', 'cancelled', 'no result'])) {
            return;
        }

        // Fetch tournament details
        $stmtT = $pdo->prepare("SELECT id, name, format, status FROM tournaments WHERE id = ?");
        $stmtT->execute([$tournamentId]);
        $tournament = $stmtT->fetch(PDO::FETCH_ASSOC);
        if (!$tournament) return;

        $matchOrder = (int)($match['match_order'] ?: 1);
        $roundName = trim($match['round_name'] ?? '');

        // 1. Advance winner to future placeholder matches in this tournament
        $tokens = [
            "Winner of Match #{$matchOrder}",
            "Winner of Match #{$match['id']}",
            "Winner of Match {$matchOrder}",
            "Winner of Match {$match['id']}",
            "Winner Match #{$matchOrder}",
            "Winner Match {$matchOrder}"
        ];
        if (!empty($roundName)) {
            $tokens[] = "Winner of {$roundName}";
            $tokens[] = "Winner {$roundName}";
        }
        $loserTokens = [];
        if (stripos($roundName, 'Qualifier 1') !== false) {
            $tokens[] = 'Winner Q1';
            $loserTokens = ['Loser Q1', 'Loser of Qualifier 1'];
        } elseif (stripos($roundName, 'Eliminator') !== false) {
            $tokens[] = 'Winner Eliminator';
            $loserTokens = ['Loser Eliminator', 'Loser of Eliminator'];
        } elseif (stripos($roundName, 'Qualifier 2') !== false) {
            $tokens[] = 'Winner Q2';
        }
        $loser = strcasecmp(trim($match['team1']), $winner) === 0 ? trim($match['team2']) : trim($match['team1']);

        // Search upcoming matches in this tournament
        $stmtUpcoming = $pdo->prepare("SELECT id, title, team1, team2, match_data FROM matches WHERE tournament_id = ? AND status = 'upcoming'");
        $stmtUpcoming->execute([$tournamentId]);
        $upcomingMatches = $stmtUpcoming->fetchAll(PDO::FETCH_ASSOC);

        foreach ($upcomingMatches as $upm) {
            $t1 = trim($upm['team1']);
            $t2 = trim($upm['team2']);
            $changed = false;

            $resolveSlot = function ($slot) use ($tokens, $loserTokens, $matchOrder, $winner, $loser) {
                foreach ($tokens as $tok) {
                    if (strcasecmp($slot, $tok) === 0 || stripos($slot, "Match #{$matchOrder}") !== false || stripos($slot, "Match {$matchOrder}") !== false) return $winner;
                }
                foreach ($loserTokens as $tok) {
                    if (strcasecmp($slot, $tok) === 0) return $loser;
                }
                return $slot;
            };
            $resolvedT1 = $resolveSlot($t1);
            $resolvedT2 = $resolveSlot($t2);
            if ($resolvedT1 !== $t1) { $t1 = $resolvedT1; $changed = true; }
            if ($resolvedT2 !== $t2) { $t2 = $resolvedT2; $changed = true; }

            if ($changed) {
                $newTitle = $tournament['name'] . ' - ' . $t1 . ' vs ' . $t2;
                $upData = json_decode($upm['match_data'] ?? '{}', true) ?: [];
                $upData['teams'] = [$t1, $t2];
                $upData['title'] = $newTitle;

                $stmtUp = $pdo->prepare("UPDATE matches SET team1 = ?, team2 = ?, title = ?, match_data = ? WHERE id = ?");
                $stmtUp->execute([$t1, $t2, $newTitle, json_encode($upData), $upm['id']]);
            }
        }

        // 2. Check if this match is the Tournament Final
        $isFinal = (strcasecmp(trim($match['stage'] ?? ''), 'Final') === 0) 
                || (stripos($roundName, 'Grand Final') !== false) 
                || (stripos($roundName, 'Final') !== false && stripos($roundName, 'Semi') === false && stripos($roundName, 'Quarter') === false);

        // A tournament should ONLY be marked completed if this match was actually the Final!
        // (Do NOT mark completed just because $remainingMatches === 0, because organizers add fixtures one-by-one)
        if ($isFinal) {
            // Find Champion team ID
            $stmtChamp = $pdo->prepare("SELECT id FROM teams WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1");
            $stmtChamp->execute([$winner]);
            $champId = (int)$stmtChamp->fetchColumn();

            // Find Runner-Up team ID
            $runnerUpName = (strcasecmp($match['team1'], $winner) === 0) ? $match['team2'] : $match['team1'];
            $stmtRunner = $pdo->prepare("SELECT id FROM teams WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1");
            $stmtRunner->execute([$runnerUpName]);
            $runnerUpId = (int)$stmtRunner->fetchColumn();

            // Update tournament as completed
            $stmtTUpdate = $pdo->prepare("UPDATE tournaments SET status = 'completed', champion_team_id = ?, runner_up_team_id = ? WHERE id = ?");
            $stmtTUpdate->execute([$champId ?: null, $runnerUpId ?: null, $tournamentId]);
        }
    } catch (Exception $e) {
        error_log("Error in advanceTournamentProgression: " . $e->getMessage());
    }
}

function formatTeamName($str) {
    if (!is_string($str) || trim($str) === '') return $str;
    return mb_convert_case(trim($str), MB_CASE_TITLE, "UTF-8");
}

function compressBase64Image($base64, $outputFormat = 'webp', $maxDim = 480, $quality = 75) {
    if (empty($base64)) return $base64;
    if (strpos($base64, 'data:') !== 0) {
        return $base64; // Not a base64 data URL (e.g. it's an HTTP URL or local path)
    }

    // Strip data URL prefix (data:image/png;base64, ...)
    if (preg_match('/^data:image\/(\w+);base64,/', $base64, $matches)) {
        $rawBase64 = substr($base64, strpos($base64, ',') + 1);
    } else {
        $rawBase64 = $base64;
    }

    $imgData = base64_decode($rawBase64);
    if ($imgData === false) return $base64; // return original if decode fails

    $src = @imagecreatefromstring($imgData);
    if (!$src) return $base64; // return original if not valid image

    $origW = imagesx($src);
    $origH = imagesy($src);
    $maxDim = max(64, (int)$maxDim);
    $quality = max(40, min(95, (int)$quality));

    // Resize down to target max dimension for fast DB/API payloads
    if ($origW > $maxDim || $origH > $maxDim) {
        if ($origW > $origH) {
            $newW = $maxDim;
            $newH = max(1, (int)round(($origH / $origW) * $maxDim));
        } else {
            $newH = $maxDim;
            $newW = max(1, (int)round(($origW / $origH) * $maxDim));
        }
        $dst = imagecreatetruecolor($newW, $newH);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
        imagedestroy($src);
        $src = $dst;
    }

    ob_start();
    if ($outputFormat !== 'jpeg' && function_exists('imagewebp')) {
        if (function_exists('imagepalettetotruecolor')) @imagepalettetotruecolor($src);
        imagealphablending($src, true);
        imagesavealpha($src, true);
        imagewebp($src, null, $quality);
        $mimeType = 'webp';
    } else {
        imagejpeg($src, null, $quality);
        $mimeType = 'jpeg';
    }
    $compressed = ob_get_clean();
    imagedestroy($src);

    if (!$compressed) return $base64;
    return 'data:image/' . $mimeType . ';base64,' . base64_encode($compressed);
}

if (!function_exists('logAdminAction')) {
    function logAdminAction($pdo, $action, $userId = null) {
        try {
            $stmt = $pdo->prepare("INSERT INTO activity_logs (user_id, action, created_at) VALUES (?, ?, NOW())");
            $stmt->execute([$userId, $action]);
        } catch (Exception $e) {}
    }
}

function ensureNotificationInbox($pdo) {
    cricEnsureNotificationTables($pdo);
}

function addInboxNotifications($pdo, $recipients, $key, $message, $matchId = null, $leaderboard = null, $options = []) {
    if (!$recipients) return;
    $opts = is_array($options) ? $options : [];
    $opts['match_id'] = $matchId;
    $opts['leaderboard'] = $leaderboard;
    cricNotifyInbox($pdo, $recipients, $key, $message, $opts);
}

function syncPendingTeamJoinAlerts($pdo, $recipientId = null, $teamId = null, $playerId = null, $restore = false) {
    ensureNotificationInbox($pdo);
    $key = "CONCAT('team_join:', t.id, ':', pending.player_id)";
    $params = $recipientId !== null ? [$recipientId] : [$teamId, $playerId];
    $restore = $restore || $recipientId !== null;
    $existingAlert = $restore
        ? "LEFT JOIN user_notifications old ON old.user_id = manager.id AND old.event_key = $key" : '';
    $scope = $recipientId !== null ? 'manager.id = ?' : 't.id = ? AND pending.player_id = ?';
    if ($restore) $scope .= ' AND old.id IS NULL';
    $duplicate = $restore ? 'event_key = VALUES(event_key)'
        : 'message = VALUES(message), read_at = NULL, created_at = CURRENT_TIMESTAMP';
    $stmt = $pdo->prepare("INSERT INTO user_notifications (user_id, event_key, message)
        SELECT manager.id, $key, CONCAT(player.name, ' requested to join ', t.name, '.')
        FROM team_join_requests pending
        JOIN teams t ON t.id = pending.team_id
        JOIN users player ON player.id = pending.player_id
        JOIN users manager ON manager.id = t.owner_id OR EXISTS (
            SELECT 1 FROM team_players members WHERE members.team_id = t.id AND members.player_id = manager.id
            AND members.status = 'approved' AND members.is_captain = 1
        )
        $existingAlert
        WHERE pending.status = 'pending' AND t.status = 'active' AND manager.status = 'active'
            AND manager.id <> pending.player_id AND ($scope)
        ON DUPLICATE KEY UPDATE $duplicate");
    $stmt->execute($params);
}

function canManageTeamJoinRequests($pdo, $teamId) {
    $userId = (int)($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) return false;
    $stmt = $pdo->prepare("SELECT 1 FROM teams t JOIN users u ON u.id = ? AND u.status = 'active'
        WHERE t.id = ? AND t.status = 'active' AND (t.owner_id = u.id OR EXISTS (
            SELECT 1 FROM team_players tp WHERE tp.team_id = t.id AND tp.player_id = u.id
            AND tp.status = 'approved' AND tp.is_captain = 1
        ))");
    $stmt->execute([$userId, $teamId]);
    return (bool)$stmt->fetchColumn();
}

function syncPendingTeamJoinReceipt($pdo, $playerId, $teamId = null) {
    ensureNotificationInbox($pdo);
    $scope = $teamId === null ? '' : ' AND t.id = ?';
    $duplicate = $teamId === null ? 'event_key = VALUES(event_key)'
        : 'message = VALUES(message), read_at = NULL, created_at = CURRENT_TIMESTAMP';
    $stmt = $pdo->prepare("INSERT INTO user_notifications (user_id, event_key, message)
        SELECT pending.player_id, CONCAT('team_join_sent:', t.id), CONCAT('Your request to join ', t.name, ' was sent.')
        FROM team_join_requests pending JOIN teams t ON t.id = pending.team_id
        WHERE pending.player_id = ? AND pending.status = 'pending' $scope
        ON DUPLICATE KEY UPDATE $duplicate");
    $stmt->execute($teamId === null ? [$playerId] : [$playerId, $teamId]);
}

function getMatchLineupPlayers($pdo, $match, $data) {
    $players = [];
    foreach ([0 => 'team1', 1 => 'team2'] as $index => $field) {
        $team = $data['teamLineUp'][$index] ?? [];
        if (!is_array($team) || !$team) continue;
        $roster = null;
        foreach ($team as $player) {
            if (is_string($player)) $player = ['name' => $player];
            if (!is_array($player) || !empty($player['isTemp'])) continue;
            $id = (int)($player['player_id'] ?? 0) ?: (int)($player['id'] ?? 0);
            $name = mb_strtolower(trim((string)($player['name'] ?? $player['playerName'] ?? '')), 'UTF-8');
            if ($id <= 0 && $name !== '') {
                if ($roster === null) {
                    $roster = [];
                    $teamId = (int)($data['teamIds'][$index] ?? 0);
                    $scope = $teamId > 0 ? 't.id = ?' : 'LOWER(TRIM(t.name)) = LOWER(TRIM(?))';
                    $stmt = $pdo->prepare("SELECT DISTINCT t.id AS team_id, u.id, u.name FROM teams t
                        JOIN team_players tp ON tp.team_id = t.id AND tp.status = 'approved'
                        JOIN users u ON u.id = tp.player_id WHERE $scope");
                    $stmt->execute([$teamId > 0 ? $teamId : ($match[$field] ?? '')]);
                    $members = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    if (count(array_unique(array_column($members, 'team_id'))) === 1) {
                        foreach ($members as $member) {
                            $key = mb_strtolower(trim($member['name']), 'UTF-8');
                            $roster[$key][] = (int)$member['id'];
                        }
                    }
                }
                if (count($roster[$name] ?? []) === 1) $id = $roster[$name][0];
            }
            if ($id > 0) $players[$id] = $player;
        }
    }
    return $players;
}

function getMatchInboxAudience($pdo, $match, $data) {
    $players = getMatchLineupPlayers($pdo, $match, $data);
    $recipients = array_keys($players);
    foreach (['created_by', 'primary_scorer_id', 'tournament_created_by', 'umpire_user_id'] as $field) {
        if ((int)($match[$field] ?? 0) > 0) $recipients[] = (int)$match[$field];
    }
    $rawAssistants = (string)($match['assistant_scorer_ids'] ?? '');
    $assistantIds = json_decode($rawAssistants, true);
    foreach (is_array($assistantIds) ? $assistantIds : explode(',', $rawAssistants) as $id) {
        if ((int)$id > 0) $recipients[] = (int)$id;
    }
    $teamIds = array_values(array_filter(array_map('intval', (array)($data['teamIds'] ?? [])), fn($id) => $id > 0));
    $teamFilter = $teamIds ? 't.id IN (' . implode(',', array_fill(0, count($teamIds), '?')) . ')'
        : 'LOWER(TRIM(t.name)) IN (LOWER(TRIM(?)), LOWER(TRIM(?)))';
    $members = $pdo->prepare("SELECT t.owner_id, tp.player_id FROM teams t
        LEFT JOIN team_players tp ON tp.team_id = t.id AND tp.status = 'approved' WHERE $teamFilter");
    $members->execute($teamIds ?: [$match['team1'], $match['team2']]);
    while ($row = $members->fetch(PDO::FETCH_ASSOC)) {
        if ((int)$row['owner_id'] > 0) $recipients[] = (int)$row['owner_id'];
        if ((int)$row['player_id'] > 0) $recipients[] = (int)$row['player_id'];
    }
    $followers = [];
    if ($players) {
        $placeholders = implode(',', array_fill(0, count($players), '?'));
        $stmt = $pdo->prepare("SELECT follower_id, following_id FROM user_followers WHERE following_id IN ($placeholders)");
        $stmt->execute(array_keys($players));
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $followers[$row['following_id']][] = (int)$row['follower_id'];
            $recipients[] = (int)$row['follower_id'];
        }
    }
    return [array_unique($recipients), $players, $followers];
}

function getHomeMatchContactContext($players, $userId, $following) {
    $followedNames = $lineupNames = [];
    foreach ($players as $id => $player) {
        if ((int)$id === $userId) continue;
        $name = trim((string)($player['name'] ?? $player['playerName'] ?? ''));
        if ($name === '') continue;
        $lineupNames[] = $name;
        if (isset($following[$id])) $followedNames[] = $name;
    }
    $uniqueNames = array_values(array_unique($followedNames ?: $lineupNames));
    return [
        'you_playing' => isset($players[$userId]),
        'followed' => (bool)array_intersect_key($players, $following),
        'players' => $uniqueNames,
        'total_players' => count($uniqueNames)
    ];
}

function getHomeLatestContactResult($pdo, $userId, $following) {
    $recent = $pdo->query("SELECT m.id, m.team1, m.team2, m.match_data, m.tournament_id,
        (t.privacy = 'public' AND t.is_archived = 0) AS public_tournament
        FROM matches m LEFT JOIN tournaments t ON t.id = m.tournament_id
        WHERE m.status IN ('completed', 'finalized') ORDER BY m.updated_at DESC, m.id DESC");
    while ($match = $recent->fetch(PDO::FETCH_ASSOC)) {
        $data = json_decode($match['match_data'] ?? '', true) ?: [];
        $players = getMatchLineupPlayers($pdo, $match, $data);
        $context = getHomeMatchContactContext($players, $userId, $following);
        if ($context['you_playing'] || ($context['followed'] && (!$match['tournament_id'] || $match['public_tournament']))) {
            $recent->closeCursor();
            return [(int)$match['id'], $context];
        }
    }
    return [0, []];
}

function getHomeNearbyLiveMatchIds($pdo, $userId) {
    $profile = $pdo->prepare('SELECT city FROM users WHERE id = ?');
    $profile->execute([$userId]);
    $city = trim((string)$profile->fetchColumn());
    if ($city === '') return [];

    $matches = $pdo->prepare("SELECT m.id FROM matches m
        LEFT JOIN grounds g ON g.id = m.ground_id
        LEFT JOIN tournaments t ON t.id = m.tournament_id
        WHERE m.status = 'running' AND m.is_finalized = 0
        AND (m.tournament_id IS NULL OR (t.privacy = 'public' AND t.is_archived = 0 AND t.status <> 'draft'))
        AND (LOWER(COALESCE(NULLIF(TRIM(g.city), ''), NULLIF(TRIM(t.city), ''))) = LOWER(?)
            OR (NULLIF(TRIM(g.city), '') IS NULL AND NULLIF(TRIM(t.city), '') IS NULL AND EXISTS (
                SELECT 1 FROM grounds venue WHERE venue.status = 'approved'
                AND LOWER(TRIM(venue.name)) = LOWER(TRIM(m.venue)) AND LOWER(TRIM(venue.city)) = LOWER(?)
            )))");
    $matches->execute([$city, $city]);
    return array_fill_keys($matches->fetchAll(PDO::FETCH_COLUMN), true);
}

function matchHasStartedScoring($data) {
    $striker = trim((string)($data['onStrikeBatsman'] ?? ''));
    $nonStriker = trim((string)($data['nonStrikeBatsman'] ?? ''));
    $bowler = trim((string)($data['onStrikeBowler'] ?? ''));
    if ($striker !== '' && $nonStriker !== '' && strcasecmp($striker, $nonStriker) !== 0 && $bowler !== ''
        && !empty($data['teamLineUp'][0]) && !empty($data['teamLineUp'][1])) return true;

    foreach ([0, 1] as $index) {
        $score = $data['teamScoreboard'][$index] ?? [];
        if (!empty($score['ballsPlayed']) || !empty($score['totalRunScored']) || !empty($score['wicketFall'])) return true;
    }
    return false;
}

function getLiveMatchInboxMessages($title, $players, $followers) {
    $namesByFollower = [];
    foreach ($players as $id => $player) {
        $name = trim((string)($player['name'] ?? $player['playerName'] ?? ''));
        if ($name === '') continue;
        foreach ($followers[$id] ?? [] as $followerId) {
            $namesByFollower[$followerId][$name] = $name;
        }
    }
    $messages = [];
    foreach ($namesByFollower as $followerId => $names) {
        $firstTwo = array_slice(array_values($names), 0, 2);
        $playing = implode(' and ', $firstTwo);
        if (count($names) > 2) $playing .= ' and ' . (count($names) - 2) . ' more';
        $messages[$followerId] = $playing . (count($names) === 1 ? ' is' : ' are') . " playing. $title is live.";
    }
    return $messages;
}

function notifyMatchInbox($pdo, $matchId, $data, $status, $updatedStats = false) {
    try {
        $matchStmt = $pdo->prepare("SELECT m.team1, m.team2, m.created_by, m.primary_scorer_id, m.assistant_scorer_ids, m.umpire_user_id,
            t.created_by AS tournament_created_by FROM matches m LEFT JOIN tournaments t ON t.id = m.tournament_id WHERE m.id = ?");
        $matchStmt->execute([$matchId]);
        $match = $matchStmt->fetch(PDO::FETCH_ASSOC);
        if (!$match) return;
        [$recipients, $players, $followers] = getMatchInboxAudience($pdo, $match, $data);
        $title = $match['team1'] . ' vs ' . $match['team2'];
        if ($status === 'running') {
            $personal = getLiveMatchInboxMessages($title, $players, $followers);
            addInboxNotifications($pdo, array_diff($recipients, array_keys($personal)), "match:$matchId:$status", "$title is live.", $matchId);
            foreach ($personal as $recipient => $message) {
                addInboxNotifications($pdo, [$recipient], "match:$matchId:$status", $message, $matchId, null, ['pref_key' => 'conn_followed']);
            }
        } else {
            $message = trim((string)($data['verdict'] ?? '')) ?: "$title has ended.";
            $directParticipants = array_keys($players);
            foreach (['created_by', 'primary_scorer_id', 'tournament_created_by', 'umpire_user_id'] as $f) {
                if ((int)($match[$f] ?? 0) > 0) $directParticipants[] = (int)$match[$f];
            }
            $directParticipants = array_values(array_unique($directParticipants));
            $teamFollowAudience = array_values(array_diff($recipients, $directParticipants));
            if ($directParticipants) {
                addInboxNotifications($pdo, $directParticipants, "match:$matchId:$status", $message, $matchId);
            }
            if ($teamFollowAudience) {
                addInboxNotifications($pdo, $teamFollowAudience, "match:$matchId:$status", $message, $matchId, null, ['pref_key' => 'conn_team_follow']);
            }
        }

        if ($status === 'running' || $updatedStats) {
            foreach ($players as $id => $player) {
                $runs = (int)($player['runScored'] ?? 0);
                $wickets = (int)($player['wicketTaken'] ?? 0);
                if ($runs < 50 && $wickets < 5) continue;
                $name = trim((string)($player['playerName'] ?? $player['name'] ?? 'A player you follow'));
                if ($runs >= 100) {
                    addInboxNotifications($pdo, [(int)$id], "milestone_100:$matchId:$id", "Century! You scored $runs runs in $title.", $matchId);
                    addInboxNotifications($pdo, $followers[$id] ?? [], "performance_100:$matchId:$id", "$name scored a century ($runs runs) in $title!", $matchId, null, ['pref_key' => 'conn_followed']);
                } elseif ($runs >= 50) {
                    addInboxNotifications($pdo, [(int)$id], "milestone_50:$matchId:$id", "Fifty! You reached $runs runs in $title.", $matchId);
                    addInboxNotifications($pdo, $followers[$id] ?? [], "performance:$matchId:$id", "$name scored $runs runs in $title.", $matchId, null, ['pref_key' => 'conn_followed']);
                }
                if ($wickets >= 5) {
                    addInboxNotifications($pdo, [(int)$id], "milestone_5w:$matchId:$id", "5-wicket haul! You took $wickets wickets in $title.", $matchId);
                    addInboxNotifications($pdo, $followers[$id] ?? [], "performance_5w:$matchId:$id", "$name took $wickets wickets in $title!", $matchId, null, ['pref_key' => 'conn_followed']);
                }
            }
        }

        if (!$updatedStats) return;

        foreach (['runs' => 'bat_runs', 'wickets' => 'bowl_wickets'] as $type => $column) {
            $leaders = $pdo->query("SELECT id FROM users WHERE status = 'active' AND $column > 0 ORDER BY $column DESC, id ASC LIMIT 3");
            foreach ($leaders->fetchAll(PDO::FETCH_COLUMN) as $id) {
                if (empty($players[$id][$type === 'runs' ? 'runScored' : 'wicketTaken'])) continue;
                addInboxNotifications($pdo, [(int)$id], "leaderboard:$type", "You reached the Top 3 for $type.", null, $type);
            }
        }
    } catch (PDOException $e) {
        error_log('Match notification write failed: ' . $e->getMessage());
    }
}

function restoreLiveMatchAlerts($pdo, $userId) {
    $stmt = $pdo->prepare("SELECT m.id, m.team1, m.team2, m.created_by, m.primary_scorer_id, m.assistant_scorer_ids, m.umpire_user_id,
        m.match_data, t.created_by AS tournament_created_by FROM matches m
        LEFT JOIN tournaments t ON t.id = m.tournament_id
        WHERE m.status = 'running' AND m.is_finalized = 0 AND NOT EXISTS (SELECT 1 FROM user_notifications n
            WHERE n.user_id = ? AND n.event_key = CONCAT('match:', m.id, ':running'))");
    $stmt->execute([$userId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $match) {
        $data = json_decode($match['match_data'] ?? '', true) ?: [];
        if (!matchHasStartedScoring($data)) continue;
        [$recipients, $players, $followers] = getMatchInboxAudience($pdo, $match, $data);
        if (in_array($userId, $recipients, true)) {
            $title = $match['team1'] . ' vs ' . $match['team2'];
            $personal = getLiveMatchInboxMessages($title, $players, $followers);
            addInboxNotifications($pdo, [$userId], 'match:' . $match['id'] . ':running', $personal[$userId] ?? "$title is live.", (int)$match['id']);
        }
    }
}

function getNotificationProfiles($pdo, $notifications, $userId) {
    $matchIds = array_values(array_unique(array_filter(array_map('intval', array_column($notifications, 'match_id')))));
    $matches = $teamsByName = $teamsById = $matchProfiles = $playerIds = $playerProfiles = [];
    $nameKey = fn($name) => mb_strtolower(trim((string)$name), 'UTF-8');
    if ($matchIds) {
        $placeholders = implode(',', array_fill(0, count($matchIds), '?'));
        $stmt = $pdo->prepare("SELECT id, team1, team2, winner, match_data FROM matches WHERE id IN ($placeholders)");
        $stmt->execute($matchIds);
        $names = $teamIds = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $match) {
            $data = json_decode($match['match_data'] ?? '', true) ?: [];
            $matches[$match['id']] = [$match, $data];
            foreach (['team1', 'team2'] as $index => $field) {
                $teamId = (int)($data['teamIds'][$index] ?? 0);
                if ($teamId > 0) $teamIds[$teamId] = $teamId;
                else if ($nameKey($match[$field]) !== '') $names[$nameKey($match[$field])] = $nameKey($match[$field]);
            }
        }
        $where = [];
        if ($teamIds) $where[] = 'id IN (' . implode(',', array_fill(0, count($teamIds), '?')) . ')';
        if ($names) $where[] = 'LOWER(TRIM(name)) IN (' . implode(',', array_fill(0, count($names), '?')) . ')';
        if ($where) {
            $stmt = $pdo->prepare('SELECT id, name, logo FROM teams WHERE ' . implode(' OR ', $where));
            $stmt->execute(array_merge(array_values($teamIds), array_values($names)));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $team) {
                $teamsById[$team['id']] = $team;
                $teamsByName[$nameKey($team['name'])][] = $team;
            }
        }
        foreach ($matches as $matchId => [$match, $data]) {
            $matchProfiles[$matchId] = ['teams' => [], 'winner_id' => null];
            foreach (['team1', 'team2'] as $index => $field) {
                $teamId = (int)($data['teamIds'][$index] ?? 0);
                $candidates = $teamsByName[$nameKey($match[$field])] ?? [];
                $team = $teamId > 0 ? ($teamsById[$teamId] ?? null) : (count($candidates) === 1 ? $candidates[0] : null);
                if (!$team) continue;
                $matchProfiles[$matchId]['teams'][$team['id']] = $team;
                if ($nameKey($match[$field]) === $nameKey($match['winner'])) $matchProfiles[$matchId]['winner_id'] = $team['id'];
            }
            $matchProfiles[$matchId]['teams'] = array_values($matchProfiles[$matchId]['teams']);
        }
    }
    $following = null;
    $notificationPlayers = [];
    foreach ($notifications as $item) {
        $playerId = (int)($item['request_player_id'] ?? 0);
        if (!$playerId && preg_match('/^performance:\d+:(\d+)$/D', $item['event_key'], $parts)) {
            $playerId = (int)$parts[1];
        }
        if (!$playerId && isset($matches[$item['match_id']]) && preg_match('/^match:\d+:running$/D', $item['event_key'])
            && preg_match('/^(.+) is playing\. /u', $item['message'], $parts)) {
            if ($following === null) {
                $stmt = $pdo->prepare('SELECT following_id FROM user_followers WHERE follower_id = ?');
                $stmt->execute([$userId]);
                $following = array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
            }
            [$match, $data] = $matches[$item['match_id']];
            $candidates = [];
            if ($following) {
                foreach (getMatchLineupPlayers($pdo, $match, $data) as $id => $player) {
                    if (isset($following[$id]) && $nameKey($player['name'] ?? $player['playerName'] ?? '') === $nameKey($parts[1])) {
                        $candidates[] = $id;
                    }
                }
            }
            if (count($candidates) === 1) $playerId = $candidates[0];
        }
        if ($playerId > 0) {
            $playerIds[$playerId] = $playerId;
            $notificationPlayers[$item['id']] = $playerId;
        }
    }
    if ($playerIds) {
        $placeholders = implode(',', array_fill(0, count($playerIds), '?'));
        $stmt = $pdo->prepare("SELECT id, name, profile_image FROM users WHERE status = 'active' AND id IN ($placeholders)");
        $stmt->execute(array_values($playerIds));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $player) $playerProfiles[$player['id']] = $player;
    }
    return [
        'match_profiles' => (object)$matchProfiles,
        'notification_players' => (object)array_intersect($notificationPlayers, array_keys($playerProfiles)),
        'player_profiles' => (object)$playerProfiles,
    ];
}

$action = isset($_GET['action']) ? $_GET['action'] : '';
// Legacy clients must use the same server-side OTP verification as the new login.
if (in_array($action, ['send_otp', 'verify_otp', 'register', 'verify_otp_and_link'], true)) {
    require __DIR__ . '/auth.php';
    exit;
}

// Release session file lock early for read/sync endpoints so viewer polls never block scorer saves
if (session_status() === PHP_SESSION_ACTIVE && in_array($action, [
    'live_feed', 'list', 'load', 'save', 'finalize_match',
    'get_player_matches', 'get_team_logos', 'my_streamable_matches',
    'notification_list', 'notification_settings_get', 'tournaments', 'get_tournaments', 'list_tournaments'
], true)) {
    session_write_close();
}

switch ($action) {
    case 'home_promotions':
    case 'promotion_click':
        $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        $active = "status='active' AND (start_date IS NULL OR start_date<=?) AND (end_date IS NULL OR end_date>=?)";
        $bCfg = function_exists('cricGetSystemSettingsMap')
            ? cricGetSystemSettingsMap($pdo, function_exists('cricDefaultPromoAnnSettings') ? cricDefaultPromoAnnSettings() : [])
            : [];
        $bEnabled = ($bCfg['banners_enabled'] ?? 'true') !== 'false';
        $bMax = max(1, min(20, (int)($bCfg['banners_max_count'] ?? 10)));
        $bAutoplay = max(0, min(60, (int)($bCfg['banners_autoplay_seconds'] ?? 5)));
        $bArrows = ($bCfg['banners_show_arrows'] ?? 'true') !== 'false';
        $bTrack = ($bCfg['banners_track_clicks'] ?? 'true') !== 'false';
        try {
            if ($action === 'promotion_click') {
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); break; }
                if ($bTrack) {
                    $stmt = $pdo->prepare("UPDATE banners SET clicks=clicks+1 WHERE id=? AND $active");
                    $stmt->execute([(int)($_GET['id'] ?? 0),$today,$today]);
                }
                echo json_encode(['status'=>'success']);
            } else {
                $rows = [];
                if ($bEnabled) {
                    $stmt = $pdo->prepare("SELECT id,title,image_url,link FROM banners WHERE $active ORDER BY priority DESC,id DESC LIMIT $bMax");
                    $stmt->execute([$today,$today]);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                }
                echo json_encode([
                    'status'=>'success',
                    'data'=>$rows,
                    'settings'=>[
                        'banners_enabled' => $bEnabled,
                        'banners_max_count' => $bMax,
                        'banners_autoplay_seconds' => $bAutoplay,
                        'banners_show_arrows' => $bArrows,
                        'banners_track_clicks' => $bTrack
                    ]
                ],JSON_UNESCAPED_SLASHES);
            }
        } catch (PDOException $e) {
            echo json_encode(['status'=>'error','message'=>'Promotions unavailable.']);
        }
        break;

    case 'active_announcements':
        try {
            if (function_exists('cricEnsureAnnouncementExtraCols')) cricEnsureAnnouncementExtraCols($pdo);
            $aCfg = function_exists('cricGetSystemSettingsMap')
                ? cricGetSystemSettingsMap($pdo, function_exists('cricDefaultPromoAnnSettings') ? cricDefaultPromoAnnSettings() : [])
                : [];
            $aEnabled = ($aCfg['announcements_enabled'] ?? 'true') !== 'false';
            $aShowHome = ($aCfg['announcements_show_home'] ?? 'true') !== 'false';
            $aStyle = in_array($aCfg['announcements_display_style'] ?? 'banner', ['banner', 'card', 'ticker'], true)
                ? $aCfg['announcements_display_style'] : 'banner';
            $aDismiss = ($aCfg['announcements_dismissible'] ?? 'true') !== 'false';
            $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            $sessRole = strtolower(trim((string)($_SESSION['role'] ?? 'all')));
            $rows = [];
            if ($aEnabled && $aShowHome) {
                $roleCond = ($sessRole !== '' && $sessRole !== 'all')
                    ? "(target_role = 'all' OR LOWER(target_role) = ?)"
                    : "target_role = 'all'";
                $sql = "SELECT id, title, content, target_role, tone, pinned, cta_link, start_date, end_date, created_at
                    FROM announcements
                    WHERE status = 'active'
                      AND (start_date IS NULL OR start_date <= ?)
                      AND (end_date IS NULL OR end_date >= ?)
                      AND $roleCond
                    ORDER BY pinned DESC, id DESC LIMIT 10";
                $st = $pdo->prepare($sql);
                $params = ($sessRole !== '' && $sessRole !== 'all') ? [$today, $today, $sessRole] : [$today, $today];
                $st->execute($params);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            }
            echo json_encode([
                'status' => 'success',
                'data' => $rows,
                'settings' => [
                    'announcements_enabled' => $aEnabled,
                    'announcements_show_home' => $aShowHome,
                    'announcements_display_style' => $aStyle,
                    'announcements_dismissible' => $aDismiss
                ]
            ]);
        } catch (Throwable $e) {
            echo json_encode(['status' => 'error', 'message' => 'Announcements unavailable.']);
        }
        break;

    case 'get_poster_templates':
        try {
            if (function_exists('cricEnsurePosterTemplatesTable')) cricEnsurePosterTemplatesTable($pdo);
            $pType = strtolower(trim((string)($_GET['type'] ?? '')));
            $cfg = function_exists('cricGetSystemSettingsMap')
                ? cricGetSystemSettingsMap($pdo, function_exists('cricDefaultPromoAnnSettings') ? cricDefaultPromoAnnSettings() : [])
                : [];
            $customOnly = ($cfg['posters_custom_only'] ?? 'false') === 'true';
            if (in_array($pType, ['mvp', 'team', 'match'], true)) {
                $st = $pdo->prepare("SELECT id,poster_type,name,preset_key,bg_image_url,overlay_image_url,layout_json,priority FROM `poster_templates` WHERE status='active' AND poster_type=? ORDER BY priority DESC, id DESC");
                $st->execute([$pType]);
            } else {
                $st = $pdo->query("SELECT id,poster_type,name,preset_key,bg_image_url,overlay_image_url,layout_json,priority FROM `poster_templates` WHERE status='active' ORDER BY priority DESC, id DESC");
            }
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(['status' => 'success', 'custom_only' => $customOnly, 'data' => $rows], JSON_UNESCAPED_SLASHES);
        } catch (Throwable $e) {
            echo json_encode(['status' => 'success', 'custom_only' => false, 'data' => []]);
        }
        break;

    case 'list_cricket_roles':
    case 'search_cricket_roles':
    case 'submit_cricket_role':
    case 'pending_cricket_roles':
    case 'review_cricket_role':
        require __DIR__ . '/cricket-roles-api.php';
        break;

    case 'list_official_opportunities':
    case 'create_official_opportunity':
    case 'apply_official_opportunity':
    case 'get_opportunity_applications':
    case 'decide_official_application':
    case 'close_official_opportunity':
        require __DIR__ . '/official-opportunities-api.php';
        break;

    case 'notification_list':
    case 'notification_read':
    case 'notification_dismiss':
    case 'notification_settings_get':
    case 'notification_settings_save':
        header('Cache-Control: no-store');
        $authUser = requireAuthenticatedUser($pdo);
        try {
            ensureNotificationInbox($pdo);
            $userId = (int)$authUser['id'];
            if ($action === 'notification_settings_get') {
                echo json_encode(['status' => 'success', 'data' => cricGetNotificationSettings($pdo, $userId)]);
                break;
            }
            if ($action === 'notification_settings_save') {
                if ($_SERVER['REQUEST_METHOD'] !== 'POST' || strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
                    http_response_code(415);
                    echo json_encode(['status' => 'error']);
                    break;
                }
                $input = json_decode(file_get_contents('php://input'), true) ?: [];
                $saved = cricSaveNotificationSettings($pdo, $userId, $input);
                echo json_encode(['status' => 'success', 'data' => $saved]);
                break;
            }
            if ($action === 'notification_list') {
                syncPendingTeamJoinAlerts($pdo, $userId);
                syncPendingTeamJoinReceipt($pdo, $userId);
                restoreLiveMatchAlerts($pdo, $userId);
            }
            if ($action === 'notification_dismiss') {
                if ($_SERVER['REQUEST_METHOD'] !== 'POST' || strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
                    http_response_code(415);
                    echo json_encode(['status' => 'error']);
                    break;
                }
                $input = json_decode(file_get_contents('php://input'), true);
                $id = (int)($input['id'] ?? 0);
                if ($id <= 0) {
                    http_response_code(400);
                    echo json_encode(['status' => 'error']);
                    break;
                }
                $stmt = $pdo->prepare("DELETE FROM user_notifications WHERE id = ? AND user_id = ?");
                $stmt->execute([$id, $userId]);
            }
            if ($action === 'notification_read') {
                if ($_SERVER['REQUEST_METHOD'] !== 'POST' || strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
                    http_response_code(415);
                    echo json_encode(['status' => 'error']);
                    break;
                }
                $input = json_decode(file_get_contents('php://input'), true);
                $id = (int)($input['id'] ?? 0);
                $all = ($input['all'] ?? false) === true;
                $unreadFlag = !empty($input['unread']);
                if (!$all && $id <= 0) {
                    http_response_code(400);
                    echo json_encode(['status' => 'error']);
                    break;
                }
                if (!$all && $unreadFlag) {
                    $stmt = $pdo->prepare("UPDATE user_notifications SET read_at = NULL WHERE user_id = ? AND id = ?");
                    $stmt->execute([$userId, $id]);
                } else {
                    $stmt = $pdo->prepare("UPDATE user_notifications SET read_at = CURRENT_TIMESTAMP
                        WHERE user_id = ? AND read_at IS NULL" . ($all ? '' : ' AND id = ?'));
                    $stmt->execute($all ? [$userId] : [$userId, $id]);
                }
            }
            $count = $pdo->prepare("SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND read_at IS NULL");
            $count->execute([$userId]);
            $items = $pdo->prepare("SELECT id, message, match_id, leaderboard, meta_json, created_at, read_at, event_key,
                SUBSTRING_INDEX(event_key, ':', 1) AS notif_kind,
                CASE WHEN SUBSTRING_INDEX(event_key, ':', 1) IN ('team_join', 'team_join_sent', 'team_join_result', 'team_added', 'team_squad_add')
                    THEN CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(event_key, ':', 2), ':', -1) AS UNSIGNED) END AS team_id,
                CASE WHEN LEFT(event_key, 10) = 'team_join:' THEN CAST(SUBSTRING_INDEX(event_key, ':', -1) AS UNSIGNED) END AS request_player_id,
                CASE WHEN SUBSTRING_INDEX(event_key, ':', 1) IN ('opp_new', 'opp_apply', 'opp_decision')
                    THEN CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(event_key, ':', 2), ':', -1) AS UNSIGNED) END AS opportunity_id,
                CASE WHEN SUBSTRING_INDEX(event_key, ':', 1) = 'ground_added'
                    THEN CAST(SUBSTRING_INDEX(event_key, ':', -1) AS UNSIGNED) END AS ground_id,
                CASE WHEN SUBSTRING_INDEX(event_key, ':', 1) = 'follow'
                    THEN CAST(SUBSTRING_INDEX(event_key, ':', -1) AS UNSIGNED) END AS profile_user_id
                FROM user_notifications WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 50");
            $items->execute([$userId]);
            $notifications = $items->fetchAll(PDO::FETCH_ASSOC);
            $response = ['status' => 'success', 'unread' => (int)$count->fetchColumn(), 'data' => $notifications];
            if (($_GET['include_team_logos'] ?? '') === '1') {
                $teamIds = array_values(array_unique(array_filter(array_column($notifications, 'team_id'))));
                $logos = [];
                if ($teamIds) {
                    $placeholders = implode(', ', array_fill(0, count($teamIds), '?'));
                    $teamLogos = $pdo->prepare("SELECT id, logo FROM teams WHERE id IN ($placeholders) AND logo <> ''");
                    $teamLogos->execute($teamIds);
                    $logos = $teamLogos->fetchAll(PDO::FETCH_KEY_PAIR);
                }
                $response['team_logos'] = (object)$logos;
                $response += getNotificationProfiles($pdo, $notifications, $userId);
            }
            foreach ($response['data'] as &$notification) {
                $meta = !empty($notification['meta_json']) ? json_decode((string)$notification['meta_json'], true) : null;
                if (is_array($meta)) {
                    foreach (['team_id', 'tournament_id', 'tournament_tab', 'ground_id', 'community_tab', 'profile_user_id', 'official_role', 'challenge_id', 'match_tab', 'post_id'] as $mk) {
                        if (isset($meta[$mk]) && $meta[$mk] !== '' && $meta[$mk] !== null) {
                            $notification[$mk] = $meta[$mk];
                        }
                    }
                }
                unset($notification['meta_json'], $notification['event_key']);
            }
            unset($notification);
            echo json_encode($response);
        } catch (PDOException $e) {
            error_log('Notification inbox failed: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => 'Notifications unavailable']);
        }
        break;

    case 'session_check':
        $su = getAuthenticatedSessionUser($pdo);
        echo json_encode([
            'status' => 'success',
            'user' => $su ? ['id' => (int)$su['id'], 'name' => (string)$su['name'], 'role' => (string)($su['role'] ?? 'user')] : null
        ]);
        break;

    case 'logout':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
            http_response_code(415);
            echo json_encode(['status' => 'error']);
            break;
        }
        $_SESSION = [];
        session_regenerate_id(true);
        echo json_encode(['status' => 'success']);
        break;

    case 'send_otp':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $mobile = isset($data['mobile']) ? trim($data['mobile']) : '';
            if (empty($mobile)) {
                echo json_encode(["status" => "error", "message" => "Mobile number is required"]);
                exit();
            }
            // Mock OTP send success
            echo json_encode(["status" => "success", "message" => "OTP sent successfully to " . $mobile]);
        } catch (Exception $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'create_player':
        try {
            $authUser = requireAuthenticatedUser($pdo, 'Please login to add a player.');
            $json = file_get_contents("php://input");
            $data = json_decode($json, true) ?: [];
            $mobile = preg_replace('/\D/', '', trim((string)($data['mobile'] ?? '')));
            if (strlen($mobile) === 12 && strpos($mobile, '91') === 0) $mobile = substr($mobile, 2);
            $name = formatTeamName(trim((string)($data['name'] ?? '')));
            $city = trim((string)($data['city'] ?? ''));
            $role = trim((string)($data['role'] ?? 'All Rounder')) ?: 'All Rounder';

            if (!preg_match('/^\d{10}$/', $mobile) || $name === '') {
                echo json_encode(["status" => "error", "message" => "Valid 10-digit mobile number and player name are required."]);
                exit();
            }

            // Match existing account by 10-digit or +91 mobile number (promote guest -> user cleanly)
            $stmt = $pdo->prepare("SELECT id, name, role, cricket_role FROM users WHERE REPLACE(REPLACE(REPLACE(mobile, '+', ''), ' ', ''), '-', '') IN (?, ?) ORDER BY id ASC LIMIT 1");
            $stmt->execute([$mobile, '91' . $mobile]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                $existingId = (int)$existing['id'];
                if (strtolower(trim((string)($existing['role'] ?? ''))) === 'guest') {
                    $pdo->prepare("UPDATE users SET role = 'user', name = COALESCE(NULLIF(name, ''), ?), city = COALESCE(NULLIF(city, ''), ?), cricket_role = COALESCE(NULLIF(cricket_role, ''), ?) WHERE id = ?")
                        ->execute([$name, $city, $role, $existingId]);
                }
                echo json_encode([
                    "status" => "success",
                    "message" => "Existing player linked.",
                    "id" => $existingId,
                    "name" => (string)($existing['name'] ?: $name),
                    "cricket_role" => (string)($existing['cricket_role'] ?: $role),
                    "existing" => true
                ]);
                exit();
            }

            // Create full regular player profile (not guest) so real OTP login later restores all teams, tournaments & stats
            $stmt = $pdo->prepare("INSERT INTO users (name, mobile, city, cricket_role, role, status) VALUES (?, ?, ?, ?, 'user', 'active')");
            $stmt->execute([$name, $mobile, $city, $role]);
            $newPlayerId = (int)$pdo->lastInsertId();
            cricNotifyAdmins($pdo, 'player_added', $newPlayerId, 'New player added', "{$name} ({$mobile}" . ($city !== '' ? ", {$city}" : '') . ") added [#{$newPlayerId}].", false);

            echo json_encode(["status" => "success", "message" => "Player created successfully.", "id" => $newPlayerId, "name" => $name, "cricket_role" => $role]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'verify_otp':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $mobile = isset($data['mobile']) ? trim($data['mobile']) : '';
            $otp = isset($data['otp']) ? trim($data['otp']) : '';
            if (empty($mobile) || empty($otp)) {
                echo json_encode(["status" => "error", "message" => "Mobile number and OTP are required"]);
                exit();
            }
            
            // Check if user exists in database
            $stmt = $pdo->prepare("SELECT * FROM users WHERE mobile = ?");
            $stmt->execute([$mobile]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($user) {
                $newSession = (int)($_SESSION['user_id'] ?? 0) !== (int)$user['id'];
                $_SESSION['user_id'] = (int)$user['id'];
                $_SESSION['role'] = $user['role'] ?? 'user';
                if ($newSession) {
                    try {
                        addInboxNotifications($pdo, [(int)$user['id']], 'login:' . hash('sha256', session_id()),
                            'You signed in to Cricketdep.');
                    } catch (PDOException $e) {
                        error_log('Login notification write failed: ' . $e->getMessage());
                    }
                }
                echo json_encode([
                    "status" => "success",
                    "isNewUser" => false,
                    "user" => $user
                ]);
            } else {
                echo json_encode([
                    "status" => "success",
                    "isNewUser" => true
                ]);
            }
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'register':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $mobile = isset($data['mobile']) ? trim($data['mobile']) : '';
            $name = isset($data['name']) ? trim($data['name']) : '';
            $email = isset($data['email']) ? trim($data['email']) : null;
            $profile_image = isset($data['profile_image']) && !empty($data['profile_image']) ? compressBase64Image(trim($data['profile_image']), 'webp', 256, 75) : null;
            
            if (empty($mobile) || empty($name)) {
                echo json_encode(["status" => "error", "message" => "Mobile and Name are required"]);
                exit();
            }
            
            // A shared display name must not attach a signup to another account.
            $stmt = $pdo->prepare("SELECT id FROM users WHERE mobile = ? LIMIT 1");
            $stmt->execute([$mobile]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($existing) {
                $userId = (int)$existing['id'];
                if ($profile_image) {
                    $stmt = $pdo->prepare("UPDATE users SET name = ?, email = ?, profile_image = ? WHERE id = ?");
                    $stmt->execute([$name, $email, $profile_image, $userId]);
                } else {
                    $stmt = $pdo->prepare("UPDATE users SET name = ?, email = ? WHERE id = ?");
                    $stmt->execute([$name, $email, $userId]);
                }
            } else {
                $country = normalizePlayerLocation($data['country'] ?? null);
                $state = normalizePlayerLocation($data['state'] ?? null) ?? '';
                $city = normalizePlayerLocation($data['city'] ?? null) ?? '';
                $stmt = $pdo->prepare("INSERT INTO users (mobile, name, email, profile_image, batting_style, bowling_style, cricket_role, jersey_number, favorite_shot, city, state, country, dob)
                    VALUES (?, ?, ?, ?, '', '', '', '', '', ?, ?, ?, '')");
                $stmt->execute([$mobile, $name, $email, $profile_image, $city, $state, $country]);
                $userId = (int)$pdo->lastInsertId();
            }
            
            // Fetch newly updated/created user record
            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($user) {
                $_SESSION['user_id'] = (int)$user['id'];
                $_SESSION['role'] = $user['role'] ?? 'user';
                if (!$existing) {
                    try {
                        addInboxNotifications($pdo, [$userId], 'welcome', 'Welcome to Cricketdep! Your account is ready.');
                    } catch (PDOException $e) {
                        error_log('Welcome notification write failed: ' . $e->getMessage());
                    }
                    cricNotifyAdmins($pdo, 'player_added', $userId, 'New player registered', "{$name} ({$mobile}" . (!empty($city) ? ", {$city}" : '') . ") joined CricketDep [#{$userId}].", false);
                }
            }
            
            echo json_encode([
                "status" => "success",
                "user" => $user
            ]);
        } catch (InvalidArgumentException $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'live_feed':
    case 'list':
        try {
            $liveUserId = $action === 'live_feed' ? (int)requireAuthenticatedUser($pdo)['id'] : 0;
            $livePlayerId = $liveUserId ? (int)($_GET['player_id'] ?? 0) : 0;
            $homeFeed = $liveUserId && !$livePlayerId && ($_GET['home'] ?? '') === '1';
            if ($liveUserId) header('Cache-Control: no-store');
            $matchScope = $liveUserId ? " WHERE m.status = 'running' " : ' ';
            if ($homeFeed) $matchScope .= ' AND m.is_finalized = 0 ';
            $q = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
            $matchSelect = "SELECT m.id, m.title, m.team1, m.team2, m.venue, m.ground_id, g.city AS ground_city, g.latitude AS ground_lat, g.longitude AS ground_lng, m.start_time, m.status, m.winner, m.updated_at, m.created_at, m.match_data, m.tournament_id, m.series_id, sr.name AS series_name, m.stage, m.round_name, m.match_order, m.created_by, m.primary_scorer_id, m.assistant_scorer_ids, t.name AS tournament_name, t.created_by AS tournament_created_by, t.organizer_name AS tourn_organizer_name, t.organizer_email AS tourn_organizer_email, t.organizer_contact AS tourn_organizer_contact, cu.name AS creator_name, cu.email AS creator_email, cu.role AS creator_role, su.name AS scorer_name, COALESCE(t1.logo, '') AS team1_logo, COALESCE(t2.logo, '') AS team2_logo FROM matches m LEFT JOIN grounds g ON g.id = m.ground_id LEFT JOIN tournaments t ON t.id = m.tournament_id LEFT JOIN series sr ON sr.id = m.series_id LEFT JOIN users cu ON m.created_by = cu.id LEFT JOIN users su ON m.primary_scorer_id = su.id LEFT JOIN teams t1 ON TRIM(LOWER(m.team1)) = TRIM(LOWER(t1.name)) LEFT JOIN teams t2 ON TRIM(LOWER(m.team2)) = TRIM(LOWER(t2.name))";
            $stmt = $pdo->query("$matchSelect $matchScope ORDER BY m.updated_at DESC");
            $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($homeFeed) {
                $nearbyIds = getHomeNearbyLiveMatchIds($pdo, $liveUserId);
                $follows = $pdo->prepare('SELECT following_id FROM user_followers WHERE follower_id = ?');
                $follows->execute([$liveUserId]);
                $following = array_fill_keys($follows->fetchAll(PDO::FETCH_COLUMN), true);
                unset($following[$liveUserId]);
                $contacts = $personal = $nearby = [];
                foreach ($matches as $match) {
                    $id = (int)$match['id'];
                    if (isset($contacts[$id]) || isset($personal[$id]) || isset($nearby[$id])) continue;
                    $data = json_decode($match['match_data'] ?? '', true) ?: [];
                    [$recipients, $players] = getMatchInboxAudience($pdo, $match, $data);
                    $linked = in_array($liveUserId, $recipients, true);
                    if (!$linked && !isset($nearbyIds[$id])) continue;
                    $context = getHomeMatchContactContext($players, $liveUserId, $following);
                    $match['home_context'] = $context + ['nearby' => isset($nearbyIds[$id])];
                    if ($context['followed'] || $context['you_playing']) $contacts[$id] = $match;
                    elseif ($linked) $personal[$id] = $match;
                    else $nearby[$id] = $match;
                }
                if (!$contacts) {
                    [$lastId, $context] = getHomeLatestContactResult($pdo, $liveUserId, $following);
                    if ($lastId) {
                        $last = $pdo->prepare("$matchSelect WHERE m.id = ? AND m.status IN ('completed', 'finalized') LIMIT 1");
                        $last->execute([$lastId]);
                        if ($result = $last->fetch(PDO::FETCH_ASSOC)) {
                            $result['home_context'] = $context;
                            $contacts[$lastId] = $result;
                        }
                    }
                }
                $matches = array_slice(array_values($contacts + $personal + $nearby), 0, 10);
            } elseif ($liveUserId) {
                $matches = array_values(array_filter($matches, function ($match) use ($pdo, $liveUserId, $livePlayerId) {
                    $data = json_decode($match['match_data'] ?? '', true) ?: [];
                    if ($livePlayerId > 0) return isset(getMatchLineupPlayers($pdo, $match, $data)[$livePlayerId]);
                    [$recipients] = getMatchInboxAudience($pdo, $match, $data);
                    return in_array($liveUserId, $recipients, true);
                }));
            }
            foreach ($matches as &$m) {
                enrichMatchIdentity($m);
                if (!empty($m['match_data'])) {
                    // Strip out heavy base64 images so the match list response is lightning fast
                    $m['match_data'] = preg_replace('/"profile_image":\s*"data:image\/[^"]+"/', '"profile_image":""', $m['match_data']);
                }
            }
            unset($m);
            if ($q !== '') {
                $ql = strtolower($q);
                $matches = array_values(array_filter($matches, function ($m) use ($ql) {
                    return stripos((string)($m['match_code'] ?? ''), $ql) !== false
                        || (string)($m['id'] ?? '') === $ql
                        || stripos((string)($m['tournament_code'] ?? ''), $ql) !== false
                        || stripos((string)($m['tournament_name'] ?? ''), $ql) !== false
                        || stripos((string)($m['series_name'] ?? ''), $ql) !== false
                        || stripos((string)($m['team1'] ?? ''), $ql) !== false
                        || stripos((string)($m['team2'] ?? ''), $ql) !== false
                        || stripos((string)($m['organizer_name'] ?? ''), $ql) !== false;
                }));
            }
            echo json_encode(["status" => "success", "data" => $matches]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_player_matches':
        try {
            $playerId = isset($_GET['player_id']) ? (int)$_GET['player_id'] : 0;
            $playerNameParam = isset($_GET['player_name']) ? trim((string)$_GET['player_name']) : '';
            if ($playerId === 0) {
                echo json_encode(["status" => "error", "message" => "Player ID is required"]);
                exit();
            }
            if ($playerNameParam === '') {
                $pNameStmt = $pdo->prepare("SELECT name FROM users WHERE id = ? LIMIT 1");
                $pNameStmt->execute([$playerId]);
                $playerNameParam = trim((string)($pNameStmt->fetchColumn() ?: ''));
            }
            $targetNameLow = strtolower($playerNameParam);
            // 1. Get all teams where player is in squad or owns the team
            $stmt = $pdo->prepare("SELECT team_id FROM team_players WHERE player_id = ? AND status = 'approved'");
            $stmt->execute([$playerId]);
            $playerTeamIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            $ownTeamStmt = $pdo->prepare("SELECT id FROM teams WHERE owner_id = ?");
            $ownTeamStmt->execute([$playerId]);
            foreach ($ownTeamStmt->fetchAll(PDO::FETCH_COLUMN) as $otId) {
                $otIdInt = (int)$otId;
                if ($otIdInt > 0 && !in_array($otIdInt, $playerTeamIds, true)) {
                    $playerTeamIds[] = $otIdInt;
                }
            }
            
            // Get team names for these team IDs
            $playerTeamNamesLow = [];
            if (!empty($playerTeamIds)) {
                $inClause = implode(',', array_fill(0, count($playerTeamIds), '?'));
                $stmt = $pdo->prepare("SELECT name FROM teams WHERE id IN ($inClause)");
                $stmt->execute($playerTeamIds);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $tn) {
                    $low = strtolower(trim((string)$tn));
                    if ($low !== '' && !in_array($low, $playerTeamNamesLow, true)) {
                        $playerTeamNamesLow[] = $low;
                    }
                }
            }
            
            // 2. Fetch all matches and apply CricHeroes Playing-XI rule
            // (Live & Completed only when player is in Playing XI; Upcoming also allows player's own team)
            $stmt = $pdo->query("SELECT m.id, m.title, m.team1, m.team2, m.venue, m.start_time, m.status, m.winner, m.updated_at, m.created_at, m.match_data, m.tournament_id, m.series_id, sr.name AS series_name, sr.ball_type AS series_ball_type, sr.match_type AS series_match_type, sr.overs AS series_overs, m.stage, m.round_name, m.match_order, m.created_by, m.primary_scorer_id, m.assistant_scorer_ids, t.name AS tournament_name, t.created_by AS tournament_created_by, t.ball_type AS tournament_ball_type, t.type AS tournament_type, t.overs AS tournament_overs, COALESCE(t1.logo, '') AS team1_logo, COALESCE(t2.logo, '') AS team2_logo FROM matches m LEFT JOIN tournaments t ON m.tournament_id = t.id LEFT JOIN series sr ON sr.id = m.series_id LEFT JOIN teams t1 ON TRIM(LOWER(m.team1)) = TRIM(LOWER(t1.name)) LEFT JOIN teams t2 ON TRIM(LOWER(m.team2)) = TRIM(LOWER(t2.name)) ORDER BY m.updated_at DESC");
            $allMatches = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            $liveMatches = [];
            $recentMatches = [];
            $upcomingMatches = [];
            
            foreach ($allMatches as $m) {
                $status = strtolower(trim((string)($m['status'] ?? '')));
                $isLive = ($status === 'running' || $status === 'live');
                $isCompleted = ($status === 'completed' || $status === 'finalized' || $status === 'abandoned' || $status === 'cancelled');
                $isUpcoming = ($status === 'upcoming' || $status === 'scheduled');
                if (!$isLive && !$isCompleted && !$isUpcoming) continue;

                $inPlayingXi = false;
                if (!empty($m['match_data'])) {
                    try {
                        $md = json_decode($m['match_data'], true);
                        if (is_array($md)) {
                            $lineupMap = getMatchLineupPlayers($pdo, $m, $md);
                            if (isset($lineupMap[$playerId])) {
                                $inPlayingXi = true;
                            }
                        }
                    } catch (Exception $e) {
                        // ignore JSON parse error
                    }
                }

                $t1Low = strtolower(trim((string)($m['team1'] ?? '')));
                $t2Low = strtolower(trim((string)($m['team2'] ?? '')));
                $inOwnTeam = ($t1Low !== '' && in_array($t1Low, $playerTeamNamesLow, true))
                    || ($t2Low !== '' && in_array($t2Low, $playerTeamNamesLow, true));

                // CricHeroes rule: Live & Completed ONLY when player is in Playing XI; Upcoming also includes own team's scheduled fixtures
                $isParticipating = $inPlayingXi || ($isUpcoming && $inOwnTeam);
                if ($isParticipating) {
                    enrichMatchIdentity($m);
                    if (!empty($m['match_data'])) {
                        $m['match_data'] = preg_replace('/"profile_image":\s*"data:image\/[^"]+"/', '"profile_image":""', $m['match_data']);
                    }
                    if ($isLive) {
                        $liveMatches[] = $m;
                    } elseif ($isCompleted) {
                        $recentMatches[] = $m;
                    } elseif ($isUpcoming) {
                        $upcomingMatches[] = $m;
                    }
                }
            }
            
            echo json_encode([
                "status" => "success",
                "live" => $liveMatches,
                "recent" => $recentMatches,
                "upcoming" => $upcomingMatches
            ]);
            
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'save':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            
            if (!$data) {
                echo json_encode(["status" => "error", "message" => "Invalid JSON payload"]);
                exit();
            }

            $title = isset($data['title']) ? $data['title'] : 'Match';
            $team1 = formatTeamName(isset($data['teams'][0]) ? $data['teams'][0] : 'Team 1');
            $team2 = formatTeamName(isset($data['teams'][1]) ? $data['teams'][1] : 'Team 2');
            if (isset($data['teams']) && is_array($data['teams'])) {
                $data['teams'][0] = $team1;
                $data['teams'][1] = $team2;
            }

            // Universal Cricket Rule: 1 player cannot play for both teams in the same match
            $sb0Balls = (int)($data['teamScoreboard'][0]['ballsPlayed'] ?? 0);
            $sb1Balls = (int)($data['teamScoreboard'][1]['ballsPlayed'] ?? 0);
            if ($sb0Balls === 0 && $sb1Balls === 0 && !empty($data['teamLineUp'][0]) && !empty($data['teamLineUp'][1]) && is_array($data['teamLineUp'][0]) && is_array($data['teamLineUp'][1])) {
                $t1Ids = [];
                $t1Names = [];
                foreach ($data['teamLineUp'][0] as $p0) {
                    if (!is_array($p0)) continue;
                    $pid0 = (int)($p0['player_id'] ?? $p0['id'] ?? 0);
                    $nm0 = strtolower(trim((string)($p0['name'] ?? '')));
                    if ($pid0 > 0) $t1Ids[$pid0] = true;
                    if ($nm0 !== '') $t1Names[$nm0] = true;
                }
                foreach ($data['teamLineUp'][1] as $p1) {
                    if (!is_array($p1)) continue;
                    $pid1 = (int)($p1['player_id'] ?? $p1['id'] ?? 0);
                    $rawNm1 = trim((string)($p1['name'] ?? ''));
                    $nm1 = strtolower($rawNm1);
                    if (($pid1 > 0 && isset($t1Ids[$pid1])) || ($nm1 !== '' && isset($t1Names[$nm1]))) {
                        http_response_code(400);
                        echo json_encode([
                            "status" => "error",
                            "message" => "Rule Violation: Player \"" . ($rawNm1 ?: "ID #$pid1") . "\" cannot play for both $team1 and $team2 in the same match. Please select each player in one team only."
                        ]);
                        exit();
                    }
                }
            }
            $venue = isset($data['venue']) ? $data['venue'] : 'Venue';
            $startTime = isset($data['startTime']) ? $data['startTime'] : date('Y-m-d H:i:s');
            $matchUuid = isset($data['matchUuid']) ? $data['matchUuid'] : '';
            
            // Determine status and winner
            $status = 'running';
            $winner = null;
            $verdictFlag = isset($data['verdictFlag']) ? (int)$data['verdictFlag'] : 1;
            $verdict = isset($data['verdict']) ? $data['verdict'] : '';

            if ($verdictFlag == 4) {
                $rawPayloadStatus = strtolower(trim((string)($data['status'] ?? '')));
                $rawPayloadWinner = strtolower(trim((string)($data['winner'] ?? '')));
                $isAbandonedVerdict = in_array($rawPayloadStatus, ['abandoned', 'cancelled'], true)
                    || in_array($rawPayloadWinner, ['abandoned', 'cancelled', 'no result'], true)
                    || preg_match('/\b(abandoned|cancelled|no result)\b/i', $verdict);
                $isTieVerdict = !$isAbandonedVerdict && (stripos($verdict, 'tied') !== false);
                $hasSuperOverWinner = !empty($data['superOver']['winner']);
                $isExplicitlyFinalized = !empty($data['matchEndAcknowledged']) || !empty($data['isFinalizedLocally']) || ($rawPayloadStatus === 'completed');
                if ($isAbandonedVerdict) {
                    $status = ($rawPayloadStatus === 'cancelled') ? 'cancelled' : 'abandoned';
                    $winner = 'abandoned';
                } elseif ($isTieVerdict && !$hasSuperOverWinner && !$isExplicitlyFinalized) {
                    // Keep unacknowledged tied matches 'running' so scorer/organizer can resume or start Super Over after refresh
                    $status = 'running';
                    $winner = null;
                } else {
                    $status = 'completed';
                    if ($isTieVerdict) {
                        $winner = 'tied';
                    } else {
                        // Extract winner name from verdict string (e.g., "Bangladesh won by 2 runs")
                        $winPos = stripos($verdict, ' won');
                        if ($winPos !== false) {
                            $winner = formatTeamName(trim(substr($verdict, 0, $winPos)));
                        }
                    }
                }
            }
            if ($winner && $winner !== 'tied' && $winner !== 'abandoned') {
                $winner = formatTeamName($winner);
            }
            $json = json_encode($data);

            $createdBy = isset($data['created_by']) ? (int)$data['created_by'] : null;
            $primaryScorerId = isset($data['primary_scorer_id']) ? (int)$data['primary_scorer_id'] : null;
            $assistantScorerIds = isset($data['assistant_scorer_ids']) ? trim($data['assistant_scorer_ids']) : '';
            $requestUserId = isset($data['userId']) ? (int)$data['userId'] : 0;

            // Check if match already exists by matchUuid
            $dbMatchId = 0;
            $existing = null;
            if (!empty($matchUuid)) {
                $stmt = $pdo->prepare("SELECT id, team1, team2, created_by, primary_scorer_id, assistant_scorer_ids, tournament_id, umpire_user_id, status, match_data FROM matches WHERE match_uuid = ?");
                $stmt->execute([$matchUuid]);
                $existing = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($existing) {
                    $dbMatchId = (int)$existing['id'];
                }
            }
            if ($dbMatchId == 0 && !empty($data['dbMatchId'])) {
                $checkId = (int)$data['dbMatchId'];
                $stmt = $pdo->prepare("SELECT id, team1, team2, created_by, primary_scorer_id, assistant_scorer_ids, tournament_id, umpire_user_id, status, match_data FROM matches WHERE id = ?");
                $stmt->execute([$checkId]);
                $existing = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($existing) {
                    $dbMatchId = $checkId;
                }
            }

            // If match exists, verify permission via trusted server session (never trust spoofed userId)
            if ($existing) {
                $authUser = requireAuthenticatedUser($pdo, 'Forbidden: Authentication required to update match.');
                $sessionUid = (int)$authUser['id'];
                $authorized = false;
                $eCreatedBy = (int)$existing['created_by'];
                $ePrimaryScorerId = (int)$existing['primary_scorer_id'];
                $rawAssistants = (string)($existing['assistant_scorer_ids'] ?? '');
                $eAssistantIds = array_map('intval', json_decode($rawAssistants, true) ?: explode(',', $rawAssistants));
                
                // Both the match organizer/creator AND the assigned scorer (plus assistant scorers & admins) keep full scoring/edit access
                if ($sessionUid > 0 && ($sessionUid === $eCreatedBy || ($ePrimaryScorerId > 0 && $sessionUid === $ePrimaryScorerId) || in_array($sessionUid, $eAssistantIds, true))) {
                    $authorized = true;
                }
                
                // Global admin / super_admin check
                if (!$authorized) {
                    $uRole = strtolower(trim((string)($authUser['role'] ?? '')));
                    if ($uRole === 'super_admin' || $uRole === 'admin') {
                        $authorized = true;
                    }
                }
                
                if ($existing['tournament_id']) $authorized = canScoreTournamentFixture($pdo, $existing, $authUser);
                
                if (!$authorized) {
                    http_response_code(403);
                    echo json_encode(["status" => "error", "message" => "You do not have permission to score this match."]);
                    exit();
                }
            }

            $tournamentId = isset($data['tournamentId']) ? (int)$data['tournamentId'] : (isset($data['tournament_id']) ? (int)$data['tournament_id'] : null);
            if ($existing) {
                if (strcasecmp(formatTeamName($existing['team1']), $team1) !== 0
                    || strcasecmp(formatTeamName($existing['team2']), $team2) !== 0) {
                    http_response_code(422);
                    echo json_encode(["status" => "error", "message" => "The selected teams differ from the saved fixture."]);
                    break;
                }
                $tournamentId = (int)($existing['tournament_id'] ?? 0) ?: null;
                $primaryScorerId = $existing['primary_scorer_id'];
                if ($tournamentId && !$primaryScorerId && in_array($existing['status'], ['upcoming', 'scheduled', 'running'], true)) {
                    $primaryScorerId = $sessionUid;
                }
                $assistantScorerIds = $existing['assistant_scorer_ids'] ?? '';
                $data['created_by'] = $existing['created_by'];
                $data['primary_scorer_id'] = $primaryScorerId;
                $data['assistant_scorer_ids'] = $assistantScorerIds;
                unset($data['umpire_user_id']);
                $oldMatch = json_decode($existing['match_data'] ?? '', true) ?: [];
                if ($existing['umpire_user_id'] && !matchHasStartedScoring($oldMatch)) {
                    ensureUmpireOutsidePlayingXi((int)$existing['umpire_user_id'], $data['teamLineUp'] ?? []);
                }
                if (!empty($oldMatch['teamIds'])) $data['teamIds'] = $oldMatch['teamIds'];
                if ($tournamentId && in_array($existing['status'], ['upcoming', 'scheduled'], true)) {
                    $data['teamIds'] = resolveFixtureTeams($pdo, [$team1, $team2], $data['teamIds'] ?? [], $tournamentId);
                    if (!$data['teamIds']) {
                        http_response_code(422);
                        echo json_encode(["status" => "error", "message" => "Both fixture teams must be approved in this tournament."]);
                        break;
                    }
                }
                $seriesIdReq = isset($data['seriesId']) && (int)$data['seriesId'] > 0
                    ? (int)$data['seriesId']
                    : (isset($data['series_id']) && (int)$data['series_id'] > 0 ? (int)$data['series_id'] : null);
                $stmtExistingSeries = $pdo->prepare("SELECT series_id FROM matches WHERE id = ?");
                $stmtExistingSeries->execute([$dbMatchId]);
                $existingSeriesId = (int)($stmtExistingSeries->fetchColumn() ?: 0) ?: null;
                $seriesId = $existingSeriesId ?: $seriesIdReq;
                if ($seriesId) {
                    $data['series_id'] = $seriesId;
                    $data['seriesId'] = $seriesId;
                }
                $json = json_encode($data);
            }
            $groundId = isset($data['groundId']) && (int)$data['groundId'] > 0 ? (int)$data['groundId'] : (isset($data['ground_id']) && (int)$data['ground_id'] > 0 ? (int)$data['ground_id'] : null);
            if (!$groundId && !empty($venue)) {
                $stmtG = $pdo->prepare("SELECT id FROM grounds WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1");
                $stmtG->execute([$venue]);
                $foundG = $stmtG->fetchColumn();
                if ($foundG) $groundId = (int)$foundG;
            }

            $startedScoring = $status === 'running' && matchHasStartedScoring($data);
            if ($dbMatchId > 0) {
                // Update existing match (allow primary_scorer_id and assistant_scorer_ids updates)
                $stmt = $pdo->prepare("UPDATE matches SET title = ?, team1 = ?, team2 = ?, venue = ?, ground_id = COALESCE(?, ground_id), start_time = ?, status = ?, winner = ?, match_data = ?, primary_scorer_id = ?, assistant_scorer_ids = ?, tournament_id = COALESCE(?, tournament_id), series_id = COALESCE(?, series_id) WHERE id = ?");
                $stmt->execute([$title, $team1, $team2, $venue, $groundId, $startTime, $status, $winner, $json, $primaryScorerId, $assistantScorerIds, $tournamentId, $seriesId, $dbMatchId]);
                
                if ($status === 'completed' && !empty($winner)) {
                    advanceTournamentProgression($pdo, $dbMatchId);
                }
                $wasScoring = $startedScoring && $existing['status'] === 'running'
                    && matchHasStartedScoring(json_decode($existing['match_data'] ?? '', true) ?: []);
                if ($existing['status'] !== 'completed' && ($status === 'completed' || ($startedScoring && !$wasScoring))) {
                    notifyMatchInbox($pdo, $dbMatchId, $data, $status);
                }
                
                echo json_encode(["status" => "success", "dbMatchId" => $dbMatchId, "message" => "Match updated successfully"]);
            } else {
                $authUser = requireAuthenticatedUser($pdo, 'Forbidden: Please login to create a match.');
                $createdBy = (int)$authUser['id'];
                if ($requestUserId > 0 && $requestUserId !== $createdBy) {
                    http_response_code(409);
                    echo json_encode([
                        "status" => "error",
                        "code" => "session_mismatch",
                        "message" => "Session mismatch: browser session is signed in as " . ($authUser['name'] ?? 'another user') . " instead of your app account. Please logout and login again (open Admin Panel in a separate browser/Incognito)."
                    ]);
                    break;
                }
                $teamIds = resolveFixtureTeams($pdo, [$team1, $team2], $data['teamIds'] ?? [], $tournamentId);
                if (!$teamIds) {
                    http_response_code(422);
                    echo json_encode(["status" => "error", "message" => "Select two different active registered teams. Tournament teams must be approved."]);
                    break;
                }
                if ($tournamentId) {
                    $role = getTournamentRole($pdo, $tournamentId, $createdBy);
                    $allowed = in_array($role, ['admin', 'organizer'], true)
                        && hasTournamentScorerRole($pdo, $tournamentId, $authUser);
                } else {
                    $allowed = $createdBy > 0;
                }
                if (!$allowed) {
                    http_response_code(403);
                    echo json_encode(["status" => "error", "message" => $tournamentId
                        ? "A tournament scorer must start scoring the saved fixture."
                        : "You must be the owner or admin of at least one selected team."]);
                    break;
                }
                $seriesId = isset($data['seriesId']) && (int)$data['seriesId'] > 0
                    ? (int)$data['seriesId']
                    : (isset($data['series_id']) && (int)$data['series_id'] > 0 ? (int)$data['series_id'] : null);
                $primaryScorerId = $createdBy;
                $assistantScorerIds = '';
                $data['teamIds'] = $teamIds;
                $data['created_by'] = $createdBy;
                $data['primary_scorer_id'] = $primaryScorerId;
                $data['assistant_scorer_ids'] = $assistantScorerIds;
                if ($seriesId) {
                    $data['series_id'] = $seriesId;
                    $data['seriesId'] = $seriesId;
                }
                $umpireId = resolveMatchUmpire($pdo, $data['umpire_user_id'] ?? null, $data['teamLineUp'] ?? []);
                unset($data['umpire_user_id']);
                $json = json_encode($data);
                $stmt = $pdo->prepare("INSERT INTO matches (title, team1, team2, venue, ground_id, start_time, status, winner, match_data, match_uuid, created_by, primary_scorer_id, assistant_scorer_ids, tournament_id, series_id, umpire_user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$title, $team1, $team2, $venue, $groundId, $startTime, $status, $winner, $json, $matchUuid, $createdBy, $primaryScorerId, $assistantScorerIds, $tournamentId, $seriesId, $umpireId]);
                $newId = (int)$pdo->lastInsertId();
                
                // Update the match_data JSON to include this new ID
                $data['dbMatchId'] = $newId;
                if ($tournamentId) $data['tournament_id'] = $tournamentId;
                if ($seriesId) {
                    $data['series_id'] = $seriesId;
                    $data['seriesId'] = $seriesId;
                }
                $updatedJson = json_encode($data);
                $updateStmt = $pdo->prepare("UPDATE matches SET match_data = ? WHERE id = ?");
                $updateStmt->execute([$updatedJson, $newId]);
                cricNotifyAdmins($pdo, 'match_created', $newId, 'New match created', "{$title}" . ($venue !== '' ? " at {$venue}" : '') . " [{$status}] [#{$newId}].", false);
                if ($startedScoring || $status === 'completed') notifyMatchInbox($pdo, $newId, $data, $status);
                if ($umpireId && (int)$umpireId !== $createdBy) {
                    cricNotifyInbox($pdo, [(int)$umpireId], "umpire_assigned:{$newId}:{$umpireId}", "You were assigned as Match Umpire for {$title}.", [
                        'match_id' => $newId,
                        'pref_key' => 'tourn_officials',
                    ]);
                }

                echo json_encode(["status" => "success", "dbMatchId" => $newId, "message" => "Match created successfully", "updatedJson" => $updatedJson]);
            }
        } catch (InvalidArgumentException $e) {
            http_response_code(422);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_team_logos':
        try {
            $t1 = trim($_GET['t1'] ?? '');
            $t2 = trim($_GET['t2'] ?? '');
            $logos = ['', ''];
            if ($t1) {
                $st1 = $pdo->prepare("SELECT logo FROM teams WHERE name = ? LIMIT 1");
                $st1->execute([$t1]);
                $logos[0] = $st1->fetchColumn() ?: '';
            }
            if ($t2) {
                $st2 = $pdo->prepare("SELECT logo FROM teams WHERE name = ? LIMIT 1");
                $st2->execute([$t2]);
                $logos[1] = $st2->fetchColumn() ?: '';
            }
            echo json_encode(["status" => "success", "data" => $logos]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'my_streamable_matches':
        header('Cache-Control: no-store');
        $viewer = getAuthenticatedSessionUser($pdo);
        $uid = $viewer ? (int)$viewer['id'] : 0;
        $role = strtolower(trim((string)($viewer['role'] ?? '')));
        $isAdmin = in_array($role, ['admin', 'super_admin'], true);
        try {
            $myRows = [];
            if ($uid > 0) {
                if ($isAdmin) {
                    $st = $pdo->query("SELECT m.id, m.match_data, m.status, m.tournament_id, m.series_id, m.stream_url, t.name AS tournament_name, sr.name AS series_name
                        FROM matches m LEFT JOIN tournaments t ON t.id = m.tournament_id LEFT JOIN series sr ON sr.id = m.series_id
                        WHERE m.status IN ('running','live','upcoming')
                        ORDER BY (m.status IN ('running','live')) DESC, m.id DESC LIMIT 40");
                    $myRows = $st->fetchAll(PDO::FETCH_ASSOC);
                } else {
                    $st = $pdo->prepare("SELECT m.id, m.match_data, m.status, m.tournament_id, m.series_id, m.stream_url, t.name AS tournament_name, sr.name AS series_name
                        FROM matches m LEFT JOIN tournaments t ON t.id = m.tournament_id LEFT JOIN series sr ON sr.id = m.series_id
                        WHERE m.status IN ('running','live','upcoming')
                          AND (
                              m.created_by = ?
                              OR m.primary_scorer_id = ?
                              OR t.created_by = ?
                              OR FIND_IN_SET(?, REPLACE(COALESCE(m.assistant_scorer_ids, ''), ' ', '')) > 0
                          )
                        ORDER BY (m.status IN ('running','live')) DESC, m.id DESC LIMIT 40");
                    $st->execute([$uid, $uid, $uid, (string)$uid]);
                    $myRows = $st->fetchAll(PDO::FETCH_ASSOC);
                }
            }
            $watchSt = $pdo->query("SELECT m.id, m.match_data, m.status, m.tournament_id, m.series_id, m.stream_url, t.name AS tournament_name, sr.name AS series_name
                FROM matches m LEFT JOIN tournaments t ON t.id = m.tournament_id LEFT JOIN series sr ON sr.id = m.series_id
                WHERE m.stream_url IS NOT NULL AND TRIM(m.stream_url) <> ''
                  AND m.status IN ('running','live')
                ORDER BY m.id DESC LIMIT 20");
            $watchRows = $watchSt->fetchAll(PDO::FETCH_ASSOC);

            $fmt = function ($rows) {
                $out = [];
                foreach ($rows as $r) {
                    $md = json_decode((string)$r['match_data'], true) ?: [];
                    $t1 = $md['teams'][0] ?? 'Team 1';
                    $t2 = $md['teams'][1] ?? 'Team 2';
                    $out[] = [
                        'id' => (int)$r['id'],
                        'team1' => $t1,
                        'team2' => $t2,
                        'status' => (string)($r['status'] ?? 'running'),
                        'tournament_id' => $r['tournament_id'] ? (int)$r['tournament_id'] : null,
                        'tournament_name' => $r['tournament_name'] ?? null,
                        'series_id' => !empty($r['series_id']) ? (int)$r['series_id'] : null,
                        'series_name' => $r['series_name'] ?? null,
                        'stream_url' => (string)($r['stream_url'] ?? ''),
                    ];
                }
                return $out;
            };

            echo json_encode([
                'status' => 'success',
                'authenticated' => $uid > 0,
                'my_matches' => $fmt($myRows),
                'live_streams' => $fmt($watchRows),
            ]);
        } catch (PDOException $e) {
            error_log('my_streamable_matches error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => 'Could not load streamable matches.']);
        }
        break;

    case 'update_match_stream':
        $authUser = requireAuthenticatedUser($pdo, 'Sign in to update live stream.');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['status' => 'error', 'message' => 'POST required']);
            break;
        }
        try {
            $in = json_decode(file_get_contents('php://input'), true);
            $in = is_array($in) ? $in : $_POST;
            $matchId = (int)($in['match_id'] ?? 0);
            $streamUrl = trim((string)($in['stream_url'] ?? ''));
            if ($matchId <= 0) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid match_id required.']);
                break;
            }
            if ($streamUrl !== '') {
                if (mb_strlen($streamUrl) > 500 || !preg_match('#^https?://#i', $streamUrl) || !filter_var($streamUrl, FILTER_VALIDATE_URL)) {
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'message' => 'Enter a valid http(s) YouTube or stream URL.']);
                    break;
                }
            }
            $st = $pdo->prepare("SELECT m.id, m.created_by, m.primary_scorer_id, m.assistant_scorer_ids, m.tournament_id, t.created_by AS tournament_created_by
                FROM matches m LEFT JOIN tournaments t ON t.id = m.tournament_id WHERE m.id = ? LIMIT 1");
            $st->execute([$matchId]);
            $mRow = $st->fetch(PDO::FETCH_ASSOC);
            if (!$mRow) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Match not found.']);
                break;
            }
            $uid = (int)$authUser['id'];
            $role = strtolower(trim((string)($authUser['role'] ?? '')));
            $assistIds = array_filter(array_map('intval', explode(',', (string)($mRow['assistant_scorer_ids'] ?? ''))));
            $allowed = in_array($role, ['admin', 'super_admin'], true)
                || (int)$mRow['created_by'] === $uid
                || (int)$mRow['primary_scorer_id'] === $uid
                || (int)($mRow['tournament_created_by'] ?? 0) === $uid
                || in_array($uid, $assistIds, true);
            if (!$allowed) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Only match scorer or organizer can update live stream.']);
                break;
            }
            $pdo->prepare("UPDATE matches SET stream_url = ? WHERE id = ?")->execute([$streamUrl !== '' ? $streamUrl : null, $matchId]);
            if ($streamUrl !== '') {
                try {
                    $ms = $pdo->prepare("SELECT m.team1, m.team2, m.created_by, m.primary_scorer_id, m.assistant_scorer_ids, m.umpire_user_id, m.match_data, t.created_by AS tournament_created_by FROM matches m LEFT JOIN tournaments t ON t.id = m.tournament_id WHERE m.id = ?");
                    $ms->execute([$matchId]);
                    if ($mInfo = $ms->fetch(PDO::FETCH_ASSOC)) {
                        $mData = json_decode($mInfo['match_data'] ?? '', true) ?: [];
                        [$aud] = getMatchInboxAudience($pdo, $mInfo, $mData);
                        $aud = array_values(array_filter($aud, fn($id) => (int)$id !== $uid));
                        $mLabel = trim(($mInfo['team1'] ?? 'Team A') . ' vs ' . ($mInfo['team2'] ?? 'Team B'));
                        cricNotifyInbox($pdo, $aud, "match_video:{$matchId}", "Live stream started for {$mLabel}! Tap to watch.", [
                            'match_id' => $matchId,
                            'pref_key' => 'feed_videos',
                            'reset_unread' => true,
                        ]);
                    }
                } catch (Throwable $ignore) {}
            }
            echo json_encode(['status' => 'success', 'stream_url' => $streamUrl, 'message' => $streamUrl !== '' ? 'Live stream URL saved!' : 'Live stream removed.']);
        } catch (PDOException $e) {
            error_log('update_match_stream error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => 'Could not update stream URL.']);
        }
        break;

    case 'load':
        try {
            $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
            $stmt = $pdo->prepare("
                SELECT m.id, m.match_data, m.created_by, m.primary_scorer_id, m.assistant_scorer_ids, m.status, m.winner, m.team1, m.team2, m.tournament_id, m.series_id, sr.name AS series_name, sr.team1 AS series_team1, sr.team2 AS series_team2, sr.total_matches AS series_total_matches, m.match_order, m.venue, m.start_time, m.created_at, m.stream_url,
                       t.created_by AS tournament_created_by, t.name AS tournament_name, t.organizer_name AS tourn_organizer_name, t.organizer_email AS tourn_organizer_email, t.organizer_contact AS tourn_organizer_contact,
                       cu.name AS creator_name, cu.email AS creator_email, cu.role AS creator_role,
                       su.name AS scorer_name
                FROM matches m 
                LEFT JOIN tournaments t ON m.tournament_id = t.id 
                LEFT JOIN series sr ON m.series_id = sr.id
                LEFT JOIN users cu ON m.created_by = cu.id
                LEFT JOIN users su ON m.primary_scorer_id = su.id
                WHERE m.id = ?
            ");
            $stmt->execute([$id]);
            $match = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($match) {
                $matchData = json_decode($match['match_data'], true);
                if (is_array($matchData)) {
                    $savedVenue = trim((string)($matchData['venue'] ?? ''));
                    if ($savedVenue === '' || in_array(strtolower($savedVenue), ['unknown arena', 'unknown venue', 'venue', 'tbd', '—'], true)) {
                        if (!empty($match['venue'])) $matchData['venue'] = $match['venue'];
                    }
                    if (empty($matchData['startTime']) || trim((string)$matchData['startTime']) === '—') {
                        if (!empty($match['start_time'])) $matchData['startTime'] = $match['start_time'];
                    }
                    $matchData['dbMatchId'] = $id;
                    $matchData['stream_url'] = $match['stream_url'] ?? ($matchData['stream_url'] ?? '');
                    $matchData['status'] = $match['status'] ?? ($matchData['status'] ?? 'running');
                    if (empty($matchData['winner']) && !empty($match['winner'])) {
                        $matchData['winner'] = $match['winner'];
                    }
                    if (in_array(strtolower((string)$matchData['status']), ['completed', 'finalized'], true) && function_exists('cricBuildMatchVerdictWithMargin')) {
                        $resolvedVerdict = cricBuildMatchVerdictWithMargin(
                            $match['winner'] ?? ($matchData['winner'] ?? ''),
                            $matchData['verdict'] ?? '',
                            $matchData,
                            $match['team1'] ?? '',
                            $match['team2'] ?? ''
                        );
                        if ($resolvedVerdict !== '') {
                            $matchData['verdict'] = $resolvedVerdict;
                        }
                    }
                    $matchData['created_by'] = $match['created_by'];
                    $matchData['primary_scorer_id'] = $match['primary_scorer_id'];
                    $matchData['assistant_scorer_ids'] = $match['assistant_scorer_ids'];
                    $matchData['tournament_id'] = $match['tournament_id'];
                    $matchData['series_id'] = $match['series_id'];
                    $matchData['seriesId'] = $match['series_id'];
                    $matchData['seriesName'] = $match['series_name'] ?? ($matchData['seriesName'] ?? '');
                    if ($match['tournament_id']) {
                        $matchData['can_score_fixture'] = canScoreTournamentFixture($pdo, $match, getAuthenticatedSessionUser($pdo));
                    }
                    $matchData['match_order'] = $match['match_order'];
                    $matchData['created_at'] = $match['created_at'];
                    $matchData['tournament_created_by'] = $match['tournament_created_by'];
                    $matchData['tournament_name'] = $match['tournament_name'];
                    $meta = $match;
                    $meta['id'] = $id;
                    enrichMatchIdentity($meta);
                    $matchData['match_code'] = $meta['match_code'];
                    $matchData['tournament_code'] = $meta['tournament_code'];
                    $matchData['tournament_match_no'] = $meta['tournament_match_no'];
                    $matchData['organizer_name'] = $meta['organizer_name'];
                    $matchData['organizer_email'] = $meta['organizer_email'];
                    $matchData['organizer_contact'] = $meta['organizer_contact'];
                    $matchData['organizer_role'] = $meta['organizer_role'];
                    $matchData['scorer_name'] = $meta['scorer_name'];

                    // Fetch squads and team logos for both teams
                    $squads = [[], []];
                    $teamLogos = ['', ''];
                    if (!empty($matchData['teams'][0])) {
                        $stmtS1 = $pdo->prepare("SELECT u.id, u.name, COALESCE(tp.role, u.role, 'bat') AS role, u.profile_image, tp.is_captain, tp.is_vice_captain FROM team_players tp JOIN users u ON tp.player_id = u.id JOIN teams t ON tp.team_id = t.id WHERE t.name = ? AND tp.status = 'approved' GROUP BY u.name ORDER BY tp.is_captain DESC, u.name ASC");
                        $stmtS1->execute([$matchData['teams'][0]]);
                        $squads[0] = $stmtS1->fetchAll(PDO::FETCH_ASSOC);

                        $stmtLogo1 = $pdo->prepare("SELECT logo FROM teams WHERE name = ? LIMIT 1");
                        $stmtLogo1->execute([$matchData['teams'][0]]);
                        $teamLogos[0] = $stmtLogo1->fetchColumn() ?: '';
                    }
                    if (!empty($matchData['teams'][1])) {
                        $stmtS2 = $pdo->prepare("SELECT u.id, u.name, COALESCE(tp.role, u.role, 'bat') AS role, u.profile_image, tp.is_captain, tp.is_vice_captain FROM team_players tp JOIN users u ON tp.player_id = u.id JOIN teams t ON tp.team_id = t.id WHERE t.name = ? AND tp.status = 'approved' GROUP BY u.name ORDER BY tp.is_captain DESC, u.name ASC");
                        $stmtS2->execute([$matchData['teams'][1]]);
                        $squads[1] = $stmtS2->fetchAll(PDO::FETCH_ASSOC);

                        $stmtLogo2 = $pdo->prepare("SELECT logo FROM teams WHERE name = ? LIMIT 1");
                        $stmtLogo2->execute([$matchData['teams'][1]]);
                        $teamLogos[1] = $stmtLogo2->fetchColumn() ?: '';
                    }
                    $matchData['squads'] = $squads;

                    // Ensure teamLogos is populated so scoreboard header renders team logos
                    if (empty($matchData['teamLogos']) || empty($matchData['teamLogos'][0]) || empty($matchData['teamLogos'][1])) {
                        $matchData['teamLogos'] = [
                            !empty($matchData['teamLogos'][0]) ? $matchData['teamLogos'][0] : $teamLogos[0],
                            !empty($matchData['teamLogos'][1]) ? $matchData['teamLogos'][1] : $teamLogos[1]
                        ];
                    }

                    // Attach Player Style Tags to teamLineUp players
                    if (!empty($matchData['teamLineUp']) && is_array($matchData['teamLineUp'])) {
                        $pIds = [];
                        foreach ($matchData['teamLineUp'] as $tList) {
                            if (!is_array($tList)) continue;
                            foreach ($tList as $pl) {
                                if (!empty($pl['player_id']) || !empty($pl['id'])) $pIds[] = (int)($pl['player_id'] ?? $pl['id']);
                            }
                        }
                        $pIds = array_values(array_unique(array_filter($pIds)));
                        if (!empty($pIds)) {
                            $inQ = implode(',', array_fill(0, count($pIds), '?'));
                            $uStmt = $pdo->prepare("SELECT id, bat_matches, bat_innings, bat_notouts, bat_runs, bat_balls, bat_fours, bat_sixes, bowl_wickets, bowl_balls, bowl_runs FROM users WHERE id IN ($inQ)");
                            $uStmt->execute($pIds);
                            $statsById = [];
                            while ($uRow = $uStmt->fetch(PDO::FETCH_ASSOC)) {
                                $statsById[(int)$uRow['id']] = computePlayerStyleTags($uRow);
                            }
                            foreach ($matchData['teamLineUp'] as $ti => $tList) {
                                if (!is_array($tList)) continue;
                                foreach ($tList as $pi => $pl) {
                                    $pid = (int)($pl['player_id'] ?? ($pl['id'] ?? 0));
                                    if ($pid > 0 && isset($statsById[$pid])) {
                                        $matchData['teamLineUp'][$ti][$pi]['style_tags'] = $statsById[$pid];
                                    }
                                }
                            }
                        }
                    }
                }
                echo json_encode(["status" => "success", "data" => $matchData]);
            } else {
                echo json_encode(["status" => "error", "message" => "Match not found"]);
            }
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'finalize_match':
        try {
            $authUser = requireAuthenticatedUser($pdo);
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            
            if (!$data || !isset($data['matchUuid'])) {
                echo json_encode(["status" => "error", "message" => "Invalid match payload for finalization"]);
                exit();
            }

            $vFlag = isset($data['verdictFlag']) ? (int)$data['verdictFlag'] : 0;
            $vStr = (string)($data['verdict'] ?? '');
            $hasEndResult = ($vFlag === 4) || !empty($data['isMatchEnd']) || preg_match('/\b(won|tied|drawn|abandoned|cancelled|no result)\b/i', $vStr);
            if (!$hasEndResult) {
                echo json_encode(["status" => "error", "message" => "Match is still in progress and cannot be finalized yet."]);
                exit();
            }

            $matchUuid = $data['matchUuid'];
            $requestUserId = (int)$authUser['id'];

            // Lock match row inside transaction so concurrent finalize requests cannot double-count stats
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT id, status, winner, is_finalized, match_data, created_by, primary_scorer_id, assistant_scorer_ids, tournament_id FROM matches WHERE match_uuid = ? FOR UPDATE");
            $stmt->execute([$matchUuid]);
            $dbMatch = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$dbMatch) {
                $pdo->rollBack();
                http_response_code(404);
                echo json_encode(["status" => "error", "message" => "Save the authorized match before finalizing it."]);
                break;
            }

            if ($dbMatch && strtolower(trim((string)($dbMatch['status'] ?? ''))) === 'running') {
                $dbJson = json_decode((string)($dbMatch['match_data'] ?? ''), true);
                $dbVFlag = isset($dbJson['verdictFlag']) ? (int)$dbJson['verdictFlag'] : 0;
                $dbVStr = (string)($dbJson['verdict'] ?? '');
                $dbEnded = ($dbVFlag === 4) || !empty($dbJson['isMatchEnd']) || preg_match('/\b(won|tied|drawn|abandoned|cancelled|no result)\b/i', $dbVStr);
                if (!$dbEnded) {
                    $pdo->rollBack();
                    echo json_encode(["status" => "error", "message" => "Match is still running in database."]);
                    exit();
                }
            }
            
            $isSuperOverResolve = false;
            $superOverWinner = (!empty($data['superOver']['winner'])) ? trim((string)$data['superOver']['winner']) : '';
            if ($dbMatch && isset($dbMatch['is_finalized']) && (int)$dbMatch['is_finalized'] === 1) {
                if (strtolower(trim((string)($dbMatch['winner'] ?? ''))) === 'tied' && $superOverWinner !== '') {
                    $isSuperOverResolve = true;
                } else {
                    $pdo->rollBack();
                    echo json_encode(["status" => "error", "message" => "Match already finalized"]);
                    exit();
                }
            }

            // Verify permission before finalizing match statistics
            if ($dbMatch) {
                $authorized = false;
                $eCreatedBy = (int)$dbMatch['created_by'];
                $ePrimaryScorerId = (int)$dbMatch['primary_scorer_id'];
                $rawAssistants = (string)($dbMatch['assistant_scorer_ids'] ?? '');
                $eAssistantIds = array_map('intval', json_decode($rawAssistants, true) ?: explode(',', $rawAssistants));
                
                if ($requestUserId && ($requestUserId === $eCreatedBy || $requestUserId === $ePrimaryScorerId || in_array($requestUserId, $eAssistantIds))) {
                    $authorized = true;
                }
                
                // Global admin check
                if ($requestUserId && !$authorized) {
                    $stmtU = $pdo->prepare("SELECT role FROM users WHERE id = ?");
                    $stmtU->execute([$requestUserId]);
                    $uRole = $stmtU->fetchColumn();
                    if ($uRole === 'super_admin' || $uRole === 'admin') {
                        $authorized = true;
                    }
                }
                
                // Tournament creator check
                if ($requestUserId && !$authorized && $dbMatch['tournament_id']) {
                    $stmtT = $pdo->prepare("SELECT created_by FROM tournaments WHERE id = ?");
                    $stmtT->execute([(int)$dbMatch['tournament_id']]);
                    $tourn = $stmtT->fetch(PDO::FETCH_ASSOC);
                    if ($tourn) {
                        $tCreatedBy = (int)$tourn['created_by'];
                        if ($requestUserId === $tCreatedBy) {
                            $authorized = true;
                        }
                    }
                }
                if ($dbMatch['tournament_id']) $authorized = canScoreTournamentFixture($pdo, $dbMatch, $authUser);
                
                if (!$authorized) {
                    $pdo->rollBack();
                    echo json_encode(["status" => "error", "message" => "You do not have permission to score this match."]);
                    exit();
                }
            }

            // Never increment career/team stats when the match was abandoned or cancelled (No Result)
            $pStatusLow = strtolower(trim((string)($data['status'] ?? ($dbMatch['status'] ?? ''))));
            $pWinnerLow = strtolower(trim((string)($data['winner'] ?? ($dbMatch['winner'] ?? ''))));
            $isAbandonedMatch = in_array($pStatusLow, ['abandoned', 'cancelled'], true)
                || in_array($pWinnerLow, ['abandoned', 'cancelled', 'no result'], true)
                || preg_match('/\b(abandoned|cancelled|no result)\b/i', $vStr);
            if ($isAbandonedMatch) {
                $finalAbStatus = ($pStatusLow === 'cancelled') ? 'cancelled' : 'abandoned';
                $pdo->prepare("UPDATE matches SET status = ?, winner = 'abandoned', is_finalized = 1 WHERE id = ?")->execute([$finalAbStatus, $dbMatch['id']]);
                $pdo->commit();
                echo json_encode(["status" => "success", "message" => "Match marked as {$finalAbStatus} without updating career statistics."]);
                exit();
            }

            // Determine winner first so player statistics loop can access it
            $winner = null;
            $verdict = isset($data['verdict']) ? $data['verdict'] : '';
            if ($superOverWinner !== '') {
                $winner = $superOverWinner;
            } else if (stripos($verdict, 'tied') !== false) {
                $winner = 'tied';
            } else {
                $winPos = stripos($verdict, ' won');
                if ($winPos !== false) {
                    $winner = trim(substr($verdict, 0, $winPos));
                }
            }
            
            $teamIds = isset($data['teamIds']) ? $data['teamIds'] : [];
            $teams = isset($data['teams']) ? $data['teams'] : [];

            // 1. UPDATE PLAYERS STATS
            if (!$isSuperOverResolve && isset($data['teamLineUp']) && is_array($data['teamLineUp'])) {
                foreach ($data['teamLineUp'] as $teamIdx => $team) {
                    if (!is_array($team)) continue;
                    $teamIdForLineup = (int)($teamIds[$teamIdx] ?? 0);
                    foreach ($team as $p) {
                        if (!is_array($p)) continue;
                        $pid = cricResolveLineupPlayerId($pdo, $p, $teamIdForLineup);
                        if ($pid <= 0) continue;
                        
                        // Batting stats
                        $bRuns = (int)($p['runScored'] ?? 0);
                        $bBalls = (int)($p['ballFaced'] ?? 0);
                        $bFours = (int)($p['fourHitted'] ?? 0);
                        $bSixes = (int)($p['sixHitted'] ?? 0);
                        $bInns = (isset($p['hasBatted']) && $p['hasBatted']) ? 1 : 0;
                        $bNotOut = ($bInns > 0 && isset($p['status']) && in_array(strtolower(trim((string)$p['status'])), ['not out', 'playing'])) ? 1 : 0;
                        
                        // Bowling stats
                        $bwlBalls = (int)($p['ballBowled'] ?? 0);
                        $bwlRuns = (int)($p['runGiven'] ?? 0);
                        $bwlWkts = (int)($p['wicketTaken'] ?? 0);
                        $bwlMaidens = (int)($p['maidenGiven'] ?? $p['maidenOver'] ?? 0);

                        // Calculate wins for player
                        $isWinForPlayer = 0;
                        if ($winner !== null && $winner !== 'tied') {
                            $playerTeamName = $teams[$teamIdx] ?? '';
                            if (strcasecmp(trim($winner), trim($playerTeamName)) === 0) {
                                $isWinForPlayer = 1;
                            }
                        }
                        
                        // Count match played for every Playing XI member (bowlers & non-batters included)
                        $batMatchIncrement = 1;
                        $updateSql = "UPDATE users SET 
                            bat_matches = bat_matches + $batMatchIncrement,
                            bat_innings = bat_innings + ?,
                            bat_runs = bat_runs + ?,
                            bat_balls = bat_balls + ?,
                            bat_notouts = bat_notouts + ?,
                            bat_fours = bat_fours + ?,
                            bat_sixes = bat_sixes + ?,
                            bowl_wickets = bowl_wickets + ?,
                            bowl_balls = bowl_balls + ?,
                            bowl_runs = bowl_runs + ?,
                            bowl_maidens = bowl_maidens + ?,
                            wins = wins + ?
                            WHERE id = ?";
                            
                        $stmtUpdate = $pdo->prepare($updateSql);
                        $stmtUpdate->execute([
                            $bInns, $bRuns, $bBalls, $bNotOut, $bFours, $bSixes,
                            $bwlWkts, $bwlBalls, $bwlRuns, $bwlMaidens,
                            $isWinForPlayer,
                            $pid
                        ]);
                        
                        // Handle High Score and Best Bowling Logic (Require subquery or another UPDATE)
                        // Batting highest
                        $pdo->prepare("UPDATE users SET bat_highest = ? WHERE id = ? AND bat_highest < ?")->execute([$bRuns, $pid, $bRuns]);
                        
                        // Centuries & Fifties
                        if ($bRuns >= 100) {
                            $pdo->prepare("UPDATE users SET bat_hundreds = bat_hundreds + 1 WHERE id = ?")->execute([$pid]);
                        } else if ($bRuns >= 50) {
                            $pdo->prepare("UPDATE users SET bat_fifties = bat_fifties + 1 WHERE id = ?")->execute([$pid]);
                        }
                        
                        // Bowling best (higher wickets, or equal wickets with fewer runs)
                        $bestStmt = $pdo->prepare("SELECT bowl_best_w, bowl_best_r FROM users WHERE id = ?");
                        $bestStmt->execute([$pid]);
                        $best = $bestStmt->fetch(PDO::FETCH_ASSOC);
                        if ($best) {
                            $currW = (int)$best['bowl_best_w'];
                            $currR = (int)$best['bowl_best_r'];
                            if ($bwlWkts > $currW || ($bwlWkts > 0 && $bwlWkts === $currW && $bwlRuns < $currR)) {
                                $pdo->prepare("UPDATE users SET bowl_best_w = ?, bowl_best_r = ? WHERE id = ?")->execute([$bwlWkts, $bwlRuns, $pid]);
                            }
                        }

                        // Calculate and update derived player statistics columns
                        cricRecalcPlayerDerivedStats($pdo, $pid);
                    }
                }
            }

            // 2. UPDATE TEAMS STATS
            if (!$isSuperOverResolve) for ($i = 0; $i < 2; $i++) {
                if (isset($teamIds[$i]) && $teamIds[$i]) {
                    $tId = (int)$teamIds[$i];
                    $tName = $teams[$i] ?? '';
                    $isWin  = ($winner !== 'tied' && strcasecmp(trim($winner), trim($tName)) === 0) ? 1 : 0;
                    $isLoss = ($winner !== null && $winner !== 'tied' && strcasecmp(trim($winner), trim($tName)) !== 0) ? 1 : 0;
                    $isDraw = ($winner === 'tied') ? 1 : 0;

                    // Parse team scores, wickets, overs for NRR & statistics calculation
                    $noOfOvers = max(1, (int)($data['noOfOvers'] ?? 20));
                    $bpo = max(1, (int)($data['ballsPerOver'] ?? ($data['rules']['ballsPerOver'] ?? 6)));
                    $fallbackPlayers = max(2, (int)($data['noOfPlayers'] ?? 11));
                    $teamIPlayers = (isset($data['teamLineUp'][$i]) && is_array($data['teamLineUp'][$i]) && count($data['teamLineUp'][$i]) >= 2)
                        ? count($data['teamLineUp'][$i]) : $fallbackPlayers;
                    $oppPlayers = (isset($data['teamLineUp'][$opponentIndex]) && is_array($data['teamLineUp'][$opponentIndex]) && count($data['teamLineUp'][$opponentIndex]) >= 2)
                        ? count($data['teamLineUp'][$opponentIndex]) : $fallbackPlayers;
                    $allOutWktsSelf = max(1, $teamIPlayers - 1);
                    $allOutWktsOpp = max(1, $oppPlayers - 1);
                    $maxBalls = $noOfOvers * $bpo;

                    $runsScored = (int)($data['teamScoreboard'][$i]['totalRunScored'] ?? 0);
                    $wicketsLost = (int)($data['teamScoreboard'][$i]['wicketFall'] ?? $data['teamScoreboard'][$i]['totalWicket'] ?? 0);
                    $ballsFaced = (int)($data['teamScoreboard'][$i]['ballsPlayed'] ?? 0);
                    if ($wicketsLost >= $allOutWktsSelf) {
                        $ballsFaced = $maxBalls;
                    }

                    $runsConceded = (int)($data['teamScoreboard'][$opponentIndex]['totalRunScored'] ?? 0);
                    $opponentWickets = (int)($data['teamScoreboard'][$opponentIndex]['wicketFall'] ?? $data['teamScoreboard'][$opponentIndex]['totalWicket'] ?? 0);
                    $ballsBowled = (int)($data['teamScoreboard'][$opponentIndex]['ballsPlayed'] ?? 0);
                    if ($opponentWickets >= $allOutWktsOpp) {
                        $ballsBowled = $maxBalls;
                    }

                    // Update team raw and accumulated stats
                    $pdo->prepare("UPDATE teams SET 
                        matches_played = matches_played + 1,
                        wins = wins + ?,
                        losses = losses + ?,
                        draws = draws + ?,
                        team_runs = team_runs + ?,
                        team_wicket = team_wicket + ?,
                        runs_scored = runs_scored + ?,
                        balls_faced = balls_faced + ?,
                        runs_conceded = runs_conceded + ?,
                        balls_bowled = balls_bowled + ?
                        WHERE id = ?")->execute([
                            $isWin, $isLoss, $isDraw,
                            $runsScored, $wicketsLost,
                            $runsScored, $ballsFaced,
                            $runsConceded, $ballsBowled,
                            $tId
                        ]);

                    // Recalculate and update win percentage & NRR
                    cricRecalcTeamRates($pdo, $tId);
                }
            }

            // 3. MARK MATCH AS COMPLETED (finalized — stats have been committed)
            if ($dbMatch) {
                if ($isSuperOverResolve && $winner && is_array($teamIds) && count($teamIds) >= 2) {
                    for ($si = 0; $si < 2; $si++) {
                        $stId = (int)($teamIds[$si] ?? 0);
                        $stName = trim($teams[$si] ?? '');
                        if ($stId <= 0) continue;
                        $sWin = (strcasecmp($stName, $winner) === 0) ? 1 : 0;
                        $sLoss = $sWin ? 0 : 1;
                        $pdo->prepare("UPDATE teams SET draws = GREATEST(0, draws - 1), wins = wins + ?, losses = losses + ? WHERE id = ?")
                            ->execute([$sWin, $sLoss, $stId]);
                        cricRecalcTeamRates($pdo, $stId);
                    }
                    if (!empty($data['teamLineUp']) && is_array($data['teamLineUp'])) {
                        foreach ($data['teamLineUp'] as $ti => $tList) {
                            if (!is_array($tList)) continue;
                            $pTeamName = trim($teams[$ti] ?? '');
                            if (strcasecmp($pTeamName, $winner) !== 0) continue;
                            foreach ($tList as $pl) {
                                $plId = (int)($pl['player_id'] ?? 0);
                                if ($plId <= 0) continue;
                                $pdo->prepare("UPDATE users SET wins = wins + 1 WHERE id = ?")->execute([$plId]);
                                cricRecalcPlayerDerivedStats($pdo, $plId);
                            }
                        }
                    }
                }
            $pdo->prepare("UPDATE matches SET status = 'completed', winner = COALESCE(?, winner), is_finalized = 1 WHERE id = ?")->execute([$winner, $dbMatch['id']]);
            advanceTournamentProgression($pdo, $dbMatch['id']);
            }
            if (function_exists('cricInvalidateTopPerformersCache')) cricInvalidateTopPerformersCache();

            $pdo->commit();
            if ($dbMatch) {
                $mAdminTitle = trim((string)($data['title'] ?? (($data['teams'][0] ?? 'Team A') . ' vs ' . ($data['teams'][1] ?? 'Team B'))));
                $mAdminRes = trim((string)($winner ?: ($data['verdict'] ?? 'Completed')));
                cricNotifyAdmins($pdo, 'match_completed', (int)$dbMatch['id'], 'Match completed', "{$mAdminTitle} — Result: {$mAdminRes} [#{$dbMatch['id']}].", false);
                notifyMatchInbox($pdo, (int)$dbMatch['id'], $data, 'completed', !$isSuperOverResolve);
                try {
                    evaluateAndStoreMatchAwards($pdo, (int)$dbMatch['id'], $data, $winner, $data['title'] ?? '', date('Y-m-d H:i:s'), true);
                } catch (Exception $e) { }
            }
            echo json_encode(["status" => "success", "message" => "Match finalized and stats updated successfully"]);

        } catch (PDOException $e) {
            $pdo->rollBack();
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete':
        try {
            $authUser = requireAuthenticatedUser($pdo, 'Please login to delete this match.');
            $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
            if ($id === 0) {
                echo json_encode(["status" => "error", "message" => "Invalid match ID"]);
                break;
            }
            $currentUserId = (int)$authUser['id'];
            $isAdmin = in_array(strtolower(trim((string)($authUser['role'] ?? ''))), ['admin', 'super_admin'], true);
            $stmtCheck = $pdo->prepare("SELECT id, created_by, primary_scorer_id, tournament_id, team1, team2, winner, status, is_finalized, match_data FROM matches WHERE id = ?");
            $stmtCheck->execute([$id]);
            $matchRow = $stmtCheck->fetch(PDO::FETCH_ASSOC);
            if (!$matchRow) {
                http_response_code(404);
                echo json_encode(["status" => "error", "message" => "Match not found"]);
                break;
            }
            $isTournOwner = false;
            if (!empty($matchRow['tournament_id'])) {
                $tStmt = $pdo->prepare("SELECT created_by FROM tournaments WHERE id = ? LIMIT 1");
                $tStmt->execute([(int)$matchRow['tournament_id']]);
                if ((int)$tStmt->fetchColumn() === $currentUserId) $isTournOwner = true;
            }
            if (!$isAdmin && !$isTournOwner && $currentUserId !== (int)$matchRow['created_by'] && $currentUserId !== (int)$matchRow['primary_scorer_id']) {
                http_response_code(403);
                echo json_encode(["status" => "error", "message" => "Not authorized to delete this match"]);
                break;
            }
            if (function_exists('cricEnsureRecoveryVaultTable')) {
                cricEnsureRecoveryVaultTable($pdo);
            }
            $stmtFullM = $pdo->prepare("SELECT * FROM matches WHERE id = ? LIMIT 1");
            $stmtFullM->execute([$id]);
            $fullMatchRow = $stmtFullM->fetch(PDO::FETCH_ASSOC);
            $pdo->beginTransaction();
            if ($fullMatchRow && function_exists('cricSnapshotForRecovery')) {
                $mTitle = trim((string)($fullMatchRow['title'] ?: (($fullMatchRow['team1'] ?? '') . ' vs ' . ($fullMatchRow['team2'] ?? ''))));
                cricSnapshotForRecovery($pdo, 'match', $id, $mTitle, ['match' => $fullMatchRow], $currentUserId, 'api', 'deleted', formatMatchCode($id));
            }
            if (function_exists('cricRollbackDeletedMatchStats')) {
                cricRollbackDeletedMatchStats($pdo, $matchRow);
            }
            $stmt = $pdo->prepare("DELETE FROM matches WHERE id = ?");
            $stmt->execute([$id]);
            $pdo->commit();
            if (function_exists('cricInvalidateTopPerformersCache')) cricInvalidateTopPerformersCache();
            $mDelTitleTxt = trim((string)($matchRow['title'] ?: (($matchRow['team1'] ?? '') . ' vs ' . ($matchRow['team2'] ?? ''))));
            cricNotifyAdmins($pdo, 'match_deleted', $id, 'Match deleted (Recovery Vault)', "{$mDelTitleTxt} [#{$id}] was deleted and snapshot saved.", false);
            echo json_encode(["status" => "success", "message" => "Match deleted and stats updated cleanly"]);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'log_client_error':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            
            $user_id = isset($data['user_id']) && !empty($data['user_id']) ? (int)$data['user_id'] : null;
            $message = isset($data['message']) ? trim($data['message']) : 'Unknown JS Error';
            $source = isset($data['source']) ? trim($data['source']) : null;
            $lineno = isset($data['lineno']) ? (int)$data['lineno'] : null;
            $colno = isset($data['colno']) ? (int)$data['colno'] : null;
            $stack_trace = isset($data['stack_trace']) ? trim($data['stack_trace']) : null;
            
            $stmt = $pdo->prepare("INSERT INTO `errors` (user_id, message, source, lineno, colno, stack_trace, status) VALUES (?, ?, ?, ?, ?, ?, 'pending')");
            $stmt->execute([$user_id, $message, $source, $lineno, $colno, $stack_trace]);
            $errId = (int)$pdo->lastInsertId();
            cricNotifyAdmins($pdo, 'client_error', $errId > 0 ? $errId : null, 'Client/App error reported', mb_substr($message, 0, 220) . ($source ? " ({$source})" : ''), false);
            
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_player_profile':
        try {
            $rawId = $_GET['id'] ?? '';
            $cricketIdParam = trim((string)($_GET['cricket_id'] ?? ''));
            $id = $cricketIdParam !== '' ? parsePlayerCricketId($cricketIdParam) : (is_numeric($rawId) ? (int)$rawId : parsePlayerCricketId($rawId));
            $name = isset($_GET['name']) ? trim($_GET['name']) : '';

            if ($id > 0) {
                $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
                $stmt->execute([$id]);
                $player = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$player && !empty($name)) {
                    $stmt = $pdo->prepare("SELECT * FROM users WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) ORDER BY (bat_matches + bat_runs + bowl_wickets) DESC, id ASC LIMIT 1");
                    $stmt->execute([$name]);
                    $player = $stmt->fetch(PDO::FETCH_ASSOC);
                }
            } else if (!empty($name)) {
                $nameAsId = parsePlayerCricketId($name);
                if ($nameAsId > 0) {
                    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
                    $stmt->execute([$nameAsId]);
                    $player = $stmt->fetch(PDO::FETCH_ASSOC);
                } else {
                    $stmt = $pdo->prepare("SELECT * FROM users WHERE name = ? ORDER BY (bat_matches + bat_runs + bowl_wickets) DESC, id ASC LIMIT 1");
                    $stmt->execute([$name]);
                    $player = $stmt->fetch(PDO::FETCH_ASSOC);
                }
            } else {
                echo json_encode(["status" => "error", "message" => "Invalid player ID or name"]);
                break;
            }
            
            if (!$player) {
                echo json_encode(["status" => "error", "message" => "Player not found"]);
                exit();
            }
            $currentUserId = (int)($_SESSION['user_id'] ?? 0);
            $isAdminSession = !empty($_SESSION['admin_logged_in']) && !empty($_SESSION['admin_verified']);
            unset($player['password'], $player['password_hash'], $player['reset_token'], $player['otp'], $player['otp_expires_at'], $player['session_token']);
            if ($currentUserId !== (int)$player['id'] && !$isAdminSession) {
                unset($player['mobile'], $player['email']);
            }
            $player['cricket_id'] = formatPlayerCode($player['id']);
            $player['is_available'] = (int)($player['is_available'] ?? 0);

            // Get followers count
            $fCnt = $pdo->prepare("SELECT COUNT(*) FROM user_followers WHERE following_id = ?");
            $fCnt->execute([$player['id']]);
            $player['followers_count'] = (int)$fCnt->fetchColumn();

            // Get following count
            $fgCnt = $pdo->prepare("SELECT COUNT(*) FROM user_followers WHERE follower_id = ?");
            $fgCnt->execute([$player['id']]);
            $player['following_count'] = (int)$fgCnt->fetchColumn();

            // Check if current user is following this player
            $currentUserId = (int)($_SESSION['user_id'] ?? 0);
            $player['is_following'] = false;
            if ($currentUserId > 0) {
                $isF = $pdo->prepare("SELECT COUNT(*) FROM user_followers WHERE follower_id = ? AND following_id = ?");
                $isF->execute([$currentUserId, $player['id']]);
                $player['is_following'] = ($isF->fetchColumn() > 0);
            }

            $reconciledStats = cricReconcilePlayerCareerFromMatches($pdo, (int)$player['id']);
            if (is_array($reconciledStats)) {
                $player = array_merge($player, $reconciledStats);
            }

            $player['style_tags'] = computePlayerStyleTags($player);
            $player['match_awards'] = syncPlayerMatchAwards($pdo, (int)$player['id']);

            $tStmt = $pdo->prepare("SELECT DISTINCT t.id, t.name, t.city, t.logo, t.status, t.created_at,
                uo.name AS owner_name,
                (SELECT u_cap.name FROM team_players tpc JOIN users u_cap ON u_cap.id = tpc.player_id WHERE tpc.team_id = t.id AND tpc.status = 'approved' AND tpc.is_captain = 1 LIMIT 1) AS captain_name,
                tp.role AS player_role, (t.owner_id = ?) AS is_owner
                FROM teams t
                LEFT JOIN users uo ON uo.id = t.owner_id
                LEFT JOIN team_players tp ON tp.team_id = t.id AND tp.player_id = ? AND tp.status = 'approved'
                WHERE t.owner_id = ? OR tp.player_id IS NOT NULL
                ORDER BY is_owner DESC, t.name ASC");
            $tStmt->execute([$player['id'], $player['id'], $player['id']]);
            $player['teams'] = $tStmt->fetchAll(PDO::FETCH_ASSOC);

            // Captain Stats (matches captained, won, lost, tied, win %, tosses won)
            $capTeamNames = [];
            $pNameLow = strtolower(trim((string)($player['name'] ?? '')));
            foreach ($player['teams'] as $ptRow) {
                if (strtolower(trim((string)($ptRow['captain_name'] ?? ''))) === $pNameLow && trim((string)($ptRow['name'] ?? '')) !== '') {
                    $capTeamNames[] = strtolower(trim((string)$ptRow['name']));
                }
            }
            $capMatches = 0; $capWon = 0; $capLost = 0; $capTied = 0; $capTossWon = 0;
            if (!empty($capTeamNames)) {
                $inPh = implode(',', array_fill(0, count($capTeamNames), '?'));
                $cmStmt = $pdo->prepare("SELECT team1, team2, winner, match_data FROM matches WHERE status IN ('completed','finalized') AND (LOWER(TRIM(team1)) IN ($inPh) OR LOWER(TRIM(team2)) IN ($inPh))");
                $cmStmt->execute(array_merge($capTeamNames, $capTeamNames));
                while ($cmRow = $cmStmt->fetch(PDO::FETCH_ASSOC)) {
                    $t1Low = strtolower(trim((string)($cmRow['team1'] ?? '')));
                    $t2Low = strtolower(trim((string)($cmRow['team2'] ?? '')));
                    $capSide = in_array($t1Low, $capTeamNames, true) ? $t1Low : (in_array($t2Low, $capTeamNames, true) ? $t2Low : '');
                    if ($capSide === '') continue;
                    $capMatches++;
                    $wLow = strtolower(trim((string)($cmRow['winner'] ?? '')));
                    if ($wLow === $capSide) $capWon++;
                    elseif (in_array($wLow, ['tie', 'tied', 'draw', 'no result'], true)) $capTied++;
                    elseif ($wLow !== '') $capLost++;

                    $md = json_decode((string)($cmRow['match_data'] ?? ''), true) ?: [];
                    $tossWinner = strtolower(trim((string)($md['tossWinner'] ?? $md['toss_winner'] ?? ($md['toss']['winner'] ?? ''))));
                    if ($tossWinner !== '' && $tossWinner === $capSide) $capTossWon++;
                }
            }
            $player['captain_stats'] = [
                'matches' => $capMatches,
                'won' => $capWon,
                'lost' => $capLost,
                'tied' => $capTied,
                'win_pct' => $capMatches > 0 ? round(($capWon / $capMatches) * 100, 1) : 0,
                'toss_won' => $capTossWon
            ];
            
            echo json_encode(["status" => "success", "player" => $player]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_player_insights':
        try {
            $rawId = $_GET['id'] ?? '';
            $id = is_numeric($rawId) ? (int)$rawId : parsePlayerCricketId($rawId);
            $name = isset($_GET['name']) ? trim((string)$_GET['name']) : '';

            $playerRow = null;
            if ($id > 0) {
                $stP = $pdo->prepare("SELECT id, name, bowling_style, bat_matches, bat_runs, bat_fours, bat_sixes, bat_balls, bowl_wickets, bowl_balls, bowl_runs FROM users WHERE id = ? LIMIT 1");
                $stP->execute([$id]);
                $playerRow = $stP->fetch(PDO::FETCH_ASSOC);
            } elseif ($name !== '') {
                $stP = $pdo->prepare("SELECT id, name, bowling_style, bat_matches, bat_runs, bat_fours, bat_sixes, bat_balls, bowl_wickets, bowl_balls, bowl_runs FROM users WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) ORDER BY (bat_matches + bat_runs + bowl_wickets) DESC, id ASC LIMIT 1");
                $stP->execute([$name]);
                $playerRow = $stP->fetch(PDO::FETCH_ASSOC);
            }

            if (!$playerRow && $name === '') {
                echo json_encode(["status" => "error", "message" => "Player ID or name required"]);
                break;
            }

            $targetId = (int)($playerRow['id'] ?? 0);
            $targetName = trim((string)($playerRow['name'] ?? $name));
            $targetNameLow = strtolower($targetName);

            $classifyBowlingPaceSpin = static function ($styleStr) {
                $s = strtolower(trim((string)$styleStr));
                if ($s === '') return 'unknown';
                if (preg_match('/spin|break|ortho|chinaman|slow|googly|leg[\s-]*spin|off[\s-]*spin/i', $s)) return 'spin';
                if (preg_match('/fast|medium|pace|seam|swing/i', $s)) return 'pace';
                return 'unknown';
            };
            $classifyDismissalType = static function ($statusStr, $descStr = '') {
                $txt = strtolower(trim((string)$statusStr . ' ' . (string)$descStr));
                if ($txt === '' || in_array(trim(strtolower((string)$statusStr)), ['not out', 'playing', 'yet to bat', 'dnb', 'retired hurt'], true)) return '';
                if (preg_match('/\brun[\s-]*out\b/i', $txt)) return 'Run Out';
                if (preg_match('/^st\s+|\bstumped\b/i', $txt)) return 'Stumped';
                if (preg_match('/hit[\s-]*wicket/i', $txt)) return 'Hit Wicket';
                if (preg_match('/\blbw\b/i', $txt)) return 'LBW';
                if (preg_match('/^c\s*&\s*b\b|^c\s+|\bcaught\b/i', $txt)) return 'Caught';
                if (preg_match('/^b\s+|\bb\s+|\bbowled\b/i', $txt)) return 'Bowled';
                return 'Other';
            };
            $resolvePhaseKey = static function ($overStr, $totalOvers) {
                $parts = explode('.', (string)$overStr);
                $ovNum = ((int)($parts[0] ?? 0)) + 1;
                $tot = max(1, (int)$totalOvers);
                $ppEnd = $tot >= 40 ? 10 : ($tot === 20 ? 6 : max(1, (int)round($tot * 0.30)));
                $deathLen = $tot >= 40 ? 10 : ($tot === 20 ? 5 : max(1, (int)round($tot * 0.20)));
                $deathStart = max($ppEnd + 1, $tot - $deathLen);
                if ($ovNum <= $ppEnd) return 'pp';
                if ($ovNum > $deathStart) return 'death';
                return 'middle';
            };

            // Build bowler pace/spin style dictionary once
            $styleMap = [];
            $uStyles = $pdo->query("SELECT id, LOWER(TRIM(name)) AS lname, bowling_style FROM users WHERE bowling_style IS NOT NULL AND TRIM(bowling_style) != ''");
            while ($ur = $uStyles->fetch(PDO::FETCH_ASSOC)) {
                $cat = $classifyBowlingPaceSpin($ur['bowling_style']);
                if ($ur['lname'] !== '') $styleMap[$ur['lname']] = $cat;
            }

            $emptyBucket = static fn() => ['runs' => 0, 'balls' => 0, 'dots' => 0, 'fours' => 0, 'sixes' => 0, 'outs' => 0, 'wides' => 0, 'noballs' => 0, 'wickets' => 0];
            $batPhases = ['pp' => $emptyBucket(), 'middle' => $emptyBucket(), 'death' => $emptyBucket()];
            $bowlPhases = ['pp' => $emptyBucket(), 'middle' => $emptyBucket(), 'death' => $emptyBucket()];
            $paceSpin = ['pace' => $emptyBucket(), 'spin' => $emptyBucket(), 'unknown' => $emptyBucket()];
            $batDismissals = [];
            $bowlDismissals = [];
            $batH2H = [];
            $bowlH2H = [];
            $batTotals = ['runs' => 0, 'balls' => 0, 'dots' => 0, 'fours' => 0, 'sixes' => 0, 'scoring_shots' => 0];
            $bowlTotals = ['runs' => 0, 'balls' => 0, 'dots' => 0, 'fours' => 0, 'sixes' => 0, 'wides' => 0, 'noballs' => 0, 'deliveries' => 0, 'wickets' => 0];

            $matchesAnalyzed = 0;
            $mStmt = $pdo->query("SELECT id, team1, team2, match_data FROM matches WHERE status IN ('completed', 'finalized', 'running', 'live') ORDER BY id DESC LIMIT 400");
            while ($mRow = $mStmt->fetch(PDO::FETCH_ASSOC)) {
                $md = json_decode((string)$mRow['match_data'], true);
                if (!is_array($md)) continue;
                $lineups = is_array($md['teamLineUp'] ?? null) ? $md['teamLineUp'] : [];

                $isParticipant = false;
                $myTeamTracks = [];
                foreach ($lineups as $tIdx => $teamArr) {
                    if (!is_array($teamArr)) continue;
                    foreach ($teamArr as $pl) {
                        $pid = (int)($pl['player_id'] ?? $pl['id'] ?? 0);
                        $pnameLow = strtolower(trim((string)($pl['playerName'] ?? $pl['name'] ?? '')));
                        if (($targetId > 0 && $pid === $targetId) || ($targetNameLow !== '' && $pnameLow === $targetNameLow)) {
                            $isParticipant = true;
                            $myTeamTracks[(int)$tIdx] = $pl;
                        }
                    }
                }
                if (!$isParticipant) continue;
                $matchesAnalyzed++;

                // Dismissal types from match lineups
                foreach ($myTeamTracks as $tIdx => $myPl) {
                    $stStr = trim((string)($myPl['status'] ?? ''));
                    if ($stStr !== '' && !in_array(strtolower($stStr), ['not out', 'playing', 'yet to bat', 'dnb', 'retired hurt'], true)) {
                        $dType = $classifyDismissalType($stStr);
                        if ($dType !== '') $batDismissals[$dType] = ($batDismissals[$dType] ?? 0) + 1;
                    }
                    $oppIdx = 1 - (int)$tIdx;
                    foreach (($lineups[$oppIdx] ?? []) as $oppPl) {
                        $oppSt = trim((string)($oppPl['status'] ?? ''));
                        if ($oppSt === '') continue;
                        $oppStLow = strtolower($oppSt);
                        if ($targetNameLow !== '' && !preg_match('/\brun[\s-]*out\b/i', $oppStLow)
                            && (str_contains($oppStLow, 'b ' . $targetNameLow) || str_contains($oppStLow, 'lbw ' . $targetNameLow))) {
                            $dType = $classifyDismissalType($oppSt);
                            if ($dType !== '') $bowlDismissals[$dType] = ($bowlDismissals[$dType] ?? 0) + 1;
                        }
                    }
                }

                // Commentary ball-by-ball aggregation
                $logs = is_array($md['commentaryHistory'] ?? null) ? $md['commentaryHistory'] : [];
                $totOvers = max(1, (int)($md['noOfOvers'] ?? 20));
                foreach ($logs as $c) {
                    if (!is_array($c)) continue;
                    $tp = strtolower(trim((string)($c['type'] ?? '')));
                    $r = (int)($c['totalRuns'] ?? 0);
                    $isWkt = !empty($c['isWicket']);
                    $descStr = (string)($c['desc'] ?? ($c['wicketDetails'] ?? ''));
                    $isRunOut = $isWkt && preg_match('/\brun[\s-]*out\b/i', $descStr);
                    $isLegal = ($tp !== 'wide' && $tp !== 'noball');
                    $isDot = ($r === 0 && !$isWkt && $isLegal);
                    $isFour = ($tp === 'four');
                    $isSix = ($tp === 'six');
                    $ph = $resolvePhaseKey($c['over'] ?? '0.1', $totOvers);

                    $cBowlId = (int)($c['bowlerId'] ?? 0);
                    $cBowlName = trim((string)($c['bowlerName'] ?? ''));
                    $cBowlLow = strtolower($cBowlName);

                    $cBatId = (int)($c['batterId'] ?? 0);
                    $cBatName = trim((string)($c['batterName'] ?? ''));
                    if ($cBatName === '' && $targetName !== '' && $cBowlLow !== $targetNameLow && stripos($descStr, $targetName) !== false && !preg_match('/\b(b|lbw|st|c)\s+' . preg_quote($targetName, '/') . '\b/i', $descStr)) {
                        $cBatName = $targetName;
                    }
                    $cBatLow = strtolower($cBatName);

                    $isMyBat = ($targetId > 0 && $cBatId === $targetId) || ($targetNameLow !== '' && $cBatLow === $targetNameLow && $cBowlLow !== $targetNameLow);
                    $isMyBowl = ($targetId > 0 && $cBowlId === $targetId) || ($targetNameLow !== '' && $cBowlLow === $targetNameLow);

                    if ($isMyBat) {
                        $batRuns = ($tp === 'bye' || $tp === 'legbye' || $tp === 'wide') ? 0 : (($tp === 'noball' && $r > 1) ? ($r - 1) : ($tp === 'noball' ? 0 : $r));
                        $batPhases[$ph]['runs'] += $batRuns;
                        if ($isLegal) $batPhases[$ph]['balls']++;
                        if ($isDot) $batPhases[$ph]['dots']++;
                        if ($isFour) $batPhases[$ph]['fours']++;
                        if ($isSix) $batPhases[$ph]['sixes']++;
                        if ($isWkt) $batPhases[$ph]['outs']++;

                        $batTotals['runs'] += $batRuns;
                        if ($isLegal) $batTotals['balls']++;
                        if ($isDot) $batTotals['dots']++;
                        if ($isFour) $batTotals['fours']++;
                        if ($isSix) $batTotals['sixes']++;
                        if ($batRuns > 0 && $isLegal) $batTotals['scoring_shots']++;

                        $styleCat = $styleMap[$cBowlLow] ?? 'unknown';
                        $paceSpin[$styleCat]['runs'] += $batRuns;
                        if ($isLegal) $paceSpin[$styleCat]['balls']++;
                        if ($isDot) $paceSpin[$styleCat]['dots']++;
                        if ($isFour) $paceSpin[$styleCat]['fours']++;
                        if ($isSix) $paceSpin[$styleCat]['sixes']++;
                        if ($isWkt && !$isRunOut) $paceSpin[$styleCat]['outs']++;

                        if ($cBowlName !== '') {
                            if (!isset($batH2H[$cBowlLow])) {
                                $batH2H[$cBowlLow] = ['name' => $cBowlName, 'style' => $styleCat, 'runs' => 0, 'balls' => 0, 'dots' => 0, 'fours' => 0, 'sixes' => 0, 'outs' => 0];
                            }
                            $batH2H[$cBowlLow]['runs'] += $batRuns;
                            if ($isLegal) $batH2H[$cBowlLow]['balls']++;
                            if ($isDot) $batH2H[$cBowlLow]['dots']++;
                            if ($isFour) $batH2H[$cBowlLow]['fours']++;
                            if ($isSix) $batH2H[$cBowlLow]['sixes']++;
                            if ($isWkt && !$isRunOut) $batH2H[$cBowlLow]['outs']++;
                        }
                    }

                    if ($isMyBowl) {
                        $bowlRunsConceded = ($tp === 'bye' || $tp === 'legbye') ? 0 : $r;
                        $bowlPhases[$ph]['runs'] += $bowlRunsConceded;
                        if ($isLegal) $bowlPhases[$ph]['balls']++;
                        if ($isDot) $bowlPhases[$ph]['dots']++;
                        if ($isFour) $bowlPhases[$ph]['fours']++;
                        if ($isSix) $bowlPhases[$ph]['sixes']++;
                        if ($tp === 'wide') $bowlPhases[$ph]['wides']++;
                        if ($tp === 'noball') $bowlPhases[$ph]['noballs']++;
                        if ($isWkt && !$isRunOut) $bowlPhases[$ph]['wickets']++;

                        $bowlTotals['deliveries']++;
                        $bowlTotals['runs'] += $bowlRunsConceded;
                        if ($isLegal) $bowlTotals['balls']++;
                        if ($isDot) $bowlTotals['dots']++;
                        if ($isFour) $bowlTotals['fours']++;
                        if ($isSix) $bowlTotals['sixes']++;
                        if ($tp === 'wide') $bowlTotals['wides']++;
                        if ($tp === 'noball') $bowlTotals['noballs']++;
                        if ($isWkt && !$isRunOut) $bowlTotals['wickets']++;

                        if ($cBatName !== '') {
                            if (!isset($bowlH2H[$cBatLow])) {
                                $bowlH2H[$cBatLow] = ['name' => $cBatName, 'runs' => 0, 'balls' => 0, 'dots' => 0, 'fours' => 0, 'sixes' => 0, 'outs' => 0];
                            }
                            $bowlH2H[$cBatLow]['runs'] += $bowlRunsConceded;
                            if ($isLegal) $bowlH2H[$cBatLow]['balls']++;
                            if ($isDot) $bowlH2H[$cBatLow]['dots']++;
                            if ($isFour) $bowlH2H[$cBatLow]['fours']++;
                            if ($isSix) $bowlH2H[$cBatLow]['sixes']++;
                            if ($isWkt && !$isRunOut) $bowlH2H[$cBatLow]['outs']++;
                        }
                    }
                }
            }

            $formatPhaseList = static function ($phasesMap, $isBowl) {
                $labels = ['pp' => 'Powerplay', 'middle' => 'Middle Overs', 'death' => 'Death Overs'];
                $out = [];
                foreach ($labels as $k => $lbl) {
                    $b = $phasesMap[$k];
                    $sr = $b['balls'] > 0 ? round(($b['runs'] * 100) / $b['balls'], 1) : 0.0;
                    $econ = $b['balls'] > 0 ? round(($b['runs'] * 6) / $b['balls'], 2) : 0.0;
                    $dotPct = $b['balls'] > 0 ? round(($b['dots'] * 100) / $b['balls'], 1) : 0.0;
                    $out[$k] = array_merge($b, ['label' => $lbl, 'sr' => $sr, 'econ' => $econ, 'dot_pct' => $dotPct, 'is_bowling' => $isBowl]);
                }
                return $out;
            };

            $formatDismissals = static function ($map) {
                arsort($map);
                $tot = array_sum($map);
                $list = [];
                foreach ($map as $t => $cnt) {
                    $list[] = ['type' => $t, 'count' => $cnt, 'pct' => $tot > 0 ? round(($cnt * 100) / $tot, 1) : 0.0];
                }
                return $list;
            };

            $batH2HList = array_values($batH2H);
            usort($batH2HList, fn($a, $b) => $b['balls'] <=> $a['balls'] ?: $b['runs'] <=> $a['runs']);
            foreach ($batH2HList as &$row) {
                $row['sr'] = $row['balls'] > 0 ? round(($row['runs'] * 100) / $row['balls'], 1) : 0.0;
            }
            unset($row);

            $bowlH2HList = array_values($bowlH2H);
            usort($bowlH2HList, fn($a, $b) => $b['balls'] <=> $a['balls'] ?: $b['outs'] <=> $a['outs']);
            foreach ($bowlH2HList as &$row) {
                $row['econ'] = $row['balls'] > 0 ? round(($row['runs'] * 6) / $row['balls'], 2) : 0.0;
            }
            unset($row);

            foreach ($paceSpin as $pk => &$pv) {
                $pv['sr'] = $pv['balls'] > 0 ? round(($pv['runs'] * 100) / $pv['balls'], 1) : 0.0;
                $pv['dot_pct'] = $pv['balls'] > 0 ? round(($pv['dots'] * 100) / $pv['balls'], 1) : 0.0;
            }
            unset($pv);

            $totBatRuns = $batTotals['runs'] > 0 ? $batTotals['runs'] : (int)($playerRow['bat_runs'] ?? 0);
            $totBatFours = $batTotals['fours'] > 0 ? $batTotals['fours'] : (int)($playerRow['bat_fours'] ?? 0);
            $totBatSixes = $batTotals['sixes'] > 0 ? $batTotals['sixes'] : (int)($playerRow['bat_sixes'] ?? 0);
            $totBatBalls = $batTotals['balls'] > 0 ? $batTotals['balls'] : (int)($playerRow['bat_balls'] ?? 0);
            $bndRunsTotal = ($totBatFours * 4) + ($totBatSixes * 6);
            $totBowlRuns = $bowlTotals['runs'] > 0 ? $bowlTotals['runs'] : (int)($playerRow['bowl_runs'] ?? 0);
            $bowlBndConceded = ($bowlTotals['fours'] * 4) + ($bowlTotals['sixes'] * 6);

            echo json_encode([
                "status" => "success",
                "player" => ["id" => $targetId, "name" => $targetName],
                "matches_analyzed" => $matchesAnalyzed,
                "batting" => [
                    "phases" => $formatPhaseList($batPhases, false),
                    "pace_spin" => $paceSpin,
                    "dismissals" => $formatDismissals($batDismissals),
                    "rates" => [
                        "balls_logged" => $batTotals['balls'],
                        "dot_pct" => $batTotals['balls'] > 0 ? round(($batTotals['dots'] * 100) / $batTotals['balls'], 1) : 0.0,
                        "scoring_shot_pct" => $batTotals['balls'] > 0 ? round(($batTotals['scoring_shots'] * 100) / $batTotals['balls'], 1) : 0.0,
                        "boundary_run_pct" => $totBatRuns > 0 ? round(($bndRunsTotal * 100) / $totBatRuns, 1) : 0.0,
                        "balls_per_boundary" => ($totBatFours + $totBatSixes) > 0 && $totBatBalls > 0 ? round($totBatBalls / ($totBatFours + $totBatSixes), 1) : null,
                        "fours" => $totBatFours,
                        "sixes" => $totBatSixes,
                        "boundary_runs" => $bndRunsTotal
                    ],
                    "h2h_bowlers" => array_slice($batH2HList, 0, 100),
                    "total_h2h_bowlers" => count($batH2HList)
                ],
                "bowling" => [
                    "phases" => $formatPhaseList($bowlPhases, true),
                    "wicket_types" => $formatDismissals($bowlDismissals),
                    "rates" => [
                        "balls_logged" => $bowlTotals['balls'],
                        "deliveries" => $bowlTotals['deliveries'],
                        "dot_pct" => $bowlTotals['balls'] > 0 ? round(($bowlTotals['dots'] * 100) / $bowlTotals['balls'], 1) : 0.0,
                        "boundary_conceded_pct" => $totBowlRuns > 0 && $bowlTotals['balls'] > 0 ? round(($bowlBndConceded * 100) / $totBowlRuns, 1) : 0.0,
                        "extras_pct" => $bowlTotals['deliveries'] > 0 ? round((($bowlTotals['wides'] + $bowlTotals['noballs']) * 100) / $bowlTotals['deliveries'], 1) : 0.0,
                        "wides" => $bowlTotals['wides'],
                        "noballs" => $bowlTotals['noballs']
                    ],
                    "h2h_batters" => array_slice($bowlH2HList, 0, 100),
                    "total_h2h_batters" => count($bowlH2HList)
                ]
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_player_connections':
        try {
            $pid = isset($_GET['id']) ? (int)$_GET['id'] : 0;
            if ($pid <= 0) {
                echo json_encode(["status" => "error", "message" => "Player ID required"]);
                break;
            }
            $fStmt = $pdo->prepare("SELECT u.id, u.name, u.profile_image, u.city, u.state, u.cricket_role
                FROM user_followers uf
                JOIN users u ON u.id = uf.follower_id
                WHERE uf.following_id = ?
                ORDER BY uf.id DESC");
            $fStmt->execute([$pid]);
            $followers = $fStmt->fetchAll(PDO::FETCH_ASSOC);

            $gStmt = $pdo->prepare("SELECT u.id, u.name, u.profile_image, u.city, u.state, u.cricket_role
                FROM user_followers uf
                JOIN users u ON u.id = uf.following_id
                WHERE uf.follower_id = ?
                ORDER BY uf.id DESC");
            $gStmt->execute([$pid]);
            $following = $gStmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                "status" => "success",
                "followers" => $followers,
                "following" => $following
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_top_performers':
        try {
            $currentUserId = (int)($_SESSION['user_id'] ?? 0);
            $filter = isset($_GET['filter']) ? trim($_GET['filter']) : 'all'; // 'all', 'tournament', 'single'
            if (!in_array($filter, ['all', 'tournament', 'single'], true)) $filter = 'all';

            if (!function_exists('cricTopPerformersCacheFile')) {
                function cricTopPerformersCacheFile(string $flt): string {
                    return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'cricdep_top_perf_' . preg_replace('/[^a-z]/', '', $flt) . '.json';
                }
            }
            if (!function_exists('cricInvalidateTopPerformersCache')) {
                function cricInvalidateTopPerformersCache(): void {
                    foreach (['all', 'tournament', 'single'] as $flt) {
                        $path = cricTopPerformersCacheFile($flt);
                        if (is_file($path)) @unlink($path);
                    }
                }
            }
            if (!function_exists('cricAttachFollowMeta')) {
                function cricAttachFollowMeta($pdo, array &$rows, int $viewerId): void {
                    $ids = array_values(array_unique(array_filter(array_map(fn($r) => (int)($r['id'] ?? 0), $rows), fn($v) => $v > 0)));
                    $counts = [];
                    $followingSet = [];
                    if ($ids) {
                        $ph = implode(',', array_fill(0, count($ids), '?'));
                        $cSt = $pdo->prepare("SELECT following_id, COUNT(*) AS total FROM user_followers WHERE following_id IN ($ph) GROUP BY following_id");
                        $cSt->execute($ids);
                        foreach ($cSt->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
                            $counts[(int)$cRow['following_id']] = (int)$cRow['total'];
                        }
                        if ($viewerId > 0) {
                            $fSt = $pdo->prepare("SELECT following_id FROM user_followers WHERE follower_id = ? AND following_id IN ($ph)");
                            $fSt->execute(array_merge([$viewerId], $ids));
                            foreach ($fSt->fetchAll(PDO::FETCH_COLUMN) as $fid) {
                                $followingSet[(int)$fid] = true;
                            }
                        }
                    }
                    foreach ($rows as &$row) {
                        $rid = (int)($row['id'] ?? 0);
                        $row['followers_count'] = $counts[$rid] ?? 0;
                        $row['is_following'] = isset($followingSet[$rid]);
                    }
                    unset($row);
                }
            }

            $cacheFile = cricTopPerformersCacheFile($filter);
            $performers = null;
            if (is_file($cacheFile) && (time() - @filemtime($cacheFile)) <= 30) {
                $cached = json_decode((string)@file_get_contents($cacheFile), true);
                if (is_array($cached)) $performers = $cached;
            }

            if ($performers === null) {
                // 1. Extract player performances directly from completed matches (Tournament, Bilateral Series & Single matches)
                $mStmt = $pdo->query("SELECT m.id, m.tournament_id, m.series_id, t.name as tournament_name, sr.name as series_name, m.match_data FROM matches m LEFT JOIN tournaments t ON m.tournament_id = t.id LEFT JOIN series sr ON sr.id = m.series_id WHERE m.status = 'completed' ORDER BY m.id DESC");
                $matchPerformers = [];

                while ($m = $mStmt->fetch(PDO::FETCH_ASSOC)) {
                    $md = json_decode($m['match_data'], true);
                    $isTourn = !empty($m['tournament_id']);
                    $isSeries = !$isTourn && !empty($m['series_id']);
                    $tName = $isTourn
                        ? ($m['tournament_name'] ? trim($m['tournament_name']) : 'Tournament')
                        : ($isSeries ? ($m['series_name'] ? trim($m['series_name']) : 'Bilateral Series') : 'Single Match');
                    $eType = $isTourn ? 'tournament' : ($isSeries ? 'series' : 'single_match');

                    if (isset($md['teamLineUp']) && is_array($md['teamLineUp'])) {
                        foreach ($md['teamLineUp'] as $team) {
                            if (!is_array($team)) continue;
                            foreach ($team as $p) {
                                $pName = trim($p['playerName'] ?? $p['name'] ?? '');
                                if (!$pName) continue;
                                $runs = (int)($p['runScored'] ?? $p['runs'] ?? 0);
                                $wkts = (int)($p['wicketTaken'] ?? $p['wicketsTaken'] ?? $p['wickets'] ?? 0);
                                $bw = $wkts;
                                $br = (int)($p['runGiven'] ?? $p['runsGiven'] ?? $p['bowlingRuns'] ?? 0);

                                // Only track players who actually scored runs or took wickets
                                if ($runs === 0 && $wkts === 0) continue;

                                $pidVal = (int)($p['player_id'] ?? $p['id'] ?? 0);
                                $pIdentity = $pidVal > 0 ? ('id_' . $pidVal) : ('nm_' . strtolower($pName));
                                $scopeKey = $isTourn ? ('tourn_' . $m['tournament_id']) : ($isSeries ? ('series_' . $m['series_id']) : ('match_' . $m['id']));
                                $key = $pIdentity . '_' . $scopeKey;
                                if (!isset($matchPerformers[$key])) {
                                    $matchPerformers[$key] = [
                                        'player_id' => $pidVal,
                                        'name' => $pName,
                                        'event_name' => $tName,
                                        'event_type' => $eType,
                                        'tournament_id' => $m['tournament_id'],
                                        'series_id' => $m['series_id'] ?? null,
                                        'bat_runs' => 0,
                                        'bowl_wickets' => 0,
                                        'bat_highest' => 0,
                                        'bat_highest_not_out' => false,
                                        'bowl_best_w' => 0,
                                        'bowl_best_r' => 0,
                                        'matches_count' => 0
                                    ];
                                }
                                $matchPerformers[$key]['bat_runs'] += $runs;
                                $matchPerformers[$key]['bowl_wickets'] += $wkts;
                                $batStatus = strtolower(trim((string)($p['status'] ?? '')));
                                $notOut = empty($p['gotOut']) && in_array($batStatus, ['not out', 'playing', 'retired hurt'], true);
                                if ($runs > $matchPerformers[$key]['bat_highest'] ||
                                    ($runs === $matchPerformers[$key]['bat_highest'] && $notOut)) {
                                    $matchPerformers[$key]['bat_highest'] = $runs;
                                    $matchPerformers[$key]['bat_highest_not_out'] = $notOut;
                                }
                                if ($bw > $matchPerformers[$key]['bowl_best_w']) {
                                    $matchPerformers[$key]['bowl_best_w'] = $bw;
                                    $matchPerformers[$key]['bowl_best_r'] = $br;
                                }
                                $matchPerformers[$key]['matches_count']++;
                            }
                        }
                    }
                }

                $performers = [];
                $seenNames = [];
                foreach ($matchPerformers as $mp) {
                    if ($filter === 'tournament' && $mp['event_type'] !== 'tournament') continue;
                    if ($filter === 'single' && $mp['event_type'] !== 'single_match') continue;

                    $mp['score'] = $mp['bat_runs'] + ($mp['bowl_wickets'] * 25);
                    $mpPid = (int)($mp['player_id'] ?? 0);
                    if ($mpPid > 0) {
                        $uStmt = $pdo->prepare("SELECT id, profile_image, bat_highest, bowl_best_w, bowl_best_r FROM users WHERE id = ? LIMIT 1");
                        $uStmt->execute([$mpPid]);
                    } else {
                        $uStmt = $pdo->prepare("SELECT id, profile_image, bat_highest, bowl_best_w, bowl_best_r FROM users WHERE LOWER(name) = ? LIMIT 1");
                        $uStmt->execute([strtolower($mp['name'])]);
                    }
                    $u = $uStmt->fetch(PDO::FETCH_ASSOC);

                    if ($u) {
                        $mp['id'] = (int)$u['id'];
                        $mp['profile_image'] = $u['profile_image'];
                        if ($mp['bat_highest'] == 0 && !empty($u['bat_highest'])) {
                            $mp['bat_highest'] = (int)$u['bat_highest'];
                            $mp['bat_highest_not_out'] = false;
                        }
                        if ($mp['bowl_best_w'] == 0 && !empty($u['bowl_best_w'])) {
                            $mp['bowl_best_w'] = (int)$u['bowl_best_w'];
                            $mp['bowl_best_r'] = (int)$u['bowl_best_r'];
                        }
                    } else {
                        $mp['id'] = 0;
                        $mp['profile_image'] = null;
                    }

                    $performers[] = $mp;
                    $seenNames[strtolower($mp['name'])] = true;
                }

                if ($filter === 'all' && count($performers) < 6) {
                    $uStmt = $pdo->query("SELECT id, name, profile_image, bat_matches, bat_runs, bowl_wickets, bat_highest, bowl_best_w, bowl_best_r, (bat_runs + (bowl_wickets * 25)) as score FROM users WHERE (bat_runs > 0 OR bowl_wickets > 0) ORDER BY score DESC LIMIT 10");
                    $fallbackUsers = $uStmt->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($fallbackUsers as $fu) {
                        if (isset($seenNames[strtolower($fu['name'])])) continue;

                        $tCheck = $pdo->prepare("SELECT t.name as tournament_name FROM tournament_teams tt JOIN tournaments t ON tt.tournament_id = t.id JOIN team_players tp ON tt.team_id = tp.team_id WHERE tp.player_id = ? LIMIT 1");
                        $tCheck->execute([$fu['id']]);
                        $tRow = $tCheck->fetch(PDO::FETCH_ASSOC);

                        $isTourn = !empty($tRow['tournament_name']);
                        $performers[] = [
                            'id' => (int)$fu['id'],
                            'name' => $fu['name'],
                            'event_name' => $isTourn ? $tRow['tournament_name'] : 'Career Top',
                            'event_type' => $isTourn ? 'tournament' : 'single_match',
                            'tournament_id' => $isTourn ? 1 : null,
                            'bat_runs' => (int)$fu['bat_runs'],
                            'bowl_wickets' => (int)$fu['bowl_wickets'],
                            'bat_highest' => (int)$fu['bat_highest'],
                            'bat_highest_not_out' => false,
                            'bowl_best_w' => (int)$fu['bowl_best_w'],
                            'bowl_best_r' => (int)$fu['bowl_best_r'],
                            'matches_count' => max(1, (int)($fu['bat_matches'] ?? 1)),
                            'score' => (int)$fu['score'],
                            'profile_image' => $fu['profile_image']
                        ];
                        $seenNames[strtolower($fu['name'])] = true;
                        if (count($performers) >= 8) break;
                    }
                }

                usort($performers, function($a, $b) {
                    return $b['score'] - $a['score'];
                });
                $performers = array_slice($performers, 0, 6);
                @file_put_contents($cacheFile, json_encode($performers));
            }

            cricAttachFollowMeta($pdo, $performers, $currentUserId);
            echo json_encode(["status" => "success", "data" => $performers]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'toggle_follow':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
            http_response_code(415);
            echo json_encode(["status" => "error", "message" => "A JSON follow request is required."]);
            break;
        }
        $authUser = requireAuthenticatedUser($pdo, "Please sign in to follow players.");
        try {
            $input = file_get_contents("php://input");
            $data = json_decode($input, true);

            $follower_id = (int)$authUser['id'];
            $following_id = (int)($data['following_id'] ?? 0);

            if ($follower_id <= 0 || $following_id <= 0) {
                echo json_encode(["status" => "error", "message" => "User ID and Target ID are required"]);
                break;
            }

            if ($follower_id === $following_id) {
                echo json_encode(["status" => "error", "message" => "You cannot follow yourself"]);
                break;
            }

            // Check if target user exists
            $uStmt = $pdo->prepare("SELECT id, name FROM users WHERE id = ?");
            $uStmt->execute([$following_id]);
            $targetUser = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (!$targetUser) {
                echo json_encode(["status" => "error", "message" => "Player not found"]);
                break;
            }

            // Check if already following
            $chkStmt = $pdo->prepare("SELECT id FROM user_followers WHERE follower_id = ? AND following_id = ?");
            $chkStmt->execute([$follower_id, $following_id]);
            $existing = $chkStmt->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                $delStmt = $pdo->prepare("DELETE FROM user_followers WHERE follower_id = ? AND following_id = ?");
                $delStmt->execute([$follower_id, $following_id]);
                $isFollowing = false;
                $msg = "Unfollowed " . $targetUser['name'];
            } else {
                $insStmt = $pdo->prepare("INSERT INTO user_followers (follower_id, following_id) VALUES (?, ?)");
                $insStmt->execute([$follower_id, $following_id]);
                $isFollowing = true;
                $msg = "Now following " . $targetUser['name'];
                $followerName = trim((string)($authUser['name'] ?? 'A player'));
                cricNotifyInbox($pdo, [$following_id], "follow:{$follower_id}", "{$followerName} started following you.", [
                    'pref_key' => 'conn_followed',
                    'meta' => ['profile_user_id' => $follower_id],
                    'reset_unread' => true,
                ]);
            }

            // Get updated follower count
            $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM user_followers WHERE following_id = ?");
            $cntStmt->execute([$following_id]);
            $followersCount = (int)$cntStmt->fetchColumn();

            echo json_encode([
                "status" => "success",
                "is_following" => $isFollowing,
                "followers_count" => $followersCount,
                "target_id" => $following_id,
                "target_name" => $targetUser['name'],
                "message" => $msg
            ]);
        } catch (PDOException $e) {
            error_log('Follow update failed: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => "Could not update follow status. Please try again."]);
        }
        break;

    case 'get_follow_status':
        try {
            $follower_id = isset($_GET['follower_id']) ? (int)$_GET['follower_id'] : 0;
            $following_id = isset($_GET['following_id']) ? (int)$_GET['following_id'] : 0;

            $isFollowing = false;
            if ($follower_id > 0 && $following_id > 0) {
                $chkStmt = $pdo->prepare("SELECT COUNT(*) FROM user_followers WHERE follower_id = ? AND following_id = ?");
                $chkStmt->execute([$follower_id, $following_id]);
                $isFollowing = ($chkStmt->fetchColumn() > 0);
            }

            $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM user_followers WHERE following_id = ?");
            $cntStmt->execute([$following_id]);
            $followersCount = (int)$cntStmt->fetchColumn();

            echo json_encode([
                "status" => "success",
                "is_following" => $isFollowing,
                "followers_count" => $followersCount
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_account':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true) ?: [];
            $uid = isset($data['user_id']) ? (int)$data['user_id'] : (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0);
            if ($uid <= 0) {
                echo json_encode(["status" => "error", "message" => "Invalid user ID"]);
                exit();
            }
            $chk = $pdo->prepare("SELECT id, role FROM users WHERE id = ? LIMIT 1");
            $chk->execute([$uid]);
            $uRow = $chk->fetch(PDO::FETCH_ASSOC);
            if (!$uRow) {
                echo json_encode(["status" => "error", "message" => "User not found"]);
                exit();
            }
            if (($uRow['role'] ?? '') === 'super_admin') {
                echo json_encode(["status" => "error", "message" => "Super Admin account cannot be self-deleted."]);
                exit();
            }

            $pdo->beginTransaction();
            $pdo->prepare("UPDATE matches SET created_by = NULL WHERE created_by = ?")->execute([$uid]);
            $pdo->prepare("UPDATE matches SET primary_scorer_id = NULL WHERE primary_scorer_id = ?")->execute([$uid]);
            $pdo->prepare("DELETE FROM team_players WHERE player_id = ?")->execute([$uid]);
            try { $pdo->prepare("DELETE FROM user_followers WHERE follower_id = ? OR following_id = ?")->execute([$uid, $uid]); } catch (Exception $e) {}
            try { $pdo->prepare("DELETE FROM player_stats WHERE player_id = ?")->execute([$uid]); } catch (Exception $e) {}
            $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$uid]);
            $pdo->commit();

            echo json_encode(["status" => "success", "message" => "Account deleted successfully."]);
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_player_profile':
        try {
            $authUser = requireAuthenticatedUser($pdo, 'Sign in to update your profile.');
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = (int)$authUser['id'];
            if ((int)($data['id'] ?? 0) !== $id) {
                echo json_encode(['status' => 'error', 'message' => 'Only your own profile can be updated here.']);
                break;
            }
            $name = formatTeamName(trim($data['name']));
            $mobile = trim($data['mobile']);
            $email = trim($data['email']);
            $dob = trim($data['dob']);
            $city = normalizePlayerLocation($data['city'] ?? null) ?? '';
            $state = normalizePlayerLocation($data['state'] ?? null) ?? '';
            $hasCountry = array_key_exists('country', $data);
            $country = $hasCountry ? normalizePlayerLocation($data['country']) : null;

            $stmt = $pdo->prepare("UPDATE users SET name = ?, mobile = ?, email = ?, dob = ?, city = ?, state = ?,
                country = CASE WHEN ? = 1 THEN ? ELSE country END WHERE id = ?");
            $stmt->execute([$name, $mobile, $email, $dob, $city, $state, (int)$hasCountry, $country, $id]);
            
            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
            $stmt->execute([$id]);
            $updated = $stmt->fetch(PDO::FETCH_ASSOC);
            
            echo json_encode(["status" => "success", "player" => $updated]);
        } catch (InvalidArgumentException $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_player_cricket':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = (int)$data['id'];
            $batting_style = trim($data['batting_style']);
            $bowling_style = trim($data['bowling_style']);
            $cricket_role = trim($data['cricket_role']);
            $jersey_number = trim($data['jersey_number']);
            $favorite_shot = trim($data['favorite_shot']);
            
            $stmt = $pdo->prepare("UPDATE users SET batting_style = ?, bowling_style = ?, cricket_role = ?, jersey_number = ?, favorite_shot = ? WHERE id = ?");
            $stmt->execute([$batting_style, $bowling_style, $cricket_role, $jersey_number, $favorite_shot, $id]);
            
            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
            $stmt->execute([$id]);
            $updated = $stmt->fetch(PDO::FETCH_ASSOC);
            
            echo json_encode(["status" => "success", "player" => $updated]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_player_media':
        try {
            $json = file_get_contents("php://input");
            if (empty($json)) {
                echo json_encode(["status" => "error", "message" => "Empty request body. Image may be too large."]);
                exit();
            }
            $data = json_decode($json, true);
            if (!$data || !isset($data['id'])) {
                echo json_encode(["status" => "error", "message" => "Invalid JSON payload."]);
                exit();
            }
            $id = (int)$data['id'];

            if (isset($data['profile_image']) && !empty($data['profile_image'])) {
                $compressed = compressBase64Image(trim($data['profile_image']), 'webp', 256, 75);
                $stmt = $pdo->prepare("UPDATE users SET profile_image = ? WHERE id = ?");
                $stmt->execute([$compressed, $id]);
            }
            if (isset($data['cover_image']) && !empty($data['cover_image'])) {
                $compressed = compressBase64Image(trim($data['cover_image']), 'webp', 720, 74);
                $stmt = $pdo->prepare("UPDATE users SET cover_image = ? WHERE id = ?");
                $stmt->execute([$compressed, $id]);
            }

            // Return fresh player data from DB
            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
            $stmt->execute([$id]);
            $updated = $stmt->fetch(PDO::FETCH_ASSOC);

            echo json_encode(["status" => "success", "player" => $updated]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;



    case 'update_player_privacy':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = (int)$data['id'];
            $privacy_profile = trim($data['privacy_profile']);
            $privacy_stats = trim($data['privacy_stats']);
            
            $stmt = $pdo->prepare("UPDATE users SET privacy_profile = ?, privacy_stats = ? WHERE id = ?");
            $stmt->execute([$privacy_profile, $privacy_stats, $id]);
            
            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
            $stmt->execute([$id]);
            $updated = $stmt->fetch(PDO::FETCH_ASSOC);
            
            echo json_encode(["status" => "success", "player" => $updated]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_leaderboard':
        try {
            $filters = [];
            foreach (['type' => 'runs', 'format' => '', 'year' => '', 'country' => '', 'state' => '', 'city' => ''] as $key => $default) {
                $input = $_GET[$key] ?? $default;
                if (!is_string($input) || strlen($input) > 400) {
                    throw new InvalidArgumentException('Invalid leaderboard filter.');
                }
                $filters[$key] = trim($input);
            }
            ['type' => $type, 'format' => $format, 'year' => $year, 'country' => $country, 'state' => $state, 'city' => $city] = $filters;
            if (!in_array($type, ['runs', 'wickets', 'mvp', 'sr', 'economy', 'bat_avg', 'bowl_avg', 'dismissals', 'catches', 'run_outs', 'stumpings'], true)
                || !in_array($format, ['', 'leather', 'tennis', 'box'], true)
                || ($year !== '' && !preg_match('/^[12]\d{3}$/D', $year))) {
                throw new InvalidArgumentException('Invalid leaderboard filter.');
            }

            $players = [];
            $locations = [];
            $blankStats = array_fill_keys([
                'bat_runs', 'bat_innings', 'bat_notouts', 'bat_balls', 'bowl_wickets', 'bowl_balls', 'bowl_runs',
                'field_catches', 'field_run_outs', 'field_stumpings',
            ], 0);
            $publicPlayers = "status = 'active' AND COALESCE(NULLIF(privacy_stats, ''), 'public') = 'public'
                AND COALESCE(NULLIF(privacy_profile, ''), 'public') = 'public'";
            $playerQuery = $pdo->query("SELECT id, name, TRIM(city) AS city, TRIM(state) AS state, TRIM(country) AS country
                FROM users WHERE $publicPlayers ORDER BY country, state, city, id");
            $locationKey = static fn($value) => mb_strtolower((string)$value, 'UTF-8');
            [$selectedCountry, $selectedState, $selectedCity] = array_map($locationKey, [$country, $state, $city]);
            foreach ($playerQuery as $player) {
                $playerCountry = $player['country'] ?? '';
                $playerState = $player['state'] ?? '';
                $playerCity = $player['city'] ?? '';
                [$countryKey, $stateKey, $cityKey] = array_map($locationKey, [$playerCountry, $playerState, $playerCity]);
                $placeKey = json_encode([$countryKey, $stateKey]);
                $locations[$placeKey] ??= ['country' => $playerCountry, 'state' => $playerState, 'cities' => []];
                if ($cityKey !== '') $locations[$placeKey]['cities'][$cityKey] ??= $playerCity;
                if (($selectedCountry !== '' && $selectedCountry !== $countryKey)
                    || ($selectedState !== '' && $selectedState !== $stateKey)
                    || ($selectedCity !== '' && $selectedCity !== $cityKey)) {
                    continue;
                }
                $players[(int)$player['id']] = $player + $blankStats;
            }
            unset($playerQuery);

            // Use the scheduled date when available; old time-only records use their recorded date.
            $seasonSql = "CASE WHEN m.start_time REGEXP '^[12][0-9]{3}-[0-9]{2}-[0-9]{2}'
                THEN LEFT(m.start_time, 4) ELSE CAST(YEAR(m.created_at) AS CHAR) END";
            $matchScope = "FROM matches m LEFT JOIN tournaments t ON t.id = m.tournament_id
                WHERE m.is_finalized = 1 AND (t.id IS NULL OR COALESCE(t.privacy, 'public') = 'public')";
            $years = $pdo->query("SELECT DISTINCT $seasonSql AS season $matchScope ORDER BY season DESC")->fetchAll(PDO::FETCH_COLUMN);
            $latestMatchStats = [];
            $comparisonMatchId = null;
            $rankingDiscipline = match ($type) {
                'runs', 'bat_avg', 'sr' => 'batting',
                'wickets', 'bowl_avg', 'economy' => 'bowling',
                'dismissals', 'catches', 'run_outs', 'stumpings' => 'fielding',
                default => 'both',
            };
            // All leaderboards use the same finalized scorecards; filters only narrow the match set.
            if ($players) {
                $query = "SELECT m.id, m.match_data, t.ball_type $matchScope";
                if ($year !== '') $query .= " AND ($seasonSql) = ?";
                $query .= " ORDER BY CASE WHEN m.start_time REGEXP '^[12][0-9]{3}-[0-9]{2}-[0-9]{2}'
                    THEN REPLACE(m.start_time, 'T', ' ') ELSE DATE_FORMAT(m.created_at, '%Y-%m-%d %H:%i:%s') END DESC, m.id DESC";
                $matchStmt = $pdo->prepare($query);
                $matchStmt->execute($year !== '' ? [$year] : []);
                foreach ($matchStmt as $record) {
                    $scorecard = json_decode($record['match_data'], true);
                    if (!is_array($scorecard['teamLineUp'] ?? null)) continue;
                    if ($format !== '') {
                        $game = strtolower(trim((string)($scorecard['matchType'] ?? $scorecard['match_type'] ?? $scorecard['type'] ?? '')));
                        $ball = strtolower(trim((string)($scorecard['ballType'] ?? $scorecard['ball_type'] ?? '')));
                        if ($ball === '') $ball = strtolower(trim((string)$record['ball_type']));
                        $recordedFormat = in_array($game, ['box', 'box cricket'], true) ? 'box' : strtok($ball, " (");
                        if ($recordedFormat !== $format) continue;
                    }
                    $matchStats = [];
                    $hasRelevantStats = false;
                    $sides = array_values($scorecard['teamLineUp']);
                    foreach ($sides as $sideIdx => $side) {
                        if (!is_array($side)) continue;
                        $sideNameMap = [];
                        $hasExplicitFielding = false;
                        foreach ($side as $line) {
                            if (!is_array($line)) continue;
                            $rawId = $line['player_id'] ?? $line['id'] ?? null;
                            $id = (is_int($rawId) || is_string($rawId)) ? filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
                            $nmKey = strtolower(trim((string)($line['name'] ?? '')));
                            if ($id !== false && $nmKey !== '' && !isset($sideNameMap[$nmKey])) {
                                $sideNameMap[$nmKey] = $id;
                            }
                            $expCat = (int)($line['catches'] ?? 0);
                            $expRo = (int)($line['runOuts'] ?? $line['run_outs'] ?? 0);
                            $expSt = (int)($line['stumpings'] ?? 0);
                            if ($expCat > 0 || $expRo > 0 || $expSt > 0) {
                                $hasExplicitFielding = true;
                            }
                            if ($id === false || !isset($players[$id])) continue;
                            $batted = !empty($line['hasBatted']);
                            $stats = [
                                'bat_runs' => (int)($line['runScored'] ?? 0),
                                'bat_balls' => (int)($line['ballFaced'] ?? 0),
                                'bat_innings' => (int)$batted,
                                'bat_notouts' => (int)($batted && in_array(strtolower($line['status'] ?? ''), ['not out', 'playing'], true)),
                                'bowl_balls' => (int)($line['ballBowled'] ?? 0),
                                'bowl_runs' => (int)($line['runGiven'] ?? 0),
                                'bowl_wickets' => (int)($line['wicketTaken'] ?? 0),
                                'field_catches' => $expCat,
                                'field_run_outs' => $expRo,
                                'field_stumpings' => $expSt,
                            ];
                            foreach ($stats as $key => $stat) {
                                $players[$id][$key] += $stat;
                                if ($comparisonMatchId === null && $stat !== 0) {
                                    $matchStats[$id][$key] = ($matchStats[$id][$key] ?? 0) + $stat;
                                    $discipline = str_starts_with($key, 'bat_') ? 'batting'
                                        : (str_starts_with($key, 'bowl_') ? 'bowling' : 'fielding');
                                    if ($rankingDiscipline === $discipline || ($rankingDiscipline === 'both' && $discipline !== 'fielding')) {
                                        $hasRelevantStats = true;
                                    }
                                }
                            }
                        }

                        // Derive catches, run outs and stumpings from opponent dismissal status strings when explicit counters are absent
                        $oppSide = $sides[1 - $sideIdx] ?? null;
                        if (!$hasExplicitFielding && is_array($oppSide) && $sideNameMap) {
                            foreach ($oppSide as $op) {
                                if (!is_array($op)) continue;
                                $stStr = trim((string)($op['status'] ?? ''));
                                if ($stStr === '') continue;
                                $fName = '';
                                $fKey = '';
                                if (preg_match('/^c\s*&\s*b\s+(.+)$/i', $stStr, $m)) {
                                    $fName = trim($m[1]);
                                    $fKey = 'field_catches';
                                } elseif (preg_match('/^c\s+(.+?)\s+b\s+.+$/i', $stStr, $m)) {
                                    $fName = trim($m[1]);
                                    $fKey = 'field_catches';
                                } elseif (preg_match('/^st\s+(.+?)\s+b\s+.+$/i', $stStr, $m)) {
                                    $fName = trim($m[1]);
                                    $fKey = 'field_stumpings';
                                } elseif (preg_match('/^run\s*out\s*\(([^)]+)\)/i', $stStr, $m)) {
                                    $fName = trim($m[1]);
                                    $fKey = 'field_run_outs';
                                }
                                if ($fName !== '' && $fKey !== '') {
                                    $fId = $sideNameMap[strtolower($fName)] ?? false;
                                    if ($fId !== false && isset($players[$fId])) {
                                        $players[$fId][$fKey]++;
                                        if ($comparisonMatchId === null) {
                                            $matchStats[$fId][$fKey] = ($matchStats[$fId][$fKey] ?? 0) + 1;
                                            if ($rankingDiscipline === 'fielding') $hasRelevantStats = true;
                                        }
                                    }
                                }
                            }
                        }
                    }
                    if ($comparisonMatchId === null && $hasRelevantStats) {
                        $latestMatchStats = $matchStats;
                        $comparisonMatchId = (int)$record['id'];
                    }
                }
            }

            $scorePlayer = static function (array $player) use ($type): ?array {
                $runs = (int)$player['bat_runs'];
                $innings = (int)$player['bat_innings'];
                $balls = (int)$player['bat_balls'];
                $notOuts = (int)$player['bat_notouts'];
                $dismissals = $innings - $notOuts;
                $wickets = (int)$player['bowl_wickets'];
                $bowlingBalls = (int)$player['bowl_balls'];
                $bowlingRuns = (int)$player['bowl_runs'];
                $catches = (int)$player['field_catches'];
                $runOuts = (int)$player['field_run_outs'];
                $stumpings = (int)$player['field_stumpings'];
                $fieldDismissals = $catches + $runOuts + $stumpings;
                $batAverage = $dismissals > 0 ? round($runs / $dismissals, 2) : null;
                $strikeRate = $balls > 0 ? round($runs * 100 / $balls, 2) : null;
                $bowlAverage = $wickets > 0 ? round($bowlingRuns / $wickets, 2) : null;
                $economy = $bowlingBalls > 0 ? round($bowlingRuns * 6 / $bowlingBalls, 2) : null;
                $value = match ($type) {
                    'runs' => $innings > 0 || $runs > 0 ? $runs : null,
                    'wickets' => $bowlingBalls > 0 || $wickets > 0 ? $wickets : null,
                    'dismissals' => $fieldDismissals > 0 ? $fieldDismissals : null,
                    'catches' => $catches > 0 ? $catches : null,
                    'run_outs' => $runOuts > 0 ? $runOuts : null,
                    'stumpings' => $stumpings > 0 ? $stumpings : null,
                    'mvp' => $innings > 0 || $bowlingBalls > 0 || $runs > 0 || $wickets > 0 ? $runs + $wickets * 25 + $notOuts * 10 : null,
                    'sr' => $runs > 100 ? $strikeRate : null,
                    'economy' => $bowlingBalls > 60 ? $economy : null,
                    'bat_avg' => $batAverage,
                    'bowl_avg' => $bowlAverage
                };
                if ($value === null) return null;
                return [
                    'id' => (int)$player['id'], 'name' => $player['name'], 'city' => $player['city'], 'state' => $player['state'],
                    'country' => $player['country'],
                    'value' => $value, 'innings' => $innings, 'runs' => $runs, 'bat_avg' => $batAverage,
                    'strike_rate' => $strikeRate, 'wickets' => $wickets, 'bowl_balls' => $bowlingBalls,
                    'bowl_runs' => $bowlingRuns, 'bowl_avg' => $bowlAverage, 'economy' => $economy,
                    'dismissals' => $fieldDismissals, 'catches' => $catches, 'run_outs' => $runOuts, 'stumpings' => $stumpings,
                    'avg' => $type === 'wickets' || $type === 'bowl_avg' ? $bowlAverage : $batAverage,
                ];
            };
            $ascending = in_array($type, ['economy', 'bowl_avg'], true);
            $rankPlayers = static function (array $rows) use ($ascending): array {
                usort($rows, static function ($left, $right) use ($ascending) {
                    $order = $left['value'] <=> $right['value'];
                    return $order === 0 ? $left['id'] <=> $right['id'] : ($ascending ? $order : -$order);
                });
                $lastValue = null;
                $ranks = [];
                foreach ($rows as $index => $player) {
                    if ($player['value'] !== $lastValue) $rank = $index + 1;
                    $lastValue = $player['value'];
                    $ranks[$player['id']] = $player + ['rank' => $rank];
                }
                return $ranks;
            };
            $currentRows = [];
            $previousRows = [];
            foreach ($players as $id => $player) {
                $current = $scorePlayer($player);
                if ($current !== null) $currentRows[] = $current;
                if ($comparisonMatchId === null) continue;
                if (isset($latestMatchStats[$id])) {
                    foreach ($latestMatchStats[$id] as $key => $stat) $player[$key] -= $stat;
                    $previous = $scorePlayer($player);
                } else {
                    $previous = $current;
                }
                if ($previous !== null) $previousRows[] = $previous;
            }
            $previousRanks = $rankPlayers($previousRows);
            $ranked = [];
            foreach ($rankPlayers($currentRows) as $id => $player) {
                if ($player['rank'] > 10) break;
                $previousRank = $previousRanks[$id]['rank'] ?? null;
                $ranked[$id] = $player + [
                    'previous_rank' => $previousRank,
                    'rank_change' => $previousRank !== null ? $previousRank - $player['rank'] : null,
                    'profile_image' => null,
                ];
            }
            if ($ranked) {
                $slots = implode(',', array_fill(0, count($ranked), '?'));
                $avatars = $pdo->prepare("SELECT id, profile_image FROM users WHERE id IN ($slots)");
                $avatars->execute(array_keys($ranked));
                foreach ($avatars as $avatar) $ranked[(int)$avatar['id']]['profile_image'] = $avatar['profile_image'];
            }
            $places = [];
            foreach ($locations as $place) {
                $place['cities'] = array_values($place['cities']);
                $places[] = $place;
            }
            echo json_encode([
                'status' => 'success',
                'data' => array_values($ranked),
                'comparison_match_id' => $comparisonMatchId,
                'filters' => ['years' => $years, 'locations' => $places],
            ]);
        } catch (InvalidArgumentException $e) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        } catch (PDOException $e) {
            error_log('Leaderboard: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => 'Leaderboard unavailable.']);
        }
        break;

    case 'compare_players':
        $authUser = requireAuthenticatedUser($pdo, 'Please sign in to compare players.');
        try {
            $viewerId = (int)$authUser['id'];
            $playerId = (int)($_GET['player_id'] ?? 0);
            $query = trim((string)($_GET['q'] ?? ''));
            $eligible = "p.id <> ? AND p.status = 'active'
                AND COALESCE(NULLIF(p.privacy_profile, ''), 'public') = 'public'
                AND COALESCE(NULLIF(p.privacy_stats, ''), 'public') = 'public'";

            if ($playerId > 0) {
                $stmt = $pdo->prepare("SELECT p.id, p.name, p.profile_image, p.bat_matches, p.bat_innings,
                    p.bat_notouts, p.bat_runs, p.bat_balls, p.bat_highest, p.bat_fifties, p.bat_hundreds,
                    p.bat_fours, p.bat_sixes, p.bowl_balls, p.bowl_runs, p.bowl_wickets, p.bowl_best_w,
                    p.bowl_best_r, p.bowl_maidens FROM users p WHERE $eligible AND p.id = ?");
                $stmt->execute([$viewerId, $playerId]);
                $player = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$player) {
                    http_response_code(404);
                    echo json_encode(['status' => 'error', 'message' => 'Player stats unavailable.']);
                    break;
                }
                echo json_encode(['status' => 'success', 'player' => $player]);
                break;
            }

            $fields = 'p.id, p.name, p.profile_image, p.cricket_role, p.city';
            if ($query === '') {
                $stmt = $pdo->prepare("SELECT $fields FROM users p WHERE $eligible AND EXISTS (
                    SELECT 1 FROM user_followers f WHERE f.following_id = p.id AND f.follower_id = ?
                ) ORDER BY p.name, p.id");
                $stmt->execute([$viewerId, $viewerId]);
            } else {
                $stmt = $pdo->prepare("SELECT $fields FROM users p WHERE $eligible AND p.name LIKE ?
                    ORDER BY p.name, p.id LIMIT 25");
                $stmt->execute([$viewerId, '%' . $query . '%']);
            }
            echo json_encode(['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => 'Could not load players.']);
        }
        break;

    case 'list_featured_players':
        try {
            $viewerId = (int)($_SESSION['user_id'] ?? 0);
            $limit = max(1, min(50, (int)($_GET['limit'] ?? 24)));
            $stmt = $pdo->query("SELECT id, name, mobile, role, cricket_role, city, profile_image, bat_matches, bat_innings, bat_runs, bowl_wickets, bat_highest, bowl_best_w, bowl_best_r, wins, mvp_points
                FROM users
                WHERE status = 'active'
                  AND COALESCE(NULLIF(privacy_profile, ''), 'public') = 'public'
                  AND (bat_runs > 0 OR bowl_wickets > 0 OR mvp_points > 0)
                ORDER BY mvp_points DESC, (bat_runs + bowl_wickets * 25) DESC, wins DESC, id ASC
                LIMIT $limit");
            $featured = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($featured as &$fp) {
                $fp['id'] = (int)$fp['id'];
                $fp['cricket_id'] = formatPlayerCode($fp['id']);
                $fp['matches_count'] = max((int)($fp['bat_matches'] ?? 0), (int)($fp['bat_innings'] ?? 0), (int)($fp['wins'] ?? 0));
                $fp['event_name'] = trim((string)($fp['cricket_role'] ?: ($fp['city'] ?: 'Career MVP')));
                $fp['score'] = (int)($fp['mvp_points'] ?: ((int)$fp['bat_runs'] + ((int)$fp['bowl_wickets'] * 25)));
            }
            unset($fp);
            if (function_exists('cricAttachFollowMeta')) {
                cricAttachFollowMeta($pdo, $featured, $viewerId);
            }
            echo json_encode(["status" => "success", "data" => $featured]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_all_players':
        try {
            $query = isset($_GET['q']) ? trim($_GET['q']) : '';
            $limit = max(1, min(100, (int)($_GET['limit'] ?? 30)));
            $offset = max(0, (int)($_GET['offset'] ?? 0));
            $fetchLimit = $limit + 1;
            if (empty($query)) {
                $stmt = $pdo->query("SELECT id, name, mobile, role, cricket_role, city, profile_image, bat_runs, bowl_wickets, bat_innings, is_available, availability_days FROM users ORDER BY (bat_runs + bowl_wickets * 20) DESC, id DESC LIMIT $fetchLimit OFFSET $offset");
            } else {
                $parsedCricketId = parsePlayerCricketId($query);
                $stmt = $pdo->prepare("SELECT id, name, mobile, role, cricket_role, city, profile_image, bat_runs, bowl_wickets, bat_innings, is_available, availability_days FROM users WHERE name LIKE ? OR mobile LIKE ? OR id = ? OR city LIKE ? OR cricket_role LIKE ? ORDER BY (id = ?) DESC, (bat_runs + bowl_wickets * 20) DESC, id DESC LIMIT $fetchLimit OFFSET $offset");
                $stmt->execute(["%$query%", "%$query%", $parsedCricketId, "%$query%", "%$query%", $parsedCricketId]);
            }
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $hasMore = count($rows) > $limit;
            $players = array_slice($rows, 0, $limit);
            foreach ($players as &$pl) {
                $pl['cricket_id'] = formatPlayerCode($pl['id']);
                $pl['is_available'] = (int)($pl['is_available'] ?? 0);
            }
            unset($pl);
            echo json_encode([
                "status" => "success",
                "data" => $players,
                "has_more" => $hasMore,
                "next_offset" => $offset + count($players)
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_players_quick_stats':
        try {
            $input = $_SERVER['REQUEST_METHOD'] === 'POST'
                ? (json_decode(file_get_contents('php://input'), true) ?: [])
                : $_GET;
            $rawIds = $input['ids'] ?? [];
            $rawNames = $input['names'] ?? [];
            if (is_string($rawIds)) $rawIds = array_filter(explode(',', $rawIds));
            if (is_string($rawNames)) $rawNames = array_filter(explode(',', $rawNames));

            $ids = array_values(array_unique(array_filter(array_map('intval', (array)$rawIds), fn($v) => $v > 0)));
            $names = [];
            foreach ((array)$rawNames as $n) {
                $clean = strtolower(trim((string)$n));
                if ($clean !== '') $names[$clean] = $clean;
            }
            $names = array_values($names);
            $ids = array_slice($ids, 0, 50);
            $names = array_slice($names, 0, 50);

            $cols = "id, name, profile_image, cricket_role, bat_matches, bat_innings, bat_runs, bat_balls, bat_notouts, bat_highest, bat_fours, bat_sixes, bowl_wickets, bowl_balls, bowl_runs, bowl_best_w, bowl_best_r, strike_rate, economy, batting_average, bowling_average";
            $rows = [];
            if ($ids) {
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $st = $pdo->prepare("SELECT $cols FROM users WHERE id IN ($ph)");
                $st->execute($ids);
                $rows = array_merge($rows, $st->fetchAll(PDO::FETCH_ASSOC));
            }
            if ($names) {
                $ph = implode(',', array_fill(0, count($names), '?'));
                $st = $pdo->prepare("SELECT $cols FROM users WHERE LOWER(TRIM(name)) IN ($ph) ORDER BY (bat_matches + bat_runs + bowl_wickets) DESC, id ASC");
                $st->execute($names);
                $rows = array_merge($rows, $st->fetchAll(PDO::FETCH_ASSOC));
            }

            $byId = [];
            $byName = [];
            foreach ($rows as $row) {
                $row['id'] = (int)$row['id'];
                $row['cricket_id'] = formatPlayerCode($row['id']);
                $byId[(string)$row['id']] = $row;
                $k = strtolower(trim((string)($row['name'] ?? '')));
                if ($k !== '' && !isset($byName[$k])) {
                    $byName[$k] = $row;
                }
            }
            echo json_encode([
                "status" => "success",
                "by_id" => (object)$byId,
                "by_name" => (object)$byName
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_teams':
        try {
            $user_id = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
            $scope = $_GET['scope'] ?? '';
            if (in_array($scope, ['scoring', 'match'], true)) {
                $authUser = requireAuthenticatedUser($pdo);
                $permission = scoringTeamPermissionSql($authUser['id']);
                $scopeFilter = $scope === 'scoring' ? " AND $permission" : '';
                $stmt = $pdo->query("SELECT t.id, t.name, t.captain, t.logo, t.city, t.address, t.is_verified, ($permission) AS can_score
                    FROM teams t WHERE t.status = 'active'$scopeFilter ORDER BY can_score DESC, t.name ASC");
            } elseif ($user_id > 0) {
                // Return only teams where this user is the owner OR a member
                $stmt = $pdo->prepare("
                    SELECT DISTINCT t.id, t.name, t.captain, t.logo, t.color, t.matches_played, t.wins, t.win_percentage, t.is_verified
                    FROM teams t
                    LEFT JOIN team_players tp ON tp.team_id = t.id AND tp.player_id = ? AND tp.status = 'approved'
                    WHERE t.status = 'active'
                      AND (t.owner_id = ? OR tp.player_id = ?)
                    ORDER BY t.name ASC
                ");
                $stmt->execute([$user_id, $user_id, $user_id]);
            } else {
                $stmt = $pdo->query("SELECT id, name, captain, logo, color, matches_played, wins, win_percentage, is_verified FROM teams WHERE status='active' ORDER BY name ASC");
            }
            $teams = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($teams as &$tm) {
                $tm['team_code'] = formatTeamCode($tm['id']);
            }
            unset($tm);
            echo json_encode(["status" => "success", "data" => $teams]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;


    case 'list_team_rankings':
        try {
            $stmt = $pdo->query("
                SELECT id, name, captain, logo, color, matches_played, wins, win_percentage, is_verified
                FROM teams
                WHERE status = 'active'
                ORDER BY wins DESC, win_percentage DESC, matches_played DESC, name ASC
                LIMIT 50
            ");
            $teams = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($teams as &$tm) {
                $tm['team_code'] = formatTeamCode($tm['id']);
            }
            unset($tm);
            echo json_encode(["status" => "success", "data" => $teams]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;


    case 'create_player_team':
        try {
            $authUser = requireAuthenticatedUser($pdo);
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $name = formatTeamName(trim($data['name'] ?? ''));
            $captain = trim($data['captain'] ?? '');
            $rawLogo = trim((string)($data['logo'] ?? ''));
            $isPlaceholderLogo = ($rawLogo === '' || preg_match('#(default_team_logo\.jpg|unsplash\.com/photo-1540747737956|assets/images/logo\.png)#i', $rawLogo));
            $logo = !$isPlaceholderLogo ? compressBase64Image($rawLogo, 'webp', 256, 75) : '';
            
            $abbreviation = isset($data['abbreviation']) ? trim($data['abbreviation']) : '';
            $home_ground = isset($data['home_ground']) ? trim($data['home_ground']) : '';
            $color = isset($data['color']) ? trim($data['color']) : '#dc2626';
            $user_id = (int)$authUser['id'];
            
            $description = isset($data['description']) ? trim($data['description']) : '';
            $address = isset($data['address']) ? trim($data['address']) : '';
            $city = isset($data['city']) ? trim($data['city']) : 'Nagpur';
            $latitude = !empty($data['latitude']) ? (float)$data['latitude'] : null;
            $longitude = !empty($data['longitude']) ? (float)$data['longitude'] : null;
            
            $pdo->beginTransaction();

            // 1. Centralized Ground Sync: check/insert into grounds table
            $ground_id = !empty($data['ground_id']) ? (int)$data['ground_id'] : null;
            if (!$ground_id && !empty($home_ground)) {
                $normGName = preg_replace('/[^a-z0-9]/', '', strtolower($home_ground));
                $stmtG = $pdo->prepare("SELECT id, latitude, longitude FROM grounds WHERE normalized_name = ? AND LOWER(city) = LOWER(?) LIMIT 1");
                $stmtG->execute([$normGName, $city]);
                $existingGround = $stmtG->fetch(PDO::FETCH_ASSOC);

                if ($existingGround) {
                    $ground_id = (int)$existingGround['id'];
                    // Update coordinates if previously empty but now pinned on map
                    if (empty($existingGround['latitude']) && $latitude !== null && $longitude !== null) {
                        $stmtUpG = $pdo->prepare("UPDATE grounds SET latitude = ?, longitude = ?, address = COALESCE(NULLIF(address, ''), ?) WHERE id = ?");
                        $stmtUpG->execute([$latitude, $longitude, $address, $ground_id]);
                    }
                } else {
                    // Create new master ground record from team's home ground
                    $stmtInsG = $pdo->prepare("INSERT INTO grounds (name, normalized_name, area, city, address, latitude, longitude, photo, pitch_type, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'assets/images/ground.jpg', 'Turf', 'approved')");
                    $stmtInsG->execute([$home_ground, $normGName, $address ?: $city, $city, $address, $latitude, $longitude]);
                    $ground_id = (int)$pdo->lastInsertId();
                }
            } else if ($ground_id && $latitude !== null && $longitude !== null) {
                $stmtUpG = $pdo->prepare("UPDATE grounds SET latitude = COALESCE(latitude, ?), longitude = COALESCE(longitude, ?), address = COALESCE(NULLIF(address, ''), ?) WHERE id = ?");
                $stmtUpG->execute([$latitude, $longitude, $address, $ground_id]);
            }
            
            // 2. Insert into teams table with ground_id
            $stmt = $pdo->prepare("INSERT INTO teams (name, abbreviation, home_ground, ground_id, color, captain, logo, description, address, city, latitude, longitude, status, owner_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?)");
            $stmt->execute([$name, $abbreviation, $home_ground, $ground_id, $color, $captain, $logo, $description, $address, $city, $latitude, $longitude, $user_id]);
            $team_id = (int)$pdo->lastInsertId();
            
            // Add the creator as the captain and owner in team_players (status=approved so they appear in squad)
            $stmt = $pdo->prepare("INSERT INTO team_players (team_id, player_id, is_captain, is_bench, role, status) VALUES (?, ?, 1, 0, 'owner', 'approved')");
            $stmt->execute([$team_id, $user_id]);
            
            $pdo->commit();
            cricNotifyAdmins($pdo, 'team_created', $team_id, 'New team created', "{$name}" . ($city !== '' ? " ({$city})" : ($home_ground !== '' ? " ({$home_ground})" : '')) . " [#{$team_id}] created by Captain {$captain}.", false);
            
            echo json_encode(["status" => "success", "message" => "Team registered successfully!", "team_id" => $team_id, "ground_id" => $ground_id]);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;


    case 'add_player_manual':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $team_id = (int)$data['team_id'];
            $name = formatTeamName(trim($data['name']));
            $role = trim($data['role']);
            
            $stmtDup = $pdo->prepare("SELECT id FROM users WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1");
            $stmtDup->execute([$name]);
            $existingManualId = $stmtDup->fetchColumn();
            if ($existingManualId) {
                $player_id = (int)$existingManualId;
            } else {
                $mockMobile = "MOCK" . rand(100000, 999999);
                $stmt = $pdo->prepare("INSERT INTO users (name, mobile, cricket_role, role, status) VALUES (?, ?, ?, 'user', 'active')");
                $stmt->execute([$name, $mockMobile, $role]);
                $player_id = (int)$pdo->lastInsertId();
            }
            
            $stmt = $pdo->prepare("INSERT INTO team_players (team_id, player_id) VALUES (?, ?)");
            $stmt->execute([$team_id, $player_id]);
            try {
                $tNmSt = $pdo->prepare("SELECT name FROM teams WHERE id = ? LIMIT 1");
                $tNmSt->execute([$team_id]);
                $tmLabel = (string)($tNmSt->fetchColumn() ?: "Team #{$team_id}");
                if (!$existingManualId) {
                    cricNotifyAdmins($pdo, 'player_added', $player_id, 'New player added', "{$name} ({$role}) added manually to {$tmLabel} [#{$player_id}].", false);
                } else {
                    cricNotifyAdmins($pdo, 'player_joined_team', $team_id, 'Player added to team', "{$name} ({$role}) joined {$tmLabel} [#{$team_id}].", false);
                }
                if (function_exists('cricNotifyPlayerAddedToTeam')) {
                    $actorId = (int)($_SESSION['user_id'] ?? ($data['user_id'] ?? 0));
                    cricNotifyPlayerAddedToTeam($pdo, $team_id, $player_id, $actorId, '', $tmLabel);
                }
            } catch (Throwable $ignore) {}
            
            echo json_encode(["status" => "success", "message" => "Manual player added successfully"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_team_players':
    case 'get_team_squad':
        try {
            $team_id = isset($_GET['team_id']) ? (int)$_GET['team_id'] : 0;
            $team_name = isset($_GET['team_name']) ? trim($_GET['team_name']) : '';
            if ($team_id <= 0 && !empty($team_name)) {
                $stmtTeam = $pdo->prepare("SELECT id FROM teams WHERE name = ? LIMIT 1");
                $stmtTeam->execute([$team_name]);
                $team_id = (int)$stmtTeam->fetchColumn();
            }

            $stmt = $pdo->prepare("SELECT u.id, u.name, u.mobile, u.profile_image, u.cricket_role, u.batting_style, u.bowling_style, u.bat_matches, u.bat_innings, u.bat_notouts, u.bat_runs, u.bat_balls, u.bat_fours, u.bat_sixes, u.bowl_wickets, u.bowl_balls, u.bowl_runs, tp.is_captain, tp.is_vice_captain, tp.is_bench FROM team_players tp JOIN users u ON tp.player_id = u.id WHERE tp.team_id = ? AND tp.status = 'approved'");
            $stmt->execute([$team_id]);
            $squad = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($squad as &$sq) {
                $sq['style_tags'] = computePlayerStyleTags($sq);
            }
            unset($sq);

            // Fetch team logo too
            $stmtLogo = $pdo->prepare("SELECT logo FROM teams WHERE id = ?");
            $stmtLogo->execute([$team_id]);
            $logo = $stmtLogo->fetchColumn() ?: '';

            echo json_encode([
                "status" => "success",
                "data" => $squad,
                "logo" => $logo
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'verify_otp_and_link':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $mobile = trim($data['mobile']);
            $otp = trim($data['otp']);
            $claim_id = isset($data['claim_id']) ? (int)$data['claim_id'] : 0;
            
            // Mock OTP check: any 4 digit code is accepted for demo purposes
            if (strlen($otp) !== 4) {
                echo json_encode(["status" => "error", "message" => "Invalid OTP format"]);
                exit();
            }
            
            if ($claim_id > 0) {
                // Claiming an existing guest profile
                $stmt = $pdo->prepare("UPDATE users SET mobile = ?, role = 'user' WHERE id = ? AND role = 'guest'");
                $stmt->execute([$mobile, $claim_id]);
                if ($stmt->rowCount() > 0) {
                    echo json_encode(["status" => "success", "message" => "Profile claimed successfully!", "player_id" => $claim_id]);
                } else {
                    echo json_encode(["status" => "error", "message" => "Could not claim profile. Either it is not a guest or mobile number is already taken."]);
                }
            } else {
                // Check if user already exists
                $stmt = $pdo->prepare("SELECT id FROM users WHERE mobile = ?");
                $stmt->execute([$mobile]);
                $existing = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($existing) {
                    echo json_encode(["status" => "success", "message" => "User linked successfully!", "player_id" => $existing['id']]);
                } else {
                    // Create new user
                    $name = isset($data['name']) && !empty($data['name']) ? trim($data['name']) : "New Player";
                    $stmt = $pdo->prepare("INSERT INTO users (name, mobile, role, status) VALUES (?, ?, 'user', 'active')");
                    $stmt->execute([$name, $mobile]);
                    $new_id = $pdo->lastInsertId();
                    cricNotifyAdmins($pdo, 'player_added', (int)$new_id, 'New player created', "{$name} ({$mobile}) registered [#{$new_id}].", false);
                    echo json_encode(["status" => "success", "message" => "New user verified and created!", "player_id" => $new_id]);
                }
            }
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'create_guest_player':
        try {
            $authUser = requireAuthenticatedUser($pdo);
            $json = file_get_contents("php://input");
            $data = json_decode($json, true) ?: [];
            $name = formatTeamName(trim($data['name'] ?? ''));
            if (empty($name)) {
                echo json_encode(["status" => "error", "message" => "Player name is required"]);
                break;
            }
            $team_id = isset($data['team_id']) ? (int)$data['team_id'] : 0;
            if ($team_id > 0) {
                $permission = scoringTeamPermissionSql($authUser['id']);
                $stmtPermission = $pdo->prepare("SELECT 1 FROM teams t WHERE t.id = ? AND t.status = 'active' AND $permission");
                $stmtPermission->execute([$team_id]);
                if (!$stmtPermission->fetchColumn()) {
                    http_response_code(403);
                    echo json_encode(["status" => "error", "message" => "You cannot edit this team's registered roster."]);
                    break;
                }
            }
            $role = trim($data['role'] ?? 'All Rounder');
            $customMobile = preg_replace('/\D/', '', trim((string)($data['mobile'] ?? '')));
            if (strlen($customMobile) === 12 && strpos($customMobile, '91') === 0) $customMobile = substr($customMobile, 2);
            $hasRealMobile = ($customMobile !== '' && preg_match('/^\d{10}$/', $customMobile) === 1);

            $mobileToSave = $hasRealMobile
                ? $customMobile
                : "G_" . rand(1000, 9999) . substr((string)time(), -7);

            $pdo->beginTransaction();

            // Match by normalized mobile when 10-digit mobile is provided; otherwise match legacy guest by name
            $existingUserId = 0;
            if ($hasRealMobile) {
                $stmtCheck = $pdo->prepare("SELECT id FROM users WHERE REPLACE(REPLACE(REPLACE(mobile, '+', ''), ' ', ''), '-', '') IN (?, ?) ORDER BY id ASC LIMIT 1");
                $stmtCheck->execute([$customMobile, '91' . $customMobile]);
                $existingUserId = (int)$stmtCheck->fetchColumn();
            } else {
                $stmtCheck = $pdo->prepare("SELECT id FROM users WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1");
                $stmtCheck->execute([$name]);
                $existingUserId = (int)$stmtCheck->fetchColumn();
            }

            if ($existingUserId) {
                $player_id = $existingUserId;
                $stmtUp = $pdo->prepare("UPDATE users SET name = COALESCE(NULLIF(name, ''), ?), cricket_role = COALESCE(NULLIF(?, ''), cricket_role)" . ($hasRealMobile ? ", role = CASE WHEN role = 'guest' THEN 'user' ELSE role END" : "") . " WHERE id = ?");
                $stmtUp->execute([$name, $role, $player_id]);
            } else {
                $assignRole = $hasRealMobile ? 'user' : 'guest';
                $stmt = $pdo->prepare("INSERT INTO users (name, mobile, role, cricket_role, status) VALUES (?, ?, ?, ?, 'active')");
                $stmt->execute([$name, $mobileToSave, $assignRole, $role]);
                $player_id = (int)$pdo->lastInsertId();
            }
            
            if ($team_id > 0) {
                $stmt = $pdo->prepare("INSERT INTO team_players (team_id, player_id, is_captain, is_bench, role, status) VALUES (?, ?, 0, 0, 'member', 'approved') ON DUPLICATE KEY UPDATE status = 'approved'");
                $stmt->execute([$team_id, $player_id]);
            }
            
            $pdo->commit();
            if (empty($existingUserId)) {
                cricNotifyAdmins($pdo, 'player_added', $player_id, 'New player added', "{$name} ({$role}) added" . ($team_id > 0 ? " to Team #{$team_id}" : '') . " [#{$player_id}].", false);
            } elseif ($team_id > 0) {
                cricNotifyAdmins($pdo, 'player_joined_team', $team_id, 'Player added to team', "{$name} added to Team #{$team_id}.", false);
            }
            if ($team_id > 0 && function_exists('cricNotifyPlayerAddedToTeam')) {
                cricNotifyPlayerAddedToTeam($pdo, $team_id, $player_id, (int)$authUser['id'], trim((string)($authUser['name'] ?? '')));
            }
            echo json_encode(["status" => "success", "message" => "Player created successfully", "player_id" => $player_id]);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'add_team_player':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $team_id = (int)$data['team_id'];
            $player_id = (int)$data['player_id'];
            $user_id = isset($data['user_id']) ? (int)$data['user_id'] : 0;
            
            if (!checkTeamPermission($pdo, $team_id, $user_id, ['owner', 'admin'])) {
                echo json_encode(["status" => "error", "message" => "Unauthorized. Only Owner or Admin can add players."]);
                exit();
            }
            
            // Check if player is already registered in this team's squad
            $stmtCheck = $pdo->prepare("SELECT role, status FROM team_players WHERE team_id = ? AND player_id = ?");
            $stmtCheck->execute([$team_id, $player_id]);
            $existing = $stmtCheck->fetch(PDO::FETCH_ASSOC);

            if ($existing && $existing['status'] === 'approved') {
                echo json_encode(["status" => "error", "message" => "Player is already registered in this team's squad!"]);
                exit();
            }
            
            $stmt = $pdo->prepare("INSERT INTO team_players (team_id, player_id, is_captain, is_bench, role, status) VALUES (?, ?, 0, 0, 'member', 'approved') ON DUPLICATE KEY UPDATE status='approved'");
            $stmt->execute([$team_id, $player_id]);
            try {
                $pSt = $pdo->prepare("SELECT name FROM users WHERE id = ? LIMIT 1");
                $pSt->execute([$player_id]);
                $tSt = $pdo->prepare("SELECT name FROM teams WHERE id = ? LIMIT 1");
                $tSt->execute([$team_id]);
                $pNm = (string)($pSt->fetchColumn() ?: "Player #{$player_id}");
                $tNm = (string)($tSt->fetchColumn() ?: "Team #{$team_id}");
                cricNotifyAdmins($pdo, 'player_joined_team', $team_id, 'Player added to team', "{$pNm} added to squad of {$tNm} [#{$team_id}].", false);
                $actorId = (int)($_SESSION['user_id'] ?? 0) ?: $user_id;
                if (function_exists('cricNotifyPlayerAddedToTeam')) {
                    cricNotifyPlayerAddedToTeam($pdo, $team_id, $player_id, $actorId, '', $tNm);
                }
            } catch (Throwable $ignore) {}
            
            echo json_encode(["status" => "success", "message" => "Player added to squad"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'search_player_by_mobile':
        try {
            $mobile = isset($_GET['mobile']) ? trim($_GET['mobile']) : '';
            $team_id = isset($_GET['team_id']) ? (int)$_GET['team_id'] : 0;
            if (empty($mobile)) {
                echo json_encode(["status" => "error", "message" => "Mobile number or Cricket ID is required"]);
                exit();
            }
            $parsedCricketId = parsePlayerCricketId($mobile);
            if ($parsedCricketId > 0 && !preg_match('/^\d{10}$/', $mobile)) {
                $stmt = $pdo->prepare("SELECT id, name, mobile, role, cricket_role, profile_image, bat_runs, bowl_wickets, bat_innings, city, is_available FROM users WHERE id = ? LIMIT 1");
                $stmt->execute([$parsedCricketId]);
            } else {
                $stmt = $pdo->prepare("SELECT id, name, mobile, role, cricket_role, profile_image, bat_runs, bowl_wickets, bat_innings, city, is_available FROM users WHERE mobile = ? LIMIT 1");
                $stmt->execute([$mobile]);
            }
            $player = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($player) {
                $player['cricket_id'] = formatPlayerCode($player['id']);
                $player['is_available'] = (int)($player['is_available'] ?? 0);
                $already_in_team = false;
                if ($team_id > 0) {
                    $stmtCheck = $pdo->prepare("SELECT 1 FROM team_players WHERE team_id = ? AND player_id = ? AND status = 'approved' LIMIT 1");
                    $stmtCheck->execute([$team_id, (int)$player['id']]);
                    if ($stmtCheck->fetchColumn()) {
                        $already_in_team = true;
                    }
                }
                $player['already_in_team'] = $already_in_team;
                echo json_encode(["status" => "success", "data" => $player]);
            } else {
                echo json_encode(["status" => "success", "data" => null]);
            }
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_pending_requests':
        try {
            header('Cache-Control: no-store');
            requireAuthenticatedUser($pdo);
            $team_id = filter_var($_GET['team_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$team_id) {
                http_response_code(400);
                echo json_encode(["status" => "error", "message" => "Invalid team ID."]);
                break;
            }
            if (!canManageTeamJoinRequests($pdo, $team_id)) {
                http_response_code(403);
                echo json_encode(["status" => "error", "message" => "Only the team owner or captain can view join requests."]);
                break;
            }

            $stmt = $pdo->prepare("SELECT r.id AS request_id, r.requested_at, u.id, u.name, u.profile_image,
                u.cricket_role, u.batting_style, u.bowling_style, u.city, u.bat_matches, u.bat_runs, u.bowl_wickets
                FROM team_join_requests r JOIN users u ON r.player_id = u.id
                WHERE r.team_id = ? AND r.status = 'pending' AND u.status = 'active'
                ORDER BY r.requested_at, r.id");
            $stmt->execute([$team_id]);
            $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(["status" => "success", "data" => $requests]);
        } catch (PDOException $e) {
            http_response_code(500);
            error_log('Team join request list failed: ' . $e->getMessage());
            echo json_encode(["status" => "error", "message" => "Could not load join requests."]);
        }
        break;

    case 'request_join_team':
    case 'approve_join_request':
    case 'reject_join_request':
        $authUser = requireAuthenticatedUser($pdo);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' ||
            strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0])) !== 'application/json') {
            http_response_code(415);
            echo json_encode(["status" => "error", "message" => "Send this request as JSON."]);
            break;
        }
        $data = json_decode(file_get_contents("php://input"), true);
        $idOptions = ['options' => ['min_range' => 1]];
        $team_id = filter_var($data['team_id'] ?? null, FILTER_VALIDATE_INT, $idOptions);
        $request_id = filter_var($data['request_id'] ?? null, FILTER_VALIDATE_INT, $idOptions);
        $actorId = (int)$authUser['id'];
        $submitting = $action === 'request_join_team';
        if (!$team_id || (!$submitting && !$request_id)) {
            http_response_code(400);
            echo json_encode(["status" => "error", "message" => "Invalid team or request ID."]);
            break;
        }
        if ($authUser['status'] !== 'active') {
            http_response_code(403);
            echo json_encode(["status" => "error", "message" => "An active account is required."]);
            break;
        }
        try {
            ensureNotificationInbox($pdo);
            $pdo->beginTransaction();
            $teamStmt = $pdo->prepare("SELECT name, owner_id FROM teams WHERE id = ? AND status = 'active' FOR UPDATE");
            $teamStmt->execute([$team_id]);
            $team = $teamStmt->fetch(PDO::FETCH_ASSOC);
            if (!$team) {
                $pdo->rollBack();
                http_response_code(404);
                echo json_encode(["status" => "error", "message" => "Active team not found."]);
                break;
            }

            if ($submitting) {
                $membership = $pdo->prepare("SELECT 1 FROM team_players WHERE team_id = ? AND player_id = ? AND status = 'approved'");
                $membership->execute([$team_id, $actorId]);
                if ((int)$team['owner_id'] === $actorId || $membership->fetchColumn()) {
                    $pdo->rollBack();
                    http_response_code(409);
                    echo json_encode(["status" => "error", "message" => "You are already a member of this team."]);
                    break;
                }
                $stmt = $pdo->prepare("SELECT id FROM team_join_requests WHERE team_id = ? AND pending_player_id = ?");
                $stmt->execute([$team_id, $actorId]);
                $request_id = $stmt->fetchColumn();
                if ($request_id) {
                    $pdo->commit();
                    echo json_encode(["status" => "success", "request_id" => (int)$request_id,
                        "message" => "Your join request is already pending."]);
                    break;
                }
                $stmt = $pdo->prepare("INSERT INTO team_join_requests (team_id, player_id) VALUES (?, ?)");
                $stmt->execute([$team_id, $actorId]);
                $request_id = (int)$pdo->lastInsertId();
                syncPendingTeamJoinAlerts($pdo, null, $team_id, $actorId);
                syncPendingTeamJoinReceipt($pdo, $actorId, $team_id);
                $pdo->commit();
                echo json_encode(["status" => "success", "request_id" => $request_id,
                    "message" => "Join request sent to team management."]);
                break;
            }
            if (!canManageTeamJoinRequests($pdo, $team_id)) {
                $pdo->rollBack();
                http_response_code(403);
                echo json_encode(["status" => "error", "message" => "Only the team owner or captain can decide join requests."]);
                break;
            }
            $stmt = $pdo->prepare("SELECT r.player_id, r.status FROM team_join_requests r
                JOIN users u ON u.id = r.player_id AND u.status = 'active'
                WHERE r.id = ? AND r.team_id = ? FOR UPDATE");
            $stmt->execute([$request_id, $team_id]);
            $request = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$request) {
                $pdo->rollBack();
                http_response_code(404);
                echo json_encode(["status" => "error", "message" => "Join request not found."]);
                break;
            }
            $player_id = (int)$request['player_id'];
            if ($actorId === $player_id) {
                $pdo->rollBack();
                http_response_code(403);
                echo json_encode(["status" => "error", "message" => "You cannot decide your own join request."]);
                break;
            }
            if ($request['status'] !== 'pending') {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode(["status" => "error", "message" => "This join request has already been handled."]);
                break;
            }
            $approved = $action === 'approve_join_request';
            $decision = $approved ? 'approved' : 'rejected';
            if ($approved) {
                $membership = $pdo->prepare("INSERT INTO team_players (team_id, player_id, status)
                    VALUES (?, ?, 'approved') ON DUPLICATE KEY UPDATE status = 'approved'");
                $membership->execute([$team_id, $player_id]);
            }
            $stmt = $pdo->prepare("UPDATE team_join_requests SET status = ?, decided_by = ?, decided_at = CURRENT_TIMESTAMP WHERE id = ?");
            $stmt->execute([$decision, $actorId, $request_id]);
            $message = "Your request to join {$team['name']} was $decision.";
            addInboxNotifications($pdo, [$player_id], "team_join_result:$team_id:request-$request_id", $message);
            $pdo->commit();
            if ($approved) {
                cricNotifyAdmins($pdo, 'player_joined_team', $team_id, 'Player joined team', "Player #{$player_id} approved into {$team['name']} [#{$team_id}].", false);
            }
            echo json_encode(["status" => "success", "message" => "Request $decision"]);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            http_response_code(500);
            error_log('Team join request write failed: ' . $e->getMessage());
            echo json_encode(["status" => "error", "message" => "Could not save the join request. Please try again."]);
        }
        break;

    case 'remove_team_player':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $team_id = (int)$data['team_id'];
            $player_id = (int)$data['player_id'];
            $user_id = isset($data['user_id']) ? (int)$data['user_id'] : 0;
            
            if (!checkTeamPermission($pdo, $team_id, $user_id, ['owner', 'admin'])) {
                echo json_encode(["status" => "error", "message" => "Unauthorized. Only Owner or Admin can remove players."]);
                exit();
            }
            
            $stmt = $pdo->prepare("DELETE FROM team_players WHERE team_id = ? AND player_id = ?");
            $stmt->execute([$team_id, $player_id]);
            
            echo json_encode(["status" => "success", "message" => "Player removed from squad"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'toggle_team_captain':
        try {
            $authUser = requireAuthenticatedUser($pdo);
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' || strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
                http_response_code(415);
                echo json_encode(["status" => "error", "message" => "Send this request as JSON."]);
                break;
            }
            $data = json_decode(file_get_contents("php://input"), true);
            $team_id = filter_var($data['team_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $player_id = filter_var($data['player_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $is_captain = filter_var($data['is_captain'] ?? null, FILTER_VALIDATE_INT);
            if (!$team_id || !$player_id || !in_array($is_captain, [0, 1], true)) {
                echo json_encode(["status" => "error", "message" => "Invalid team, player or captain status."]);
                break;
            }
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT owner_id FROM teams WHERE id = ? AND status = 'active' FOR UPDATE");
            $stmt->execute([$team_id]);
            if ((int)$stmt->fetchColumn() !== (int)$authUser['id'] || $authUser['status'] !== 'active') {
                $pdo->rollBack();
                echo json_encode(["status" => "error", "message" => "Only the team owner can change captain."]);
                break;
            }
            $stmt = $pdo->prepare("SELECT u.name FROM team_players tp JOIN users u ON u.id = tp.player_id
                WHERE tp.team_id = ? AND tp.player_id = ? AND tp.status = 'approved' AND u.status = 'active' FOR UPDATE");
            $stmt->execute([$team_id, $player_id]);
            $playerName = $stmt->fetchColumn();
            if ($playerName === false) {
                $pdo->rollBack();
                echo json_encode(["status" => "error", "message" => "Select an active member of this team."]);
                break;
            }
            if ($is_captain === 1) {
                $stmt = $pdo->prepare("UPDATE team_players SET is_captain = 0 WHERE team_id = ?");
                $stmt->execute([$team_id]);
            }
            $stmt = $pdo->prepare("UPDATE team_players SET is_captain = ? WHERE team_id = ? AND player_id = ?");
            $stmt->execute([$is_captain, $team_id, $player_id]);
            $stmt = $pdo->prepare($is_captain === 1
                ? "UPDATE teams SET captain = ? WHERE id = ?"
                : "UPDATE teams SET captain = NULL WHERE id = ? AND captain = ?");
            $stmt->execute($is_captain === 1 ? [$playerName, $team_id] : [$team_id, $playerName]);
            $pdo->commit();
            echo json_encode(["status" => "success", "message" => "Captain status updated"]);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Team captain update failed: ' . $e->getMessage());
            echo json_encode(["status" => "error", "message" => "Could not update team captain."]);
        }
        break;

    case 'toggle_team_vice_captain':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $team_id = (int)$data['team_id'];
            $player_id = (int)$data['player_id'];
            $is_vice_captain = (int)$data['is_vice_captain'];
            $user_id = isset($data['user_id']) ? (int)$data['user_id'] : 0;
            
            if (!checkTeamPermission($pdo, $team_id, $user_id, ['owner', 'admin'])) {
                echo json_encode(["status" => "error", "message" => "Unauthorized. Only Owner and Admins can change Vice Captain."]);
                exit();
            }
            
            if ($is_vice_captain === 1) {
                $stmt = $pdo->prepare("UPDATE team_players SET is_vice_captain = 0 WHERE team_id = ?");
                $stmt->execute([$team_id]);
            }
            
            $stmt = $pdo->prepare("UPDATE team_players SET is_vice_captain = ? WHERE team_id = ? AND player_id = ?");
            $stmt->execute([$is_vice_captain, $team_id, $player_id]);
            
            echo json_encode(["status" => "success", "message" => "Vice Captain status updated"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'toggle_team_bench':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $team_id = (int)$data['team_id'];
            $player_id = (int)$data['player_id'];
            $is_bench = (int)$data['is_bench'];
            $user_id = isset($data['user_id']) ? (int)$data['user_id'] : 0;
            
            if (!checkTeamPermission($pdo, $team_id, $user_id, ['owner', 'admin'])) {
                echo json_encode(["status" => "error", "message" => "Unauthorized. Only Owner or Admin can manage bench status."]);
                exit();
            }
            
            $stmt = $pdo->prepare("UPDATE team_players SET is_bench = ? WHERE team_id = ? AND player_id = ?");
            $stmt->execute([$is_bench, $team_id, $player_id]);
            
            echo json_encode(["status" => "success", "message" => "Bench status updated"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    // ==========================================
    // TOURNAMENT MODULE API ENDPOINTS
    // ==========================================

    case 'tournament_dashboard_stats':
        try {
            $authUser = requireAuthenticatedUser($pdo);
            $user_id = (int)$authUser['id'];
            $isAdmin = in_array(strtolower($authUser['role'] ?? ''), ['admin', 'super_admin'], true);
            $scope = $isAdmin ? '' : " AND (
                t.created_by = $user_id
                OR EXISTS (SELECT 1 FROM tournament_teams tt
                    JOIN teams tm ON tm.id = tt.team_id
                    WHERE tt.tournament_id = t.id AND tt.status = 'approved'
                    AND (tm.owner_id = $user_id OR EXISTS (SELECT 1 FROM team_players tp
                        WHERE tp.team_id = tt.team_id AND tp.player_id = $user_id AND tp.status = 'approved')))
                OR EXISTS (SELECT 1 FROM matches own_match WHERE own_match.tournament_id = t.id
                    AND (own_match.created_by = $user_id OR own_match.primary_scorer_id = $user_id
                        OR FIND_IN_SET($user_id, REPLACE(COALESCE(own_match.assistant_scorer_ids, ''), ' ', ''))))
            )";
            $approvalScope = $isAdmin ? '' : " AND t.created_by = $user_id";
            $activityScope = $isAdmin ? '' : " WHERE a.user_id = $user_id";

            // Auto-heal / sync tournament status based on actual fixture completion (ONLY when Final is completed)
            $pdo->exec("UPDATE tournaments t 
                SET t.status = 'completed' 
                WHERE (t.status != 'completed' OR t.status IS NULL) 
                  AND (SELECT COUNT(*) FROM matches m WHERE m.tournament_id = t.id AND (LOWER(m.stage) = 'final' OR (LOWER(m.round_name) LIKE '%final%' AND LOWER(m.round_name) NOT LIKE '%semi%' AND LOWER(m.round_name) NOT LIKE '%quarter%')) AND m.status = 'completed') > 0 
                  AND (SELECT COUNT(*) FROM matches m WHERE m.tournament_id = t.id AND m.status NOT IN ('completed', 'abandoned', 'cancelled')) = 0");

            $pdo->exec("UPDATE tournaments t 
                SET t.status = 'live' 
                WHERE t.status NOT IN ('completed') 
                  AND (SELECT COUNT(*) FROM matches m WHERE m.tournament_id = t.id AND m.status = 'running') > 0");

            $pdo->exec("UPDATE tournaments t 
                SET t.status = 'active' 
                WHERE t.status NOT IN ('completed', 'live') 
                  AND (SELECT COUNT(*) FROM matches m WHERE m.tournament_id = t.id AND m.status = 'completed') > 0
                  AND (SELECT COUNT(*) FROM matches m WHERE m.tournament_id = t.id AND m.status = 'upcoming') > 0");

            // KPI Counts
            $totalTournaments = (int)$pdo->query("SELECT COUNT(*) FROM tournaments t WHERE t.is_archived = 0 AND t.status != 'pending_approval' $scope")->fetchColumn();
            $activeTournaments = (int)$pdo->query("SELECT COUNT(*) FROM tournaments t WHERE t.is_archived = 0 AND t.status IN ('live', 'ongoing', 'active') $scope")->fetchColumn();
            $upcomingTournaments = (int)$pdo->query("SELECT COUNT(*) FROM tournaments t WHERE t.is_archived = 0 AND t.status = 'upcoming' $scope")->fetchColumn();
            $completedTournaments = (int)$pdo->query("SELECT COUNT(*) FROM tournaments t WHERE t.is_archived = 0 AND t.status = 'completed' $scope")->fetchColumn();
            $draftTournaments = (int)$pdo->query("SELECT COUNT(*) FROM tournaments t WHERE t.is_archived = 0 AND t.status = 'draft' $scope")->fetchColumn();
            $archivedTournaments = (int)$pdo->query("SELECT COUNT(*) FROM tournaments t WHERE (t.is_archived = 1 OR t.status = 'archived') $scope")->fetchColumn();

            $totalTeams = (int)$pdo->query("SELECT COUNT(DISTINCT tt.team_id) FROM tournament_teams tt JOIN tournaments t ON t.id = tt.tournament_id WHERE tt.status = 'approved' $scope")->fetchColumn();
            $matchCounts = $pdo->query("SELECT COUNT(*) AS total,
                SUM(m.status = 'running') AS live, SUM(m.status IN ('completed', 'finalized')) AS completed,
                SUM(m.status IN ('upcoming', 'scheduled')) AS upcoming
                FROM matches m JOIN tournaments t ON t.id = m.tournament_id WHERE 1=1 $scope")->fetch(PDO::FETCH_ASSOC);
            $totalMatches = (int)$matchCounts['total'];
            $liveMatches = (int)$matchCounts['live'];
            $completedMatches = (int)$matchCounts['completed'];
            $upcomingMatches = (int)$matchCounts['upcoming'];

            // Active + Completed tournaments list with real progress %
            $stmt = $pdo->query("SELECT t.*, 
                (SELECT COUNT(*) FROM tournament_teams tt WHERE tt.tournament_id = t.id AND tt.status = 'approved') as registered_teams,
                (SELECT COUNT(*) FROM matches m WHERE m.tournament_id = t.id) as total_fixtures,
                (SELECT COUNT(*) FROM matches m WHERE m.tournament_id = t.id AND m.status = 'completed') as finished_fixtures
                FROM tournaments t 
                WHERE t.is_archived = 0 AND t.status NOT IN ('draft', 'pending_approval') $scope
                ORDER BY t.start_date DESC LIMIT 5");
            $activeTournamentsList = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Upcoming tournaments list
            $stmt = $pdo->query("SELECT t.*, 
                (SELECT COUNT(*) FROM tournament_teams tt WHERE tt.tournament_id = t.id AND tt.status = 'approved') as registered_teams
                FROM tournaments t 
                WHERE t.is_archived = 0 AND t.status = 'upcoming' $scope
                ORDER BY t.start_date ASC LIMIT 5");
            $upcomingTournamentsList = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Today's Fixtures (truly upcoming/scheduled today)
            $todayDate = date('Y-m-d');
            $stmt = $pdo->prepare("SELECT m.*, t.name as tournament_name, t.type as tournament_type, t.created_by as tournament_created_by,
                COALESCE(t1.logo, '') as team1_logo, COALESCE(t2.logo, '') as team2_logo 
                FROM matches m 
                JOIN tournaments t ON m.tournament_id = t.id 
                LEFT JOIN teams t1 ON TRIM(LOWER(m.team1)) = TRIM(LOWER(t1.name)) 
                LEFT JOIN teams t2 ON TRIM(LOWER(m.team2)) = TRIM(LOWER(t2.name)) 
                WHERE m.tournament_id IS NOT NULL AND m.start_time LIKE ? AND m.status IN ('upcoming', 'scheduled') $scope
                ORDER BY m.start_time ASC LIMIT 10");
            $stmt->execute(["$todayDate%"]);
            $todayFixtures = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Upcoming Tournament Fixtures (All upcoming/scheduled tournament matches)
            $stmt = $pdo->query("SELECT m.*, t.name as tournament_name, t.type as tournament_type, t.created_by as tournament_created_by,
                COALESCE(t1.logo, '') as team1_logo, COALESCE(t2.logo, '') as team2_logo 
                FROM matches m 
                JOIN tournaments t ON m.tournament_id = t.id 
                LEFT JOIN teams t1 ON TRIM(LOWER(m.team1)) = TRIM(LOWER(t1.name)) 
                LEFT JOIN teams t2 ON TRIM(LOWER(m.team2)) = TRIM(LOWER(t2.name)) 
                WHERE m.tournament_id IS NOT NULL AND m.status IN ('upcoming', 'scheduled') $scope
                ORDER BY m.start_time ASC, m.id ASC LIMIT 15");
            $upcomingFixtures = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Live Tournament Matches
            $stmt = $pdo->query("SELECT m.*, t.name as tournament_name, t.type as tournament_type,
                COALESCE(t1.logo, '') as team1_logo, COALESCE(t2.logo, '') as team2_logo 
                FROM matches m 
                JOIN tournaments t ON m.tournament_id = t.id 
                LEFT JOIN teams t1 ON TRIM(LOWER(m.team1)) = TRIM(LOWER(t1.name)) 
                LEFT JOIN teams t2 ON TRIM(LOWER(m.team2)) = TRIM(LOWER(t2.name)) 
                WHERE m.tournament_id IS NOT NULL AND m.status = 'running' $scope
                ORDER BY m.id DESC LIMIT 10");
            $liveTournamentMatches = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Recent Tournament Results
            $stmt = $pdo->query("SELECT m.*, t.name as tournament_name, t.type as tournament_type,
                COALESCE(t1.logo, '') as team1_logo, COALESCE(t2.logo, '') as team2_logo 
                FROM matches m 
                JOIN tournaments t ON m.tournament_id = t.id 
                LEFT JOIN teams t1 ON TRIM(LOWER(m.team1)) = TRIM(LOWER(t1.name)) 
                LEFT JOIN teams t2 ON TRIM(LOWER(m.team2)) = TRIM(LOWER(t2.name)) 
                WHERE m.tournament_id IS NOT NULL AND m.status = 'completed' $scope
                ORDER BY m.id DESC LIMIT 10");
            $recentResults = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Pending Team Approvals
            $stmt = $pdo->query("SELECT tt.*, t.name as tournament_name, tm.name as team_name, tm.logo as team_logo, tm.captain 
                FROM tournament_teams tt 
                JOIN tournaments t ON tt.tournament_id = t.id 
                JOIN teams tm ON tt.team_id = tm.id 
                WHERE tt.status = 'pending' $approvalScope
                ORDER BY tt.registered_at DESC LIMIT 10");
            $pendingApprovals = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Recent Activity Logs
            $stmt = $pdo->query("SELECT a.*, u.name as user_name FROM activity_logs a LEFT JOIN users u ON a.user_id = u.id $activityScope ORDER BY a.id DESC LIMIT 8");
            $recentActivity = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                "status" => "success",
                "counts" => [
                    "total_tournaments" => $totalTournaments,
                    "active_tournaments" => $activeTournaments,
                    "upcoming_tournaments" => $upcomingTournaments,
                    "completed_tournaments" => $completedTournaments,
                    "draft_tournaments" => $draftTournaments,
                    "archived_tournaments" => $archivedTournaments,
                    "total_teams" => $totalTeams,
                    "total_matches" => $totalMatches,
                    "live_matches" => $liveMatches,
                    "completed_matches" => $completedMatches,
                    "upcoming_matches" => $upcomingMatches
                ],
                "active_tournaments" => $activeTournamentsList,
                "upcoming_tournaments" => $upcomingTournamentsList,
                "today_fixtures" => $todayFixtures,
                "upcoming_fixtures" => $upcomingFixtures,
                "live_matches" => $liveMatches,
                "live_tournament_matches" => $liveTournamentMatches,
                "recent_results" => $recentResults,
                "pending_approvals" => $pendingApprovals,
                "recent_activity" => $recentActivity
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_tournaments':
        try {
            $user_id = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
            $filter = isset($_GET['filter']) ? trim($_GET['filter']) : 'all';
            $searchQ = trim((string)($_GET['q'] ?? ''));
            $filterCity = trim((string)($_GET['city'] ?? ''));
            $filterFormat = trim((string)($_GET['format'] ?? ''));
            $filterBallType = trim((string)($_GET['ball_type'] ?? ''));
            $filterOvers = isset($_GET['overs']) && $_GET['overs'] !== '' ? (int)$_GET['overs'] : 0;
            $userLat = isset($_GET['lat']) && $_GET['lat'] !== '' && is_numeric($_GET['lat']) ? (float)$_GET['lat'] : null;
            $userLng = isset($_GET['lng']) && $_GET['lng'] !== '' && is_numeric($_GET['lng']) ? (float)$_GET['lng'] : null;
            $sortMode = strtolower(trim((string)($_GET['sort'] ?? '')));

            $isAdminUser = false;
            if ($user_id > 0) {
                $rStmt = $pdo->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
                $rStmt->execute([$user_id]);
                $uRole = strtolower(trim((string)($rStmt->fetchColumn() ?: '')));
                $isAdminUser = in_array($uRole, ['admin', 'super_admin'], true);
            }

            $whereClause = "WHERE 1=1";
            $params = [];

            $applyMyScope = function () use (&$whereClause, &$params, $user_id, $isAdminUser) {
                if ($user_id > 0 && !$isAdminUser) {
                    $whereClause .= " AND (t.created_by = ? OR t.id IN (
                        SELECT tt.tournament_id FROM tournament_teams tt 
                        JOIN team_players tp ON tt.team_id = tp.team_id 
                        WHERE tp.player_id = ?
                    ) OR t.id IN (
                        SELECT DISTINCT m.tournament_id FROM matches m 
                        WHERE m.tournament_id IS NOT NULL AND (m.primary_scorer_id = ? OR m.created_by = ?)
                    ))";
                    $params[] = $user_id;
                    $params[] = $user_id;
                    $params[] = $user_id;
                    $params[] = $user_id;
                }
            };

            if ($filter === 'explore') {
                // Public discovery: show all non-draft, non-archived tournaments across the platform
                $whereClause .= " AND t.is_archived = 0 AND t.status != 'draft'";
            } else if ($filter === 'active') {
                $whereClause .= " AND t.is_archived = 0 AND t.status IN ('live', 'active', 'ongoing')";
                $applyMyScope();
            } else if ($filter === 'upcoming') {
                $whereClause .= " AND t.is_archived = 0 AND t.status = 'upcoming'";
                $applyMyScope();
            } else if ($filter === 'completed') {
                $whereClause .= " AND t.is_archived = 0 AND t.status = 'completed'";
                $applyMyScope();
            } else if ($filter === 'draft') {
                $whereClause .= " AND t.is_archived = 0 AND t.status = 'draft'";
                $applyMyScope();
            } else if ($filter === 'archived') {
                $whereClause .= " AND t.is_archived = 1";
                $applyMyScope();
            } else if ($filter === 'my' && $user_id > 0) {
                $whereClause .= " AND t.is_archived = 0";
                $applyMyScope();
            } else {
                // Default 'all' in My Tournaments hub: show only user's organized/scored/played tournaments (or all for admin)
                $whereClause .= " AND t.is_archived = 0 AND t.status != 'draft'";
                $applyMyScope();
            }

            if ($searchQ !== '') {
                $likeQ = '%' . $searchQ . '%';
                $codeId = preg_match('/^CD-T0*(\d+)$/i', $searchQ, $cm) ? (int)$cm[1] : 0;
                $whereClause .= " AND (t.name LIKE ? OR COALESCE(t.city, '') LIKE ? OR COALESCE(t.venue, '') LIKE ?" . ($codeId > 0 ? " OR t.id = ?" : "") . ")";
                $params[] = $likeQ;
                $params[] = $likeQ;
                $params[] = $likeQ;
                if ($codeId > 0) $params[] = $codeId;
            }
            if ($filterCity !== '') {
                $whereClause .= " AND LOWER(TRIM(COALESCE(t.city, ''))) = LOWER(TRIM(?))";
                $params[] = $filterCity;
            }
            if ($filterFormat !== '') {
                $whereClause .= " AND LOWER(TRIM(COALESCE(t.format, ''))) = LOWER(TRIM(?))";
                $params[] = $filterFormat;
            }
            if ($filterBallType !== '') {
                $whereClause .= " AND LOWER(TRIM(COALESCE(t.ball_type, ''))) = LOWER(TRIM(?))";
                $params[] = $filterBallType;
            }
            if ($filterOvers > 0) {
                $whereClause .= " AND t.overs = ?";
                $params[] = $filterOvers;
            }

            $sql = "SELECT t.*, g.latitude AS ground_lat, g.longitude AS ground_lng,
                (SELECT COUNT(*) FROM tournament_teams tt WHERE tt.tournament_id = t.id AND tt.status = 'approved') as approved_teams_count,
                (SELECT COUNT(*) FROM matches m WHERE m.tournament_id = t.id) as scheduled_matches_count,
                (SELECT COUNT(*) FROM matches m WHERE m.tournament_id = t.id AND m.status = 'completed') as completed_matches_count,
                (SELECT COUNT(*) FROM matches m WHERE m.tournament_id = t.id AND m.status = 'running') as live_matches_count
                FROM tournaments t
                LEFT JOIN grounds g ON g.id = t.ground_id
                $whereClause
                ORDER BY t.start_date DESC, t.id DESC";
            
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $tournaments = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $haversine = function ($lat1, $lng1, $lat2, $lng2) {
                $r = 6371.0;
                $dLat = deg2rad($lat2 - $lat1);
                $dLng = deg2rad($lng2 - $lng1);
                $a = sin($dLat / 2) * sin($dLat / 2) + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) * sin($dLng / 2);
                return round($r * 2 * atan2(sqrt($a), sqrt(max(0, 1 - $a))), 1);
            };

            // Compute progress percent, unique tournament_code, and optional GPS distance
            foreach ($tournaments as &$trn) {
                $tot = (int)$trn['scheduled_matches_count'];
                $cmp = (int)$trn['completed_matches_count'];
                $trn['progress_percent'] = ($tot > 0) ? min(100, round(($cmp / $tot) * 100)) : 0;
                $trn['tournament_code'] = formatTournamentCode($trn['id']);
                $trn['distance_km'] = ($userLat !== null && $userLng !== null && $trn['ground_lat'] !== null && $trn['ground_lng'] !== null)
                    ? $haversine($userLat, $userLng, (float)$trn['ground_lat'], (float)$trn['ground_lng'])
                    : null;
            }
            unset($trn);

            if ($sortMode === 'nearby' && $userLat !== null && $userLng !== null) {
                usort($tournaments, function ($a, $b) {
                    $da = $a['distance_km'];
                    $db = $b['distance_km'];
                    if ($da === null && $db === null) return 0;
                    if ($da === null) return 1;
                    if ($db === null) return -1;
                    return $da <=> $db;
                });
            }

            $cities = $pdo->query("SELECT DISTINCT TRIM(city) AS v FROM tournaments WHERE is_archived = 0 AND status != 'draft' AND TRIM(COALESCE(city, '')) <> '' ORDER BY v ASC")->fetchAll(PDO::FETCH_COLUMN);
            $formats = $pdo->query("SELECT DISTINCT TRIM(format) AS v FROM tournaments WHERE is_archived = 0 AND status != 'draft' AND TRIM(COALESCE(format, '')) <> '' ORDER BY v ASC")->fetchAll(PDO::FETCH_COLUMN);
            $ballTypes = $pdo->query("SELECT DISTINCT TRIM(ball_type) AS v FROM tournaments WHERE is_archived = 0 AND status != 'draft' AND TRIM(COALESCE(ball_type, '')) <> '' ORDER BY v ASC")->fetchAll(PDO::FETCH_COLUMN);
            $oversList = $pdo->query("SELECT DISTINCT overs AS v FROM tournaments WHERE is_archived = 0 AND status != 'draft' AND overs > 0 ORDER BY v ASC")->fetchAll(PDO::FETCH_COLUMN);

            echo json_encode([
                "status" => "success",
                "data" => $tournaments,
                "filters" => [
                    "cities" => array_values($cities),
                    "formats" => array_values($formats),
                    "ball_types" => array_values($ballTypes),
                    "overs" => array_values(array_map('intval', $oversList))
                ]
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'tournament_details':
    case 'get_tournament_details':
        try {
            $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
            ensureTournamentViewsColumn($pdo);
            // Views are now tracked via track_entity_view with unique viewer cooldown (no refresh inflation)
            
            $stmt = $pdo->prepare("SELECT t.*, 
                tc.name as champion_name, tc.logo as champion_logo,
                tr.name as runner_up_name, tr.logo as runner_up_logo
                FROM tournaments t 
                LEFT JOIN teams tc ON t.champion_team_id = tc.id
                LEFT JOIN teams tr ON t.runner_up_team_id = tr.id
                WHERE t.id = ?");
            $stmt->execute([$id]);
            $tournament = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$tournament) {
                echo json_encode(["status" => "error", "message" => "Tournament not found"]);
                exit();
            }
            $tournament['tournament_code'] = formatTournamentCode($tournament['id']);
            
            // Registered Teams with metadata and approval status
            $stmt = $pdo->prepare("SELECT t.*, tt.status as registration_status, tt.group_name, tt.squad_locked, tt.registered_at,
                COALESCE(tt.manual_points, 0) as manual_points, COALESCE(tt.manual_nrr, 0) as manual_nrr, tt.adjustment_note,
                (SELECT COUNT(*) FROM team_players tp WHERE tp.team_id = t.id AND tp.status = 'approved') as squad_count
                FROM teams t 
                JOIN tournament_teams tt ON t.id = tt.team_id 
                WHERE tt.tournament_id = ? 
                ORDER BY tt.group_name ASC, t.name ASC");
            $stmt->execute([$id]);
            $teams = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Matches / Fixtures
            $stmt = $pdo->prepare("SELECT m.*,
                COALESCE(t1.logo, '') as team1_logo, COALESCE(t2.logo, '') as team2_logo 
                FROM matches m 
                LEFT JOIN teams t1 ON TRIM(LOWER(m.team1)) = TRIM(LOWER(t1.name)) 
                LEFT JOIN teams t2 ON TRIM(LOWER(m.team2)) = TRIM(LOWER(t2.name)) 
                WHERE m.tournament_id = ? 
                ORDER BY m.match_order ASC, m.start_time ASC, m.id ASC");
            $stmt->execute([$id]);
            $fixtures = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Parse match details for fixtures
            $liveMatches = [];
            $completedMatches = [];
            $upcomingFixtures = [];
            $playoffFixtures = [];

            $fxSeq = 0;
            foreach ($fixtures as &$fx) {
                $fxSeq++;
                $md = json_decode($fx['match_data'] ?? '{}', true) ?: [];
                $fx['parsed_data'] = $md;
                $fx['match_code'] = formatMatchCode($fx['id']);
                $fx['tournament_code'] = formatTournamentCode($id);
                $fx['tournament_match_no'] = ((int)($fx['match_order'] ?? 0) > 0) ? (int)$fx['match_order'] : $fxSeq;
                $stage = $fx['stage'] ?? 'League';
                $stageLabel = strtolower(trim($stage . ' ' . ($fx['round_name'] ?? '')));
                $isPlayoff = (bool)preg_match('/knockout|playoff|qualifier|eliminator|semi|quarter|final|round of|play-in|preliminary/', $stageLabel);
                
                if ($isPlayoff) {
                    $playoffFixtures[] = $fx;
                }

                if ($fx['status'] === 'running') {
                    $liveMatches[] = $fx;
                } else if ($fx['status'] === 'completed') {
                    $completedMatches[] = $fx;
                } else {
                    $upcomingFixtures[] = $fx;
                }
            }
            unset($fx);

            // ═════════════════════════════════════════════════════════════════
            // ICC STANDARD POINTS TABLE & NET RUN RATE (NRR) ENGINE
            // ═════════════════════════════════════════════════════════════════
            $pointsTable = [];
            $groups = [];
            $isGroupFormat = strpos(strtolower($tournament['format'] ?? ''), 'group') !== false;

            // Initialize all approved teams in points table
            foreach ($teams as $team) {
                if (($team['registration_status'] ?? '') !== 'approved') continue;
                $gName = $isGroupFormat ? ($team['group_name'] ?: 'Group A') : 'League';
                if (!in_array($gName, $groups)) $groups[] = $gName;

                $pointsTable[$team['name']] = [
                    "team_id" => $team['id'],
                    "team" => $team['name'],
                    "logo" => $team['logo'] ?: '',
                    "group" => $gName,
                    "played" => 0,
                    "won" => 0,
                    "lost" => 0,
                    "tied" => 0,
                    "nr" => 0,
                    "points" => (int)($team['manual_points'] ?? 0),
                    "manual_points" => (int)($team['manual_points'] ?? 0),
                    "manual_nrr" => round((float)($team['manual_nrr'] ?? 0), 3),
                    "adjustment_note" => $team['adjustment_note'] ?? null,
                    "runs_for" => 0,
                    "balls_for" => 0,
                    "runs_against" => 0,
                    "balls_against" => 0,
                    "nrr" => 0.000,
                    "head_to_head" => []
                ];
            }

            $winPts = isset($tournament['win_points']) ? (int)$tournament['win_points'] : 2;
            $tiePts = isset($tournament['tie_points']) ? (int)$tournament['tie_points'] : 1;
            $nrPts = isset($tournament['nr_points']) ? (int)$tournament['nr_points'] : 1;
            $lossPts = isset($tournament['loss_points']) ? (int)$tournament['loss_points'] : 0;
            $maxOvers = isset($tournament['overs']) && (int)$tournament['overs'] > 0 ? (int)$tournament['overs'] : 20;

            foreach ($fixtures as $fx) {
                if ($fx['status'] !== 'completed') continue;
                $stageLabel = strtolower(trim(($fx['stage'] ?? '') . ' ' . ($fx['round_name'] ?? '')));
                // Include all completed tournament matches (league + playoffs) in Points Table totals

                $t1 = $fx['team1'];
                $t2 = $fx['team2'];

                if (!isset($pointsTable[$t1])) {
                    $pointsTable[$t1] = [
                        "team_id" => 0, "team" => $t1, "logo" => $fx['team1_logo'] ?: '',
                        "group" => 'Group A', "played" => 0, "won" => 0, "lost" => 0, "tied" => 0, "nr" => 0,
                        "points" => 0, "runs_for" => 0, "balls_for" => 0, "runs_against" => 0, "balls_against" => 0,
                        "nrr" => 0.000, "head_to_head" => []
                    ];
                }
                if (!isset($pointsTable[$t2])) {
                    $pointsTable[$t2] = [
                        "team_id" => 0, "team" => $t2, "logo" => $fx['team2_logo'] ?: '',
                        "group" => 'Group A', "played" => 0, "won" => 0, "lost" => 0, "tied" => 0, "nr" => 0,
                        "points" => 0, "runs_for" => 0, "balls_for" => 0, "runs_against" => 0, "balls_against" => 0,
                        "nrr" => 0.000, "head_to_head" => []
                    ];
                }

                $pointsTable[$t1]['played']++;
                $pointsTable[$t2]['played']++;

                $winner = trim($fx['winner'] ?? '');
                $status = trim($fx['status'] ?? '');
                $isTied = ($winner === 'tied' || stripos($winner, 'tied') !== false);
                $isAbandoned = (
                    empty($winner) ||
                    $winner === 'abandoned' || 
                    stripos($winner, 'abandon') !== false || 
                    stripos($winner, 'no result') !== false ||
                    $status === 'abandoned' ||
                    $status === 'cancelled'
                );

                if ($isAbandoned) {
                    $pointsTable[$t1]['nr']++;
                    $pointsTable[$t2]['nr']++;
                    $pointsTable[$t1]['points'] += $nrPts;
                    $pointsTable[$t2]['points'] += $nrPts;
                } else if ($isTied) {
                    $pointsTable[$t1]['tied']++;
                    $pointsTable[$t2]['tied']++;
                    $pointsTable[$t1]['points'] += $tiePts;
                    $pointsTable[$t2]['points'] += $tiePts;
                } else {
                    $wonTeam = $winner;
                    $lostTeam = ($winner === $t1) ? $t2 : $t1;

                    if (isset($pointsTable[$wonTeam])) {
                        $pointsTable[$wonTeam]['won']++;
                        $pointsTable[$wonTeam]['points'] += $winPts;
                        $pointsTable[$wonTeam]['head_to_head'][$lostTeam] = ($pointsTable[$wonTeam]['head_to_head'][$lostTeam] ?? 0) + 1;
                    }
                    if (isset($pointsTable[$lostTeam])) {
                        $pointsTable[$lostTeam]['lost']++;
                        $pointsTable[$lostTeam]['points'] += $lossPts;
                    }
                }

                // Extract runs & legal balls from match_data (only for non-abandoned matches with result)
                $md = $fx['parsed_data'];
                $sb = $md['teamScoreboard'] ?? [];
                $matchOvers = (int)($md['noOfOvers'] ?? $maxOvers);
                $allottedBalls = $matchOvers * 6;
                $noOfPlayers = max(2, (int)($md['noOfPlayers'] ?? 11));
                $t1Players = (isset($md['teamLineUp'][0]) && is_array($md['teamLineUp'][0]) && count($md['teamLineUp'][0]) >= 2) ? count($md['teamLineUp'][0]) : $noOfPlayers;
                $t2Players = (isset($md['teamLineUp'][1]) && is_array($md['teamLineUp'][1]) && count($md['teamLineUp'][1]) >= 2) ? count($md['teamLineUp'][1]) : $noOfPlayers;

                if (!$isAbandoned && count($sb) >= 2) {
                    $t1Runs = (int)($sb[0]['totalRunScored'] ?? 0);
                    $t1Balls = (int)($sb[0]['ballsPlayed'] ?? 0);
                    $t1Wkts = (int)($sb[0]['wicketFall'] ?? 0);

                    $t2Runs = (int)($sb[1]['totalRunScored'] ?? 0);
                    $t2Balls = (int)($sb[1]['ballsPlayed'] ?? 0);
                    $t2Wkts = (int)($sb[1]['wicketFall'] ?? 0);

                    // ICC RULE: If a team is all-out, their overs faced are counted as the full quota of overs!
                    if ($t1Wkts >= max(1, $t1Players - 1)) {
                        $t1Balls = $allottedBalls;
                    }
                    if ($t2Wkts >= max(1, $t2Players - 1)) {
                        $t2Balls = $allottedBalls;
                    }

                    // Assign to team 1 and team 2
                    $pointsTable[$t1]['runs_for'] += $t1Runs;
                    $pointsTable[$t1]['balls_for'] += $t1Balls;
                    $pointsTable[$t1]['runs_against'] += $t2Runs;
                    $pointsTable[$t1]['balls_against'] += $t2Balls;

                    $pointsTable[$t2]['runs_for'] += $t2Runs;
                    $pointsTable[$t2]['balls_for'] += $t2Balls;
                    $pointsTable[$t2]['runs_against'] += $t1Runs;
                    $pointsTable[$t2]['balls_against'] += $t1Balls;
                }
            }

            // Calculate precise NRR for each team
            foreach ($pointsTable as &$entry) {
                $forOvers = $entry['balls_for'] > 0 ? ($entry['balls_for'] / 6.0) : 0;
                $againstOvers = $entry['balls_against'] > 0 ? ($entry['balls_against'] / 6.0) : 0;

                $rrFor = $forOvers > 0 ? ($entry['runs_for'] / $forOvers) : 0;
                $rrAgainst = $againstOvers > 0 ? ($entry['runs_against'] / $againstOvers) : 0;

                $rawNrr = $rrFor - $rrAgainst;
                $entry['nrr'] = round($rawNrr + (float)($entry['manual_nrr'] ?? 0), 3);
                $entry['overs_faced_formatted'] = intdiv($entry['balls_for'], 6) . '.' . ($entry['balls_for'] % 6);
                $entry['overs_bowled_formatted'] = intdiv($entry['balls_against'], 6) . '.' . ($entry['balls_against'] % 6);
            }
            unset($entry);

            // Convert pointsTable to indexed array and sort
            $standings = array_values($pointsTable);
            usort($standings, function($a, $b) {
                if ($a['points'] !== $b['points']) return $b['points'] - $a['points'];
                if ($a['nrr'] !== $b['nrr']) return ($b['nrr'] > $a['nrr']) ? 1 : -1;
                if ($a['won'] !== $b['won']) return $b['won'] - $a['won'];
                return strcmp($a['team'], $b['team']);
            });

            // Group-wise standings
            $groupStandings = [];
            foreach ($standings as $row) {
                $grp = $row['group'] ?: 'Group A';
                $groupStandings[$grp][] = $row;
            }

            // ═════════════════════════════════════════════════════════════════
            // TOURNAMENT PLAYER LEADERBOARD (BATTING, BOWLING, FIELDING & MVP)
            // ═════════════════════════════════════════════════════════════════
            $playerBatting = [];
            $playerBowling = [];
            $playerFielding = [];

            foreach ($fixtures as $fx) {
                // Count completed and running matches with data
                if (!in_array($fx['status'], ['completed', 'running'])) continue;
                $md = $fx['parsed_data'];
                $lineups = $md['teamLineUp'] ?? [];
                
                foreach ($lineups as $tIdx => $lineup) {
                    $teamName = $md['teams'][$tIdx] ?? ($tIdx === 0 ? $fx['team1'] : $fx['team2']);
                    foreach ($lineup as $p) {
                        if (!isset($p['name']) || empty($p['name'])) continue;
                        $pName = trim($p['name']);
                        $pid = (int)($p['player_id'] ?? ($p['id'] ?? 0));
                        $pKey = $pid > 0 ? ('id_' . $pid) : ('nm_' . strtolower($pName));
                        $photo = $p['profile_image'] ?? null;

                        // Batting stats
                        if (isset($p['hasBatted']) && $p['hasBatted']) {
                            if (!isset($playerBatting[$pKey])) {
                                $playerBatting[$pKey] = [
                                    "player_id" => $pid, "name" => $pName, "team" => $teamName, "photo" => $photo,
                                    "innings" => 0, "runs" => 0, "balls" => 0, "fours" => 0, "sixes" => 0,
                                    "highest" => 0, "notouts" => 0, "fifties" => 0, "hundreds" => 0
                                ];
                            }
                            $r = (int)($p['runScored'] ?? 0);
                            $b = (int)($p['ballFaced'] ?? 0);
                            $f = (int)($p['fourHitted'] ?? 0);
                            $s = (int)($p['sixHitted'] ?? 0);
                            $isNotOut = (isset($p['status']) && in_array(strtolower($p['status']), ['not out', 'playing'])) ? 1 : 0;

                            $playerBatting[$pKey]['innings']++;
                            $playerBatting[$pKey]['runs'] += $r;
                            $playerBatting[$pKey]['balls'] += $b;
                            $playerBatting[$pKey]['fours'] += $f;
                            $playerBatting[$pKey]['sixes'] += $s;
                            if ($isNotOut) $playerBatting[$pKey]['notouts']++;
                            if ($r > $playerBatting[$pKey]['highest']) $playerBatting[$pKey]['highest'] = $r;
                            if ($r >= 100) $playerBatting[$pKey]['hundreds']++;
                            else if ($r >= 50) $playerBatting[$pKey]['fifties']++;
                        }

                        // Bowling stats
                        if (isset($p['hasBowled']) && $p['hasBowled']) {
                            if (!isset($playerBowling[$pKey])) {
                                $playerBowling[$pKey] = [
                                    "player_id" => $pid, "name" => $pName, "team" => $teamName, "photo" => $photo,
                                    "innings" => 0, "wickets" => 0, "runs_conceded" => 0, "balls_bowled" => 0,
                                    "maidens" => 0, "dot_balls" => 0, "best_wkts" => 0, "best_runs" => 999
                                ];
                            }
                            $wkts = (int)($p['wicketTaken'] ?? 0);
                            $runs = (int)($p['runGiven'] ?? 0);
                            $balls = (int)($p['ballBowled'] ?? 0);
                            $dots = (int)($p['dotGiven'] ?? 0);

                            $playerBowling[$pKey]['innings']++;
                            $playerBowling[$pKey]['wickets'] += $wkts;
                            $playerBowling[$pKey]['runs_conceded'] += $runs;
                            $playerBowling[$pKey]['balls_bowled'] += $balls;
                            $playerBowling[$pKey]['maidens'] += (int)($p['maidenGiven'] ?? ($p['maidenOver'] ?? 0));
                            $playerBowling[$pKey]['dot_balls'] += $dots;

                            // Best bowling figures tracking
                            if ($wkts > $playerBowling[$pKey]['best_wkts'] ||
                               ($wkts === $playerBowling[$pKey]['best_wkts'] && $runs < $playerBowling[$pKey]['best_runs'])) {
                                $playerBowling[$pKey]['best_wkts'] = $wkts;
                                $playerBowling[$pKey]['best_runs'] = $runs;
                            }
                        }

                        // Fielding stats
                        $c = (int)($p['catches'] ?? 0);
                        $ro = (int)($p['runOuts'] ?? 0);
                        $st = (int)($p['stumpings'] ?? 0);
                        if ($c > 0 || $ro > 0 || $st > 0) {
                            if (!isset($playerFielding[$pKey])) {
                                $playerFielding[$pKey] = [
                                    "player_id" => $pid, "name" => $pName, "team" => $teamName, "photo" => $photo,
                                    "matches" => 0, "catches" => 0, "run_outs" => 0, "stumpings" => 0, "dismissals" => 0
                                ];
                            }
                            $playerFielding[$pKey]['matches']++;
                            $playerFielding[$pKey]['catches'] += $c;
                            $playerFielding[$pKey]['run_outs'] += $ro;
                            $playerFielding[$pKey]['stumpings'] += $st;
                            $playerFielding[$pKey]['dismissals'] += ($c + $ro + $st);
                        }
                    }
                }
            }

            // Calculate SR, Avg, Economy
            foreach ($playerBatting as &$pb) {
                $pb['sr'] = $pb['balls'] > 0 ? round(($pb['runs'] * 100.0) / $pb['balls'], 2) : 0.00;
                $dismissals = $pb['innings'] - $pb['notouts'];
                $pb['avg'] = $dismissals > 0 ? round($pb['runs'] / $dismissals, 2) : ($pb['innings'] > 0 ? $pb['runs'] : 0.00);
            }
            unset($pb);

            foreach ($playerBowling as &$pw) {
                $pw['overs'] = intdiv($pw['balls_bowled'], 6) . '.' . ($pw['balls_bowled'] % 6);
                $pw['economy'] = $pw['balls_bowled'] > 0 ? round(($pw['runs_conceded'] * 6.0) / $pw['balls_bowled'], 2) : 0.00;
                $pw['avg'] = $pw['wickets'] > 0 ? round($pw['runs_conceded'] / $pw['wickets'], 2) : 0.00;
                $pw['strike_rate'] = $pw['wickets'] > 0 ? round($pw['balls_bowled'] / $pw['wickets'], 2) : 0.00;
                $pw['best_figures'] = $pw['best_wkts'] . '/' . ($pw['best_runs'] == 999 ? 0 : $pw['best_runs']);
            }
            unset($pw);

            // Calculate MVP Players
            $mvpMap = [];
            $allPlayerKeys = array_unique(array_merge(array_keys($playerBatting), array_keys($playerBowling), array_keys($playerFielding)));
            foreach ($allPlayerKeys as $pKey) {
                $b = $playerBatting[$pKey] ?? [];
                $w = $playerBowling[$pKey] ?? [];
                $f = $playerFielding[$pKey] ?? [];

                $pName = $b['name'] ?? ($w['name'] ?? ($f['name'] ?? ''));
                $pid = (int)($b['player_id'] ?? ($w['player_id'] ?? ($f['player_id'] ?? 0)));
                $team = $b['team'] ?? ($w['team'] ?? ($f['team'] ?? ''));
                $photo = $b['photo'] ?? ($w['photo'] ?? ($f['photo'] ?? null));

                $runs = (int)($b['runs'] ?? 0);
                $boundaries = (int)(($b['fours'] ?? 0) + ($b['sixes'] ?? 0));
                $wkts = (int)($w['wickets'] ?? 0);
                $maidens = (int)($w['maidens'] ?? 0);
                $dots = (int)($w['dot_balls'] ?? 0);
                $catches = (int)($f['catches'] ?? 0);
                $ro = (int)($f['run_outs'] ?? 0);
                $st = (int)($f['stumpings'] ?? 0);

                // Standard Cricket MVP formula
                $pts = ($runs * 1) + ($boundaries * 1) + ($wkts * 20) + ($maidens * 10) + round($dots * 0.5) + ($catches * 10) + ($ro * 10) + ($st * 10);

                if ($pts > 0) {
                    $mvpMap[] = [
                        "player_id" => $pid,
                        "name" => $pName,
                        "team" => $team,
                        "photo" => $photo,
                        "points" => $pts,
                        "runs" => $runs,
                        "wickets" => $wkts,
                        "catches" => ($catches + $ro + $st),
                        "innings" => max((int)($b['innings'] ?? 0), (int)($w['innings'] ?? 0))
                    ];
                }
            }

            usort($mvpMap, function($a, $b) { return $b['points'] - $a['points'] ?: ($b['runs'] - $a['runs']); });

            $topBatsmen = array_values($playerBatting);
            usort($topBatsmen, function($a, $b) { return $b['runs'] - $a['runs'] ?: ($b['sr'] <=> $a['sr']); });

            $topBowlers = array_values($playerBowling);
            usort($topBowlers, function($a, $b) { return $b['wickets'] - $a['wickets'] ?: ($a['economy'] <=> $b['economy']); });

            $allBattingPlayers = array_values($playerBatting);
            $allBowlingPlayers = array_values($playerBowling);
            $allFieldingPlayers = array_values($playerFielding);

            // Tournament totals and single-match highlights (completed matches only)
            $tournamentStats = [
                "matches_played" => count($completedMatches), "wins" => 0, "losses" => 0,
                "tied" => 0, "no_result" => 0, "runs" => 0, "legal_balls" => 0,
                "wickets" => 0, "fours" => 0, "sixes" => 0, "dot_balls" => 0,
                "wides" => 0, "no_balls" => 0, "extras" => 0,
                "catches" => 0, "run_outs" => 0, "stumpings" => 0
            ];
            $bestBatting = null;
            $bestBowling = null;
            $statsBattingByPlayer = [];

            foreach ($completedMatches as $fx) {
                $md = $fx['parsed_data'] ?? [];
                $winner = trim($fx['winner'] ?? '');
                $isNoResult = stripos($winner, 'abandon') !== false || stripos($winner, 'no result') !== false ||
                    in_array(strtolower(trim($fx['status'] ?? '')), ['abandoned', 'cancelled']);
                $isTied = stripos($winner, 'tied') !== false;

                if ($isNoResult) {
                    $tournamentStats['no_result']++;
                } elseif ($isTied) {
                    $tournamentStats['tied']++;
                } elseif ($winner !== '') {
                    $tournamentStats['wins']++;
                    $tournamentStats['losses']++;
                }

                foreach (($md['teamScoreboard'] ?? []) as $score) {
                    $tournamentStats['runs'] += (int)($score['totalRunScored'] ?? 0);
                    $tournamentStats['legal_balls'] += (int)($score['ballsPlayed'] ?? 0);
                    $tournamentStats['wickets'] += (int)($score['wicketFall'] ?? $score['totalWicket'] ?? 0);
                    $tournamentStats['extras'] += (int)($score['runsFromExtras'] ?? 0);
                }

                foreach (($md['teamLineUp'] ?? []) as $teamIdx => $lineup) {
                    $teamName = $md['teams'][$teamIdx] ?? ($teamIdx === 0 ? $fx['team1'] : $fx['team2']);
                    $opponent = $teamIdx === 0 ? $fx['team2'] : $fx['team1'];
                    foreach ($lineup as $p) {
                        $pName = trim($p['name'] ?? '');
                        if ($pName === '') continue;

                        if (!empty($p['hasBatted'])) {
                            $runs = (int)($p['runScored'] ?? 0);
                            $balls = (int)($p['ballFaced'] ?? 0);
                            $fours = (int)($p['fourHitted'] ?? 0);
                            $sixes = (int)($p['sixHitted'] ?? 0);
                            $tournamentStats['fours'] += $fours;
                            $tournamentStats['sixes'] += $sixes;
                            $playerKey = strtolower($teamName . '|' . $pName);
                            if (!isset($statsBattingByPlayer[$playerKey])) {
                                $statsBattingByPlayer[$playerKey] = [
                                    "name" => $pName, "team" => $teamName, "photo" => $p['profile_image'] ?? null,
                                    "runs" => 0, "fours" => 0, "sixes" => 0
                                ];
                            }
                            $statsBattingByPlayer[$playerKey]['runs'] += $runs;
                            $statsBattingByPlayer[$playerKey]['fours'] += $fours;
                            $statsBattingByPlayer[$playerKey]['sixes'] += $sixes;
                            if ($runs > 0 && ($bestBatting === null || $runs > $bestBatting['runs'] ||
                                ($runs === $bestBatting['runs'] && $balls > 0 && ($bestBatting['balls'] === 0 || $balls < $bestBatting['balls'])))) {
                                $bestBatting = [
                                    "name" => $pName, "team" => $teamName, "photo" => $p['profile_image'] ?? null,
                                    "runs" => $runs, "balls" => $balls, "fours" => $fours, "sixes" => $sixes,
                                    "strike_rate" => $balls > 0 ? round(($runs * 100) / $balls, 2) : 0,
                                    "opponent" => $opponent, "match_id" => (int)$fx['id']
                                ];
                            }
                        }

                        if (!empty($p['hasBowled'])) {
                            $tournamentStats['dot_balls'] += (int)($p['dotGiven'] ?? 0);
                            $tournamentStats['wides'] += (int)($p['wideGiven'] ?? 0);
                            $tournamentStats['no_balls'] += (int)($p['noBallGiven'] ?? 0);
                            $wkts = (int)($p['wicketTaken'] ?? 0);
                            $runs = (int)($p['runGiven'] ?? 0);
                            $balls = (int)($p['ballBowled'] ?? 0);
                            if ($wkts > 0 && ($bestBowling === null || $wkts > $bestBowling['wickets'] ||
                                ($wkts === $bestBowling['wickets'] && $wkts > 0 && $runs < $bestBowling['runs']))) {
                                $bestBowling = [
                                    "name" => $pName, "team" => $teamName, "photo" => $p['profile_image'] ?? null,
                                    "wickets" => $wkts, "runs" => $runs, "balls" => $balls,
                                    "overs" => intdiv($balls, 6) . '.' . ($balls % 6),
                                    "opponent" => $opponent, "match_id" => (int)$fx['id']
                                ];
                            }
                        }

                        $tournamentStats['catches'] += (int)($p['catches'] ?? 0);
                        $tournamentStats['run_outs'] += (int)($p['runOuts'] ?? 0);
                        $tournamentStats['stumpings'] += (int)($p['stumpings'] ?? 0);
                    }
                }
            }

            $statsBattingLeaders = array_values($statsBattingByPlayer);
            $mostSixes = $statsBattingLeaders;
            usort($mostSixes, function($a, $b) { return ($b['sixes'] ?? 0) <=> ($a['sixes'] ?? 0) ?: (($b['runs'] ?? 0) <=> ($a['runs'] ?? 0)); });
            $mostFours = $statsBattingLeaders;
            usort($mostFours, function($a, $b) { return ($b['fours'] ?? 0) <=> ($a['fours'] ?? 0) ?: (($b['runs'] ?? 0) <=> ($a['runs'] ?? 0)); });
            $bestPerformances = [
                "most_sixes" => $mostSixes[0] ?? null,
                "most_fours" => $mostFours[0] ?? null,
                "best_batting" => $bestBatting,
                "best_bowling" => $bestBowling
            ];

            // Fetch Awards & Announcements
            $stmt = $pdo->prepare("SELECT * FROM tournament_awards WHERE tournament_id = ? ORDER BY id ASC");
            $stmt->execute([$id]);
            $awards = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $stmt = $pdo->prepare("SELECT * FROM tournament_announcements WHERE tournament_id = ? ORDER BY pinned DESC, created_at DESC");
            $stmt->execute([$id]);
            $announcements = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Calculate Total Expected Matches based on format and team count (Universal CricHeroes Model)
            $teamCount = count($teams);
            $tournFormat = $tournament['format'] ?: 'League';
            $expectedMatches = 0;
            if ($teamCount >= 2) {
                if (stripos($tournFormat, 'knockout') !== false) {
                    $expectedMatches = $teamCount - 1;
                } else if (stripos($tournFormat, 'double') !== false) {
                    $expectedMatches = ($teamCount * ($teamCount - 1)) + ($teamCount >= 4 ? 4 : 1);
                } else if (stripos($tournFormat, 'group') !== false && $teamCount >= 6) {
                    $g = ceil($teamCount / 2);
                    $expectedMatches = (2 * ($g * ($g - 1) / 2)) + 3;
                } else {
                    $leagueM = ($teamCount * ($teamCount - 1)) / 2;
                    $expectedMatches = $leagueM + ($teamCount >= 4 ? 4 : ($teamCount >= 3 ? 2 : 1));
                }
            }
            $tournament['expected_matches_count'] = $expectedMatches;

            // Tournament Role & Permission Level Calculation
            $viewer = getAuthenticatedSessionUser($pdo);
            $requestUserId = (int)($viewer['id'] ?? 0);
            $userRole = getTournamentRole($pdo, $id, $requestUserId);
            $canManage = in_array($userRole, ['admin', 'organizer']);
            $canScore = $viewer && ($userRole === 'scorer' || hasTournamentScorerRole($pdo, $id, $viewer));
            $tournament['quality_score'] = computeTournamentQualityScore($pdo, $tournament, $teams, $fixtures, count($awards), count($announcements));

            echo json_encode([
                "status" => "success",
                "user_role" => $userRole,
                "can_manage" => $canManage,
                "can_score" => $canScore,
                "is_public_view" => ($requestUserId === 0),
                "tournament" => $tournament,
                "teams" => $teams,
                "fixtures" => $fixtures,
                "live_matches" => $liveMatches,
                "completed_matches" => $completedMatches,
                "upcoming_fixtures" => $upcomingFixtures,
                "playoff_fixtures" => $playoffFixtures,
                "points_table" => $standings,
                "group_standings" => $groupStandings,
                "top_batsmen" => $topBatsmen,
                "top_bowlers" => $topBowlers,
                "tournament_stats" => $tournamentStats,
                "best_performances" => $bestPerformances,
                "leaderboards" => [
                    "batters" => $topBatsmen,
                    "bowlers" => $topBowlers,
                    "all_batting" => $allBattingPlayers,
                    "all_bowling" => $allBowlingPlayers,
                    "all_fielding" => $allFieldingPlayers,
                    "mvp" => $mvpMap
                ],
                "awards" => $awards,
                "announcements" => $announcements
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'adjust_tournament_points':
        try {
            $data = json_decode(file_get_contents("php://input"), true) ?: [];
            $tournament_id = (int)($data['tournament_id'] ?? 0);
            $team_id = (int)($data['team_id'] ?? 0);
            if ($tournament_id <= 0 || $team_id <= 0) {
                http_response_code(400);
                echo json_encode(["status" => "error", "message" => "Tournament ID and Team ID are required."]);
                break;
            }
            requireTournamentOwnerOrAdmin($pdo, $tournament_id, 'Forbidden: Only organizer or admin can adjust points table.');

            $manualPts = max(-50, min(50, (int)($data['manual_points'] ?? 0)));
            $manualNrr = round(max(-20.0, min(20.0, (float)($data['manual_nrr'] ?? 0))), 3);
            $note = trim(strip_tags((string)($data['adjustment_note'] ?? '')));
            if (mb_strlen($note, 'UTF-8') > 255) $note = mb_substr($note, 0, 255, 'UTF-8');

            $stmt = $pdo->prepare("UPDATE tournament_teams SET manual_points = ?, manual_nrr = ?, adjustment_note = ? WHERE tournament_id = ? AND team_id = ?");
            $stmt->execute([$manualPts, $manualNrr, $note !== '' ? $note : null, $tournament_id, $team_id]);
            if ($stmt->rowCount() === 0) {
                $chk = $pdo->prepare("SELECT 1 FROM tournament_teams WHERE tournament_id = ? AND team_id = ?");
                $chk->execute([$tournament_id, $team_id]);
                if (!$chk->fetchColumn()) {
                    echo json_encode(["status" => "error", "message" => "Team is not registered in this tournament."]);
                    break;
                }
            }
            echo json_encode(["status" => "success", "message" => "Points table adjustment saved."]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_organizer_portfolio':
        try {
            ensureTournamentViewsColumn($pdo);
            ensureTournamentRolesTable($pdo);
            $viewer = getAuthenticatedSessionUser($pdo);
            $organizerId = isset($_GET['id']) && (int)$_GET['id'] > 0 ? (int)$_GET['id'] : (int)($viewer['id'] ?? 0);
            if ($organizerId <= 0) {
                echo json_encode(["status" => "error", "message" => "Organizer ID required"]);
                exit();
            }

            $tStmt = $pdo->prepare("SELECT DISTINCT t.*
                FROM tournaments t
                LEFT JOIN tournament_roles tr ON tr.tournament_id = t.id AND tr.user_id = ? AND (tr.roles LIKE '%admin%' OR tr.roles LIKE '%organizer%')
                WHERE t.created_by = ? OR tr.user_id IS NOT NULL
                ORDER BY t.id DESC");
            $tStmt->execute([$organizerId, $organizerId]);
            $orgTournaments = $tStmt->fetchAll(PDO::FETCH_ASSOC);

            $tournIds = array_map(function($t) { return (int)$t['id']; }, $orgTournaments);
            $totalTeamsParticipated = 0;
            $activeTournaments = 0;
            $completedTournaments = 0;
            $qualitySum = 0;
            $goldenCount = 0;

            foreach ($orgTournaments as &$ot) {
                $tid = (int)$ot['id'];
                $ot['tournament_code'] = formatTournamentCode($tid);
                $st = strtolower(trim((string)($ot['status'] ?? 'upcoming')));
                if ($st === 'completed') $completedTournaments++;
                elseif ($st === 'running' || $st === 'live' || $st === 'ongoing') $activeTournaments++;

                $tmStmt = $pdo->prepare("SELECT id, status as registration_status FROM tournament_teams WHERE tournament_id = ?");
                $tmStmt->execute([$tid]);
                $otTeams = $tmStmt->fetchAll(PDO::FETCH_ASSOC);
                $approvedCount = 0;
                foreach ($otTeams as $tmRow) {
                    if (strtolower(trim((string)($tmRow['registration_status'] ?? 'approved'))) === 'approved') $approvedCount++;
                }
                $totalTeamsParticipated += $approvedCount;
                $ot['approved_teams_count'] = $approvedCount;

                $fxStmt = $pdo->prepare("SELECT id, status, start_time, venue, primary_scorer_id, match_data FROM matches WHERE tournament_id = ?");
                $fxStmt->execute([$tid]);
                $otFixtures = $fxStmt->fetchAll(PDO::FETCH_ASSOC);
                $ot['scheduled_matches_count'] = count($otFixtures);

                $awStmt = $pdo->prepare("SELECT COUNT(*) FROM tournament_awards WHERE tournament_id = ?");
                $awStmt->execute([$tid]);
                $awCnt = (int)$awStmt->fetchColumn();

                $anStmt = $pdo->prepare("SELECT COUNT(*) FROM tournament_announcements WHERE tournament_id = ?");
                $anStmt->execute([$tid]);
                $anCnt = (int)$anStmt->fetchColumn();

                $qData = computeTournamentQualityScore($pdo, $ot, $otTeams, $otFixtures, $awCnt, $anCnt);
                $ot['quality_score'] = $qData;
                $qualitySum += (int)$qData['score'];
                if (!empty($qData['is_golden_standard'])) $goldenCount++;
            }
            unset($ot);

            $tournCount = count($orgTournaments);
            $avgQuality = $tournCount > 0 ? (int)round($qualitySum / $tournCount) : 0;

            // Matches organized / scored by user or under their tournaments
            $mParams = [$organizerId, $organizerId];
            $mSql = "SELECT status FROM matches WHERE created_by = ? OR primary_scorer_id = ?";
            if (!empty($tournIds)) {
                $inPh = implode(',', array_fill(0, count($tournIds), '?'));
                $mSql .= " OR tournament_id IN ($inPh)";
                $mParams = array_merge($mParams, $tournIds);
            }
            $mStmt = $pdo->prepare($mSql);
            $mStmt->execute($mParams);
            $orgMatches = $mStmt->fetchAll(PDO::FETCH_ASSOC);
            $liveMatches = 0;
            $completedMatches = 0;
            foreach ($orgMatches as $om) {
                $mst = strtolower(trim((string)($om['status'] ?? '')));
                if ($mst === 'running' || $mst === 'live') $liveMatches++;
                elseif ($mst === 'completed' || $mst === 'finalized') $completedMatches++;
            }

            // Organizer Rank among all tournament creators
            $rkRows = $pdo->query("SELECT created_by, COUNT(*) as cnt, COALESCE(SUM(views),0) as vsum FROM tournaments WHERE created_by > 0 GROUP BY created_by ORDER BY cnt DESC, vsum DESC, created_by ASC")->fetchAll(PDO::FETCH_ASSOC);
            $orgRank = null;
            $totalOrganizers = count($rkRows);
            foreach ($rkRows as $idx => $rk) {
                if ((int)$rk['created_by'] === $organizerId) {
                    $orgRank = $idx + 1;
                    break;
                }
            }

            // Official reviews summary if table exists
            $avgRating = null;
            $reviewCount = 0;
            try {
                $revStmt = $pdo->prepare("SELECT AVG(rating) as avg_r, COUNT(*) as cnt FROM official_reviews WHERE player_id = ?");
                $revStmt->execute([$organizerId]);
                $revRow = $revStmt->fetch(PDO::FETCH_ASSOC);
                if ($revRow && (int)$revRow['cnt'] > 0) {
                    $avgRating = round((float)$revRow['avg_r'], 1);
                    $reviewCount = (int)$revRow['cnt'];
                }
            } catch (Exception $e) {}

            echo json_encode([
                "status" => "success",
                "organizer_id" => $organizerId,
                "portfolio" => [
                    "total_tournaments" => $tournCount,
                    "active_tournaments" => $activeTournaments,
                    "completed_tournaments" => $completedTournaments,
                    "total_matches" => count($orgMatches),
                    "live_matches" => $liveMatches,
                    "completed_matches" => $completedMatches,
                    "total_teams_participated" => $totalTeamsParticipated,
                    "avg_quality_score" => $avgQuality,
                    "golden_standard_count" => $goldenCount,
                    "is_golden_organizer" => ($avgQuality >= 60 || $goldenCount > 0),
                    "organizer_rank" => $orgRank,
                    "total_organizers" => $totalOrganizers,
                    "avg_rating" => $avgRating,
                    "review_count" => $reviewCount
                ],
                "tournaments" => $orgTournaments
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'create_tournament_client':
    case 'create_tournament_full':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);

            if (!$data || empty($data['name'])) {
                echo json_encode(["status" => "error", "message" => "Tournament name is required."]);
                exit();
            }

            $name = formatTeamName(trim($data['name']));
            $logo_url = compressBase64Image(trim($data['logo_url'] ?? ''), 'webp', 256, 75);
            $banner_url = compressBase64Image(trim($data['banner_url'] ?? ''), 'webp', 720, 74);
            $description = trim($data['description'] ?? '');
            $organizer_name = trim($data['organizer_name'] ?? '');
            $organizer_contact = trim($data['organizer_contact'] ?? '');
            $organizer_email = trim($data['organizer_email'] ?? '');
            $city = trim($data['city'] ?? '');
            $venue = trim($data['venue'] ?? '');
            $privacy = trim($data['privacy'] ?? 'public');
            $start_date = trim($data['start_date'] ?? date('Y-m-d'));
            $end_date = trim($data['end_date'] ?? date('Y-m-d', strtotime('+14 days')));
            $reg_start = trim($data['registration_start'] ?? '');
            $reg_end = trim($data['registration_deadline'] ?? '');
            $squad_lock = trim($data['squad_lock_deadline'] ?? '');

            $type = trim($data['type'] ?? 'T20');
            $overs = (int)($data['overs'] ?? 20);
            $squad_size = (int)($data['squad_size'] ?? 15);
            $playing_xi = (int)($data['playing_xi_count'] ?? 11);
            $ball_type = trim($data['ball_type'] ?? 'Leather');
            $match_rules = trim($data['match_rules'] ?? '');

            $format = trim($data['format'] ?? 'League');
            $win_points = isset($data['win_points']) ? (int)$data['win_points'] : 2;
            $tie_points = isset($data['tie_points']) ? (int)$data['tie_points'] : 1;
            $nr_points = isset($data['nr_points']) ? (int)$data['nr_points'] : 1;
            $loss_points = isset($data['loss_points']) ? (int)$data['loss_points'] : 0;
            $super_over = isset($data['super_over_enabled']) ? (int)$data['super_over_enabled'] : 1;
            $tie_breaker = trim($data['tie_breaker'] ?? 'NRR');

            $status = trim($data['status'] ?? 'upcoming');
            $created_by = isset($data['userId']) ? (int)$data['userId'] : (isset($data['created_by']) ? (int)$data['created_by'] : null);
            $teams = isset($data['teams']) && is_array($data['teams']) ? $data['teams'] : [];

            $ground_id = isset($data['ground_id']) && (int)$data['ground_id'] > 0 ? (int)$data['ground_id'] : (isset($data['groundId']) && (int)$data['groundId'] > 0 ? (int)$data['groundId'] : null);
            if (!$ground_id && !empty($venue)) {
                $stmtG = $pdo->prepare("SELECT id FROM grounds WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1");
                $stmtG->execute([$venue]);
                $foundG = $stmtG->fetchColumn();
                if ($foundG) $ground_id = (int)$foundG;
            }

            $capacity = isset($data['teams_count']) && (int)$data['teams_count'] > 0 ? (int)$data['teams_count'] : count($teams);
            $existing_id = (int)($data['id'] ?? 0);
            if ($existing_id > 0) {
                $authUser = requireTournamentOwnerOrAdmin($pdo, $existing_id, 'Forbidden: Only the tournament creator or admin can update this tournament.');
            } else {
                $authUser = requireAuthenticatedUser($pdo, 'Forbidden: Please login to create a tournament.');
                $created_by = (int)$authUser['id'];
            }
            if ($existing_id > 0) {
                $stmt = $pdo->prepare("UPDATE tournaments SET 
                    name = ?, logo_url = ?, banner_url = ?, description = ?, organizer_name = ?, organizer_contact = ?, organizer_email = ?,
                    city = ?, venue = ?, ground_id = COALESCE(?, ground_id), privacy = ?, start_date = ?, end_date = ?, registration_start = ?, registration_deadline = ?, squad_lock_deadline = ?,
                    type = ?, overs = ?, squad_size = ?, playing_xi_count = ?, ball_type = ?, match_rules = ?,
                    format = ?, win_points = ?, tie_points = ?, nr_points = ?, loss_points = ?, super_over_enabled = ?, tie_breaker = ?,
                    teams_count = ?, status = ?
                    WHERE id = ?");
                $stmt->execute([
                    $name, $logo_url, $banner_url, $description, $organizer_name, $organizer_contact, $organizer_email,
                    $city, $venue, $ground_id, $privacy, $start_date, $end_date, $reg_start, $reg_end, $squad_lock,
                    $type, $overs, $squad_size, $playing_xi, $ball_type, $match_rules,
                    $format, $win_points, $tie_points, $nr_points, $loss_points, $super_over, $tie_breaker,
                    $capacity, $status, $existing_id
                ]);
                $tournament_id = $existing_id;
            } else {
                $stmtDup = $pdo->prepare("SELECT id FROM tournaments WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1");
                $stmtDup->execute([$name]);
                if ($stmtDup->fetchColumn()) {
                    echo json_encode(["status" => "error", "message" => "Tournament name '$name' already exists. Please choose a different tournament name."]);
                    exit();
                }
                $stmt = $pdo->prepare("INSERT INTO tournaments (
                    name, logo_url, banner_url, description, organizer_name, organizer_contact, organizer_email,
                    city, venue, ground_id, privacy, start_date, end_date, registration_start, registration_deadline, squad_lock_deadline,
                    type, overs, squad_size, playing_xi_count, ball_type, match_rules,
                    format, win_points, tie_points, nr_points, loss_points, super_over_enabled, tie_breaker,
                    teams_count, status, created_by
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

                $stmt->execute([
                    $name, $logo_url, $banner_url, $description, $organizer_name, $organizer_contact, $organizer_email,
                    $city, $venue, $ground_id, $privacy, $start_date, $end_date, $reg_start, $reg_end, $squad_lock,
                    $type, $overs, $squad_size, $playing_xi, $ball_type, $match_rules,
                    $format, $win_points, $tie_points, $nr_points, $loss_points, $super_over, $tie_breaker,
                    $capacity, $status, $created_by
                ]);
                $tournament_id = (int)$pdo->lastInsertId();
            }

            $rawRoles = isset($data['creator_roles']) && is_array($data['creator_roles']) ? $data['creator_roles'] : ['organizer'];
            $allowedTournRoles = ['organizer', 'scorer', 'player'];
            $creatorRoles = array_values(array_unique(array_filter(array_map(function($r) { return strtolower(trim((string)$r)); }, $rawRoles), function($r) use ($allowedTournRoles) { return in_array($r, $allowedTournRoles, true); })));
            if (empty($creatorRoles)) $creatorRoles = ['organizer'];
            $assignedOrgMobile = trim((string)($data['assigned_organizer_mobile'] ?? ''));

            // Link Teams
            if (count($teams) > 0) {
                $stmtTeam = $pdo->prepare("INSERT IGNORE INTO tournament_teams (tournament_id, team_id, status, group_name) VALUES (?, ?, 'approved', ?)");
                foreach ($teams as $idx => $tId) {
                    $teamId = is_array($tId) ? (int)$tId['team_id'] : (int)$tId;
                    $group = is_array($tId) ? ($tId['group_name'] ?? 'Group A') : ($idx % 2 === 0 ? 'Group A' : 'Group B');
                    $stmtTeam->execute([$tournament_id, $teamId, $group]);
                }
            }

            // Save tournament-specific multi-roles without changing global users.role
            ensureTournamentRolesTable($pdo);
            $rolesCsv = implode(',', $creatorRoles);
            $stmtTR = $pdo->prepare("INSERT INTO tournament_roles (tournament_id, user_id, roles) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE roles = VALUES(roles)");
            $stmtTR->execute([$tournament_id, (int)$authUser['id'], $rolesCsv]);

            if (!in_array('organizer', $creatorRoles, true) && $assignedOrgMobile !== '') {
                $stmtOrg = $pdo->prepare("SELECT id FROM users WHERE mobile = ? LIMIT 1");
                $stmtOrg->execute([$assignedOrgMobile]);
                $assignedOrgId = (int)$stmtOrg->fetchColumn();
                if ($assignedOrgId > 0) {
                    $stmtTR->execute([$tournament_id, $assignedOrgId, 'organizer']);
                    $pdo->prepare("UPDATE tournaments SET created_by = ? WHERE id = ?")->execute([$assignedOrgId, $tournament_id]);
                }
            }

            logAdminAction($pdo, "Created tournament '$name' (ID #$tournament_id)");
            if ($existing_id <= 0) {
                cricNotifyAdmins($pdo, 'tournament_added', $tournament_id, 'New tournament created', "{$name}" . ($city !== '' ? " ({$city})" : '') . " [#{$tournament_id}] was created.", true, ['tournament_id' => $tournament_id]);
            }
            if (!in_array(strtolower((string)$status), ['draft', 'pending_approval'], true)) {
                cricNotifyTournamentEvent($pdo, $tournament_id, 'tournament_published', ['actor_id' => (int)$authUser['id']]);
            }

            echo json_encode([
                "status" => "success",
                "message" => "Tournament published successfully!",
                "id" => $tournament_id,
                "creator_roles" => $creatorRoles
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_tournament_specs':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $tournament_id = (int)($data['id'] ?? 0);
            if ($tournament_id <= 0) {
                echo json_encode(["status" => "error", "message" => "Invalid tournament ID."]);
                exit();
            }
            requireTournamentOwnerOrAdmin($pdo, $tournament_id, 'Forbidden: Only the tournament organizer or admin can update tournament specifications.');

            $name = formatTeamName(trim($data['name'] ?? ''));
            $venue = trim($data['venue'] ?? '');
            $type = trim($data['type'] ?? 'T20');
            $format = trim($data['format'] ?? 'League');
            $start_date = trim($data['start_date'] ?? '');
            $end_date = trim($data['end_date'] ?? '');
            $overs = (int)($data['overs'] ?? 20);
            $ball_type = trim($data['ball_type'] ?? 'Leather');
            $playing_xi = (int)($data['playing_xi_count'] ?? 11);
            $squad_size = (int)($data['squad_size'] ?? 15);
            $super_over = !empty($data['super_over_enabled']) ? 1 : 0;
            $organizer_name = trim($data['organizer_name'] ?? '');
            $organizer_contact = trim($data['organizer_contact'] ?? '');

            $stmt = $pdo->prepare("UPDATE tournaments SET 
                name = COALESCE(NULLIF(?, ''), name),
                venue = COALESCE(NULLIF(?, ''), venue),
                type = COALESCE(NULLIF(?, ''), type),
                format = COALESCE(NULLIF(?, ''), format),
                start_date = COALESCE(NULLIF(?, ''), start_date),
                end_date = COALESCE(NULLIF(?, ''), end_date),
                overs = ?,
                ball_type = ?,
                playing_xi_count = ?,
                squad_size = ?,
                super_over_enabled = ?,
                organizer_name = COALESCE(NULLIF(?, ''), organizer_name),
                organizer_contact = COALESCE(NULLIF(?, ''), organizer_contact)
                WHERE id = ?");
            $stmt->execute([
                $name, $venue, $type, $format, $start_date, $end_date,
                $overs, $ball_type, $playing_xi, $squad_size, $super_over,
                $organizer_name, $organizer_contact, $tournament_id
            ]);

            echo json_encode(["status" => "success", "message" => "Tournament specifications updated successfully!"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_tournament_status_stage':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $tournament_id = (int)($data['id'] ?? 0);
            requireTournamentOwnerOrAdmin($pdo, $tournament_id, 'Forbidden: Only the tournament organizer or admin can update tournament settings.');
            $status = trim($data['status'] ?? 'upcoming');
            $stage = trim($data['current_stage'] ?? 'League');

            $stmt = $pdo->prepare("UPDATE tournaments SET status = ?, current_stage = ? WHERE id = ?");
            $stmt->execute([$status, $stage, $tournament_id]);

            echo json_encode(["status" => "success", "message" => "Tournament status and stage updated!"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_tournament_capacity':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true) ?: [];
            $tournament_id = (int)($data['id'] ?? ($data['tournament_id'] ?? ($_REQUEST['tournament_id'] ?? ($_REQUEST['id'] ?? 0))));
            $capacity = (int)($data['capacity'] ?? ($data['teams_count'] ?? ($_REQUEST['capacity'] ?? ($_REQUEST['teams_count'] ?? 0))));
            requireTournamentOwnerOrAdmin($pdo, $tournament_id, 'Forbidden: Only tournament organizers and platform administrators can modify team capacity.');

            $stmt = $pdo->prepare("UPDATE tournaments SET teams_count = ? WHERE id = ?");
            $stmt->execute([$capacity, $tournament_id]);

            echo json_encode(["status" => "success", "message" => "Tournament capacity updated successfully!", "capacity" => $capacity]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'save_tournament_draft':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $data['status'] = 'draft';
            
            // Call create logic
            $name = trim($data['name'] ?? 'Untitled Tournament');
            $type = trim($data['type'] ?? 'T20');
            $start_date = trim($data['start_date'] ?? date('Y-m-d'));
            $end_date = trim($data['end_date'] ?? date('Y-m-d', strtotime('+14 days')));
            $venue = trim($data['venue'] ?? 'TBD');
            $format = trim($data['format'] ?? 'League');
            $created_by = isset($data['userId']) ? (int)$data['userId'] : null;
            $teams = isset($data['teams']) && is_array($data['teams']) ? $data['teams'] : [];

            $existing_id = (int)($data['id'] ?? 0);
            if ($existing_id > 0) {
                requireTournamentOwnerOrAdmin($pdo, $existing_id, 'Forbidden: Only the tournament creator or admin can update this draft.');
            } else {
                $authUser = requireAuthenticatedUser($pdo, 'Forbidden: Please login to save a tournament draft.');
                $created_by = (int)$authUser['id'];
            }
            if ($existing_id > 0) {
                $stmt = $pdo->prepare("UPDATE tournaments SET name = ?, type = ?, start_date = ?, end_date = ?, venue = ?, format = ?, status = 'draft', teams_count = ? WHERE id = ?");
                $stmt->execute([$name, $type, $start_date, $end_date, $venue, $format, count($teams), $existing_id]);
                $id = $existing_id;
            } else {
                $stmtCheck = $pdo->prepare("SELECT id FROM tournaments WHERE name = ?");
                $stmtCheck->execute([$name]);
                $existing = $stmtCheck->fetchColumn();
                if ($existing) {
                    $stmt = $pdo->prepare("UPDATE tournaments SET type = ?, start_date = ?, end_date = ?, venue = ?, format = ?, status = 'draft', teams_count = ? WHERE id = ?");
                    $stmt->execute([$type, $start_date, $end_date, $venue, $format, count($teams), $existing]);
                    $id = (int)$existing;
                } else {
                    $stmt = $pdo->prepare("INSERT INTO tournaments (name, type, start_date, end_date, venue, format, status, teams_count, created_by) VALUES (?, ?, ?, ?, ?, ?, 'draft', ?, ?)");
                    $stmt->execute([$name, $type, $start_date, $end_date, $venue, $format, count($teams), $created_by]);
                    $id = (int)$pdo->lastInsertId();
                    cricNotifyAdmins($pdo, 'tournament_added', $id, 'New tournament draft created', "{$name}" . ($venue !== '' ? " ({$venue})" : '') . " [#{$id}] saved as draft.", false);
                }
            }

            if (count($teams) > 0) {
                $stmtTeam = $pdo->prepare("INSERT IGNORE INTO tournament_teams (tournament_id, team_id, status) VALUES (?, ?, 'approved')");
                foreach ($teams as $tId) {
                    $stmtTeam->execute([$id, (int)$tId]);
                }
            }

            echo json_encode(["status" => "success", "message" => "Tournament saved as Draft", "id" => $id]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'manage_tournament_team':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true) ?: [];

            $tournament_id = (int)($data['tournament_id'] ?? ($_REQUEST['tournament_id'] ?? 0));
            $team_id = (int)($data['team_id'] ?? ($_REQUEST['team_id'] ?? 0));
            $sub_action = trim($data['sub_action'] ?? ($_REQUEST['sub_action'] ?? ''));
            $user_id = (int)($data['user_id'] ?? ($_REQUEST['user_id'] ?? 0));

            if (!$tournament_id || !$team_id) {
                echo json_encode(["status" => "error", "message" => "Tournament ID and Team ID required"]);
                exit();
            }

            // Tournament Ownership & Role Permission Enforcement (server session)
            if ($sub_action === 'change_group') $sub_action = 'assign_group';
            if (in_array($sub_action, ['approve', 'reject', 'lock_squad', 'remove', 'withdraw', 'assign_group'], true)) {
                requireTournamentOwnerOrAdmin($pdo, $tournament_id, 'Forbidden: Only tournament organizers and administrators can manage teams and rosters.');
            }

            if ($sub_action === 'approve') {
                $stmt = $pdo->prepare("UPDATE tournament_teams SET status = 'approved' WHERE tournament_id = ? AND team_id = ?");
                $stmt->execute([$tournament_id, $team_id]);
                echo json_encode(["status" => "success", "message" => "Team registration approved."]);
            } else if ($sub_action === 'reject') {
                $stmt = $pdo->prepare("UPDATE tournament_teams SET status = 'rejected' WHERE tournament_id = ? AND team_id = ?");
                $stmt->execute([$tournament_id, $team_id]);
                echo json_encode(["status" => "success", "message" => "Team registration rejected."]);
            } else if ($sub_action === 'lock_squad') {
                $stmt = $pdo->prepare("UPDATE tournament_teams SET squad_locked = 1 WHERE tournament_id = ? AND team_id = ?");
                $stmt->execute([$tournament_id, $team_id]);
                echo json_encode(["status" => "success", "message" => "Squad locked successfully. No further roster changes allowed."]);
            } else if ($sub_action === 'remove') {
                // Historical Data Protection: Disallow deleting teams that have already played official matches
                $stmtTeam = $pdo->prepare("SELECT name FROM teams WHERE id = ?");
                $stmtTeam->execute([$team_id]);
                $teamName = $stmtTeam->fetchColumn() ?: '';

                $stmtCheck = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE tournament_id = ? AND (team1 = ? OR team2 = ?) AND status IN ('completed', 'running')");
                $stmtCheck->execute([$tournament_id, $teamName, $teamName]);
                $matchesPlayed = (int)$stmtCheck->fetchColumn();

                if ($matchesPlayed > 0) {
                    echo json_encode([
                        "status" => "error",
                        "message" => "Historical Data Protection: Cannot delete '$teamName' because they have already participated in $matchesPlayed official tournament match(es). Deleting this team would corrupt historical scorecards, player statistics, and points table calculations. You can mark the team as 'withdrawn' instead to preserve historical integrity."
                    ]);
                    exit();
                }

                $stmt = $pdo->prepare("DELETE FROM tournament_teams WHERE tournament_id = ? AND team_id = ?");
                $stmt->execute([$tournament_id, $team_id]);
                echo json_encode(["status" => "success", "message" => "Team removed from tournament."]);
            } else if ($sub_action === 'withdraw') {
                $stmt = $pdo->prepare("UPDATE tournament_teams SET status = 'withdrawn' WHERE tournament_id = ? AND team_id = ?");
                $stmt->execute([$tournament_id, $team_id]);
                echo json_encode(["status" => "success", "message" => "Team marked as withdrawn. Historical match records and points table are safely preserved."]);
            } else if ($sub_action === 'assign_group') {
                $group = trim($data['group_name'] ?? 'Group A');
                $stmt = $pdo->prepare("UPDATE tournament_teams SET group_name = ? WHERE tournament_id = ? AND team_id = ?");
                $stmt->execute([$group, $tournament_id, $team_id]);
                echo json_encode(["status" => "success", "message" => "Assigned to $group"]);
            } else if ($sub_action === 'register') {
                $authUser = requireAuthenticatedUser($pdo);
                $actor = (int)$authUser['id'];
                $role = getTournamentRole($pdo, $tournament_id, $actor);
                $canApprove = in_array($role, ['admin', 'organizer'], true);
                if (!$canApprove && !checkTeamPermission($pdo, $team_id, $actor, ['owner', 'admin'])) {
                    http_response_code(403);
                    echo json_encode(["status" => "error", "message" => "Only an authorized team manager can request registration."]);
                    break;
                }
                $group = trim($data['group_name'] ?? 'Group A');
                $regStatus = $canApprove ? trim($data['reg_status'] ?? 'approved') : 'pending';
                $duplicate = $canApprove ? 'status = VALUES(status), group_name = VALUES(group_name)' : 'team_id = VALUES(team_id)';
                $stmt = $pdo->prepare("INSERT INTO tournament_teams (tournament_id, team_id, status, group_name) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE $duplicate");
                $stmt->execute([$tournament_id, $team_id, $regStatus, $group]);
                try {
                    $tmSt = $pdo->prepare("SELECT name FROM teams WHERE id = ? LIMIT 1");
                    $tmSt->execute([$team_id]);
                    $trSt = $pdo->prepare("SELECT name FROM tournaments WHERE id = ? LIMIT 1");
                    $trSt->execute([$tournament_id]);
                    $tmNm = (string)($tmSt->fetchColumn() ?: "Team #{$team_id}");
                    $trNm = (string)($trSt->fetchColumn() ?: "Tournament #{$tournament_id}");
                    cricNotifyAdmins($pdo, 'tournament_team', $tournament_id, 'Tournament team registration', "{$tmNm} registered for {$trNm} ({$regStatus}).", false);
                } catch (Throwable $ignore) {}
                echo json_encode(["status" => "success", "message" => "Team registered successfully!", "team_id" => $team_id]);
            } else {
                echo json_encode(["status" => "error", "message" => "Invalid sub_action."]);
            }
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'generate_tournament_fixtures':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);

            $tournament_id = (int)($data['tournament_id'] ?? 0);
            $user_id = (int)($data['user_id'] ?? 0);

            if (!$tournament_id) {
                echo json_encode(["status" => "error", "message" => "Tournament ID required."]);
                exit();
            }

            // Tournament Ownership & Role Permission Enforcement (server session)
            requireTournamentOwnerOrAdmin($pdo, $tournament_id, 'Forbidden: Only tournament organizers and administrators can generate or reschedule fixtures.');

            // Fetch tournament settings
            $stmt = $pdo->prepare("SELECT * FROM tournaments WHERE id = ?");
            $stmt->execute([$tournament_id]);
            $tournament = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$tournament) {
                echo json_encode(["status" => "error", "message" => "Tournament not found."]);
                exit();
            }

            // Protect an existing bracket from being replaced by repeated Auto-Schedule requests.
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE tournament_id = ?");
            $stmt->execute([$tournament_id]);
            $existingFixtureCount = (int)$stmt->fetchColumn();
            if ($existingFixtureCount > 0) {
                echo json_encode([
                    "status" => "error",
                    "message" => "Fixtures already exist for this tournament. Auto-Schedule is locked to protect the current schedule and match results."
                ]);
                exit();
            }

            // Fetch approved teams
            $stmt = $pdo->prepare("SELECT t.id, t.name, tt.group_name 
                FROM teams t 
                JOIN tournament_teams tt ON t.id = tt.team_id 
                WHERE tt.tournament_id = ? AND tt.status = 'approved' 
                ORDER BY tt.group_name ASC, t.name ASC");
            $stmt->execute([$tournament_id]);
            $teams = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (count($teams) < 2) {
                echo json_encode(["status" => "error", "message" => "At least 2 approved teams are required to generate fixtures."]);
                exit();
            }

            // Historical Data Protection:
            // Check completed and live matches count
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE tournament_id = ? AND status IN ('completed', 'running')");
            $stmt->execute([$tournament_id]);
            $activeMatchesCount = (int)$stmt->fetchColumn();

            // Require explicit confirmation before regenerating an existing schedule if matches already started
            if ($activeMatchesCount > 0 && empty($data['confirm_regeneration'])) {
                echo json_encode([
                    "status" => "warning_confirmation_needed",
                    "completed_count" => $activeMatchesCount,
                    "message" => "Historical Data Protection: This tournament already has $activeMatchesCount completed or active match(es). Generating a new schedule will preserve all historical match results, scorecards, and points table records, but will replace unplayed upcoming fixtures. Do you want to proceed?"
                ]);
                exit();
            }

            // Options
            $format = trim($data['format'] ?? ($tournament['format'] ?: 'League'));
            $startDate = trim($data['start_date'] ?? ($tournament['start_date'] ?: date('Y-m-d')));
            $defaultVenue = trim($data['venue'] ?? ($tournament['venue'] ?: 'Cricket Arena'));
            $matchesPerDay = max(1, (int)($data['matches_per_day'] ?? 2));
            $matchOvers = (int)($tournament['overs'] ?: 20);
            $timeSlots = ["09:00:00", "14:00:00", "18:30:00"];

            if (stripos($format, 'group') !== false) {
                $groupCounts = [];
                foreach ($teams as $team) {
                    $group = trim($team['group_name'] ?? '') ?: 'Group A';
                    $groupCounts[$group] = ($groupCounts[$group] ?? 0) + 1;
                }
                if (count($groupCounts) < 2 || min($groupCounts) < 2) {
                    echo json_encode(["status" => "error", "message" => "Group Stage needs at least two groups with at least two teams each. Assign teams to groups before generating fixtures."]);
                    exit();
                }
            }

            // Delete ONLY unscheduled / unplayed upcoming fixtures (NEVER touch completed or running matches)
            $pdo->prepare("DELETE FROM matches WHERE tournament_id = ? AND status = 'upcoming'")->execute([$tournament_id]);

            $fixturesToInsert = [];
            $matchOrder = $activeMatchesCount + 1;

            // Helper to generate Round Robin pairings (Berger algorithm)
            function getRoundRobinPairs($teamList) {
                $pairs = [];
                $n = count($teamList);
                $isOdd = ($n % 2 !== 0);
                if ($isOdd) {
                    $teamList[] = ['id' => 0, 'name' => 'BYE'];
                    $n++;
                }

                $rounds = $n - 1;
                $half = $n / 2;

                for ($r = 0; $r < $rounds; $r++) {
                    for ($i = 0; $i < $half; $i++) {
                        $t1 = $teamList[$i];
                        $t2 = $teamList[$n - 1 - $i];

                        if ($t1['name'] !== 'BYE' && $t2['name'] !== 'BYE') {
                            $pairs[] = [
                                "round" => $r + 1,
                                "team1" => $t1['name'],
                                "team2" => $t2['name']
                            ];
                        }
                    }

                    // Rotate teams keeping index 0 fixed
                    $last = array_pop($teamList);
                    array_splice($teamList, 1, 0, [$last]);
                }
                return $pairs;
            }

            if (stripos($format, 'group') !== false) {
                // Group Stage: pair teams by group
                $grouped = [];
                foreach ($teams as $tm) {
                    $g = $tm['group_name'] ?: 'Group A';
                    $grouped[$g][] = $tm;
                }

                foreach ($grouped as $gName => $gTeams) {
                    if (count($gTeams) >= 2) {
                        $gPairs = getRoundRobinPairs($gTeams);
                        foreach ($gPairs as $p) {
                            $fixturesToInsert[] = [
                                "stage" => "Group Stage",
                                "group" => $gName,
                                "round" => "Round " . $p['round'],
                                "team1" => $p['team1'],
                                "team2" => $p['team2']
                            ];
                        }
                    }
                }
            } else if (stripos($format, 'knockout') !== false && stripos($format, 'league') === false) {
                // ═════════════════════════════════════════════════════════════════
                // PURE KNOCKOUT BRACKET GENERATOR (Universal N Teams with BYEs)
                // ICC / Standard Cricket Tournament Elimination Rule:
                // Total Matches = N - 1
                // ═════════════════════════════════════════════════════════════════
                $n = count($teams);
                if ($n < 2) {
                    echo json_encode(["status" => "error", "message" => "At least 2 approved teams are required to generate a knockout tournament."]);
                    exit();
                }

                // Next power of 2 >= $n
                $p = 1;
                while ($p < $n) {
                    $p *= 2;
                }

                $byesCount = $p - $n;
                $round1MatchesCount = $n - ($p / 2); // Teams in Round 1 = 2 * ($n - $p/2)
                $byeTeamsCount = $byesCount;

                // Byes go to the top $byeTeamsCount teams
                $byeTeams = array_slice($teams, 0, $byeTeamsCount);
                $round1PlayingTeams = array_slice($teams, $byeTeamsCount);

                $matchCounter = 1;
                $round1MatchPlaceholders = [];

                // Helper to label stages and rounds cleanly
                $getKnockoutMeta = function($teamsInRound, $matchIndexInRound, $currentMatchNum) {
                    if ($teamsInRound <= 2) {
                        return ["stage" => "Final", "round" => "Grand Final"];
                    } else if ($teamsInRound <= 4) {
                        return ["stage" => "Semi-Final", "round" => "Semi-Final"];
                    } else if ($teamsInRound <= 8) {
                        return ["stage" => "Quarter-Final", "round" => "Quarter-Final"];
                    } else if ($teamsInRound <= 16) {
                        return ["stage" => "Round of 16", "round" => "Round of 16"];
                    } else {
                        return ["stage" => "Round of $teamsInRound", "round" => "Round 1"];
                    }
                };

                // ROUND 1 (Preliminary / Play-in round for non-bye teams):
                if ($round1MatchesCount > 0) {
                    // For $p = 4 with 1 match ($n=3), this single match is the Semi-Final!
                    $effectiveBracketSize = ($p == 4 && $round1MatchesCount == 1) ? 4 : (($p == 8 && $round1MatchesCount <= 2) ? 8 : $p);

                    for ($i = 0; $i < $round1MatchesCount; $i++) {
                        $tA = $round1PlayingTeams[$i * 2]['name'];
                        $tB = $round1PlayingTeams[$i * 2 + 1]['name'];
                        $meta = $getKnockoutMeta($effectiveBracketSize, $i + 1, $matchCounter);

                        $fixturesToInsert[] = [
                            "stage" => $meta['stage'],
                            "group" => null,
                            "round" => $meta['round'],
                            "team1" => $tA,
                            "team2" => $tB,
                            "order" => $matchCounter
                        ];
                        $round1MatchPlaceholders[] = "Winner of Match #$matchCounter";
                        $matchCounter++;
                    }
                }

                // ROUND 2 (Bye Teams + Round 1 Winners):
                $round2Participants = [];
                foreach ($byeTeams as $bt) {
                    $round2Participants[] = $bt['name'];
                }
                foreach ($round1MatchPlaceholders as $r1Winner) {
                    $round2Participants[] = $r1Winner;
                }

                // Progressive Rounds until Grand Final:
                $currentRoundTeams = $round2Participants;
                $currentBracketSize = count($currentRoundTeams);

                while ($currentBracketSize >= 2) {
                    $matchesInRound = $currentBracketSize / 2;
                    $nextRoundWinners = [];

                    for ($i = 0; $i < $matchesInRound; $i++) {
                        $tA = $currentRoundTeams[$i * 2];
                        $tB = $currentRoundTeams[$i * 2 + 1];
                        $meta = $getKnockoutMeta($currentBracketSize, $i + 1, $matchCounter);

                        $fixturesToInsert[] = [
                            "stage" => $meta['stage'],
                            "group" => null,
                            "round" => $meta['round'],
                            "team1" => $tA,
                            "team2" => $tB,
                            "order" => $matchCounter
                        ];
                        $nextRoundWinners[] = "Winner of Match #$matchCounter";
                        $matchCounter++;
                    }

                    $currentRoundTeams = $nextRoundWinners;
                    $currentBracketSize = count($currentRoundTeams);
                }
            } else {
                // Standard Single Round Robin League
                $pairs = getRoundRobinPairs($teams);
                foreach ($pairs as $p) {
                    $fixturesToInsert[] = [
                        "stage" => "League",
                        "group" => null,
                        "round" => "Round " . $p['round'],
                        "team1" => $p['team1'],
                        "team2" => $p['team2']
                    ];
                }

                // If double round robin requested:
                if (stripos($format, 'double') !== false) {
                    $maxR = count($teams) - 1;
                    foreach ($pairs as $p) {
                        $fixturesToInsert[] = [
                            "stage" => "League (Leg 2)",
                            "group" => null,
                            "round" => "Round " . ($p['round'] + $maxR),
                            "team1" => $p['team2'],
                            "team2" => $p['team1']
                        ];
                    }
                }
            }

            // Insert into matches table with date/time scheduling
            $currentDate = new DateTime($startDate);
            $matchInDay = 0;

            $stmtInsert = $pdo->prepare("INSERT INTO matches (
                title, team1, team2, venue, start_time, status, tournament_id, stage, round_name, group_name, match_order, match_data, match_uuid
            ) VALUES (?, ?, ?, ?, ?, 'upcoming', ?, ?, ?, ?, ?, ?, ?)");

            $insertedCount = 0;
            foreach ($fixturesToInsert as $f) {
                $slotTime = $timeSlots[$matchInDay % count($timeSlots)];
                $matchDateTime = $currentDate->format('Y-m-d') . ' ' . $slotTime;

                $matchUuid = 'trn_' . $tournament_id . '_' . bin2hex(random_bytes(6));
                $title = $tournament['name'] . ' - ' . $f['team1'] . ' vs ' . $f['team2'];

                // Prepare initial clean match_data template for upcoming fixture (awaiting toss & lineups)
                $initMatchData = [
                    "title" => $title,
                    "teams" => [$f['team1'], $f['team2']],
                    "noOfOvers" => $matchOvers,
                    "noOfPlayers" => 11,
                    "status" => "upcoming",
                    "tournament_id" => $tournament_id,
                    "tournament_name" => $tournament['name'],
                    "stage" => $f['stage'],
                    "round_name" => $f['round'],
                    "group_name" => $f['group'],
                    "matchUuid" => $matchUuid,
                    "teamScoreboard" => [
                        ["totalRunScored" => 0, "wicketFall" => 0, "ballsPlayed" => 0, "runsFromBat" => 0, "runsFromExtras" => 0],
                        ["totalRunScored" => 0, "wicketFall" => 0, "ballsPlayed" => 0, "runsFromBat" => 0, "runsFromExtras" => 0]
                    ],
                    "teamLineUp" => [[], []]
                ];

                $currOrder = isset($f['order']) ? (int)$f['order'] : $matchOrder;
                $stmtInsert->execute([
                    $title,
                    $f['team1'],
                    $f['team2'],
                    $defaultVenue,
                    $matchDateTime,
                    $tournament_id,
                    $f['stage'],
                    $f['round'],
                    $f['group'],
                    $currOrder,
                    json_encode($initMatchData),
                    $matchUuid
                ]);

                $insertedCount++;
                $matchOrder++;
                $matchInDay++;

                if ($matchInDay >= $matchesPerDay) {
                    $matchInDay = 0;
                    $currentDate->modify('+1 day');
                }
            }

            // If completed knockout matches existed before the bracket was rebuilt,
            // immediately propagate their winners into the newly created bracket slots.
            if (stripos($tournament['format'] ?? '', 'knockout') !== false && stripos($tournament['format'] ?? '', 'group') === false && stripos($tournament['format'] ?? '', 'league') === false) {
                $stmtCompleted = $pdo->prepare("SELECT id FROM matches WHERE tournament_id = ? AND status = 'completed' ORDER BY match_order ASC, id ASC");
                $stmtCompleted->execute([$tournament_id]);
                foreach ($stmtCompleted->fetchAll(PDO::FETCH_COLUMN) as $completedId) {
                    advanceTournamentProgression($pdo, (int)$completedId);
                }
            }

            // Update tournament matches_count
            $pdo->prepare("UPDATE tournaments SET matches_count = (SELECT COUNT(*) FROM matches WHERE tournament_id = ?) WHERE id = ?")->execute([$tournament_id, $tournament_id]);
            if ($insertedCount > 0) {
                cricNotifyAdmins($pdo, 'tournament_added', $tournament_id, 'Tournament fixtures generated', "{$insertedCount} matches scheduled in " . ($tournament['name'] ?? "Tournament #{$tournament_id}") . ".", false);
            }

            echo json_encode([
                "status" => "success",
                "message" => "Successfully generated $insertedCount fixtures without conflicts!",
                "count" => $insertedCount,
                "fixtures_created" => $insertedCount
            ]);
        } catch (Exception $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_fixture':
        try {
            $authUser = requireAuthenticatedUser($pdo);
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);

            $match_id = (int)($data['match_id'] ?? 0);
            $sub_action = trim($data['sub_action'] ?? '');

            if (!$match_id) {
                echo json_encode(["status" => "error", "message" => "Match ID is required."]);
                exit();
            }

            $reqUid = (int)$authUser['id'];
            $stmtAuth = $pdo->prepare("SELECT m.created_by, m.primary_scorer_id, m.tournament_id, t.created_by AS tourn_created_by FROM matches m LEFT JOIN tournaments t ON m.tournament_id = t.id WHERE m.id = ?");
            $stmtAuth->execute([$match_id]);
            $mAuth = $stmtAuth->fetch(PDO::FETCH_ASSOC);
            if (!$mAuth) {
                http_response_code(404);
                echo json_encode(["status" => "error", "message" => "Fixture not found."]);
                break;
            }
            if ($mAuth && $reqUid > 0) {
                $isOk = ($reqUid === (int)$mAuth['created_by'] || $reqUid === (int)$mAuth['primary_scorer_id'] || $reqUid === (int)($mAuth['tourn_created_by'] ?? 0));
                if (!$isOk) {
                    $stmtRole = $pdo->prepare("SELECT role FROM users WHERE id = ?");
                    $stmtRole->execute([$reqUid]);
                    $uRole = $stmtRole->fetchColumn();
                    if ($uRole === 'admin' || $uRole === 'super_admin') $isOk = true;
                }
                if (!$isOk) {
                    echo json_encode(["status" => "error", "message" => "Not authorized to update this fixture."]);
                    exit();
                }
            }

            if ($sub_action === 'reschedule') {
                $newTime = trim($data['start_time'] ?? '');
                $stmt = $pdo->prepare("UPDATE matches SET start_time = ? WHERE id = ?");
                $stmt->execute([$newTime, $match_id]);
                echo json_encode(["status" => "success", "message" => "Fixture rescheduled to $newTime"]);
            } else if ($sub_action === 'change_venue') {
                $newVenue = trim($data['venue'] ?? '');
                $groundId = isset($data['ground_id']) && (int)$data['ground_id'] > 0 ? (int)$data['ground_id'] : null;
                if (!$groundId && !empty($newVenue)) {
                    $stmtG = $pdo->prepare("SELECT id FROM grounds WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1");
                    $stmtG->execute([$newVenue]);
                    $foundG = $stmtG->fetchColumn();
                    if ($foundG) $groundId = (int)$foundG;
                }
                $stmt = $pdo->prepare("UPDATE matches SET venue = ?, ground_id = COALESCE(?, ground_id) WHERE id = ?");
                $stmt->execute([$newVenue, $groundId, $match_id]);
                echo json_encode(["status" => "success", "message" => "Venue updated to $newVenue", "ground_id" => $groundId]);
            } else if ($sub_action === 'walkover') {
                $winner = trim($data['winner'] ?? '');
                $stmt = $pdo->prepare("UPDATE matches SET winner = ?, status = 'completed' WHERE id = ?");
                $stmt->execute([$winner, $match_id]);
                advanceTournamentProgression($pdo, $match_id);
                echo json_encode(["status" => "success", "message" => "Walkover awarded to $winner."]);
            } else if ($sub_action === 'abandon') {
                $stmt = $pdo->prepare("UPDATE matches SET winner = 'abandoned', status = 'abandoned' WHERE id = ?");
                $stmt->execute([$match_id]);
                echo json_encode(["status" => "success", "message" => "Match marked as Abandoned / No Result."]);
            } else if ($sub_action === 'cancel') {
                $stmt = $pdo->prepare("UPDATE matches SET status = 'cancelled' WHERE id = ?");
                $stmt->execute([$match_id]);
                echo json_encode(["status" => "success", "message" => "Fixture cancelled."]);
            } else {
                echo json_encode(["status" => "error", "message" => "Invalid sub_action."]);
            }
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'add_tournament_fixture':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);

            $tournament_id = (int)($data['tournament_id'] ?? 0);
            $user_id = (int)($data['user_id'] ?? 0);
            $team1 = trim($data['team1'] ?? '');
            $team2 = trim($data['team2'] ?? '');
            $startTime = trim($data['start_time'] ?? '');
            $venue = trim($data['venue'] ?? '');
            $stage = trim($data['stage'] ?? 'League');
            $roundName = trim($data['round_name'] ?? 'Match');
            $overs = (int)($data['overs'] ?? 20);
            $playingXiA = buildSeriesLineupEntries(isset($data['playing_xi_a']) && is_array($data['playing_xi_a']) ? $data['playing_xi_a'] : []);
            $playingXiB = buildSeriesLineupEntries(isset($data['playing_xi_b']) && is_array($data['playing_xi_b']) ? $data['playing_xi_b'] : []);
            $tossWonBy = trim($data['toss_won_by'] ?? '');
            $tossDecision = trim($data['toss_decision'] ?? 'bat');

            if (!$tournament_id || empty($team1) || empty($team2) || empty($startTime)) {
                echo json_encode(["status" => "error", "message" => "Please select both teams and match date/time."]);
                exit();
            }

            if ($team1 === $team2) {
                echo json_encode(["status" => "error", "message" => "A team cannot play against itself."]);
                exit();
            }
            $authUser = requireTournamentOwnerOrAdmin($pdo, $tournament_id, 'Forbidden: Only tournament organizers and administrators can add fixtures.');
            $user_id = (int)$authUser['id'];
            if ($tossWonBy !== '' && !hasTournamentScorerRole($pdo, $tournament_id, $authUser)) {
                echo json_encode(["status" => "error", "message" => "Schedule this fixture first. A tournament scorer can start it."]);
                break;
            }
            $scorerMobile = trim((string)($data['scorer_mobile'] ?? ''));
            $assignedScorer = $scorerMobile === '' ? null : findActiveFixtureScorer($pdo, $scorerMobile);
            if ($scorerMobile !== '' && !$assignedScorer) {
                echo json_encode(["status" => "error", "message" => "No active scorer account found for that mobile number."]);
                break;
            }
            $umpireId = resolveMatchUmpire($pdo, $data['umpire_user_id'] ?? null, [$playingXiA, $playingXiB]);
            $teamIds = resolveFixtureTeams($pdo, [$team1, $team2], $data['team_ids'] ?? [], $tournament_id);
            if (!$teamIds) {
                echo json_encode(["status" => "error", "message" => "Select two different teams approved in this tournament."]);
                break;
            }

            // Fetch tournament details
            $stmt = $pdo->prepare("SELECT id, name, overs, venue, format, status FROM tournaments WHERE id = ?");
            $stmt->execute([$tournament_id]);
            $tournRow = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$tournRow) {
                echo json_encode(["status" => "error", "message" => "Tournament not found."]);
                exit();
            }

            // Check if Final match has already been completed in this tournament
            $stmtFin = $pdo->prepare("SELECT id FROM matches WHERE tournament_id = ? AND (LOWER(stage) = 'final' OR (LOWER(round_name) LIKE '%final%' AND LOWER(round_name) NOT LIKE '%semi%' AND LOWER(round_name) NOT LIKE '%quarter%')) AND status = 'completed'");
            $stmtFin->execute([$tournament_id]);
            if ($stmtFin->fetch()) {
                echo json_encode(["status" => "error", "message" => "The tournament Final has already concluded. No further fixtures can be scheduled."]);
                exit();
            }

            $tName = $tournRow ? $tournRow['name'] : 'Tournament';
            if (empty($venue)) $venue = $tournRow ? ($tournRow['venue'] ?: 'Cricket Arena Ground') : 'Cricket Arena Ground';
            if ($overs <= 0) $overs = $tournRow && (int)$tournRow['overs'] > 0 ? (int)$tournRow['overs'] : 20;

            // Sequential match ordering
            $stmtCount = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE tournament_id = ?");
            $stmtCount->execute([$tournament_id]);
            $existingCount = (int)$stmtCount->fetchColumn();
            $nextMatchOrder = $existingCount + 1;

            // Preserve the selected knockout round. The bracket is generated as a whole so
            // winners can be advanced into its pre-created "Winner of Match #N" slots.
            $isFinal = (strcasecmp($stage, 'final') === 0) || (stripos($roundName, 'final') !== false && stripos($roundName, 'semi') === false && stripos($roundName, 'quarter') === false);
            if ($isFinal) {
                $roundName = "Final";
                $stage = "Final";
            } else {
                $stage = $stage ?: 'Knockout';
                $roundName = $roundName ?: "Match #$nextMatchOrder";
            }

            $matchUuid = 'trn_' . $tournament_id . '_' . bin2hex(random_bytes(6));
            $title = $tName . ' - ' . $team1 . ' vs ' . $team2;
            $matchStatus = !empty($tossWonBy) ? 'running' : 'upcoming';

            $batFirstPlayers = count($playingXiA) >= 2 ? count($playingXiA) : 11;
            $tossLostBy = null;
            $batting = null;
            $fielding = null;
            if (!empty($tossWonBy)) {
                $tossLostBy = (strcasecmp($tossWonBy, $team1) === 0) ? $team2 : $team1;
                $batting = (strcasecmp($tossDecision, 'bat') === 0) ? $tossWonBy : $tossLostBy;
                $fielding = (strcasecmp($tossDecision, 'bat') === 0) ? $tossLostBy : $tossWonBy;
                $firstXi = (strcasecmp($batting, $team2) === 0) ? $playingXiB : $playingXiA;
                if (count($firstXi) >= 2) {
                    $batFirstPlayers = count($firstXi);
                }
            }

            $initMatchData = [
                "title" => $title,
                "teams" => [$team1, $team2],
                "teamIds" => $teamIds,
                "noOfOvers" => $overs,
                "noOfPlayers" => $batFirstPlayers,
                "status" => $matchStatus,
                "tournament_id" => $tournament_id,
                "tournament_name" => $tName,
                "stage" => $stage,
                "round_name" => $roundName,
                "matchUuid" => $matchUuid,
                "teamScoreboard" => [
                    ["totalRunScored" => 0, "wicketFall" => 0, "ballsPlayed" => 0, "runsFromBat" => 0, "runsFromExtras" => 0],
                    ["totalRunScored" => 0, "wicketFall" => 0, "ballsPlayed" => 0, "runsFromBat" => 0, "runsFromExtras" => 0]
                ],
                "teamLineUp" => [$playingXiA, $playingXiB]
            ];

            if (!empty($tossWonBy)) {
                $initMatchData["tossWonBy"] = $tossWonBy;
                $initMatchData["tossDecision"] = $tossDecision;
                $initMatchData["tossLostBy"] = $tossLostBy;
                $initMatchData["batting"] = $batting;
                $initMatchData["fielding"] = $fielding;
                $initMatchData["firstBat"] = $batting;
                $initMatchData["secondBat"] = $fielding;
                $initMatchData["runningInnings"] = 0;
            }

            $stmtInsert = $pdo->prepare("INSERT INTO matches (
                title, team1, team2, venue, start_time, status, tournament_id, stage, round_name, match_order, match_data, match_uuid, created_by, primary_scorer_id, umpire_user_id
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmtInsert->execute([
                $title, $team1, $team2, $venue, $startTime, $matchStatus, $tournament_id, $stage, $roundName, $nextMatchOrder, json_encode($initMatchData), $matchUuid, $user_id,
                $assignedScorer ?: ($matchStatus === 'running' ? $user_id : null), $umpireId
            ]);
            $newFixtureId = (int)$pdo->lastInsertId();
            cricNotifyAdmins($pdo, 'match_created', $newFixtureId, 'Tournament fixture scheduled', "{$title}" . ($venue !== '' ? " at {$venue}" : '') . " [#{$newFixtureId}].", false);
            if ($umpireId && (int)$umpireId !== (int)$user_id) {
                cricNotifyInbox($pdo, [(int)$umpireId], "umpire_assigned:{$newFixtureId}:{$umpireId}", "You were assigned as Match Umpire for {$title}.", [
                    'match_id' => $newFixtureId,
                    'pref_key' => 'tourn_officials',
                ]);
            }
            if ($assignedScorer && (int)$assignedScorer !== (int)$user_id) {
                cricNotifyInbox($pdo, [(int)$assignedScorer], "scorer_assigned:{$newFixtureId}:{$assignedScorer}", "You were assigned as Official Scorer for {$title}.", [
                    'match_id' => $newFixtureId,
                    'pref_key' => 'tourn_officials',
                ]);
            }

            echo json_encode(["status" => "success", "message" => "Fixture scheduled successfully!", "match_id" => $newFixtureId]);
        } catch (Throwable $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'edit_tournament_fixture':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);

            $match_id = (int)($data['match_id'] ?? 0);
            $tournament_id = (int)($data['tournament_id'] ?? 0);
            $user_id = (int)($data['user_id'] ?? 0);
            $team1 = trim($data['team1'] ?? '');
            $team2 = trim($data['team2'] ?? '');
            $startTime = trim($data['start_time'] ?? '');
            $venue = trim($data['venue'] ?? '');
            $stage = trim($data['stage'] ?? 'League');
            $roundName = trim($data['round_name'] ?? 'Match');

            if (!$match_id) {
                echo json_encode(["status" => "error", "message" => "Match ID required."]);
                exit();
            }

            // Check permissions (server session)
            requireTournamentOwnerOrAdmin($pdo, $tournament_id, 'Forbidden: Only tournament organizers and administrators can edit fixtures.');

            // Check match status - only allow editing upcoming/unstarted matches
            $stmt = $pdo->prepare("SELECT status, match_data, umpire_user_id FROM matches WHERE id = ? AND tournament_id = ?");
            $stmt->execute([$match_id, $tournament_id]);
            $mRow = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$mRow || in_array($mRow['status'], ['completed', 'running'])) {
                echo json_encode(["status" => "error", "message" => "Cannot edit a match that is live or completed."]);
                exit();
            }

            $mData = json_decode($mRow['match_data'], true) ?: [];
            $teamIds = resolveFixtureTeams($pdo, [$team1, $team2], $data['team_ids'] ?? [], $tournament_id);
            if (!$teamIds) {
                echo json_encode(["status" => "error", "message" => "Select two different teams approved in this tournament."]);
                break;
            }
            $mData['teams'] = [$team1, $team2];
            $mData['teamIds'] = $teamIds;
            $mData['stage'] = $stage;
            $mData['round_name'] = $roundName;
            $mData['title'] = $team1 . ' vs ' . $team2;

            $scorerMobile = trim((string)($data['scorer_mobile'] ?? ''));
            $assignedScorer = $scorerMobile === '' ? null : findActiveFixtureScorer($pdo, $scorerMobile);
            if ($scorerMobile !== '' && !$assignedScorer) {
                echo json_encode(["status" => "error", "message" => "No active scorer account found for that mobile number."]);
                break;
            }
            $updateUmpire = array_key_exists('umpire_user_id', $data);
            $umpireId = $updateUmpire ? resolveMatchUmpire($pdo, $data['umpire_user_id'], $mData['teamLineUp'] ?? []) : null;
            $stmtUpdate = $pdo->prepare("UPDATE matches SET team1 = ?, team2 = ?, start_time = ?, venue = ?, stage = ?, round_name = ?,
                match_data = ?, primary_scorer_id = COALESCE(?, primary_scorer_id), umpire_user_id = IF(?, ?, umpire_user_id) WHERE id = ? AND tournament_id = ?
                AND status IN ('upcoming', 'scheduled')");
            $stmtUpdate->execute([$team1, $team2, $startTime, $venue, $stage, $roundName, json_encode($mData), $assignedScorer, (int)$updateUmpire, $umpireId, $match_id, $tournament_id]);
            if ($updateUmpire && $umpireId && (int)$umpireId !== (int)$user_id) {
                cricNotifyInbox($pdo, [(int)$umpireId], "umpire_assigned:{$match_id}:{$umpireId}", "You were assigned as Match Umpire for {$mData['title']}.", [
                    'match_id' => $match_id,
                    'pref_key' => 'tourn_officials',
                ]);
            }
            if ($assignedScorer && (int)$assignedScorer !== (int)$user_id) {
                cricNotifyInbox($pdo, [(int)$assignedScorer], "scorer_assigned:{$match_id}:{$assignedScorer}", "You were assigned as Official Scorer for {$mData['title']}.", [
                    'match_id' => $match_id,
                    'pref_key' => 'tourn_officials',
                ]);
            }

            echo json_encode(["status" => "success", "message" => "Fixture updated successfully!"]);
        } catch (InvalidArgumentException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_tournament_fixture':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);

            $match_id = (int)($data['match_id'] ?? 0);
            $tournament_id = (int)($data['tournament_id'] ?? 0);
            $user_id = (int)($data['user_id'] ?? 0);

            if (!$match_id) {
                echo json_encode(["status" => "error", "message" => "Match ID required."]);
                exit();
            }

            $stmtFullF = $pdo->prepare("SELECT * FROM matches WHERE id = ? LIMIT 1");
            $stmtFullF->execute([$match_id]);
            $fullFixRow = $stmtFullF->fetch(PDO::FETCH_ASSOC);
            if (!$fullFixRow) {
                echo json_encode(["status" => "error", "message" => "Match or fixture not found."]);
                exit();
            }

            $rowTournId = (int)($fullFixRow['tournament_id'] ?? 0);
            if ($tournament_id <= 0) {
                $tournament_id = $rowTournId;
            } elseif ($rowTournId > 0 && $rowTournId !== $tournament_id) {
                echo json_encode(["status" => "error", "message" => "Fixture does not belong to this tournament."]);
                exit();
            }

            // Check permissions (server session)
            $authUser = requireTournamentOwnerOrAdmin($pdo, $tournament_id, 'Forbidden: Only tournament organizers and administrators can delete fixtures.');
            $actorId = (int)($authUser['id'] ?? $user_id);

            // Protect completed/finalized matches; allow organizers/admins to delete upcoming or live (running) matches safely
            $status = strtolower(trim((string)($fullFixRow['status'] ?? '')));
            if ($status === 'completed' || $status === 'finalized') {
                echo json_encode(["status" => "error", "message" => "Historical Data Protection: Completed matches cannot be deleted from tournament view."]);
                exit();
            }

            if (function_exists('cricEnsureRecoveryVaultTable')) {
                cricEnsureRecoveryVaultTable($pdo);
            }

            $pdo->beginTransaction();
            if (function_exists('cricSnapshotForRecovery')) {
                $fTitle = trim((string)($fullFixRow['title'] ?: (($fullFixRow['team1'] ?? '') . ' vs ' . ($fullFixRow['team2'] ?? ''))));
                cricSnapshotForRecovery($pdo, 'match', $match_id, $fTitle, ['match' => $fullFixRow], $actorId ?: null, 'api_fixture', 'deleted', formatMatchCode($match_id));
            }
            if (function_exists('cricRollbackDeletedMatchStats')) {
                cricRollbackDeletedMatchStats($pdo, $fullFixRow);
            }
            $stmtDel = $pdo->prepare("DELETE FROM matches WHERE id = ?");
            $stmtDel->execute([$match_id]);
            $pdo->commit();

            if (function_exists('cricInvalidateTopPerformersCache')) {
                cricInvalidateTopPerformersCache();
            }
            $fDelTitle = trim((string)($fullFixRow['title'] ?: (($fullFixRow['team1'] ?? '') . ' vs ' . ($fullFixRow['team2'] ?? ''))));
            cricNotifyAdmins($pdo, 'match_deleted', $match_id, 'Tournament match deleted (Recovery Vault)', "{$fDelTitle} [#{$match_id}] deleted by organizer and snapshot saved.", false);

            echo json_encode(["status" => "success", "message" => $status === 'running' ? "Live match deleted and backed up in Recovery Vault." : "Fixture deleted successfully."]);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_tournament':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);

            $tournament_id = (int)($data['tournament_id'] ?? ($data['id'] ?? 0));
            $user_id = (int)($data['user_id'] ?? 0);

            if (!$tournament_id) {
                echo json_encode(["status" => "error", "message" => "Tournament ID required."]);
                exit();
            }

            // Verify permission (Tournament creator, platform admin, or super admin via server session)
            requireTournamentOwnerOrAdmin($pdo, $tournament_id, 'Forbidden: Only the tournament organizer or an administrator can delete this tournament.');

            if (function_exists('cricEnsureRecoveryVaultTable')) {
                cricEnsureRecoveryVaultTable($pdo);
            }
            $stTournSnap = $pdo->prepare("SELECT * FROM tournaments WHERE id = ? LIMIT 1");
            $stTournSnap->execute([$tournament_id]);
            $tournSnap = $stTournSnap->fetch(PDO::FETCH_ASSOC);
            $stTournTeamsSnap = $pdo->prepare("SELECT * FROM tournament_teams WHERE tournament_id = ?");
            $stTournTeamsSnap->execute([$tournament_id]);
            $tournTeamsSnap = $stTournTeamsSnap->fetchAll(PDO::FETCH_ASSOC);
            $stTournMatchesSnap = $pdo->prepare("SELECT * FROM matches WHERE tournament_id = ?");
            $stTournMatchesSnap->execute([$tournament_id]);
            $tournMatchesSnap = $stTournMatchesSnap->fetchAll(PDO::FETCH_ASSOC);

            // Clean up all related tournament records
            $pdo->beginTransaction();

            if ($tournSnap && function_exists('cricSnapshotForRecovery')) {
                cricSnapshotForRecovery($pdo, 'tournament', $tournament_id, $tournSnap['name'] ?? ("Tournament #$tournament_id"), [
                    'tournament' => $tournSnap,
                    'tournament_teams' => $tournTeamsSnap,
                    'matches' => $tournMatchesSnap
                ], $_SESSION['user_id'] ?? $user_id, 'api', 'deleted', 'CD-T' . str_pad((string)$tournament_id, 4, '0', STR_PAD_LEFT));
            }

            if (function_exists('cricRollbackDeletedMatchStats')) {
                foreach ($tournMatchesSnap as $tmRow) {
                    cricRollbackDeletedMatchStats($pdo, $tmRow);
                }
            }

            // 1. Delete all matches of this tournament
            $stmtM = $pdo->prepare("DELETE FROM matches WHERE tournament_id = ?");
            $stmtM->execute([$tournament_id]);

            // 2. Delete enrolled teams
            $stmtT = $pdo->prepare("DELETE FROM tournament_teams WHERE tournament_id = ?");
            $stmtT->execute([$tournament_id]);

            // 3. Delete groups if table exists
            try {
                $stmtG = $pdo->prepare("DELETE FROM tournament_groups WHERE tournament_id = ?");
                $stmtG->execute([$tournament_id]);
            } catch (Exception $ge) {}

            // 4. Delete the tournament itself
            $stmtTourn = $pdo->prepare("DELETE FROM tournaments WHERE id = ?");
            $stmtTourn->execute([$tournament_id]);

            $pdo->commit();
            if (function_exists('cricInvalidateTopPerformersCache')) cricInvalidateTopPerformersCache();

            echo json_encode(["status" => "success", "message" => "Tournament and its records deleted successfully."]);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'generate_playoffs':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $tournament_id = (int)($data['tournament_id'] ?? 0);
            $viewer = requireAuthenticatedUser($pdo);
            $user_id = (int)$viewer['id'];
            $playoff_type = strtolower(trim($data['playoff_type'] ?? 'ipl'));

            if (!$tournament_id) {
                echo json_encode(["status" => "error", "message" => "Tournament ID required."]);
                exit();
            }
            if (!in_array(getTournamentRole($pdo, $tournament_id, $user_id), ['admin', 'organizer'])) {
                echo json_encode(["status" => "error", "message" => "Only the tournament organizer or administrator can generate playoffs."]);
                exit();
            }

            $stmt = $pdo->prepare("SELECT * FROM tournaments WHERE id = ?");
            $stmt->execute([$tournament_id]);
            $tournament = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$tournament) {
                echo json_encode(["status" => "error", "message" => "Tournament not found."]);
                exit();
            }

            $format = strtolower($tournament['format'] ?? '');
            $isGroupPlayoff = strpos($format, 'group') !== false;
            $isLeaguePlayoff = strpos($format, 'league') !== false && (strpos($format, 'playoff') !== false || strpos($format, 'knockout') !== false);
            $isSimpleLeague = strpos($format, 'league') !== false;
            if (!$isGroupPlayoff && !$isLeaguePlayoff && !$isSimpleLeague) {
                echo json_encode(["status" => "error", "message" => "Playoffs / Semi-Finals are available only for League and Group formats."]);
                exit();
            }

            $stmt = $pdo->prepare("SELECT t.id, t.name, tt.group_name FROM teams t JOIN tournament_teams tt ON t.id = tt.team_id WHERE tt.tournament_id = ? AND tt.status = 'approved' ORDER BY tt.group_name ASC, t.name ASC");
            $stmt->execute([$tournament_id]);
            $teams = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($playoff_type === 'ipl' && !$isLeaguePlayoff && count($teams) < 8) {
                echo json_encode(["status" => "error", "message" => "IPL Playoffs are for larger leagues (8+ teams). Use Semi-Finals & Final for smaller leagues."]);
                exit();
            }
            if (count($teams) < 2) {
                echo json_encode(["status" => "error", "message" => "At least two approved teams are required."]);
                exit();
            }

            $stmt = $pdo->prepare("SELECT id, stage, round_name, status, match_order FROM matches WHERE tournament_id = ? ORDER BY match_order ASC, id ASC");
            $stmt->execute([$tournament_id]);
            $existingFixtures = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $maxOrder = 0;
            $qualificationFixtureCount = 0;
            foreach ($existingFixtures as $fixture) {
                $maxOrder = max($maxOrder, (int)$fixture['match_order']);
                $label = strtolower(($fixture['stage'] ?? '') . ' ' . ($fixture['round_name'] ?? ''));
                if (preg_match('/knockout|playoff|qualifier|eliminator|semi|quarter|final|round of|play-in|preliminary/', $label)) {
                    echo json_encode(["status" => "error", "message" => "Playoff fixtures already exist. Remove the current bracket before generating it again."]);
                    exit();
                }
                $qualificationFixtureCount++;
                if ($fixture['status'] !== 'completed') {
                    echo json_encode(["status" => "error", "message" => "Complete all league or group-stage matches before generating playoffs."]);
                    exit();
                }
            }
            if ($qualificationFixtureCount === 0) {
                echo json_encode(["status" => "error", "message" => "Generate and complete the league or group-stage fixtures before creating playoffs."]);
                exit();
            }

            $standings = getTournamentQualificationStandings($pdo, $tournament_id, $teams, $tournament);
            $qualifiers = [];
            if ($isGroupPlayoff) {
                $groupNames = array_keys($standings['groups']);
                sort($groupNames, SORT_NATURAL | SORT_FLAG_CASE);
                if (count($groupNames) < 2) {
                    echo json_encode(["status" => "error", "message" => "Create at least two groups before qualifying teams for knockout."]);
                    exit();
                }
                foreach ($groupNames as $groupName) {
                    $groupRows = $standings['groups'][$groupName];
                    if (count($groupRows) < 2) {
                        echo json_encode(["status" => "error", "message" => "$groupName needs at least two teams."]);
                        exit();
                    }
                    foreach (array_slice($groupRows, 0, 2) as $rank => $row) {
                        $row['group_rank'] = $rank + 1;
                        $qualifiers[] = $row;
                    }
                }
            } else {
                $qualifiers = array_slice($standings['overall'], 0, 4);
                if (count($qualifiers) < 4) {
                    echo json_encode(["status" => "error", "message" => "League + Playoffs needs at least four teams."]);
                    exit();
                }
            }
            if (count($qualifiers) < 2) {
                echo json_encode(["status" => "error", "message" => "At least two teams must qualify for playoffs."]);
                exit();
            }

            $venue = $tournament['venue'] ?: 'Cricket Arena';
            $startDate = date('Y-m-d', strtotime('+1 day'));
            $matchOvers = (int)($tournament['overs'] ?: 20);
            $pdo->beginTransaction();
            $stmtInsert = $pdo->prepare("INSERT INTO matches (title, team1, team2, venue, start_time, status, tournament_id, stage, round_name, match_order, match_data, match_uuid) VALUES (?, ?, ?, ?, ?, 'upcoming', ?, ?, ?, ?, ?, ?)");
            $created = [];
            $insertMatch = function ($team1, $team2, $stage, $round, $order, $dayOffset) use ($stmtInsert, $tournament, $venue, $matchOvers, $tournament_id, $startDate, $maxOrder, &$created) {
                $title = $tournament['name'] . ' - ' . $round;
                $uuid = 'po_' . $tournament_id . '_' . bin2hex(random_bytes(5));
                $matchData = ["teams" => [$team1, $team2], "noOfOvers" => $matchOvers, "tournament_id" => $tournament_id, "stage" => $stage, "round_name" => $round];
                $matchDate = date('Y-m-d', strtotime("+" . $dayOffset . " days", strtotime($startDate)));
                $stmtInsert->execute([$title, $team1, $team2, $venue, $matchDate . ' 14:00:00', $tournament_id, $stage, $round, $maxOrder + $order, json_encode($matchData), $uuid]);
                $created[] = "$round: $team1 vs $team2";
            };

            if ($isGroupPlayoff) {
                $groupWinners = [];
                $groupRunnersUp = [];
                foreach ($qualifiers as $row) {
                    if ($row['group_rank'] === 1) $groupWinners[] = $row;
                    else $groupRunnersUp[] = $row;
                }
                $seededRows = array_merge($groupWinners, $groupRunnersUp);
                $seedCount = count($seededRows);
                $bracketSize = 1;
                while ($bracketSize < $seedCount) $bracketSize *= 2;
                $participants = [];
                $matchIndex = 0;
                $roundIndex = 0;
                if ($seedCount < $bracketSize) {
                    $byeCount = $bracketSize - $seedCount;
                    foreach (array_slice($seededRows, 0, $byeCount) as $byeTeam) $participants[] = $byeTeam['team'];
                    $playInRows = array_slice($seededRows, $byeCount);
                    while (count($playInRows) >= 2) {
                        $team1 = array_shift($playInRows);
                        $opponentIndex = 0;
                        foreach ($playInRows as $index => $candidate) {
                            if (strcasecmp($candidate['group'], $team1['group']) !== 0) { $opponentIndex = $index; break; }
                        }
                        $team2 = $playInRows[$opponentIndex];
                        array_splice($playInRows, $opponentIndex, 1);
                        $matchIndex++;
                        $insertMatch($team1['team'], $team2['team'], 'Play-in', 'Play-in', $matchIndex, 0);
                        $participants[] = 'Winner of Match #' . ($maxOrder + $matchIndex);
                    }
                    $roundSize = (int)($bracketSize / 2);
                    $roundIndex = 1;
                } else {
                    $seedPositions = [1, 2];
                    while (count($seedPositions) < $bracketSize) {
                        $nextSize = count($seedPositions) * 2;
                        $expanded = [];
                        foreach ($seedPositions as $seed) {
                            $expanded[] = $seed;
                            $expanded[] = $nextSize + 1 - $seed;
                        }
                        $seedPositions = $expanded;
                    }
                    foreach ($seedPositions as $seed) $participants[] = $seededRows[$seed - 1]['team'];
                    $roundSize = $bracketSize;
                }
                while (count($participants) > 1) {
                    $nextParticipants = [];
                    for ($i = 0; $i < count($participants); $i += 2) {
                        $team1 = $participants[$i] ?? null;
                        $team2 = $participants[$i + 1] ?? null;
                        if ($team1 === null && $team2 === null) continue;
                        if ($team1 === null || $team2 === null) { $nextParticipants[] = $team1 ?? $team2; continue; }
                        $round = $roundSize <= 2 ? 'Final' : ($roundSize <= 4 ? 'Semi-Final' : ($roundSize <= 8 ? 'Quarter-Final' : 'Round of ' . $roundSize));
                        $matchIndex++;
                        $insertMatch($team1, $team2, $round, $round, $matchIndex, $roundIndex);
                        $nextParticipants[] = 'Winner of Match #' . ($maxOrder + $matchIndex);
                    }
                    $participants = $nextParticipants;
                    $roundSize = (int)ceil($roundSize / 2);
                    $roundIndex++;
                }
            } elseif ($playoff_type === 'ipl') {
                [$t1, $t2, $t3, $t4] = array_column($qualifiers, 'team');
                $insertMatch($t1, $t2, 'Playoff', 'Qualifier 1', 1, 0);
                $insertMatch($t3, $t4, 'Playoff', 'Eliminator', 2, 0);
                $insertMatch('Loser Q1', 'Winner Eliminator', 'Playoff', 'Qualifier 2', 3, 2);
                $insertMatch('Winner Q1', 'Winner Q2', 'Final', 'Final', 4, 3);
            } else {
                [$t1, $t2, $t3, $t4] = array_column($qualifiers, 'team');
                $insertMatch($t1, $t4, 'Semi-Final', 'Semi-Final 1', 1, 0);
                $insertMatch($t2, $t3, 'Semi-Final', 'Semi-Final 2', 2, 0);
                $insertMatch('Winner of Match #' . ($maxOrder + 1), 'Winner of Match #' . ($maxOrder + 2), 'Final', 'Final', 3, 2);
            }

            $pdo->prepare("UPDATE tournaments SET matches_count = (SELECT COUNT(*) FROM matches WHERE tournament_id = ?) WHERE id = ?")->execute([$tournament_id, $tournament_id]);
            $pdo->commit();
            echo json_encode([
                "status" => "success",
                "message" => $isGroupPlayoff ? "Knockout bracket generated from the top two teams in each group." : "Playoff fixtures generated from the league points table.",
                "count" => count($created),
                "fixtures_created" => count($created),
                "matches" => $created
            ]);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;
    case 'save_tournament_awards':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);

            $tournament_id = (int)($data['tournament_id'] ?? 0);
            $user_id = (int)($data['user_id'] ?? 0);
            $awards = isset($data['awards']) && is_array($data['awards']) ? $data['awards'] : [];

            if (!$tournament_id) {
                echo json_encode(["status" => "error", "message" => "Tournament ID required."]);
                exit();
            }

            // Tournament Role & Permission Check
            $role = getTournamentRole($pdo, $tournament_id, $user_id);
            if (!in_array($role, ['admin', 'organizer'])) {
                echo json_encode(["status" => "error", "message" => "Permission denied: Only tournament organizers and administrators can configure and save awards."]);
                exit();
            }

            $pdo->prepare("DELETE FROM tournament_awards WHERE tournament_id = ?")->execute([$tournament_id]);

            $champion_id = (int)($data['champion_team_id'] ?? ($data['champion'] ?? 0));
            $runner_up_id = (int)($data['runner_up_team_id'] ?? ($data['runner_up'] ?? 0));
            $potm_id = (int)($data['potm_player_id'] ?? ($data['potm'] ?? 0));

            if ($champion_id > 0 || $runner_up_id > 0) {
                $stmtChamp = $pdo->prepare("UPDATE tournaments SET champion_team_id = ?, runner_up_team_id = ?, potm_player_id = ?, status = 'completed' WHERE id = ?");
                $stmtChamp->execute([$champion_id ?: null, $runner_up_id ?: null, $potm_id ?: null, $tournament_id]);
            }

            $stmtInsert = $pdo->prepare("INSERT INTO tournament_awards (tournament_id, award_name, winner_name, winner_team, stats_summary) VALUES (?, ?, ?, ?, ?)");
            foreach ($awards as $aw) {
                $awName = $aw['award_name'] ?? ($aw['title'] ?? 'Award');
                $wName = $aw['winner_name'] ?? ($aw['player_name'] ?? '—');
                $wTeam = $aw['winner_team'] ?? ($aw['team_name'] ?? '—');
                $stats = $aw['stats_summary'] ?? ($aw['prize'] ?? '');
                $stmtInsert->execute([
                    $tournament_id,
                    $awName,
                    $wName,
                    $wTeam,
                    $stats
                ]);
            }

            cricNotifyTournamentEvent($pdo, $tournament_id, 'tournament_awards', [
                'actor_id' => $user_id,
                'potm_id' => $potm_id,
                'champion_id' => $champion_id,
                'runner_up_id' => $runner_up_id,
            ]);

            echo json_encode(["status" => "success", "message" => "Tournament awards saved successfully!"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'add_tournament_announcement':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);

            $tournament_id = (int)($data['tournament_id'] ?? 0);
            $user_id = (int)($data['user_id'] ?? 0);
            $title = trim($data['title'] ?? '');
            $content = trim($data['content'] ?? '');
            $pinned = isset($data['pinned']) ? (int)$data['pinned'] : 0;

            if (!$tournament_id || empty($title) || empty($content)) {
                echo json_encode(["status" => "error", "message" => "Title and content are required."]);
                exit();
            }

            // Tournament Role & Permission Check
            $role = getTournamentRole($pdo, $tournament_id, $user_id);
            if (!in_array($role, ['admin', 'organizer'])) {
                echo json_encode(["status" => "error", "message" => "Permission denied: Only tournament organizers and administrators can publish official announcements."]);
                exit();
            }

            $stmt = $pdo->prepare("INSERT INTO tournament_announcements (tournament_id, title, content, pinned) VALUES (?, ?, ?, ?)");
            $stmt->execute([$tournament_id, $title, $content, $pinned]);
            $annId = (int)$pdo->lastInsertId();
            cricNotifyTournamentEvent($pdo, $tournament_id, 'tournament_announcement', [
                'actor_id' => $user_id,
                'ann_id' => $annId,
                'title' => $title,
            ]);

            echo json_encode(["status" => "success", "message" => "Announcement published!"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'team_followers':
        $viewer = requireAuthenticatedUser($pdo, 'Sign in to follow teams.');
        $tid = (int)($_GET['team_id'] ?? 0);
        $uid = (int)$viewer['id'];
        $check = $pdo->prepare('SELECT id FROM teams WHERE id = ?');
        $check->execute([$tid]);
        if (!$check->fetchColumn()) {
            echo json_encode(['status'=>'error','message'=>'Team not found']);
            break;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS team_followers (team_id INT NOT NULL, user_id INT NOT NULL, followed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(team_id,user_id), KEY(user_id)) ENGINE=InnoDB');
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            if (!str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') || !is_bool($input['follow'] ?? null)) {
                http_response_code(400);
                echo json_encode(['status'=>'error']);
                break;
            }
            $sql = $input['follow'] ? 'INSERT INTO team_followers(team_id,user_id) VALUES(?,?) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id)' : 'DELETE FROM team_followers WHERE team_id=? AND user_id=?';
            $pdo->prepare($sql)->execute([$tid,$uid]);
        }
        $query = $pdo->prepare("SELECT u.id,u.name,u.profile_image FROM team_followers f JOIN users u ON u.id=f.user_id WHERE f.team_id=? AND u.status='active' ORDER BY f.followed_at DESC");
        $query->execute([$tid]);
        $people = $query->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['status'=>'success','following'=>in_array($uid,array_map('intval',array_column($people,'id')),true),'data'=>$people]);
        break;
    case 'team_cover_save':
        $viewer = requireAuthenticatedUser($pdo);
        $id = (int)($_GET['team_id'] ?? 0);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !checkTeamPermission($pdo,$id,(int)$viewer['id'],['owner','admin'])) {
            http_response_code(403);
            echo json_encode(['status'=>'error']);
            break;
        }
        $photo = $_FILES['cover'] ?? null;
        $reset = ($_POST['reset'] ?? '') === '1';
        if (!$reset) {
            $file = $photo && $photo['error'] === UPLOAD_ERR_OK && $photo['size'] <= 1500000 ? $photo['tmp_name'] : '';
            $size = $file ? @getimagesize($file) : false;
            if (!$size || $size[0]>1600 || $size[1]>700 || !in_array($size['mime'],['image/jpeg','image/webp'],true)) {
                http_response_code(422);
                echo json_encode(['status'=>'error']);
                break;
            }
            $cover = 'data:'.$size['mime'].';base64,'.base64_encode(file_get_contents($file));
        }
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS team_covers (team_id INT PRIMARY KEY, image MEDIUMTEXT NOT NULL)");
            if ($reset) {
                $pdo->prepare("DELETE FROM team_covers WHERE team_id=?")->execute([$id]);
            } else {
                $pdo->prepare("INSERT INTO team_covers(team_id,image) VALUES (?,?) ON DUPLICATE KEY UPDATE image=VALUES(image)")->execute([$id,$cover]);
            }
            echo json_encode(['status'=>'success']);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['status'=>'error']);
        }
        break;

    case 'get_team_details':
        try {
            header('Cache-Control: private, no-store');
            $team_id = isset($_GET['team_id']) ? (int)$_GET['team_id'] : 0;
            $viewer = getAuthenticatedSessionUser($pdo);
            $req_user_id = (int)($viewer['id'] ?? 0);
            
            // JOIN to get the owner name
            $stmt = $pdo->prepare("SELECT t.*, u.name as owner_name FROM teams t LEFT JOIN users u ON t.owner_id = u.id WHERE t.id = ?");
            $stmt->execute([$team_id]);
            $team = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$team) {
                echo json_encode(["status" => "error", "message" => "Team not found"]);
                exit();
            }
            
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM team_players WHERE team_id = ?");
            $stmt->execute([$team_id]);
            $players_count = $stmt->fetchColumn();
            
            $team['players_count'] = $players_count;
            $team['team_code'] = formatTeamCode($team['id']);
            try {
                $coverStmt = $pdo->prepare("SELECT image FROM team_covers WHERE team_id=?");
                $coverStmt->execute([$team_id]);
                $team['cover_image'] = $coverStmt->fetchColumn() ?: '';
            } catch (PDOException $e) {
                if ($e->getCode() !== '42S02') throw $e;
                $team['cover_image'] = '';
            }
            $team['owner_code'] = !empty($team['owner_id']) ? formatPlayerCode($team['owner_id']) : '';
            
            // Calculate team ranking dynamically among active teams
            $stmtRank = $pdo->prepare("SELECT COUNT(*) + 1 FROM teams WHERE status = 'active' AND (wins > ? OR (wins = ? AND win_percentage > ?))");
            $stmtRank->execute([(int)$team['wins'], (int)$team['wins'], (float)$team['win_percentage']]);
            $team_rank = $stmtRank->fetchColumn();
            $team['rank'] = $team_rank;
            
            // Only fetch APPROVED members for squad display
            $stmt = $pdo->prepare("SELECT u.id, u.name, u.mobile, u.profile_image, u.cricket_role, u.batting_style, u.bat_matches, u.bat_innings, u.bat_notouts, u.bat_runs, u.bat_balls, u.bat_fours, u.bat_sixes, u.bowl_wickets, u.bowl_balls, u.bowl_runs, tp.is_captain, tp.is_vice_captain, tp.is_bench, tp.role as team_role FROM team_players tp JOIN users u ON tp.player_id = u.id WHERE tp.team_id = ? AND tp.status = 'approved'");
            $stmt->execute([$team_id]);
            $members = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($members as &$mem) {
                $mem['cricket_id'] = formatPlayerCode($mem['id']);
                $mem['style_tags'] = computePlayerStyleTags($mem);
            }
            unset($mem);
            
            // Only the owner and authorised captains can see the pending count.
            $pending_count = 0;
            
            // Determine requesting user's role on the team
            $user_role = 'none';
            $viewerStatus = null;
            $viewerPendingRequest = null;
            if ($req_user_id > 0) {
                if ($team['owner_id'] == $req_user_id) {
                    $user_role = 'owner';
                } else {
                    $stmtRole = $pdo->prepare("SELECT role FROM team_players WHERE team_id = ? AND player_id = ? AND status = 'approved'");
                    $stmtRole->execute([$team_id, $req_user_id]);
                    $dbRole = $stmtRole->fetchColumn();
                    if ($dbRole) {
                        $user_role = $dbRole;
                    }
                }
                if ($user_role !== 'none') {
                    $viewerStatus = 'member';
                } else {
                    $stmtRequest = $pdo->prepare("SELECT r.status, r.requested_at, u.profile_image,
                        u.cricket_role, u.batting_style, u.bowling_style, u.city
                        FROM team_join_requests r JOIN users u ON u.id = r.player_id
                        WHERE r.team_id = ? AND r.player_id = ? ORDER BY r.id DESC LIMIT 1");
                    $stmtRequest->execute([$team_id, $req_user_id]);
                    $request = $stmtRequest->fetch(PDO::FETCH_ASSOC);
                    $status = $request['status'] ?? null;
                    if (in_array($status, ['pending', 'rejected'], true)) $viewerStatus = $status;
                    if ($status === 'pending') {
                        $viewerPendingRequest = $request;
                        try {
                            syncPendingTeamJoinAlerts($pdo, null, $team_id, $req_user_id, true);
                        } catch (PDOException $e) {
                            error_log('Team join alert recovery failed: ' . $e->getMessage());
                        }
                    }
                }
            }
            
            $canManageRequests = canManageTeamJoinRequests($pdo, $team_id);
            if ($canManageRequests) {
                $stmtPending = $pdo->prepare("SELECT COUNT(*) FROM team_join_requests WHERE team_id = ? AND status = 'pending'");
                $stmtPending->execute([$team_id]);
                $pending_count = (int)$stmtPending->fetchColumn();
            }
            
            // Fetch match history for this team
            $stmt = $pdo->prepare("SELECT id, title, team1, team2, venue, start_time, status, winner, match_data FROM matches WHERE team1 = ? OR team2 = ? ORDER BY id DESC");
            $stmt->execute([$team['name'], $team['name']]);
            $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            echo json_encode([
                "status" => "success", 
                "team" => $team, 
                "members" => $members, 
                "user_role" => $user_role,
                "viewer_team_status" => $viewerStatus === null ? null : [
                    "name" => $viewer['name'],
                    "status" => $viewerStatus
                ],
                "viewer_pending_request" => $viewerPendingRequest,
                "can_manage_requests" => $canManageRequests,
                "pending_count" => $pending_count,
                "matches" => $matches
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'edit_team':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $team_id = (int)$data['team_id'];
            $user_id = (int)$data['user_id'];
            
            if (!checkTeamPermission($pdo, $team_id, $user_id, ['owner', 'admin'])) {
                echo json_encode(["status" => "error", "message" => "Unauthorized. Only the Team Owner or Admin can edit details."]);
                exit();
            }
            
            $name = formatTeamName(trim($data['name']));
            $abbreviation = trim($data['abbreviation']);
            $home_ground = trim($data['home_ground']);
            $color = trim($data['color']);
            $logo = isset($data['logo']) && !empty($data['logo']) ? compressBase64Image($data['logo'], 'webp', 256, 75) : null;
            $description = isset($data['description']) ? trim($data['description']) : null;
            $address = isset($data['address']) ? trim($data['address']) : null;
            $city = isset($data['city']) ? trim($data['city']) : null;
            $district = isset($data['district']) ? trim($data['district']) : null;
            
            if (empty($name)) {
                echo json_encode(["status" => "error", "message" => "Team name cannot be empty."]);
                exit();
            }
            
            if ($logo !== null) {
                $stmt = $pdo->prepare("UPDATE teams SET name = ?, abbreviation = ?, home_ground = ?, color = ?, logo = ?, description = ?, address = ?, city = ?, district = ? WHERE id = ?");
                $stmt->execute([$name, $abbreviation, $home_ground, $color, $logo, $description, $address, $city, $district, $team_id]);
            } else {
                $stmt = $pdo->prepare("UPDATE teams SET name = ?, abbreviation = ?, home_ground = ?, color = ?, description = ?, address = ?, city = ?, district = ? WHERE id = ?");
                $stmt->execute([$name, $abbreviation, $home_ground, $color, $description, $address, $city, $district, $team_id]);
            }
            
            echo json_encode(["status" => "success", "message" => "Team details updated successfully"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_team':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $team_id = (int)$data['team_id'];
            $user_id = (int)$data['user_id'];
            
            if (!checkTeamPermission($pdo, $team_id, $user_id, ['owner'])) {
                echo json_encode(["status" => "error", "message" => "Unauthorized. Only the Team Owner can delete this team."]);
                exit();
            }
            
            if (function_exists('cricEnsureRecoveryVaultTable')) {
                cricEnsureRecoveryVaultTable($pdo);
            }
            $stTeamSnap = $pdo->prepare("SELECT * FROM teams WHERE id = ? LIMIT 1");
            $stTeamSnap->execute([$team_id]);
            $teamSnap = $stTeamSnap->fetch(PDO::FETCH_ASSOC);
            $stTeamPlayersSnap = $pdo->prepare("SELECT * FROM team_players WHERE team_id = ?");
            $stTeamPlayersSnap->execute([$team_id]);
            $teamPlayersSnap = $stTeamPlayersSnap->fetchAll(PDO::FETCH_ASSOC);

            $pdo->beginTransaction();
            if ($teamSnap && function_exists('cricSnapshotForRecovery')) {
                cricSnapshotForRecovery($pdo, 'team', $team_id, $teamSnap['name'] ?? ("Team #$team_id"), [
                    'team' => $teamSnap,
                    'team_players' => $teamPlayersSnap
                ], $user_id ?: ($_SESSION['user_id'] ?? null), 'api', 'deleted', 'CD-TM' . str_pad((string)$team_id, 4, '0', STR_PAD_LEFT));
            }
            $stmt = $pdo->prepare("DELETE FROM team_players WHERE team_id = ?");
            $stmt->execute([$team_id]);
            $stmt = $pdo->prepare("DELETE FROM teams WHERE id = ?");
            $stmt->execute([$team_id]);
            $pdo->commit();
            
            echo json_encode(["status" => "success", "message" => "Team deleted successfully"]);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'toggle_team_admin':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $team_id = (int)$data['team_id'];
            $user_id = (int)$data['user_id'];
            $target_player_id = (int)$data['player_id'];
            $make_admin = (int)$data['make_admin'];
            
            if (!checkTeamPermission($pdo, $team_id, $user_id, ['owner'])) {
                echo json_encode(["status" => "error", "message" => "Unauthorized. Only the Team Owner can manage admins."]);
                exit();
            }
            
            $role = $make_admin === 1 ? 'admin' : 'member';
            $stmt = $pdo->prepare("UPDATE team_players SET role = ? WHERE team_id = ? AND player_id = ?");
            $stmt->execute([$role, $team_id, $target_player_id]);
            
            echo json_encode(["status" => "success", "message" => "Team player role updated successfully"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'global_search':
        try {
            $q = isset($_GET['q']) ? trim($_GET['q']) : '';
            if (strlen($q) < 2) {
                echo json_encode([
                    "status" => "success",
                    "data" => [
                        "players" => [],
                        "teams" => [],
                        "tournaments" => [],
                        "matches" => [],
                        "series" => []
                    ]
                ]);
                exit();
            }

            $likeQ = "%$q%";

            // Search Players (users table)
            $stmt = $pdo->prepare("SELECT id, name, profile_image, city, cricket_role FROM users WHERE name LIKE ? ORDER BY name ASC LIMIT 10");
            $stmt->execute([$likeQ]);
            $players = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Search Teams
            $stmt = $pdo->prepare("SELECT id, name, logo, captain, color FROM teams WHERE name LIKE ? AND status = 'active' ORDER BY name ASC LIMIT 10");
            $stmt->execute([$likeQ]);
            $teams = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Search Tournaments
            $stmt = $pdo->prepare("SELECT id, name, banner_url, venue, type, status FROM tournaments WHERE name LIKE ? AND status != 'pending_approval' ORDER BY name ASC LIMIT 10");
            $stmt->execute([$likeQ]);
            $tournaments = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Search Matches
            $stmt = $pdo->prepare("SELECT id, title, team1, team2, venue, status, start_time FROM matches WHERE title LIKE ? OR team1 LIKE ? OR team2 LIKE ? ORDER BY id DESC LIMIT 10");
            $stmt->execute([$likeQ, $likeQ, $likeQ]);
            $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Search Series
            $stmt = $pdo->prepare("SELECT id, name, status, team1, team2, total_matches, overs, format, venue FROM series WHERE (name LIKE ? OR team1 LIKE ? OR team2 LIKE ?) AND status IN ('active', 'completed') ORDER BY id DESC LIMIT 10");
            $stmt->execute([$likeQ, $likeQ, $likeQ]);
            $series = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                "status" => "success",
                "data" => [
                    "players" => $players,
                    "teams" => $teams,
                    "tournaments" => $tournaments,
                    "matches" => $matches,
                    "series" => $series
                ]
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_series':
        try {
            $filter = strtolower(trim((string)($_GET['filter'] ?? 'all')));
            $q = trim((string)($_GET['q'] ?? ''));
            $authUser = getAuthenticatedSessionUser($pdo);
            $uid = (int)($authUser['id'] ?? 0);

            $sql = "SELECT s.*, COALESCE(t1.logo, '') AS team1_logo, COALESCE(t2.logo, '') AS team2_logo,
                           u.name AS creator_name, g.city AS ground_city, uu.name AS umpire_name
                    FROM series s
                    LEFT JOIN teams t1 ON TRIM(LOWER(s.team1)) = TRIM(LOWER(t1.name))
                    LEFT JOIN teams t2 ON TRIM(LOWER(s.team2)) = TRIM(LOWER(t2.name))
                    LEFT JOIN users u ON s.created_by = u.id
                    LEFT JOIN grounds g ON g.id = s.ground_id
                    LEFT JOIN users uu ON uu.id = s.umpire_user_id
                    ORDER BY s.id DESC";
            $seriesRows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

            $matchStmt = $pdo->query("SELECT m.id, m.series_id, m.title, m.team1, m.team2, m.venue, m.status, m.winner, m.start_time, m.match_order, m.created_by, m.primary_scorer_id, m.assistant_scorer_ids, m.match_data, COALESCE(t1.logo, '') AS team1_logo, COALESCE(t2.logo, '') AS team2_logo FROM matches m LEFT JOIN teams t1 ON TRIM(LOWER(m.team1)) = TRIM(LOWER(t1.name)) LEFT JOIN teams t2 ON TRIM(LOWER(m.team2)) = TRIM(LOWER(t2.name)) WHERE m.series_id IS NOT NULL ORDER BY COALESCE(m.match_order, 999) ASC, m.start_time ASC, m.id ASC");
            $matchesBySeries = [];
            foreach ($matchStmt->fetchAll(PDO::FETCH_ASSOC) as $mrow) {
                $sid = (int)$mrow['series_id'];
                if (!isset($matchesBySeries[$sid])) $matchesBySeries[$sid] = [];
                $matchesBySeries[$sid][] = $mrow;
            }

            $out = [];
            foreach ($seriesRows as $sr) {
                $sid = (int)$sr['id'];
                $summary = summarizeSeriesMatches($sr, $matchesBySeries[$sid] ?? [], $authUser);
                if (strtolower((string)($sr['visibility'] ?? 'public')) === 'private' && !$summary['can_manage']) {
                    continue;
                }
                $rulesDecoded = !empty($sr['rules_json']) ? (json_decode($sr['rules_json'], true) ?: []) : [];
                $row = array_merge($sr, [
                    'team1' => $summary['team1'],
                    'team2' => $summary['team2'],
                    'total_matches' => $summary['total_matches'],
                    'scheduled_matches' => $summary['scheduled_matches'],
                    'completed_matches' => $summary['completed_matches'],
                    'live_matches' => $summary['live_matches'],
                    'upcoming_matches' => $summary['upcoming_matches'],
                    'team1_wins' => $summary['team1_wins'],
                    'team2_wins' => $summary['team2_wins'],
                    'ties' => $summary['ties'],
                    'effective_status' => $summary['effective_status'],
                    'result_text' => $summary['result_text'],
                    'series_code' => $summary['series_code'],
                    'can_manage' => $summary['can_manage'],
                    'rules' => $rulesDecoded
                ]);

                if ($filter === 'mine' && $uid > 0 && (int)($sr['created_by'] ?? 0) !== $uid) continue;
                if ($filter === 'active' && $row['effective_status'] !== 'active') continue;
                if ($filter === 'completed' && $row['effective_status'] !== 'completed') continue;
                if ($q !== '') {
                    $hay = strtolower(trim(($row['name'] ?? '') . ' ' . ($row['team1'] ?? '') . ' ' . ($row['team2'] ?? '') . ' ' . ($row['venue'] ?? '') . ' ' . ($row['city'] ?? '') . ' ' . ($row['series_code'] ?? '')));
                    if (strpos($hay, strtolower($q)) === false) continue;
                }
                $out[] = $row;
            }

            echo json_encode(["status" => "success", "data" => $out]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'create_series':
        try {
            $authUser = requireAuthenticatedUser($pdo, 'Please login to create a bilateral series.');
            $uid = (int)$authUser['id'];
            $data = json_decode(file_get_contents('php://input'), true) ?: [];

            $team1Name = formatTeamName($data['team1'] ?? '');
            $team2Name = formatTeamName($data['team2'] ?? '');
            $team1Id = (int)($data['team1_id'] ?? 0);
            $team2Id = (int)($data['team2_id'] ?? 0);
            $totalMatches = max(2, min(7, (int)($data['total_matches'] ?? 3)));
            $overs = max(1, min(100, (int)($data['overs'] ?? 20)));
            $ballsPerOver = max(4, min(8, (int)($data['balls_per_over'] ?? 6)));
            $matchType = trim((string)($data['match_type'] ?? ($overs <= 10 ? 'Box Cricket' : ($overs >= 40 ? 'One Day' : 'Limited Overs'))));
            $format = trim((string)($data['format'] ?? ($overs <= 10 ? 'T10' : ($overs <= 20 ? 'T20' : 'One Day'))));
            $ballType = trim((string)($data['ball_type'] ?? 'Leather'));
            $pitchType = trim((string)($data['pitch_type'] ?? 'Turf'));
            $category = trim((string)($data['category'] ?? 'Open')) ?: 'Open';
            $visibility = strtolower(trim((string)($data['visibility'] ?? 'public'))) === 'private' ? 'private' : 'public';
            $city = trim((string)($data['city'] ?? ''));
            $groundId = isset($data['ground_id']) && (int)$data['ground_id'] > 0 ? (int)$data['ground_id'] : null;
            $venue = trim((string)($data['venue'] ?? ''));
            if ($groundId && $venue === '') {
                $stG = $pdo->prepare("SELECT name, city FROM grounds WHERE id = ? LIMIT 1");
                $stG->execute([$groundId]);
                $gRow = $stG->fetch(PDO::FETCH_ASSOC);
                if ($gRow) {
                    $venue = $gRow['name'];
                    if ($city === '' && !empty($gRow['city'])) $city = $gRow['city'];
                }
            } elseif (!$groundId && $venue !== '') {
                $stG = $pdo->prepare("SELECT id, city FROM grounds WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1");
                $stG->execute([$venue]);
                $gRow = $stG->fetch(PDO::FETCH_ASSOC);
                if ($gRow) {
                    $groundId = (int)$gRow['id'];
                    if ($city === '' && !empty($gRow['city'])) $city = $gRow['city'];
                }
            }
            if ($venue === '') $venue = $city !== '' ? "{$city} Ground" : 'Home Ground';

            $startDate = trim((string)($data['start_date'] ?? date('Y-m-d')));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) $startDate = date('Y-m-d');
            $startTimeOnly = trim((string)($data['start_time'] ?? '09:00'));
            if (!preg_match('/^\d{2}:\d{2}$/', $startTimeOnly)) $startTimeOnly = '09:00';
            $matchGapDays = max(1, min(14, (int)($data['match_gap_days'] ?? 1)));

            $rawRules = is_array($data['rules'] ?? null) ? $data['rules'] : [];
            $rules = [
                'wideRuns' => max(1, min(5, (int)($rawRules['wideRuns'] ?? 1))),
                'noballRuns' => max(1, min(5, (int)($rawRules['noballRuns'] ?? 1))),
                'wideCounts' => !empty($rawRules['wideCounts']),
                'noballCounts' => !empty($rawRules['noballCounts']),
                'wideRebowl' => !array_key_exists('wideRebowl', $rawRules) || !empty($rawRules['wideRebowl']),
                'freehit' => !array_key_exists('freehit', $rawRules) || !empty($rawRules['freehit']),
                'superOver' => !array_key_exists('superOver', $rawRules) || !empty($rawRules['superOver']),
                'powerplayOvers' => max(0, min($overs, (int)($rawRules['powerplayOvers'] ?? round($overs * 0.3)))),
                'maxOversPerBowler' => max(1, min($overs, (int)($rawRules['maxOversPerBowler'] ?? max(1, ceil($overs / 5)))))
            ];
            $rawWagon = is_array($data['wagonWheel'] ?? null) ? $data['wagonWheel'] : [];
            $wagonWheel = [
                'dotBall' => !empty($rawWagon['dotBall']),
                'singles' => !empty($rawWagon['singles']),
                'boundary' => !array_key_exists('boundary', $rawWagon) || !empty($rawWagon['boundary'])
            ];
            $rulesJson = json_encode($rules);
            $squadA = normalizeSeriesPlayerRows($data['squad_a'] ?? []);
            $squadB = normalizeSeriesPlayerRows($data['squad_b'] ?? []);
            $lineupA = buildSeriesLineupEntries($data['playing_xi_a'] ?? []);
            $lineupB = buildSeriesLineupEntries($data['playing_xi_b'] ?? []);
            $hasExplicitXi = !empty($lineupA) || !empty($lineupB);
            if ($hasExplicitXi) {
                if (count($lineupA) < 2 || count($lineupA) > 11 || count($lineupB) < 2 || count($lineupB) > 11) {
                    http_response_code(422);
                    echo json_encode(["status" => "error", "message" => "Each team must have between 2 and 11 players in Playing XI."]);
                    break;
                }
                $capA = array_filter($lineupA, fn($p) => !empty($p['isCaptain']));
                $capB = array_filter($lineupB, fn($p) => !empty($p['isCaptain']));
                if (empty($capA) || empty($capB)) {
                    http_response_code(422);
                    echo json_encode(["status" => "error", "message" => "Each team Playing XI must have a Captain (C) assigned."]);
                    break;
                }
                $xiKeysA = array_map(fn($p) => strtolower(trim((string)$p['name'])) . '|' . (string)$p['player_id'], $lineupA);
                $xiNamesA = array_map(fn($p) => strtolower(trim((string)$p['name'])), $lineupA);
                foreach ($lineupB as $pb) {
                    $nmB = strtolower(trim((string)$pb['name']));
                    $kB = $nmB . '|' . (string)$pb['player_id'];
                    if (in_array($kB, $xiKeysA, true) || ($nmB !== '' && in_array($nmB, $xiNamesA, true))) {
                        http_response_code(422);
                        echo json_encode(["status" => "error", "message" => "A player cannot belong to both teams' Playing XI."]);
                        break 2;
                    }
                }
            }
            $umpireUserId = null;
            if (isset($data['umpire_user_id']) && (int)$data['umpire_user_id'] > 0) {
                try {
                    $umpireUserId = resolveMatchUmpire($pdo, $data['umpire_user_id'], [$lineupA, $lineupB]);
                } catch (InvalidArgumentException $e) {
                    http_response_code(422);
                    echo json_encode(["status" => "error", "message" => $e->getMessage()]);
                    break;
                }
            }
            $organizerName = trim((string)($data['organizer_name'] ?? ($authUser['name'] ?? '')));
            $organizerContact = trim((string)($data['organizer_contact'] ?? ($authUser['mobile'] ?? '')));
            $description = trim((string)($data['description'] ?? ''));

            $resolved = resolveAnySeriesTeams($pdo, $team1Name, $team2Name, $team1Id, $team2Id);
            if (count($resolved) !== 2) {
                http_response_code(422);
                echo json_encode(["status" => "error", "message" => "Please select two different active registered teams."]);
                break;
            }
            $t1Row = $resolved[0];
            $t2Row = $resolved[1];
            $team1Name = formatTeamName($t1Row['name']);
            $team2Name = formatTeamName($t2Row['name']);

            $name = trim((string)($data['name'] ?? ''));
            if ($name === '') {
                $name = "{$team1Name} vs {$team2Name} ({$totalMatches}-Match {$format} Series)";
            }

            $chkStmt = $pdo->prepare("SELECT id FROM series WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1");
            $chkStmt->execute([$name]);
            if ($chkStmt->fetchColumn()) {
                $name .= ' · ' . date('M Y');
                $chkStmt->execute([$name]);
                if ($chkStmt->fetchColumn()) {
                    $name .= ' #' . substr((string)time(), -3);
                }
            }

            $insSeries = $pdo->prepare("INSERT INTO series (name, team1, team2, team1_id, team2_id, total_matches, overs, format, match_type, balls_per_over, ball_type, pitch_type, category, visibility, city, ground_id, venue, rules_json, umpire_user_id, organizer_name, organizer_contact, start_date, start_time, match_gap_days, description, created_by, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active')");
            $insSeries->execute([
                $name, $team1Name, $team2Name,
                (int)$t1Row['id'], (int)$t2Row['id'],
                $totalMatches, $overs, $format, $matchType, $ballsPerOver, $ballType, $pitchType,
                $category, $visibility, $city, $groundId, $venue, $rulesJson,
                $umpireUserId, $organizerName, $organizerContact, $startDate, $startTimeOnly, $matchGapDays,
                $description, $uid
            ]);
            $seriesId = (int)$pdo->lastInsertId();

            $autoSchedule = !array_key_exists('auto_schedule', $data) || !empty($data['auto_schedule']);
            $createdMatches = [];
            if ($autoSchedule) {
                $baseTs = strtotime("{$startDate} {$startTimeOnly}:00") ?: time();
                $insMatch = $pdo->prepare("INSERT INTO matches (title, team1, team2, venue, ground_id, start_time, status, winner, match_data, match_uuid, created_by, primary_scorer_id, assistant_scorer_ids, umpire_user_id, series_id, match_order) VALUES (?, ?, ?, ?, ?, ?, 'upcoming', '', ?, ?, ?, ?, '', ?, ?, ?)");
                $updJson = $pdo->prepare("UPDATE matches SET match_data = ? WHERE id = ?");

                for ($i = 1; $i <= $totalMatches; $i++) {
                    $matchTitle = "{$team1Name} vs {$team2Name} - Match {$i}";
                    $matchStart = date('Y-m-d H:i:s', $baseTs + (($i - 1) * $matchGapDays * 86400));
                    $mUuid = 'series_' . $seriesId . '_m' . $i . '_' . bin2hex(random_bytes(4));
                    $md = [
                        'title' => $matchTitle,
                        'teams' => [$team1Name, $team2Name],
                        'teamIds' => [(int)$t1Row['id'], (int)$t2Row['id']],
                        'teamLogos' => [$t1Row['logo'] ?? '', $t2Row['logo'] ?? ''],
                        'venue' => $venue,
                        'ground_id' => $groundId,
                        'city' => $city,
                        'startTime' => $matchStart,
                        'noOfOvers' => $overs,
                        'ballsPerOver' => $ballsPerOver,
                        'matchType' => $matchType,
                        'ballType' => $ballType,
                        'pitchType' => $pitchType,
                        'rules' => $rules,
                        'wagonWheel' => $wagonWheel,
                        'noOfPlayers' => count($lineupA) >= 2 ? count($lineupA) : 11,
                        'squads' => [
                            !empty($squadA) ? $squadA : $lineupA,
                            !empty($squadB) ? $squadB : $lineupB
                        ],
                        'teamLineUp' => [$lineupA, $lineupB],
                        'teamSubstitutes' => [
                            array_values(array_filter($squadA, fn($s) => !in_array((string)$s['id'], array_map(fn($x) => (string)$x['player_id'], $lineupA), true))),
                            array_values(array_filter($squadB, fn($s) => !in_array((string)$s['id'], array_map(fn($x) => (string)$x['player_id'], $lineupB), true)))
                        ],
                        'umpire_user_id' => $umpireUserId,
                        'matchUuid' => $mUuid,
                        'series_id' => $seriesId,
                        'seriesId' => $seriesId,
                        'seriesName' => $name,
                        'seriesMatchNo' => $i,
                        'created_by' => $uid,
                        'primary_scorer_id' => $uid,
                        'assistant_scorer_ids' => '',
                        'status' => 'upcoming'
                    ];
                    $insMatch->execute([
                        $matchTitle, $team1Name, $team2Name, $venue, $groundId, $matchStart,
                        json_encode($md), $mUuid, $uid, $uid, $umpireUserId, $seriesId, $i
                    ]);
                    $mid = (int)$pdo->lastInsertId();
                    $md['dbMatchId'] = $mid;
                    $updJson->execute([json_encode($md), $mid]);
                    $createdMatches[] = ['id' => $mid, 'title' => $matchTitle, 'match_order' => $i, 'start_time' => $matchStart];
                }
            }

            cricNotifyAdmins($pdo, 'series_created', $seriesId, 'New bilateral series created', "{$name} ({$team1Name} vs {$team2Name}, {$totalMatches} matches) [#{$seriesId}].", false);
            echo json_encode([
                "status" => "success",
                "series_id" => $seriesId,
                "series_code" => formatSeriesCode($seriesId),
                "matches" => $createdMatches,
                "message" => "{$totalMatches}-Match Bilateral Series created!"
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'add_series_match':
        try {
            $authUser = requireAuthenticatedUser($pdo, 'Please login to schedule a series match.');
            $uid = (int)$authUser['id'];
            $role = strtolower(trim((string)($authUser['role'] ?? '')));
            $data = json_decode(file_get_contents('php://input'), true) ?: [];

            $seriesId = (int)($data['series_id'] ?? 0);
            if ($seriesId <= 0) {
                echo json_encode(["status" => "error", "message" => "Series ID is required."]);
                break;
            }
            $stmt = $pdo->prepare("SELECT * FROM series WHERE id = ?");
            $stmt->execute([$seriesId]);
            $series = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$series) {
                echo json_encode(["status" => "error", "message" => "Series not found."]);
                break;
            }
            $ownerId = (int)($series['created_by'] ?? 0);
            if ($ownerId > 0 && $ownerId !== $uid && !in_array($role, ['admin', 'super_admin'], true)) {
                http_response_code(403);
                echo json_encode(["status" => "error", "message" => "Only the series creator or admin can add matches."]);
                break;
            }

            $t1Name = formatTeamName($data['team1'] ?? ($series['team1'] ?? ''));
            $t2Name = formatTeamName($data['team2'] ?? ($series['team2'] ?? ''));
            $t1Id = (int)($data['team1_id'] ?? ($series['team1_id'] ?? 0));
            $t2Id = (int)($data['team2_id'] ?? ($series['team2_id'] ?? 0));

            $resolved = resolveAnySeriesTeams($pdo, $t1Name, $t2Name, $t1Id, $t2Id);
            if (count($resolved) !== 2) {
                http_response_code(422);
                echo json_encode(["status" => "error", "message" => "Please select two different active registered teams."]);
                break;
            }
            $t1Row = $resolved[0];
            $t2Row = $resolved[1];
            $t1Name = formatTeamName($t1Row['name']);
            $t2Name = formatTeamName($t2Row['name']);

            $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE series_id = ?");
            $cntStmt->execute([$seriesId]);
            $nextNo = (int)$cntStmt->fetchColumn() + 1;

            $groundId = isset($data['ground_id']) && (int)$data['ground_id'] > 0
                ? (int)$data['ground_id']
                : (!empty($series['ground_id']) ? (int)$series['ground_id'] : null);
            $venue = trim((string)($data['venue'] ?? ($series['venue'] ?? 'Home Ground'))) ?: 'Home Ground';
            $overs = max(1, min(100, (int)($data['overs'] ?? ($series['overs'] ?? 20))));
            $ballsPerOver = max(4, min(8, (int)($series['balls_per_over'] ?? 6)));
            $umpireId = !empty($data['umpire_user_id']) ? (int)$data['umpire_user_id'] : (!empty($series['umpire_user_id']) ? (int)$series['umpire_user_id'] : null);
            $rulesDecoded = !empty($series['rules_json']) ? (json_decode($series['rules_json'], true) ?: []) : [];
            $addLineupA = buildSeriesLineupEntries($data['playing_xi_a'] ?? []);
            $addLineupB = buildSeriesLineupEntries($data['playing_xi_b'] ?? []);
            $addSqA = normalizeSeriesPlayerRows($data['squad_a'] ?? []);
            $addSqB = normalizeSeriesPlayerRows($data['squad_b'] ?? []);
            if (empty($addLineupA) && empty($addLineupB)) {
                $prevStmt = $pdo->prepare("SELECT match_data FROM matches WHERE series_id = ? AND match_data IS NOT NULL ORDER BY match_order ASC, id ASC LIMIT 1");
                $prevStmt->execute([$seriesId]);
                $prevMdRaw = $prevStmt->fetchColumn();
                $prevMd = $prevMdRaw ? (json_decode((string)$prevMdRaw, true) ?: []) : [];
                if (!empty($prevMd['teamLineUp']) && is_array($prevMd['teamLineUp'])) {
                    $addLineupA = buildSeriesLineupEntries($prevMd['teamLineUp'][0] ?? []);
                    $addLineupB = buildSeriesLineupEntries($prevMd['teamLineUp'][1] ?? []);
                }
                if (empty($addSqA) && !empty($prevMd['squads'][0])) $addSqA = normalizeSeriesPlayerRows($prevMd['squads'][0]);
                if (empty($addSqB) && !empty($prevMd['squads'][1])) $addSqB = normalizeSeriesPlayerRows($prevMd['squads'][1]);
            }
            if ($umpireId) {
                try {
                    $umpireId = resolveMatchUmpire($pdo, $umpireId, [$addLineupA, $addLineupB]);
                } catch (InvalidArgumentException $e) {
                    http_response_code(422);
                    echo json_encode(["status" => "error", "message" => $e->getMessage()]);
                    break;
                }
            }
            $startTime = trim((string)($data['start_time'] ?? date('Y-m-d H:i:s')));
            $matchTitle = trim((string)($data['title'] ?? "{$t1Name} vs {$t2Name} - Match {$nextNo}"));
            $mUuid = 'series_' . $seriesId . '_m' . $nextNo . '_' . bin2hex(random_bytes(4));

            $md = [
                'title' => $matchTitle,
                'teams' => [$t1Name, $t2Name],
                'teamIds' => [(int)$t1Row['id'], (int)$t2Row['id']],
                'teamLogos' => [$t1Row['logo'] ?? '', $t2Row['logo'] ?? ''],
                'venue' => $venue,
                'ground_id' => $groundId,
                'city' => $series['city'] ?? '',
                'startTime' => $startTime,
                'noOfOvers' => $overs,
                'ballsPerOver' => $ballsPerOver,
                'matchType' => $series['match_type'] ?? ($series['format'] ?? 'Limited Overs'),
                'ballType' => $series['ball_type'] ?? 'Leather',
                'pitchType' => $series['pitch_type'] ?? 'Turf',
                'rules' => $rulesDecoded,
                'noOfPlayers' => count($addLineupA) >= 2 ? count($addLineupA) : 11,
                'squads' => [
                    !empty($addSqA) ? $addSqA : $addLineupA,
                    !empty($addSqB) ? $addSqB : $addLineupB
                ],
                'teamLineUp' => [$addLineupA, $addLineupB],
                'umpire_user_id' => $umpireId,
                'matchUuid' => $mUuid,
                'series_id' => $seriesId,
                'seriesId' => $seriesId,
                'seriesName' => $series['name'],
                'seriesMatchNo' => $nextNo,
                'created_by' => $uid,
                'primary_scorer_id' => $uid,
                'assistant_scorer_ids' => '',
                'status' => 'upcoming'
            ];

            $ins = $pdo->prepare("INSERT INTO matches (title, team1, team2, venue, ground_id, start_time, status, winner, match_data, match_uuid, created_by, primary_scorer_id, assistant_scorer_ids, umpire_user_id, series_id, match_order) VALUES (?, ?, ?, ?, ?, ?, 'upcoming', '', ?, ?, ?, ?, '', ?, ?, ?)");
            $ins->execute([$matchTitle, $t1Name, $t2Name, $venue, $groundId, $startTime, json_encode($md), $mUuid, $uid, $uid, $umpireId, $seriesId, $nextNo]);
            $mid = (int)$pdo->lastInsertId();
            $md['dbMatchId'] = $mid;
            $pdo->prepare("UPDATE matches SET match_data = ? WHERE id = ?")->execute([json_encode($md), $mid]);

            if ($nextNo > (int)($series['total_matches'] ?? 0)) {
                $pdo->prepare("UPDATE series SET total_matches = ? WHERE id = ?")->execute([$nextNo, $seriesId]);
            }
            if (empty($series['team1']) && empty($series['team2'])) {
                $pdo->prepare("UPDATE series SET team1 = ?, team2 = ?, team1_id = ?, team2_id = ? WHERE id = ?")
                    ->execute([$t1Name, $t2Name, (int)$t1Row['id'], (int)$t2Row['id'], $seriesId]);
            }

            cricNotifyAdmins($pdo, 'series_created', $seriesId, 'Series match added', "Match {$nextNo} ({$t1Name} vs {$t2Name}) added to {$series['name']} [#{$seriesId}].", false);
            echo json_encode(["status" => "success", "match_id" => $mid, "message" => "Match added to series."]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_series_details':
        try {
            $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
            if ($id === 0) {
                echo json_encode(["status" => "error", "message" => "Series ID is required"]);
                exit();
            }

            $authUser = getAuthenticatedSessionUser($pdo);
            $stmt = $pdo->prepare("SELECT s.*, COALESCE(t1.logo, '') AS team1_logo, COALESCE(t2.logo, '') AS team2_logo,
                                          u.name AS creator_name, g.city AS ground_city, g.area AS ground_area,
                                          uu.name AS umpire_name, uu.profile_image AS umpire_avatar
                                   FROM series s
                                   LEFT JOIN teams t1 ON TRIM(LOWER(s.team1)) = TRIM(LOWER(t1.name))
                                   LEFT JOIN teams t2 ON TRIM(LOWER(s.team2)) = TRIM(LOWER(t2.name))
                                   LEFT JOIN users u ON s.created_by = u.id
                                   LEFT JOIN grounds g ON g.id = s.ground_id
                                   LEFT JOIN users uu ON uu.id = s.umpire_user_id
                                   WHERE s.id = ?");
            $stmt->execute([$id]);
            $series = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$series) {
                echo json_encode(["status" => "error", "message" => "Series not found"]);
                exit();
            }

            $stmt = $pdo->prepare("SELECT m.id, m.title, m.team1, m.team2, m.venue, m.ground_id, m.status, m.winner, m.start_time, m.match_order, m.created_by, m.primary_scorer_id, m.assistant_scorer_ids, m.umpire_user_id, m.series_id, m.match_data, COALESCE(t1.logo, '') AS team1_logo, COALESCE(t2.logo, '') AS team2_logo
                                   FROM matches m
                                   LEFT JOIN teams t1 ON TRIM(LOWER(m.team1)) = TRIM(LOWER(t1.name))
                                   LEFT JOIN teams t2 ON TRIM(LOWER(m.team2)) = TRIM(LOWER(t2.name))
                                   WHERE m.series_id = ?
                                   ORDER BY COALESCE(m.match_order, 999) ASC, m.start_time ASC, m.id ASC");
            $stmt->execute([$id]);
            $rawMatches = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $summary = summarizeSeriesMatches($series, $rawMatches, $authUser);
            $rulesDecoded = !empty($series['rules_json']) ? (json_decode($series['rules_json'], true) ?: []) : [];

            // Enrich series leaderboard rows with registered player_id & profile_image from users
            $lbPids = [];
            $lbNames = [];
            foreach (['all_batting', 'all_bowling', 'all_fielding', 'mvp_leaders'] as $lk) {
                foreach (($summary[$lk] ?? []) as $lr) {
                    if (!empty($lr['player_id'])) $lbPids[] = (int)$lr['player_id'];
                    $nm = strtolower(trim((string)($lr['name'] ?? '')));
                    if ($nm !== '') $lbNames[] = $nm;
                }
            }
            $lbPids = array_values(array_unique(array_filter($lbPids)));
            $lbNames = array_values(array_unique(array_filter($lbNames)));
            $userById = [];
            $userByName = [];
            if (!empty($lbPids) || !empty($lbNames)) {
                $conds = [];
                $params = [];
                if (!empty($lbPids)) {
                    $conds[] = 'id IN (' . implode(',', array_fill(0, count($lbPids), '?')) . ')';
                    $params = array_merge($params, $lbPids);
                }
                if (!empty($lbNames)) {
                    $conds[] = 'LOWER(TRIM(name)) IN (' . implode(',', array_fill(0, count($lbNames), '?')) . ')';
                    $params = array_merge($params, $lbNames);
                }
                $uStmt = $pdo->prepare("SELECT id, name, profile_image FROM users WHERE " . implode(' OR ', $conds));
                $uStmt->execute($params);
                foreach ($uStmt->fetchAll(PDO::FETCH_ASSOC) as $uRow) {
                    $userById[(int)$uRow['id']] = $uRow;
                    $userByName[strtolower(trim((string)$uRow['name']))] = $uRow;
                }
            }
            $enrichLbList = function ($list) use ($userById, $userByName) {
                foreach ($list as &$item) {
                    $pid = (int)($item['player_id'] ?? 0);
                    $nm = strtolower(trim((string)($item['name'] ?? '')));
                    $u = ($pid > 0 && isset($userById[$pid])) ? $userById[$pid] : ($userByName[$nm] ?? null);
                    if ($u) {
                        if ($pid <= 0) $item['player_id'] = (int)$u['id'];
                        if (!empty($u['profile_image'])) $item['profile_image'] = $u['profile_image'];
                    }
                }
                unset($item);
                return $list;
            };
            $allBatOut = $enrichLbList($summary['all_batting'] ?? []);
            $allBowlOut = $enrichLbList($summary['all_bowling'] ?? []);
            $allFieldOut = $enrichLbList($summary['all_fielding'] ?? []);
            $allMvpOut = $enrichLbList($summary['mvp_leaders'] ?? []);

            $seriesOut = array_merge($series, [
                'team1' => $summary['team1'],
                'team2' => $summary['team2'],
                'total_matches' => $summary['total_matches'],
                'scheduled_matches' => $summary['scheduled_matches'],
                'completed_matches' => $summary['completed_matches'],
                'live_matches' => $summary['live_matches'],
                'upcoming_matches' => $summary['upcoming_matches'],
                'team1_wins' => $summary['team1_wins'],
                'team2_wins' => $summary['team2_wins'],
                'ties' => $summary['ties'],
                'effective_status' => $summary['effective_status'],
                'result_text' => $summary['result_text'],
                'series_code' => $summary['series_code'],
                'can_manage' => $summary['can_manage'],
                'rules' => $rulesDecoded
            ]);

            echo json_encode([
                "status" => "success",
                "series" => $seriesOut,
                "matches" => $summary['matches'],
                "top_batters" => array_slice($allBatOut, 0, 10),
                "top_bowlers" => array_slice($allBowlOut, 0, 10),
                "all_batting" => $allBatOut,
                "all_bowling" => $allBowlOut,
                "all_fielding" => $allFieldOut,
                "mvp_leaders" => $allMvpOut,
                "leaderboards" => [
                    "batters" => $allBatOut,
                    "bowlers" => $allBowlOut,
                    "fielding" => $allFieldOut,
                    "mvp" => $allMvpOut
                ]
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_series':
        try {
            $authUser = requireAuthenticatedUser($pdo, 'Please login to edit series.');
            $uid = (int)$authUser['id'];
            $role = strtolower(trim((string)($authUser['role'] ?? '')));
            $data = json_decode(file_get_contents('php://input'), true) ?: [];
            $seriesId = (int)($data['series_id'] ?? ($data['id'] ?? 0));
            if ($seriesId <= 0) {
                http_response_code(422);
                echo json_encode(["status" => "error", "message" => "Series ID is required."]);
                break;
            }
            $sStmt = $pdo->prepare("SELECT * FROM series WHERE id = ?");
            $sStmt->execute([$seriesId]);
            $series = $sStmt->fetch(PDO::FETCH_ASSOC);
            if (!$series) {
                http_response_code(404);
                echo json_encode(["status" => "error", "message" => "Series not found."]);
                break;
            }
            $isAdmin = in_array($role, ['admin', 'super_admin'], true);
            if (!$isAdmin && (int)$series['created_by'] !== $uid) {
                http_response_code(403);
                echo json_encode(["status" => "error", "message" => "Only the series organizer can edit series info."]);
                break;
            }

            $name = trim((string)($data['name'] ?? ($series['name'] ?? '')));
            if ($name === '') $name = (string)$series['name'];
            $category = trim((string)($data['category'] ?? ($series['category'] ?? 'Open'))) ?: 'Open';
            $visibility = strtolower(trim((string)($data['visibility'] ?? ($series['visibility'] ?? 'public')))) === 'private' ? 'private' : 'public';
            $overs = max(1, min(100, (int)($data['overs'] ?? ($series['overs'] ?? 20))));
            $ballsPerOver = max(4, min(8, (int)($data['balls_per_over'] ?? ($series['balls_per_over'] ?? 6))));
            $ballType = trim((string)($data['ball_type'] ?? ($series['ball_type'] ?? 'Tennis'))) ?: 'Tennis';
            $pitchType = trim((string)($data['pitch_type'] ?? ($series['pitch_type'] ?? 'Turf'))) ?: 'Turf';
            $city = trim((string)($data['city'] ?? ($series['city'] ?? 'Nagpur'))) ?: 'Nagpur';
            $venue = trim((string)($data['venue'] ?? ($series['venue'] ?? 'Home Ground'))) ?: 'Home Ground';
            $groundId = array_key_exists('ground_id', $data)
                ? (!empty($data['ground_id']) ? (int)$data['ground_id'] : null)
                : (!empty($series['ground_id']) ? (int)$series['ground_id'] : null);
            $orgName = trim((string)($data['organizer_name'] ?? ($series['organizer_name'] ?? '')));
            $orgContact = trim((string)($data['organizer_contact'] ?? ($series['organizer_contact'] ?? '')));
            $description = trim((string)($data['description'] ?? ($series['description'] ?? '')));

            $existingRules = !empty($series['rules_json']) ? (json_decode((string)$series['rules_json'], true) ?: []) : [];
            $inRules = is_array($data['rules'] ?? null) ? $data['rules'] : [];
            $rules = [
                'wideRuns' => max(1, min(5, (int)($inRules['wideRuns'] ?? ($existingRules['wideRuns'] ?? 1)))),
                'noballRuns' => max(1, min(5, (int)($inRules['noballRuns'] ?? ($existingRules['noballRuns'] ?? 1)))),
                'wideCounts' => array_key_exists('wideCounts', $inRules) ? !empty($inRules['wideCounts']) : !empty($existingRules['wideCounts']),
                'noballCounts' => array_key_exists('noballCounts', $inRules) ? !empty($inRules['noballCounts']) : !empty($existingRules['noballCounts']),
                'wideRebowl' => array_key_exists('wideRebowl', $inRules) ? !empty($inRules['wideRebowl']) : (!array_key_exists('wideRebowl', $existingRules) || !empty($existingRules['wideRebowl'])),
                'freehit' => array_key_exists('freehit', $inRules) ? !empty($inRules['freehit']) : (!array_key_exists('freehit', $existingRules) || !empty($existingRules['freehit'])),
                'superOver' => array_key_exists('superOver', $inRules) ? !empty($inRules['superOver']) : (!array_key_exists('superOver', $existingRules) || !empty($existingRules['superOver'])),
                'powerplayOvers' => max(0, min($overs, (int)($inRules['powerplayOvers'] ?? ($existingRules['powerplayOvers'] ?? round($overs * 0.3))))),
                'maxOversPerBowler' => max(1, min($overs, (int)($inRules['maxOversPerBowler'] ?? ($existingRules['maxOversPerBowler'] ?? max(1, ceil($overs / 5))))))
            ];
            $format = $overs <= 10 ? 'T10' : ($overs <= 20 ? 'T20' : 'One Day');

            $pdo->beginTransaction();
            $upd = $pdo->prepare("UPDATE series SET name = ?, category = ?, visibility = ?, overs = ?, format = ?, balls_per_over = ?, ball_type = ?, pitch_type = ?, city = ?, venue = ?, ground_id = ?, rules_json = ?, organizer_name = ?, organizer_contact = ?, description = ? WHERE id = ?");
            $upd->execute([$name, $category, $visibility, $overs, $format, $ballsPerOver, $ballType, $pitchType, $city, $venue, $groundId, json_encode($rules), $orgName, $orgContact, $description, $seriesId]);

            // Propagate updated rules/venue/overs cleanly to upcoming scheduled matches
            $mStmt = $pdo->prepare("SELECT id, match_data FROM matches WHERE series_id = ? AND status IN ('upcoming', 'scheduled')");
            $mStmt->execute([$seriesId]);
            $updM = $pdo->prepare("UPDATE matches SET venue = ?, ground_id = ?, match_data = ? WHERE id = ?");
            foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $mrow) {
                $md = !empty($mrow['match_data']) ? (json_decode((string)$mrow['match_data'], true) ?: []) : [];
                $md['venue'] = $venue;
                $md['ground_id'] = $groundId;
                $md['city'] = $city;
                $md['noOfOvers'] = $overs;
                $md['ballsPerOver'] = $ballsPerOver;
                $md['ballType'] = $ballType;
                $md['pitchType'] = $pitchType;
                $md['seriesName'] = $name;
                $md['rules'] = $rules;
                $updM->execute([$venue, $groundId, json_encode($md), (int)$mrow['id']]);
            }
            $pdo->commit();
            echo json_encode(["status" => "success", "message" => "Series details and upcoming fixtures updated."]);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_series':
        try {
            $authUser = requireAuthenticatedUser($pdo, 'Please login to delete series.');
            $uid = (int)$authUser['id'];
            $role = strtolower(trim((string)($authUser['role'] ?? '')));
            $data = json_decode(file_get_contents('php://input'), true) ?: [];
            $seriesId = (int)($data['series_id'] ?? ($data['id'] ?? 0));
            if ($seriesId <= 0) {
                http_response_code(422);
                echo json_encode(["status" => "error", "message" => "Series ID is required."]);
                break;
            }
            $sStmt = $pdo->prepare("SELECT id, created_by FROM series WHERE id = ?");
            $sStmt->execute([$seriesId]);
            $series = $sStmt->fetch(PDO::FETCH_ASSOC);
            if (!$series) {
                http_response_code(404);
                echo json_encode(["status" => "error", "message" => "Series not found."]);
                break;
            }
            $isAdmin = in_array($role, ['admin', 'super_admin'], true);
            if (!$isAdmin && (int)$series['created_by'] !== $uid) {
                http_response_code(403);
                echo json_encode(["status" => "error", "message" => "Only the series organizer can delete this series."]);
                break;
            }
            $liveChk = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE series_id = ? AND status = 'running'");
            $liveChk->execute([$seriesId]);
            if ((int)$liveChk->fetchColumn() > 0) {
                http_response_code(422);
                echo json_encode(["status" => "error", "message" => "Finish or close active live matches before deleting this series."]);
                break;
            }
            $stSeriesMatches = $pdo->prepare("SELECT * FROM matches WHERE series_id = ?");
            $stSeriesMatches->execute([$seriesId]);
            $seriesMatches = $stSeriesMatches->fetchAll(PDO::FETCH_ASSOC);

            $pdo->beginTransaction();
            if (function_exists('cricRollbackDeletedMatchStats')) {
                foreach ($seriesMatches as $smRow) {
                    cricRollbackDeletedMatchStats($pdo, $smRow);
                }
            }
            $pdo->prepare("DELETE FROM matches WHERE series_id = ?")->execute([$seriesId]);
            $pdo->prepare("DELETE FROM series WHERE id = ?")->execute([$seriesId]);
            $pdo->commit();
            if (function_exists('cricInvalidateTopPerformersCache')) cricInvalidateTopPerformersCache();
            echo json_encode(["status" => "success", "message" => "Series and scheduled matches deleted."]);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_series_match':
        try {
            $authUser = requireAuthenticatedUser($pdo, 'Please login to edit match.');
            $uid = (int)$authUser['id'];
            $role = strtolower(trim((string)($authUser['role'] ?? '')));
            $data = json_decode(file_get_contents('php://input'), true) ?: [];
            $matchId = (int)($data['match_id'] ?? ($data['id'] ?? 0));
            $seriesId = (int)($data['series_id'] ?? 0);
            if ($matchId <= 0) {
                http_response_code(422);
                echo json_encode(["status" => "error", "message" => "Match ID is required."]);
                break;
            }
            $stmt = $pdo->prepare("SELECT m.*, s.created_by AS series_owner FROM matches m LEFT JOIN series s ON s.id = m.series_id WHERE m.id = ?");
            $stmt->execute([$matchId]);
            $mRow = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$mRow || ($seriesId > 0 && (int)$mRow['series_id'] !== $seriesId)) {
                http_response_code(404);
                echo json_encode(["status" => "error", "message" => "Series match not found."]);
                break;
            }
            $isAdmin = in_array($role, ['admin', 'super_admin'], true);
            $canEdit = $isAdmin || (int)$mRow['created_by'] === $uid || (int)($mRow['series_owner'] ?? 0) === $uid || (int)$mRow['primary_scorer_id'] === $uid;
            if (!$canEdit) {
                http_response_code(403);
                echo json_encode(["status" => "error", "message" => "Only the organizer or assigned scorer can edit this match."]);
                break;
            }
            $st = strtolower(trim((string)($mRow['status'] ?? 'upcoming')));
            if (!in_array($st, ['upcoming', 'scheduled'], true)) {
                http_response_code(422);
                echo json_encode(["status" => "error", "message" => "Only upcoming matches can be edited here."]);
                break;
            }

            $title = trim((string)($data['title'] ?? $mRow['title'])) ?: (string)$mRow['title'];
            $venue = trim((string)($data['venue'] ?? $mRow['venue'])) ?: (string)$mRow['venue'];
            $groundId = array_key_exists('ground_id', $data) ? (!empty($data['ground_id']) ? (int)$data['ground_id'] : null) : (!empty($mRow['ground_id']) ? (int)$mRow['ground_id'] : null);
            $startTime = trim((string)($data['start_time'] ?? $mRow['start_time'])) ?: (string)$mRow['start_time'];
            $md = !empty($mRow['match_data']) ? (json_decode((string)$mRow['match_data'], true) ?: []) : [];
            $overs = max(1, min(100, (int)($data['overs'] ?? ($md['noOfOvers'] ?? 20))));
            $ballsPerOver = max(4, min(8, (int)($data['balls_per_over'] ?? ($md['ballsPerOver'] ?? 6))));

            $md['title'] = $title;
            $md['venue'] = $venue;
            $md['ground_id'] = $groundId;
            $md['startTime'] = $startTime;
            $md['noOfOvers'] = $overs;
            $md['ballsPerOver'] = $ballsPerOver;

            $upd = $pdo->prepare("UPDATE matches SET title = ?, venue = ?, ground_id = ?, start_time = ?, match_data = ? WHERE id = ?");
            $upd->execute([$title, $venue, $groundId, $startTime, json_encode($md), $matchId]);
            echo json_encode(["status" => "success", "message" => "Match updated cleanly."]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_series_match':
        try {
            $authUser = requireAuthenticatedUser($pdo, 'Please login to delete match.');
            $uid = (int)$authUser['id'];
            $role = strtolower(trim((string)($authUser['role'] ?? '')));
            $data = json_decode(file_get_contents('php://input'), true) ?: [];
            $matchId = (int)($data['match_id'] ?? ($data['id'] ?? 0));
            $seriesId = (int)($data['series_id'] ?? 0);
            if ($matchId <= 0) {
                http_response_code(422);
                echo json_encode(["status" => "error", "message" => "Match ID is required."]);
                break;
            }
            $stmt = $pdo->prepare("SELECT m.id, m.series_id, m.status, m.created_by, s.created_by AS series_owner FROM matches m LEFT JOIN series s ON s.id = m.series_id WHERE m.id = ?");
            $stmt->execute([$matchId]);
            $mRow = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$mRow || ($seriesId > 0 && (int)$mRow['series_id'] !== $seriesId)) {
                http_response_code(404);
                echo json_encode(["status" => "error", "message" => "Series match not found."]);
                break;
            }
            $isAdmin = in_array($role, ['admin', 'super_admin'], true);
            $canDelete = $isAdmin || (int)$mRow['created_by'] === $uid || (int)($mRow['series_owner'] ?? 0) === $uid;
            if (!$canDelete) {
                http_response_code(403);
                echo json_encode(["status" => "error", "message" => "Only the organizer can delete this match."]);
                break;
            }
            $st = strtolower(trim((string)($mRow['status'] ?? 'upcoming')));
            if (in_array($st, ['running', 'completed', 'finished'], true)) {
                http_response_code(422);
                echo json_encode(["status" => "error", "message" => "Historical Protection: Live or completed matches cannot be deleted."]);
                break;
            }
            $sid = (int)$mRow['series_id'];
            $pdo->prepare("DELETE FROM matches WHERE id = ?")->execute([$matchId]);
            if ($sid > 0) {
                $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE series_id = ?");
                $cntStmt->execute([$sid]);
                $rem = max(1, (int)$cntStmt->fetchColumn());
                $pdo->prepare("UPDATE series SET total_matches = ? WHERE id = ?")->execute([$rem, $sid]);
            }
            echo json_encode(["status" => "success", "message" => "Match removed from series."]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    // ========================================================
    // CENTRALIZED CRICKET GROUND DATABASE & SMART SEARCH API
    // ========================================================

    case 'search_grounds':
        try {
            $q = trim($_GET['q'] ?? '');
            $city = trim($_GET['city'] ?? '');
            $limit = min(30, max(5, intval($_GET['limit'] ?? 15)));

            if ($q === '') {
                // Return top popular approved grounds
                $sql = "SELECT g.id, g.name, g.normalized_name, g.area, g.city, g.address, g.latitude, g.longitude, g.photo, g.pitch_type, g.status,
                    (SELECT COUNT(*) FROM matches m WHERE m.ground_id = g.id OR LOWER(TRIM(m.venue)) = LOWER(TRIM(g.name))) AS match_count
                    FROM grounds g
                    WHERE g.status = 'approved'
                    ORDER BY match_count DESC, g.name ASC LIMIT :limit";
                $stmt = $pdo->prepare($sql);
                $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
                $stmt->execute();
                $grounds = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $qLower = mb_strtolower($q, 'UTF-8');
                $normQ = preg_replace('/[^a-z0-9]/', '', $qLower);

                // Smart Ranking:
                // 1. Exact ground name match
                // 2. Ground name starts with search query
                // 3. Ground name contains search query
                // 4. Normalized name contains search query
                // 5. Area / locality contains search query
                // 6. City contains search query
                $sql = "SELECT g.id, g.name, g.normalized_name, g.area, g.city, g.address, g.latitude, g.longitude, g.photo, g.pitch_type, g.status,
                    (SELECT COUNT(*) FROM matches m WHERE m.ground_id = g.id OR LOWER(TRIM(m.venue)) = LOWER(TRIM(g.name))) AS match_count,
                    CASE 
                        WHEN LOWER(g.name) = :exact THEN 1
                        WHEN LOWER(g.name) LIKE :starts THEN 2
                        WHEN LOWER(g.name) LIKE :contains THEN 3
                        WHEN g.normalized_name LIKE :norm_contains THEN 4
                        WHEN LOWER(COALESCE(g.area, '')) LIKE :contains THEN 5
                        WHEN LOWER(COALESCE(g.city, '')) LIKE :contains THEN 6
                        ELSE 7
                    END AS rank_score
                    FROM grounds g
                    WHERE g.status = 'approved' AND (
                        LOWER(g.name) LIKE :contains OR
                        g.normalized_name LIKE :norm_contains OR
                        LOWER(COALESCE(g.area, '')) LIKE :contains OR
                        LOWER(COALESCE(g.city, '')) LIKE :contains
                    )
                    ORDER BY rank_score ASC, match_count DESC, g.name ASC
                    LIMIT :limit";

                $stmt = $pdo->prepare($sql);
                $stmt->bindValue(':exact', $qLower, PDO::PARAM_STR);
                $stmt->bindValue(':starts', $qLower . '%', PDO::PARAM_STR);
                $stmt->bindValue(':contains', '%' . $qLower . '%', PDO::PARAM_STR);
                $stmt->bindValue(':norm_contains', '%' . ($normQ ?: $qLower) . '%', PDO::PARAM_STR);
                $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
                $stmt->execute();
                $grounds = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }

            // Ensure numeric match_count
            foreach ($grounds as &$gr) {
                $gr['match_count'] = intval($gr['match_count'] ?? 0);
            }

            echo json_encode(["status" => "success", "data" => $grounds, "query" => $q]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_ground':
        try {
            $id = intval($_GET['id'] ?? 0);
            $stmt = $pdo->prepare("SELECT g.*, 
                (SELECT COUNT(*) FROM matches m WHERE m.ground_id = g.id OR LOWER(TRIM(m.venue)) = LOWER(TRIM(g.name))) AS match_count
                FROM grounds g WHERE g.id = ?");
            $stmt->execute([$id]);
            $ground = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$ground) {
                echo json_encode(["status" => "error", "message" => "Ground not found"]);
                break;
            }
            $ground['match_count'] = intval($ground['match_count'] ?? 0);
            echo json_encode(["status" => "success", "data" => $ground]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_ground_matches':
        try {
            $id = intval($_GET['id'] ?? 0);
            $stmtG = $pdo->prepare("SELECT name FROM grounds WHERE id = ?");
            $stmtG->execute([$id]);
            $gName = $stmtG->fetchColumn() ?: '';

            $stmt = $pdo->prepare("SELECT m.id, m.title, m.team1, m.team2, m.venue, m.status, m.winner, m.start_time, m.created_at,
                    m.tournament_id, m.series_id, sr.name AS series_name, m.stage, m.round_name, m.match_order, t.name AS tournament_name, m.match_data
                FROM matches m
                LEFT JOIN tournaments t ON t.id = m.tournament_id
                LEFT JOIN series sr ON sr.id = m.series_id
                WHERE m.ground_id = ? OR (LOWER(TRIM(m.venue)) = LOWER(TRIM(?)) AND ? != '')
                ORDER BY m.start_time DESC, m.id DESC LIMIT 25");
            $stmt->execute([$id, $gName, $gName]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $matches = [];
            foreach ($rows as $match) {
                $data = json_decode($match['match_data'] ?? '', true) ?: [];
                $match['match_code'] = formatMatchCode($match['id']);
                $match['match_type'] = (string)($data['matchType'] ?? $data['match_type'] ?? '');
                $match['scores'] = [];
                $ballsPerOver = max(1, (int)($data['ballsPerOver'] ?? 6));
                foreach ([0, 1] as $side) {
                    $score = $data['teamScoreboard'][$side] ?? [];
                    $balls = max(0, (int)($score['ballsPlayed'] ?? 0));
                    $match['scores'][] = [
                        'score' => isset($score['totalRunScored']) ? (int)$score['totalRunScored'] . '/' . (int)($score['wicketFall'] ?? $score['totalWicket'] ?? 0) : '—',
                        'overs' => isset($score['ballsPlayed']) ? intdiv($balls, $ballsPerOver) . '.' . ($balls % $ballsPerOver) : null,
                    ];
                }
                $verdict = trim((string)($data['verdict'] ?? ''));
                if ($match['status'] !== 'running' && function_exists('cricBuildMatchVerdictWithMargin')) {
                    $computedVerdict = cricBuildMatchVerdictWithMargin($match['winner'] ?? '', $verdict, $data, $match['team1'] ?? '', $match['team2'] ?? '');
                    if ($computedVerdict !== '') $verdict = $computedVerdict;
                }
                if ($verdict === '' && !empty($match['winner'])) {
                    $verdict = $match['winner'] === 'abandoned'
                        ? 'Match abandoned'
                        : (strtolower($match['winner']) === 'tied' ? 'Match tied' : ($match['winner'] . ' won'));
                }
                $match['result'] = $match['status'] === 'running' ? '' : $verdict;
                unset($match['match_data']);
                $matches[] = $match;
            }

            echo json_encode(["status" => "success", "data" => $matches]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'create_ground':
        try {
            $raw = file_get_contents('php://input');
            $input = json_decode($raw, true);
            if (!is_array($input) || empty($input)) {
                $input = $_POST;
            }
            $name = trim($input['name'] ?? '');
            $area = trim($input['area'] ?? '');
            $city = trim($input['city'] ?? 'Nagpur');
            $address = trim($input['address'] ?? '');
            $pitchType = trim($input['pitch_type'] ?? 'Turf');
            $facilities = trim($input['facilities'] ?? '');
            $contact = trim($input['contact_details'] ?? '');
            $lat = !empty($input['latitude']) ? floatval($input['latitude']) : null;
            $lng = !empty($input['longitude']) ? floatval($input['longitude']) : null;
            $userId = isset($_SESSION['user_id']) ? intval($_SESSION['user_id']) : null;

            if (empty($name)) {
                echo json_encode(["status" => "error", "message" => "Ground name is required."]);
                break;
            }
            if (empty($city)) {
                $city = 'Nagpur';
            }
            if (empty($area)) {
                $area = $city;
            }

            // Normalize Name: lowercase alphanumeric only
            $normalized = preg_replace('/[^a-z0-9]/', '', strtolower($name));

            // Server-side Duplicate Detection
            $stmtCheck = $pdo->prepare("SELECT g.id, g.name, g.area, g.city, g.address, g.pitch_type, g.status,
                (SELECT COUNT(*) FROM matches m WHERE m.ground_id = g.id OR LOWER(TRIM(m.venue)) = LOWER(TRIM(g.name))) AS match_count
                FROM grounds g 
                WHERE g.normalized_name = ? AND (LOWER(g.city) = LOWER(?) OR LOWER(COALESCE(g.area, '')) = LOWER(?))
                LIMIT 1");
            $stmtCheck->execute([$normalized, $city, $area]);
            $existing = $stmtCheck->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                $existing['match_count'] = intval($existing['match_count'] ?? 0);
                echo json_encode([
                    "status" => "exists",
                    "message" => "This ground already exists in the centralized database.",
                    "data" => $existing,
                    "ground_id" => intval($existing['id'])
                ]);
                break;
            }

            // Insert new centralized ground record
            $stmtIns = $pdo->prepare("INSERT INTO grounds 
                (name, normalized_name, area, city, address, pitch_type, facilities, contact_details, latitude, longitude, created_by, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'approved')");
            $stmtIns->execute([$name, $normalized, $area, $city, $address, $pitchType, $facilities, $contact, $lat, $lng, $userId]);
            $newId = intval($pdo->lastInsertId());

            // Sync with legacy venues table if present
            try {
                $pdo->prepare("INSERT IGNORE INTO venues (name, location, status) VALUES (?, ?, 'active')")
                    ->execute([$name, ($area ? "$area, $city" : $city)]);
            } catch (Exception $e) {}

            // Notify Admin / Super Admin about newly added ground
            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS admin_notifications (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    kind VARCHAR(40) NOT NULL DEFAULT 'ground_added',
                    ref_id INT DEFAULT NULL,
                    title VARCHAR(160) NOT NULL,
                    message VARCHAR(400) NOT NULL,
                    is_read TINYINT(1) NOT NULL DEFAULT 0,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    KEY admin_notif_unread (is_read, id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                $adderName = '';
                if ($userId) {
                    $stU = $pdo->prepare("SELECT name FROM users WHERE id = ? LIMIT 1");
                    $stU->execute([$userId]);
                    $adderName = (string)($stU->fetchColumn() ?: '');
                }
                $msg = "{$name} ({$city}) [#{$newId}] was added" . ($adderName !== '' ? " by {$adderName}" : '') . ".";
                $pdo->prepare("INSERT INTO admin_notifications (kind, ref_id, title, message, is_read) VALUES ('ground_added', ?, 'New ground added', ?, 0)")
                    ->execute([$newId, $msg]);
                logAdminAction($pdo, $msg, $userId);
                $admins = $pdo->query("SELECT id FROM users WHERE role IN ('admin','super_admin') AND status='active'")->fetchAll(PDO::FETCH_COLUMN);
                if ($admins) addInboxNotifications($pdo, array_map('intval', $admins), "ground_added:$newId", $msg);
            } catch (Throwable $ignore) {}

            $stmtFetch = $pdo->prepare("SELECT g.*, 0 AS match_count, 1 AS is_new_ground FROM grounds g WHERE g.id = ?");
            $stmtFetch->execute([$newId]);
            $newGround = $stmtFetch->fetch(PDO::FETCH_ASSOC);

            echo json_encode([
                "status" => "success",
                "message" => "Ground added successfully to centralized database.",
                "ground_id" => $newId,
                "data" => $newGround
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_official_profile':
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS official_reviews (
                id INT AUTO_INCREMENT PRIMARY KEY,
                official_user_id INT NOT NULL,
                reviewer_user_id INT NOT NULL,
                reviewer_name VARCHAR(120) NOT NULL,
                rating TINYINT NOT NULL,
                comment TEXT,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_official_reviewer (official_user_id, reviewer_user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            $uid = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
            $qName = trim((string)($_GET['name'] ?? ''));
            $userRow = null;
            if ($uid > 0) {
                $st = $pdo->prepare("SELECT id, name, profile_image, city, state, role, created_at FROM users WHERE id = ? LIMIT 1");
                $st->execute([$uid]);
                $userRow = $st->fetch(PDO::FETCH_ASSOC);
            }
            if (!$userRow && $qName !== '') {
                $st = $pdo->prepare("SELECT id, name, profile_image, city, state, role, created_at FROM users WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1");
                $st->execute([$qName]);
                $userRow = $st->fetch(PDO::FETCH_ASSOC);
            }
            if (!$userRow) {
                echo json_encode([
                    "status" => "success",
                    "official" => [
                        "id" => 0,
                        "name" => $qName ?: "Match Official",
                        "profile_image" => "",
                        "city" => "",
                        "state" => "",
                        "matches_scored" => 0,
                        "matches_organized" => 0,
                        "live_count" => 0,
                        "completed_count" => 0,
                        "tournaments_hosted" => 0,
                        "last_scoring_date" => null,
                        "avg_rating" => 0,
                        "review_count" => 0
                    ],
                    "matches" => [],
                    "tournaments" => [],
                    "reviews" => []
                ]);
                exit();
            }

            $oid = (int)$userRow['id'];
            $likeAssist = '%"' . $oid . '"%';
            $likeCsv1 = '%,' . $oid . ',%';
            $likeCsv2 = $oid . ',%';
            $likeCsv3 = '%,' . $oid;

            $stM = $pdo->prepare("SELECT m.id, m.title, m.team1, m.team2, m.venue, m.start_time, m.status, m.winner, m.updated_at, m.created_at, m.tournament_id, m.series_id, sr.name AS series_name, m.match_order, m.created_by, m.primary_scorer_id, m.assistant_scorer_ids, m.match_data, t.name AS tournament_name, t.created_by AS tournament_created_by
                FROM matches m
                LEFT JOIN tournaments t ON m.tournament_id = t.id
                LEFT JOIN series sr ON sr.id = m.series_id
                WHERE m.primary_scorer_id = ? OR m.created_by = ? OR t.created_by = ? OR m.assistant_scorer_ids = ? OR m.assistant_scorer_ids LIKE ? OR m.assistant_scorer_ids LIKE ? OR m.assistant_scorer_ids LIKE ? OR m.assistant_scorer_ids LIKE ?
                ORDER BY m.updated_at DESC, m.id DESC LIMIT 60");
            $stM->execute([$oid, $oid, $oid, (string)$oid, $likeAssist, $likeCsv1, $likeCsv2, $likeCsv3]);
            $matches = $stM->fetchAll(PDO::FETCH_ASSOC);

            $scoredCount = 0;
            $organizedCount = 0;
            $liveCount = 0;
            $doneCount = 0;
            $lastScoringDate = null;
            foreach ($matches as &$m) {
                $isScorer = ((int)$m['primary_scorer_id'] === $oid) || strpos((string)$m['assistant_scorer_ids'], (string)$oid) !== false;
                $isOrg = ((int)$m['created_by'] === $oid) || ((int)$m['tournament_created_by'] === $oid);
                if ($isScorer || $isOrg) $scoredCount++;
                if ($isOrg) $organizedCount++;
                $stLow = strtolower((string)$m['status']);
                if ($stLow === 'running' || $stLow === 'live') $liveCount++;
                else if ($stLow === 'completed' || $stLow === 'finalized') $doneCount++;
                if (!$lastScoringDate && !empty($m['updated_at'])) $lastScoringDate = $m['updated_at'];
                $md = json_decode((string)$m['match_data'], true);
                $m['teamScoreboard'] = is_array($md) && isset($md['teamScoreboard']) ? $md['teamScoreboard'] : [];
                $m['verdict'] = is_array($md) && isset($md['verdict']) ? $md['verdict'] : '';
                unset($m['match_data']);
            }

            $stT = $pdo->prepare("SELECT id, name, status, venue, start_date, end_date, format, overs FROM tournaments WHERE created_by = ? AND is_archived = 0 ORDER BY id DESC LIMIT 30");
            $stT->execute([$oid]);
            $tournaments = $stT->fetchAll(PDO::FETCH_ASSOC);

            $stR = $pdo->prepare("SELECT id, reviewer_user_id, reviewer_name, rating, comment, created_at FROM official_reviews WHERE official_user_id = ? ORDER BY id DESC LIMIT 30");
            $stR->execute([$oid]);
            $reviews = $stR->fetchAll(PDO::FETCH_ASSOC);
            $revCount = count($reviews);
            $avgRating = 0;
            if ($revCount > 0) {
                $sumR = array_sum(array_map(function($r) { return (int)$r['rating']; }, $reviews));
                $avgRating = round($sumR / $revCount, 1);
            }

            echo json_encode([
                "status" => "success",
                "official" => [
                    "id" => $oid,
                    "name" => $userRow['name'],
                    "profile_image" => $userRow['profile_image'] ?: '',
                    "city" => $userRow['city'] ?: '',
                    "state" => $userRow['state'] ?: '',
                    "created_at" => $userRow['created_at'] ?: '',
                    "matches_scored" => $scoredCount,
                    "matches_organized" => $organizedCount,
                    "live_count" => $liveCount,
                    "completed_count" => $doneCount,
                    "tournaments_hosted" => count($tournaments),
                    "last_scoring_date" => $lastScoringDate,
                    "avg_rating" => $avgRating,
                    "review_count" => $revCount
                ],
                "matches" => $matches,
                "tournaments" => $tournaments,
                "reviews" => $reviews
            ]);
        } catch (Exception $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'submit_official_review':
        try {
            $authUser = requireAuthenticatedUser($pdo, 'Forbidden: Please login to submit a review.');
            $reviewerId = (int)$authUser['id'];
            $reviewerName = (string)($authUser['name'] ?? 'User');
            $data = json_decode(file_get_contents("php://input"), true);
            $officialId = isset($data['official_user_id']) ? (int)$data['official_user_id'] : 0;
            $rating = isset($data['rating']) ? (int)$data['rating'] : 0;
            $comment = trim((string)($data['comment'] ?? ''));

            if ($officialId <= 0 || $rating < 1 || $rating > 5) {
                echo json_encode(["status" => "error", "message" => "Please select a valid rating (1-5 stars)."]);
                exit();
            }
            if ($officialId === $reviewerId) {
                echo json_encode(["status" => "error", "message" => "You cannot review your own profile."]);
                exit();
            }
            $pdo->exec("CREATE TABLE IF NOT EXISTS official_reviews (
                id INT AUTO_INCREMENT PRIMARY KEY,
                official_user_id INT NOT NULL,
                reviewer_user_id INT NOT NULL,
                reviewer_name VARCHAR(120) NOT NULL,
                rating TINYINT NOT NULL,
                comment TEXT,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_official_reviewer (official_user_id, reviewer_user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            $st = $pdo->prepare("INSERT INTO official_reviews (official_user_id, reviewer_user_id, reviewer_name, rating, comment)
                VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE rating = VALUES(rating), comment = VALUES(comment), reviewer_name = VALUES(reviewer_name), created_at = CURRENT_TIMESTAMP");
            $st->execute([$officialId, $reviewerId, $reviewerName, $rating, $comment]);
            cricNotifyAdmins($pdo, 'official_review', $officialId, 'New official review', "{$reviewerName} rated Official #{$officialId} {$rating}/5 stars.", false);

            echo json_encode(["status" => "success", "message" => "Review submitted successfully."]);
        } catch (Exception $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'ping_match_viewer':
        try {
            ensureViewTrackingSchema($pdo);
            $raw = json_decode(file_get_contents('php://input'), true);
            $src = is_array($raw) ? array_merge($_GET, $raw) : array_merge($_GET, $_POST);
            $matchId = (int)($src['match_id'] ?? 0);
            $viewerKey = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($src['viewer_key'] ?? ''));
            $viewerKey = substr($viewerKey, 0, 64);
            $isLeave = (string)($src['leave'] ?? '0') === '1';

            if ($matchId <= 0 || $viewerKey === '') {
                echo json_encode(["status" => "error", "message" => "Invalid match_id or viewer_key"]);
                break;
            }

            $now = time();
            $cutoff = $now - 35;
            // Remove stale viewers who closed tab or stopped pinging for >35s
            $pdo->prepare("DELETE FROM live_match_viewers WHERE last_seen < ?")->execute([$cutoff]);

            if ($isLeave) {
                // Immediate drop when viewer leaves or hides the match page
                $pdo->prepare("DELETE FROM live_match_viewers WHERE match_id = ? AND viewer_key = ?")->execute([$matchId, $viewerKey]);
            } else {
                $pdo->prepare("INSERT INTO live_match_viewers (match_id, viewer_key, last_seen)
                    VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen)")
                    ->execute([$matchId, $viewerKey, $now]);

                // Record unique total match view once per viewer per 6 hours
                $stPrev = $pdo->prepare("SELECT last_viewed FROM entity_view_events WHERE entity_type = 'match' AND entity_id = ? AND viewer_key = ?");
                $stPrev->execute([$matchId, $viewerKey]);
                $lastViewed = $stPrev->fetchColumn();
                if ($lastViewed === false || ($now - (int)$lastViewed) >= 21600) {
                    $pdo->prepare("INSERT INTO entity_view_events (entity_type, entity_id, viewer_key, last_viewed)
                        VALUES ('match', ?, ?, ?)
                        ON DUPLICATE KEY UPDATE last_viewed = VALUES(last_viewed)")
                        ->execute([$matchId, $viewerKey, $now]);
                    $pdo->prepare("UPDATE matches SET views = COALESCE(views, 0) + 1 WHERE id = ?")->execute([$matchId]);
                }
            }

            $stWatching = $pdo->prepare("SELECT COUNT(*) FROM live_match_viewers WHERE match_id = ? AND last_seen >= ?");
            $stWatching->execute([$matchId, $cutoff]);
            $watching = (int)$stWatching->fetchColumn();

            $stViews = $pdo->prepare("SELECT COALESCE(views, 0) FROM matches WHERE id = ?");
            $stViews->execute([$matchId]);
            $views = (int)$stViews->fetchColumn();

            echo json_encode(["status" => "success", "watching" => $watching, "views" => $views]);
        } catch (Exception $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'track_entity_view':
        try {
            ensureViewTrackingSchema($pdo);
            $raw = json_decode(file_get_contents('php://input'), true);
            $src = is_array($raw) ? array_merge($_GET, $raw) : array_merge($_GET, $_POST);
            $type = strtolower(trim((string)($src['entity_type'] ?? '')));
            $entityId = (int)($src['entity_id'] ?? 0);
            $viewerKey = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($src['viewer_key'] ?? ''));
            $viewerKey = substr($viewerKey, 0, 64);
            $readonly = (string)($src['readonly'] ?? '0') === '1';

            if (!in_array($type, ['match', 'profile', 'tournament'], true) || $entityId <= 0) {
                echo json_encode(["status" => "error", "message" => "Invalid entity"]);
                break;
            }

            $tableMap = [
                'match' => ['table' => 'matches', 'col' => 'views'],
                'profile' => ['table' => 'users', 'col' => 'profile_views'],
                'tournament' => ['table' => 'tournaments', 'col' => 'views'],
            ];
            $tbl = $tableMap[$type]['table'];
            $col = $tableMap[$type]['col'];

            if (!$readonly && $viewerKey !== '') {
                $now = time();
                $stPrev = $pdo->prepare("SELECT last_viewed FROM entity_view_events WHERE entity_type = ? AND entity_id = ? AND viewer_key = ?");
                $stPrev->execute([$type, $entityId, $viewerKey]);
                $lastViewed = $stPrev->fetchColumn();
                if ($lastViewed === false || ($now - (int)$lastViewed) >= 21600) {
                    $pdo->prepare("INSERT INTO entity_view_events (entity_type, entity_id, viewer_key, last_viewed)
                        VALUES (?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE last_viewed = VALUES(last_viewed)")
                        ->execute([$type, $entityId, $viewerKey, $now]);
                    $pdo->prepare("UPDATE `$tbl` SET `$col` = COALESCE(`$col`, 0) + 1 WHERE id = ?")->execute([$entityId]);
                }
            }

            $stCnt = $pdo->prepare("SELECT COALESCE(`$col`, 0) FROM `$tbl` WHERE id = ?");
            $stCnt->execute([$entityId]);
            $views = (int)$stCnt->fetchColumn();

            echo json_encode(["status" => "success", "views" => $views]);
        } catch (Exception $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'edit_scorecard':
        try {
            $authUser = requireAuthenticatedUser($pdo, 'Forbidden: Please sign in to edit scorecard.');
            $sessionUid = (int)$authUser['id'];
            $data = json_decode(file_get_contents('php://input'), true) ?: [];
            $matchId = (int)($data['match_id'] ?? 0);
            $newMatch = is_array($data['match_data'] ?? null) ? $data['match_data'] : null;

            if ($matchId <= 0 || !$newMatch) {
                http_response_code(400);
                echo json_encode(["status" => "error", "message" => "Invalid match edit request."]);
                break;
            }

            $stM = $pdo->prepare("SELECT id, title, team1, team2, venue, start_time, status, winner, is_finalized, created_by, primary_scorer_id, assistant_scorer_ids, tournament_id, match_data FROM matches WHERE id = ? LIMIT 1");
            $stM->execute([$matchId]);
            $existing = $stM->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                http_response_code(404);
                echo json_encode(["status" => "error", "message" => "Match not found."]);
                break;
            }

            $eCreatedBy = (int)$existing['created_by'];
            $ePrimaryId = (int)$existing['primary_scorer_id'];
            $rawAssist = (string)($existing['assistant_scorer_ids'] ?? '');
            $eAssistIds = array_map('intval', json_decode($rawAssist, true) ?: explode(',', $rawAssist));
            $uRole = strtolower(trim((string)($authUser['role'] ?? '')));
            $isAdmin = in_array($uRole, ['admin', 'super_admin'], true);

            $authorized = $isAdmin
                || ($sessionUid > 0 && ($sessionUid === $eCreatedBy || ($ePrimaryId > 0 && $sessionUid === $ePrimaryId) || in_array($sessionUid, $eAssistIds, true)));
            if (!$authorized && !empty($existing['tournament_id'])) {
                $authorized = canScoreTournamentFixture($pdo, $existing, $authUser);
            }
            if (!$authorized) {
                http_response_code(403);
                echo json_encode(["status" => "error", "message" => "Only the organizer, assigned scorer, or admin can edit this scorecard."]);
                break;
            }

            $oldMatch = json_decode((string)($existing['match_data'] ?? ''), true) ?: [];
            // Preserve immutable ownership fields
            $newMatch['dbMatchId'] = $matchId;
            $newMatch['created_by'] = $existing['created_by'];
            $newMatch['primary_scorer_id'] = $existing['primary_scorer_id'];
            $newMatch['assistant_scorer_ids'] = $existing['assistant_scorer_ids'];
            if (!empty($existing['tournament_id'])) $newMatch['tournament_id'] = (int)$existing['tournament_id'];

            $newTitle = trim((string)($newMatch['title'] ?? $existing['title']));
            $newVenue = trim((string)($newMatch['venue'] ?? $existing['venue']));
            $newStart = trim((string)($newMatch['startTime'] ?? $existing['start_time']));
            $newVerdict = trim((string)($newMatch['verdict'] ?? ''));
            $newStatus = $existing['status'];
            $newWinner = $existing['winner'];

            if ($existing['status'] === 'completed' || (int)($existing['is_finalized'] ?? 0) === 1 || (int)($newMatch['verdictFlag'] ?? 1) === 4) {
                if (stripos($newVerdict, 'tied') !== false) {
                    $newWinner = 'tied';
                } else {
                    $wp = stripos($newVerdict, ' won');
                    if ($wp !== false) $newWinner = formatTeamName(trim(substr($newVerdict, 0, $wp)));
                }
            }

            $pdo->beginTransaction();

            // If match was already finalized, apply exact player stat deltas (new - old) so career stats stay accurate with zero double-count
            if ((int)($existing['is_finalized'] ?? 0) === 1) {
                $collectStats = function ($mObj) use ($pdo) {
                    $map = [];
                    $tIds = is_array($mObj['teamIds'] ?? null) ? $mObj['teamIds'] : [0, 0];
                    foreach (($mObj['teamLineUp'] ?? []) as $tIdx => $team) {
                        if (!is_array($team)) continue;
                        $tId = (int)($tIds[$tIdx] ?? 0);
                        foreach ($team as $p) {
                            if (!is_array($p)) continue;
                            $pid = cricResolveLineupPlayerId($pdo, $p, $tId);
                            if ($pid <= 0) continue;
                            $map[$pid] = [
                                'bat_runs' => (int)($p['runScored'] ?? 0),
                                'bat_balls' => (int)($p['ballFaced'] ?? 0),
                                'bat_fours' => (int)($p['fourHitted'] ?? 0),
                                'bat_sixes' => (int)($p['sixHitted'] ?? 0),
                                'bowl_wickets' => (int)($p['wicketTaken'] ?? 0),
                                'bowl_balls' => (int)($p['ballBowled'] ?? 0),
                                'bowl_runs' => (int)($p['runGiven'] ?? 0),
                                'bowl_maidens' => (int)($p['maidenGiven'] ?? ($p['maidenOver'] ?? 0)),
                            ];
                        }
                    }
                    return $map;
                };
                $oldMap = $collectStats($oldMatch);
                $newMap = $collectStats($newMatch);
                $allPids = array_unique(array_merge(array_keys($oldMap), array_keys($newMap)));
                $zero = ['bat_runs'=>0,'bat_balls'=>0,'bat_fours'=>0,'bat_sixes'=>0,'bowl_wickets'=>0,'bowl_balls'=>0,'bowl_runs'=>0,'bowl_maidens'=>0];
                $stU = $pdo->prepare("UPDATE users SET
                    bat_runs = GREATEST(0, bat_runs + ?),
                    bat_balls = GREATEST(0, bat_balls + ?),
                    bat_fours = GREATEST(0, bat_fours + ?),
                    bat_sixes = GREATEST(0, bat_sixes + ?),
                    bowl_wickets = GREATEST(0, bowl_wickets + ?),
                    bowl_balls = GREATEST(0, bowl_balls + ?),
                    bowl_runs = GREATEST(0, bowl_runs + ?),
                    bowl_maidens = GREATEST(0, bowl_maidens + ?)
                    WHERE id = ?");
                foreach ($allPids as $pid) {
                    $o = $oldMap[$pid] ?? $zero;
                    $n = $newMap[$pid] ?? $zero;
                    $d = [];
                    $hasDelta = false;
                    foreach ($zero as $k => $_) {
                        $dv = $n[$k] - $o[$k];
                        if ($dv !== 0) $hasDelta = true;
                        $d[] = $dv;
                    }
                    if ($hasDelta) {
                        $d[] = $pid;
                        $stU->execute($d);
                    }
                    cricRecalcPlayerDerivedStats($pdo, $pid);
                }
                cricAdjustTeamStatsForMatch($pdo, $existing, -1);
                cricAdjustTeamStatsForMatch($pdo, [
                    'match_data' => $newMatch,
                    'status' => $newStatus,
                    'winner' => $newWinner,
                    'team1' => $existing['team1'] ?? '',
                    'team2' => $existing['team2'] ?? ''
                ], 1);
            }

            $up = $pdo->prepare("UPDATE matches SET title = ?, venue = ?, start_time = ?, status = ?, winner = ?, match_data = ? WHERE id = ?");
            $up->execute([$newTitle, $newVenue, $newStart, $newStatus, $newWinner, json_encode($newMatch), $matchId]);
            $pdo->commit();
            if (function_exists('cricInvalidateTopPerformersCache')) cricInvalidateTopPerformersCache();

            echo json_encode([
                "status" => "success",
                "message" => "Scorecard updated successfully.",
                "match_id" => $matchId
            ]);
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_match_scorers':
        try {
            $authUser = requireAuthenticatedUser($pdo);
            $sessionUid = (int)$authUser['id'];
            $matchId = isset($_GET['match_id']) ? (int)$_GET['match_id'] : 0;
            $q = trim((string)($_GET['q'] ?? ''));

            if ($matchId <= 0) {
                http_response_code(400);
                echo json_encode(["status" => "error", "message" => "Invalid match ID."]);
                break;
            }

            $stM = $pdo->prepare("SELECT m.id, m.team1, m.team2, m.tournament_id, m.created_by, m.primary_scorer_id, m.assistant_scorer_ids, m.match_data, t.created_by AS tournament_created_by
                FROM matches m
                LEFT JOIN tournaments t ON m.tournament_id = t.id
                WHERE m.id = ? LIMIT 1");
            $stM->execute([$matchId]);
            $mRow = $stM->fetch(PDO::FETCH_ASSOC);
            if (!$mRow) {
                http_response_code(404);
                echo json_encode(["status" => "error", "message" => "Match not found."]);
                break;
            }

            $primaryId = (int)($mRow['primary_scorer_id'] ?: $mRow['created_by']);
            $creatorId = (int)($mRow['created_by'] ?? 0);
            $uRole = strtolower(trim((string)($authUser['role'] ?? '')));
            $isAdmin = in_array($uRole, ['admin', 'super_admin'], true);
            $isTournOrg = !empty($mRow['tournament_id']) && !empty($mRow['tournament_created_by']) && $sessionUid === (int)$mRow['tournament_created_by'];
            // Equal master control: organizer/creator, active assigned scorer, tournament organizer, or admin
            $canManage = $isAdmin || $isTournOrg || $sessionUid === $primaryId || ($creatorId > 0 && $sessionUid === $creatorId);

            $primaryScorer = null;
            if ($primaryId > 0) {
                $stP = $pdo->prepare("SELECT id, name, mobile, profile_image FROM users WHERE id = ? LIMIT 1");
                $stP->execute([$primaryId]);
                $primaryScorer = $stP->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            // Build registered players list from BOTH teams (including Opponent / Other team)
            $matchData = json_decode((string)($mRow['match_data'] ?? ''), true) ?: [];
            $teamNames = [
                0 => trim((string)($mRow['team1'] ?? ($matchData['teams'][0] ?? 'Team A'))),
                1 => trim((string)($mRow['team2'] ?? ($matchData['teams'][1] ?? 'Team B'))),
            ];
            $teamPlayers = [];
            $seenPlayerIds = [];
            $addTeamUser = function ($u, $teamLabel, $teamIdx) use (&$teamPlayers, &$seenPlayerIds) {
                $uid = (int)($u['id'] ?? 0);
                $mob = (string)($u['mobile'] ?? '');
                if ($uid <= 0 || isset($seenPlayerIds[$uid]) || stripos($mob, 'MOCK') === 0) return;
                $seenPlayerIds[$uid] = true;
                $teamPlayers[] = [
                    'id' => $uid,
                    'name' => (string)($u['name'] ?? 'Player'),
                    'mobile' => $mob,
                    'profile_image' => (string)($u['profile_image'] ?? ''),
                    'city' => (string)($u['city'] ?? ''),
                    'team_name' => $teamLabel,
                    'team_idx' => $teamIdx
                ];
            };

            $teamIds = is_array($matchData['teamIds'] ?? null) ? array_values($matchData['teamIds']) : [];
            for ($ti = 0; $ti <= 1; $ti++) {
                $tid = (int)($teamIds[$ti] ?? 0);
                if ($tid > 0) {
                    $stTP = $pdo->prepare("SELECT u.id, u.name, u.mobile, u.profile_image, u.city
                        FROM team_players tp
                        JOIN users u ON u.id = tp.player_id
                        WHERE tp.team_id = ? AND tp.status = 'approved' AND u.status = 'active'
                        ORDER BY u.name ASC");
                    $stTP->execute([$tid]);
                    foreach ($stTP->fetchAll(PDO::FETCH_ASSOC) as $u) {
                        $addTeamUser($u, $teamNames[$ti], $ti);
                    }
                }
                // Also include registered players explicitly inside match lineup
                $lineupIds = [];
                foreach (($matchData['teamLineUp'][$ti] ?? []) as $lp) {
                    $lid = (int)($lp['player_id'] ?? $lp['id'] ?? 0);
                    if ($lid > 0 && !isset($seenPlayerIds[$lid])) $lineupIds[] = $lid;
                }
                if (!empty($lineupIds)) {
                    $lineupIds = array_values(array_unique($lineupIds));
                    $inSql = implode(',', array_fill(0, count($lineupIds), '?'));
                    $stLU = $pdo->prepare("SELECT id, name, mobile, profile_image, city FROM users WHERE id IN ($inSql) AND status = 'active' ORDER BY name ASC");
                    $stLU->execute($lineupIds);
                    foreach ($stLU->fetchAll(PDO::FETCH_ASSOC) as $u) {
                        $addTeamUser($u, $teamNames[$ti], $ti);
                    }
                }
            }

            $searchResults = [];
            if ($q !== '' && mb_strlen($q) >= 2) {
                $like = '%' . $q . '%';
                $stS = $pdo->prepare("SELECT id, name, mobile, profile_image, city
                    FROM users
                    WHERE status = 'active'
                      AND COALESCE(mobile, '') NOT LIKE 'MOCK%'
                      AND (name LIKE ? OR mobile LIKE ?)
                    ORDER BY name ASC
                    LIMIT 15");
                $stS->execute([$like, $like]);
                $searchResults = $stS->fetchAll(PDO::FETCH_ASSOC);
            }

            echo json_encode([
                "status" => "success",
                "can_manage" => $canManage,
                "is_tournament" => !empty($mRow['tournament_id']),
                "teams" => $teamNames,
                "primary_scorer" => $primaryScorer,
                "team_players" => $teamPlayers,
                "results" => $searchResults,
                "my_code" => "SCORER:" . $sessionUid
            ]);
        } catch (Exception $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_match_scorers':
        try {
            $authUser = requireAuthenticatedUser($pdo);
            $sessionUid = (int)$authUser['id'];
            $data = json_decode(file_get_contents('php://input'), true) ?: [];
            $matchId = (int)($data['match_id'] ?? 0);
            $mode = trim((string)($data['mode'] ?? 'handover'));
            $targetUserId = (int)($data['target_user_id'] ?? 0);
            $targetIdent = trim((string)($data['target_identifier'] ?? ''));

            if ($matchId <= 0 || !in_array($mode, ['handover'], true)) {
                http_response_code(400);
                echo json_encode(["status" => "error", "message" => "Invalid scorer handover request."]);
                break;
            }

            $stM = $pdo->prepare("SELECT m.id, m.team1, m.team2, m.tournament_id, m.created_by, m.primary_scorer_id, m.assistant_scorer_ids, m.match_data, t.created_by AS tournament_created_by
                FROM matches m
                LEFT JOIN tournaments t ON m.tournament_id = t.id
                WHERE m.id = ? LIMIT 1");
            $stM->execute([$matchId]);
            $mRow = $stM->fetch(PDO::FETCH_ASSOC);
            if (!$mRow) {
                http_response_code(404);
                echo json_encode(["status" => "error", "message" => "Match not found."]);
                break;
            }

            $currentPrimaryId = (int)($mRow['primary_scorer_id'] ?: $mRow['created_by']);
            $creatorId = (int)($mRow['created_by'] ?? 0);
            $uRole = strtolower(trim((string)($authUser['role'] ?? '')));
            $isAdmin = in_array($uRole, ['admin', 'super_admin'], true);
            $isTournOrg = !empty($mRow['tournament_id']) && !empty($mRow['tournament_created_by']) && $sessionUid === (int)$mRow['tournament_created_by'];
            // Equal master control: organizer/creator, active assigned scorer, tournament organizer, or admin
            $canManage = $isAdmin || $isTournOrg || $sessionUid === $currentPrimaryId || ($creatorId > 0 && $sessionUid === $creatorId);

            if (!$canManage) {
                http_response_code(403);
                echo json_encode(["status" => "error", "message" => "Only the current active scorer (or Tournament Organizer/Admin) can change the scorer."]);
                break;
            }

            $targetUser = null;
            if ($targetUserId > 0) {
                $stU = $pdo->prepare("SELECT id, name, mobile, profile_image FROM users WHERE id = ? AND status = 'active' AND COALESCE(mobile, '') NOT LIKE 'MOCK%' LIMIT 1");
                $stU->execute([$targetUserId]);
                $targetUser = $stU->fetch(PDO::FETCH_ASSOC) ?: null;
            } elseif ($targetIdent !== '') {
                $clean = preg_replace('/^SCORER:/i', '', $targetIdent);
                $clean = trim($clean);
                if (preg_match('/^CD-P0*(\d+)$/i', $clean, $mm)) {
                    $stU = $pdo->prepare("SELECT id, name, mobile, profile_image FROM users WHERE id = ? AND status = 'active' AND COALESCE(mobile, '') NOT LIKE 'MOCK%' LIMIT 1");
                    $stU->execute([(int)$mm[1]]);
                } elseif (ctype_digit($clean) && strlen($clean) <= 6) {
                    $stU = $pdo->prepare("SELECT id, name, mobile, profile_image FROM users WHERE id = ? AND status = 'active' AND COALESCE(mobile, '') NOT LIKE 'MOCK%' LIMIT 1");
                    $stU->execute([(int)$clean]);
                } else {
                    $digits = preg_replace('/\D+/', '', $clean);
                    $last10 = strlen($digits) > 10 ? substr($digits, -10) : $digits;
                    $stU = $pdo->prepare("SELECT id, name, mobile, profile_image FROM users WHERE status = 'active' AND COALESCE(mobile, '') NOT LIKE 'MOCK%' AND (mobile = ? OR mobile = ?) LIMIT 1");
                    $stU->execute([$clean, $last10]);
                }
                $targetUser = $stU->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            if (!$targetUser) {
                http_response_code(404);
                echo json_encode(["status" => "error", "message" => "No active registered account found for that mobile/ID/QR."]);
                break;
            }

            $newPrimaryId = (int)$targetUser['id'];
            // Strict single active scorer: clear assistant_scorer_ids on handover so only 1 user scores live
            $assistCsv = '';

            $matchData = json_decode((string)($mRow['match_data'] ?? ''), true);
            if (is_array($matchData)) {
                $matchData['primary_scorer_id'] = $newPrimaryId;
                $matchData['assistant_scorer_ids'] = $assistCsv;
                $matchData['scorer_name'] = (string)$targetUser['name'];
                $newMatchDataJson = json_encode($matchData);
                $stUp = $pdo->prepare("UPDATE matches SET primary_scorer_id = ?, assistant_scorer_ids = ?, match_data = ? WHERE id = ?");
                $stUp->execute([$newPrimaryId, $assistCsv, $newMatchDataJson, $matchId]);
            } else {
                $stUp = $pdo->prepare("UPDATE matches SET primary_scorer_id = ?, assistant_scorer_ids = ? WHERE id = ?");
                $stUp->execute([$newPrimaryId, $assistCsv, $matchId]);
            }

            // Real-time inbox notifications for scorer handover (works with notification bell & clicking opens the match)
            try {
                $matchLabel = trim(($mRow['team1'] ?? 'Team A') . ' vs ' . ($mRow['team2'] ?? 'Team B'));
                $actorName = trim((string)($authUser['name'] ?? 'Scorer'));
                $tsKey = time();
                if ($newPrimaryId > 0) {
                    $newMsg = "You are now the active scorer for {$matchLabel} (transferred by {$actorName}). Open match to resume live scoring.";
                    addInboxNotifications($pdo, [$newPrimaryId], "scorer_handover_in:{$matchId}:{$tsKey}", $newMsg, $matchId);
                }
                if ($currentPrimaryId > 0 && $currentPrimaryId !== $newPrimaryId && $currentPrimaryId !== $sessionUid) {
                    $oldMsg = "Live scoring for {$matchLabel} was transferred to {$targetUser['name']} by {$actorName}.";
                    addInboxNotifications($pdo, [$currentPrimaryId], "scorer_handover_out:{$matchId}:{$tsKey}", $oldMsg, $matchId);
                }
            } catch (Exception $ne) {
                error_log('Scorer handover notification failed: ' . $ne->getMessage());
            }

            echo json_encode([
                "status" => "success",
                "message" => "Scoring rights transferred to " . $targetUser['name'] . ".",
                "primary_scorer" => $targetUser,
                "primary_scorer_id" => $newPrimaryId,
                "assistant_scorer_ids" => $assistCsv,
                "scorer_name" => (string)$targetUser['name'],
                "self_revoked" => ($sessionUid !== $newPrimaryId && !$isAdmin && !$isTournOrg)
            ]);
        } catch (Exception $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'help_contact_config':
        try {
            $stmt = $pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('support_email', 'support_whatsapp')");
            $config = ['support_email' => '', 'support_whatsapp' => ''];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $config[$row['setting_key']] = $row['setting_value'];
            echo json_encode(['status' => 'success', 'data' => $config]);
        } catch (PDOException $e) {
            echo json_encode(['status' => 'error', 'message' => 'Support contact is unavailable.']);
        }
        break;

    case 'scanner_capabilities':
        try {
            requireAuthenticatedUser($pdo, 'Login required.');
            $cfg = function_exists('cricGetSystemSettingsMap') ? cricGetSystemSettingsMap($pdo, []) : [];
            $savedKey = trim((string)($cfg['gemini_api_key'] ?? (getenv('CRIC_GEMINI_API_KEY') ?: '')));
            $geminiEnabled = (($cfg['gemini_ocr_enabled'] ?? 'false') === 'true') && $savedKey !== '';
            $browserFallback = ($cfg['gemini_ocr_fallback_browser'] ?? 'true') !== 'false';
            echo json_encode([
                'status' => 'success',
                'gemini_enabled' => $geminiEnabled,
                'browser_fallback_enabled' => $browserFallback
            ]);
        } catch (Throwable $e) {
            echo json_encode(['status' => 'error', 'message' => 'Scanner settings unavailable.']);
        }
        break;

    case 'scan_squad_sheet':
        try {
            requireAuthenticatedUser($pdo, 'Please sign in to scan squad sheets.');
            $data = json_decode(file_get_contents("php://input"), true) ?: [];
            $imageDataUrl = trim((string)($data['image'] ?? ''));
            if (!preg_match('~^data:(image/(?:jpeg|png|webp));base64,([A-Za-z0-9+/=]+)$~i', $imageDataUrl, $imgMatch)) {
                echo json_encode(['status' => 'error', 'message' => 'Upload a valid JPG, PNG, or WebP sheet photo.']);
                break;
            }
            $mime = strtolower($imgMatch[1]);
            $b64 = $imgMatch[2];
            $rawBytes = base64_decode($b64, true);
            if ($rawBytes === false || strlen($rawBytes) > 4194304) {
                echo json_encode(['status' => 'error', 'message' => 'Sheet image must be 4MB or smaller.']);
                break;
            }
            $cfg = function_exists('cricGetSystemSettingsMap') ? cricGetSystemSettingsMap($pdo, []) : [];
            $browserFallback = ($cfg['gemini_ocr_fallback_browser'] ?? 'true') !== 'false';
            $apiKey = trim((string)($cfg['gemini_api_key'] ?? (getenv('CRIC_GEMINI_API_KEY') ?: '')));
            if (($cfg['gemini_ocr_enabled'] ?? 'false') !== 'true' || $apiKey === '') {
                echo json_encode([
                    'status' => 'fallback',
                    'fallback' => 'browser_ocr',
                    'browser_fallback_enabled' => $browserFallback,
                    'message' => 'Admin Gemini API not connected yet — using free Browser OCR.'
                ]);
                break;
            }
            if (!function_exists('curl_init')) {
                echo json_encode([
                    'status' => 'fallback',
                    'fallback' => 'browser_ocr',
                    'browser_fallback_enabled' => $browserFallback,
                    'message' => 'Server cURL unavailable — switching to free Browser OCR.'
                ]);
                break;
            }
            $allowedModels = ['gemini-3.5-flash-lite', 'gemini-helium', 'gemini-4-neon', 'gemini-4-hydrogen'];
            $model = trim((string)($cfg['gemini_ocr_model'] ?? 'gemini-3.5-flash-lite'));
            if (!in_array($model, $allowedModels, true)) $model = 'gemini-3.5-flash-lite';

            $payload = [
                'model' => $model,
                'store' => false,
                'input' => [
                    [
                        'type' => 'text',
                        'text' => 'Extract all cricket team players from this handwritten or printed squad sheet image. For each player return name, 10-digit Indian mobile number (digits only if visible, strip +91), and cricket role (All Rounder, Batsman, Bowler, or Wicketkeeper; default All Rounder if unclear). Preserve unclear digits with whatever digits you can read.'
                    ],
                    [
                        'type' => 'image',
                        'data' => $b64,
                        'mime_type' => $mime
                    ]
                ],
                'response_format' => [
                    'type' => 'text',
                    'mime_type' => 'application/json',
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'players' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'name' => ['type' => 'string'],
                                        'mobile' => ['type' => 'string'],
                                        'role' => ['type' => 'string']
                                    ],
                                    'required' => ['name', 'mobile']
                                ]
                            ]
                        ],
                        'required' => ['players']
                    ]
                ]
            ];

            $ch = curl_init("https://generativelanguage.googleapis.com/v1beta/interactions");
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => [
                    "x-goog-api-key: " . $apiKey,
                    "Content-Type: application/json",
                    "Api-Revision: 2026-05-20"
                ],
                CURLOPT_POSTFIELDS => json_encode($payload)
            ]);
            $body = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $resp = is_string($body) ? json_decode($body, true) : null;

            $jsonText = '';
            if ($httpCode >= 200 && $httpCode < 300 && is_array($resp)) {
                foreach (($resp['steps'] ?? []) as $step) {
                    if (($step['type'] ?? '') === 'model_output') {
                        foreach (($step['content'] ?? []) as $part) {
                            if (($part['type'] ?? '') === 'text' && !empty($part['text'])) {
                                $jsonText .= (string)$part['text'];
                            }
                        }
                    }
                }
                if ($jsonText === '' && !empty($resp['outputs'])) {
                    $lastOut = end($resp['outputs']);
                    $jsonText = (string)($lastOut['text'] ?? '');
                }
            }
            $parsed = $jsonText !== '' ? json_decode($jsonText, true) : null;
            if (!is_array($parsed) || !isset($parsed['players']) || !is_array($parsed['players'])) {
                echo json_encode([
                    'status' => 'fallback',
                    'fallback' => 'browser_ocr',
                    'browser_fallback_enabled' => $browserFallback,
                    'message' => 'Gemini API unreachable or returned empty data — switching to free Browser OCR.'
                ]);
                break;
            }
            $cleaned = [];
            foreach (array_slice($parsed['players'], 0, 35) as $row) {
                if (!is_array($row)) continue;
                $pName = trim((string)($row['name'] ?? ''));
                $pMob = preg_replace('/\D/', '', (string)($row['mobile'] ?? ''));
                if (strlen($pMob) === 12 && strpos($pMob, '91') === 0) $pMob = substr($pMob, 2);
                $pRole = trim((string)($row['role'] ?? 'All Rounder')) ?: 'All Rounder';
                if ($pName === '' && $pMob === '') continue;
                $cleaned[] = ['name' => $pName, 'mobile' => $pMob, 'role' => $pRole];
            }
            echo json_encode(['status' => 'success', 'engine' => 'gemini', 'model' => $model, 'players' => $cleaned]);
        } catch (Throwable $e) {
            echo json_encode([
                'status' => 'fallback',
                'fallback' => 'browser_ocr',
                'browser_fallback_enabled' => true,
                'message' => 'Gemini scan failed — switching to free Browser OCR.'
            ]);
        }
        break;

    case 'bulk_lookup_players':
        try {
            requireAuthenticatedUser($pdo, 'Please sign in to check players.');
            $data = json_decode(file_get_contents("php://input"), true) ?: [];
            $team_id = (int)($data['team_id'] ?? 0);
            $rawPlayers = is_array($data['players'] ?? null) ? array_slice($data['players'], 0, 35) : [];
            $validMobiles = [];
            $normalized = [];

            foreach ($rawPlayers as $idx => $row) {
                if (!is_array($row)) continue;
                $name = preg_replace('/\s+/u', ' ', trim((string)($row['name'] ?? '')));
                $mob = preg_replace('/\D/', '', (string)($row['mobile'] ?? ''));
                if (strlen($mob) === 12 && strpos($mob, '91') === 0) $mob = substr($mob, 2);
                elseif (strlen($mob) === 11 && strpos($mob, '0') === 0) $mob = substr($mob, 1);
                $role = trim((string)($row['role'] ?? 'All Rounder')) ?: 'All Rounder';
                $isValid = (bool)preg_match('/^[6-9]\d{9}$/', $mob);
                if ($isValid) {
                    $validMobiles[$mob] = true;
                    $validMobiles['91' . $mob] = true;
                }
                $normalized[] = [
                    'row_index' => (int)$idx,
                    'name' => $name,
                    'mobile' => $mob,
                    'role' => $role,
                    'valid_mobile' => $isValid
                ];
            }

            $usersByTen = [];
            $inTeamIds = [];
            if ($validMobiles) {
                $mobKeys = array_keys($validMobiles);
                $ph = implode(',', array_fill(0, count($mobKeys), '?'));
                $st = $pdo->prepare("SELECT id, name, mobile, role, cricket_role, city, profile_image FROM users WHERE REPLACE(REPLACE(REPLACE(mobile, '+', ''), ' ', ''), '-', '') IN ($ph) ORDER BY id ASC");
                $st->execute($mobKeys);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
                    $d = preg_replace('/\D/', '', (string)($u['mobile'] ?? ''));
                    if (strlen($d) === 12 && strpos($d, '91') === 0) $d = substr($d, 2);
                    if (!isset($usersByTen[$d])) $usersByTen[$d] = $u;
                }
                if ($team_id > 0 && $usersByTen) {
                    $foundIds = array_values(array_unique(array_map(fn($u) => (int)$u['id'], $usersByTen)));
                    $phIds = implode(',', array_fill(0, count($foundIds), '?'));
                    $stTeam = $pdo->prepare("SELECT player_id FROM team_players WHERE team_id = ? AND status = 'approved' AND player_id IN ($phIds)");
                    $stTeam->execute(array_merge([$team_id], $foundIds));
                    foreach ($stTeam->fetchAll(PDO::FETCH_COLUMN) as $pid) {
                        $inTeamIds[(int)$pid] = true;
                    }
                }
            }

            $seenInSheet = [];
            $results = [];
            foreach ($normalized as $item) {
                $mob = $item['mobile'];
                if (!$item['valid_mobile']) {
                    $item['match_status'] = 'invalid';
                    $item['reason'] = strlen($mob) > 0 ? (strlen($mob) . ' digits — 10 digits chahiye') : 'Number missing';
                } elseif (isset($seenInSheet[$mob])) {
                    $item['match_status'] = 'duplicate_in_list';
                    $item['reason'] = 'Sheet mein duplicate number';
                } else {
                    $seenInSheet[$mob] = true;
                    if (isset($usersByTen[$mob])) {
                        $u = $usersByTen[$mob];
                        $uid = (int)$u['id'];
                        $item['existing_id'] = $uid;
                        $item['existing_cricket_id'] = 'CD-P' . str_pad((string)$uid, 4, '0', STR_PAD_LEFT);
                        $item['existing_name'] = (string)$u['name'];
                        $item['existing_role'] = (string)($u['cricket_role'] ?: 'All Rounder');
                        $item['existing_city'] = (string)($u['city'] ?? '');
                        $item['existing_avatar'] = (string)($u['profile_image'] ?? '');
                        $item['match_status'] = isset($inTeamIds[$uid]) ? 'already_in_team' : 'matched';
                    } else {
                        $item['match_status'] = 'new';
                    }
                }
                $results[] = $item;
            }
            echo json_encode(['status' => 'success', 'players' => $results]);
        } catch (Throwable $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        break;

    case 'bulk_add_team_players':
        try {
            $authUser = requireAuthenticatedUser($pdo, 'Please sign in to add players.');
            $data = json_decode(file_get_contents("php://input"), true) ?: [];
            $team_id = (int)($data['team_id'] ?? 0);
            $tournament_id = (int)($data['tournament_id'] ?? 0);
            $rows = is_array($data['players'] ?? null) ? array_slice($data['players'], 0, 35) : [];
            if ($team_id <= 0 || !$rows) {
                echo json_encode(['status' => 'error', 'message' => 'Valid team and at least one player are required.']);
                break;
            }
            $allowed = checkTeamPermission($pdo, $team_id, 0, ['owner', 'admin']);
            if (!$allowed && $tournament_id > 0) {
                $uid = (int)$authUser['id'];
                $tCheck = $pdo->prepare("SELECT created_by FROM tournaments WHERE id = ? LIMIT 1");
                $tCheck->execute([$tournament_id]);
                if ((int)$tCheck->fetchColumn() === $uid) {
                    $allowed = true;
                } elseif (function_exists('ensureTournamentRolesTable')) {
                    ensureTournamentRolesTable($pdo);
                    $rCheck = $pdo->prepare("SELECT roles FROM tournament_roles WHERE tournament_id = ? AND user_id = ? LIMIT 1");
                    $rCheck->execute([$tournament_id, $uid]);
                    $rolesStr = strtolower((string)$rCheck->fetchColumn());
                    if (strpos($rolesStr, 'organizer') !== false || strpos($rolesStr, 'admin') !== false) {
                        $allowed = true;
                    }
                }
            }
            if (!$allowed) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Unauthorized. Only team owner, admin, or tournament organizer can bulk-add players.']);
                break;
            }

            $tNmStmt = $pdo->prepare("SELECT name FROM teams WHERE id = ? LIMIT 1");
            $tNmStmt->execute([$team_id]);
            $teamLabel = (string)($tNmStmt->fetchColumn() ?: "Team #{$team_id}");

            $linkedCount = 0;
            $createdCount = 0;
            $skippedCount = 0;
            $addedPlayers = [];
            $actorId = (int)$authUser['id'];

            $pdo->beginTransaction();
            $stFindMob = $pdo->prepare("SELECT id, name, role, cricket_role FROM users WHERE REPLACE(REPLACE(REPLACE(mobile, '+', ''), ' ', ''), '-', '') IN (?, ?) ORDER BY id ASC LIMIT 1");
            $stCheckTeam = $pdo->prepare("SELECT status FROM team_players WHERE team_id = ? AND player_id = ? LIMIT 1");
            $stPromote = $pdo->prepare("UPDATE users SET role = 'user', name = COALESCE(NULLIF(name, ''), ?), cricket_role = COALESCE(NULLIF(cricket_role, ''), ?) WHERE id = ?");
            $stInsertUser = $pdo->prepare("INSERT INTO users (name, mobile, city, state, country, dob, batting_style, bowling_style, cricket_role, jersey_number, favorite_shot, role, status) VALUES (?, ?, '', '', '', '', '', '', ?, '', '', 'user', 'active')");
            $stAddTeam = $pdo->prepare("INSERT INTO team_players (team_id, player_id, is_captain, is_bench, role, status) VALUES (?, ?, 0, 0, 'member', 'approved') ON DUPLICATE KEY UPDATE status = 'approved'");

            $seenBatch = [];
            foreach ($rows as $row) {
                if (!is_array($row)) continue;
                $mob = preg_replace('/\D/', '', (string)($row['mobile'] ?? ''));
                if (strlen($mob) === 12 && strpos($mob, '91') === 0) $mob = substr($mob, 2);
                if (!preg_match('/^[6-9]\d{9}$/', $mob) || isset($seenBatch[$mob])) {
                    $skippedCount++;
                    continue;
                }
                $seenBatch[$mob] = true;
                $rawName = preg_replace('/\s+/u', ' ', trim((string)($row['name'] ?? '')));
                $roleVal = trim((string)($row['role'] ?? ($row['cricket_role'] ?? 'All Rounder'))) ?: 'All Rounder';
                if (mb_strlen($roleVal, 'UTF-8') > 50) $roleVal = mb_substr($roleVal, 0, 50, 'UTF-8');

                $stFindMob->execute([$mob, '91' . $mob]);
                $existing = $stFindMob->fetch(PDO::FETCH_ASSOC);
                if ($existing) {
                    $pid = (int)$existing['id'];
                    if (strtolower(trim((string)($existing['role'] ?? ''))) === 'guest') {
                        $safeName = $rawName !== '' ? formatTeamName($rawName) : ('Player ' . substr($mob, -4));
                        $stPromote->execute([$safeName, $roleVal, $pid]);
                    }
                    $finalName = (string)($existing['name'] ?: formatTeamName($rawName));
                    $finalRole = (string)($existing['cricket_role'] ?: $roleVal);
                    $isNewAccount = false;
                } else {
                    if ($rawName === '') {
                        $skippedCount++;
                        continue;
                    }
                    $finalName = formatTeamName($rawName);
                    $stInsertUser->execute([$finalName, $mob, $roleVal]);
                    $pid = (int)$pdo->lastInsertId();
                    $finalRole = $roleVal;
                    $isNewAccount = true;
                }

                $stCheckTeam->execute([$team_id, $pid]);
                $curTeamStatus = $stCheckTeam->fetchColumn();
                if ($curTeamStatus === 'approved') {
                    $skippedCount++;
                    continue;
                }
                $stAddTeam->execute([$team_id, $pid]);
                if ($isNewAccount) $createdCount++;
                else $linkedCount++;

                $addedPlayers[] = [
                    'id' => $pid,
                    'name' => $finalName,
                    'mobile' => $mob,
                    'cricket_role' => $finalRole,
                    'mode' => $isNewAccount ? 'created' : 'linked'
                ];
            }
            $pdo->commit();

            foreach ($addedPlayers as $ap) {
                if ($ap['mode'] === 'created') {
                    cricNotifyAdmins($pdo, 'player_added', $ap['id'], 'New player added', "{$ap['name']} ({$ap['mobile']}) added to {$teamLabel} [#{$ap['id']}].", false);
                }
                if (function_exists('cricNotifyPlayerAddedToTeam')) {
                    cricNotifyPlayerAddedToTeam($pdo, $team_id, $ap['id'], $actorId, '', $teamLabel);
                }
            }

            echo json_encode([
                'status' => 'success',
                'added_count' => $linkedCount + $createdCount,
                'linked_count' => $linkedCount,
                'created_count' => $createdCount,
                'skipped_count' => $skippedCount,
                'players' => $addedPlayers
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        break;

    default:
        echo json_encode(["status" => "error", "message" => "Invalid action"]);
        break;
}
?>
