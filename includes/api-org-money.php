<?php
declare(strict_types=1);

/**
 * Ticket money for organizers, in the app (Phase H3c of the mobile roadmap, 12/02): earnings, sales, orders, refund requests and payouts.
 * Routes are added to /api/v1 by api_org_money_routes(). Every figure and rule is the website's own: the numbers come from
 * includes/organizer.php (get_organizer_earnings_breakdown, get_orders_for_organizer, request_refund ...), withdrawals go through
 * payout_request() in includes/payouts.php (one at a time, checked under a lock, the reserve kept while events run, real sending refused on
 * a development computer). Permissions are the ones the pages check: earnings.view, sales.view, tickets.view, refunds.view, refunds.request,
 * payouts.view, payouts.request. Money is whole UGX.
 */

const API_ORG_MONEY_PAGE = 20;

function api_org_money_int($v): int
{
    return (int) round((float) $v);
}

const API_ORG_PAYOUT_METHODS = [['key' => 'MTN_MOMO', 'label' => 'MTN Mobile Money'], ['key' => 'AIRTEL_MONEY', 'label' => 'Airtel Money'], ['key' => 'BANK', 'label' => 'Bank transfer (paid by hand)']];

function api_org_money_page(): int
{
    $pos = api_v1_cursor_param();
    return max(1, (int) ($pos['p'] ?? 1));
}

// ---------------------------------------------------------------------------------------------------- earnings and sales

/** GET /organizer/earnings (earnings.view) */
function api_org_money_route_earnings(): array
{
    [, $ctx] = api_org_ctx('earnings.view');
    $orgId = (int) $ctx['organizer_id'];
    $e = get_organizer_earnings_breakdown($orgId);
    return ['earnings' => [
        'currency' => (string) $e['currency'], 'gross_ugx' => api_org_money_int($e['gross']), 'platform_fees_ugx' => api_org_money_int($e['platform_fees']), 'refunds_ugx' => api_org_money_int($e['refunds']),
        'net_ugx' => api_org_money_int($e['net_earnings']), 'commission_percent' => (float) rtrim(rtrim(number_format(PLATFORM_COMMISSION_RATE * 100, 2, '.', ''), '0'), '.'),
        'balance' => ['available_ugx' => api_org_money_int($e['available_balance']), 'pending_ugx' => api_org_money_int($e['pending_balance']), 'paid_out_ugx' => api_org_money_int($e['total_paid_out'])],
    ]];
}

/** GET /organizer/sales?days=7|30|90 (sales.view) */
function api_org_money_route_sales(): array
{
    [, $ctx] = api_org_ctx('sales.view');
    $days = (int) ($_GET['days'] ?? 30);
    $days = in_array($days, [7, 30, 90], true) ? $days : 30;
    $s = get_organizer_sales_summary((int) $ctx['organizer_id'], $days);
    return ['sales' => [
        'days' => $days, 'orders' => (int) $s['orders'], 'tickets_sold' => (int) $s['tickets_sold'], 'gross_ugx' => api_org_money_int($s['gross']), 'average_order_ugx' => api_org_money_int($s['aov']),
        'by_event' => array_map(static fn (array $r): array => ['event_id' => (int) $r['id'], 'title' => (string) $r['title'], 'orders' => (int) $r['orders'], 'revenue_ugx' => api_org_money_int($r['revenue'])], $s['by_event']),
        'by_tier' => array_map(static fn (array $r): array => ['event_id' => (int) $r['event_id'], 'event_title' => (string) $r['event_title'], 'tier' => (string) $r['name'], 'sold' => (int) $r['sold'], 'revenue_ugx' => api_org_money_int($r['revenue'])], $s['by_tier']),
    ]];
}

// ---------------------------------------------------------------------------------------------------- orders

