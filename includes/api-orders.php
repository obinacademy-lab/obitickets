<?php
declare(strict_types=1);

/**
 * Buying tickets from the mobile app (Phase E of the mobile roadmap, 12/01). Routes are added to /api/v1 by
 * api_orders_routes(). Everything money-related is the website's own code, unchanged:
 *   resolve_checkout_cart()  prices, buyer fee, deals, promo codes, stock and per-person limits, read from the database
 *   payguard_check()         how often an account / a phone number may start payments
 *   create_pending_order()   reserves the tickets under row locks, then sends the MTN / Airtel prompt through ioTec
 *   resolve_order_with_iotec() checks the payment; finalize_order_success() issues the tickets exactly once
 *
 * What the app adds on top:
 *  - POST /orders/quote shows the exact price first (nothing is reserved).
 *  - POST /orders needs an Idempotency-Key header. The same key again returns the first answer: never a second order,
 *    never a second prompt, even if the connection dropped after the server got the first request.
 *  - The order is refused if the price or the quantities changed since the person saw them (409 PRICE_CHANGED /
 *    CART_CHANGED, with the new quote) instead of quietly charging something else.
 *  - GET /orders/{id} checks the payment (at most every 3 seconds per order) and returns the tickets once paid.
 * A development computer never contacts ioTec (create_pending_order / resolve_order_with_iotec refuse there).
 */

const API_ORDER_MAX_LINES = 20;
const API_ORDER_MAX_QTY = 50;
const API_ORDER_POLL_EVERY = 3;   // seconds between real payment checks for one order

function api_orders_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) db()->query("SHOW TABLES LIKE 'api_idempotency'")->fetchColumn();
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/** Test hooks (tools/test-api-router.php, local tests only): stand-ins for ioTec. Never set on the live site. */
function api_orders_fake_collect(): ?callable
{
    return $GLOBALS['API_IOTEC_FAKE_COLLECT'] ?? null;
}

function api_orders_fake_status(): ?callable
{
    return $GLOBALS['API_IOTEC_FAKE_STATUS'] ?? null;
}

// ---------------------------------------------------------------------------------------------------- the cart

/**
 * Reads {event_id, items: [{ticket_type_id, quantity}], promo_code} and rebuilds the cart with the website's code.
 * @return array{cart:array, requested:array<int,int>, event:array}
 */
