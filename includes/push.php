<?php
declare(strict_types=1);

/**
 * Push notifications for the mobile app (Phase I of the mobile roadmap, 12/02).
 *
 * One idea: every place that already tells a person something (create_notification(), the event updates and new moments for followers,
 * private messages, the 24-hour and 2-hour ticket reminders) also puts a small row in push_outbox. Rows are sent at once, right after
 * the page has answered (so a person never waits for the push service), and again by the 15-minute cron if anything is left. The push
 * service is Expo's (the app is React Native + Expo): the phone gives the app an Expo push address, the app registers it with
 * PUT /api/v1/me/devices/push, and this file sends to it.
 *
 *  - Nobody is pushed about their own action, and only people with a signed-in phone are queued at all (no device = no row).
 *  - A person can switch categories off (push_prefs): tickets, messages, social, money, market, general. Message previews can be off.
 *  - The same event is never pushed twice (dedupe_key). A burst of messages in one chat updates the waiting push instead of stacking.
 *  - The badge number on the app icon is the unread notifications plus the chats with unread messages.
 *  - Addresses that stop working (app uninstalled) are removed when the push service says so, from the send answer or the receipt.
 *  - On a development computer nothing is ever sent (the local database may hold real people's addresses): rows are marked SKIPPED.
 */

const PUSH_CATEGORIES = [
    'tickets' => 'Tickets and event reminders',
    'messages' => 'Messages',
    'social' => 'Comments, likes, followers and event updates',
    'money' => 'Payments, gifts and payouts',
    'market' => 'OBI MARKET orders',
    'general' => 'Other important messages',
];
/** notification type (create_notification) -> category */
const PUSH_TYPE_CATEGORY = [
    'ticket_transfer' => 'tickets', 'reminder' => 'tickets',
    'post_comment' => 'social', 'comment_reply' => 'social', 'comment_mention' => 'social', 'comment_like' => 'social', 'follow' => 'social', 'reaction' => 'social', 'post_reaction' => 'social',
    'event_update' => 'social', 'event_moment' => 'social', 'event' => 'social', 'thank_you' => 'social', 'referral_reward' => 'money',
    'gift' => 'money', 'coins' => 'money', 'payout' => 'money', 'refund' => 'money', 'sale' => 'money', 'socials_plan' => 'money',
    'market_order' => 'market',
];
const PUSH_EXPO_SEND_URL = 'https://exp.host/--/api/v2/push/send';
const PUSH_EXPO_RECEIPTS_URL = 'https://exp.host/--/api/v2/push/getReceipts';
const PUSH_MAX_ATTEMPTS = 3;
const PUSH_MAX_DEVICES_PER_USER = 10;
const PUSH_BATCH = 100;               // messages in one request to the push service (its own limit)
const PUSH_RECEIPT_AFTER_MINUTES = 5;
const PUSH_DEVICE_FAIL_LIMIT = 5;     // a device that failed this many sends in a row is left out until it registers again

function push_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) db()->query("SHOW TABLES LIKE 'push_outbox'")->fetchColumn() && (bool) db()->query("SHOW TABLES LIKE 'push_devices'")->fetchColumn();
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/** A developer's computer: the local database may hold real people's push addresses, so the push service is never called from here. */
function push_is_development(): bool
{
    return defined('APP_ENV') && APP_ENV === 'development';
}

function push_category_for_type(string $type): string
{
    return PUSH_TYPE_CATEGORY[$type] ?? 'general';
}

/** A notification text made safe for a lock screen: no tags, entities decoded, one line, cut to length. */
function push_clean(?string $s, int $max): string
{
    $s = html_entity_decode(strip_tags((string) $s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = trim((string) preg_replace('/\s+/u', ' ', $s));
    return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max - 1)) . '…' : $s;
}

function push_web_url(string $path): string
{
    return rtrim((string) APP_URL, '/') . '/' . ltrim($path, '/');
}

/**
 * Turns a path on the website into the place in the app it opens: {screen, ...ids}. Anything the app has no screen for opens the
 * website page ('web' + url), so a tap never goes nowhere.
 * @return array<string,mixed>
 */
