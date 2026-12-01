-- 054: signing in to the mobile app with tokens (Phase C of the mobile roadmap, 12/01). Rules: includes/api-auth.php.
-- One "session" per signed-in phone. Tokens are stored ONLY as sha256 hashes, so a copy of the database contains no
-- usable token. Nothing existing changes; the website keeps its own login. Safe to run twice.

-- A signed-in phone (what Settings > Devices lists). Ending it signs that phone out at once.
CREATE TABLE IF NOT EXISTS api_sessions (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  device_id VARCHAR(64) NOT NULL,                 -- random id the app makes once and keeps
  device_name VARCHAR(100) NOT NULL DEFAULT '',   -- "Pixel 7", shown in the device list
  platform VARCHAR(10) NOT NULL DEFAULT 'other',  -- android, ios, web, other
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at DATETIME NULL,
  revoked_reason VARCHAR(20) NULL,                -- LOGOUT, LOGOUT_ALL, DEVICE_REMOVED, REPLACED, PASSWORD, REUSE, LIMIT
  KEY idx_api_sessions_user (user_id, revoked_at),
  KEY idx_api_sessions_device (user_id, device_id),
  CONSTRAINT fk_api_sessions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Long-lived token that gets a new short-lived access token. Replaced by a new one on every use (rotation).
CREATE TABLE IF NOT EXISTS api_refresh_tokens (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  session_id INT NOT NULL,
  token_hash CHAR(64) NOT NULL,
  parent_id BIGINT NULL,                          -- the token this one replaced
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,                          -- set when it was swapped for a new one
  UNIQUE KEY uq_api_refresh_hash (token_hash),
  KEY idx_api_refresh_session (session_id),
  KEY idx_api_refresh_parent (parent_id),
  KEY idx_api_refresh_expires (expires_at),
  CONSTRAINT fk_api_refresh_session FOREIGN KEY (session_id) REFERENCES api_sessions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Short-lived token sent with every request (Authorization: Bearer ...). 15 minutes.
CREATE TABLE IF NOT EXISTS api_access_tokens (
  token_hash CHAR(64) NOT NULL PRIMARY KEY,
  session_id INT NOT NULL,
  user_id INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  KEY idx_api_access_session (session_id),
  KEY idx_api_access_expires (expires_at),
  CONSTRAINT fk_api_access_session FOREIGN KEY (session_id) REFERENCES api_sessions (id) ON DELETE CASCADE,
  CONSTRAINT fk_api_access_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
