<?php
declare(strict_types=1);

/**
 * OBI COINS and OBI GIFTS in the app (Phase H1 of the mobile roadmap, 12/02). Routes are added to /api/v1 by api_wallet_routes().
 * Every rule is the website's own (includes/coins.php and gifts.php): the packages and the "any amount" price come from the
 * admin's settings, a purchase is credited only after OUR server has asked ioTec and heard "paid" (once), gifts paid with
 * coins are one atomic step with no phone prompt, an organizer cannot gift themselves or their own team, and the money
 * limits and throttles are the website's.
 *
 * Money: coins are whole numbers; a gift paid with coins shows coins only (never a UGX price beside it, like the website).
 * Paying always needs the Idempotency-Key header (8-64 letters, digits, - or _): the same key never charges twice.
 * Real payments are refused on a development computer by the website's own code; the tests use the order tests' fakes.
 * All picture and sound addresses are full https:// URLs.
 */

const API_WAL_PAGE = 20;

function api_wal_key(): string
{
    $key = (string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $key)) {
        api_v1_error(422, 'IDEMPOTENCY_KEY_REQUIRED', 'The app must send an Idempotency-Key header (8-64 letters, digits, - or _) with every payment.');
    }
    return $key;
}

/** The fakes of the tests, else the website's own choice (null = real ioTec, which the website refuses on a development computer). */
function api_wal_collect(): ?callable
{
    return api_orders_fake_collect() ?? gift_collect_fn();
}

function api_wal_status_fn(): ?callable
{
    return api_orders_fake_status() ?? gift_status_fn();
}

function api_wal_coins_ready(): void
{
    if (!function_exists('coins_ready') || !coins_ready()) {
        api_v1_error(503, 'NOT_AVAILABLE_YET', 'OBI COINS is not available right now.');
    }
}

function api_wal_gifts_ready(): void
{
    if (!function_exists('gifts_ready') || !gifts_ready() || !gifts_enabled()) {
        api_v1_error(503, 'GIFTS_OFF', 'Gifts are not available right now.');
    }
}

/** A gift for the catalogue sheet, with full addresses for the picture, animation and sound. */
function api_wal_gift_shape(array $g, bool $coins): array
{
    $s = gift_public_shape($g, $coins);
    foreach (['image', 'animAsset', 'soundAsset'] as $k) {
        if (!empty($s[$k]) && is_string($s[$k])) {
            $s[$k] = api_disc_url($s[$k]);
        }
    }
    return $s;
}

function api_wal_delivery(?array $d): ?array
{
    if (!$d) {
        return null;
    }
    foreach (['image', 'animAsset', 'soundAsset'] as $k) {
        if (!empty($d['gift'][$k]) && is_string($d['gift'][$k])) {
            $d['gift'][$k] = api_disc_url($d['gift'][$k]);
        }
    }
    return $d;
}

// ---------------------------------------------------------------------------------------------------- the wallet

/** GET /me/wallet: the balance, what can be bought, the suggested number and a payment still waiting. */
function api_wal_route_wallet(): array
{
    $me = api_auth_require_user();
    $user = $me['user'];
    api_wal_coins_ready();
    $uid = (int) $user['id'];
    $open = coin_purchase_open($uid);
    $cs = coin_custom_settings();
    $rate = coin_rate_current();
    return [
        'enabled' => coins_enabled(),
        'wallet' => coin_wallet($uid),
        'packages' => array_map('coin_package_public', coin_packages_active()),
        'custom' => $cs['on'] ? ['price_per_coin_e4' => (int) $cs['price_e4'], 'min_coins' => (int) $cs['min_coins'], 'max_coins' => (int) $cs['max_coins']] : null,
        'min_purchase_ugx' => COIN_MIN_PURCHASE_UGX,
        'phone' => coin_phone_hint($user),
        'open_purchase' => $open ? ['id' => (int) $open['id'], 'price' => (int) $open['price_ugx'], 'coins' => (int) $open['coins'] + (int) $open['bonus_coins'], 'phone' => coin_phone_display((string) $open['phone']), 'created_at' => api_v1_time((string) $open['created_at'])] : null,
        'poll_seconds' => 3,
        'ugx_per_coin' => $rate ? $rate['rate_e4'] / 10000 : null,
    ];
}