function push_route(string $path): array
{
    $path = trim($path);
    if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//') || str_contains($path, '\\')) {
        return ['screen' => 'notifications'];
    }
    $u = parse_url($path);
    $p = (string) ($u['path'] ?? '');
    parse_str((string) ($u['query'] ?? ''), $q);
    $frag = (string) ($u['fragment'] ?? '');
    $web = ['screen' => 'web', 'url' => push_web_url($path)];
    if (preg_match('#^/watch/(\d+)$#', $p, $m)) {
        return ['screen' => 'post', 'id' => (int) $m[1]];
    }
    switch ($p) {
        case '/event.php':
            return !empty($q['slug']) ? ['screen' => 'event', 'slug' => (string) $q['slug']] + ($frag !== '' ? ['tab' => $frag] : []) : $web;
        case '/my-tickets.php':
            return ['screen' => 'tickets'];
        case '/order.php':
            return !empty($q['id']) ? ['screen' => 'order', 'id' => (int) $q['id']] : ['screen' => 'tickets'];
        case '/ticket.php':
            return !empty($q['id']) ? ['screen' => 'ticket', 'id' => (int) $q['id']] : ['screen' => 'tickets'];
        case '/join.php':
            return !empty($q['event']) ? ['screen' => 'join', 'event_id' => (int) $q['event']] : ['screen' => 'tickets'];
        case '/socials.php':
            return !empty($q['v']) ? ['screen' => 'post', 'id' => (int) $q['v']] + (!empty($q['c']) ? ['comment_id' => (int) $q['c']] : []) : ['screen' => 'home'];
        case '/u.php':
            return !empty($q['id']) ? ['screen' => 'user', 'id' => (int) $q['id']] : $web;
        case '/organizer.php':
            return !empty($q['slug']) ? ['screen' => 'organizer', 'slug' => (string) $q['slug']] : $web;
        case '/inbox.php':
            return !empty($q['c']) ? ['screen' => 'chat', 'id' => (int) $q['c']] : ['screen' => 'messages'];
        case '/market-order.php':
            return !empty($q['n']) ? ['screen' => 'market_order', 'number' => (string) $q['n']] : (!empty($q['id']) ? ['screen' => 'market_order', 'id' => (int) $q['id']] : ['screen' => 'market_orders']);
        case '/market-orders.php':
            return ['screen' => 'market_orders'];
        case '/market-product.php':
            return !empty($q['id']) ? ['screen' => 'market_product', 'id' => (int) $q['id']] : ['screen' => 'market'];
        case '/market.php':
            return ['screen' => 'market'];
        case '/wallet.php':
            return ['screen' => 'wallet'];
        case '/notifications.php':
            return ['screen' => 'notifications'];
        case '/me.php':
            return ['screen' => 'profile'];
    }
    return $web;
}

// ---------------------------------------------------------------------------------------------------- devices and settings

/**
 * Remembers the push address of the phone behind this app session. One address per session; an address that was on another account
 * (someone signed in on the same phone) moves to this one. @return array{ok:bool, error?:string, id?:int}
 */
function push_register_device(int $userId, int $sessionId, string $token, string $platform, ?string $appVersion, ?string $deviceName): array
{
    if (!push_ready()) {
        return ['ok' => false, 'error' => 'Notifications are not switched on yet.'];
    }
    if (!preg_match('/^Expo(nent)?PushToken\[[A-Za-z0-9_\-]{10,120}\]$/', $token)) {
        return ['ok' => false, 'error' => 'That is not a valid push address.'];
    }
    $platform = in_array($platform, ['ios', 'android'], true) ? $platform : 'android';
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM push_devices WHERE session_id = ? AND token <> ?')->execute([$sessionId, $token]);
        $pdo->prepare('INSERT INTO push_devices (user_id, session_id, token, platform, app_version, device_name) VALUES (?, ?, ?, ?, ?, ?)
                       ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), session_id = VALUES(session_id), platform = VALUES(platform), app_version = VALUES(app_version), device_name = VALUES(device_name), fail_count = 0, last_error = NULL')
            ->execute([$userId, $sessionId, $token, $platform, $appVersion !== null ? mb_substr($appVersion, 0, 20) : null, $deviceName !== null ? mb_substr($deviceName, 0, 100) : null]);
        $id = (int) $pdo->query('SELECT id FROM push_devices WHERE token = ' . $pdo->quote($token))->fetchColumn();
        // a person keeps at most a handful of phones: the oldest go first
        $extra = $pdo->prepare('SELECT id FROM push_devices WHERE user_id = ? ORDER BY updated_at DESC, id DESC LIMIT 100 OFFSET ' . PUSH_MAX_DEVICES_PER_USER);
        $extra->execute([$userId]);
        foreach ($extra->fetchAll(PDO::FETCH_COLUMN) as $old) {
            $pdo->prepare('DELETE FROM push_devices WHERE id = ?')->execute([(int) $old]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[push] could not register a device: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'We could not save that. Please try again.'];
    }
    return ['ok' => true, 'id' => $id];
}