function api_org_money_order_row(array $o): array
{
    return [
        'id' => (int) $o['id'], 'status' => (string) $o['status'], 'buyer' => ['name' => (string) $o['buyer_name'], 'email' => (string) $o['buyer_email']], 'event' => ['id' => (int) $o['event_id'], 'title' => (string) $o['event_title']],
        'total_ugx' => api_org_money_int($o['total_amount']), 'you_earn_ugx' => api_org_money_int((float) $o['subtotal_amount'] - (float) $o['commission_amount']), 'currency' => (string) $o['currency'],
        'refunded_ugx' => api_org_money_int($o['refund_amount'] ?? 0), 'created_at' => api_v1_time((string) $o['created_at']), 'paid_at' => api_v1_time($o['paid_at'] !== null ? (string) $o['paid_at'] : null),
    ];
}

/** GET /organizer/orders?status=PENDING|PAID|FAILED|CANCELLED|REFUNDED&q=&event_id=&cursor=&limit= (tickets.view) */
function api_org_money_route_orders(): array
{
    [, $ctx] = api_org_ctx('tickets.view');
    $orgId = (int) $ctx['organizer_id'];
    $status = strtoupper((string) ($_GET['status'] ?? ''));
    $filters = ['status' => in_array($status, ['PENDING', 'PAID', 'FAILED', 'CANCELLED', 'REFUNDED'], true) ? $status : '', 'q' => trim((string) ($_GET['q'] ?? '')), 'event_id' => max(0, (int) ($_GET['event_id'] ?? 0))];
    $per = api_v1_limit_param(API_ORG_MONEY_PAGE, 50);
    $page = api_org_money_page();
    $total = count_orders_for_organizer($orgId, $filters);
    $rows = get_orders_for_organizer($orgId, $filters, $per, ($page - 1) * $per);
    $pages = max(1, (int) ceil($total / $per));
    return api_v1_list(array_map('api_org_money_order_row', $rows), $page < $pages ? ['p' => $page + 1] : null) + ['total' => $total, 'counts' => get_organizer_order_status_counts($orgId)];
}

function api_org_money_refund_item(array $r): array
{
    return [
        'id' => (int) $r['id'], 'order_id' => (int) $r['order_id'], 'amount_ugx' => api_org_money_int($r['amount']), 'reason' => (string) $r['reason'], 'status' => (string) $r['status'],
        'label' => ['REQUESTED' => 'Waiting for obitickets', 'APPROVED' => 'Approved', 'REJECTED' => 'Declined', 'PROCESSED' => 'Refunded', 'COMPLETED' => 'Refunded'][$r['status']] ?? (string) $r['status'],
        'buyer_name' => (string) $r['buyer_name'], 'event_title' => (string) $r['event_title'], 'order_total_ugx' => api_org_money_int($r['total_amount']),
        'requested_at' => api_v1_time((string) $r['requested_at']), 'processed_at' => api_v1_time($r['processed_at'] !== null ? (string) $r['processed_at'] : null),
    ];
}

