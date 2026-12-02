<?php
declare(strict_types=1);

/**
 * Push notifications and the notification list in the app (Phase I of the mobile roadmap, 12/02). Routes are added to /api/v1 by
 * api_push_routes(). The sending itself, the categories and what every push is made from live in includes/push.php.
 *
 * The app asks the phone for permission, gets an Expo push address and registers it here (PUT /me/devices/push) after every
 * sign-in; signing out of the app removes it. Every notification carries the place it opens in the app (route) and the website
 * address as a fallback (url), the same ones the push carries in its data.
 */

const API_PUSH_PAGE = 30;

function api_push_ready(): void
{
    if (!function_exists('push_ready') || !push_ready()) {
        api_v1_error(503, 'NOT_AVAILABLE_YET', 'Notifications are not switched on yet.');
    }
}

/** PUT /me/devices/push {token, platform ios|android, app_version?, device_name?} */
function api_push_route_register(): array
{
    $me = api_auth_require_user();
    api_push_ready();
    $uid = (int) $me['user']['id'];
    $n = api_v1_counter_hit('push-reg:' . $uid, 3600);
    if ($n !== null && $n > 30) {
        api_v1_error(429, 'RATE_LIMITED', 'Please try again later.', ['Retry-After' => (string) api_v1_window_left(3600)]);
    }
    $b = api_v1_body();
    $session = db()->prepare('SELECT device_name, platform FROM api_sessions WHERE id = ?');
    $session->execute([(int) $me['session_id']]);
    $s = $session->fetch() ?: [];
    $r = push_register_device($uid, (int) $me['session_id'], trim((string) ($b['token'] ?? '')), (string) ($b['platform'] ?? ($s['platform'] ?? 'android')), isset($b['app_version']) ? (string) $b['app_version'] : null, isset($b['device_name']) ? (string) $b['device_name'] : ($s['device_name'] ?? null));
    if (!$r['ok']) {
        api_v1_error(422, 'INVALID_PUSH_TOKEN', (string) $r['error']);
    }
    return ['ok' => true, 'device_id' => (int) $r['id'], 'badge' => push_badge($uid)];
}

/** DELETE /me/devices/push: this phone stops receiving pushes (the app calls it when the person switches notifications off or signs out). */
function api_push_route_unregister(): array
{
    $me = api_auth_require_user();
    api_push_ready();
    push_remove_session((int) $me['session_id']);
    return ['ok' => true];
}

function api_push_settings_payload(int $uid, int $sessionId): array
{
    $p = push_prefs_get($uid);
    $cats = [];
    foreach (PUSH_CATEGORIES as $k => $label) {
        $cats[] = ['key' => $k, 'label' => $label, 'enabled' => $p['categories'][$k]];
    }
    $d = db()->prepare('SELECT session_id, platform, device_name, last_sent_at FROM push_devices WHERE user_id = ? ORDER BY id DESC');
    $d->execute([$uid]);
    $devices = array_map(static fn (array $r): array => ['platform' => $r['platform'], 'name' => $r['device_name'], 'last_sent_at' => api_v1_time($r['last_sent_at']), 'this_device' => (int) $r['session_id'] === $sessionId], $d->fetchAll());
    return ['categories' => $cats, 'previews' => $p['previews'], 'devices' => $devices, 'this_device_registered' => (bool) array_filter($devices, static fn (array $x): bool => $x['this_device'])];
}

/** GET /me/push/settings */
function api_push_route_settings(): array
{
    $me = api_auth_require_user();
    api_push_ready();
    return ['settings' => api_push_settings_payload((int) $me['user']['id'], (int) $me['session_id'])];
}

/** PUT /me/push/settings {categories: {tickets: true, messages: false ...}, previews: bool} */
function api_push_route_settings_save(): array
{
    $me = api_auth_require_user();
    api_push_ready();
    $b = api_v1_body();
    $cats = isset($b['categories']) && is_array($b['categories']) ? $b['categories'] : [];
    foreach (array_keys($cats) as $k) {
        if (!isset(PUSH_CATEGORIES[$k])) {
            api_v1_error(422, 'UNKNOWN_CATEGORY', 'Unknown category: ' . (string) $k);
        }
    }
    push_prefs_set((int) $me['user']['id'], $cats, array_key_exists('previews', $b) ? !empty($b['previews']) : null);
    return ['settings' => api_push_settings_payload((int) $me['user']['id'], (int) $me['session_id'])];
}

/** POST /me/push/test: sends a test push to this person's phones (3 an hour), so the app can show that notifications work. */
function api_push_route_test(): never
{
    $me = api_auth_require_user();
    api_push_ready();
    $uid = (int) $me['user']['id'];
    if (!push_user_has_device($uid)) {
        api_v1_error(409, 'NO_DEVICE', 'This phone is not registered for notifications yet.');
    }
    $n = api_v1_counter_hit('push-test:' . $uid, 3600);
    if ($n !== null && $n > 3) {
        api_v1_error(429, 'RATE_LIMITED', 'Please try again later.', ['Retry-After' => (string) api_v1_window_left(3600)]);
    }
    $id = push_enqueue($uid, 'general', 'Notifications are on', 'You will hear from obitickets here: tickets, messages and more.', ['screen' => 'notifications']);
    if ($id === null) {
        api_v1_error(409, 'SWITCHED_OFF', 'Switch "Other important messages" on first.');
    }
    api_v1_send(202, ['queued' => true, 'id' => $id]);
}

