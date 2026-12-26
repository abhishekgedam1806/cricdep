# CricketDep – Complete Application Feature Audit

**Audit Type:** Read-Only Full Codebase, Architecture, Scoring & QA Audit  
**Workspace Audited:** `c:\xampp\htdocs\cricketdep`  
**Audit Date:** 2026-12-24  
**Scope:** Root application (`48` HTML views, `28` files in `app/`, root configuration/utility scripts) and Capacitor hybrid wrapper (`mobile-app/`).  
**Status Taxonomy:** `Implemented` | `Partially Implemented` | `Not Implemented` | `Needs Verification`

---

## A. Application Overview

### 1. Product Identity & Origin
CricketDep is a full-stack web and hybrid-mobile cricket scoring, tournament management, community networking, venue/ground booking, and live-broadcast overlay platform built with **Vanilla HTML5/CSS3/ES6 JavaScript**, **Bootstrap**, **Font Awesome**, **PHP (PDO)**, **MySQL**, **Firebase Auth (Identity Toolkit + Google Sign-In)**, and **Capacitor 6** (`mobile-app/`).

Evidence inside legacy HTML files ([about.html](file:///c:/xampp/htdocs/cricketdep/about.html), [details.html](file:///c:/xampp/htdocs/cricketdep/details.html)) shows the project evolved from an earlier static scoring prototype titled **"Noobs Cricboard"** into **CricketDep** (Version `2.1.0` in [package.json](file:///c:/xampp/htdocs/cricketdep/package.json), database schema version `20261224_3` in [app/db.php](file:///c:/xampp/htdocs/cricketdep/app/db.php#L803)).

### 2. High-Level File & Codebase Inventory
| Layer | Location | Key Files & Line Counts | Responsibility |
| :--- | :--- | :--- | :--- |
| **SPA Shell & Core JS** | Root + `app/` | `index.html` (`2,036` lines), `app/route.js` (`16,707` lines), `app/badges-dna.js` (`3,396` lines) | Global header/drawer/bottom-nav routing (`?v=<view>`), search modal, Player DNA/badges, notification center, global swipe & pull-to-refresh |
| **Scoring Engine** | `app/` + `play.html` | `play.html` (`9,404`), `app/scoreboard.js` (`4,069`), `app/run.js` (`255`), `app/wicket.js` (`286`), `app/run_out.js` (`185`), `app/wide_ball.js` (`309`), `app/no_ball.js` (`204`), `app/edit-scorecard.js` (`1,208`), `app/wagon-wheel.js` (`357`) | Live ball-by-ball state machine (`localStorage["match"]`), modal prompts, undo snapshots, SVG Wagon Wheel, ball-by-ball scorecard editor, Super Over, DB auto-sync & finalization |
| **Match & Tournament Setup** | Root HTML + `app/` | `create_match_wizard.html` (`2,449`), `app/wizard.js` (`2,683`), `create_tournament.html` (`2,602`), `app/setup.js` (`1,087`), `toss.html` (`377`), `lineup_0.html` (`152`), `lineup_1.html` (`74`), `openers.html` (`911`), `app/ground-search.js` (`562`) | 7-step match wizard, 4-step tournament wizard, ground autocomplete, playing XI + C/VC + keeper assignment, toss & openers selection |
| **Viewers & Broadcast** | Root HTML | `scorecard.html` (`6,249`), `overlay.html` (`397`), `tournament_view.html` (`2,842`), `team_view.html` (`1,000`), `profile.html` (`3,036`), `home.html` (`887`), `history.html` (`1,111`), `tournaments.html` (`602`), `teams.html` (`23`) | Public/live scorecard (Manhattan/Worm SVG charts, YouTube embed, MVP), transparent OBS/PRISM/mobile WebView broadcast overlay, dashboards, profiles |
| **Social, Officials & Grounds** | Root HTML + `app/` | `community.html` (`1,946`), `match_officials.html` (`1,347`), `notifications.html` (`78`), `leaderboard.html` (`30`), `help_center.html` (`66`) | Feed/polls/looking-for, Find Opponents, Scouting & Recruitment, Direct Chat, Grounds catalog/reviews/bookings, Officials directory & gigs marketplace |
| **Authentication** | `login.html` + `app/` | `login.html` (`509`), `app/auth.php` (`748`), `app/firebase-auth.js` (`250`), `app/firebase-config.json` (`8`), `app/google-callback.php` (`3`), `firestore.rules` (`73`), `firebase.json` | Firebase Email/Password & Google Sign-In, PHP session bridge, password reset/email verify, WhatsApp/demo OTP (`123456` on local/ngrok), Admin MFA |
| **Admin Portal** | `admin*.html` + `app/` | `admin-login.html` (`197`), `admin.html` (`140`), 15 `admin_*.html` views, `app/admin-route.js` (`2,263`), `app/admin-api.php` (`1,028`) | Platform metrics dashboard, entity CRUD, pending approvals queue, moderation reports, banners/announcements, system rules, audit logs, error queue |
| **Backend APIs & Schema** | `app/` | `app/db.php` (`816`), `app/api.php` (`8,168`), `app/community-api.php` (`1,265`), `app/grounds-api.php` (`792`), `app/cricket-roles-api.php` (`454`), `app/official-opportunities-api.php` (`343`), `app/notify-helper.php` (`363`) | Auto-migrating PDO MySQL schema (`50` tables) + `190+` backend route handlers across 7 PHP API/auth scripts |
| **Mobile Wrapper** | `mobile-app/` | `capacitor.config.json`, `src/rtmp-bridge.js`, `android/.../RtmpStreamerPlugin.java` (`269`), `android/.../MainActivity.java`, `ios/App/App/{AppDelegate.swift,Info.plist}` | Capacitor 6 shell loading remote `server.url` (`ngrok` dev URL by default); Android RootEncoder RTMP camera+overlay streaming plugin |

---

## B. Complete Feature List (Categorized Master Inventory)

| Category | Features Included | Primary Files | Overall Status |
| :--- | :--- | :--- | :--- |
| **1. User Registration & Login** | Email/Password signup & login, Google OAuth + Firebase redirect/popup, Password reset, Demo/WhatsApp OTP (`123456` local/ngrok), Guest profile claim linking, Admin MFA login | `login.html`, `admin-login.html`, `app/auth.php`, `app/firebase-auth.js` | **Implemented** *(Firebase Phone SMS provider disabled in `firebase.json`, mitigated via Demo/WhatsApp OTP)* |
| **2. User Profile & Player DNA** | Unique `CD-PXXXX` Player ID, Career Stats (Bat/Bowl/Win%/NRR/MVP), Style DNA tags (`Game Dominator`, `Anchor`, etc.), Recent Form chips, Profile Views counter, Privacy toggles, Account deletion | `profile.html`, `app/badges-dna.js`, `app/api.php`, `app/route.js` | **Implemented** |
| **3. Player Management & Comparison** | Search by mobile/Cricket ID, Quick Player creation & guest players, OTP claim-and-link for guest stats, Head-to-head player comparison (`compare_players`), Availability status | `app/api.php`, `profile.html`, `community.html`, `app/setup.js` | **Implemented** |
| **4. Team Management & Squads** | Team creation (`CD-TMXXXX`), Owner/Captain/Vice-Captain/Bench/Co-Admin roles, Squad CSV export, QR/join requests approval workflow, Team Wagon Wheel & rankings | `teams.html`, `team_view.html`, `app/api.php`, `app/route.js` | **Implemented** |
| **5. Match Creation & Setup** | 7-step match wizard (`create_match_wizard.html`, step 4 merged into Command Center), Draft auto-save, Series/Tournament binding, Ground autocomplete, Playing XI/Custom XI, Toss & Openers | `create_match_wizard.html`, `app/wizard.js`, `app/setup.js`, `toss.html`, `lineup_0.html`, `lineup_1.html`, `openers.html` | **Implemented** |
| **6. Live Cricket Scoring** | Ball-by-ball runs (`0-7`), 4/6/W visual & vibration FX, Wide/NB/Bye/LB/Run-Out, Free Hit, Penalty/Bonus Runs, DLS Target, Change Overs/Rules/Powerplay, Strike Swap, Batter Replacement, 10-step Undo, Offline local queue + auto-sync, Scorer handover | `play.html`, `app/scoreboard.js`, `app/run.js`, `app/wide_ball.js`, `app/no_ball.js`, `app/wicket.js`, `app/run_out.js`, `app/route.js` | **Implemented** *(with noted rule-override & duplicate-function bugs in Section J)* |
| **7. Super Over & Scorecard Editing** | Full Super Over modal (setup, ball-by-ball, wickets, 3rd batter, undo, tie-break DB resolution) + Post-match/Live Ball-by-Ball Scorecard Editor (`edit-scorecard.js`) with atomic career stat delta recalc | `play.html`, `app/edit-scorecard.js`, `app/api.php` (`edit_scorecard`) | **Implemented** |
| **8. Batting, Bowling & Analytics** | Batting/Bowling scorecards, Strike Rate, Economy, Dot %, Boundary %, Maidens, Fall of Wickets, Partnerships, Interactive & Career Wagon Wheel (SVG), Manhattan & Worm SVG graphs, Live MVP prediction | `scorecard.html`, `play.html`, `app/scoreboard.js`, `app/wagon-wheel.js` | **Implemented** |
| **9. Match Results & Summary Awards** | Result verdicts, Abandoned match flow, Player of the Match/Best Batter/Best Bowler auto-calculation (`finalize_match`), 20 Match & Career Milestone Hex Badges (`Century Club`, `Five Wicket Star`, `MVP Star`, etc.) | `app/api.php`, `scorecard.html`, `app/badges-dna.js` | **Implemented** |
| **10. Tournament Management** | 4-step Tournament Wizard (`create_tournament.html`), Public/Private privacy, Multi-category/Ball/Format/Overs, Join code (`CD-TXXXX`), Team registration & approval, Group assignment, Organizer portfolio | `tournaments.html`, `create_tournament.html`, `tournament_view.html`, `app/api.php` | **Implemented** |
| **11. Points Table, Fixtures & Playoffs** | Auto-computed Points Table + NRR, CSV Export & PDF/Print Summary, Berger Round-Robin / Group / Knockout Fixture Generator (`generate_tournament_fixtures`), Auto bracket progression (`advanceTournamentProgression`), Semi-Final/IPL Playoffs (`generate_playoffs`), Manual fixture add/edit/delete | `tournament_view.html`, `app/api.php`, `app/route.js` | **Implemented** |
| **12. Community, Opponents & Scouting** | Community feed (posts, polls with voting, likes, comments, photo uploads), "Available for Matches" player toggle, "Find Opponents" challenge board (send/accept/reject challenges), Scouting shortlists & recruitment invites, Direct 1-to-1 Messaging | `community.html`, `app/community-api.php`, `app/route.js` | **Implemented** |
| **13. Video Highlights & Live Streaming** | Highlight upload/feed with likes/comments, YouTube Live URL linking per match, Embedded player in scorecard (`renderLiveStreamPlayer`), Transparent OBS/PRISM Broadcast Ticker (`overlay.html?match_id=`), Global Streaming Hub modal | `index.html`, `play.html`, `scorecard.html`, `overlay.html`, `app/api.php`, `app/community-api.php` | **Implemented** |
| **14. Grounds, Venues & Booking** | Centralized `grounds` directory with smart ranking autocomplete, Ground owner registration & editing, Reviews + Review photos, Booking request & owner approve/reject workflow, Admin ground approval alerts | `app/grounds-api.php`, `app/ground-search.js`, `community.html`, `admin_venues.html` | **Implemented** |
| **15. Match Officials & Gigs Marketplace** | Official profiles (`scorer`, `umpire`, `commentator`, fees, availability, city), Official ratings & reviews, "Officials Needed" Marketplace (create gig, apply, accept/reject, close gig), Scorer/Umpire assignment in matches | `match_officials.html`, `app/cricket-roles-api.php`, `app/official-opportunities-api.php`, `app/api.php` | **Implemented** |
| **16. Notifications & Preferences** | In-app notification bell & `notifications.html` inbox (`Matches` / `General` / Unread filters), Dismiss/Mark Read, 12 granular category preferences in `user_notification_settings` honored server-side in `notify-helper.php`, Admin notification bell | `notifications.html`, `app/badges-dna.js`, `app/notify-helper.php`, `app/admin-route.js` | **Implemented** |
| **17. Search & Leaderboards** | Global Header Search Modal (`global_search` across Players/Matches/Tournaments/Teams), Standalone leaderboard (`runs`, `wickets`, `mvp`, `sr`, `economy`, `bat_avg`, `bowl_avg`, team rankings) with year/city/state/country/ball filters | `app/badges-dna.js`, `leaderboard.html`, `app/api.php` | **Implemented** *(Note: `search.html` & `series_view.html` are unlinked stubs)* |
| **18. Admin Panel** | 15 sub-views (`admin_*.html`), Dashboard stats & live ticker, Full user/team/match/tournament/venue CRUD modals, Approvals queue, Content Moderation (`reports`), Announcements & Banners, Operating Cricket Rules, Audit Logs, Client Error Queue, Admin Global Search | `admin.html`, `admin-login.html`, `app/admin-route.js`, `app/admin-api.php` | **Partially Implemented** *(Severe missing server-side auth check in `admin-api.php`; `admin_roles.html` stubbed; SMS/Email broadcast in-app only)* |
| **19. Mobile App (Capacitor)** | Capacitor 6 shell (`com.cricketdep.app`), Android Studio/Gradle project with **RootEncoder 2.4.4** (`RtmpStreamerPlugin.java`) for native camera RTMP + `overlay.html` WebView compositing, iOS Xcode scaffold (`Info.plist` camera/mic perms) | `mobile-app/*` | **Partially Implemented** *(Android plugin built; iOS HaishinKit plugin missing; JS bridge `rtmp-bridge.js` not wired into web UI; points to dev `ngrok` URL)* |

---

## C. Module-wise Feature Breakdown

### C.1 Authentication & Onboarding Module
- **Feature Name:** Multi-Method Sign-In, Firebase Bridge & Session Sync
- **Detailed Functionality:** Supports Email/Password registration & sign-in, Google OAuth (`google_start` / `google_callback` + Firebase redirect/popup), Forgot Password reset, Email Verification tokens, Demo Mobile OTP (`123456` restricted to `localhost`/`127.0.0.1`/`.ngrok-free.dev`), WhatsApp OTP, Guest Player OTP claiming (`verify_otp_and_link`), and Admin Password+MFA (`8888888888`/`7777777777` + `1234` localhost-only).
- **User Workflow:**
  1. User opens `login.html` (`?v=login`).
  2. Signs in with Email/Password or Google (handled by `app/firebase-auth.js` -> ID token posted to `app/auth.php?action=firebase_session`) OR switches to Demo Mobile OTP (`login.html#L431`), enters mobile -> OTP `123456` -> completes profile if new (`?action=register`).
  3. Backend creates/updates `users` row, binds Firebase UID in `auth_firebase`, sets PHP `$_SESSION['user_id']` & `$_SESSION['role']`, sends welcome inbox notification, and returns user JSON stored in `localStorage["user"]`.
- **Status:** `Implemented` (Firebase Phone SMS disabled in `firebase.json`, hence Demo/WhatsApp path active).
- **Related Files & Endpoints:** `login.html`, `admin-login.html`, `app/firebase-auth.js`, `app/firebase-config.json`, `app/google-callback.php`, `app/auth.php`, `firestore.rules`; Tables: `users`, `auth_credentials`, `auth_google`, `auth_tokens`, `auth_rate`, `auth_firebase`; Actions: `current_user`, `firebase_session`, `password_login`, `password_signup`, `link_password`, `forgot_password`, `google_start`, `google_callback`, `mfa_send`, `mfa_verify`, `send_otp`, `verify_otp`, `verify_otp_and_link`, `register`.

### C.2 Match Setup & Wizard Module
- **Feature Name:** Match Creation Wizard, Team/Lineup Picker, Toss & Openers
- **Detailed Functionality:** 7-step architecture (`VISIBLE_WIZARD_STEPS = [1, 2, 3, 5, 6]`; step 4 moved into Command Center's Match Rules & Settings, step 7 = Command Center/Umpire & Preview). Supports quick/custom match formats, overs, balls per over, day/night toggle, Wagon Wheel granularity (`boundary`, `singles`, `dotBall`), ground search autocomplete (`ground-search.js`), temporary/guest player creation, Captain (`C`), Vice-Captain (`VC`), Wicketkeeper (`WK`), and Tournament fixture hydration.
- **User Workflow:** New match -> `create_match_wizard.html` (`initWizard` drafts auto-saved in `localStorage`) -> pick format/overs/ground/date -> pick Team A & Team B + Playing XIs (`lineup_0.html` / `lineup_1.html` or wizard modal) -> assign scorer/umpire -> Toss (`toss.html` `setDomToss`) -> select Striker, Non-Striker & Opening Bowler (`openers.html` `setDomOpeners` / `openersSetup`) -> launches `play.html`.
- **Status:** `Implemented`
- **Related Files & Endpoints:** `create_match_wizard.html`, `app/wizard.js`, `app/setup.js`, `toss.html`, `lineup_0.html`, `lineup_1.html`, `openers.html`, `app/ground-search.js`; Actions: `save`, `create_guest_player`, `search_grounds`, `list_cricket_roles`, `list_teams`.

### C.3 Live Scoring, Super Over & Post-Match Edit Module
- **Detailed Functionality:** Instant local-first keypad scoring (`0-7`, boundaries, extras, dismissals), 10-state undo stack, Free Hit indicator, manual strike swap, batter replacement (injured/retired), over-complete bottom sheet, innings break transitions, manual end/abandon match, Super Over tie-breaker, live viewer polling (`startPlayLivePolling` for spectators), offline indicator pill (`updateOfflineSyncBadge`), and ball-by-ball `Edit Scorecard` modal. *(Deep breakdown in Section D.)*
- **Status:** `Implemented` (Legacy `openAdminEditMode()` in `play.html` superseded by `app/edit-scorecard.js`).
- **Related Files & Endpoints:** `play.html`, `app/scoreboard.js`, `app/run.js`, `app/wide_ball.js`, `app/no_ball.js`, `app/wicket.js`, `app/run_out.js`, `app/wagon-wheel.js`, `app/edit-scorecard.js`, `app/route.js`; Actions: `save`, `load`, `finalize_match`, `edit_scorecard`, `get_match_scorers`, `update_match_scorers`, `update_match_stream`.

### C.4 Spectator Scorecard, Analytics & Live Broadcast Module
- **Feature Name:** Multi-Tab Scorecard, SVG Analytics & Live Stream / OBS Overlay
- **Detailed Functionality:** Displays 7 tabs (`Live`, `Scorecard`, `Summary`, `Insights`, `Commentary`, `Teams`, `MVP`, `Info`). Renders Manhattan (runs per over SVG bars), Worm (cumulative runs + wicket dots SVG paths), Partnerships progress bars, Fall of Wickets, Wagon Wheel zone breakdown, live MVP prediction card, Post-Match Summary (`PotM`, Best Batter, Best Bowler), real-time viewer count & unique view tracking (`ping_match_viewer`), YouTube Live iframe embed (`renderLiveStreamPlayer`), and standalone transparent broadcast graphics (`overlay.html?match_id=ID`) with animated `4` / `6` / `WICKET` pills.
- **Status:** `Implemented`
- **Related Files & Endpoints:** `scorecard.html`, `overlay.html`, `index.html` (Global Live Streaming Hub), `play.html` (`openGoLiveModal`); Tables: `matches`, `live_match_viewers`, `entity_view_events`; Actions: `load`, `live_feed`, `my_streamable_matches`, `update_match_stream`, `ping_match_viewer`, `track_entity_view`.

### C.5 Tournament Ecosystem Module
- **Feature Name:** Tournament Lifecycle, Fixtures, Standings & Playoffs
- **Detailed Functionality:** 4-step wizard (`create_tournament.html`: Basic/Privacy/Category, Format/Overs/Ball, Venues/Dates/Organiser, Rules/Review). Tournament view (`tournament_view.html`) includes Overview, Matches, Teams (register/approve/reject/assign groups), Points Table (with NRR calculation, CSV export, PDF/print export), Statistics/Leaderboard (Top Batters/Bowlers/MVPs/Boundaries), Bracket/Playoffs (`generate_playoffs` supporting Semi-Finals & IPL Qualifier 1/Eliminator/Qualifier 2/Final), Announcements, Awards (`save_tournament_awards`), and Share/QR invite (`?v=tournament_view&enroll=1`). Triggers organizer/city/familiar-ground/participant notifications.
- **Status:** `Implemented`
- **Related Files & Endpoints:** `tournaments.html`, `create_tournament.html`, `tournament_view.html`, `app/route.js`, `app/api.php`, `app/notify-helper.php`; Tables: `tournaments`, `tournament_teams`, `tournament_roles`, `tournament_awards`, `tournament_announcements`; Actions: `tournament_dashboard_stats`, `list_tournaments`, `get_tournament_details`, `create_tournament_client`, `create_tournament_full`, `update_tournament_specs`, `update_tournament_status_stage`, `update_tournament_capacity`, `save_tournament_draft`, `manage_tournament_team`, `generate_tournament_fixtures`, `generate_playoffs`, `add_tournament_fixture`, `edit_tournament_fixture`, `delete_tournament_fixture`, `update_fixture`, `save_tournament_awards`, `add_tournament_announcement`, `delete_tournament`.

### C.6 Player Profile, DNA, Badges & Connections Module
- **Feature Name:** Cricket Identity (`CD-PXXXX`), Player DNA, Milestones, Follow Graph & Comparison
- **Detailed Functionality:** Computes Batter DNA (`Game Dominator`, `Power Striker`, `Stroke Maker`, `Run Builder`, `Anchor`) and Bowler DNA (`Strike Leader`, `Run Controller`, `Wicket Hunter`, `Rising Talent`) dynamically from thresholds (`matches >= 3`, `bowlBalls >= 18`). Displays 20 career/match milestone badges stored in `player_badges`, last-10-innings form chips (`R` / `R*`), Mini Player Card popup, Follow/Unfollow with follower/following counts, Privacy settings (`privacy_profile`, `privacy_stats`), Media/Avatar upload (canvas compression), Profile edit, Side-by-side Player Comparison (`compare_players`), and Self-Account Deletion.
- **Status:** `Implemented`
- **Related Files & Endpoints:** `profile.html`, `app/badges-dna.js`, `app/route.js`, `app/api.php`; Tables: `users`, `player_badges`, `user_followers`; Actions: `get_player_profile`, `get_player_matches`, `get_player_connections`, `toggle_follow`, `get_follow_status`, `update_player_profile`, `update_player_cricket`, `update_player_media`, `update_player_privacy`, `compare_players`, `delete_account`.

### C.7 Community, Find Opponents, Scouting & Messaging Module
- **Feature Name:** Social Feed, Challenges, Player Scouting & Direct Chat
- **Detailed Functionality:** Multi-tab hub (`community.html`) offering:
  - **Cricket Feed & Highlights:** Text/image posts, interactive polls (single vote), Looking For posts, video highlights feed, likes & nested comments.
  - **Availability & Scouts/Players:** Users toggle "Available for Matches", specify slots/ball types/city, filter players by Cricket ID/name/city/role/batting hand/available/shortlisted, bookmark candidates (`scouting_shortlists`), and send Direct Recruitment Invites (`scout_invite`).
  - **Find Opponents:** Teams/organizers post open match challenges (`opponent_challenges`) by date/overs/ball/city/ground; opponents send requests (`opponent_request`); posters accept/reject (`opponent_decide`) or close (`opponent_close`).
  - **Direct Messages:** Conversation list, user search, message threads (`community_messages`) with `dm_messages` notifications.
- **Status:** `Implemented`
- **Related Files & Endpoints:** `community.html`, `app/community-api.php`, `app/route.js`; Tables: `community_posts`, `community_votes`, `community_likes`, `community_comments`, `community_messages`, `community_highlight_likes`, `community_highlight_comments`, `opponent_challenges`, `opponent_challenge_requests`, `scouting_shortlists`.

### C.8 Grounds Directory, Reviews & Booking Module
- **Feature Name:** Ground Registration, Smart Search & Slot Booking
- **Detailed Functionality:** Public browsable ground catalog (accessible via `community.html` Grounds tab and search autocomplete in match/tournament wizards). Features facility/pitch tags, hourly/match/day fee structure, Google Maps link coordinate regex extraction (`@lat,lng`), photo gallery (`ground_media`), verified star reviews with review photos (`ground_reviews`, `ground_review_photos`), booking request creation & owner approval/rejection (`ground_bookings`), and automatic `admin_notifications` when a new ground is submitted.
- **Status:** `Implemented`
- **Related Files & Endpoints:** `community.html`, `app/grounds-api.php`, `app/ground-search.js`, `app/api.php` (`search_grounds`, `get_ground`, `get_ground_matches`, `create_ground`), `app/admin-api.php`; Tables: `grounds`, `ground_listing_details`, `ground_media`, `ground_reviews`, `ground_review_photos`, `ground_bookings`, `venues`.

### C.9 Match Officials & Paid/Volunteer Opportunities Module
- **Feature Name:** Official Profiles, Reviews & Gigs Marketplace
- **Detailed Functionality:** Dedicated portal (`match_officials.html`) where users register profiles as `scorer`, `umpire`, or `commentator` (with city, matches officiated, per-match/per-day fees, availability). Users browse/filter officials, view detail ratings & submit star reviews (`official_reviews`), and use the **Officials Needed** marketplace (`Open Gigs`, `My Posts`, `Applied`) to post match/tournament official openings (`official_opportunities`), apply with pitch notes (`official_opportunity_applications`), and accept/reject candidates—firing `tourn_officials` notifications.
- **Status:** `Implemented`
- **Related Files & Endpoints:** `match_officials.html`, `app/cricket-roles-api.php`, `app/official-opportunities-api.php`, `app/api.php` (`get_official_profile`, `submit_official_review`), `app/route.js`.

### C.10 Notifications & Preferences Module
- **Feature Name:** Categorized Inbox & 12-Toggle Preference Matrix
- **Detailed Functionality:** Bell icon in top header fetches `notification_list`, renders unread badge, and opens `notifications.html` with `Matches` / `General` / `Unread` filters, dismiss, and mark-read actions. Settings sub-view organizes **12 individual notification toggles** into 4 groups (`Tournaments`, `Connections`, `Cricket Feed`, `Message`) persisted in `user_notification_settings` and enforced via `cricFilterRecipientsBySetting()` in `notify-helper.php` across match start/end, centuries/5-fors, tournament city/ground/organizer alerts, scorer handover, live stream start, follow/replies, gigs, challenges, announcements, and DMs.
- **Status:** `Implemented`

### C.11 Admin Portal Module
- **Feature Name:** Super Admin SPA Dashboard & Platform Moderation
- **Detailed Functionality:** Sidebar SPA (`admin.html` loading 15 views via `app/admin-route.js`) featuring live metrics (`total_users`, `total_teams`, `live_matches`, `tournaments`, `total_matches`, `reports`), live score ticker, recent audit log, global entity search, Users/Teams/Matches/Tournaments/Venues full edit/delete/ban/verify modals, Pending Approvals queue (teams/tournaments/officials), Moderation Reports modal (inline edit entity + resolve), Announcements, Banners, Global Cricket Operating Rules (`system_settings`), Error Log resolver (`errors`), Broadcast tool, and Permissions Matrix (`admin_roles.html`).
- **Status:** `Partially Implemented` *(Critical security & mock gaps: `admin-api.php` lacks server-side auth verification; `admin_roles.html` has no backend persistence; `admin-api.php` `broadcast` only sends in-app notifications, not real SMS/Email).*

### C.12 Mobile Hybrid App & Native RTMP Streaming Module
- **Feature Name:** Capacitor Android & iOS Shell + Native Camera RTMP Overlay
- **Detailed Functionality:** `mobile-app/` wraps CricketDep via Capacitor 6 `server.url` (`capacitor.config.json`). Android includes `RtmpStreamerPlugin.java` (`@CapacitorPlugin(name="RtmpStreamer")`) using **RootEncoder 2.4.4** (`RtmpCamera2`, `OpenGlView`, `BitmapFilterRender`) that overlays `overlay.html?match_id=ID` inside an invisible hardware-accelerated `WebView` captured every `100ms` directly onto the RTMP video feed (`startStream`, `stopStream`, `switchCamera`).
- **Status:** `Partially Implemented` *(Android compiles & `.apk` verified in prior turn, but iOS Swift HaishinKit plugin does not exist yet, `mobile-app/src/rtmp-bridge.js` is never imported in web frontend UI, and `capacitor.config.json` still targets development `ngrok` URL with `allowMixedContent: true`).*

---

## D. Cricket Scoring System Details

Deep file-level verification of `app/run.js`, `app/wide_ball.js`, `app/no_ball.js`, `app/wicket.js`, `app/run_out.js`, `app/scoreboard.js`, `app/edit-scorecard.js`, `app/wagon-wheel.js`, and `play.html`:

| Scoring Mechanic | How It Is Actually Implemented in Code | Gaps / Edge Cases / Validation Bugs |
| :--- | :--- | :--- |
| **Runs (`0–7`)** | `regularRunsCount(x)` (`app/run.js`): Consumes `match.isFreeHit = false`, increments `teamScoreboard[track].runsFromBat += r`, `totalRunScored += r`, `ballsPlayed++`, batter `runScored`/`ballFaced`, bowler `ballBowled`/`runGiven`. (`0` increments batter `ballDotted` & bowler `dotGiven`). `play.html` keypad (`0,1,2,3,4,6`) + `setup.js` toggles `5` & `7` (`showHideRuns`). | **Implemented.** Triggers `openWagonWheelPopup` if `ww.dotBall` (0), `ww.singles` (1–3), or `ww.boundary` (4, 6) is enabled. |
| **Boundaries (`4` & `6`)** | `app/run.js#L71-L78`: Increments batter `fourHitted` / `sixHitted` and bowler `fourConsidered` / `sixConsidered`. `play.html` triggers border flashes & `navigator.vibrate` (`cric_vibration_settings` toggles for 4/6/W). | **Partial Bug:** In `app/no_ball.js#L82-L84`, if `runTaken == 4` or `6` off the bat (`runFrom == "bat"`), `runScored` increases, **but `fourHitted`, `sixHitted`, `fourConsidered`, and `sixConsidered` are NOT incremented**. |
| **Extras: Wide (`WD`)** | `wideBallModal()` / `wideAndRun()` / `wideAndWicket()` / `wideBallRunOutModal()` (`app/wide_ball.js`): Does **not** increment `ballsPlayed`, `ballFaced`, or `ballBowled`. Adds `1 + runTaken` to `totalRunScored`, `runsFromExtras`, and bowler `runGiven`. Increments `bowler.wideGiven++`. Pushes `"wd"`, `"Nwd"`, `"0wd W"`, or `"wide-runout"` to `curOver`. Supports stumping, hit wicket, and run-out off wide. | **Partial Bug:** Hardcodes `1` wide penalty run (`totalRunScored++`) instead of reading `match.rules.wideRuns` configured in Settings -> Match Rules (`play.html#L5909`). |
| **Extras: No-Ball (`NB`)** | `noBallModal()` / `noBall()` (`app/no_ball.js`): Sets `match.isFreeHit = true` if `match.rules?.freehit` is enabled. Does **not** increment `ballsPlayed` or `ballFaced` (note: ICC counts ball faced on NB, here `ballFaced` is not incremented). Adds `1` penalty to `runsFromExtras`, `totalRunScored`, bowler `runGiven`, and `noBallGiven++`. Extra `runTaken` credited either to `batter.runScored` (`bat`) or `runsFromExtras`. Supports run-out on NB (`isRunOut`). | **Bugs Found:** (1) Hardcodes `1` run instead of `match.rules.noBallRuns`. (2) Calls `loadScore()` mid-function (`L77`, `L105`) before run-out dismissal block completes. (3) Missing `currentPartnership` reset on NB run-out dismissal. (4) Missing `fourHitted`/`sixHitted` on NB bat boundaries. |
| **Extras: Bye (`B`) & Leg-Bye (`LB`)** | `byeCount()` & `legByeCount()` (`app/run.js#L130-L250`): Consumes `isFreeHit = false`, increments `ballsPlayed++`, `ballFaced++`, `bowler.ballBowled++`. Adds `runTaken` to `totalRunScored` and `runsFromExtras` (NOT batter `runScored`, NOT bowler `runGiven`). Pushes `Nb` or `Nlb` to `curOver`. Calls `overCompletionCheck()`. | **Implemented.** Properly excluded from ending a maiden over (`checkMaiden` in `app/scoreboard.js#L3108-L3114`). |
| **Penalty & Bonus Runs** | `addBonusRuns()` & `addPenaltyRuns()` (`play.html#L5952-L6017`): Adds runs directly to `teamScoreboard[track].totalRunScored` (plus `runsFromExtras` in `addPenaltyRuns`; commentary entry in `addBonusRuns`). Calls `pushUndoState()`. | **Partially Implemented:** No option to award penalty runs to the fielding team directly in 1st innings (only adds to current batting team); `addBonusRuns` does not increment `runsFromExtras`. |
| **Wickets** | `dismiss()`, `caughtOut()`, `stumpedOut()` (`app/wicket.js`): Supports Bowled, Caught, LBW, Stumped, Hit Wicket, Retired Hurt (note: `wicket.js` checks `isAllOut`, `showWicketCompleteModal`, `openPremiumBatsmanSheet`). Resets `currentPartnership`, pushes to `fallOfWickets`, logs commentary. | **Needs Verification / Edge Case:** Check if Free Hit guard prevents Bowled/Caught/LBW/Hit-Wicket dismissals on UI keypad vs `wicket.js` modal; `play.html` `OUT` button triggers `#wicket-selector-modal` regardless of `isFreeHit` unless UI disables options. |
| **Run-Outs** | Standalone `runOutModal()` / `runOut()` (`app/run_out.js`) + integrated in `wide_ball.js` (`wideBallRunOutModal`) and `no_ball.js` (`#isRunOut`). Lets scorer choose Striker vs Non-Striker out, runs completed before dismissal (`bat` or `extras`), fielder attribution, and which end the new batter takes (`#onWhichEnd_r`). Allowed on Free Hit (`run_out.js#L62`). | **Implemented** *(Minor gap: `run_out.js` does not reset `currentPartnership` when the new batsman is saved at `L165`, unlike `wicket.js#L263`).* |
| **Strike Rotation** | Auto-swaps `onStrikeBatsman` <-> `nonStrikeBatsman` on odd runs (`1, 3, 5, 7`) across legal runs, byes, leg-byes, wides (`runTaken % 2 === 1`), no-balls, and run-outs; auto-swaps at over end (`scoreboard.js#L3168`); plus manual `SWAP` button (`window.swapBatsmanStrike`). | **Implemented.** |
| **Over Completion & Maidens** | `overCompletionCheck()` (`app/scoreboard.js#L3128-L3210`): Fires when `ballsPlayed % 6 == 0 && ballsPlayed > 0` (also manual `OVER COMPLETE` trigger). Calls `checkMaiden()` (ignores byes/leg-byes/`W`; blocks if `wd`, `nb`, or bat runs > 0), increments `maidenGiven++`, swaps strike, clears `onStrikeBowler`, stores `pendingOverSummary`, opens `showOverCompleteModal()`, or `showSecondInningsModal()` if innings ended. | **Implemented** *(Bug/Note: Over length assumes `6` legal balls hardcoded via `% 6` even though `create_match_wizard.html` / `app/wizard.js#L173` exposes a `wiz-balls-input` (`ballsPerOver`) field!).* |
| **Bowler & Batter Changes** | Clearing `onStrikeBowler` at over end prompts `openPremiumBowlerSheet()` (excluding consecutive-over bowler). `BATTER` button opens `openReplaceBatterModal()` (`scoreboard.js#L3788-L3894`) to replace injured/retired/wrong striker or non-striker, optionally transferring current batter stats (`#rb-transfer-stats`). | **Implemented.** |
| **Innings Transition & Match Completion** | `getVerdict()` (`app/scoreboard.js#L48-L430`) evaluates all-out (`wicketFall + 1 == noOfPlayers`) or overs complete (`noOfOvers * 6 == ballsPlayed`) for 1st innings (`verdictFlag = 2`), shows `#second-innings-modal`, swaps batting/fielding teams, resets 2nd-innings player flags (`L290-L315`), and recalculates `noOfPlayers` for Team 2. In 2nd innings, compares against `effectiveParScore` (supports `revisedTarget` DLS), triggers `verdictFlag = 4`, hides `.score-counter`, opens `openMatchEndedBS()`, and auto-calls `api.php?action=finalize_match`. | **Implemented.** *(Note: `endInnings()` / `startNextInnings()` force `ballsPlayed = noOfOvers * 6` to trigger `getVerdict()` transition).* |
| **Scorecard, Commentary & Over Summaries** | Auto-syncs every ball (`syncMatchToDb`) via `POST api.php?action=save`. Commentary logs every ball + end-of-over summaries (`pushOverSummaryCommentary`). Viewer `scorecard.html` displays Batting, Bowling, Extras breakdown, FoW, Partnerships, Manhattan & Worm SVGs, Wagon Wheel, Live Stream, and Awards. | **Implemented.** |
| **Super Over System** | `play.html#L4456-L4486` & `L7526-L7810`: Isolated `_soState` modal supporting 2 wickets/6 legal balls per innings, 3rd batter replacement if 1st wicket falls before ball 6, `WD`/`NB`/`1B`/wickets/undo, auto-win check when chasing passes target, tie-again fallback, and DB persistence (`finalize_match` adjusts `draws - 1`, sets `wins`/`losses`, preserves original 1st/2nd innings player stats). | **Implemented.** |
| **Validation & Rules Settings** | Match Settings Sheet (`play.html#L4517-L4522` & `L5770-L6055`): `changeMatchOvers()`, `changeMatchRules()` (Free Hit toggle, Wide runs, No-Ball runs), `toggleDLS()` (2nd-innings revised target), `powerplaySettings()`, live Wagon Wheel & Vibration toggles, `shareMatch()`. | **Partially Implemented** (`wideRuns` & `noBallRuns` saved to `match.rules`, but ignored by `wide_ball.js` & `no_ball.js`; `ballsPerOver` ignored by `% 6` logic). |
| **Post-Match Ball-by-Ball Editor** | `app/edit-scorecard.js` + `api.php?action=edit_scorecard`: Only visible/permitted (`canEditScorecardMatch`) to match creator, primary/assistant scorer, tournament owner, or admin. Allows editing any ball's runs/extra/wicket/batter/bowler, recalculates scorecard, and **atomically adjusts career `users` stats using `(new - old)` deltas** on already-finalized matches. | **Implemented.** |

---

## E. User Roles & Permissions

Verified across `app/auth.php`, `app/api.php`, `app/admin-api.php`, `app/community-api.php`, `app/grounds-api.php`, `app/official-opportunities-api.php`, `app/cricket-roles-api.php`, `app/edit-scorecard.js`, and `firestore.rules`:

| Role / Actor | How Assigned | Verified Capabilities & Permissions | Enforcement Mechanism |
| :--- | :--- | :--- | :--- |
| **Guest / Unauthenticated Viewer** | No login (`$_SESSION['user_id']` unset) | View public live/completed matches (`live_feed`, `list`, `load`), public tournaments, leaderboards, public profiles, public grounds, read community feed | Enforced server-side via `requireAuthenticatedUser($pdo)` on mutations (`save`, `finalize_match`, `edit_scorecard`, community posts, bookings, etc.) |
| **Standard User / Player (`user` / `player`)** | Default on signup (`users.role`) | Create teams, create friendly matches (and score matches they created), join teams, post/vote/comment/DM in community, toggle availability, issue/accept opponent challenges, book grounds, review grounds & officials, apply to official gigs, delete own account | `$_SESSION['user_id']` ownership checks (`created_by`, `user_id`, `owner_id`) across `api.php`, `community-api.php`, `grounds-api.php` |
| **Match Scorer (`primary_scorer_id` / `assistant_scorer_ids`)** | Match creator by default, or transferred via QR/ID (`update_match_scorers`) | Score live match ball-by-ball, update YouTube `stream_url` (`update_match_stream`), transfer scoring rights (strict single-active scorer clears assistants on handover), edit scorecard (`edit_scorecard`) | Checked in `api.php` (`save`, `finalize_match`, `delete`, `edit_scorecard`, `update_match_stream`, `update_match_scorers`) & frontend `hasScoringPermission()` / `canEditScorecardMatch()` |
| **Cricket Official Profile (`scorer`, `umpire`, `commentator`)** | Submitted in `match_officials.html` -> `cricket_role_profiles` | Listed in Match Officials directory, rated/reviewed (`official_reviews`), assigned to matches (`umpire_user_id`), notified when "Officials Needed" gigs open | `cricket-roles-api.php` (defaults to `approved` per `db.php#L124`, manageable in Admin Approvals) |
| **Team Owner / Captain / Co-Admin** | `teams.owner_id`, `team_players.is_captain`, `is_vice_captain`, `role='admin'` | Approve/reject join requests, add/remove squad players, promote C/VC/Bench, edit/delete team, register team into tournaments, decide opponent challenges | `api.php` (`manage_team`, `edit_team`, `delete_team`, `toggle_team_admin`, `approve_join_request`) |
| **Ground Owner (`ground_listing_details.owner_user_id`)** | Set on ground register (`grounds-api.php?action=register`) or Admin edit | Update ground fee/services/photos/availability (`update`), view/approve/reject slot bookings (`bookings`, `booking_decision`) | Server session UID checked against `ground_listing_details.owner_user_id` (or admin role) |
| **Tournament Organizer (`tournaments.created_by`)** | Creator of tournament (plus `tournament_roles` table helpers) | Approve/reject teams, generate fixtures & playoffs, add/edit/delete fixtures, update specs/capacity, save awards, post announcements, score/edit any fixture in their tournament | `requireTournamentOwnerOrAdmin()` & `getTournamentRole()` & `canScoreTournamentFixture()` in `app/api.php` |
| **Admin / Super Admin (`admin`, `super_admin`)** | `users.role` set manually or via `app/auth-admin-setup.php` CLI | Bypass ownership restrictions across match/tournament/team/ground endpoints; log into `admin-login.html` with Password + MFA (`1234` localhost or phone MFA) | **CRITICAL GAP:** Checked properly inside `app/api.php`, **BUT NOT CHECKED on `app/admin-api.php` endpoints** (client-side localStorage check only!) |

---

## F. Database & API Architecture

### 1. Database Tables (MySQL PDO via `app/db.php` & On-Demand API DDL)
Verified `CREATE TABLE IF NOT EXISTS` statements across all PHP files (**50 unique tables**):

| Domain | Tables & Purpose | Source File(s) |
| :--- | :--- | :--- |
| **Users & Auth** | `users` (profile, `CD-P` identity derived from ID, career batting/bowling/wins/MVP/NRR, privacy, availability), `auth_credentials`, `auth_google`, `auth_tokens`, `auth_rate`, `auth_firebase` | `app/db.php`, `app/auth.php`, `app/auth-admin-setup.php` |
| **Connections & Badges** | `user_followers`, `player_badges` | `app/db.php`, `app/api.php` |
| **Matches & Scoring** | `matches` (`match_uuid`, `match_data` JSON, `team1`/`team2`, `stream_url`, `is_finalized`, `created_by`, `primary_scorer_id`, `assistant_scorer_ids`, `umpire_user_id`, `ground_id`, `tournament_id`, `series_id`, `views`), `live_match_viewers`, `entity_view_events`, `series` | `app/db.php`, `app/api.php` |
| **Teams & Rosters** | `teams` (`matches_played`, `wins`, `losses`, `draws`, `runs_scored`, `balls_faced`, `runs_conceded`, `balls_bowled`, `nrr`, `owner_id`, `ground_id`, `status`), `team_players` (`is_captain`, `is_vice_captain`, `status`, `role`), `team_join_requests` | `app/db.php` |
| **Tournaments** | `tournaments`, `tournament_teams` (`group_name`, `status`), `tournament_roles`, `tournament_awards`, `tournament_announcements` | `app/db.php`, `app/api.php` |
| **Officials & Gigs** | `cricket_role_profiles`, `official_reviews`, `official_opportunities`, `official_opportunity_applications` | `app/db.php`, `app/api.php`, `app/official-opportunities-api.php` |
| **Community & Scouting** | `community_posts`, `community_votes`, `community_likes`, `community_comments`, `community_messages`, `community_highlight_likes`, `community_highlight_comments`, `opponent_challenges`, `opponent_challenge_requests`, `scouting_shortlists` | `app/community-api.php`, `app/db.php` |
| **Grounds & Venues** | `grounds`, `ground_listing_details`, `ground_media`, `ground_reviews`, `ground_review_photos`, `ground_bookings`, `venues` (legacy table synced on ground create) | `app/db.php`, `app/grounds-api.php` |
| **Notifications & Admin** | `user_notifications` (`meta_json`), `user_notification_settings`, `admin_notifications`, `announcements`, `banners`, `reports`, `activity_logs`, `system_settings`, `errors` | `app/notify-helper.php`, `app/db.php`, `app/admin-api.php` |

### 2. Backend PHP Endpoints Inventory
- **`app/api.php` (`102` `case` routes):**
  - *Roles & Gigs (`11` delegated):* `list_cricket_roles`, `search_cricket_roles`, `submit_cricket_role`, `pending_cricket_roles`, `review_cricket_role`, `list_official_opportunities`, `create_official_opportunity`, `apply_official_opportunity`, `get_opportunity_applications`, `decide_official_application`, `close_official_opportunity`.
  - *Notifications (`5` delegated):* `notification_list`, `notification_read`, `notification_dismiss`, `notification_settings_get`, `notification_settings_save`.
  - *Auth/Session (`6`):* `session_check`, `logout`, `send_otp`, `create_player`, `verify_otp`, `register`.
  - *Matches, Scoring, Streaming & Analytics (`16`):* `live_feed`, `list`, `get_player_matches`, `save`, `get_team_logos`, `my_streamable_matches`, `update_match_stream`, `load`, `finalize_match`, `delete`, `log_client_error`, `ping_match_viewer`, `track_entity_view`, `edit_scorecard`, `get_match_scorers`, `update_match_scorers`.
  - *Players & Leaderboards (`14`):* `get_player_profile`, `get_player_connections`, `get_top_performers`, `toggle_follow`, `get_follow_status`, `delete_account`, `update_player_profile`, `update_player_cricket`, `update_player_media`, `update_player_privacy`, `list_leaderboard`, `compare_players`, `list_all_players`, `get_players_quick_stats`.
  - *Teams & Rosters (`21`):* `list_teams`, `list_team_rankings`, `create_player_team`, `add_player_manual`, `get_team_squad`, `verify_otp_and_link`, `create_guest_player`, `add_team_player`, `search_player_by_mobile`, `get_pending_requests`, `request_join_team`, `approve_join_request`, `reject_join_request`, `remove_team_player`, `toggle_team_captain`, `toggle_team_vice_captain`, `toggle_team_bench`, `get_team_details`, `edit_team`, `delete_team`, `toggle_team_admin`.
  - *Tournaments & Fixtures (`20`):* `tournament_dashboard_stats`, `list_tournaments`, `get_tournament_details`, `get_organizer_portfolio`, `create_tournament_client`, `create_tournament_full`, `update_tournament_specs`, `update_tournament_status_stage`, `update_tournament_capacity`, `save_tournament_draft`, `manage_tournament_team`, `generate_tournament_fixtures`, `update_fixture`, `add_tournament_fixture`, `edit_tournament_fixture`, `delete_tournament_fixture`, `delete_tournament`, `generate_playoffs`, `save_tournament_awards`, `add_tournament_announcement`.
  - *Search, Series, Grounds, Officials & Support (`9`):* `global_search`, `get_series_details`, `search_grounds`, `get_ground`, `get_ground_matches`, `create_ground`, `get_official_profile`, `submit_official_review`, `help_contact_config`.
- **`app/admin-api.php` (`42` `case` routes):** `dashboard_stats`, `list_users`, `update_user`, `edit_user_full`, `delete_user`, `list_teams`, `update_team`, `edit_team`, `delete_team`, `list_matches`, `update_match`, `edit_match_full`, `delete_match`, `list_tournaments`, `create_tournament`, `update_tournament`, `edit_tournament`, `delete_tournament`, `list_venues`, `list_venue_owners`, `create_venue`, `edit_venue`, `delete_venue`, `list_announcements`, `create_announcement`, `list_banners`, `create_banner`, `delete_banner`, `list_reports`, `update_report`, `list_settings`, `save_settings`, `list_logs`, `broadcast`, `list_pending_approvals`, `approve_item`, `reject_item`, `list_errors`, `resolve_error`, `list_admin_notifications`, `mark_admin_notifications_read`, `global_search`.
- **`app/auth.php` (`18` action branches):** `current_user`, `google_start`, `google_callback`, `consume`, `firebase_session`, `password_login`, `mfa_send`, `mfa_verify`, `admin_demo_send_otp`, `admin_demo_verify_otp`, `password_signup`, `link_password`, `forgot_password`, `send_otp`, `verify_phone`, `verify_otp`, `verify_otp_and_link`, `register`.
- **`app/community-api.php` (`26` actions):** `feed`, `comments`, `highlights`, `highlight_comments`, `opponents`, `scouting`, `create`, `delete_post`, `toggle_like`, `comment`, `delete_comment`, `vote`, `conversations`, `users`, `messages`, `message`, `highlight_like`, `highlight_comment`, `highlight_comment_delete`, `save_availability`, `opponent_create`, `opponent_request`, `opponent_decide`, `opponent_close`, `scout_shortlist`, `scout_invite`.
- **`app/grounds-api.php` (`10` actions):** `list`, `owners`, `detail`, `register`, `update`, `review`, `bookings`, `my_bookings`, `book`, `booking_decision`.
- **`app/cricket-roles-api.php` (`5` workflows):** `list_cricket_roles`, `pending_cricket_roles`, `submit_cricket_role`, `search_cricket_roles`, `review_cricket_role` (fallback branch).
- **`app/official-opportunities-api.php` (`6` actions):** `list_official_opportunities`, `create_official_opportunity`, `apply_official_opportunity`, `get_opportunity_applications`, `decide_official_application`, `close_official_opportunity`.

---

## G. UI/UX Features

Verified across `index.html`, `play.html`, `scorecard.html`, `community.html`, `notifications.html`, `app/route.js`, `app/badges-dna.js`, and `app/wagon-wheel.js`:
1. **Responsive Mobile-First SPA Shell:** Fixed top header + slide-out navigation drawer (`toggleGlobalSidebar`) + fixed 5-tab bottom navigation bar (`Home`, `Matches`, `Tournaments`, `My Stats`, `Profile`). Automatically hides chrome on immersive screens (`play.html`, `create_match_wizard.html`, `login.html`, `overlay.html`, `history.html`).
2. **Global Pull-to-Refresh (`initGlobalPullToRefresh` in `app/route.js#L15553`):** Shows animated floating `#cd-ptr-pill` (`Pull to refresh` -> `Release to refresh` -> `Refreshing...`) on vertical pull at top of page, intentionally disabled on `play.html`, inside open modals/drawers, and on inner horizontal tracks (`.hl-thumb-track`).
3. **Scoped Horizontal Tab Swiping (`initGlobalTabSwipe` in `app/route.js#L15467`):** Thumb left/right swipe switches sub-tabs inside Profile, Tournament View, Scorecard, Community, Officials, and Admin pages—explicitly ignoring `play.html`, `#mp` (Matches page), scrollable horizontal strips (`.badge-dock-strip`, `#profile-badges-container`, `.mpf-controls`, `.table-responsive`, `.carousel`), and bottom footer nav to prevent accidental navigation.
4. **Live Match Visual & Haptic Effects:** Full-screen boundary/wicket feedback pulses in `play.html` + viewer sync FX in `scorecard.html` + configurable `navigator.vibrate()` toggles (`4`, `6`, `Wicket`) saved to `cric_vibration_settings` (`play.html#L5790-L5818`).
5. **Custom SVG Telemetry & Charts (Zero External Chart Library):**
   - `app/wagon-wheel.js`: 8-zone SVG cricket field with interactive click-to-record shot popup and career/team strong-zone breakdown.
   - `scorecard.html`: Responsive SVG Manhattan bar chart and cumulative Worm dual-line chart with wicket dots.
   - `app/badges-dna.js`: Hexagonal CSS `clip-path` milestone badges (`Century Club`, `5W Star`, `MVP Star`, `Boundary Machine`) and Player DNA cards.
6. **Clean Notification Inbox & Preference Drill-Down UI:** `notifications.html` + `app/badges-dna.js#L1546+` renders CricketDep dark-green themed card groups (`Notifications settings` -> category checklist -> `Apply`) matching modern mobile UX conventions.
7. **Offline Mode & Sync Indicator:** `updateOfflineSyncBadge` (`app/route.js#L14987`) persists unsynced live ball states in `localStorage["_pendingMatchSync"]` with an automatic `window.addEventListener("online")` retry listener.

---

## H. Historical Development (Verified Codebase Evidence)

> **Git Repository Note:** `git` in `c:\xampp\htdocs\cricketdep` currently has **0 commits** (all project files untracked), so chronological reconstruction below is based strictly on **verified in-repo documentation (`CRICKETDEP_BACKEND_AUTH_FIX_REPORT.md`, `app/AUTH_SETUP.md`), DB schema migration blocks (`app/db.php`), utility scripts, and explicit `BUG-*` / `LEGACY` markers** — zero fabricated history.

| Stage / Artifact | Evidence Found in Workspace | Observed Changes / Evolution |
| :--- | :--- | :--- |
| **Origin ("Noobs Cricboard")** | `about.html`, `details.html`, `manual.html` | Original static client-side cricket scoreboard prototype with `localStorage` scoring (`run.js`, `wicket.js`, `wide_ball.js`, `no_ball.js`, `run_out.js`, `setup.js`) and legacy `lineup_0.html` / `lineup_1.html` / `toss.html` / `openers.html` pages. |
| **Backend & Schema Evolution** | `app/db.php#L803` (`dbSchemaVersion = '20261224_3'`) + inline `ALTER TABLE` blocks | Iterative schema additions: `stream_url`, `umpire_user_id`, `ground_id`, `series_id`, `match_uuid`, `is_finalized`, `created_by`, `primary_scorer_id`, `assistant_scorer_ids`; converted legacy `finalized` status matches to `completed` (`db.php#L750`); converted `cricket_role_profiles` ENUM to `('scorer','umpire','commentator')` (`db.php#L120`). |
| **Ecosystem Security Overhaul (2026-12-05)** | `CRICKETDEP_BACKEND_AUTH_FIX_REPORT.md`, `app/badges-dna.js` | Switched from strict admin-only creation to Open Ecosystem permissions (any signed-in user can create teams/tournaments/matches/grounds) while adding server-side session & ownership enforcement (`requireAuthenticatedUser`, `requireTournamentOwnerOrAdmin`) in `api.php` and `canEditScorecardMatch()` fail-closed checks. |
| **Firebase + Demo OTP Auth Migration** | `app/auth.php`, `app/firebase-auth.js`, `app/AUTH_SETUP.md`, `firestore.rules`, `login.html#L431` | Added Firebase Auth (`planning-with-ai-505ef`), Google OAuth bridge, strict Firestore rules (`users_private` vs `users_public`), password migration flow (`migrateLegacyEmailAccount`), Admin MFA, plus local/ngrok Demo Mobile OTP (`123456`) fallback because Firebase Phone provider is disabled in `firebase.json`. |
| **Tracked Bug Fixes (`BUG-*` Markers)** | `wide_ball.js#L33,L41`, `api.php#L2670,L2870`, `wicket.js#L79,L104`, `db.php#L766` | Fixed strike rotation on wide odd extra runs (`BUG-011`); changed `"0wd"` chip display to `"wd"` (`BUG-012`); fixed `bat_matches` incrementing when player didn't bat (`BUG-014`); added match delete authorization (`BUG-015`); moved `pushUndoState` inside wicket confirm callbacks (`BUG-017`); added one-time demo seed cleanup guard (`BUG-019`). |
| **Recent Feature Additions (UI, Broadcast & Mobile)** | `community.html` (opponents/scouting), `notifications.html`, `overlay.html`, `mobile-app/`, `cleanup.js` | Added Scouting/Recruitment (`CD-PXXXX`), Find Opponents challenges, 12-setting Notification Preferences, `overlay.html` live broadcast ticker, global swipe/pull-to-refresh (`route.js#L15467+`), `cleanup.js` script to remove duplicate `openTournamentLeaderboardModal` injections, and Capacitor 6 mobile scaffold (`mobile-app/`). |

---

## I. Incomplete Features

| Feature | Current State | Missing Pieces | Affected Files |
| :--- | :--- | :--- | :--- |
| **1. Capacitor Native Live Streaming (End-to-End & iOS)** | `RtmpStreamerPlugin.java` compiles on Android and `src/rtmp-bridge.js` defines JS wrappers | 1. **iOS `RtmpStreamer` plugin (`HaishinKit`) is missing** (`mobile-app/ios/` has only template `AppDelegate.swift`).<br>2. **`src/rtmp-bridge.js` is NOT imported or wired** into `play.html` (`openGoLiveModal`), `index.html`, or `app/route.js`.<br>3. `capacitor.config.json` uses temp `ngrok` URL (`allowMixedContent: true`) instead of production domain. | `mobile-app/capacitor.config.json`, `mobile-app/src/rtmp-bridge.js`, `mobile-app/ios/App/App/AppDelegate.swift`, `play.html` |
| **2. Admin Role Permissions Matrix** | UI table with checkboxes exists (`admin_roles.html`) | `initAdminRoles()` in `admin-route.js#L1468` is an **empty function**; Save button only shows a static `alert('Access roles updated in local system configuration matrix.')` with zero DB persistence or enforcement. | `admin_roles.html`, `app/admin-route.js#L1468` |
| **3. Admin Broadcast (SMS / Email)** | Dropdown lets admin pick `SMS` or `Email` (`admin_broadcast.html`) | `admin-api.php?action=broadcast` (`L549-L568`) **never sends SMS or Email**—it only writes an activity log and pushes an in-app notification to up to `250` active users. | `admin_broadcast.html`, `app/admin-api.php#L549-L568` |
| **4. Configurable Wide / No-Ball Runs & Balls-per-Over** | UI inputs exist in Wizard (`wiz-balls-input`) and Match Settings (`mr-wide-runs`, `mr-noball-runs`) | `wide_ball.js` & `no_ball.js` hardcode `+1` penalty run; `scoreboard.js` hardcodes `% 6` overs logic. | `app/wide_ball.js`, `app/no_ball.js`, `app/scoreboard.js#L3128` |
| **5. Series Management Frontend** | Backend has `series` DB table, `series_id` on `matches`, and `api.php?action=get_series_details` (`L7224`) | `series_view.html` (`39` lines) has no JS loader or navigation link anywhere in the SPA. | `series_view.html`, `app/api.php#L7224` |
| **6. Dedicated Search Page** | Global Search modal in `badges-dna.js` works independently | `search.html` (`35` lines) calls `switchSearchTab(...)`, which is undefined everywhere in JS. | `search.html` |
| **7. Firebase Phone SMS OTP** | `login.html` + `firebase-auth.js` contain Phone Auth code | `firebase.json` lacks Phone provider enabled (`providers` only lists `anonymous`, `emailPassword`, `googleSignIn`), falling back to local/ngrok Demo OTP or WhatsApp OTP. | `firebase.json`, `login.html`, `app/AUTH_SETUP.md` |

---

## J. Known Bugs & Limitations

| Severity | Finding | Exact Location & Evidence | Impact |
| :--- | :--- | :--- | :--- |
| **CRITICAL (Security)** | **Zero Server-Side Auth on All 42 Admin API Endpoints** | `app/admin-api.php#L1-L39` (includes `db.php`, runs `switch ($action)` with NO `$_SESSION['user_id']`, role, or MFA check). `logAdminAction` hardcodes `user_id = 2`! | Any unauthenticated HTTP client can list/edit/delete all users, matches, teams, tournaments, venues, settings, and reports directly via `app/admin-api.php?action=...`. Client-side guard in `admin.html` (`localStorage.getItem("admin_user")`) can be bypassed completely. |
| **High (Stats Bug)** | **No-Ball Boundaries Missing 4s/6s Counters & Mid-Ball Sync** | `app/no_ball.js#L77,#L82-L84,#L105` | When a batter hits a `4` or `6` off a No-Ball, `runScored` increases, but `fourHitted`/`sixHitted` (and bowler `fourConsidered`/`sixConsidered`) are NOT incremented. Also triggers `loadScore()` -> `syncMatchToDb()` mid-function before run-out state is recorded, and misses resetting `currentPartnership` on NB run-out. |
| **High (Code Quality)** | **Duplicate Global Control Definitions Overwrite Preceding Ones** | `app/scoreboard.js#L3613-L3787` duplicated verbatim at `L3896-L4069` | `closeSettingsBS`, `showConfirmModal`, `endInnings`, `startNextInnings`, `endMatch`, and `abandonMatch` are defined twice back-to-back in `scoreboard.js` (also `closeSettingsBS` exists in `play.html#L5836`), risking maintenance drift and confusion. Additionally, `wide_ball.js#L300-L309` assigns the `window.wideBall*` exports twice. |
| **Medium (Scoring Rule)** | **`match.rules.wideRuns` & `noBallRuns` Ignored** | `play.html#L5905-L5911` saves custom values; `app/wide_ball.js#L29`, `app/no_ball.js#L69` | Even if a scorer sets Wide or No-Ball = 2 runs in Match Rules, live scoring always awards 1 extra run. |
| **Medium (Scoring Edge)** | **Free Hit Guard & Run-Out Partnership Reset** | `app/run_out.js#L165`, `play.html#L1530` | `runOut()` doesn't reset `currentPartnership` upon new batter arrival (`wicket.js#L263` does). Additionally, Free Hit restriction relies on scorer discipline inside `#wicket-selector-modal` rather than blocking non-runout dismissals at handler level (`dismiss()` in `wicket.js`). |
| **Low (UX / Config)** | **Penalty Runs vs Fielding Team / Bonus Runs Extras** | `play.html#L5952-L6017` | `addPenaltyRuns()` only awards penalty runs to the *currently batting* team (`match.batting`), not fielding-team penalties, and `addBonusRuns()` doesn't add to `runsFromExtras`. |
| **Low (Sync / Hosting)** | **No Database Auto-Backup / Single-Host XAMPP Dependency** | `mobile-app/capacitor.config.json`, `run.bat`, `mobile-cloud-link.bat` | Root folder contains large raw SQL dumps (`backup_matches_tournaments.sql` `3.6 MB`, `cricketdep_pre_test_backup.sql` `13.2 MB`) and dev `ngrok` URL hardcoded in Capacitor config. |

---

## K. Features That Exist in Code but Are Not Accessible (Unreachable / Orphaned / Dead)

Verified via workspace-wide `Select-String` reference checks across all `.html`, `app/*.js`, and `app/*.php` files:

| File / Symbol | Size / Line Ref | Reference Check Result | Explanation |
| :--- | :--- | :--- | :--- |
| **`contact.html`** | `0` bytes | `0` references | Completely empty placeholder file. (Actual support contact uses `help_center.html` + `api.php?action=help_contact_config`). |
| **`about.html`** | `19` lines | `0` references | Legacy "Noobs Cricboard" about snippet; unused in navigation or SPA. |
| **`manual.html`** | `5` lines | `0` references | Minimal 5-line placeholder snippet from early prototype; unused. |
| **`details.html`** | `68` lines | `0` references | Legacy hardcoded match card preview ("World Cup Final - Bangladesh vs Australia at Melbourne Cricket Ground"); unused. |
| **`card-design-preview.html`** | `487` lines | `0` references | Internal UI design sandbox file left in root. |
| **`icons-gallery.html`** | `109` lines | `0` references | Internal Font Awesome / SVG icon showcase left in root. |
| **`search.html`** | `35` lines | `1` ref (`route.js#L286` in `pagesWithOwnHeader` array only) | Never loaded via `view('search.html')`; calls non-existent `switchSearchTab()`. Replaced by `app/badges-dna.js` header search modal. |
| **`series_view.html` + `api.php?action=get_series_details`** | `39` lines / `api.php#L7224` | `series_view.html`: `1` ref (`route.js#L286`); `get_series_details`: `0` JS callers | Backend endpoint and HTML shell exist, `series` table has seed data (`db.php#L665`), but zero UI buttons/routes open `series_view.html`. |
| **`openAdminEditMode()`** | `play.html#L7096` | Fallback only (`play.html#L4523`) | Superseded by `app/edit-scorecard.js` (`window.openEditScorecard`), only runs if `edit-scorecard.js` fails to load. |
| **`copy_images.php` / `check_matches.php` / `fix_owner_status.php` / `cleanup.js`** | Root scripts | Standalone CLI/one-off scripts | `check_matches.php` is `0` bytes; `copy_images.php` references a hardcoded local IDE brain path (`2ab6d57a-...`); `fix_owner_status.php` & `cleanup.js` are one-time maintenance scripts. |
| **`mobile-app/src/rtmp-bridge.js`** | `28` lines | `0` imports in web app (only references `overlay.html`) | Native Capacitor JS bridge created in `mobile-app/`, never bundled or called by `index.html`, `play.html`, or `app/route.js`. |

---

## L. Final Master Feature Checklist

| # | Module | Feature | Implementation Status | Key Verification Notes |
| :---: | :--- | :--- | :---: | :--- |
| 1 | Auth | Email/Password Sign-Up & Sign-In (`login.html` + `auth.php`) | **Implemented** | Firebase + PHP session sync + legacy password migration |
| 2 | Auth | Google Sign-In & OAuth Callback | **Implemented** | `firebase-auth.js` + `google-callback.php` |
| 3 | Auth | Firebase SMS Phone OTP | **Not Implemented** | Phone provider off in `firebase.json`; replaced by Demo/WhatsApp OTP |
| 4 | Auth | Demo Mobile OTP (`123456`) & WhatsApp OTP | **Implemented** | Demo OTP restricted to localhost/ngrok (`auth.php` + `login.html#L431`) |
| 5 | Auth | Forgot Password & Email Verification | **Implemented** | Tokenized flow in `auth.php` |
| 6 | Auth | Guest Profile Claim via OTP (`verify_otp_and_link`) | **Implemented** | Transfers guest stats in `team_players`/`matches` to real user ID |
| 7 | Auth | Admin Login + MFA (`admin-login.html`) | **Implemented** | Enforces Admin/Super-Admin + MFA code (`1234` localhost) |
| 8 | Security | Firestore Security Rules (`firestore.rules`) | **Implemented** | Private vs Public split; default deny |
| 9 | Security | Core User/Match/Tournament Ownership Checks (`api.php`) | **Implemented** | `requireAuthenticatedUser` & `requireTournamentOwnerOrAdmin` |
| 10 | Security | Server-Side Auth on Admin API (`app/admin-api.php`) | **Not Implemented** | **Missing!** No session/role check in `admin-api.php` |
| 11 | Profile | Unique Player Cricket ID (`CD-PXXXX`) | **Implemented** | Auto-generated/searchable in Community, Leaderboard, Admin & Scorer handover |
| 12 | Profile | Career Stats (Bat, Bowl, SR, Econ, MVP, Win%) | **Implemented** | Updated atomically inside `finalize_match` transaction |
| 13 | Profile | Player DNA Tags & Recent Form Chips | **Implemented** | Computed in `badges-dna.js`; last 10 innings from `get_player_matches` |
| 14 | Profile | 20 Match & Milestone Hex Badges | **Implemented** | Stored in `player_badges` (`evaluateAndStoreMatchAwards`) |
| 15 | Profile | Follow System, Privacy Toggles & Self-Delete | **Implemented** | `user_followers`, `privacy_profile`/`privacy_stats`, `delete_account` |
| 16 | Profile | Player Comparison (`compare_players`) | **Implemented** | Available in `profile.html` Compare tab |
| 17 | Teams | Team CRUD (`CD-TMXXXX`), C/VC/Bench, Co-Admin & CSV Export | **Implemented** | `teams.html`, `team_view.html`, `exportTeamRosterCSV()` |
| 18 | Teams | Join Requests & QR Enrollment | **Implemented** | `team_join_requests` + `approve_join_request`/`reject_join_request` |
| 19 | Setup | 7-Step Match Creation Wizard + Draft Auto-Save | **Implemented** | Step 4 deprecated into Command Center rules |
| 20 | Setup | Toss & Openers Flow (`toss.html`, `openers.html`) | **Implemented** | Initializes batter/bowler tracking & `curOver` |
| 21 | Scoring | Ball-by-Ball Runs (`0–7`), Boundaries (`4`/`6`), Dot Balls | **Implemented** | Instant UI + haptic/border FX |
| 22 | Scoring | Extras (Wide, No-Ball, Bye, Leg-Bye) | **Implemented** | NB misses boundary 4/6 counters; ignores custom penalty values |
| 23 | Scoring | Configurable Wide/NB Penalty Runs (`match.rules`) | **Partially Implemented** | UI saves rules, but `wide_ball.js`/`no_ball.js` hardcode `+1` |
| 24 | Scoring | Custom Balls-Per-Over (`wiz-balls-input`) | **Partially Implemented** | Wizard saves value, but `scoreboard.js` hardcodes `% 6` |
| 25 | Scoring | Wickets (Bowled, Caught, LBW, Stumped, Hit Wicket, Run-Out) | **Implemented** | Interactive modals + partnership/FoW logging |
| 26 | Scoring | Free Hit Indicator & Rule | **Implemented** | `match.isFreeHit` persisted & shown; UI relies on scorer for dismissal type |
| 27 | Scoring | Strike Rotation, Manual Swap & Replace Batter | **Implemented** | `swapBatsmanStrike()`, `openReplaceBatterModal()` |
| 28 | Scoring | Over Completion, Maidens & Bowler Picker Sheet | **Implemented** | `checkMaiden()`, `showOverCompleteModal()`, `openPremiumBowlerSheet()` |
| 29 | Scoring | 10-Step Full State Undo (`matchUndoStack`) | **Implemented** | LocalStorage quota-safe stack trimming |
| 30 | Scoring | Offline Match Scoring & Auto Re-Sync | **Implemented** | `_pendingMatchSync` + `online` listener + badge |
| 31 | Scoring | DLS / VJD Revised Target, Change Overs, Powerplay, Bonus/Penalty | **Implemented** | `play.html` Settings sheet |
| 32 | Scoring | Innings Break, Auto-Result, End Match & Abandon Match | **Implemented** | `getVerdict()`, `endInnings()`, `endMatch()`, `abandonMatch()` |
| 33 | Scoring | Super Over System (Full Flow + Tie-Break DB Commit) | **Implemented** | `scoreSuperOverBall()` + `finalize_match` Super Over resolution |
| 34 | Scoring | Single-Active Scorer Transfer via QR/ID/Mobile | **Implemented** | `update_match_scorers` + handover notifications |
| 35 | Scoring | Post-Match / Live Ball-by-Ball Scorecard Editor | **Implemented** | `edit-scorecard.js` + `edit_scorecard` career delta recalc |
| 36 | Analytics | Interactive & Career SVG Wagon Wheel | **Implemented** | `wagon-wheel.js` (boundary/singles/dot toggles) |
| 37 | Analytics | Manhattan & Worm SVG Charts, Partnerships, Live MVP | **Implemented** | `scorecard.html` + `scoreboard.js` |
| 38 | Streaming | YouTube Live URL Link, Embed Player & Viewer Counter | **Implemented** | `scorecard.html`, `ping_match_viewer`, `track_entity_view` |
| 39 | Streaming | OBS / PRISM Live Transparent Score Overlay (`overlay.html`) | **Implemented** | Real-time polling with animated 4/6/W flashes |
| 40 | Mobile App | Capacitor Android Build + RootEncoder `RtmpStreamerPlugin` | **Partially Implemented** | Java plugin built; `rtmp-bridge.js` not wired into web UI; dev `ngrok` URL |
| 41 | Mobile App | Capacitor iOS Build + HaishinKit Native RTMP Plugin | **Partially Implemented** | Xcode shell exists (`Info.plist` perms); Swift RTMP plugin **Not Implemented** |
| 42 | Tournaments | 4-Step Tournament Creation & Explore Hub | **Implemented** | Public/Private privacy, ball/format filters, organizer portfolio |
| 43 | Tournaments | Points Table + NRR + CSV/PDF Export | **Implemented** | `exportPointsTableCSV`, `exportTournamentSummaryPDF` |
| 44 | Tournaments | Auto Fixtures (Berger / Group / Knockout) & Playoffs | **Implemented** | `generate_tournament_fixtures`, `generate_playoffs`, `advanceTournamentProgression` |
| 45 | Tournaments | Tournament Awards, Announcements & QR Invite | **Implemented** | `save_tournament_awards`, `add_tournament_announcement` |
| 46 | Series | Series Detail View (`series_view.html` + `get_series_details`) | **Partially Implemented** | Backend API & HTML file exist, **no UI route/caller** |
| 47 | Community | Social Feed, Polls, Highlights, Likes & Comments | **Implemented** | `community.html` + `community-api.php` |
| 48 | Community | Player Availability, Find Opponents & Scouting/Recruitment | **Implemented** | `CD-P` search, shortlists, match challenges, recruit invites |
| 49 | Community | Direct 1-to-1 Messaging (`community_messages`) | **Implemented** | Conversation list + unread notifications |
| 50 | Grounds | Ground Directory, Autocomplete, Reviews & Slot Bookings | **Implemented** | `grounds-api.php` + `ground-search.js` + owner approvals |
| 51 | Officials | Official Profiles (`scorer`, `umpire`, `commentator`) & Gigs | **Implemented** | `match_officials.html` + `cricket-roles-api.php` + `official-opportunities-api.php` |
| 52 | Notifications | Bell Inbox (`notifications.html`) & 12-Toggle Preferences | **Implemented** | Honored server-side by `notify-helper.php` |
| 53 | Search | Global Header Search Modal (`global_search`) | **Implemented** | `badges-dna.js` (note: standalone `search.html` is a dead stub) |
| 54 | Leaderboards | Player & Team Rankings (`runs`, `wickets`, `mvp`, `sr`, `econ`, etc.) | **Implemented** | `list_leaderboard`, `list_team_rankings` with city/year/ball filters |
| 55 | UX / Mobile | Global Pull-to-Refresh & Scoped Sub-Tab Swipe | **Implemented** | `route.js#L15467-L15657` |
| 56 | Admin | Dashboard, User/Team/Match/Tournament/Venue CRUD, Reports, Approvals | **Implemented** *(Unauthenticated API)* | Works in UI via `admin-route.js`, requires urgent auth fix on `admin-api.php` |
| 57 | Admin | Role Permissions Matrix (`admin_roles.html`) | **Not Implemented** | Alert stub only (`initAdminRoles` empty) |
| 58 | Admin | SMS / Email Broadcast (`admin_broadcast.html`) | **Partially Implemented** | Sends in-app `user_notifications` only, no real SMS/Email gateway |
| 59 | Admin | Client JS Error Tracking (`errors` table) | **Implemented** | `index.html#L463` -> `api.php?action=log_client_error` -> `admin_errors.html` |
| 60 | Legacy / Dead | Static/Dev HTML files (`about`, `contact`, `details`, `manual`, `card-design-preview`, `icons-gallery`) | **Not Implemented** | Orphaned/empty/sandbox files with `0` active links |

---
*End of CricketDep Complete Application Feature Audit (Read-Only Analysis).*
