<?php
$cricEnv = static function (string $key, string $default, bool $allowEmpty = false): string {
    if (array_key_exists($key, $_SERVER) && ($allowEmpty || $_SERVER[$key] !== '')) {
        return (string)$_SERVER[$key];
    }
    $val = getenv($key);
    if ($val !== false && ($allowEmpty || $val !== '')) {
        return (string)$val;
    }
    return $default;
};
$host = $cricEnv('CRIC_DB_HOST', '127.0.0.1');
$username = $cricEnv('CRIC_DB_USER', 'root');
$password = $cricEnv('CRIC_DB_PASS', '', true);
$dbname = $cricEnv('CRIC_DB_NAME', 'cricketdep');
foreach ([dirname(__DIR__, 2) . '/db.local.php', __DIR__ . '/db.local.php'] as $cricDbLocalFile) {
    if (@is_file($cricDbLocalFile)) {
        require $cricDbLocalFile;
    }
}
unset($cricEnv, $cricDbLocalFile);

try {
    // Fast direct DB connect; only create database on initial bootstrap
    try {
        $pdo = new PDO("mysql:host=$host;dbname=$dbname", $username, $password);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    } catch (PDOException $connectErr) {
        $pdo = new PDO("mysql:host=$host", $username, $password);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `$dbname` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo = new PDO("mysql:host=$host;dbname=$dbname", $username, $password);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    $dbSchemaVersion = '20261226_1';
    $schemaReady = false;
    try {
        $verStmt = $pdo->query("SELECT `setting_value` FROM `system_settings` WHERE `setting_key` = 'db_schema_version' LIMIT 1");
        if ($verStmt && $verStmt->fetchColumn() === $dbSchemaVersion) {
            $schemaReady = true;
        }
    } catch (PDOException $e) {
        $schemaReady = false;
    }

    if (!$schemaReady) {

    // Create matches table if not exists
    $tableSql = "CREATE TABLE IF NOT EXISTS `matches` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `title` VARCHAR(255) NOT NULL,
        `team1` VARCHAR(100) NOT NULL,
        `team2` VARCHAR(100) NOT NULL,
        `venue` VARCHAR(255) NOT NULL,
        `start_time` VARCHAR(50) NOT NULL,
        `status` VARCHAR(20) DEFAULT 'upcoming',
        `winner` VARCHAR(100) DEFAULT NULL,
        `match_data` LONGTEXT NOT NULL,
        `match_uuid` VARCHAR(100) UNIQUE DEFAULT NULL,
        `is_finalized` TINYINT(1) DEFAULT 0,
        `created_by` INT DEFAULT NULL,
        `primary_scorer_id` INT DEFAULT NULL,
        `assistant_scorer_ids` TEXT DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    
    $pdo->exec($tableSql);
    
    // Create users table if not exists
    $usersTableSql = "CREATE TABLE IF NOT EXISTS `users` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `name` VARCHAR(100) NOT NULL,
        `mobile` VARCHAR(20) UNIQUE NOT NULL,
        `email` VARCHAR(100) DEFAULT NULL,
        `profile_image` LONGTEXT DEFAULT NULL,
        `role` VARCHAR(20) DEFAULT 'user',
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    
    $pdo->exec($usersTableSql);

    if (!$pdo->query("SHOW COLUMNS FROM matches LIKE 'umpire_user_id'")->fetch()) {
        try {
            $pdo->exec("ALTER TABLE matches ADD COLUMN umpire_user_id INT DEFAULT NULL,
                ADD KEY matches_umpire_status (umpire_user_id, status),
                ADD CONSTRAINT matches_umpire_user_fk FOREIGN KEY (umpire_user_id) REFERENCES users (id) ON DELETE SET NULL");
        } catch (PDOException $error) {
            if (($error->errorInfo[0] ?? '') !== '42S21') throw $error;
        }
    }

    if (!$pdo->query("SHOW COLUMNS FROM matches LIKE 'stream_url'")->fetch()) {
        try {
            $pdo->exec("ALTER TABLE matches ADD COLUMN stream_url VARCHAR(500) DEFAULT NULL");
        } catch (PDOException $error) {
            if (($error->errorInfo[0] ?? '') !== '42S21') throw $error;
        }
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS cricket_role_profiles (
        user_id INT NOT NULL,
        role ENUM('scorer', 'umpire', 'commentator') NOT NULL,
        status ENUM('pending', 'approved', 'changes_requested') NOT NULL DEFAULT 'approved',
        service_location VARCHAR(100) NOT NULL,
        experience VARCHAR(400) NOT NULL,
        availability VARCHAR(160) NOT NULL,
        fees VARCHAR(100) NOT NULL DEFAULT '',
        fees_per_match DECIMAL(10,2) DEFAULT NULL,
        fees_per_day DECIMAL(10,2) DEFAULT NULL,
        experience_years TINYINT UNSIGNED DEFAULT NULL,
        qualification VARCHAR(200) NOT NULL DEFAULT '',
        listing_photo MEDIUMTEXT DEFAULT NULL,
        review_note VARCHAR(400) DEFAULT NULL,
        submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        reviewed_at TIMESTAMP NULL DEFAULT NULL,
        reviewed_by INT DEFAULT NULL,
        PRIMARY KEY (user_id, role),
        KEY cricket_role_directory (role, status),
        KEY cricket_role_review_queue (status, submitted_at),
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
        FOREIGN KEY (reviewed_by) REFERENCES users (id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $officialColumns = $pdo->query('SHOW COLUMNS FROM cricket_role_profiles')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    foreach (['fees_per_match' => 'DECIMAL(10,2)', 'fees_per_day' => 'DECIMAL(10,2)', 'experience_years' => 'TINYINT UNSIGNED', 'listing_photo' => 'MEDIUMTEXT'] as $column => $type) {
        if (isset($officialColumns[$column])) continue;
        try {
            $pdo->exec("ALTER TABLE cricket_role_profiles ADD COLUMN $column $type DEFAULT NULL");
        } catch (PDOException $error) {
            if (($error->errorInfo[0] ?? '') !== '42S21') throw $error;
        }
    }
    if (isset($officialColumns['role']) && strpos((string)$officialColumns['role']['Type'], "'commentator'") === false) {
        $pdo->exec("ALTER TABLE cricket_role_profiles MODIFY COLUMN role ENUM('scorer', 'umpire', 'commentator') NOT NULL");
    }
    if (trim((string)$officialColumns['status']['Default'], "'") === 'pending') {
        $pdo->exec("UPDATE cricket_role_profiles SET status = 'approved' WHERE status = 'pending'");
        $pdo->exec("ALTER TABLE cricket_role_profiles ALTER COLUMN status SET DEFAULT 'approved'");
    }

    // Add role and player details columns to existing users table if they were created earlier without them
    $columns = [
        "role" => "VARCHAR(20) DEFAULT 'user'",
        "status" => "VARCHAR(20) DEFAULT 'active'",
        "batting_style" => "VARCHAR(50) DEFAULT ''",
        "bowling_style" => "VARCHAR(50) DEFAULT ''",
        "cricket_role" => "VARCHAR(50) DEFAULT ''",
        "jersey_number" => "VARCHAR(10) DEFAULT ''",
        "favorite_shot" => "VARCHAR(100) DEFAULT ''",
        "city" => "VARCHAR(100) DEFAULT ''",
        "state" => "VARCHAR(100) DEFAULT ''",
        "country" => "VARCHAR(100) DEFAULT NULL",
        "dob" => "VARCHAR(20) DEFAULT ''",
        "cover_image" => "LONGTEXT DEFAULT NULL",
        "privacy_profile" => "VARCHAR(20) DEFAULT 'public'",
        "privacy_stats" => "VARCHAR(20) DEFAULT 'public'",
        
        // Batting stats
        "bat_matches" => "INT DEFAULT 0",
        "bat_innings" => "INT DEFAULT 0",
        "bat_runs" => "INT DEFAULT 0",
        "bat_balls" => "INT DEFAULT 0",
        "bat_notouts" => "INT DEFAULT 0",
        "bat_highest" => "INT DEFAULT 0",
        "bat_hundreds" => "INT DEFAULT 0",
        "bat_fifties" => "INT DEFAULT 0",
        "bat_fours" => "INT DEFAULT 0",
        "bat_sixes" => "INT DEFAULT 0",
        
        // Bowling stats
        "bowl_wickets" => "INT DEFAULT 0",
        "bowl_balls" => "INT DEFAULT 0",
        "bowl_runs" => "INT DEFAULT 0",
        "bowl_maidens" => "INT DEFAULT 0",
        "bowl_best_w" => "INT DEFAULT 0",
        "bowl_best_r" => "INT DEFAULT 0",
        "strike_rate" => "DECIMAL(5,2) DEFAULT 0.00",
        "economy" => "DECIMAL(5,2) DEFAULT 0.00",
        "batting_average" => "DECIMAL(5,2) DEFAULT 0.00",
        "bowling_average" => "DECIMAL(5,2) DEFAULT 0.00",
        "mvp_points" => "INT DEFAULT 0",
        "wins" => "INT DEFAULT 0",
        "win_percentage" => "DECIMAL(5,2) DEFAULT 0.00"
    ];

    foreach ($columns as $col => $type) {
        try {
            $pdo->exec("ALTER TABLE `users` ADD COLUMN `$col` $type");
        } catch (PDOException $e) {
            // Ignore if column already exists
        }
    }

    // Player availability columns on users
    $availCols = [
        "is_available" => "TINYINT(1) NOT NULL DEFAULT 0",
        "availability_days" => "VARCHAR(80) NOT NULL DEFAULT ''",
        "availability_formats" => "VARCHAR(80) NOT NULL DEFAULT ''",
        "availability_note" => "VARCHAR(160) NOT NULL DEFAULT ''",
        "availability_updated_at" => "TIMESTAMP NULL DEFAULT NULL"
    ];
    foreach ($availCols as $col => $type) {
        try {
            $pdo->exec("ALTER TABLE `users` ADD COLUMN `$col` $type");
        } catch (PDOException $e) {
            // Ignore if column already exists
        }
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS `opponent_challenges` (
        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT NOT NULL,
        `team_id` INT DEFAULT NULL,
        `team_name` VARCHAR(120) NOT NULL DEFAULT '',
        `city` VARCHAR(100) NOT NULL DEFAULT '',
        `ground_name` VARCHAR(160) NOT NULL DEFAULT '',
        `match_date` DATE NOT NULL,
        `time_slot` ENUM('morning','afternoon','evening','flexible') NOT NULL DEFAULT 'morning',
        `overs` VARCHAR(30) NOT NULL DEFAULT 'T20',
        `ball_type` ENUM('tennis','leather','other') NOT NULL DEFAULT 'tennis',
        `fee_split` VARCHAR(80) NOT NULL DEFAULT 'Split Ground Fee',
        `notes` VARCHAR(500) NOT NULL DEFAULT '',
        `status` ENUM('open','matched','closed') NOT NULL DEFAULT 'open',
        `accepted_request_id` BIGINT UNSIGNED DEFAULT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY `idx_opp_status_date` (`status`, `match_date`),
        KEY `idx_opp_city_ball` (`city`, `ball_type`),
        CONSTRAINT `fk_opp_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `opponent_challenge_requests` (
        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `challenge_id` BIGINT UNSIGNED NOT NULL,
        `challenger_user_id` INT NOT NULL,
        `challenger_team_id` INT DEFAULT NULL,
        `challenger_team_name` VARCHAR(120) NOT NULL DEFAULT '',
        `message` VARCHAR(300) NOT NULL DEFAULT '',
        `status` ENUM('pending','accepted','declined') NOT NULL DEFAULT 'pending',
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uniq_opp_req` (`challenge_id`, `challenger_user_id`),
        CONSTRAINT `fk_oppr_challenge` FOREIGN KEY (`challenge_id`) REFERENCES `opponent_challenges` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_oppr_user` FOREIGN KEY (`challenger_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `scouting_shortlists` (
        `scout_user_id` INT NOT NULL,
        `player_id` INT NOT NULL,
        `target_team_id` INT DEFAULT NULL,
        `note` VARCHAR(200) NOT NULL DEFAULT '',
        `status` ENUM('shortlisted','invited','joined') NOT NULL DEFAULT 'shortlisted',
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`scout_user_id`, `player_id`),
        CONSTRAINT `fk_scout_user` FOREIGN KEY (`scout_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_scout_player` FOREIGN KEY (`player_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Seed users with full stats and details (disabled)


    // Create teams table if not exists
    $teamsTableSql = "CREATE TABLE IF NOT EXISTS `teams` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `name` VARCHAR(100) NOT NULL UNIQUE,
        `abbreviation` VARCHAR(50) DEFAULT NULL,
        `home_ground` VARCHAR(255) DEFAULT NULL,
        `color` VARCHAR(50) DEFAULT '#dc2626',
        `captain` VARCHAR(100) DEFAULT NULL,
        `logo` LONGTEXT DEFAULT NULL,
        `description` TEXT DEFAULT NULL,
        `address` VARCHAR(255) DEFAULT NULL,
        `city` VARCHAR(100) DEFAULT NULL,
        `district` VARCHAR(100) DEFAULT NULL,
        `matches_played` INT DEFAULT 0,
        `wins` INT DEFAULT 0,
        `win_percentage` DECIMAL(5,2) DEFAULT 0.00,
        `is_verified` TINYINT(1) DEFAULT 0,
        `status` VARCHAR(20) DEFAULT 'pending_approval',
        `qr_code_id` VARCHAR(50) UNIQUE DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($teamsTableSql);

    // Add extra columns to existing teams table if they were created earlier without them
    $teamExtraCols = [
        "abbreviation" => "VARCHAR(50) DEFAULT NULL",
        "home_ground" => "VARCHAR(255) DEFAULT NULL",
        "color" => "VARCHAR(50) DEFAULT '#dc2626'",
        "qr_code_id" => "VARCHAR(50) UNIQUE DEFAULT NULL",
        "losses" => "INT DEFAULT 0",
        "draws" => "INT DEFAULT 0",
        "team_runs" => "INT DEFAULT 0",
        "team_wicket" => "INT DEFAULT 0",
        "runs_scored" => "INT DEFAULT 0",
        "balls_faced" => "INT DEFAULT 0",
        "runs_conceded" => "INT DEFAULT 0",
        "balls_bowled" => "INT DEFAULT 0",
        "nrr" => "DECIMAL(5,2) DEFAULT 0.00",
        "owner_id" => "INT DEFAULT NULL",
        "description" => "TEXT DEFAULT NULL",
        "address" => "VARCHAR(255) DEFAULT NULL",
        "city" => "VARCHAR(100) DEFAULT NULL",
        "district" => "VARCHAR(100) DEFAULT NULL",
        "latitude" => "DECIMAL(10,8) DEFAULT NULL",
        "longitude" => "DECIMAL(11,8) DEFAULT NULL"
    ];
    foreach ($teamExtraCols as $col => $type) {
        try {
            $pdo->exec("ALTER TABLE `teams` ADD COLUMN `$col` $type");
        } catch (PDOException $e) {
            // Ignore if column already exists
        }
    }

    // Create team_players table if not exists
    $teamPlayersTableSql = "CREATE TABLE IF NOT EXISTS `team_players` (
        `team_id` INT NOT NULL,
        `player_id` INT NOT NULL,
        `is_captain` TINYINT(1) DEFAULT 0,
        `is_vice_captain` TINYINT(1) DEFAULT 0,
        `is_bench` TINYINT(1) DEFAULT 0,
        `role` VARCHAR(20) DEFAULT 'member',
        `status` VARCHAR(20) DEFAULT 'approved',
        PRIMARY KEY (`team_id`, `player_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($teamPlayersTableSql);

    try {
        $pdo->exec("ALTER TABLE `team_players` ADD COLUMN `is_vice_captain` TINYINT(1) DEFAULT 0");
    } catch (PDOException $e) {
        // Ignore if exists
    }

    // Add status column to existing team_players table if it was created earlier without it
    try {
        $pdo->exec("ALTER TABLE `team_players` ADD COLUMN `status` VARCHAR(20) DEFAULT 'approved'");
    } catch (PDOException $e) {
        // Ignore if column already exists
    }

    // Add role column to existing team_players table if it was created earlier without it
    try {
        $pdo->exec("ALTER TABLE `team_players` ADD COLUMN `role` VARCHAR(20) DEFAULT 'member'");
    } catch (PDOException $e) {
        // Ignore if column already exists
    }

    // Add status column to existing teams table if it was created earlier without it
    try {
        $pdo->exec("ALTER TABLE `teams` ADD COLUMN `status` VARCHAR(20) DEFAULT 'pending_approval'");
    } catch (PDOException $e) {
        // Ignore if column already exists
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS team_join_requests (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        team_id INT NOT NULL,
        player_id INT NOT NULL,
        status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
        requested_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        decided_by INT DEFAULT NULL,
        decided_at TIMESTAMP NULL DEFAULT NULL,
        pending_player_id INT AS (CASE WHEN status = 'pending' THEN player_id END) STORED,
        UNIQUE KEY one_pending_request (team_id, pending_player_id),
        KEY requester_inbox (player_id, status),
        KEY team_requests (team_id, status, requested_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Move legacy pending roster entries without changing approved memberships.
    if ($pdo->query("SELECT 1 FROM team_players WHERE status = 'pending' LIMIT 1")->fetchColumn()) {
        $pdo->beginTransaction();
        try {
            $pdo->exec("INSERT INTO team_join_requests (team_id, player_id)
                SELECT team_id, player_id FROM team_players WHERE status = 'pending'
                ON DUPLICATE KEY UPDATE id = team_join_requests.id");
            $pdo->exec("DELETE FROM team_players WHERE status = 'pending'");
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // Create tournaments table if not exists with extended columns
    $tournamentsTableSql = "CREATE TABLE IF NOT EXISTS `tournaments` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `name` VARCHAR(150) NOT NULL UNIQUE,
        `teams_count` INT DEFAULT 0,
        `matches_count` INT DEFAULT 0,
        `status` VARCHAR(20) DEFAULT 'upcoming',
        `banner_url` VARCHAR(255) DEFAULT NULL,
        `type` VARCHAR(50) DEFAULT 'T20',
        `start_date` VARCHAR(50) DEFAULT NULL,
        `end_date` VARCHAR(50) DEFAULT NULL,
        `venue` VARCHAR(255) DEFAULT NULL,
        `description` TEXT DEFAULT NULL,
        `format` VARCHAR(50) DEFAULT 'League',
        `win_points` INT DEFAULT 2,
        `tie_points` INT DEFAULT 1,
        `nr_points` INT DEFAULT 1,
        `loss_points` INT DEFAULT 0,
        `created_by` INT DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($tournamentsTableSql);

    // Apply column additions for tournaments table
    $tournCols = [
        "type" => "VARCHAR(50) DEFAULT 'T20'",
        "start_date" => "VARCHAR(50) DEFAULT NULL",
        "end_date" => "VARCHAR(50) DEFAULT NULL",
        "venue" => "VARCHAR(255) DEFAULT NULL",
        "description" => "TEXT DEFAULT NULL",
        "format" => "VARCHAR(50) DEFAULT 'League'",
        "win_points" => "INT DEFAULT 2",
        "tie_points" => "INT DEFAULT 1",
        "nr_points" => "INT DEFAULT 1",
        "loss_points" => "INT DEFAULT 0",
        "created_by" => "INT DEFAULT NULL",
        "logo_url" => "VARCHAR(255) DEFAULT NULL",
        "organizer_name" => "VARCHAR(100) DEFAULT NULL",
        "organizer_contact" => "VARCHAR(50) DEFAULT NULL",
        "organizer_email" => "VARCHAR(100) DEFAULT NULL",
        "city" => "VARCHAR(100) DEFAULT NULL",
        "privacy" => "VARCHAR(20) DEFAULT 'public'",
        "registration_start" => "VARCHAR(50) DEFAULT NULL",
        "registration_deadline" => "VARCHAR(50) DEFAULT NULL",
        "squad_lock_deadline" => "VARCHAR(50) DEFAULT NULL",
        "squad_size" => "INT DEFAULT 15",
        "playing_xi_count" => "INT DEFAULT 11",
        "overs" => "INT DEFAULT 20",
        "ball_type" => "VARCHAR(50) DEFAULT 'Leather'",
        "match_rules" => "TEXT DEFAULT NULL",
        "super_over_enabled" => "TINYINT(1) DEFAULT 1",
        "tie_breaker" => "VARCHAR(50) DEFAULT 'NRR'",
        "is_archived" => "TINYINT(1) DEFAULT 0",
        "current_stage" => "VARCHAR(50) DEFAULT 'Registration'",
        "champion_team_id" => "INT DEFAULT NULL",
        "runner_up_team_id" => "INT DEFAULT NULL",
        "potm_player_id" => "INT DEFAULT NULL"
    ];
    foreach ($tournCols as $col => $type) {
        try {
            $pdo->exec("ALTER TABLE `tournaments` ADD COLUMN `$col` $type");
        } catch (PDOException $e) {
            // Ignore if column already exists
        }
    }

    // Create tournament_teams table
    $tournTeamsTableSql = "CREATE TABLE IF NOT EXISTS `tournament_teams` (
        `tournament_id` INT NOT NULL,
        `team_id` INT NOT NULL,
        `status` VARCHAR(20) DEFAULT 'approved',
        `group_name` VARCHAR(50) DEFAULT 'Group A',
        `squad_locked` TINYINT(1) DEFAULT 0,
        `registered_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`tournament_id`, `team_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($tournTeamsTableSql);

    // Apply column additions for tournament_teams table
    $tournTeamExtraCols = [
        "status" => "VARCHAR(20) DEFAULT 'approved'",
        "group_name" => "VARCHAR(50) DEFAULT 'Group A'",
        "squad_locked" => "TINYINT(1) DEFAULT 0",
        "registered_at" => "TIMESTAMP DEFAULT CURRENT_TIMESTAMP",
        "manual_points" => "INT DEFAULT 0",
        "manual_nrr" => "DECIMAL(6,3) DEFAULT 0.000",
        "adjustment_note" => "VARCHAR(255) DEFAULT NULL"
    ];
    foreach ($tournTeamExtraCols as $col => $type) {
        try {
            $pdo->exec("ALTER TABLE `tournament_teams` ADD COLUMN `$col` $type");
        } catch (PDOException $e) {
            // Ignore if exists
        }
    }

    // Add tournament fixture columns to matches table
    $matchTournCols = [
        "tournament_id" => "INT DEFAULT NULL",
        "stage" => "VARCHAR(50) DEFAULT 'League'",
        "round_name" => "VARCHAR(50) DEFAULT 'Round 1'",
        "group_name" => "VARCHAR(50) DEFAULT NULL",
        "match_order" => "INT DEFAULT 1"
    ];
    foreach ($matchTournCols as $col => $type) {
        try {
            $pdo->exec("ALTER TABLE `matches` ADD COLUMN `$col` $type");
        } catch (PDOException $e) {
            // Ignore if column already exists
        }
    }

    // Create tournament_awards table if not exists
    $tournAwardsSql = "CREATE TABLE IF NOT EXISTS `tournament_awards` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `tournament_id` INT NOT NULL,
        `award_name` VARCHAR(100) NOT NULL,
        `winner_name` VARCHAR(100) DEFAULT NULL,
        `winner_team` VARCHAR(100) DEFAULT NULL,
        `winner_player_id` INT DEFAULT NULL,
        `stats_summary` VARCHAR(255) DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($tournAwardsSql);

    // Create tournament_announcements table if not exists
    $tournAnnouncementsSql = "CREATE TABLE IF NOT EXISTS `tournament_announcements` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `tournament_id` INT NOT NULL,
        `title` VARCHAR(255) NOT NULL,
        `content` TEXT NOT NULL,
        `pinned` TINYINT(1) DEFAULT 0,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($tournAnnouncementsSql);

    // Create series table if not exists
    $seriesTableSql = "CREATE TABLE IF NOT EXISTS `series` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `name` VARCHAR(150) NOT NULL UNIQUE,
        `team1` VARCHAR(120) DEFAULT NULL,
        `team2` VARCHAR(120) DEFAULT NULL,
        `team1_id` INT DEFAULT NULL,
        `team2_id` INT DEFAULT NULL,
        `total_matches` INT NOT NULL DEFAULT 3,
        `overs` INT NOT NULL DEFAULT 20,
        `format` VARCHAR(40) DEFAULT 'Bilateral',
        `match_type` VARCHAR(40) DEFAULT 'Limited Overs',
        `balls_per_over` INT NOT NULL DEFAULT 6,
        `ball_type` VARCHAR(40) DEFAULT 'Leather',
        `pitch_type` VARCHAR(40) DEFAULT 'Turf',
        `category` VARCHAR(40) DEFAULT 'Open',
        `visibility` VARCHAR(20) DEFAULT 'public',
        `city` VARCHAR(80) DEFAULT NULL,
        `ground_id` INT DEFAULT NULL,
        `venue` VARCHAR(150) DEFAULT NULL,
        `rules_json` TEXT DEFAULT NULL,
        `umpire_user_id` INT DEFAULT NULL,
        `organizer_name` VARCHAR(120) DEFAULT NULL,
        `organizer_contact` VARCHAR(40) DEFAULT NULL,
        `start_date` VARCHAR(20) DEFAULT NULL,
        `start_time` VARCHAR(10) DEFAULT '09:00',
        `match_gap_days` INT NOT NULL DEFAULT 1,
        `description` TEXT DEFAULT NULL,
        `created_by` INT DEFAULT NULL,
        `status` VARCHAR(20) DEFAULT 'active',
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($seriesTableSql);

    // Upgrade existing series table columns idempotently
    foreach ([
        "ALTER TABLE `series` ADD COLUMN `team1` VARCHAR(120) DEFAULT NULL",
        "ALTER TABLE `series` ADD COLUMN `team2` VARCHAR(120) DEFAULT NULL",
        "ALTER TABLE `series` ADD COLUMN `team1_id` INT DEFAULT NULL",
        "ALTER TABLE `series` ADD COLUMN `team2_id` INT DEFAULT NULL",
        "ALTER TABLE `series` ADD COLUMN `total_matches` INT NOT NULL DEFAULT 3",
        "ALTER TABLE `series` ADD COLUMN `overs` INT NOT NULL DEFAULT 20",
        "ALTER TABLE `series` ADD COLUMN `format` VARCHAR(40) DEFAULT 'Bilateral'",
        "ALTER TABLE `series` ADD COLUMN `match_type` VARCHAR(40) DEFAULT 'Limited Overs'",
        "ALTER TABLE `series` ADD COLUMN `balls_per_over` INT NOT NULL DEFAULT 6",
        "ALTER TABLE `series` ADD COLUMN `ball_type` VARCHAR(40) DEFAULT 'Leather'",
        "ALTER TABLE `series` ADD COLUMN `pitch_type` VARCHAR(40) DEFAULT 'Turf'",
        "ALTER TABLE `series` ADD COLUMN `category` VARCHAR(40) DEFAULT 'Open'",
        "ALTER TABLE `series` ADD COLUMN `visibility` VARCHAR(20) DEFAULT 'public'",
        "ALTER TABLE `series` ADD COLUMN `city` VARCHAR(80) DEFAULT NULL",
        "ALTER TABLE `series` ADD COLUMN `ground_id` INT DEFAULT NULL",
        "ALTER TABLE `series` ADD COLUMN `venue` VARCHAR(150) DEFAULT NULL",
        "ALTER TABLE `series` ADD COLUMN `rules_json` TEXT DEFAULT NULL",
        "ALTER TABLE `series` ADD COLUMN `umpire_user_id` INT DEFAULT NULL",
        "ALTER TABLE `series` ADD COLUMN `organizer_name` VARCHAR(120) DEFAULT NULL",
        "ALTER TABLE `series` ADD COLUMN `organizer_contact` VARCHAR(40) DEFAULT NULL",
        "ALTER TABLE `series` ADD COLUMN `start_date` VARCHAR(20) DEFAULT NULL",
        "ALTER TABLE `series` ADD COLUMN `start_time` VARCHAR(10) DEFAULT '09:00'",
        "ALTER TABLE `series` ADD COLUMN `match_gap_days` INT NOT NULL DEFAULT 1",
        "ALTER TABLE `series` ADD COLUMN `description` TEXT DEFAULT NULL",
        "ALTER TABLE `series` ADD COLUMN `created_by` INT DEFAULT NULL"
    ] as $alterSeriesSql) {
        try {
            $pdo->exec($alterSeriesSql);
        } catch (PDOException $e) {
            // Ignore if column already exists
        }
    }

    // Add series_id to matches table
    try {
        $pdo->exec("ALTER TABLE `matches` ADD COLUMN `series_id` INT DEFAULT NULL");
    } catch (PDOException $e) {
        // Ignore if column already exists
    }
    try {
        $pdo->exec("ALTER TABLE `matches` ADD INDEX `idx_matches_series_id` (`series_id`)");
    } catch (PDOException $e) {
        // Ignore if index already exists
    }

    // Create venues table if not exists
    $venuesTableSql = "CREATE TABLE IF NOT EXISTS `venues` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `name` VARCHAR(150) NOT NULL UNIQUE,
        `location` VARCHAR(255) DEFAULT NULL,
        `status` VARCHAR(20) DEFAULT 'active',
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($venuesTableSql);

    // Create centralized grounds table
    $groundsTableSql = "CREATE TABLE IF NOT EXISTS `grounds` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `name` VARCHAR(150) NOT NULL,
        `normalized_name` VARCHAR(150) NOT NULL,
        `area` VARCHAR(100) DEFAULT NULL,
        `city` VARCHAR(100) DEFAULT 'Nagpur',
        `address` VARCHAR(255) DEFAULT NULL,
        `latitude` DECIMAL(10, 8) DEFAULT NULL,
        `longitude` DECIMAL(11, 8) DEFAULT NULL,
        `photo` LONGTEXT DEFAULT NULL,
        `pitch_type` VARCHAR(50) DEFAULT 'Turf',
        `facilities` TEXT DEFAULT NULL,
        `contact_details` VARCHAR(100) DEFAULT NULL,
        `created_by` INT DEFAULT NULL,
        `status` VARCHAR(20) DEFAULT 'approved',
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX `idx_grounds_norm` (`normalized_name`),
        INDEX `idx_grounds_name` (`name`),
        INDEX `idx_grounds_city` (`city`),
        INDEX `idx_grounds_status` (`status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($groundsTableSql);

    // Add ground_id column to matches and tournaments
    try {
        $pdo->exec("ALTER TABLE `matches` ADD COLUMN `ground_id` INT DEFAULT NULL");
    } catch (PDOException $e) {}
    try {
        $pdo->exec("ALTER TABLE `tournaments` ADD COLUMN `ground_id` INT DEFAULT NULL");
    } catch (PDOException $e) {}
    try {
        $pdo->exec("ALTER TABLE `teams` ADD COLUMN `ground_id` INT DEFAULT NULL");
    } catch (PDOException $e) {}

    // Seed Initial Grounds if empty
    try {
        $checkCount = $pdo->query("SELECT COUNT(*) FROM `grounds`")->fetchColumn();
        if ($checkCount == 0) {
            $seedGrounds = [
                ['SBCA Pratap Nagar Nagpur', 'sbcapratapnagarnagpur', 'Pratap Nagar', 'Nagpur', 'SBCA Cricket Ground, Ring Road, Pratap Nagar', 'Turf'],
                ['Pratap Nagar Ground', 'pratapnagarground', 'Pratap Nagar', 'Nagpur', 'Near Orange City Hospital, Pratap Nagar', 'Turf'],
                ['pratishruti ground', 'pratishrutiground', 'Pratishruti', 'Nagpur', 'Pratishruti Complex Ground', 'Cement'],
                ['shiv sambhaji pratistsn graund', 'shivsambhajipratistsngraund', 'Sambhaji Nagar', 'Nagpur', 'Shiv Sambhaji Pratishthan Ground', 'Rough'],
                ['Pratap Nagar, Pani Tanki', 'pratapnagarpanitanki', 'Pani Tanki, Pratap Nagar', 'Nagpur', 'Opposite Water Tank, Pratap Nagar', 'Turf'],
                ['Pratigrham Sports Academy', 'pratigrhamsportsacademy', 'Wardha Road', 'Nagpur', 'Pratigrah Sports Arena, Wardha Road', 'Turf'],
                ['Greenfield Cricket Ground', 'greenfieldcricketground', 'Civil Lines', 'Nagpur', 'Greenfield Arena, Civil Lines', 'Turf'],
                ['VCA Stadium (Nagpur)', 'vcastadiumnagpur', 'Civil Lines', 'Nagpur', 'Vidarbha Cricket Association Stadium, Civil Lines', 'Turf'],
                ['Reshimbagh Ground (Nagpur)', 'reshimbaghgroundnagpur', 'Reshimbagh', 'Nagpur', 'Reshimbagh Cricket Ground', 'Rough']
            ];
            $stmtSeed = $pdo->prepare("INSERT INTO `grounds` (`name`, `normalized_name`, `area`, `city`, `address`, `pitch_type`, `status`) VALUES (?, ?, ?, ?, ?, ?, 'approved')");
            foreach ($seedGrounds as $sg) {
                $stmtSeed->execute($sg);
            }
        }
    } catch (Exception $e) {}

    // Create announcements table if not exists
    $announcementsTableSql = "CREATE TABLE IF NOT EXISTS `announcements` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `title` VARCHAR(255) NOT NULL,
        `content` TEXT NOT NULL,
        `status` VARCHAR(20) DEFAULT 'active',
        `target_role` VARCHAR(50) DEFAULT 'all',
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($announcementsTableSql);

    // Create banners table if not exists
    $bannersTableSql = "CREATE TABLE IF NOT EXISTS `banners` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `image_url` VARCHAR(255) NOT NULL,
        `link` VARCHAR(255) DEFAULT NULL,
        `status` VARCHAR(20) DEFAULT 'active',
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($bannersTableSql);

    // Create reports table if not exists
    $reportsTableSql = "CREATE TABLE IF NOT EXISTS `reports` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `type` VARCHAR(50) NOT NULL,
        `item_id` INT DEFAULT NULL,
        `description` TEXT NOT NULL,
        `reported_by` VARCHAR(100) DEFAULT NULL,
        `status` VARCHAR(20) DEFAULT 'pending',
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($reportsTableSql);

    // Create activity_logs table if not exists
    $activityLogsTableSql = "CREATE TABLE IF NOT EXISTS `activity_logs` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT DEFAULT NULL,
        `action` VARCHAR(255) NOT NULL,
        `ip_address` VARCHAR(50) DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($activityLogsTableSql);

    // Create system_settings table if not exists
    $settingsTableSql = "CREATE TABLE IF NOT EXISTS `system_settings` (
        `setting_key` VARCHAR(100) PRIMARY KEY,
        `setting_value` TEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($settingsTableSql);

    // Create errors table if not exists
    $errorsTableSql = "CREATE TABLE IF NOT EXISTS `errors` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT DEFAULT NULL,
        `message` TEXT NOT NULL,
        `source` VARCHAR(255) DEFAULT NULL,
        `lineno` INT DEFAULT NULL,
        `colno` INT DEFAULT NULL,
        `stack_trace` TEXT DEFAULT NULL,
        `status` VARCHAR(20) DEFAULT 'pending',
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($errorsTableSql);

    // Create user_followers table if not exists
    $followersTableSql = "CREATE TABLE IF NOT EXISTS `user_followers` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `follower_id` INT NOT NULL,
        `following_id` INT NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `unique_follow` (`follower_id`, `following_id`),
        INDEX `idx_follower` (`follower_id`),
        INDEX `idx_following` (`following_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($followersTableSql);

    // Populate seed data
    try {
        // Seed Series
        $pdo->exec("INSERT INTO `series` (id, name, status) VALUES 
            (1, 'Nagpur Premier Series 2026', 'active'),
            (2, 'Vidarbha T20 Championship', 'active'),
            (3, 'Central India Corporate Series', 'active'),
            (4, 'Nagpur Junior Cricket League', 'active'),
            (5, 'Winter Clash Series', 'active')
        ON DUPLICATE KEY UPDATE 
            name = VALUES(name), status = VALUES(status)");

        // Seed Venues (only once when empty)
        if ((int)$pdo->query("SELECT COUNT(*) FROM `venues`")->fetchColumn() === 0) {
            $pdo->exec("INSERT INTO `venues` (name, location, status) VALUES 
                ('Wankhede Stadium', 'Mumbai, India', 'active'),
                ('Eden Gardens', 'Kolkata, India', 'active'),
                ('M. Chinnaswamy Stadium', 'Bengaluru, India', 'active'),
                ('Melbourne Cricket Ground', 'Melbourne, Australia', 'active')
            ");
        }

        // Seed Reports (only once when empty)
        if ((int)$pdo->query("SELECT COUNT(*) FROM `reports`")->fetchColumn() === 0) {
            $pdo->exec("INSERT INTO `reports` (type, item_id, description, reported_by, status) VALUES 
                ('abuse', 1, 'Inappropriate team logo for Royal Strikers', 'John Doe', 'pending'),
                ('fake', 3, 'Fake statistics entered for KL Rahul', 'Jane Doe', 'pending'),
                ('score_error', 12, 'Scorer logged 6 runs instead of a wide ball in Match #12', 'System Auditor', 'resolved')
            ");
        }

        // Seed Errors (only once when empty)
        if ((int)$pdo->query("SELECT COUNT(*) FROM `errors`")->fetchColumn() === 0) {
            $pdo->exec("INSERT INTO `errors` (user_id, message, source, lineno, colno, stack_trace, status) VALUES 
                (3, 'TypeError: Cannot read properties of undefined (reading ''name'')', 'app/scoreboard.js', 152, 24, 'TypeError: Cannot read properties of undefined (reading ''name'')\\n  at loadScore (app/scoreboard.js:152:24)\\n  at showScorerPanel (app/route.js:345:12)', 'pending'),
                (3, 'ReferenceError: showRegisterDirect is not defined', 'login.html', 57, 1, 'ReferenceError: showRegisterDirect is not defined\\n  at HTMLAnchorElement.onclick (login.html:57:1)', 'pending')
            ");
        }

        // Seed Settings
        $pdo->exec("INSERT IGNORE INTO `system_settings` (setting_key, setting_value) VALUES 
            ('wide_ball_runs', '1'),
            ('no_ball_runs', '1'),
            ('free_hit_enabled', 'true'),
            ('powerplay_overs', '6'),
            ('super_over_enabled', 'true'),
            ('sms_gateway_active', 'false'),
            ('email_broadcast_sender', 'admin@noobscricboard.com')
        ");

        // Seed Activity Logs
        $pdo->exec("INSERT IGNORE INTO `activity_logs` (user_id, action, ip_address) VALUES 
            (2, 'Super Admin initialized the operating panel', '127.0.0.1'),
            (2, 'Seeded initial cricket database statistics', '127.0.0.1')
        ");
    } catch (PDOException $e) {
        // Ignore seed fail
    }

    $pdo->exec("ALTER TABLE teams MODIFY COLUMN logo LONGTEXT");
    $pdo->exec("ALTER TABLE users MODIFY COLUMN profile_image LONGTEXT");

    // Add match_uuid column to existing table if it was created earlier without it
    try {
        $pdo->exec("ALTER TABLE `matches` ADD COLUMN `match_uuid` VARCHAR(100) UNIQUE DEFAULT NULL");
    } catch (PDOException $e) {
        // Ignore if column already exists
    }

    // Add is_finalized column to existing matches table if it was created earlier without it
    try {
        $pdo->exec("ALTER TABLE `matches` ADD COLUMN `is_finalized` TINYINT(1) DEFAULT 0");
    } catch (PDOException $e) {
        // Ignore if column already exists
    }

    try {
        $pdo->exec("ALTER TABLE `matches` ADD COLUMN `created_by` INT DEFAULT NULL");
    } catch (PDOException $e) {}

    try {
        $pdo->exec("ALTER TABLE `matches` ADD COLUMN `primary_scorer_id` INT DEFAULT NULL");
    } catch (PDOException $e) {}

    try {
        $pdo->exec("ALTER TABLE `matches` ADD COLUMN `assistant_scorer_ids` TEXT DEFAULT NULL");
    } catch (PDOException $e) {}

    // DATA MIGRATION: Convert any legacy 'finalized' status matches to 'completed'
    // This fixes matches that were saved with the old 'finalized' status and were
    // invisible in match history, dashboard, filters, and statistics.
    try {
        $pdo->exec("UPDATE `matches` SET status = 'completed' WHERE status = 'finalized'");
    } catch (PDOException $e) {
        // Ignore migration errors
    }

    // Seed mockup completed matches (disabled for clean fresh database)
    try {
        // Mock seeding disabled
    } catch (PDOException $e) {
        // Ignore
    }

    // BUG-019 FIX: Run demo cleanup only once (guarded by system_settings flag)
    // Clean up demo/sample teams, players, and matches to ensure real database records only
    try {
        $cleanupDone = $pdo->query("SELECT value FROM system_settings WHERE `key` = 'demo_cleanup_done'")->fetchColumn();
        if (!$cleanupDone) {
            $pdo->beginTransaction();
        
        // Remove known demo teams
        $pdo->exec("DELETE FROM team_players WHERE team_id IN (SELECT id FROM teams WHERE name IN ('Sky Riders', 'Blue Tigers', 'Royal Strikers', 'Thunder Titans', 'Warriors', 'Avengers', 'Delhi Daredevils', 'Kolkata Knight Riders', 'Nagpur Warriors', 'Skywalkers'))");
        $pdo->exec("DELETE FROM teams WHERE name IN ('Sky Riders', 'Blue Tigers', 'Royal Strikers', 'Thunder Titans', 'Warriors', 'Avengers', 'Delhi Daredevils', 'Kolkata Knight Riders', 'Nagpur Warriors', 'Skywalkers')");
        
        // Remove known demo players and auto-seeded dummy players
        $pdo->exec("DELETE FROM users WHERE name LIKE 'Nagpur Player%' OR name LIKE 'Skywalker%' OR name LIKE '% Player %' OR mobile LIKE 'AUTO%' OR name IN ('Virat Kohli', 'Rishabh Pant')");
        
        // Remove matches with mock teams
        $pdo->exec("DELETE FROM matches WHERE team1 IN ('Sky Riders', 'Blue Tigers', 'Royal Strikers', 'Thunder Titans', 'Warriors', 'Avengers', 'Delhi Daredevils', 'Kolkata Knight Riders', 'Nagpur Warriors', 'Skywalkers', 'Titans', 'Strikers', 'Super Kings', 'Challengers') OR team2 IN ('Sky Riders', 'Blue Tigers', 'Royal Strikers', 'Thunder Titans', 'Warriors', 'Avengers', 'Delhi Daredevils', 'Kolkata Knight Riders', 'Nagpur Warriors', 'Skywalkers', 'Titans', 'Strikers', 'Super Kings', 'Challengers')");
        
        $pdo->commit();
        // Mark cleanup as done so it doesn't re-run on every request
        $pdo->exec("INSERT IGNORE INTO system_settings (`key`, `value`) VALUES ('demo_cleanup_done', '1')");
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // Ignore migration/cleanup errors
    }
    // --- END SEED TEAMS AND TEAM_PLAYERS ---

        try {
            require_once __DIR__ . '/notify-helper.php';
            cricEnsureNotificationTables($pdo);
        } catch (Throwable $e) {
            // Ignore notification schema migration errors
        }

        try {
            $verUpsert = $pdo->prepare("INSERT INTO `system_settings` (`setting_key`, `setting_value`) VALUES ('db_schema_version', ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)");
            $verUpsert->execute([$dbSchemaVersion]);
        } catch (PDOException $e) {
            // Ignore schema version store errors
        }
    }

    if (!function_exists('cricRollbackDeletedMatchStats')) {
        if (!function_exists('cricRecalcPlayerDerivedStats')) {
            /**
             * Recalculate derived rate/average columns on users table for a player.
             */
            function cricRecalcPlayerDerivedStats($pdo, int $pid) {
                if ($pid <= 0) return;
                $uQ = $pdo->prepare("SELECT bat_matches, bat_innings, bat_runs, bat_balls, bat_notouts, bat_highest, bowl_wickets, bowl_balls, bowl_runs, wins FROM users WHERE id = ? LIMIT 1");
                $uQ->execute([$pid]);
                $uRow = $uQ->fetch(PDO::FETCH_ASSOC);
                if (!$uRow) return;

                $uMatches = (int)$uRow['bat_matches'];
                $uInns = (int)$uRow['bat_innings'];
                $uRuns = (int)$uRow['bat_runs'];
                $uBalls = (int)$uRow['bat_balls'];
                $uNo = (int)$uRow['bat_notouts'];
                $uWkts = (int)$uRow['bowl_wickets'];
                $uBBalls = (int)$uRow['bowl_balls'];
                $uBRuns = (int)$uRow['bowl_runs'];
                $uWins = (int)$uRow['wins'];
                $uHigh = min((int)$uRow['bat_highest'], max(0, $uRuns));

                $sr = $uBalls > 0 ? ($uRuns / $uBalls) * 100 : 0.00;
                $econ = $uBBalls > 0 ? ($uBRuns / ($uBBalls / 6)) : 0.00;
                $bAvg = ($uInns - $uNo) > 0 ? ($uRuns / ($uInns - $uNo)) : ($uInns > 0 ? $uRuns : 0.00);
                $bwAvg = $uWkts > 0 ? ($uBRuns / $uWkts) : 0.00;
                $mvp = $uRuns + $uWkts * 25 + $uNo * 10;
                $winDenom = max($uMatches, $uWins);
                $winPct = $winDenom > 0 ? ($uWins / $winDenom) * 100 : 0.00;

                $pdo->prepare("UPDATE users SET bat_highest = ?, strike_rate = ?, economy = ?, batting_average = ?, bowling_average = ?, mvp_points = ?, win_percentage = ? WHERE id = ?")
                    ->execute([$uHigh, $sr, $econ, $bAvg, $bwAvg, $mvp, $winPct, $pid]);
            }
        }

        if (!function_exists('cricRecalcTeamRates')) {
            /**
             * Recalculate win_percentage and nrr on teams table.
             */
            function cricRecalcTeamRates($pdo, int $tId) {
                if ($tId <= 0) return;
                $tq = $pdo->prepare("SELECT matches_played, wins, runs_scored, balls_faced, runs_conceded, balls_bowled FROM teams WHERE id = ? LIMIT 1");
                $tq->execute([$tId]);
                $tRow = $tq->fetch(PDO::FETCH_ASSOC);
                if (!$tRow) return;

                $tm = (int)$tRow['matches_played'];
                $tw = (int)$tRow['wins'];
                $winPct = $tm > 0 ? ($tw / $tm) * 100 : 0.00;
                $ovF = (int)$tRow['balls_faced'] / 6;
                $ovB = (int)$tRow['balls_bowled'] / 6;
                $nrr = 0.00;
                if ($ovF > 0 && $ovB > 0) $nrr = ((int)$tRow['runs_scored'] / $ovF) - ((int)$tRow['runs_conceded'] / $ovB);
                elseif ($ovF > 0) $nrr = ((int)$tRow['runs_scored'] / $ovF);

                $pdo->prepare("UPDATE teams SET win_percentage = ?, nrr = ? WHERE id = ?")->execute([$winPct, $nrr, $tId]);
            }
        }

        if (!function_exists('cricAdjustTeamStatsForMatch')) {
            /**
             * Adjust global teams table stats for a single match by +1 (apply) or -1 (rollback).
             */
            function cricAdjustTeamStatsForMatch($pdo, array $matchRow, int $direction = -1) {
                $sign = $direction < 0 ? -1 : 1;
                $rawMd = $matchRow['match_data'] ?? '';
                $data = is_array($rawMd) ? $rawMd : json_decode((string)$rawMd, true);
                if (!is_array($data)) return;

                $teams = is_array($data['teams'] ?? null) ? $data['teams'] : [$matchRow['team1'] ?? '', $matchRow['team2'] ?? ''];
                $winner = trim((string)($matchRow['winner'] ?? ($data['winner'] ?? '')));
                $verdict = trim((string)($data['verdict'] ?? ''));
                if ($winner === '' && stripos($verdict, 'tied') !== false) $winner = 'tied';
                elseif ($winner === '' && ($wp = stripos($verdict, ' won')) !== false) $winner = trim(substr($verdict, 0, $wp));

                $isAband = stripos($winner, 'abandon') !== false || stripos($winner, 'no result') !== false
                    || stripos($verdict, 'abandon') !== false || stripos($verdict, 'no result') !== false
                    || in_array(strtolower(trim((string)($matchRow['status'] ?? ''))), ['abandoned', 'cancelled'], true);
                if ($isAband) return;

                $teamIds = is_array($data['teamIds'] ?? null) ? $data['teamIds'] : [0, 0];
                $noOfOvers = max(1, (int)($data['noOfOvers'] ?? 20));
                $bpo = max(1, (int)($data['ballsPerOver'] ?? ($data['rules']['ballsPerOver'] ?? 6)));
                $maxBalls = $noOfOvers * $bpo;
                $allOutWkts = max(1, ((int)($data['noOfPlayers'] ?? 11)) - 1);

                for ($i = 0; $i < 2; $i++) {
                    $tId = (int)($teamIds[$i] ?? 0);
                    $tName = trim((string)($teams[$i] ?? ''));
                    if ($tId <= 0 && $tName !== '') {
                        $tLookup = $pdo->prepare("SELECT id FROM teams WHERE LOWER(TRIM(name)) = LOWER(?) LIMIT 1");
                        $tLookup->execute([$tName]);
                        $tId = (int)$tLookup->fetchColumn();
                    }
                    if ($tId <= 0) continue;

                    $isWin = ($winner !== '' && strcasecmp($winner, 'tied') !== 0 && strcasecmp($winner, $tName) === 0) ? 1 : 0;
                    $isLoss = ($winner !== '' && strcasecmp($winner, 'tied') !== 0 && strcasecmp($winner, $tName) !== 0) ? 1 : 0;
                    $isDraw = (strcasecmp($winner, 'tied') === 0) ? 1 : 0;

                    $runsScored = (int)($data['teamScoreboard'][$i]['totalRunScored'] ?? 0);
                    $wktsLost = (int)($data['teamScoreboard'][$i]['wicketFall'] ?? ($data['teamScoreboard'][$i]['totalWicket'] ?? 0));
                    $ballsFaced = (int)($data['teamScoreboard'][$i]['ballsPlayed'] ?? 0);
                    if ($wktsLost >= $allOutWkts) $ballsFaced = $maxBalls;

                    $oppIdx = 1 - $i;
                    $runsConc = (int)($data['teamScoreboard'][$oppIdx]['totalRunScored'] ?? 0);
                    $oppWkts = (int)($data['teamScoreboard'][$oppIdx]['wicketFall'] ?? ($data['teamScoreboard'][$oppIdx]['totalWicket'] ?? 0));
                    $ballsBowled = (int)($data['teamScoreboard'][$oppIdx]['ballsPlayed'] ?? 0);
                    if ($oppWkts >= $allOutWkts) $ballsBowled = $maxBalls;

                    $pdo->prepare("UPDATE teams SET
                        matches_played = GREATEST(0, matches_played + ?),
                        wins = GREATEST(0, wins + ?),
                        losses = GREATEST(0, losses + ?),
                        draws = GREATEST(0, draws + ?),
                        team_runs = GREATEST(0, team_runs + ?),
                        team_wicket = GREATEST(0, team_wicket + ?),
                        runs_scored = GREATEST(0, runs_scored + ?),
                        balls_faced = GREATEST(0, balls_faced + ?),
                        runs_conceded = GREATEST(0, runs_conceded + ?),
                        balls_bowled = GREATEST(0, balls_bowled + ?)
                        WHERE id = ?")->execute([
                            $sign * 1,
                            $sign * $isWin, $sign * $isLoss, $sign * $isDraw,
                            $sign * $runsScored, $sign * $wktsLost,
                            $sign * $runsScored, $sign * $ballsFaced,
                            $sign * $runsConc, $sign * $ballsBowled,
                            $tId
                        ]);

                    cricRecalcTeamRates($pdo, $tId);
                }
            }
        }

        if (!function_exists('cricResolveLineupPlayerId')) {
            /**
             * Resolve a Playing XI player's user ID from player_id, id, or unambiguous approved team squad match.
             */
            function cricResolveLineupPlayerId($pdo, array $p, int $teamId = 0): int {
                $rawId = $p['player_id'] ?? ($p['id'] ?? 0);
                if (is_numeric($rawId) && (int)$rawId > 0) {
                    return (int)$rawId;
                }
                $pName = trim((string)($p['name'] ?? ($p['playerName'] ?? '')));
                if ($teamId > 0 && $pName !== '') {
                    $st = $pdo->prepare("SELECT u.id FROM team_players tp JOIN users u ON u.id = tp.player_id WHERE tp.team_id = ? AND tp.status = 'approved' AND LOWER(TRIM(u.name)) = LOWER(?) LIMIT 2");
                    $st->execute([$teamId, $pName]);
                    $rows = $st->fetchAll(PDO::FETCH_COLUMN);
                    if (count($rows) === 1) {
                        return (int)$rows[0];
                    }
                }
                return 0;
            }
        }

        if (!function_exists('cricReconcilePlayerCareerFromMatches')) {
            /**
             * Backfill missing career stats (e.g. tournament matches stored with id or bowling-only matches) from completed matches.
             */
            function cricReconcilePlayerCareerFromMatches($pdo, int $pid): ?array {
                if ($pid <= 0) return null;
                $uSt = $pdo->prepare("SELECT id, bat_matches, bat_innings, bat_runs, bat_balls, bat_notouts, bat_highest, bat_hundreds, bat_fifties, bat_fours, bat_sixes, bowl_wickets, bowl_balls, bowl_runs, bowl_maidens, bowl_best_w, bowl_best_r, wins FROM users WHERE id = ? LIMIT 1");
                $uSt->execute([$pid]);
                $uRow = $uSt->fetch(PDO::FETCH_ASSOC);
                if (!$uRow) return null;

                $sum = [
                    'bat_matches' => 0, 'bat_innings' => 0, 'bat_runs' => 0, 'bat_balls' => 0,
                    'bat_notouts' => 0, 'bat_fours' => 0, 'bat_sixes' => 0, 'bat_highest' => 0,
                    'bat_hundreds' => 0, 'bat_fifties' => 0,
                    'bowl_wickets' => 0, 'bowl_balls' => 0, 'bowl_runs' => 0, 'bowl_maidens' => 0,
                    'bowl_best_w' => 0, 'bowl_best_r' => 0, 'wins' => 0
                ];

                $teamIdByName = [];
                $findTeamIdStmt = $pdo->prepare("SELECT id FROM teams WHERE LOWER(TRIM(name)) = LOWER(?) LIMIT 1");
                $mStmt = $pdo->query("SELECT id, team1, team2, winner, status, is_finalized, match_data FROM matches WHERE is_finalized = 1 OR status IN ('completed', 'finalized')");
                while ($mRow = $mStmt->fetch(PDO::FETCH_ASSOC)) {
                    $stLow = strtolower(trim((string)($mRow['status'] ?? '')));
                    $wLow = strtolower(trim((string)($mRow['winner'] ?? '')));
                    $data = json_decode((string)($mRow['match_data'] ?? ''), true);
                    if (!is_array($data) || !is_array($data['teamLineUp'] ?? null)) continue;

                    $verdict = trim((string)($data['verdict'] ?? ''));
                    $vLow = strtolower($verdict);
                    if (in_array($stLow, ['abandoned', 'cancelled', 'deleted'], true)
                        || in_array($wLow, ['abandoned', 'cancelled', 'no result'], true)
                        || preg_match('/\b(abandoned|cancelled|no result)\b/i', $verdict)) {
                        continue;
                    }

                    $teams = is_array($data['teams'] ?? null) ? $data['teams'] : [$mRow['team1'] ?? '', $mRow['team2'] ?? ''];
                    $teamIds = is_array($data['teamIds'] ?? null) ? $data['teamIds'] : [0, 0];
                    $winnerName = trim((string)($mRow['winner'] ?: ($data['winner'] ?? '')));
                    if ($winnerName === '' && ($wp = stripos($verdict, ' won')) !== false) {
                        $winnerName = trim(substr($verdict, 0, $wp));
                    } elseif ($winnerName === '' && strpos($vLow, 'tied') !== false) {
                        $winnerName = 'tied';
                    }

                    foreach ($data['teamLineUp'] as $teamIdx => $teamArr) {
                        if (!is_array($teamArr)) continue;
                        $tId = (int)($teamIds[$teamIdx] ?? 0);
                        $tName = trim((string)($teams[$teamIdx] ?? ''));
                        if ($tId <= 0 && $tName !== '') {
                            $tKey = strtolower($tName);
                            if (!array_key_exists($tKey, $teamIdByName)) {
                                $findTeamIdStmt->execute([$tName]);
                                $teamIdByName[$tKey] = (int)$findTeamIdStmt->fetchColumn();
                            }
                            $tId = $teamIdByName[$tKey];
                        }

                        $foundInMatch = false;
                        foreach ($teamArr as $p) {
                            if (!is_array($p)) continue;
                            if (cricResolveLineupPlayerId($pdo, $p, $tId) !== $pid) continue;

                            $foundInMatch = true;
                            $bRuns = (int)($p['runScored'] ?? 0);
                            $bBalls = (int)($p['ballFaced'] ?? 0);
                            $bInns = !empty($p['hasBatted']) ? 1 : 0;
                            $bNotOut = ($bInns > 0 && isset($p['status']) && in_array(strtolower(trim((string)$p['status'])), ['not out', 'playing'], true)) ? 1 : 0;

                            $bwlBalls = (int)($p['ballBowled'] ?? 0);
                            $bwlRuns = (int)($p['runGiven'] ?? 0);
                            $bwlWkts = (int)($p['wicketTaken'] ?? 0);
                            $bwlMaidens = (int)($p['maidenGiven'] ?? ($p['maidenOver'] ?? 0));

                            $sum['bat_matches'] += 1;
                            $sum['bat_innings'] += $bInns;
                            $sum['bat_runs'] += $bRuns;
                            $sum['bat_balls'] += $bBalls;
                            $sum['bat_notouts'] += $bNotOut;
                            $sum['bat_fours'] += (int)($p['fourHitted'] ?? 0);
                            $sum['bat_sixes'] += (int)($p['sixHitted'] ?? 0);
                            if ($bRuns > $sum['bat_highest']) $sum['bat_highest'] = $bRuns;
                            if ($bRuns >= 100) $sum['bat_hundreds'] += 1;
                            elseif ($bRuns >= 50) $sum['bat_fifties'] += 1;

                            $sum['bowl_wickets'] += $bwlWkts;
                            $sum['bowl_balls'] += $bwlBalls;
                            $sum['bowl_runs'] += $bwlRuns;
                            $sum['bowl_maidens'] += $bwlMaidens;
                            if ($bwlWkts > $sum['bowl_best_w'] || ($bwlWkts > 0 && $bwlWkts === $sum['bowl_best_w'] && $bwlRuns < $sum['bowl_best_r'])) {
                                $sum['bowl_best_w'] = $bwlWkts;
                                $sum['bowl_best_r'] = $bwlRuns;
                            }
                            if ($winnerName !== '' && strcasecmp($winnerName, 'tied') !== 0 && $tName !== '' && strcasecmp($winnerName, $tName) === 0) {
                                $sum['wins'] += 1;
                            }
                            break;
                        }
                        if ($foundInMatch) break;
                    }
                }

                $needsSync = ($sum['bat_matches'] > (int)$uRow['bat_matches'])
                    || ($sum['bat_innings'] > (int)$uRow['bat_innings'])
                    || ($sum['bat_runs'] > (int)$uRow['bat_runs'])
                    || ($sum['bat_highest'] > (int)$uRow['bat_highest'])
                    || ($sum['bowl_wickets'] > (int)$uRow['bowl_wickets'])
                    || ($sum['bowl_balls'] > (int)$uRow['bowl_balls'])
                    || ($sum['bowl_runs'] > (int)$uRow['bowl_runs'])
                    || ($sum['wins'] > (int)$uRow['wins'])
                    || ($sum['bowl_best_w'] > (int)$uRow['bowl_best_w'])
                    || ($sum['bowl_best_w'] > 0 && $sum['bowl_best_w'] === (int)$uRow['bowl_best_w'] && $sum['bowl_best_r'] < (int)$uRow['bowl_best_r']);

                if (!$needsSync) return null;

                $merged = [];
                foreach (['bat_matches','bat_innings','bat_runs','bat_balls','bat_notouts','bat_highest','bat_hundreds','bat_fifties','bat_fours','bat_sixes','bowl_wickets','bowl_balls','bowl_runs','bowl_maidens','wins'] as $col) {
                    $merged[$col] = max((int)$uRow[$col], $sum[$col]);
                }
                $currBestW = (int)$uRow['bowl_best_w'];
                $currBestR = (int)$uRow['bowl_best_r'];
                if ($sum['bowl_best_w'] > $currBestW || ($sum['bowl_best_w'] > 0 && $sum['bowl_best_w'] === $currBestW && $sum['bowl_best_r'] < $currBestR)) {
                    $merged['bowl_best_w'] = $sum['bowl_best_w'];
                    $merged['bowl_best_r'] = $sum['bowl_best_r'];
                } else {
                    $merged['bowl_best_w'] = $currBestW;
                    $merged['bowl_best_r'] = $currBestR;
                }

                $up = $pdo->prepare("UPDATE users SET
                    bat_matches = ?, bat_innings = ?, bat_runs = ?, bat_balls = ?, bat_notouts = ?,
                    bat_highest = ?, bat_hundreds = ?, bat_fifties = ?, bat_fours = ?, bat_sixes = ?,
                    bowl_wickets = ?, bowl_balls = ?, bowl_runs = ?, bowl_maidens = ?,
                    bowl_best_w = ?, bowl_best_r = ?, wins = ?
                    WHERE id = ?");
                $up->execute([
                    $merged['bat_matches'], $merged['bat_innings'], $merged['bat_runs'], $merged['bat_balls'], $merged['bat_notouts'],
                    $merged['bat_highest'], $merged['bat_hundreds'], $merged['bat_fifties'], $merged['bat_fours'], $merged['bat_sixes'],
                    $merged['bowl_wickets'], $merged['bowl_balls'], $merged['bowl_runs'], $merged['bowl_maidens'],
                    $merged['bowl_best_w'], $merged['bowl_best_r'], $merged['wins'], $pid
                ]);
                cricRecalcPlayerDerivedStats($pdo, $pid);

                $refQ = $pdo->prepare("SELECT bat_matches, bat_innings, bat_runs, bat_balls, bat_notouts, bat_highest, bat_hundreds, bat_fifties, bat_fours, bat_sixes, bowl_wickets, bowl_balls, bowl_runs, bowl_maidens, bowl_best_w, bowl_best_r, wins, strike_rate, economy, batting_average, bowling_average, mvp_points, win_percentage FROM users WHERE id = ? LIMIT 1");
                $refQ->execute([$pid]);
                return $refQ->fetch(PDO::FETCH_ASSOC) ?: $merged;
            }
        }

        if (!function_exists('cricAdjustMatchStats')) {
            /**
             * Adjust accumulated global player & team career stats by -1 (delete rollback) or +1 (restore re-apply).
             */
            function cricAdjustMatchStats($pdo, array $matchRow, int $direction = -1) {
                if ((int)($matchRow['is_finalized'] ?? 0) !== 1) return;
                $sign = $direction < 0 ? -1 : 1;
                $rawMd = $matchRow['match_data'] ?? '';
                $data = is_array($rawMd) ? $rawMd : json_decode((string)$rawMd, true);
                if (!is_array($data)) return;

                $teams = is_array($data['teams'] ?? null) ? $data['teams'] : [$matchRow['team1'] ?? '', $matchRow['team2'] ?? ''];
                $winner = trim((string)($matchRow['winner'] ?? ($data['winner'] ?? '')));
                $verdict = trim((string)($data['verdict'] ?? ''));
                $isAband = stripos($winner, 'abandon') !== false || stripos($winner, 'no result') !== false
                    || stripos($verdict, 'abandon') !== false || stripos($verdict, 'no result') !== false
                    || in_array(strtolower(trim((string)($matchRow['status'] ?? ''))), ['abandoned', 'cancelled'], true);
                if ($isAband) return;

                if (is_array($data['teamLineUp'] ?? null)) {
                    $stUserAdj = $pdo->prepare("UPDATE users SET
                        bat_matches = GREATEST(0, bat_matches + ?),
                        bat_innings = GREATEST(0, bat_innings + ?),
                        bat_runs = GREATEST(0, bat_runs + ?),
                        bat_balls = GREATEST(0, bat_balls + ?),
                        bat_notouts = GREATEST(0, bat_notouts + ?),
                        bat_fours = GREATEST(0, bat_fours + ?),
                        bat_sixes = GREATEST(0, bat_sixes + ?),
                        bat_hundreds = GREATEST(0, bat_hundreds + ?),
                        bat_fifties = GREATEST(0, bat_fifties + ?),
                        bowl_wickets = GREATEST(0, bowl_wickets + ?),
                        bowl_balls = GREATEST(0, bowl_balls + ?),
                        bowl_runs = GREATEST(0, bowl_runs + ?),
                        bowl_maidens = GREATEST(0, bowl_maidens + ?),
                        wins = GREATEST(0, wins + ?)
                        WHERE id = ?");

                    $teamIds = is_array($data['teamIds'] ?? null) ? $data['teamIds'] : [0, 0];
                    foreach ($data['teamLineUp'] as $teamIdx => $teamArr) {
                        if (!is_array($teamArr)) continue;
                        $playerTeamId = (int)($teamIds[$teamIdx] ?? 0);
                        $playerTeamName = trim((string)($teams[$teamIdx] ?? ''));
                        $isWinForPlayer = ($winner !== '' && strcasecmp($winner, 'tied') !== 0 && strcasecmp($winner, $playerTeamName) === 0) ? 1 : 0;

                        foreach ($teamArr as $p) {
                            if (!is_array($p)) continue;
                            $pid = cricResolveLineupPlayerId($pdo, $p, $playerTeamId);
                            if ($pid <= 0) continue;
                            $bRuns = (int)($p['runScored'] ?? 0);
                            $bBalls = (int)($p['ballFaced'] ?? 0);
                            $bFours = (int)($p['fourHitted'] ?? 0);
                            $bSixes = (int)($p['sixHitted'] ?? 0);
                            $bInns = (!empty($p['hasBatted'])) ? 1 : 0;
                            $bNotOut = ($bInns > 0 && isset($p['status']) && in_array(strtolower((string)$p['status']), ['not out', 'playing'], true)) ? 1 : 0;
                            $bHundreds = $bRuns >= 100 ? 1 : 0;
                            $bFifties = ($bRuns >= 50 && $bRuns < 100) ? 1 : 0;

                            $bwlBalls = (int)($p['ballBowled'] ?? 0);
                            $bwlRuns = (int)($p['runGiven'] ?? 0);
                            $bwlWkts = (int)($p['wicketTaken'] ?? 0);
                            $bwlMaidens = (int)($p['maidenGiven'] ?? ($p['maidenOver'] ?? 0));

                            $stUserAdj->execute([
                                $sign * 1, $sign * $bInns, $sign * $bRuns, $sign * $bBalls, $sign * $bNotOut,
                                $sign * $bFours, $sign * $bSixes, $sign * $bHundreds, $sign * $bFifties,
                                $sign * $bwlWkts, $sign * $bwlBalls, $sign * $bwlRuns, $sign * $bwlMaidens,
                                $sign * $isWinForPlayer, $pid
                            ]);

                            if ($sign > 0) {
                                $pdo->prepare("UPDATE users SET bat_highest = GREATEST(bat_highest, ?) WHERE id = ?")->execute([$bRuns, $pid]);
                                $bestStmt = $pdo->prepare("SELECT bowl_best_w, bowl_best_r FROM users WHERE id = ? LIMIT 1");
                                $bestStmt->execute([$pid]);
                                if ($best = $bestStmt->fetch(PDO::FETCH_ASSOC)) {
                                    $currW = (int)$best['bowl_best_w'];
                                    $currR = (int)$best['bowl_best_r'];
                                    if ($bwlWkts > $currW || ($bwlWkts > 0 && $bwlWkts === $currW && ($currR === 0 || $bwlRuns < $currR))) {
                                        $pdo->prepare("UPDATE users SET bowl_best_w = ?, bowl_best_r = ? WHERE id = ?")->execute([$bwlWkts, $bwlRuns, $pid]);
                                    }
                                }
                            }
                            cricRecalcPlayerDerivedStats($pdo, $pid);
                        }
                    }
                }

                cricAdjustTeamStatsForMatch($pdo, $matchRow, $direction);
            }
        }

        /**
         * Roll back accumulated global player & team career stats when a finalized match is deleted.
         */
        function cricRollbackDeletedMatchStats($pdo, array $matchRow) {
            cricAdjustMatchStats($pdo, $matchRow, -1);
        }

        if (!function_exists('cricReapplyRestoredMatchStats')) {
            /**
             * Re-apply accumulated global player & team career stats when a deleted finalized match is restored.
             */
            function cricReapplyRestoredMatchStats($pdo, array $matchRow) {
                cricAdjustMatchStats($pdo, $matchRow, 1);
            }
        }
    }

    if (!function_exists('cricEnsureRecoveryVaultTable')) {
        function cricEnsureRecoveryVaultTable($pdo) {
            static $done = false;
            if ($done) return;
            $pdo->exec("CREATE TABLE IF NOT EXISTS `admin_recovery_vault` (
                `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `entity_type` VARCHAR(32) NOT NULL,
                `entity_id` INT NOT NULL DEFAULT 0,
                `entity_code` VARCHAR(32) DEFAULT NULL,
                `title` VARCHAR(255) NOT NULL DEFAULT '',
                `snapshot_kind` VARCHAR(20) NOT NULL DEFAULT 'deleted',
                `snapshot_json` LONGTEXT NOT NULL,
                `deleted_by` INT DEFAULT NULL,
                `source` VARCHAR(40) NOT NULL DEFAULT 'admin',
                `status` VARCHAR(20) NOT NULL DEFAULT 'recoverable',
                `restored_entity_id` INT DEFAULT NULL,
                `restored_at` TIMESTAMP NULL DEFAULT NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_vault_type_status` (`entity_type`, `status`),
                KEY `idx_vault_entity` (`entity_type`, `entity_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $done = true;
        }
    }

    if (!function_exists('cricSnapshotForRecovery')) {
        function cricSnapshotForRecovery($pdo, $entityType, $entityId, $title, array $snapshot, $deletedBy = null, $source = 'admin', $kind = 'deleted', $code = '') {
            try {
                if (!$pdo->inTransaction()) {
                    cricEnsureRecoveryVaultTable($pdo);
                }
                $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                if ($json === false) return false;
                $stmt = $pdo->prepare("INSERT INTO `admin_recovery_vault`
                    (entity_type, entity_id, entity_code, title, snapshot_kind, snapshot_json, deleted_by, source, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'recoverable')");
                $stmt->execute([
                    substr((string)$entityType, 0, 32),
                    (int)$entityId,
                    $code !== '' ? substr((string)$code, 0, 32) : null,
                    mb_substr((string)$title, 0, 250, 'UTF-8'),
                    in_array($kind, ['deleted', 'backup'], true) ? $kind : 'deleted',
                    $json,
                    $deletedBy ? (int)$deletedBy : null,
                    substr((string)$source, 0, 40)
                ]);
                return (int)$pdo->lastInsertId();
            } catch (Throwable $ignore) {
                return false;
            }
        }
    }

    if (!function_exists('cricLogTechnicalError')) {
        function cricLogTechnicalError($pdo, $message, $source = null, $lineno = null, $colno = null, $stackTrace = null, $userId = null) {
            static $notifyingErr = false;
            try {
                $stmt = $pdo->prepare("INSERT INTO `errors` (user_id, message, source, lineno, colno, stack_trace, status) VALUES (?, ?, ?, ?, ?, ?, 'pending')");
                $cleanMsg = mb_substr(trim((string)$message) ?: 'Unknown technical error', 0, 4000, 'UTF-8');
                $stmt->execute([
                    $userId ? (int)$userId : null,
                    $cleanMsg,
                    $source ? mb_substr((string)$source, 0, 250, 'UTF-8') : null,
                    $lineno !== null ? (int)$lineno : null,
                    $colno !== null ? (int)$colno : null,
                    $stackTrace ? mb_substr((string)$stackTrace, 0, 12000, 'UTF-8') : null
                ]);
                $errId = (int)$pdo->lastInsertId();
                if (!$notifyingErr && function_exists('cricNotifyAdmins')) {
                    $notifyingErr = true;
                    cricNotifyAdmins(
                        $pdo,
                        'system_error',
                        $errId > 0 ? $errId : null,
                        'Backend technical error',
                        mb_substr($cleanMsg, 0, 220) . ($source ? " ({$source})" : ''),
                        false
                    );
                    $notifyingErr = false;
                }
                return true;
            } catch (Throwable $ignore) {
                $notifyingErr = false;
                return false;
            }
        }
    }

    if (!function_exists('cricEnsureAnnouncementExtraCols')) {
        function cricEnsureAnnouncementExtraCols($pdo) {
            static $done = false;
            if ($done) return;
            try {
                $existing = $pdo->query("SHOW COLUMNS FROM `announcements`")->fetchAll(PDO::FETCH_COLUMN);
                $want = [
                    'tone' => "VARCHAR(20) NOT NULL DEFAULT 'info'",
                    'pinned' => "TINYINT(1) NOT NULL DEFAULT 0",
                    'cta_link' => "VARCHAR(255) DEFAULT NULL",
                    'start_date' => "DATE DEFAULT NULL",
                    'end_date' => "DATE DEFAULT NULL"
                ];
                foreach ($want as $col => $def) {
                    if (!in_array($col, $existing, true)) {
                        $pdo->exec("ALTER TABLE `announcements` ADD COLUMN `$col` $def");
                    }
                }
            } catch (Throwable $ignore) {}
            $done = true;
        }
    }

    if (!function_exists('cricEnsurePosterTemplatesTable')) {
        function cricEnsurePosterTemplatesTable($pdo) {
            static $done = false;
            if ($done) return;
            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS `poster_templates` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `poster_type` varchar(20) NOT NULL DEFAULT 'mvp',
                    `name` varchar(80) NOT NULL,
                    `preset_key` varchar(40) NOT NULL DEFAULT 'mvp_circle_hero',
                    `bg_image_url` varchar(255) NOT NULL,
                    `overlay_image_url` varchar(255) DEFAULT NULL,
                    `layout_json` text DEFAULT NULL,
                    `priority` int(11) NOT NULL DEFAULT 0,
                    `status` varchar(20) NOT NULL DEFAULT 'active',
                    `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                    PRIMARY KEY (`id`),
                    KEY `idx_poster_type_status` (`poster_type`,`status`,`priority`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
            } catch (Throwable $ignore) {}
            $done = true;
        }
    }

    if (!function_exists('cricDefaultPromoAnnSettings')) {
        function cricDefaultPromoAnnSettings() {
            return [
                'banners_enabled' => 'true',
                'banners_max_count' => '10',
                'banners_autoplay_seconds' => '5',
                'banners_track_clicks' => 'true',
                'banners_show_arrows' => 'true',
                'posters_custom_only' => 'false',
                'announcements_enabled' => 'true',
                'announcements_display_style' => 'banner',
                'announcements_show_home' => 'true',
                'announcements_dismissible' => 'true',
                'announcements_push_inbox' => 'true'
            ];
        }
    }

    if (!function_exists('cricGetSystemSettingsMap')) {
        function cricGetSystemSettingsMap($pdo, array $defaults = []) {
            $out = $defaults;
            try {
                foreach ($pdo->query("SELECT setting_key, setting_value FROM `system_settings`") as $r) {
                    $out[$r['setting_key']] = $r['setting_value'];
                }
            } catch (Throwable $ignore) {}
            return $out;
        }
    }

    if (!function_exists('cricBuildMatchVerdictWithMargin')) {
        function cricBuildMatchVerdictWithMargin($winner, $existingVerdict, $matchData, $team1 = '', $team2 = '') {
            $winnerTrim = trim((string)$winner);
            $existingTrim = trim((string)$existingVerdict);
            $md = is_array($matchData) ? $matchData : [];

            if (strcasecmp($winnerTrim, 'abandoned') === 0 || preg_match('/abandoned|cancelled|no result/i', $winnerTrim)) {
                return ($existingTrim !== '' && preg_match('/abandoned|cancelled|no result/i', $existingTrim))
                    ? $existingTrim
                    : 'Match Abandoned (No Result)';
            }
            if (strcasecmp($winnerTrim, 'tied') === 0 || preg_match('/\btied\b/i', $winnerTrim)) {
                return ($existingTrim !== '' && stripos($existingTrim, 'super over') !== false) ? $existingTrim : 'Match Tied';
            }
            if ($winnerTrim === '') {
                if ($existingTrim !== '' && stripos($existingTrim, 'super over') !== false) return $existingTrim;
                return '';
            }

            if ($existingTrim !== '' && stripos($existingTrim, 'super over') !== false) {
                return $existingTrim;
            }
            $cleanWinner = trim(preg_replace('/\s+won(?:\s+by\s+.*)?$/i', '', $winnerTrim));
            if ($existingTrim !== '' && preg_match('/^(.+?)\s+won\s+by\s+\d+\s*(?:runs?|wickets?|wkts?|balls?)/i', $existingTrim, $mEx)) {
                if (strcasecmp(trim($mEx[1]), $cleanWinner) === 0) {
                    return $existingTrim;
                }
            }

            $teams = (isset($md['teams']) && is_array($md['teams']) && count($md['teams']) >= 2)
                ? [trim((string)$md['teams'][0]), trim((string)$md['teams'][1])]
                : [trim((string)$team1), trim((string)$team2)];
            $sb = (isset($md['teamScoreboard']) && is_array($md['teamScoreboard'])) ? $md['teamScoreboard'] : [];
            if (count($sb) >= 2) {
                $firstTrack = 0;
                $secondTrack = 1;
                $firstBat = trim((string)($md['firstBat'] ?? ''));
                if ($firstBat !== '') {
                    foreach ([0, 1] as $idx) {
                        if ($teams[$idx] !== '' && strcasecmp($teams[$idx], $firstBat) === 0) {
                            $firstTrack = $idx;
                            $secondTrack = 1 - $idx;
                            break;
                        }
                    }
                } elseif (!empty($md['tossWonBy']) && !empty($md['tossDecision'])) {
                    $tossTeam = trim((string)$md['tossWonBy']);
                    $tossDec = strtolower(trim((string)$md['tossDecision']));
                    foreach ([0, 1] as $idx) {
                        if ($teams[$idx] !== '' && strcasecmp($teams[$idx], $tossTeam) === 0) {
                            $firstTrack = ($tossDec === 'bat') ? $idx : (1 - $idx);
                            $secondTrack = 1 - $firstTrack;
                            break;
                        }
                    }
                }

                $firstRuns = (int)($sb[$firstTrack]['totalRunScored'] ?? 0);
                $secondRuns = (int)($sb[$secondTrack]['totalRunScored'] ?? 0);
                $secondWkts = (int)($sb[$secondTrack]['wicketFall'] ?? ($sb[$secondTrack]['totalWicket'] ?? 0));
                $maxWkts = max(1, (int)($md['noOfPlayers'] ?? ($md['playersPerTeam'] ?? 11)) - 1);

                if ($teams[$firstTrack] !== '' && strcasecmp($cleanWinner, $teams[$firstTrack]) === 0 && $firstRuns > $secondRuns) {
                    $runDiff = $firstRuns - $secondRuns;
                    return $cleanWinner . ' won by ' . $runDiff . ($runDiff === 1 ? ' run' : ' runs');
                }
                if ($teams[$secondTrack] !== '' && strcasecmp($cleanWinner, $teams[$secondTrack]) === 0 && $secondRuns > $firstRuns) {
                    $wktsLeft = max(1, $maxWkts - $secondWkts);
                    return $cleanWinner . ' won by ' . $wktsLeft . ($wktsLeft === 1 ? ' wicket' : ' wickets');
                }
            }

            return preg_match('/\bwon\b/i', $winnerTrim) ? $winnerTrim : ($cleanWinner . ' won');
        }
    }

    
} catch (PDOException $e) {
    header("Content-Type: application/json");
    echo json_encode(["status" => "error", "message" => "Database connection failed: " . $e->getMessage()]);
    exit();
}
?>