function push_remove_session(int $sessionId): void
{
    if (!push_ready()) {
        return;
    }
    try {
        db()->prepare('DELETE FROM push_devices WHERE session_id = ?')->execute([$sessionId]);
    } catch (Throwable $e) {
        error_log('[push] could not remove a device: ' . $e->getMessage());
    }
}

function push_remove_user_devices(int $userId): void
{
    if (!push_ready()) {
        return;
    }
    try {
        db()->prepare('DELETE FROM push_devices WHERE user_id = ?')->execute([$userId]);
    } catch (Throwable $e) {
        error_log('[push] could not remove devices: ' . $e->getMessage());
    }
}

/** Does this person have a signed-in phone that can receive a push? */
function push_user_has_device(int $userId): bool
{
    $st = db()->prepare('SELECT 1 FROM push_devices d JOIN api_sessions s ON s.id = d.session_id AND s.revoked_at IS NULL WHERE d.user_id = ? AND d.fail_count < ? LIMIT 1');
    $st->execute([$userId, PUSH_DEVICE_FAIL_LIMIT]);
    return (bool) $st->fetchColumn();
}

/** @return array{categories:array<string,bool>, previews:bool} */
function push_prefs_get(int $userId): array
{
    $cats = array_fill_keys(array_keys(PUSH_CATEGORIES), true);
    $previews = true;
    if (push_ready()) {
        $st = db()->prepare('SELECT category, enabled FROM push_prefs WHERE user_id = ?');
        $st->execute([$userId]);
        foreach ($st->fetchAll() as $r) {
            if ($r['category'] === 'previews') { $previews = (int) $r['enabled'] === 1; }
            elseif (isset($cats[$r['category']])) { $cats[$r['category']] = (int) $r['enabled'] === 1; }
        }
    }
    return ['categories' => $cats, 'previews' => $previews];
}

/** @param array<string,mixed> $categories category => bool; unknown names are ignored */
function push_prefs_set(int $userId, array $categories, ?bool $previews): void
{
    $rows = [];
    foreach ($categories as $c => $on) {
        if (isset(PUSH_CATEGORIES[$c])) { $rows[$c] = !empty($on) ? 1 : 0; }
    }
    if ($previews !== null) { $rows['previews'] = $previews ? 1 : 0; }
    foreach ($rows as $c => $on) {
        db()->prepare('INSERT INTO push_prefs (user_id, category, enabled) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)')->execute([$userId, $c, $on]);
    }
}

function push_category_enabled(int $userId, string $category): bool
{
    $st = db()->prepare('SELECT enabled FROM push_prefs WHERE user_id = ? AND category = ?');
    $st->execute([$userId, $category]);
    $v = $st->fetchColumn();
    return $v === false || (int) $v === 1;
}

/** The number on the app icon: unread notifications plus chats with unread messages. */
function push_badge(int $userId): int
{
    $n = function_exists('count_unread_notifications') ? count_unread_notifications($userId) : 0;
    if (function_exists('social_ready') && social_ready() && function_exists('dm_unread_counts')) {
        $n += (int) dm_unread_counts($userId)['chats'];
    }
    return $n;
}

// ---------------------------------------------------------------------------------------------------- the outbox

