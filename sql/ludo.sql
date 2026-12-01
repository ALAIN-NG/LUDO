-- ============================================================
--  LUDO — schéma de base de données (MySQL 5.7+ / MariaDB 10.4+)
--  Import : phpMyAdmin > Importer, ou
--           mysql -u root < sql/ludo.sql
--
--  Ce script peut être réimporté sans risque : il recrée les tables
--  des parties (éphémères) mais conserve les comptes joueurs et leurs
--  résultats (CREATE TABLE IF NOT EXISTS).
-- ============================================================

CREATE DATABASE IF NOT EXISTS `ludo_v2`
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `ludo_v2`;

-- ---------- Comptes (conservés lors d'un réimport) ----------

-- Comptes joueurs. Le mot de passe est haché avec password_hash()
-- (bcrypt) ; il n'est jamais stocké en clair.
CREATE TABLE IF NOT EXISTS `accounts` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`       VARCHAR(16)  NOT NULL,
  `pass_hash`  VARCHAR(255) NOT NULL,
  `avatar`     VARCHAR(16)  NOT NULL,
  `created_at` INT UNSIGNED NOT NULL,
  `last_login` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_accounts_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sessions de connexion : seule l'empreinte SHA-256 du jeton est stockée.
CREATE TABLE IF NOT EXISTS `account_sessions` (
  `token_hash` CHAR(64)     NOT NULL,
  `account_id` INT UNSIGNED NOT NULL,
  `created_at` INT UNSIGNED NOT NULL,
  `expires_at` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`token_hash`),
  KEY `ix_sessions_account` (`account_id`),
  CONSTRAINT `fk_sessions_account` FOREIGN KEY (`account_id`)
    REFERENCES `accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Résultat de chaque joueur connecté à la fin de chaque partie.
CREATE TABLE IF NOT EXISTS `game_results` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `account_id`  INT UNSIGNED NOT NULL,
  `game_code`   CHAR(5)      NOT NULL,
  `mode`        ENUM('online','local') NOT NULL,
  `place`       TINYINT UNSIGNED NOT NULL,
  `players`     TINYINT UNSIGNED NOT NULL,
  `humans`      TINYINT UNSIGNED NOT NULL,
  `abandoned`   TINYINT(1)   NOT NULL DEFAULT 0,
  `rolls`       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `sixes`       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `captures`    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `captured`    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `duration`    INT UNSIGNED NOT NULL DEFAULT 0,
  `finished_at` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_results_account` (`account_id`, `finished_at`),
  CONSTRAINT `fk_results_account` FOREIGN KEY (`account_id`)
    REFERENCES `accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Parties (recréées à chaque import) ----------

DROP TABLE IF EXISTS `players`;
DROP TABLE IF EXISTS `games`;
DROP TABLE IF EXISTS `rate_limits`;

-- Une ligne par partie. L'état complet du jeu (pions, tour, dé,
-- historique) est stocké en JSON dans `state` et modifié uniquement
-- par le serveur, sous verrou (SELECT ... FOR UPDATE).
CREATE TABLE `games` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`           CHAR(5)      NOT NULL,
  `mode`           ENUM('online','local') NOT NULL DEFAULT 'online',
  `status`         ENUM('lobby','playing','finished') NOT NULL DEFAULT 'lobby',
  `host_player_id` INT UNSIGNED NULL,
  `settings`       TEXT         NOT NULL,
  `state`          MEDIUMTEXT   NOT NULL,
  `version`        INT UNSIGNED NOT NULL DEFAULT 1,
  `created_at`     INT UNSIGNED NOT NULL,
  `updated_at`     INT UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_games_code` (`code`),
  KEY `ix_games_updated` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Joueurs humains, bots et spectateurs (couleur NULL). Les humains sont
-- identifiés par un jeton secret aléatoire : seule son empreinte SHA-256
-- est stockée. En mode local, plusieurs joueurs partagent le même jeton.
CREATE TABLE `players` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `game_id`    INT UNSIGNED NOT NULL,
  `account_id` INT UNSIGNED NULL,
  `token_hash` CHAR(64)     NULL,
  `name`       VARCHAR(32)  NOT NULL,
  `avatar`     VARCHAR(16)  NOT NULL,
  `color`      ENUM('red','yellow','blue','green') NULL,
  `is_bot`     TINYINT(1)   NOT NULL DEFAULT 0,
  `bot_level`  ENUM('easy','medium','hard') NULL,
  `joined_at`  INT UNSIGNED NOT NULL,
  `last_seen`  INT UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_players_seat` (`game_id`, `color`),
  KEY `ix_players_token` (`token_hash`),
  KEY `ix_players_account` (`account_id`),
  CONSTRAINT `fk_players_game` FOREIGN KEY (`game_id`)
    REFERENCES `games` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_players_account` FOREIGN KEY (`account_id`)
    REFERENCES `accounts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Limitation de débit (fenêtre fixe) par IP / jeton et par action.
CREATE TABLE `rate_limits` (
  `k`            VARCHAR(120) NOT NULL,
  `window_start` INT UNSIGNED NOT NULL,
  `hits`         INT UNSIGNED NOT NULL,
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
