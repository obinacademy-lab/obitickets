-- 055: buying tickets from the mobile app (Phase E of the mobile roadmap, 12/01). Rules: includes/api-orders.php.
-- One small table: the "Idempotency-Key" the app sends with every Pay. If the phone's connection drops and the app sends
-- the same Pay again, the server finds the key and answers with the first result instead of making a second order and
-- a second mobile money prompt. Rows are removed after 2 days (cron). Nothing existing changes. Safe to run twice.

CREATE TABLE IF NOT EXISTS api_idempotency (
  user_id INT NOT NULL,
  idem_key VARCHAR(64) NOT NULL,
  request_hash CHAR(64) NOT NULL,                 -- the same key with a different request is refused
  status ENUM('IN_PROGRESS','DONE') NOT NULL DEFAULT 'IN_PROGRESS',
  order_id INT NULL,
  response_code SMALLINT UNSIGNED NULL,
  response_body MEDIUMTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, idem_key),
  KEY idx_api_idem_created (created_at),
  CONSTRAINT fk_api_idem_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
