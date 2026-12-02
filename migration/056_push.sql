-- 056: push notifications for the mobile app (Phase I of the mobile roadmap, 12/02). Rules: includes/push.php, includes/api-push.php.
-- Four small tables. Nothing existing changes. Safe to run twice.
--
--  push_devices   one phone's push address (an Expo token) per signed-in app session. Signing out of the app removes it.
--  push_prefs     what each person switched off (tickets, messages, social, money, market, general, and "previews").
--  push_outbox    every push waiting to go out or already sent (kept 14 days). The same event never goes twice (dedupe_key).
--  push_receipts  what the push service said about each message, so addresses that no longer work are removed (kept 3 days).

CREATE TABLE IF NOT EXISTS push_devices (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  session_id INT NULL,
  token VARCHAR(200) NOT NULL,
  platform VARCHAR(10) NOT NULL DEFAULT 'android',
  app_version VARCHAR(20) NULL,
  device_name VARCHAR(100) NULL,
  fail_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_sent_at DATETIME NULL,
  last_error VARCHAR(120) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_push_token (token),
  UNIQUE KEY uq_push_session (session_id),
  KEY idx_push_user (user_id),
  CONSTRAINT fk_push_dev_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_push_dev_session FOREIGN KEY (session_id) REFERENCES api_sessions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS push_prefs (
  user_id INT NOT NULL,
  category VARCHAR(20) NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, category),
  CONSTRAINT fk_push_pref_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS push_outbox (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  category VARCHAR(20) NOT NULL,
  title VARCHAR(120) NOT NULL,
  body VARCHAR(300) NOT NULL DEFAULT '',
  data TEXT NULL,
  notification_id INT NULL,
  dedupe_key VARCHAR(80) NULL,
  status ENUM('PENDING','SENDING','SENT','SKIPPED','FAILED') NOT NULL DEFAULT 'PENDING',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  note VARCHAR(160) NULL,
  send_after DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at DATETIME NULL,
  KEY idx_push_out_pending (status, send_after),
  KEY idx_push_out_dedupe (user_id, dedupe_key, status),
  KEY idx_push_out_created (created_at),
  CONSTRAINT fk_push_out_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS push_receipts (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  outbox_id BIGINT NOT NULL,
  device_id INT NULL,
  expo_id VARCHAR(64) NOT NULL,
  status ENUM('PENDING','OK','ERROR') NOT NULL DEFAULT 'PENDING',
  error VARCHAR(80) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  checked_at DATETIME NULL,
  KEY idx_push_rcpt_pending (status, created_at),
  CONSTRAINT fk_push_rcpt_out FOREIGN KEY (outbox_id) REFERENCES push_outbox (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