/**
 * Queues one push for one person. Nothing is queued when the person has no signed-in phone or switched the category off.
 * $dedupe: the same key is not queued again while one is waiting (the waiting text is refreshed); with $once it is not queued again for
 * two days even after it was sent (reminders).
 * @param array<string,mixed> $route what a tap opens (see push_route())
 * @return ?int the outbox id, or null when nothing was queued
 */
function push_enqueue(int $userId, string $category, string $title, string $body, array $route = ['screen' => 'notifications'], ?int $notificationId = null, ?string $dedupe = null, bool $once = false, int $delaySeconds = 0): ?int
{
    if ($userId <= 0 || !push_ready() || !isset(PUSH_CATEGORIES[$category])) {
        return null;
    }
    try {
        if (!push_user_has_device($userId) || !push_category_enabled($userId, $category)) {
            return null;
        }
        $title = push_clean($title, 120);
        $body = push_clean($body, 300);
        if ($title === '') {
            return null;
        }
        $data = json_encode(['route' => $route, 'category' => $category] + ($notificationId ? ['notification_id' => $notificationId] : []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $pdo = db();
        if ($dedupe !== null) {
            $dupe = $pdo->prepare('SELECT id, status FROM push_outbox WHERE user_id = ? AND dedupe_key = ? AND (status = \'PENDING\'' . ($once ? ' OR created_at > NOW() - INTERVAL 2 DAY' : '') . ') ORDER BY id DESC LIMIT 1');
            $dupe->execute([$userId, $dedupe]);
            if ($row = $dupe->fetch()) {
                if ($row['status'] === 'PENDING') {
                    $pdo->prepare('UPDATE push_outbox SET title = ?, body = ?, data = ? WHERE id = ? AND status = \'PENDING\'')->execute([$title, $body, $data, (int) $row['id']]);
                    return (int) $row['id'];
                }
                return null;
            }
        }
        $pdo->prepare('INSERT INTO push_outbox (user_id, category, title, body, data, notification_id, dedupe_key, send_after) VALUES (?, ?, ?, ?, ?, ?, ?, NOW() + INTERVAL ? SECOND)')
            ->execute([$userId, $category, $title, $body, $data, $notificationId, $dedupe !== null ? mb_substr($dedupe, 0, 80) : null, max(0, $delaySeconds)]);
        $id = (int) $pdo->lastInsertId();
        push_flush_soon();
        return $id;
    } catch (Throwable $e) {
        error_log('[push] could not queue a push: ' . $e->getMessage());
        return null;
    }
}

/** A notification the site just created (create_notification) also becomes a push. */
function push_on_notification(int $userId, string $type, string $title, ?string $body, ?string $link, ?int $actorId, int $notificationId): void
{
    if (!push_ready()) {
        return;
    }
    $target = function_exists('notification_target')
        ? notification_target(['link' => $link, 'type' => $type, 'actor_id' => $actorId, 'body' => $body, 'user_id' => $userId])
        : (string) $link;
    push_enqueue($userId, push_category_for_type($type), $title, (string) $body, $target !== '' ? push_route($target) : ['screen' => 'notifications'], $notificationId, 'n' . $notificationId, true);
}

/** Everyone who follows an event (and has a phone) gets one push for an official update or a new moment. Same 5000 cap as the bell. */
function push_enqueue_followers(int $eventId, int $excludeUserId, string $category, string $title, string $body, array $route, string $dedupe): int
{
    if (!push_ready() || !isset(PUSH_CATEGORIES[$category])) {
        return 0;
    }
    try {
        $data = json_encode(['route' => $route, 'category' => $category], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $st = db()->prepare("INSERT INTO push_outbox (user_id, category, title, body, data, dedupe_key)
            SELECT f.user_id, ?, ?, ?, ?, ? FROM event_follows f
            WHERE f.event_id = ? AND f.user_id <> ?
              AND EXISTS (SELECT 1 FROM push_devices d JOIN api_sessions s ON s.id = d.session_id AND s.revoked_at IS NULL WHERE d.user_id = f.user_id AND d.fail_count < " . PUSH_DEVICE_FAIL_LIMIT . ")
              AND NOT EXISTS (SELECT 1 FROM push_prefs p WHERE p.user_id = f.user_id AND p.category = ? AND p.enabled = 0)
            LIMIT 5000");
        $st->execute([$category, push_clean($title, 120), push_clean($body, 300), $data, mb_substr($dedupe, 0, 80), $eventId, $excludeUserId, $category]);
        $n = $st->rowCount();
        if ($n > 0) { push_flush_soon(); }
        return $n;
    } catch (Throwable $e) {
        error_log('[push] could not queue follower pushes: ' . $e->getMessage());
        return 0;
    }
}

/** A private message: the person it is for gets a push (their previews switch decides whether the words show). */
function push_on_message(int $recipientId, int $senderId, int $conversationId, string $body, ?int $eventId, bool $isRequest): void
{
    if (!push_ready() || $recipientId === $senderId) {
        return;
    }
    $name = 'Someone';
    if (function_exists('social_person') && ($p = social_person($senderId))) {
        $name = (string) ($p['name'] ?? $name);
    }
    $show = push_prefs_get($recipientId)['previews'];
    $text = $body !== '' ? $body : ($eventId !== null ? 'Shared an event with you' : 'Sent you a message');
    push_enqueue($recipientId, 'messages', $isRequest ? 'Message request from ' . $name : $name, $show ? $text : 'Sent you a message', ['screen' => 'chat', 'id' => $conversationId], null, 'dm:' . $conversationId);
}

/** The 24-hour and 2-hour reminders also go to the people who now HOLD the tickets of this order (a ticket sent to a friend is theirs to be reminded of). */
function push_on_reminder(int $orderId, string $kind): int
{
    if (!push_ready()) {
        return 0;
    }
    try {
        $ev = db()->prepare('SELECT e.title, e.starts_at, e.venue_name, e.attend_mode FROM orders o JOIN events e ON e.id = o.event_id WHERE o.id = ?');
        $ev->execute([$orderId]);
        $e = $ev->fetch();
        if (!$e) {
            return 0;
        }
        $holders = db()->prepare("SELECT DISTINCT COALESCE(t.holder_user_id, o.user_id) FROM tickets t JOIN order_items oi ON oi.id = t.order_item_id JOIN orders o ON o.id = oi.order_id WHERE o.id = ? AND t.status = 'VALID'");
        $holders->execute([$orderId]);
        $ts = strtotime((string) $e['starts_at']);
        $title = $kind === 'reminder_2h' ? 'Starting soon: ' . $e['title'] : 'Tomorrow: ' . $e['title'];
        $body = ($kind === 'reminder_2h' ? 'Today at ' : date('D j M', $ts) . ' at ') . date('g:i A', $ts) . ($e['venue_name'] ? ' · ' . $e['venue_name'] : '') . '. Open your ticket.';
        $n = 0;
        foreach ($holders->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            if (push_enqueue((int) $uid, 'tickets', $title, $body, ['screen' => 'tickets'], null, 'rem:' . $kind . ':' . $orderId . ':' . (int) $uid, true)) { $n++; }
        }
        return $n;
    } catch (Throwable $e) {
        error_log('[push] reminder push failed for order ' . $orderId . ': ' . $e->getMessage());
        return 0;
    }
}

// ---------------------------------------------------------------------------------------------------- sending

/** After the page has answered, sends what was just queued (never makes a person wait for the push service). */
function push_flush_soon(): void
{
    static $armed = false;
    if ($armed || PHP_SAPI === 'cli') {
        return;
    }
    $armed = true;
    register_shutdown_function(static function (): void {
        try {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            push_send_pending(40, $GLOBALS['API_PUSH_FAKE_SEND'] ?? null);
        } catch (Throwable $e) {
            error_log('[push] flush failed: ' . $e->getMessage());
        }
    });
}

/**
 * The real sender: one request with up to 100 messages to Expo's push service.
 * @param list<array<string,mixed>> $messages
 * @return list<array<string,mixed>> one answer per message, in order: {status: ok, id} or {status: error, message, details: {error}}
 */
function push_expo_send(array $messages): array
{
    $headers = ['Accept: application/json', 'Accept-Encoding: gzip, deflate', 'Content-Type: application/json'];
    if (defined('EXPO_ACCESS_TOKEN') && EXPO_ACCESS_TOKEN) {
        $headers[] = 'Authorization: Bearer ' . EXPO_ACCESS_TOKEN;
    }
    $ch = curl_init(PUSH_EXPO_SEND_URL);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_ENCODING => '']);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        throw new RuntimeException('the push service could not be reached: ' . $err);
    }
    $j = json_decode((string) $raw, true);
    if ($status !== 200 || !is_array($j) || !isset($j['data']) || !is_array($j['data'])) {
        throw new RuntimeException('the push service answered ' . $status . ': ' . mb_substr((string) $raw, 0, 160));
    }
    return array_values($j['data']);
}

function push_expo_receipts(array $ids): array
{
    $headers = ['Accept: application/json', 'Content-Type: application/json'];
    if (defined('EXPO_ACCESS_TOKEN') && EXPO_ACCESS_TOKEN) {
        $headers[] = 'Authorization: Bearer ' . EXPO_ACCESS_TOKEN;
    }
    $ch = curl_init(PUSH_EXPO_RECEIPTS_URL);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => json_encode(['ids' => array_values($ids)]), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_ENCODING => '']);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = $raw === false ? null : json_decode((string) $raw, true);
    if ($status !== 200 || !is_array($j) || !isset($j['data']) || !is_array($j['data'])) {
        throw new RuntimeException('the push service answered ' . $status . ' for receipts');
    }
    return $j['data'];
}