/** GET /organizer/orders/{id} (tickets.view): one order in full. Ticket codes are shown by their last 4 characters only. */
function api_org_money_route_order(array $p): array
{
    [, $ctx] = api_org_ctx('tickets.view');
    $orgId = (int) $ctx['organizer_id'];
    $o = get_order_detail_for_organizer($orgId, (int) $p['id']);
    if (!$o) {
        api_v1_error(404, 'ORDER_NOT_FOUND', 'Order not found.');
    }
    $open = null;
    foreach (get_refund_requests_for_organizer($orgId) as $rr) {
        if ((int) $rr['order_id'] === (int) $o['id'] && in_array($rr['status'], ['REQUESTED', 'APPROVED'], true)) {
            $open = api_org_money_refund_item($rr);
            break;
        }
    }
    $row = api_org_money_order_row($o + ['event_id' => $o['event_id']]);
    return ['order' => array_merge($row, [
        'buyer' => ['name' => (string) $o['buyer_name'], 'email' => (string) $o['buyer_email'], 'phone' => (string) ($o['buyer_phone'] ?? '')],
        'money' => [
            'subtotal_ugx' => api_org_money_int($o['subtotal_amount']), 'discount_ugx' => api_org_money_int($o['discount_amount'] ?? 0), 'discount_note' => ($o['discount_note'] ?? null) !== null ? (string) $o['discount_note'] : null,
            'service_fee_ugx' => api_org_money_int($o['service_fee_amount'] ?? 0), 'total_charged_ugx' => api_org_money_int($o['total_amount']), 'commission_ugx' => api_org_money_int($o['commission_amount']),
            'you_earn_ugx' => api_org_money_int((float) $o['subtotal_amount'] - (float) $o['commission_amount']), 'refunded_ugx' => api_org_money_int($o['refund_amount'] ?? 0),
        ],
        'payment_method' => (string) ($o['payment_method'] ?? ''), 'refund_reason' => ($o['refund_reason'] ?? null) !== null ? (string) $o['refund_reason'] : null,
        'items' => array_map(static fn (array $i): array => ['tier' => (string) $i['tier_name'], 'quantity' => (int) $i['quantity'], 'unit_price_ugx' => api_org_money_int($i['unit_price'])], $o['items']),
        'tickets' => array_map(static fn (array $t): array => ['code_tail' => substr((string) $t['ticket_code'], -4), 'status' => (string) $t['status'], 'checked_in_at' => api_v1_time($t['checked_in_at'] !== null ? (string) $t['checked_in_at'] : null)], $o['tickets']),
        'refund_request' => $open, 'can_request_refund' => $o['status'] === 'PAID' && $open === null && organizer_can($ctx, 'refunds.request'),
    ])];
}

// ---------------------------------------------------------------------------------------------------- refund requests

/** GET /organizer/refunds (refunds.view) */
function api_org_money_route_refunds(): array
{
    [, $ctx] = api_org_ctx('refunds.view');
    return ['items' => array_map('api_org_money_refund_item', get_refund_requests_for_organizer((int) $ctx['organizer_id']))];
}

/** POST /organizer/orders/{id}/refund {amount, reason} (refunds.request): asks obitickets to approve a refund (an admin decides). */
function api_org_money_route_refund_request(array $p): array
{
    [$user, $ctx] = api_org_ctx('refunds.request');
    $orgId = (int) $ctx['organizer_id'];
    $b = api_v1_body();
    $amount = $b['amount'] ?? null;
    if (is_string($amount) && ctype_digit($amount)) {
        $amount = (int) $amount;
    }
    if (!is_int($amount) && !is_float($amount)) {
        api_v1_error(422, 'INVALID_AMOUNT', 'Send amount as a number of shillings.');
    }
    $n = api_v1_counter_hit('refund-request:' . $orgId, 3600);
    if ($n !== null && $n > 30) {
        api_v1_error(429, 'RATE_LIMITED', 'Please try again later.', ['Retry-After' => (string) api_v1_window_left(3600)]);
    }
    [$ok, $err] = request_refund($orgId, (int) $p['id'], (float) $amount, (string) ($b['reason'] ?? ''));
    if (!$ok) {
        api_v1_error($err === 'Order not found.' ? 404 : 422, $err === 'Order not found.' ? 'ORDER_NOT_FOUND' : 'REFUND_REFUSED', (string) $err);
    }
    return ['ok' => true, 'message' => 'Refund request sent to obitickets for approval.'];
}

// ---------------------------------------------------------------------------------------------------- payouts