/** POST /me/wallet/purchases {package_id | custom_coins, phone, method?} with Idempotency-Key: asks ioTec to prompt the phone. */
function api_wal_route_purchase_start(): never
{
    set_time_limit(45);   // the ioTec calls can each take up to 15 seconds
    $me = api_auth_require_user();
    $user = $me['user'];
    api_wal_coins_ready();
    if (!coins_enabled()) {
        api_v1_error(503, 'COINS_OFF', 'OBI COINS is not available right now.');
    }
    $key = api_wal_key();
    $b = api_v1_body();
    $res = coin_purchase_start(
        $user,
        max(0, (int) ($b['package_id'] ?? 0)),
        trim((string) ($b['phone'] ?? '')),
        $key,
        isset($b['method']) ? (string) $b['method'] : null,
        api_wal_collect(),
        isset($b['custom_coins']) ? (int) $b['custom_coins'] : null
    );
    if (!$res['ok']) {
        if (!empty($res['throttled'])) {
            if (function_exists('ipguard_note')) {
                ipguard_note('pay_refused');
            }
            api_v1_error(429, 'RATE_LIMITED', (string) $res['error']);
        }
        api_v1_error(422, 'PURCHASE_REFUSED', (string) $res['error']);
    }
    api_v1_send(!empty($res['reused']) ? 200 : 202, ['purchase' => ['id' => (int) $res['id'], 'reference' => $res['reference'], 'price' => (int) $res['price'], 'coins' => (int) $res['coins'], 'bonus' => (int) $res['bonus'], 'status' => 'PENDING'], 'message' => 'Check your phone and approve the mobile money prompt. Please do not pay twice.']);
}

/** GET /me/wallet/purchases/{id}: asks ioTec (at most every 3 seconds); the coins are credited once, on "paid". */
function api_wal_route_purchase_poll(array $p): array
{
    set_time_limit(45);
    $me = api_auth_require_user();
    $uid = (int) $me['user']['id'];
    api_wal_coins_ready();
    $id = (int) $p['id'];
    $own = db()->prepare('SELECT 1 FROM coin_purchases WHERE id = ? AND user_id = ?');
    $own->execute([$id, $uid]);
    if (!$own->fetchColumn()) {
        api_v1_error(404, 'PURCHASE_NOT_FOUND', 'Purchase not found.');
    }
    $n = api_v1_counter_hit('coinpoll:' . $id, 3);
    if ($n !== null && $n > 1) {
        return ['purchase' => ['id' => $id, 'status' => 'PENDING'], 'message' => null, 'balance' => coin_wallet($uid)['balance'], 'throttled' => true];
    }
    $r = coin_purchase_poll($id, $uid, api_wal_status_fn());
    $out = ['purchase' => ['id' => $id, 'status' => $r['status']], 'message' => $r['message'], 'balance' => $r['balance']];
    if ($r['status'] === 'PAID') {
        $q = db()->prepare('SELECT coins, bonus_coins, price_ugx FROM coin_purchases WHERE id = ? AND user_id = ?');
        $q->execute([$id, $uid]);
        if ($row = $q->fetch()) {
            $out['purchase']['credited'] = (int) $row['coins'] + (int) $row['bonus_coins'];
            $out['purchase']['price'] = (int) $row['price_ugx'];
        }
    }
    return $out;
}

/** GET /me/wallet/history?cursor=: every coin that came in or went out. */
function api_wal_route_history(): array
{
    $me = api_auth_require_user();
    api_wal_coins_ready();
    $pos = api_v1_cursor_param();
    $h = coin_wallet_history((int) $me['user']['id'], api_v1_limit_param(API_WAL_PAGE, 50), max(0, (int) ($pos['b'] ?? 0)));
    $items = array_map(static fn (array $r): array => [
        'id' => (int) $r['id'], 'type' => (string) $r['entry_type'], 'label' => (string) $r['label'], 'coins' => (int) $r['coins'], 'balance_after' => (int) $r['balance_after'],
        'note' => $r['note'], 'created_at' => api_v1_time((string) $r['created_at']),
    ], $h['rows']);
    return api_v1_list($items, $h['next'] ? ['b' => (int) $h['next']] : null);
}

