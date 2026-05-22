-- ============================================================
-- Telegram Scraper Database — Full Schema
-- Run in phpMyAdmin > SQL tab
-- ============================================================
CREATE DATABASE IF NOT EXISTS telegram_scraper
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE telegram_scraper;

-- ── Channels to monitor ────────────────────────────────────────
CREATE TABLE IF NOT EXISTS channels (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  channel_id    BIGINT UNIQUE NOT NULL,
  username      VARCHAR(255),
  title         VARCHAR(512),
  description   TEXT,
  member_count  INT DEFAULT 0,
  scrape_enabled TINYINT(1) DEFAULT 1,   -- 1 = active in scraper
  is_active     TINYINT(1) DEFAULT 1,
  added_by      VARCHAR(100) DEFAULT 'admin',
  created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Scraped messages ───────────────────────────────────────────
CREATE TABLE IF NOT EXISTS messages (
  id               INT AUTO_INCREMENT PRIMARY KEY,
  message_id       BIGINT NOT NULL,
  channel_id       BIGINT NOT NULL,
  channel_title    VARCHAR(512),
  sender_id        BIGINT,
  sender_username  VARCHAR(255),
  sender_name      VARCHAR(512),
  message_text     LONGTEXT,
  media_type       VARCHAR(50),
  media_url        VARCHAR(1024),
  views            INT DEFAULT 0,
  forwards         INT DEFAULT 0,
  replies          INT DEFAULT 0,
  is_pinned        TINYINT(1) DEFAULT 0,
  matched_keywords TEXT,         -- comma-separated matched watchwords
  message_date     DATETIME NOT NULL,
  scraped_at       DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_msg (message_id, channel_id),
  INDEX idx_channel (channel_id),
  INDEX idx_date    (message_date),
  INDEX idx_scraped (scraped_at),
  FULLTEXT INDEX ft_text (message_text, sender_username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Watchwords / Keywords ──────────────────────────────────────
CREATE TABLE IF NOT EXISTS watchwords (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  word        VARCHAR(255) NOT NULL,
  category    VARCHAR(100) DEFAULT 'general',
  color       VARCHAR(20)  DEFAULT '#3b82f6',   -- highlight color
  is_active   TINYINT(1)   DEFAULT 1,
  match_count INT          DEFAULT 0,
  created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Scraper settings ───────────────────────────────────────────
CREATE TABLE IF NOT EXISTS settings (
  `key`       VARCHAR(100) PRIMARY KEY,
  `value`     TEXT,
  updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO settings (`key`, `value`) VALUES
  ('scrape_interval_minutes', '15'),
  ('history_limit', '500'),
  ('scrape_mode', 'all_channels'),   -- all_channels | selected_only
  ('keyword_mode', 'disabled'),       -- disabled | filter | highlight
  ('last_scrape', NULL);

-- ── Scrape job log ─────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS scrape_log (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  channel_id    BIGINT,
  channel_title VARCHAR(512),
  status        ENUM('success','error') DEFAULT 'success',
  messages_new  INT DEFAULT 0,
  messages_total INT DEFAULT 0,
  error_msg     TEXT,
  duration_sec  FLOAT,
  started_at    DATETIME,
  finished_at   DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Sample watchwords
INSERT IGNORE INTO watchwords (word, category, color) VALUES
  ('breaking', 'news', '#ef4444'),
  ('urgent',   'news', '#f97316'),
  ('bitcoin',  'crypto', '#f59e0b'),
  ('crypto',   'crypto', '#f59e0b'),
  ('policy',   'government', '#6366f1');