function api_orders_cart(array $b, int $userId): array
{
    $eventId = filter_var($b['event_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$eventId || $eventId < 1) {
        api_v1_error(422, 'INVALID_EVENT', 'Choose an event.');
    }
    $st = db()->prepare("SELECT id, slug, title FROM events WHERE id = ? AND status = 'PUBLISHED'");
    $st->execute([$eventId]);
    $event = $st->fetch();
    if (!$event) {
        api_v1_error(404, 'EVENT_NOT_FOUND', 'This event is not available.');
    }
    $items = $b['items'] ?? null;
    if (!is_array($items) || !$items || !array_is_list($items) || count($items) > API_ORDER_MAX_LINES) {
        api_v1_error(422, 'INVALID_ITEMS', 'Choose at least one ticket.');
    }
    $requested = [];
    foreach ($items as $it) {
        $tid = filter_var(is_array($it) ? ($it['ticket_type_id'] ?? null) : null, FILTER_VALIDATE_INT);
        $qty = filter_var(is_array($it) ? ($it['quantity'] ?? null) : null, FILTER_VALIDATE_INT);
        if (!$tid || $tid < 1 || $qty === false || $qty === null || $qty < 1 || $qty > API_ORDER_MAX_QTY) {
            api_v1_error(422, 'INVALID_ITEMS', 'Each ticket needs a ticket type and a quantity from 1 to ' . API_ORDER_MAX_QTY . '.');
        }
        $requested[(int) $tid] = ($requested[(int) $tid] ?? 0) + (int) $qty;
    }
    $promo = trim((string) ($b['promo_code'] ?? ''));
    $pending = ['event_slug' => $event['slug'], 'qty' => $requested, 'promo' => mb_substr(strtoupper($promo), 0, 32)];
    $cart = resolve_checkout_cart($pending, $userId);
    if (isset($cart['error'])) {
        match ($cart['error']) {
            'event_not_found' => api_v1_error(404, 'EVENT_NOT_FOUND', 'This event is not available.'),
            'event_ended' => api_v1_error(409, 'EVENT_ENDED', 'This event has ended, so tickets are no longer on sale.'),
            'limit_reached' => api_v1_error(409, 'LIMIT_REACHED', $cart['notices'][0] ?? 'You have reached the per-person ticket limit for this event.'),
            default => api_v1_error(409, 'NOT_AVAILABLE', 'These tickets are sold out or no longer on sale.'),
        };
    }
    return ['cart' => $cart, 'requested' => $requested, 'event' => $event];
}

/** The price breakdown as the app shows it (whole UGX). */
function api_orders_quote_payload(array $cart, string $promoCode): array
{
    $m = static fn ($v) => (int) round((float) $v);
    $questions = array_map(static fn ($q) => [
        'id' => (int) $q['id'],
        'label' => (string) $q['label'],
        'kind' => (string) $q['kind'],
        'required' => (bool) (int) $q['required'],
        'choices' => $q['choices'] ?? [],
    ], event_questions((int) $cart['event']['id']));
    return [
        'event' => ['id' => (int) $cart['event']['id'], 'title' => (string) $cart['event']['title']],
        'lines' => array_map(static fn ($l) => [
            'ticket_type_id' => (int) $l['tier_id'],
            'name' => (string) $l['name'],
            'quantity' => (int) $l['quantity'],
            'admits' => (int) ($l['admits'] ?? 1),
            'unit_price' => $m($l['unit_price']),
            'line_total' => $m($l['line_total']),
        ], $cart['lineItems']),
        'gross' => $m($cart['gross']),
        'discounts' => array_map(static fn ($d) => ['label' => (string) $d[0], 'amount' => $m($d[1])], $cart['discounts'] ?? []),
        'promo' => $promoCode === '' ? null : ['code' => strtoupper($promoCode), 'applied' => !empty($cart['promo']), 'error' => $cart['promoError'] ?? null],
        'subtotal' => $m($cart['subtotal']),
        'service_fee' => $m($cart['fee']),
        'total' => $m($cart['total']),
        'currency' => (string) $cart['currency'],
        'is_free' => !empty($cart['isFree']),
        'requires_phone' => empty($cart['isFree']),
        'notices' => array_values($cart['notices'] ?? []),
        'questions' => $questions,
    ];
}

function api_orders_route_quote(): array
{
    $me = api_auth_require_user();
    $b = api_v1_body();
    $c = api_orders_cart($b, (int) $me['user']['id']);
    if (function_exists('api_soc_moment_for_order') && !empty($b['source_moment_id'])) {
        api_soc_moment_for_order((int) $b['source_moment_id'], (int) $c['event']['id'], (int) $me['user']['id'], true);   // "checkout started" for that video
    }
    return ['quote' => api_orders_quote_payload($c['cart'], (string) ($b['promo_code'] ?? ''))];
}

// ---------------------------------------------------------------------------------------------------- the order payload

function api_orders_mask_phone(?string $phone): ?string
{
    $d = preg_replace('/\D/', '', (string) $phone) ?? '';
    return $d === '' ? null : str_repeat('•', max(0, strlen($d) - 3)) . substr($d, -3);
}

/**
 * The order as the app sees it. $viewerId is the person asking (always the buyer here). A ticket the buyer sent to a
 * friend who accepted it is listed WITHOUT its code: the code now belongs to the friend (same as the website's order
 * page). Fixed 12/01 in Phase F; before that this payload listed every code of the order.
 */
function api_orders_payload(array $o, int $viewerId): array
{
    $m = static fn ($v) => (int) round((float) $v);
    $items = [];
    $tickets = [];
    $names = [];
    foreach ($o['items'] ?? [] as $it) {
        $items[] = ['ticket_type_id' => (int) $it['ticket_type_id'], 'name' => (string) $it['tier_name'], 'quantity' => (int) $it['quantity'], 'unit_price' => $m($it['unit_price'])];
        if ($o['status'] === 'PAID') {
            foreach ($it['tickets'] ?? [] as $t) {
                $holder = (int) ($t['holder_user_id'] ?? 0);
                if ($holder !== 0 && $holder !== $viewerId) {
                    if (!isset($names[$holder])) {
                        $st = db()->prepare('SELECT name FROM users WHERE id = ?');
                        $st->execute([$holder]);
                        $names[$holder] = (string) ($st->fetchColumn() ?: 'a friend');
                    }
                    $tickets[] = ['id' => (int) $t['id'], 'code' => null, 'ticket_type' => (string) $it['tier_name'], 'status' => (string) $t['status'], 'sent_to' => $names[$holder]];
                    continue;
                }
                $tickets[] = ['id' => (int) $t['id'], 'code' => (string) $t['ticket_code'], 'ticket_type' => (string) $it['tier_name'], 'status' => (string) $t['status'], 'sent_to' => null];
            }
        }
    }
    $out = [
        'id' => (int) $o['id'],
        'status' => (string) $o['status'],
        'status_message' => $o['status_message'] ?? null,
        'event' => ['id' => (int) $o['event_id'], 'title' => (string) $o['event_title'], 'slug' => (string) $o['event_slug'], 'starts_at' => api_v1_time($o['event_starts_at'] ?? null), 'venue_name' => $o['venue_name'] ?? null],
        'items' => $items,
        'subtotal' => $m($o['subtotal_amount']),
        'discount' => $m($o['discount_amount'] ?? 0),
        'service_fee' => $m($o['service_fee_amount']),
        'total' => $m($o['total_amount']),
        'currency' => (string) $o['currency'],
        'phone' => api_orders_mask_phone($o['phone'] ?? null),
        'created_at' => api_v1_time($o['created_at'] ?? null),
        'paid_at' => api_v1_time($o['paid_at'] ?? null),
        'tickets' => $tickets,
    ];
    if ($o['status'] === 'PENDING') {
        $out['next_check_seconds'] = 4;   // approve the prompt on the phone; the app asks again after this many seconds
    }
    return $out;
}

function api_orders_load(int $orderId, int $userId): array
{
    $o = get_order_for_user($orderId, $userId);
    if (!$o) {
        api_v1_error(404, 'ORDER_NOT_FOUND', 'Order not found.');
    }
    return $o;
}

// ---------------------------------------------------------------------------------------------------- idempotency

/** Claims the key, or answers now: the stored first result (a replay), 409 while the first is still running, 422 on reuse. */
function api_orders_idem_claim(int $userId, string $key, string $hash): void
{
    $pdo = db();
    try {
        $pdo->prepare('INSERT INTO api_idempotency (user_id, idem_key, request_hash) VALUES (?, ?, ?)')->execute([$userId, $key, $hash]);
        return;
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? 0) !== 1062) {
            throw $e;
        }
    }
    $st = $pdo->prepare('SELECT * FROM api_idempotency WHERE user_id = ? AND idem_key = ?');
    $st->execute([$userId, $key]);
    $row = $st->fetch();
    if (!$row) {
        api_v1_error(409, 'REQUEST_IN_PROGRESS', 'Your order is still being placed. Please wait a moment.', ['Retry-After' => '3']);
    }
    if (!hash_equals((string) $row['request_hash'], $hash)) {
        api_v1_error(422, 'IDEMPOTENCY_KEY_REUSED', 'This payment key was already used for a different order. The app must make a new key for a new order.');
    }
    if ($row['status'] === 'DONE') {
        header('Idempotent-Replayed: true');
        api_v1_send((int) $row['response_code'], (array) json_decode((string) $row['response_body'], true));
    }
    api_v1_error(409, 'REQUEST_IN_PROGRESS', 'Your order is still being placed. Please wait a moment.', ['Retry-After' => '3']);
}