/** GET /me/gifts/sent?cursor=: the gifts this person has sent. */
function api_wal_route_gifts_sent(): array
{
    $me = api_auth_require_user();
    if (!function_exists('gifts_ready') || !gifts_ready()) {
        return api_v1_list([], null);
    }
    $pos = api_v1_cursor_param();
    $g = gift_sent_history((int) $me['user']['id'], api_v1_limit_param(15, 50), max(0, (int) ($pos['b'] ?? 0)));
    $items = array_map(static fn (array $r): array => [
        'id' => (int) $r['id'], 'sent_at' => api_v1_time((string) $r['when']), 'gift' => $r['gift'], 'emoji' => $r['emoji'], 'quantity' => (int) $r['quantity'], 'to' => $r['to'],
        'coins' => $r['coins'], 'ugx' => $r['ugx'], 'reversed' => (bool) $r['reversed'], 'anonymous' => (bool) $r['anonymous'],
    ], $g['rows']);
    return api_v1_list($items, $g['next'] ? ['b' => (int) $g['next']] : null);
}

// ---------------------------------------------------------------------------------------------------- gifts

/** GET /gifts: the catalogue (public). With OBI COINS on, prices are coins; otherwise UGX. */
function api_wal_route_gifts(): array
{
    if (!function_exists('gifts_ready') || !gifts_ready() || !gifts_enabled()) {
        return ['enabled' => false, 'mode' => null, 'gifts' => [], 'categories' => []];
    }
    $coins = function_exists('coins_enabled') && coins_enabled();
    return ['enabled' => true, 'mode' => $coins ? 'coins' : 'direct', 'gifts' => array_map(static fn ($g) => api_wal_gift_shape($g, $coins), gift_catalog_for($coins)), 'categories' => GIFT_CATEGORIES];
}

/** GET /organizers/{id}/gift-options?post_id=: everything the Gift sheet needs, and why a gift to them might not be possible. */
function api_wal_route_gift_options(array $p): array
{
    $me = api_auth_require_user();
    $user = $me['user'];
    api_wal_gifts_ready();
    $uid = (int) $user['id'];
    $orgId = (int) $p['id'];
    $postId = isset($_GET['post_id']) && ctype_digit((string) $_GET['post_id']) ? (int) $_GET['post_id'] : null;
    $st = db()->prepare("SELECT COALESCE(NULLIF(op.org_name, ''), u.name) AS name, (op.verification_status = 'VERIFIED') AS verified FROM users u LEFT JOIN organizer_profiles op ON op.user_id = u.id WHERE u.id = ? AND u.role = 'ORGANIZER'");
    $st->execute([$orgId]);
    $org = $st->fetch();
    if (!$org) {
        api_v1_error(404, 'ORGANIZER_NOT_FOUND', 'That organizer could not be found.');
    }
    $coins = function_exists('coins_enabled') && coins_enabled();
    return [
        'organizer' => ['id' => $orgId, 'name' => $org['name'], 'verified' => (int) $org['verified'] === 1, 'avatar_url' => function_exists('user_avatar_url') ? api_disc_url(user_avatar_url($orgId)) : null],
        'recipient_error' => gift_recipient_error($orgId, $uid, $postId),
        'mode' => $coins ? 'coins' : 'direct',
        'gifts' => array_map(static fn ($g) => api_wal_gift_shape($g, $coins), gift_catalog_for($coins)),
        'categories' => GIFT_CATEGORIES,
        'wallet' => $coins ? ['balance' => coin_wallet($uid)['balance']] : null,
        'limits' => ['max_quantity' => GIFT_MAX_QUANTITY, 'min_ugx' => GIFT_MIN_UGX, 'max_ugx' => $coins ? null : GIFT_MAX_PAYMENT_UGX, 'daily_ugx' => $coins ? null : GIFT_DAILY_CAP_UGX],
        'phone' => $coins ? '' : gift_phone_hint($user),
    ];
}

/**
 * POST /organizers/{id}/gifts {gift_id, quantity, anonymous, post_id, phone?, method?} with Idempotency-Key.
 * OBI COINS on: paid from the wallet at once (201 + the delivery to animate). Off: a mobile money prompt (202, then poll).
 */