/**
 * Sends what is waiting. Each waiting push goes to every phone the person has signed in; rows are claimed one by one so two overlapping
 * runs never send the same push. A phone the service says is gone is removed; a temporary failure is retried (3 attempts in all).
 * @param ?callable $sender test hook with the signature of push_expo_send(); null = the real service (refused on a development computer)
 * @return array{claimed:int, sent:int, skipped:int, retry:int, failed:int, devices_removed:int}
 */
function push_send_pending(int $limit = 50, ?callable $sender = null): array
{
    $out = ['claimed' => 0, 'sent' => 0, 'skipped' => 0, 'retry' => 0, 'failed' => 0, 'devices_removed' => 0];
    if (!push_ready()) {
        return $out;
    }
    $pdo = db();
    $ids = $pdo->query("SELECT id FROM push_outbox WHERE status = 'PENDING' AND send_after <= NOW() ORDER BY id LIMIT " . max(1, min(500, $limit)))->fetchAll(PDO::FETCH_COLUMN);
    $rows = [];
    foreach ($ids as $id) {
        $claim = $pdo->prepare("UPDATE push_outbox SET status = 'SENDING', attempts = attempts + 1 WHERE id = ? AND status = 'PENDING'");
        $claim->execute([(int) $id]);
        if ($claim->rowCount() === 1) {
            $q = $pdo->prepare('SELECT * FROM push_outbox WHERE id = ?');
            $q->execute([(int) $id]);
            $rows[] = $q->fetch();
            $out['claimed']++;
        }
    }
    if (!$rows) {
        return $out;
    }
    $finish = static function (int $id, string $status, ?string $note) use ($pdo): void {
        $pdo->prepare('UPDATE push_outbox SET status = ?, note = ?, sent_at = IF(? = \'SENT\', NOW(), sent_at) WHERE id = ?')->execute([$status, $note !== null ? mb_substr($note, 0, 160) : null, $status, $id]);
    };
    if ($sender === null && push_is_development()) {
        foreach ($rows as $r) { $finish((int) $r['id'], 'SKIPPED', 'development computer: nothing is sent from here'); $out['skipped']++; }
        return $out;
    }
    $queue = [];   // one entry per phone: [outbox row, device row, message]
    foreach ($rows as $r) {
        $dev = $pdo->prepare('SELECT d.* FROM push_devices d JOIN api_sessions s ON s.id = d.session_id AND s.revoked_at IS NULL WHERE d.user_id = ? AND d.fail_count < ? ORDER BY d.id');
        $dev->execute([(int) $r['user_id'], PUSH_DEVICE_FAIL_LIMIT]);
        $devices = $dev->fetchAll();
        if (!$devices) {
            $finish((int) $r['id'], 'SKIPPED', 'no phone signed in');
            $out['skipped']++;
            continue;
        }
        $badge = push_badge((int) $r['user_id']);
        $data = json_decode((string) $r['data'], true) ?: [];
        $data['id'] = (int) $r['id'];
        $ttl = $r['category'] === 'tickets' ? 3 * 3600 : 86400;
        foreach ($devices as $d) {
            $queue[] = [$r, $d, ['to' => $d['token'], 'title' => $r['title'], 'body' => $r['body'], 'data' => $data, 'sound' => 'default', 'badge' => $badge, 'channelId' => $r['category'], 'priority' => 'high', 'ttl' => $ttl]];
        }
    }
    $perRow = [];   // outbox id => ['ok' => n, 'gone' => n, 'temp' => n, 'bad' => n, 'note' => ?string]
    foreach (array_chunk($queue, PUSH_BATCH) as $chunk) {
        $messages = array_map(static fn (array $e): array => $e[2], $chunk);
        try {
            $answers = ($sender ?? 'push_expo_send')($messages);
        } catch (Throwable $e) {
            error_log('[push] send failed: ' . $e->getMessage());
            foreach ($chunk as [$r]) {
                $perRow[(int) $r['id']]['temp'] = ($perRow[(int) $r['id']]['temp'] ?? 0) + 1;
                $perRow[(int) $r['id']]['note'] = mb_substr($e->getMessage(), 0, 150);
            }
            continue;
        }
        foreach ($chunk as $i => [$r, $d]) {
            $rid = (int) $r['id'];
            $a = $answers[$i] ?? ['status' => 'error', 'message' => 'no answer'];
            if (($a['status'] ?? '') === 'ok') {
                $perRow[$rid]['ok'] = ($perRow[$rid]['ok'] ?? 0) + 1;
                if (!empty($a['id'])) {
                    $pdo->prepare("INSERT INTO push_receipts (outbox_id, device_id, expo_id) VALUES (?, ?, ?)")->execute([$rid, (int) $d['id'], mb_substr((string) $a['id'], 0, 64)]);
                }
                $pdo->prepare('UPDATE push_devices SET fail_count = 0, last_error = NULL, last_sent_at = NOW() WHERE id = ?')->execute([(int) $d['id']]);
                continue;
            }
            $code = (string) ($a['details']['error'] ?? '');
            if ($code === 'DeviceNotRegistered') {
                $pdo->prepare('DELETE FROM push_devices WHERE id = ?')->execute([(int) $d['id']]);
                $perRow[$rid]['gone'] = ($perRow[$rid]['gone'] ?? 0) + 1;
                $out['devices_removed']++;
            } elseif (in_array($code, ['MessageTooBig', 'InvalidCredentials'], true)) {
                $perRow[$rid]['bad'] = ($perRow[$rid]['bad'] ?? 0) + 1;
                $perRow[$rid]['note'] = $code;
            } else {
                $pdo->prepare('UPDATE push_devices SET fail_count = LEAST(fail_count + 1, 250), last_error = ? WHERE id = ?')->execute([mb_substr($code !== '' ? $code : (string) ($a['message'] ?? 'error'), 0, 120), (int) $d['id']]);
                $perRow[$rid]['temp'] = ($perRow[$rid]['temp'] ?? 0) + 1;
                $perRow[$rid]['note'] = $code !== '' ? $code : (string) ($a['message'] ?? 'error');
            }
        }
    }
    foreach ($rows as $r) {
        $rid = (int) $r['id'];
        if (!isset($perRow[$rid])) { continue; }   // already finished as skipped (no phone)
        $p = $perRow[$rid];
        if (($p['ok'] ?? 0) > 0) { $finish($rid, 'SENT', null); $out['sent']++; }
        elseif (($p['gone'] ?? 0) > 0 && ($p['temp'] ?? 0) === 0 && ($p['bad'] ?? 0) === 0) { $finish($rid, 'SKIPPED', 'the phone is no longer registered'); $out['skipped']++; }
        elseif (($p['temp'] ?? 0) > 0 && (int) $r['attempts'] < PUSH_MAX_ATTEMPTS) {
            $pdo->prepare("UPDATE push_outbox SET status = 'PENDING', note = ?, send_after = NOW() + INTERVAL ? SECOND WHERE id = ?")->execute([mb_substr('will retry: ' . ($p['note'] ?? ''), 0, 160), 60 * (int) $r['attempts'], $rid]);
            $out['retry']++;
        } else { $finish($rid, 'FAILED', $p['note'] ?? 'not delivered'); $out['failed']++; }
    }
    return $out;
}

