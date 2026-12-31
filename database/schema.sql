-- MariaDB dump 10.19  Distrib 10.4.32-MariaDB, for Win64 (AMD64)
--
-- Host: 127.0.0.1    Database: cricketdep
-- ------------------------------------------------------
-- Server version	10.4.32-MariaDB

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

--
-- Table structure for table `activity_logs`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `activity_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL,
  `action` varchar(255) NOT NULL,
  `ip_address` varchar(50) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `admin_notifications`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `admin_notifications` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `kind` varchar(40) NOT NULL DEFAULT 'ground_added',
  `ref_id` int(11) DEFAULT NULL,
  `title` varchar(160) NOT NULL,
  `message` varchar(400) NOT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `admin_notif_unread` (`is_read`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `announcements`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `announcements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `content` text NOT NULL,
  `status` varchar(20) DEFAULT 'active',
  `target_role` varchar(50) DEFAULT 'all',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `auth_credentials`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `auth_credentials` (
  `user_id` int(11) NOT NULL,
  `email` varchar(254) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `email` (`email`),
  CONSTRAINT `auth_credentials_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `auth_firebase`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `auth_firebase` (
  `firebase_uid` varchar(128) NOT NULL,
  `user_id` int(11) NOT NULL,
  `provider` varchar(40) NOT NULL DEFAULT '',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`firebase_uid`),
  KEY `firebase_user_id` (`user_id`),
  CONSTRAINT `auth_firebase_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `auth_google`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `auth_google` (
  `google_sub` varchar(255) NOT NULL,
  `user_id` int(11) NOT NULL,
  `email` varchar(254) NOT NULL,
  PRIMARY KEY (`google_sub`),
  UNIQUE KEY `user_id` (`user_id`),
  UNIQUE KEY `email` (`email`),
  CONSTRAINT `auth_google_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `auth_rate`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `auth_rate` (
  `bucket` char(64) NOT NULL,
  `attempts` int(11) NOT NULL,
  `expires_at` datetime NOT NULL,
  PRIMARY KEY (`bucket`)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `auth_tokens`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `auth_tokens` (
  `token_hash` char(64) NOT NULL,
  `purpose` varchar(20) NOT NULL,
  `email` varchar(254) NOT NULL,
  `payload` longtext NOT NULL,
  `expires_at` datetime NOT NULL,
  PRIMARY KEY (`token_hash`),
  KEY `token_expiry` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `banners`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `banners` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `image_url` mediumtext NOT NULL,
  `link` varchar(255) DEFAULT NULL,
  `status` varchar(20) DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `title` varchar(120) NOT NULL DEFAULT '',
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `priority` int(11) NOT NULL DEFAULT 0,
  `clicks` bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `community_comments`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `community_comments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `post_id` bigint(20) unsigned NOT NULL,
  `user_id` int(11) NOT NULL,
  `body` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `community_comments_post` (`post_id`,`id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `community_comments_ibfk_1` FOREIGN KEY (`post_id`) REFERENCES `community_posts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `community_comments_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `community_highlight_comments`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `community_highlight_comments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `highlight_key` varchar(80) NOT NULL,
  `user_id` int(11) NOT NULL,
  `body` varchar(280) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `community_hl_cmt` (`highlight_key`,`id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `community_highlight_comments_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `community_highlight_likes`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `community_highlight_likes` (
  `highlight_key` varchar(80) NOT NULL,
  `user_id` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`highlight_key`,`user_id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `community_highlight_likes_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `community_likes`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `community_likes` (
  `post_id` bigint(20) unsigned NOT NULL,
  `user_id` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`post_id`,`user_id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `community_likes_ibfk_1` FOREIGN KEY (`post_id`) REFERENCES `community_posts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `community_likes_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `community_messages`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `community_messages` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sender_id` int(11) NOT NULL,
  `recipient_id` int(11) NOT NULL,
  `body` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `community_message_pair` (`sender_id`,`recipient_id`,`id`),
  KEY `recipient_id` (`recipient_id`),
  CONSTRAINT `community_messages_ibfk_1` FOREIGN KEY (`sender_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `community_messages_ibfk_2` FOREIGN KEY (`recipient_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `community_posts`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `community_posts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `kind` enum('post','poll','looking') NOT NULL DEFAULT 'post',
  `title` varchar(160) NOT NULL DEFAULT '',
  `body` text NOT NULL,
  `city` varchar(100) NOT NULL DEFAULT '',
  `options_json` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `community_posts_feed` (`kind`,`created_at`),
  KEY `community_posts_user` (`user_id`,`created_at`),
  CONSTRAINT `community_posts_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `community_votes`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `community_votes` (
  `post_id` bigint(20) unsigned NOT NULL,
  `user_id` int(11) NOT NULL,
  `option_index` tinyint(3) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`post_id`,`user_id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `community_votes_ibfk_1` FOREIGN KEY (`post_id`) REFERENCES `community_posts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `community_votes_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `cricket_role_profiles`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `cricket_role_profiles` (
  `user_id` int(11) NOT NULL,
  `role` enum('scorer','umpire','commentator') NOT NULL,
  `status` enum('pending','approved','changes_requested') NOT NULL DEFAULT 'approved',
  `service_location` varchar(100) NOT NULL,
  `experience` varchar(400) NOT NULL,
  `availability` varchar(160) NOT NULL,
  `fees` varchar(100) NOT NULL DEFAULT '',
  `qualification` varchar(200) NOT NULL DEFAULT '',
  `contact_phone` varchar(30) DEFAULT NULL,
  `contact_email` varchar(160) DEFAULT NULL,
  `review_note` varchar(400) DEFAULT NULL,
  `submitted_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `fees_per_match` decimal(10,2) DEFAULT NULL,
  `fees_per_day` decimal(10,2) DEFAULT NULL,
  `experience_years` tinyint(3) unsigned DEFAULT NULL,
  `listing_photo` mediumtext DEFAULT NULL,
  PRIMARY KEY (`user_id`,`role`),
  KEY `cricket_role_directory` (`role`,`status`),
  KEY `cricket_role_review_queue` (`status`,`submitted_at`),
  KEY `reviewed_by` (`reviewed_by`),
  CONSTRAINT `cricket_role_profiles_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `cricket_role_profiles_ibfk_2` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `entity_view_events`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `entity_view_events` (
  `entity_type` enum('match','profile','tournament') NOT NULL,
  `entity_id` int(11) NOT NULL,
  `viewer_key` varchar(64) NOT NULL,
  `last_viewed` int(10) unsigned NOT NULL,
  PRIMARY KEY (`entity_type`,`entity_id`,`viewer_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `errors`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `errors` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL,
  `message` text NOT NULL,
  `source` varchar(255) DEFAULT NULL,
  `lineno` int(11) DEFAULT NULL,
  `colno` int(11) DEFAULT NULL,
  `stack_trace` text DEFAULT NULL,
  `status` varchar(20) DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `ground_bookings`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `ground_bookings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `ground_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `booking_date` date NOT NULL,
  `slot` enum('morning','afternoon','evening','full_day') NOT NULL,
  `rate_type` enum('match','hour','day') NOT NULL DEFAULT 'match',
  `estimated_fee` decimal(10,2) DEFAULT NULL,
  `team_name` varchar(120) DEFAULT NULL,
  `contact_phone` varchar(30) DEFAULT NULL,
  `notes` varchar(400) DEFAULT NULL,
  `status` enum('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  `decided_by` int(11) DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_gb_ground_date` (`ground_id`,`booking_date`,`status`),
  KEY `idx_gb_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `ground_listing_details`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `ground_listing_details` (
  `ground_id` int(11) NOT NULL,
  `owner_user_id` int(11) DEFAULT NULL,
  `contact_name` varchar(120) NOT NULL DEFAULT '',
  `contact_phone` varchar(40) NOT NULL DEFAULT '',
  `fee_per_match` decimal(10,2) DEFAULT NULL,
  `fee_per_day` decimal(10,2) DEFAULT NULL,
  `availability` varchar(255) NOT NULL DEFAULT '',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `fee_per_hour` decimal(10,2) DEFAULT NULL,
  `services` text DEFAULT NULL,
  `ground_size` varchar(120) NOT NULL DEFAULT '',
  `description` varchar(600) NOT NULL DEFAULT '',
  `map_link` varchar(500) NOT NULL DEFAULT '',
  PRIMARY KEY (`ground_id`),
  KEY `ground_listing_owner` (`owner_user_id`),
  CONSTRAINT `ground_listing_ground_fk` FOREIGN KEY (`ground_id`) REFERENCES `grounds` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `ground_media`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `ground_media` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ground_id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `image_url` varchar(500) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `ground_media_ground` (`ground_id`,`id`),
  CONSTRAINT `ground_media_ground_fk` FOREIGN KEY (`ground_id`) REFERENCES `grounds` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `ground_review_photos`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `ground_review_photos` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `review_id` bigint(20) unsigned NOT NULL,
  `image_url` varchar(500) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `ground_review_photo_review` (`review_id`,`id`),
  CONSTRAINT `ground_review_photo_fk` FOREIGN KEY (`review_id`) REFERENCES `ground_reviews` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `ground_reviews`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `ground_reviews` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ground_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `rating` tinyint(3) unsigned NOT NULL,
  `comment` varchar(1200) NOT NULL DEFAULT '',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `ground_review_once` (`ground_id`,`user_id`),
  KEY `ground_review_feed` (`ground_id`,`created_at`),
  KEY `ground_reviews_user_fk` (`user_id`),
  CONSTRAINT `ground_reviews_ground_fk` FOREIGN KEY (`ground_id`) REFERENCES `grounds` (`id`) ON DELETE CASCADE,
  CONSTRAINT `ground_reviews_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `grounds`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `grounds` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `normalized_name` varchar(150) NOT NULL,
  `area` varchar(100) DEFAULT NULL,
  `city` varchar(100) DEFAULT 'Nagpur',
  `address` varchar(255) DEFAULT NULL,
  `latitude` decimal(10,8) DEFAULT NULL,
  `longitude` decimal(11,8) DEFAULT NULL,
  `photo` longtext DEFAULT NULL,
  `pitch_type` varchar(50) DEFAULT 'Turf',
  `facilities` text DEFAULT NULL,
  `contact_details` varchar(100) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `status` varchar(20) DEFAULT 'approved',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_grounds_norm` (`normalized_name`),
  KEY `idx_grounds_name` (`name`),
  KEY `idx_grounds_city` (`city`),
  KEY `idx_grounds_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `live_match_viewers`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `live_match_viewers` (
  `match_id` int(11) NOT NULL,
  `viewer_key` varchar(64) NOT NULL,
  `last_seen` int(10) unsigned NOT NULL,
  PRIMARY KEY (`match_id`,`viewer_key`),
  KEY `idx_lmv_last_seen` (`last_seen`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `matches`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `matches` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `team1` varchar(100) NOT NULL,
  `team2` varchar(100) NOT NULL,
  `venue` varchar(255) NOT NULL,
  `start_time` varchar(50) NOT NULL,
  `status` varchar(20) DEFAULT 'upcoming',
  `winner` varchar(100) DEFAULT NULL,
  `match_data` longtext NOT NULL,
  `match_uuid` varchar(100) DEFAULT NULL,
  `is_finalized` tinyint(1) DEFAULT 0,
  `created_by` int(11) DEFAULT NULL,
  `primary_scorer_id` int(11) DEFAULT NULL,
  `assistant_scorer_ids` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `tournament_id` int(11) DEFAULT NULL,
  `series_id` int(11) DEFAULT NULL,
  `stage` varchar(50) DEFAULT 'League',
  `round_name` varchar(50) DEFAULT 'Round 1',
  `group_name` varchar(50) DEFAULT NULL,
  `match_order` int(11) DEFAULT 1,
  `ground_id` int(11) DEFAULT NULL,
  `umpire_user_id` int(11) DEFAULT NULL,
  `views` int(10) unsigned NOT NULL DEFAULT 0,
  `stream_url` varchar(500) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `match_uuid` (`match_uuid`),
  KEY `matches_umpire_status` (`umpire_user_id`,`status`),
  KEY `idx_matches_series_id` (`series_id`),
  CONSTRAINT `matches_umpire_user_fk` FOREIGN KEY (`umpire_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `matches_backup`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `matches_backup` (
  `id` int(11) NOT NULL DEFAULT 0,
  `title` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `team1` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `team2` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `venue` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `start_time` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `status` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT 'upcoming',
  `winner` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `match_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `match_uuid` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `is_finalized` tinyint(1) DEFAULT 0,
  `created_by` int(11) DEFAULT NULL,
  `primary_scorer_id` int(11) DEFAULT NULL,
  `assistant_scorer_ids` text CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `tournament_id` int(11) DEFAULT NULL,
  `series_id` int(11) DEFAULT NULL,
  `stage` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT 'League',
  `round_name` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT 'Round 1',
  `group_name` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `match_order` int(11) DEFAULT 1,
  `ground_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `official_opportunities`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `official_opportunities` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `posted_by` int(11) NOT NULL,
  `role` enum('scorer','umpire','commentator') NOT NULL,
  `title` varchar(160) NOT NULL,
  `match_date` date NOT NULL,
  `match_time` varchar(40) DEFAULT NULL,
  `city` varchar(100) NOT NULL,
  `ground_name` varchar(150) DEFAULT NULL,
  `fee_amount` decimal(10,2) DEFAULT NULL,
  `fee_unit` enum('match','day','hour') NOT NULL DEFAULT 'match',
  `description` varchar(500) DEFAULT NULL,
  `slots` int(11) NOT NULL DEFAULT 1,
  `status` enum('open','closed') NOT NULL DEFAULT 'open',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_opp_role_status` (`role`,`status`),
  KEY `idx_opp_city` (`city`),
  KEY `idx_opp_date` (`match_date`),
  KEY `idx_opp_owner` (`posted_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `official_opportunity_applications`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `official_opportunity_applications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `opportunity_id` int(11) NOT NULL,
  `applicant_user_id` int(11) NOT NULL,
  `note` varchar(300) DEFAULT NULL,
  `status` enum('pending','accepted','rejected') NOT NULL DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `decided_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_opp_user` (`opportunity_id`,`applicant_user_id`),
  KEY `idx_opp_app_user` (`applicant_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `official_reviews`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `official_reviews` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `official_user_id` int(11) NOT NULL,
  `reviewer_user_id` int(11) NOT NULL,
  `reviewer_name` varchar(120) NOT NULL,
  `rating` tinyint(4) NOT NULL,
  `comment` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_official_reviewer` (`official_user_id`,`reviewer_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `opponent_challenge_requests`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `opponent_challenge_requests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `challenge_id` bigint(20) unsigned NOT NULL,
  `challenger_user_id` int(11) NOT NULL,
  `challenger_team_id` int(11) DEFAULT NULL,
  `challenger_team_name` varchar(120) NOT NULL DEFAULT '',
  `message` varchar(300) NOT NULL DEFAULT '',
  `status` enum('pending','accepted','declined') NOT NULL DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_opp_req` (`challenge_id`,`challenger_user_id`),
  KEY `fk_oppr_user` (`challenger_user_id`),
  CONSTRAINT `fk_oppr_challenge` FOREIGN KEY (`challenge_id`) REFERENCES `opponent_challenges` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_oppr_user` FOREIGN KEY (`challenger_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `opponent_challenges`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `opponent_challenges` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `team_id` int(11) DEFAULT NULL,
  `team_name` varchar(120) NOT NULL DEFAULT '',
  `city` varchar(100) NOT NULL DEFAULT '',
  `ground_name` varchar(160) NOT NULL DEFAULT '',
  `match_date` date NOT NULL,
  `time_slot` enum('morning','afternoon','evening','flexible') NOT NULL DEFAULT 'morning',
  `overs` varchar(30) NOT NULL DEFAULT 'T20',
  `ball_type` enum('tennis','leather','other') NOT NULL DEFAULT 'tennis',
  `fee_split` varchar(80) NOT NULL DEFAULT 'Split Ground Fee',
  `notes` varchar(500) NOT NULL DEFAULT '',
  `status` enum('open','matched','closed') NOT NULL DEFAULT 'open',
  `accepted_request_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_opp_status_date` (`status`,`match_date`),
  KEY `idx_opp_city_ball` (`city`,`ball_type`),
  KEY `fk_opp_user` (`user_id`),
  CONSTRAINT `fk_opp_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `player_badges`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `player_badges` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `player_id` int(11) NOT NULL,
  `badge_key` varchar(64) NOT NULL,
  `badge_name` varchar(100) NOT NULL,
  `category` varchar(32) NOT NULL DEFAULT 'match_award',
  `match_id` int(11) NOT NULL DEFAULT 0,
  `match_title` varchar(255) DEFAULT NULL,
  `meta_text` varchar(255) DEFAULT NULL,
  `unlocked_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_player_badge_match` (`player_id`,`badge_key`,`match_id`),
  KEY `idx_player_id` (`player_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `reports`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `reports` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `type` varchar(50) NOT NULL,
  `item_id` int(11) DEFAULT NULL,
  `description` text NOT NULL,
  `reported_by` varchar(100) DEFAULT NULL,
  `status` varchar(20) DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `scouting_shortlists`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `scouting_shortlists` (
  `scout_user_id` int(11) NOT NULL,
  `player_id` int(11) NOT NULL,
  `target_team_id` int(11) DEFAULT NULL,
  `note` varchar(200) NOT NULL DEFAULT '',
  `status` enum('shortlisted','invited','joined') NOT NULL DEFAULT 'shortlisted',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`scout_user_id`,`player_id`),
  KEY `fk_scout_player` (`player_id`),
  CONSTRAINT `fk_scout_player` FOREIGN KEY (`player_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_scout_user` FOREIGN KEY (`scout_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `series`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `series` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `status` varchar(20) DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `team1` varchar(120) DEFAULT NULL,
  `team2` varchar(120) DEFAULT NULL,
  `team1_id` int(11) DEFAULT NULL,
  `team2_id` int(11) DEFAULT NULL,
  `total_matches` int(11) NOT NULL DEFAULT 3,
  `overs` int(11) NOT NULL DEFAULT 20,
  `format` varchar(40) DEFAULT 'Bilateral',
  `ball_type` varchar(40) DEFAULT 'Leather',
  `venue` varchar(150) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `match_type` varchar(40) DEFAULT 'Limited Overs',
  `balls_per_over` int(11) NOT NULL DEFAULT 6,
  `pitch_type` varchar(40) DEFAULT 'Turf',
  `category` varchar(40) DEFAULT 'Open',
  `visibility` varchar(20) DEFAULT 'public',
  `city` varchar(80) DEFAULT NULL,
  `ground_id` int(11) DEFAULT NULL,
  `rules_json` text DEFAULT NULL,
  `umpire_user_id` int(11) DEFAULT NULL,
  `organizer_name` varchar(120) DEFAULT NULL,
  `organizer_contact` varchar(40) DEFAULT NULL,
  `start_date` varchar(20) DEFAULT NULL,
  `start_time` varchar(10) DEFAULT '09:00',
  `match_gap_days` int(11) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `system_settings`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `system_settings` (
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text NOT NULL,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `team_followers`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `team_followers` (
  `team_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `followed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`team_id`,`user_id`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `team_join_requests`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `team_join_requests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `team_id` int(11) NOT NULL,
  `player_id` int(11) NOT NULL,
  `status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `requested_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `decided_by` int(11) DEFAULT NULL,
  `decided_at` timestamp NULL DEFAULT NULL,
  `pending_player_id` int(11) GENERATED ALWAYS AS (case when `status` = 'pending' then `player_id` end) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `one_pending_request` (`team_id`,`pending_player_id`),
  KEY `requester_inbox` (`player_id`,`status`),
  KEY `team_requests` (`team_id`,`status`,`requested_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `team_players`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `team_players` (
  `team_id` int(11) NOT NULL,
  `player_id` int(11) NOT NULL,
  `is_captain` tinyint(1) DEFAULT 0,
  `is_vice_captain` tinyint(1) DEFAULT 0,
  `is_bench` tinyint(1) DEFAULT 0,
  `role` varchar(20) DEFAULT 'member',
  `status` varchar(20) DEFAULT 'approved',
  PRIMARY KEY (`team_id`,`player_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `teams`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `teams` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `abbreviation` varchar(50) DEFAULT NULL,
  `home_ground` varchar(255) DEFAULT NULL,
  `ground_id` int(11) DEFAULT NULL,
  `color` varchar(50) DEFAULT '#dc2626',
  `captain` varchar(100) DEFAULT NULL,
  `logo` longtext DEFAULT NULL,
  `description` text DEFAULT NULL,
  `address` varchar(255) DEFAULT NULL,
  `city` varchar(100) DEFAULT NULL,
  `district` varchar(100) DEFAULT NULL,
  `matches_played` int(11) DEFAULT 0,
  `wins` int(11) DEFAULT 0,
  `win_percentage` decimal(5,2) DEFAULT 0.00,
  `is_verified` tinyint(1) DEFAULT 0,
  `status` varchar(20) DEFAULT 'pending_approval',
  `qr_code_id` varchar(50) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `losses` int(11) DEFAULT 0,
  `draws` int(11) DEFAULT 0,
  `team_runs` int(11) DEFAULT 0,
  `team_wicket` int(11) DEFAULT 0,
  `runs_scored` int(11) DEFAULT 0,
  `balls_faced` int(11) DEFAULT 0,
  `runs_conceded` int(11) DEFAULT 0,
  `balls_bowled` int(11) DEFAULT 0,
  `nrr` decimal(5,2) DEFAULT 0.00,
  `owner_id` int(11) DEFAULT NULL,
  `latitude` decimal(10,8) DEFAULT NULL,
  `longitude` decimal(11,8) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `name` (`name`),
  UNIQUE KEY `qr_code_id` (`qr_code_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `tournament_announcements`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `tournament_announcements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `tournament_id` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `content` text NOT NULL,
  `pinned` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `tournament_awards`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `tournament_awards` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `tournament_id` int(11) NOT NULL,
  `award_name` varchar(100) NOT NULL,
  `winner_name` varchar(100) DEFAULT NULL,
  `winner_team` varchar(100) DEFAULT NULL,
  `winner_player_id` int(11) DEFAULT NULL,
  `stats_summary` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `tournament_roles`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `tournament_roles` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `tournament_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `roles` varchar(100) NOT NULL DEFAULT 'organizer',
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_tourn_user` (`tournament_id`,`user_id`),
  KEY `idx_tourn_id` (`tournament_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `tournament_teams`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `tournament_teams` (
  `tournament_id` int(11) NOT NULL,
  `team_id` int(11) NOT NULL,
  `status` varchar(20) DEFAULT 'approved',
  `group_name` varchar(50) DEFAULT 'Group A',
  `squad_locked` tinyint(1) DEFAULT 0,
  `registered_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `manual_points` int(11) DEFAULT 0,
  `manual_nrr` decimal(6,3) DEFAULT 0.000,
  `adjustment_note` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`tournament_id`,`team_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `tournaments`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `tournaments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `teams_count` int(11) DEFAULT 0,
  `matches_count` int(11) DEFAULT 0,
  `status` varchar(20) DEFAULT 'upcoming',
  `banner_url` longtext DEFAULT NULL,
  `type` varchar(50) DEFAULT 'T20',
  `start_date` varchar(50) DEFAULT NULL,
  `end_date` varchar(50) DEFAULT NULL,
  `venue` varchar(255) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `format` varchar(50) DEFAULT 'League',
  `win_points` int(11) DEFAULT 2,
  `tie_points` int(11) DEFAULT 1,
  `nr_points` int(11) DEFAULT 1,
  `loss_points` int(11) DEFAULT 0,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `logo_url` longtext DEFAULT NULL,
  `organizer_name` varchar(100) DEFAULT NULL,
  `organizer_contact` varchar(50) DEFAULT NULL,
  `organizer_email` varchar(100) DEFAULT NULL,
  `city` varchar(100) DEFAULT NULL,
  `privacy` varchar(20) DEFAULT 'public',
  `registration_start` varchar(50) DEFAULT NULL,
  `registration_deadline` varchar(50) DEFAULT NULL,
  `squad_lock_deadline` varchar(50) DEFAULT NULL,
  `squad_size` int(11) DEFAULT 15,
  `playing_xi_count` int(11) DEFAULT 11,
  `overs` int(11) DEFAULT 20,
  `ball_type` varchar(50) DEFAULT 'Leather',
  `match_rules` text DEFAULT NULL,
  `super_over_enabled` tinyint(1) DEFAULT 1,
  `tie_breaker` varchar(50) DEFAULT 'NRR',
  `is_archived` tinyint(1) DEFAULT 0,
  `current_stage` varchar(50) DEFAULT 'Registration',
  `champion_team_id` int(11) DEFAULT NULL,
  `runner_up_team_id` int(11) DEFAULT NULL,
  `potm_player_id` int(11) DEFAULT NULL,
  `ground_id` int(11) DEFAULT NULL,
  `views` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `user_followers`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `user_followers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `follower_id` int(11) NOT NULL,
  `following_id` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_follow` (`follower_id`,`following_id`),
  KEY `idx_follower` (`follower_id`),
  KEY `idx_following` (`following_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `user_notification_settings`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `user_notification_settings` (
  `user_id` int(11) NOT NULL,
  `tourn_officials` tinyint(1) NOT NULL DEFAULT 1,
  `tourn_same_organiser` tinyint(1) NOT NULL DEFAULT 1,
  `tourn_familiar_grounds` tinyint(1) NOT NULL DEFAULT 1,
  `tourn_news` tinyint(1) NOT NULL DEFAULT 1,
  `tourn_in_city` tinyint(1) NOT NULL DEFAULT 1,
  `conn_followed` tinyint(1) NOT NULL DEFAULT 1,
  `conn_team_follow` tinyint(1) NOT NULL DEFAULT 1,
  `feed_promotions` tinyint(1) NOT NULL DEFAULT 1,
  `feed_announcements` tinyint(1) NOT NULL DEFAULT 1,
  `feed_videos` tinyint(1) NOT NULL DEFAULT 1,
  `feed_reply` tinyint(1) NOT NULL DEFAULT 1,
  `dm_messages` tinyint(1) NOT NULL DEFAULT 1,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `user_notifications`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `user_notifications` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `event_key` varchar(100) NOT NULL,
  `message` text NOT NULL,
  `match_id` int(11) DEFAULT NULL,
  `leaderboard` varchar(12) DEFAULT NULL,
  `meta_json` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `read_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `notification_event` (`user_id`,`event_key`),
  KEY `notification_unread` (`user_id`,`read_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `users`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `mobile` varchar(20) NOT NULL,
  `email` varchar(100) DEFAULT NULL,
  `profile_image` longtext DEFAULT NULL,
  `role` varchar(20) DEFAULT 'user',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `status` varchar(20) DEFAULT 'active',
  `batting_style` varchar(50) DEFAULT 'Right Hand Batsman',
  `bowling_style` varchar(50) DEFAULT 'Right Arm Medium',
  `cricket_role` varchar(50) DEFAULT 'All Rounder',
  `jersey_number` varchar(10) DEFAULT '7',
  `favorite_shot` varchar(100) DEFAULT 'Cover Drive',
  `city` varchar(100) DEFAULT 'Nagpur',
  `state` varchar(100) DEFAULT 'Maharashtra',
  `dob` varchar(20) DEFAULT '1998-05-15',
  `cover_image` longtext DEFAULT NULL,
  `privacy_profile` varchar(20) DEFAULT 'public',
  `privacy_stats` varchar(20) DEFAULT 'public',
  `bat_matches` int(11) DEFAULT 0,
  `bat_innings` int(11) DEFAULT 0,
  `bat_runs` int(11) DEFAULT 0,
  `bat_balls` int(11) DEFAULT 0,
  `bat_notouts` int(11) DEFAULT 0,
  `bat_highest` int(11) DEFAULT 0,
  `bat_hundreds` int(11) DEFAULT 0,
  `bat_fifties` int(11) DEFAULT 0,
  `bat_fours` int(11) DEFAULT 0,
  `bat_sixes` int(11) DEFAULT 0,
  `bowl_wickets` int(11) DEFAULT 0,
  `bowl_balls` int(11) DEFAULT 0,
  `bowl_runs` int(11) DEFAULT 0,
  `bowl_maidens` int(11) DEFAULT 0,
  `bowl_best_w` int(11) DEFAULT 0,
  `bowl_best_r` int(11) DEFAULT 0,
  `strike_rate` decimal(5,2) DEFAULT 0.00,
  `economy` decimal(5,2) DEFAULT 0.00,
  `batting_average` decimal(5,2) DEFAULT 0.00,
  `bowling_average` decimal(5,2) DEFAULT 0.00,
  `mvp_points` int(11) DEFAULT 0,
  `wins` int(11) DEFAULT 0,
  `win_percentage` decimal(5,2) DEFAULT 0.00,
  `country` varchar(100) DEFAULT NULL,
  `profile_views` int(10) unsigned NOT NULL DEFAULT 0,
  `is_available` tinyint(1) NOT NULL DEFAULT 0,
  `availability_days` varchar(80) NOT NULL DEFAULT '',
  `availability_formats` varchar(80) NOT NULL DEFAULT '',
  `availability_note` varchar(160) NOT NULL DEFAULT '',
  `availability_updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mobile` (`mobile`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `venues`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `venues` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `location` varchar(255) DEFAULT NULL,
  `status` varchar(20) DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `poster_templates`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE IF NOT EXISTS `poster_templates` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping routines for database 'cricketdep'
--
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-12-27  2:41:13