/** The first result is stored for replays, then sent. */
function api_orders_idem_finish(int $userId, string $key, ?int $orderId, int $code, array $body): never
{
    db()->prepare("UPDATE api_idempotency SET status = 'DONE', order_id = ?, response_code = ?, response_body = ? WHERE user_id = ? AND idem_key = ?")
        ->execute([$orderId, $code, json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $userId, $key]);
    api_v1_send($code, $body);
}

/** Nothing was created (bad input, sold out ...): the key is released so the same Pay can be tried again after a fix. */
function api_orders_idem_release(int $userId, string $key): void
{
    db()->prepare("DELETE FROM api_idempotency WHERE user_id = ? AND idem_key = ? AND status = 'IN_PROGRESS' AND order_id IS NULL")->execute([$userId, $key]);
}

// ---------------------------------------------------------------------------------------------------- POST /orders

function api_orders_route_create(): never
{
    set_time_limit(45);   // the ioTec calls can each take up to 15 seconds
    $me = api_auth_require_user();
    if (!api_orders_ready()) {
        api_v1_error(503, 'NOT_AVAILABLE_YET', 'Buying in the app is not switched on yet. Please use the website for now.');
    }
    $uid = (int) $me['user']['id'];
    $key = (string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $key)) {
        api_v1_error(422, 'IDEMPOTENCY_KEY_REQUIRED', 'The app must send an Idempotency-Key header (8-64 letters, digits, - or _) with every order.');
    }
    $b = api_v1_body();
    $hash = hash('sha256', (string) json_encode([
        'event_id' => $b['event_id'] ?? null, 'items' => $b['items'] ?? null, 'promo_code' => $b['promo_code'] ?? null,
        'phone' => preg_replace('/\D/', '', (string) ($b['phone'] ?? '')), 'answers' => $b['answers'] ?? null,
    ]));
    api_orders_idem_claim($uid, $key, $hash);

    // From here on, any answer that creates nothing releases the key (shutdown runs before the response is sent).
    $created = false;
    register_shutdown_function(static function () use (&$created, $uid, $key) {
        if (!$created) {
            api_orders_idem_release($uid, $key);
        }
    });

    $c = api_orders_cart($b, $uid);
    $cart = $c['cart'];
    $promoCode = (string) ($b['promo_code'] ?? '');
    $quote = api_orders_quote_payload($cart, $promoCode);

    // never charge something other than what the person saw
    $got = [];
    foreach ($cart['lineItems'] as $l) {
        $got[(int) $l['tier_id']] = (int) $l['quantity'];
    }
    ksort($got);
    $want = $c['requested'];
    ksort($want);
    if ($got !== $want) {
        api_v1_send(409, ['error' => ['code' => 'CART_CHANGED', 'message' => $cart['notices'][0] ?? 'Some of these tickets are no longer available in that number. Check the new total.', 'request_id' => api_v1_request_id()], 'quote' => $quote]);
    }
    if (trim($promoCode) !== '' && empty($cart['promo'])) {
        api_v1_send(422, ['error' => ['code' => 'PROMO_INVALID', 'message' => $cart['promoError'] ?? 'That promo code cannot be used.', 'request_id' => api_v1_request_id()], 'quote' => $quote]);
    }
    if (array_key_exists('expected_total', $b) && (int) $b['expected_total'] !== $quote['total']) {
        api_v1_send(409, ['error' => ['code' => 'PRICE_CHANGED', 'message' => 'The total changed to ' . $quote['currency'] . ' ' . number_format($quote['total']) . '. Please check and pay again.', 'request_id' => api_v1_request_id()], 'quote' => $quote]);
    }

    $isFree = !empty($cart['isFree']);
    $phone = trim((string) ($b['phone'] ?? ''));
    if (!$isFree && strlen(preg_replace('/\D/', '', $phone) ?? '') < 9) {
        api_v1_error(422, 'INVALID_PHONE', 'Enter the MTN or Airtel number that will pay.');
    }
    if (!$isFree) {
        $blocked = payguard_check($uid, $phone);
        if ($blocked) {
            error_log('[payguard] app: blocked user ' . $uid . ' (' . $blocked['code'] . ')');
            payguard_alert_if_needed();
            ipguard_note('pay_refused');
            api_v1_error(429, 'PAYMENT_LIMIT', $blocked['message']);
        }
    }
    [$answers, $answerError] = validate_answers(event_questions((int) $cart['event']['id']), is_array($b['answers'] ?? null) ? $b['answers'] : []);
    if ($answerError !== null) {
        api_v1_error(422, 'ANSWERS_REQUIRED', $answerError);
    }

    try {
        $orderId = create_pending_order(
            $uid,
            (int) $cart['event']['id'],
            (string) $cart['event']['title'],
            $cart['lineItems'],
            $cart['subtotal'],
            $cart['fee'],
            $cart['total'],
            $cart['currency'],
            $isFree ? '' : $phone,
            ['discount' => (float) ($cart['discount'] ?? 0), 'promo_id' => !empty($cart['promo']) ? (int) $cart['promo']['id'] : null,
             'note' => implode(', ', array_column($cart['discounts'] ?? [], 0)) ?: null],
            api_orders_fake_collect()
        );
    } catch (InsufficientTicketsException $e) {
        api_v1_send(409, ['error' => ['code' => 'NOT_AVAILABLE', 'message' => $e->getMessage(), 'request_id' => api_v1_request_id()]]);
    }
    $created = true;
    db()->prepare('UPDATE api_idempotency SET order_id = ? WHERE user_id = ? AND idem_key = ?')->execute([$orderId, $uid, $key]);

    payguard_alert_if_needed();   // many failures in a short time emails the admins (never blocks the payment)
    // came from a video's Get tickets (POST /posts/{id}/ticket-tap): credit the sale to it, like the website (never blocks)
    if (function_exists('api_soc_moment_for_order') && !empty($b['source_moment_id'])) {
        try {
            $mid = api_soc_moment_for_order((int) $b['source_moment_id'], (int) $cart['event']['id'], $uid, false);
            if ($mid) {
                db()->prepare('UPDATE orders SET source_moment_id = ? WHERE id = ? AND source_moment_id IS NULL')->execute([$mid, $orderId]);
            }
        } catch (Throwable $e) {
            error_log('[moments] app attribution failed: ' . $e->getMessage());
        }
    }
    try {
        save_order_answers($orderId, $answers);
    } catch (Throwable $e) {
        error_log('[questions] app: saving answers failed for order ' . $orderId . ': ' . $e->getMessage());
    }

    $order = api_orders_load($orderId, $uid);
    if ($order['status'] === 'FAILED') {
        api_orders_idem_finish($uid, $key, $orderId, 502, ['error' => ['code' => 'PAYMENT_START_FAILED', 'message' => $order['status_message'] ?? "We couldn't start the mobile money payment. Please try again.", 'request_id' => api_v1_request_id()], 'order' => api_orders_payload($order, $uid)]);
    }
    api_orders_idem_finish($uid, $key, $orderId, 201, ['order' => api_orders_payload($order, $uid)]);
}

