# CricketDep

Cricket match scoring, tournament management, bilateral series, leaderboards, and community platform built with HTML, CSS, Vanilla JavaScript, and PHP + MySQL.

## Local Hosting & Database Setup

### Prerequisites
- **PHP 8.0+** (with `pdo_mysql`, `gd`, `curl`, `mbstring`, `openssl` extensions enabled)
- **MySQL / MariaDB** running on `127.0.0.1:3306` (default XAMPP credentials: user `root`, empty password `""`)

### Option 1 — One-Click Start (Windows / XAMPP)
Double-click **`run.bat`** or run:
```bat
run.bat
```
This automatically starts MySQL (`mysqld.exe` on port `3306`), opens the PHP built-in server on **`http://localhost:8000`** using `router.php`, and launches your browser.

### Option 2 — Manual PHP Server
```bash
php -S 0.0.0.0:8000 router.php
```
Open **`http://localhost:8000`** in your browser.

### Option 3 — XAMPP Apache (`htdocs`)
Place the repository inside `C:\xampp\htdocs\cricketdep`, start **Apache** and **MySQL** in the XAMPP Control Panel, and open **`http://localhost/cricketdep/`**.

## Database Initialization (`cricketdep`)
- **Automatic:** `app/db.php` connects to MySQL (`127.0.0.1`, user `root`, database `cricketdep`) and automatically creates the `cricketdep` database and core schema tables on the first request.
- **Full 52-Table Schema Import (Optional):** You can also import the clean structure-only schema directly into your local or Hostinger/cPanel database:
```bash
mysql -u root -e "CREATE DATABASE IF NOT EXISTS cricketdep CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u root cricketdep < database/schema.sql
```
*(Or select your target database in phpMyAdmin and import `database/schema.sql` directly.)*

## Repository Structure
- `index.html`, `home.html`, `play.html`, `scorecard.html`, `tournament_view.html`, `series_view.html`, `team_view.html`, `profile.html` — SPA screens and live match/tournament views
- `app/` — PHP API endpoints (`api.php`, `auth.php`, `db.php`, etc.) and frontend controllers (`route.js`, `wizard.js`, `scoreboard.js`, etc.)
- `assets/` — Icons, tournament banners, ground covers, and cricketer avatars
- `database/schema.sql` — Structure-only MySQL schema dump (52 tables)
- `mobile-app/` — Capacitor project wrapper for Android / iOS builds (see `mobile-app/README.md`)
- `router.php` & `run.bat` — Standalone local dev routing and startup scripts