function api_wal_route_gift_send(array $p): never
{
    set_time_limit(45);
    $me = api_auth_require_user();
    $user = $me['user'];
    api_wal_gifts_ready();
    $key = api_wal_key();
    $uid = (int) $user['id'];
    $orgId = (int) $p['id'];
    $b = api_v1_body();
    $giftId = max(0, (int) ($b['gift_id'] ?? 0));
    $qty = (int) ($b['quantity'] ?? 1);
    $anon = !empty($b['anonymous']);
    $postId = !empty($b['post_id']) ? (int) $b['post_id'] : null;
    if (function_exists('coins_enabled') && coins_enabled()) {
        $r = coin_gift_send($user, $orgId, $giftId, $qty, $anon, $postId, $key);
        if (!$r['ok']) {
            if (!empty($r['insufficient'])) {
                api_v1_send(402, ['error' => ['code' => 'INSUFFICIENT_COINS', 'message' => (string) $r['error'], 'request_id' => api_v1_request_id()], 'balance' => (int) $r['balance'], 'needed' => (int) $r['needed']]);
            }
            api_v1_error(!empty($r['throttled']) ? 429 : 422, !empty($r['throttled']) ? 'RATE_LIMITED' : 'GIFT_REFUSED', (string) $r['error']);
        }
        api_v1_send(!empty($r['reused']) ? 200 : 201, ['gift' => ['id' => (int) $r['id'], 'reference' => $r['reference'], 'status' => 'PAID', 'coins' => (int) $r['coins']], 'balance_after' => $r['balance_after'] ?? coin_wallet($uid)['balance'], 'delivery' => api_wal_delivery(gift_delivery_payload((int) $r['id']))]);
    }
    $r = gift_start($user, $orgId, $giftId, $qty, $anon, trim((string) ($b['phone'] ?? '')), $postId, $key, isset($b['method']) ? (string) $b['method'] : null, api_wal_collect());
    if (!$r['ok']) {
        api_v1_error(422, 'GIFT_REFUSED', (string) $r['error']);
    }
    api_v1_send(202, ['gift' => ['id' => (int) $r['id'], 'reference' => $r['reference'], 'status' => 'PENDING', 'gross' => (int) $r['gross']], 'message' => 'Check your phone and approve the mobile money prompt.']);
}

/** GET /me/gifts/{id}: a gift paid by mobile money (OBI COINS off): asks ioTec (at most every 3 seconds). */
function api_wal_route_gift_status(array $p): array
{
    set_time_limit(45);
    $me = api_auth_require_user();
    $uid = (int) $me['user']['id'];
    api_wal_gifts_ready();
    $id = (int) $p['id'];
    $own = db()->prepare('SELECT 1 FROM gift_transactions WHERE id = ? AND sender_id = ?');
    $own->execute([$id, $uid]);
    if (!$own->fetchColumn()) {
        api_v1_error(404, 'GIFT_NOT_FOUND', 'Gift not found.');
    }
    $n = api_v1_counter_hit('giftpoll:' . $id, 3);
    if ($n !== null && $n > 1) {
        return ['gift' => ['id' => $id, 'status' => 'PENDING'], 'message' => null, 'throttled' => true];
    }
    $r = gift_poll($id, $uid, api_wal_status_fn());
    $out = ['gift' => ['id' => $id, 'status' => $r['status']], 'message' => $r['message']];
    if ($r['status'] === 'PAID') {
        $out['delivery'] = api_wal_delivery(gift_delivery_payload($id));
    }
    return $out;
}

function api_wallet_routes(): array
{
    return [
        ['GET', '/me/wallet', fn () => api_wal_route_wallet()],
        ['POST', '/me/wallet/purchases', fn () => api_wal_route_purchase_start()],
        ['GET', '/me/wallet/purchases/{id}', fn ($p) => api_wal_route_purchase_poll($p)],
        ['GET', '/me/wallet/history', fn () => api_wal_route_history()],
        ['GET', '/me/gifts/sent', fn () => api_wal_route_gifts_sent()],
        ['GET', '/me/gifts/{id}', fn ($p) => api_wal_route_gift_status($p)],
        ['GET', '/gifts', fn () => api_wal_route_gifts()],
        ['GET', '/organizers/{id}/gift-options', fn ($p) => api_wal_route_gift_options($p)],
        ['POST', '/organizers/{id}/gifts', fn ($p) => api_wal_route_gift_send($p)],
    ];
}
