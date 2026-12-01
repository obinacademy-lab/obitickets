-- 052: foreign keys on six tables that were made without them (Phase B of the mobile readiness audit, 12/01).
-- Without them a deleted post, user or order could leave rows behind that point at nothing ("orphans"). Those rows
-- still counted in Saves and Boosts, and the mobile API will read these tables directly.
--
-- What each new key does when the parent row is deleted:
--   post_saves, post_boosts        -> the save / boost goes too (same as likes and comments already do)
--   gift_events                    -> the event goes too (gifts are never deleted on the live site; only tests delete them)
--   market_order_history           -> the history goes too (orders are never deleted on the live site; only tests delete them)
--                                     the person who acted is kept as "no one" if their account is deleted
--   market_stock_log               -> the order / checkout / person link becomes empty; the stock history row stays
--   notification_log               -> the log row goes too (it only says which reminder an order already got)
-- market_stock_log.variant_id has NO key on purpose: a product option that never sold may be deleted when a seller
-- edits a product (includes/market.php), and its stock history is kept.
--
-- Safe to run twice. Nothing about tickets, payments, money or what anyone sees changes.
-- BEFORE running on production: run the "how many orphans" SELECT at the bottom first and note the numbers.
-- Step 1 removes only rows whose parent no longer exists (they are invisible and meaningless).

-- Step 1: tidy rows that point at nothing (a foreign key cannot be added while they exist)
DELETE c FROM post_saves c LEFT JOIN event_posts p ON p.id = c.post_id WHERE p.id IS NULL;
DELETE c FROM post_saves c LEFT JOIN users u ON u.id = c.user_id WHERE u.id IS NULL;
DELETE c FROM post_boosts c LEFT JOIN event_posts p ON p.id = c.post_id WHERE p.id IS NULL;
DELETE c FROM post_boosts c LEFT JOIN users u ON u.id = c.user_id WHERE u.id IS NULL;
DELETE c FROM gift_events c LEFT JOIN gift_transactions p ON p.id = c.gift_tx_id WHERE c.gift_tx_id IS NOT NULL AND p.id IS NULL;
DELETE c FROM market_order_history c LEFT JOIN market_orders p ON p.id = c.order_id WHERE p.id IS NULL;
UPDATE market_order_history c LEFT JOIN users u ON u.id = c.actor_id SET c.actor_id = NULL WHERE c.actor_id IS NOT NULL AND u.id IS NULL;
UPDATE market_stock_log c LEFT JOIN market_orders p ON p.id = c.order_id SET c.order_id = NULL WHERE c.order_id IS NOT NULL AND p.id IS NULL;
UPDATE market_stock_log c LEFT JOIN market_checkouts p ON p.id = c.checkout_id SET c.checkout_id = NULL WHERE c.checkout_id IS NOT NULL AND p.id IS NULL;
UPDATE market_stock_log c LEFT JOIN users u ON u.id = c.actor_id SET c.actor_id = NULL WHERE c.actor_id IS NOT NULL AND u.id IS NULL;
DELETE c FROM notification_log c LEFT JOIN orders p ON p.id = c.order_id WHERE p.id IS NULL;

-- Step 2: the keys
ALTER TABLE post_saves
  ADD CONSTRAINT fk_post_saves_post FOREIGN KEY IF NOT EXISTS fk_post_saves_post (post_id) REFERENCES event_posts (id) ON DELETE CASCADE,
  ADD CONSTRAINT fk_post_saves_user FOREIGN KEY IF NOT EXISTS fk_post_saves_user (user_id) REFERENCES users (id) ON DELETE CASCADE;

ALTER TABLE post_boosts
  ADD CONSTRAINT fk_post_boosts_post FOREIGN KEY IF NOT EXISTS fk_post_boosts_post (post_id) REFERENCES event_posts (id) ON DELETE CASCADE,
  ADD CONSTRAINT fk_post_boosts_user FOREIGN KEY IF NOT EXISTS fk_post_boosts_user (user_id) REFERENCES users (id) ON DELETE CASCADE;

ALTER TABLE gift_events
  ADD CONSTRAINT fk_gift_events_tx FOREIGN KEY IF NOT EXISTS fk_gift_events_tx (gift_tx_id) REFERENCES gift_transactions (id) ON DELETE CASCADE;

ALTER TABLE market_order_history
  ADD CONSTRAINT fk_market_history_order FOREIGN KEY IF NOT EXISTS fk_market_history_order (order_id) REFERENCES market_orders (id) ON DELETE CASCADE,
  ADD CONSTRAINT fk_market_history_actor FOREIGN KEY IF NOT EXISTS fk_market_history_actor (actor_id) REFERENCES users (id) ON DELETE SET NULL;

ALTER TABLE market_stock_log
  ADD CONSTRAINT fk_market_stocklog_order FOREIGN KEY IF NOT EXISTS fk_market_stocklog_order (order_id) REFERENCES market_orders (id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_market_stocklog_checkout FOREIGN KEY IF NOT EXISTS fk_market_stocklog_checkout (checkout_id) REFERENCES market_checkouts (id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_market_stocklog_actor FOREIGN KEY IF NOT EXISTS fk_market_stocklog_actor (actor_id) REFERENCES users (id) ON DELETE SET NULL;

ALTER TABLE notification_log
  ADD CONSTRAINT fk_notification_log_order FOREIGN KEY IF NOT EXISTS fk_notification_log_order (order_id) REFERENCES orders (id) ON DELETE CASCADE;

-- How many orphans (run this FIRST on production, read-only; every number is expected to be 0 or small):
-- SELECT 'post_saves', COUNT(*) FROM post_saves c LEFT JOIN event_posts p ON p.id = c.post_id LEFT JOIN users u ON u.id = c.user_id WHERE p.id IS NULL OR u.id IS NULL
-- UNION ALL SELECT 'post_boosts', COUNT(*) FROM post_boosts c LEFT JOIN event_posts p ON p.id = c.post_id LEFT JOIN users u ON u.id = c.user_id WHERE p.id IS NULL OR u.id IS NULL
-- UNION ALL SELECT 'gift_events', COUNT(*) FROM gift_events c LEFT JOIN gift_transactions p ON p.id = c.gift_tx_id WHERE c.gift_tx_id IS NOT NULL AND p.id IS NULL
-- UNION ALL SELECT 'market_order_history', COUNT(*) FROM market_order_history c LEFT JOIN market_orders p ON p.id = c.order_id WHERE p.id IS NULL
-- UNION ALL SELECT 'notification_log', COUNT(*) FROM notification_log c LEFT JOIN orders p ON p.id = c.order_id WHERE p.id IS NULL;