/**
 * Asks the push service what happened to messages it accepted earlier and removes phones it says are gone.
 * @param ?callable $fetcher test hook with the signature of push_expo_receipts(); null = the real service
 * @return array{checked:int, ok:int, errors:int, devices_removed:int}
 */
function push_check_receipts(?callable $fetcher = null, int $limit = 300): array
{
    $out = ['checked' => 0, 'ok' => 0, 'errors' => 0, 'devices_removed' => 0];
    if (!push_ready() || ($fetcher === null && push_is_development())) {
        return $out;
    }
    $pdo = db();
    $st = $pdo->prepare("SELECT id, device_id, expo_id, created_at < NOW() - INTERVAL 1 DAY AS stale FROM push_receipts WHERE status = 'PENDING' AND created_at < NOW() - INTERVAL " . PUSH_RECEIPT_AFTER_MINUTES . ' MINUTE ORDER BY id LIMIT ' . max(1, min(1000, $limit)));
    $st->execute();
    $rows = $st->fetchAll();
    if (!$rows) {
        return $out;
    }
    try {
        $answers = ($fetcher ?? 'push_expo_receipts')(array_column($rows, 'expo_id'));
    } catch (Throwable $e) {
        error_log('[push] receipts failed: ' . $e->getMessage());
        return $out;
    }
    foreach ($rows as $r) {
        $a = $answers[$r['expo_id']] ?? null;
        if ($a === null) {
            if ((int) $r['stale'] === 1) {
                $pdo->prepare("UPDATE push_receipts SET status = 'ERROR', error = 'no receipt', checked_at = NOW() WHERE id = ?")->execute([(int) $r['id']]);
            }
            continue;
        }
        $out['checked']++;
        if (($a['status'] ?? '') === 'ok') {
            $pdo->prepare("UPDATE push_receipts SET status = 'OK', checked_at = NOW() WHERE id = ?")->execute([(int) $r['id']]);
            $out['ok']++;
            continue;
        }
        $code = (string) ($a['details']['error'] ?? 'error');
        $pdo->prepare("UPDATE push_receipts SET status = 'ERROR', error = ?, checked_at = NOW() WHERE id = ?")->execute([mb_substr($code, 0, 80), (int) $r['id']]);
        $out['errors']++;
        if ($code === 'DeviceNotRegistered' && $r['device_id']) {
            $pdo->prepare('DELETE FROM push_devices WHERE id = ?')->execute([(int) $r['device_id']]);
            $out['devices_removed']++;
        }
    }
    return $out;
}

/** Old rows go: outbox after 14 days (its receipts with it), checked receipts after 3 days. */
function push_purge(): int
{
    if (!push_ready()) {
        return 0;
    }
    $n = (int) db()->exec("DELETE FROM push_outbox WHERE created_at < NOW() - INTERVAL 14 DAY AND status <> 'SENDING' LIMIT 5000");
    $n += (int) db()->exec("DELETE FROM push_receipts WHERE status <> 'PENDING' AND created_at < NOW() - INTERVAL 3 DAY LIMIT 5000");
    return $n;
}

/** The cron's share (every 15 minutes, with the API housekeeping): send what is left, check receipts, tidy up. */
function push_worker_run(?callable $sender = null, ?callable $fetcher = null): array
{
    $sent = push_send_pending(300, $sender);
    $rcpt = push_check_receipts($fetcher);
    return ['sent' => $sent, 'receipts' => $rcpt, 'purged' => push_purge()];
}