function api_org_money_payout_item(array $p): array
{
    $s = (string) $p['status'];
    [$label, $tone] = match ($s) {
        'PAID' => ['Paid', 'success'], 'PENDING' => ['Waiting', 'warn'], 'APPROVED' => ['Approved', 'warn'], 'PROCESSING' => ['Processing', 'warn'],
        'FAILED' => ['Not sent, money returned', 'danger'], 'REJECTED' => ['Declined', 'danger'], default => [ucfirst(strtolower($s)), 'muted'],
    };
    $note = (string) ($p['notes'] ?? '');
    return [
        'id' => (int) $p['id'], 'amount_ugx' => api_org_money_int($p['amount']), 'method' => (string) $p['method'], 'destination' => (string) $p['destination'], 'status' => $s, 'label' => $label, 'tone' => $tone,
        'requested_at' => api_v1_time((string) $p['requested_at']), 'done_at' => api_v1_time($p['processed_at'] !== null ? (string) $p['processed_at'] : null), 'note' => str_starts_with($note, 'Queued: ') ? substr($note, 8) : null,
    ];
}

function api_org_money_payout_by_id(int $orgId, int $id): ?array
{
    foreach (get_payouts_for_organizer($orgId) as $p) {
        if ((int) $p['id'] === $id) {
            return api_org_money_payout_item($p);
        }
    }
    return null;
}

function api_org_money_balance(int $orgId): array
{
    $b = get_organizer_balance($orgId);
    $available = (float) array_sum(array_column($b, 'available'));
    return [
        'available_ugx' => api_org_money_int($available), 'pending_ugx' => api_org_money_int(array_sum(array_column($b, 'pending'))), 'paid_out_ugx' => api_org_money_int(array_sum(array_column($b, 'paid_out'))),
        'reserve_ugx' => payout_reserve($orgId), 'withdrawable_ugx' => api_org_money_int(payout_withdrawable($orgId, $available)),
    ];
}

function api_org_money_payout_info(int $orgId): array
{
    $profile = payout_profile($orgId);
    $savedOk = in_array($profile['payout_provider'] ?? '', ['MTN_MOMO', 'AIRTEL_MONEY'], true) && payout_valid_phone((string) ($profile['payout_phone'] ?? ''));
    $open = db()->prepare("SELECT COUNT(*) FROM payouts WHERE organizer_id = ? AND status IN ('PENDING','APPROVED','PROCESSING')");
    $open->execute([$orgId]);
    return [
        'min_ugx' => PAYOUT_MIN_AMOUNT, 'reserve_release_days' => PAYOUT_RESERVE_RELEASE_DAYS, 'has_open' => (int) $open->fetchColumn() > 0, 'automatic' => function_exists('payout_auto_enabled') && payout_auto_enabled(),
        'saved' => $savedOk ? ['method' => (string) $profile['payout_provider'], 'phone' => (string) $profile['payout_phone']] : null, 'methods' => API_ORG_PAYOUT_METHODS, 'poll_seconds' => 3,
    ];
}

/** GET /organizer/payouts (payouts.view): balance, what can be withdrawn, the rules and the history. Settles any payout still processing first. */
function api_org_money_route_payouts(): array
{
    [, $ctx] = api_org_ctx('payouts.view');
    $orgId = (int) $ctx['organizer_id'];
    if (payouts_auto_ready()) {
        payout_poll_open($orgId, 5);
    }
    return [
        'balance' => api_org_money_balance($orgId), 'withdraw' => api_org_money_payout_info($orgId) + ['can' => organizer_can($ctx, 'payouts.request')],
        'items' => array_map('api_org_money_payout_item', array_slice(get_payouts_for_organizer($orgId), 0, 50)),
    ];
}

