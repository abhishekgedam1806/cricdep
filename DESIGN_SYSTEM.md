# CricDep UI reference

Use the section names below in a bug report. Give the screen, component, current behaviour, expected behaviour and device width. Include a screenshot if possible.

> Home → Featured Teams → thumbnail. On a 360px screen the logo overlaps the name. Keep the name underneath. Preserve team selection.

## Shared decisions

Edit the first :root in assets/style.css for existing palette, spacing and type. Search for “CricDep shared UI” for accent, motion and component tokens. index.html loads this sheet and the app scripts. Increment the relevant asset version when releasing. The mobile shell is centred up to 500px. Keep 12px side gutters on narrow devices and 16px otherwise. Use 4, 8, 12, 16 and 24px spacing.

| Purpose | Value | Token |
|---|---|---|
| Primary actions, success, wins | #006745 | --cric-brand-primary |
| Primary hover | #004B35 | --cric-brand-primary-hover |
| Selected app navigation, create, discovery links | #BD1134 | --cric-accent |
| Text and scores | #111E35 | --cric-text-primary |
| Supporting text | #475569 | --cric-text-supporting |
| Live, loss, destructive | #B91C1C | --cric-danger-text |
| Canvas, cards, borders | #F5F7FA / #FFFFFF / #DCE3EC | --cric-bg / --cric-surface / --cric-border |

Use Ubuntu Sans with system fallbacks. Screen title 24/32, section 18/24, card 16/22, body 14/20, metadata 12/16 and KPI 22/28. Use 400 for copy, 600 for labels and 700 for scores. Keep the compact live competition title at 12px. Use tabular numerals. Keep Font Awesome icons on their own font. Pair colour with text, arrows or an icon.

## Navigation and movement

- Shell → Header and Footer in index.html. Menu, search, alerts. Home, Matches, Create, My Stats, Profile. Active icon, text and indicator share the accent. Keep safe-area padding. Team and scoring screens have their own control bars.
- Home → Hero in home.html and bindCricBanner in app/route.js. Five seconds between slides. Pause on hover, focus, hidden document and reduced motion. Manual swipe or dot selection stops rotation. Swipe threshold 40px with horizontal intent. Fade 220ms.
- Home → Featured Players / Featured Teams. renderHomeFeatured and bindFeaturedRail. Cards use 42% width with a 142px floor, 12px gaps and native horizontal snap. Mouse drag starts after 6px. Keyboard arrows, Home and End move focus. Keep normal page scrolling vertical.
- Match rails keep their existing controls and full-card snapping. Do not attach a second drag handler. Hover and focus feedback should take 140ms. Respect reduced motion. Use 44px touch targets, visible focus and 14px cards with one subtle shadow.

## Screen map

| Section | Source or search key | Placement and checks |
|---|---|---|
| Home → Quick actions / Live contacts | home.html, home-live-matches-container | Banner first, shortcuts, live contacts, featured players. Preserve resume and scorecard actions. |
| Home → Recent / Upcoming / Promotions | home-recent-list, home-upcoming-list, cd-promotions | After players and before featured teams. Keep dates, scores and next action visible. |
| Home → Community / Performers / Standout | home-community-list, top-performers-container, home-highlights-list | Below teams. Keep posts separate from performance cards. |
| Home → Nearby grounds / Official opportunities | home-grounds-list, home-opportunities-list | Discovery at end. Preserve GPS, map and apply actions. |
| Team → Identity | team_view.html, club-head, teamCoverPaint | Cover, logo, share, QR, follow, team ID and location. Check owner and viewer separately. |
| Team → Members / Matches / Stats | squad-pane, history-pane, stats-pane | Roster, scorecards, then summary and records. Player photos for individuals, logo for totals. |
| Team → Leaderboard / Compare | clubBoard, teamCompareModal, tcPick | Preserve ranks, movement, filters, search, swap and scorecard links. |
| Team → Settings | teamSettingsModal, club-cover-editor | Preserve role checks, save, reset, export and delete confirmation. |
| Profile → Tabs / Stats | profile.html, profile-tabs-bar, pane-dashboard | Keep gestures on the correct panel. Verify own and public profiles. |
| Tournament → Overview / Matches / Fixtures | tournament_view.html, switchTournInnerTab | Active tab in view. Preserve scorecards, match setup and permissions. |
| Tournament → Points / Stats / Playoffs | tv-points-table, tv-pane-stats, tv-pane-playoffs | Short codes, expanded results, totals, phase stats and confirmed generation. |
| Other screens | index.html, assets/style.css, app/route.js | Search the visible heading before editing. Scoring, auth, admin and overlays have local rules. Keep their flows intact. |

## Release checks

Check 320, 390 and 500px, desktop, keyboard and touch. Reload deep links. Check long names, missing logos, loading, empty lists, errors, disabled controls and signed-out access. Confirm that the last action clears the footer. Compare scrollWidth with clientWidth on the page, not a horizontal rail. Test actual clicks after dragging. Check console errors. Test writes only with disposable data.

This guide covers shared defaults and named sections. View-specific inline styles and older templates can override them. Check computed styles before adding another override.
