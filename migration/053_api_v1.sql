-- 053: the mobile app's API, version 1 (Phase A of the mobile roadmap, 12/01).
-- Two small working tables. Nothing existing changes; the website does not use them. Safe to run twice.
-- The API works before this runs too (just without rate limiting and without the request log).

-- How many requests each address made in each minute (rate limiting). Rows older than an hour are removed by cron.
CREATE TABLE IF NOT EXISTS api_rate_limits (
  bucket_key CHAR(64) NOT NULL,                -- sha256 of "ip:<address>" (later also "user:<id>"); never the raw address
  window_start INT UNSIGNED NOT NULL,          -- unix time of the minute
  hits INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (bucket_key, window_start),
  KEY idx_api_rate_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- One line per API request: which route (the pattern, never the address typed or its query), result, time taken.
-- The address is stored only as a salted hash. Kept 14 days (cron).
CREATE TABLE IF NOT EXISTS api_request_log (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  request_id VARCHAR(64) NOT NULL,
  method VARCHAR(8) NOT NULL,
  route VARCHAR(120) NOT NULL,
  status SMALLINT UNSIGNED NOT NULL,
  duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
  ip_hash CHAR(32) NOT NULL,
  user_id INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_api_log_created (created_at),
  KEY idx_api_log_route (route, created_at),
  KEY idx_api_log_request (request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
