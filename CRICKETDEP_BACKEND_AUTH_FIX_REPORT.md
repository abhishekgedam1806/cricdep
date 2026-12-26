# CricketDep – Match & Tournament Creation Permissions Report

**Date:** 2026-12-05  
**Model:** Open Cricket Ecosystem (CricHeroes-style) — Any authenticated user can create matches and tournaments, while edit/delete/management is strictly protected by **server-side session + resource-level ownership** (or `admin` / `super_admin`).

---

## 1. Files and Functions Modified

| File | Functions / Endpoints Modified | Purpose |
|---|---|---|
| `app/api.php` | `requireAuthenticatedUser($pdo, $message)` *(new)* | Verifies valid `$_SESSION['user_id']` against MySQL `users` table; returns **HTTP 403** if unauthenticated. |
| `app/api.php` | `requireTournamentOwnerOrAdmin($pdo, $tournamentId, $message)` | Requires authenticated session user AND verifies resource ownership (`tournaments.created_by === $authUser['id']`) or `admin` / `super_admin` via `getTournamentRole()`. |
| `app/api.php` | `case 'save':` (new match `INSERT`) | Allows any authenticated user (`requireAuthenticatedUser`) to create a match; derives `created_by` strictly from `$_SESSION['user_id']` (never client payload). |
| `app/api.php` | `case 'save':` (existing match `UPDATE`) | Uses `requireAuthenticatedUser($pdo)` and checks `$sessionUid` against `created_by`, `primary_scorer_id`, `assistant_scorer_ids`, tournament `created_by`, or `admin`/`super_admin` (ignores spoofed client `userId`); returns **HTTP 403** if unauthorized. |
| `app/api.php` | `create_tournament_client`, `create_tournament_full`, `save_tournament_draft` | Allows any authenticated user to create a tournament/draft with `created_by` derived from session; updates require `requireTournamentOwnerOrAdmin`. |
| `app/api.php` | `update_tournament_specs`, `update_tournament_status_stage`, `update_tournament_capacity`, `manage_tournament_team`, `generate_tournament_fixtures`, `add_tournament_fixture`, `edit_tournament_fixture`, `delete_tournament_fixture`, `delete_tournament` | Enforces `requireTournamentOwnerOrAdmin` using server session (returns **HTTP 403** on failure). |
| `app/badges-dna.js` | `window.isOrganizerOrAdminUser` | Updated to return `true` for any authenticated user (`u.id > 0`) so normal users see Create Match / Create Tournament buttons without altering UI design. |

---

## 2. Executed API Test Results (PASS / FAIL)

Executed via `curl` against `http://localhost:8000/app/api.php` using `PHPSESSID` cookies (`scratch/test_open_ecosystem_auth.php`). Temporary test rows were deleted after execution.

| # | Test Scenario | HTTP Code | Observed Result | Status |
|---|---|---|---|---|
| 0 | Unauthenticated request attempts match creation (`action=save`) | **403** | Blocked (`Forbidden: Please login to create a match.`) | **PASS** |
| 1 | Normal `user` (`id=55`) creates match (with spoofed `created_by=57` admin ID) | **200** | `dbMatchId=134`, DB `created_by=55` (spoof ignored) | **PASS** |
| 2 | Normal `user` (`id=55`) creates tournament (with spoofed `userId=57`) | **200** | `id=15`, DB `created_by=55` (spoof ignored) | **PASS** |
| 3 | Normal `user` (`id=55`) edits own match (`dbMatchId=134`) | **200** | `status=success` | **PASS** |
| 4 | Normal `user` (`id=55`) edits own tournament (`update_tournament_specs`, `id=15`) | **200** | `status=success` | **PASS** |
| 5/6a | `User B` (`id=56`) attempts to edit `User A`'s match with spoofed `userId=55` & `role='admin'` | **403** | Blocked (`You do not have permission to score this match.`) | **PASS** |
| 5/6b | `User B` (`id=56`) attempts to edit `User A`'s tournament with spoofed `userId=57` & `role='admin'` | **403** | Blocked (`Forbidden: Only the tournament creator or admin can perform this action.`) | **PASS** |
| 7 | Verify `User A` global role in MySQL `users` table after match & tournament creation | — | `role='user'` (unchanged, not promoted) | **PASS** |
| 8a | `Organizer` creates match & tournament | **200 / 200** | `status=success` / `status=success` | **PASS** |
| 8b | `Admin` creates match & tournament | **200 / 200** | `status=success` / `status=success` | **PASS** |
| 8c | `Super Admin` creates match & tournament | **200 / 200** | `status=success` / `status=success` | **PASS** |

- **Syntax Checks:** `php -l app\api.php` → **PASS** (`0` errors); `node -c app\badges-dna.js` → **PASS** (`0` errors).
- **Browser E2E UI Click Tests** (Create Match -> Playing XI -> Toss -> Openers -> Scoring -> Finalize): **NOT TESTED** in headless Chrome (automated browser DevTools connection unavailable in this session).

---

## 3. Remaining Notes

1. **Re-login for Existing Browser Sessions:** Browsers logged in prior to session cookie binding need one login (`verify_otp` / `register`) to receive `PHPSESSID`.
2. **Other Endpoints:** `finalize_match` and `delete` still accept `$data['userId']` / `$_GET['user_id']` for backward compatibility; migrating them to session-only `$_SESSION['user_id']` is recommended as a follow-up.