/** POST /organizer/payouts {amount, method MTN_MOMO|AIRTEL_MONEY|BANK, destination | to_saved: true} (payouts.request; Idempotency-Key required) */
function api_org_money_route_payout_request(): never
{
    [$user, $ctx] = api_org_ctx('payouts.request');
    $orgId = (int) $ctx['organizer_id'];
    $uid = (int) $user['id'];
    $key = api_org_idem_key();
    $b = api_v1_body();
    $amount = $b['amount'] ?? null;
    if (is_string($amount) && ctype_digit($amount)) {
        $amount = (int) $amount;
    }
    if (!is_int($amount)) {
        api_v1_error(422, 'INVALID_AMOUNT', 'Send amount as a whole number of shillings.');
    }
    $method = in_array($b['method'] ?? '', ['MTN_MOMO', 'AIRTEL_MONEY', 'BANK'], true) ? (string) $b['method'] : 'MTN_MOMO';
    $dest = trim((string) ($b['destination'] ?? ''));
    if (!empty($b['to_saved'])) {
        $sp = payout_profile($orgId);
        $method = (string) $sp['payout_provider'];
        $dest = (string) $sp['payout_phone'];
    }
    $n = api_v1_counter_hit('payout-request:' . $orgId, 3600);
    if ($n !== null && $n > 30) {
        api_v1_error(429, 'RATE_LIMITED', 'Please try again later.', ['Retry-After' => (string) api_v1_window_left(3600)]);
    }
    api_orders_idem_claim($uid, $key, hash('sha256', json_encode(['org-payout', $orgId, $amount, $method, $dest])));
    $done = false;
    register_shutdown_function(static function () use (&$done, $uid, $key) {
        if (!$done) {
            api_orders_idem_release($uid, $key);
        }
    });
    if (payouts_auto_ready()) {
        $r = payout_request($orgId, (float) $amount, $method, $dest, gift_disburse_fn());
        $err = $r['error'];
        $pid = $r['payout_id'];
        $state = $r['state'];
        $msg = $r['message'];
    } else {
        [$ok, $err] = request_withdrawal($orgId, (float) $amount, $method, $dest);
        $r = ['ok' => $ok];
        $pid = $ok ? (int) db()->query('SELECT MAX(id) FROM payouts WHERE organizer_id = ' . $orgId)->fetchColumn() : null;
        $state = 'queued';
        $msg = "Withdrawal requested. We'll process it shortly.";
    }
    if (!$r['ok']) {
        api_v1_error(422, 'PAYOUT_REFUSED', (string) $err);
    }
    $done = true;
    api_orders_idem_finish($uid, $key, null, 201, ['payout' => api_org_money_payout_by_id($orgId, (int) $pid), 'state' => (string) $state, 'message' => (string) $msg, 'balance' => api_org_money_balance($orgId)]);
}

/** GET /organizer/payouts/{id} (payouts.view): asks ioTec how it went (at most every 3 s) and settles it. */
function api_org_money_route_payout(array $p): array
{
    [, $ctx] = api_org_ctx('payouts.view');
    $orgId = (int) $ctx['organizer_id'];
    $id = (int) $p['id'];
    $item = api_org_money_payout_by_id($orgId, $id);
    if (!$item) {
        api_v1_error(404, 'PAYOUT_NOT_FOUND', 'Payout not found.');
    }
    if ($item['status'] === 'PROCESSING' && payouts_auto_ready()) {
        $n = api_v1_counter_hit('payout-poll:' . $id, 3);
        if ($n === null || $n <= 1) {
            payout_poll($id, function_exists('gift_disburse_status_fn') ? gift_disburse_status_fn() : null);
            $item = api_org_money_payout_by_id($orgId, $id);
        }
    }
    return ['payout' => $item, 'balance' => api_org_money_balance($orgId)];
}

function api_org_money_routes(): array
{
    return [
        ['GET', '/organizer/earnings', fn () => api_org_money_route_earnings()],
        ['GET', '/organizer/sales', fn () => api_org_money_route_sales()],
        ['GET', '/organizer/orders', fn () => api_org_money_route_orders()],
        ['GET', '/organizer/orders/{id}', fn ($p) => api_org_money_route_order($p)],
        ['POST', '/organizer/orders/{id}/refund', fn ($p) => api_org_money_route_refund_request($p)],
        ['GET', '/organizer/refunds', fn () => api_org_money_route_refunds()],
        ['GET', '/organizer/payouts', fn () => api_org_money_route_payouts()],
        ['POST', '/organizer/payouts', fn () => api_org_money_route_payout_request()],
        ['GET', '/organizer/payouts/{id}', fn ($p) => api_org_money_route_payout($p)],
    ];
}