// ---------------------------------------------------------------------------------------------------- GET /orders/{id}

function api_orders_route_show(array $p): array
{
    set_time_limit(45);
    $me = api_auth_require_user();
    $uid = (int) $me['user']['id'];
    $o = api_orders_load((int) $p['id'], $uid);
    if ($o['status'] === 'PENDING') {
        // ask ioTec at most every few seconds per order, however often the app polls
        $n = api_v1_counter_hit('order-poll:' . (int) $o['id'], API_ORDER_POLL_EVERY);
        if ($n === null || $n <= 1) {
            resolve_order_with_iotec($o, api_orders_fake_status());
            $o = api_orders_load((int) $p['id'], $uid);
        }
    }
    return ['order' => api_orders_payload($o, $uid)];
}

/** POST /orders/{id}/recheck: "I paid but it says failed". Same as the website's button (recheck_order_payment). */
function api_orders_route_recheck(array $p): array
{
    set_time_limit(45);
    $me = api_auth_require_user();
    $uid = (int) $me['user']['id'];
    $o = api_orders_load((int) $p['id'], $uid);
    $n = api_v1_counter_hit('order-recheck:' . (int) $o['id'], 600);
    if ($n !== null && $n > 5) {
        api_v1_error(429, 'RATE_LIMITED', 'Please wait a few minutes before checking this payment again.', ['Retry-After' => (string) api_v1_window_left(600)]);
    }
    $result = recheck_order_payment($uid, (int) $o['id'], api_orders_fake_status());
    $messages = [
        'paid' => 'Payment confirmed. Your tickets are ready.',
        'pending' => 'Still waiting for the payment. Approve the prompt on your phone.',
        'failed' => 'This payment did not go through. No tickets were issued.',
        'unavailable' => 'We could not reach the payment service. Please try again in a minute.',
        'refund_needed' => 'Your payment arrived but these tickets are no longer available. Our team will refund you.',
    ];
    return ['result' => $result, 'message' => $messages[$result] ?? '', 'order' => api_orders_payload(api_orders_load((int) $o['id'], $uid), $uid)];
}