// ---------------------------------------------------------------------------------------------------- the list

function api_push_item(array $n, array $actors): array
{
    $target = notification_target($n);
    $actor = (int) ($n['actor_id'] ?? 0);
    return [
        'id' => (int) $n['id'], 'type' => (string) $n['type'], 'category' => push_category_for_type((string) $n['type']),
        'title' => push_clean((string) $n['title'], 191), 'body' => push_clean($n['body'] ?? '', 500),
        'route' => $target !== '' ? push_route($target) : ['screen' => 'notifications'], 'url' => $target !== '' ? push_web_url($target) : null,
        'actor' => $actor > 0 && isset($actors[$actor]) ? ['id' => $actor, 'name' => $actors[$actor]] : null,
        'read' => $n['read_at'] !== null, 'created_at' => api_v1_time((string) $n['created_at']),
    ];
}

/** GET /me/notifications?unread=1&cursor=&limit= */
function api_push_route_list(): array
{
    $me = api_auth_require_user();
    $uid = (int) $me['user']['id'];
    $pos = api_v1_cursor_param();
    $before = max(0, (int) ($pos['b'] ?? 0));
    $limit = api_v1_limit_param(API_PUSH_PAGE, 50);
    $st = db()->prepare('SELECT * FROM notifications WHERE user_id = ?' . ($before > 0 ? ' AND id < ?' : '') . (!empty($_GET['unread']) ? ' AND read_at IS NULL' : '') . ' ORDER BY id DESC LIMIT ' . ($limit + 1));
    $st->execute($before > 0 ? [$uid, $before] : [$uid]);
    $rows = $st->fetchAll();
    $next = null;
    if (count($rows) > $limit) {
        array_pop($rows);
        $next = ['b' => (int) $rows[count($rows) - 1]['id']];
    }
    $actors = [];
    $ids = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) ($r['actor_id'] ?? 0), $rows))));
    if ($ids) {
        $q = db()->query('SELECT id, name FROM users WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
        foreach ($q->fetchAll() as $u) {
            $actors[(int) $u['id']] = community_display_name((string) $u['name']);
        }
    }
    return api_v1_list(array_map(static fn (array $r): array => api_push_item($r, $actors), $rows), $next) + ['unread' => count_unread_notifications($uid)];
}

function api_push_counts(int $uid): array
{
    $notifications = count_unread_notifications($uid);
    $dm = function_exists('social_ready') && social_ready() ? dm_unread_counts($uid) : ['chats' => 0, 'requests' => 0];
    return ['notifications' => $notifications, 'chats' => (int) $dm['chats'], 'requests' => (int) $dm['requests'], 'badge' => $notifications + (int) $dm['chats']];
}

/** GET /me/notifications/unread-count: the numbers for the bell, the Messages tab and the app icon badge. */
function api_push_route_unread(): array
{
    $me = api_auth_require_user();
    return api_push_counts((int) $me['user']['id']);
}

/** POST /me/notifications/read {ids: [..]} or {all: true} */
function api_push_route_read(): array
{
    $me = api_auth_require_user();
    $uid = (int) $me['user']['id'];
    $b = api_v1_body();
    if (!empty($b['all'])) {
        mark_all_notifications_read($uid);
    } else {
        foreach (array_slice((array) ($b['ids'] ?? []), 0, 100) as $id) {
            mark_notification_read($uid, (int) $id);
        }
    }
    return api_push_counts($uid);
}

/** PUT /me/notifications/{id}/read */
function api_push_route_read_one(array $p): array
{
    $me = api_auth_require_user();
    $uid = (int) $me['user']['id'];
    mark_notification_read($uid, (int) $p['id']);
    return api_push_counts($uid);
}

function api_push_routes(): array
{
    return [
        ['PUT', '/me/devices/push', fn () => api_push_route_register()],
        ['DELETE', '/me/devices/push', fn () => api_push_route_unregister()],
        ['GET', '/me/push/settings', fn () => api_push_route_settings()],
        ['PUT', '/me/push/settings', fn () => api_push_route_settings_save()],
        ['POST', '/me/push/test', fn () => api_push_route_test()],
        ['GET', '/me/notifications', fn () => api_push_route_list()],
        ['GET', '/me/notifications/unread-count', fn () => api_push_route_unread()],
        ['POST', '/me/notifications/read', fn () => api_push_route_read()],
        ['PUT', '/me/notifications/{id}/read', fn ($p) => api_push_route_read_one($p)],
    ];
}