// ---------------------------------------------------------------------------------------------------- GET /me/orders

function api_orders_route_list(): array
{
    $me = api_auth_require_user();
    $limit = api_v1_limit_param(20, 50);
    $pos = api_v1_cursor_param();
    $params = [(int) $me['user']['id']];
    $where = 'o.user_id = ?';
    if ($pos !== null) {
        $where .= ' AND o.id < ?';
        $params[] = (int) ($pos['id'] ?? 0);
    }
    $st = db()->prepare("
        SELECT o.id, o.status, o.total_amount, o.currency, o.created_at, o.paid_at, e.id AS event_id, e.title AS event_title, e.slug AS event_slug,
               e.starts_at AS event_starts_at, e.banner_image,
               (SELECT COALESCE(SUM(oi.quantity * COALESCE(oi.admits, 1)), 0) FROM order_items oi WHERE oi.order_id = o.id) AS ticket_count
        FROM orders o JOIN events e ON e.id = o.event_id
        WHERE $where ORDER BY o.id DESC LIMIT " . ($limit + 1));
    $st->execute($params);
    $rows = $st->fetchAll();
    $more = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    $items = array_map(static fn ($r) => [
        'id' => (int) $r['id'],
        'status' => (string) $r['status'],
        'total' => (int) round((float) $r['total_amount']),
        'currency' => (string) $r['currency'],
        'ticket_count' => (int) $r['ticket_count'],
        'created_at' => api_v1_time($r['created_at']),
        'paid_at' => api_v1_time($r['paid_at']),
        'event' => ['id' => (int) $r['event_id'], 'title' => (string) $r['event_title'], 'slug' => (string) $r['event_slug'], 'starts_at' => api_v1_time($r['event_starts_at']), 'image_url' => api_disc_url($r['banner_image'] ?? null)],
    ], $rows);
    return api_v1_list($items, $more ? ['id' => (int) end($rows)['id']] : null);
}

/** @return list<array{0:string,1:string,2:callable}> */
function api_orders_routes(): array
{
    return [
        ['POST', '/orders/quote', fn () => api_orders_route_quote()],
        ['POST', '/orders', fn () => api_orders_route_create()],
        ['GET', '/orders/{id}', fn ($p) => api_orders_route_show($p)],
        ['POST', '/orders/{id}/recheck', fn ($p) => api_orders_route_recheck($p)],
        ['GET', '/me/orders', fn () => api_orders_route_list()],
    ];
}

/** Old idempotency rows are removed (cron, via api_v1_housekeeping()). */
function api_orders_housekeeping(): int
{
    if (!api_orders_ready()) {
        return 0;
    }
    return (int) db()->exec('DELETE FROM api_idempotency WHERE created_at < NOW() - INTERVAL 2 DAY LIMIT 20000');
}
