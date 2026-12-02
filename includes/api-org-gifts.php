<?php
declare(strict_types=1);

/**
 * Gifts and support for organizers, in the app (Phase H3a of the mobile roadmap, 12/02): what was earned from OBI GIFTS, who sent
 * what, thank-yous, automatic thank-yous, gift emails, top fans and withdrawing gift money. Routes are added to /api/v1 by
 * api_org_gifts_routes(). Every rule is the website's own: the numbers come from includes/gifts-organizer.php, thank-yous from
 * includes/gift-thanks.php and withdrawals from includes/gift-payouts.php (one withdrawal at a time, checked under a lock, real
 * sending refused on a development computer). The permissions are the ones org-gifts.php checks: gifts.view, gifts.thank, gifts.withdraw.
 */

const API_ORG_GIFTS_PAGE = 25;

/**
 * The organizer account this person acts for, or an error. Owners may do everything; a team member needs the permission.
 * @return array{0:array,1:array} [user, organizer context]
 */
function api_org_ctx(string $permission): array
{
    $me = api_auth_require_user();
    $ctx = resolve_organizer_context($me['user']);
    if (!$ctx) {
        api_v1_error(403, 'NOT_AN_ORGANIZER', 'This is for organizer accounts. Become an organizer on the website first.');
    }
    if (!organizer_can($ctx, $permission)) {
        api_v1_error(403, 'FORBIDDEN', 'Your team role cannot do this.');
    }
    return [$me['user'], $ctx];
}

function api_org_gifts_ready(): void
{
    if (!function_exists('gifts_ready') || !gifts_ready()) {
        api_v1_error(503, 'NOT_AVAILABLE_YET', 'Gifts are not switched on yet.');
    }
}

/** The Idempotency-Key header, or a 422. */
function api_org_idem_key(): string
{
    $key = (string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $key)) {
        api_v1_error(422, 'IDEMPOTENCY_KEY_REQUIRED', 'The app must send an Idempotency-Key header (8-64 letters, digits, - or _) when it moves money.');
    }
    return $key;
}

function api_org_display_name(int $organizerId): string
{
    $st = db()->prepare("SELECT COALESCE(NULLIF(op.org_name, ''), u.name) FROM users u LEFT JOIN organizer_profiles op ON op.user_id = u.id WHERE u.id = ?");
    $st->execute([$organizerId]);
    return (string) $st->fetchColumn();
}

// ---------------------------------------------------------------------------------------------------- shapes

const API_ORG_PAY_METHODS = [['key' => 'MTN_MOMO', 'label' => 'MTN Mobile Money'], ['key' => 'AIRTEL_MONEY', 'label' => 'Airtel Money']];

/** What the withdraw screen needs: the switches, the limit, what can be taken out now and the saved number. */
function api_org_gifts_withdraw_info(int $orgId): array
{
    $profile = payout_profile($orgId);
    $savedOk = in_array($profile['payout_provider'] ?? '', ['MTN_MOMO', 'AIRTEL_MONEY'], true) && payout_valid_phone((string) ($profile['payout_phone'] ?? ''));
    $held = function_exists('gift_recipient_status') && gift_recipient_status($orgId) === 'SUSPENDED';
    return [
        'enabled' => gift_withdraw_enabled(), 'on_hold' => $held, 'min_ugx' => GIFT_WITHDRAW_MIN_UGX, 'withdrawable_ugx' => gift_withdrawable($orgId),
        'has_open' => gift_withdraw_has_open($orgId), 'approval_required' => gift_withdraw_approval_required(),
        'saved' => $savedOk ? ['method' => (string) $profile['payout_provider'], 'phone' => (string) $profile['payout_phone']] : null,
        'methods' => API_ORG_PAY_METHODS, 'poll_seconds' => 3,
    ];
}

function api_org_gifts_balance(int $orgId): array
{
    $b = gift_balance($orgId);
    return ['waiting_ugx' => $b['pending'], 'available_ugx' => $b['available'], 'reserved_ugx' => $b['reserved'], 'total_earned_ugx' => $b['total_earned'], 'total_withdrawn_ugx' => $b['total_withdrawn'], 'withdrawable_ugx' => max(0, $b['available'])];
}

function api_org_gifts_withdrawal_item(array $w): array
{
    return [
        'id' => (int) $w['id'], 'reference' => (string) $w['reference'], 'amount_ugx' => (int) $w['amount'], 'method' => (string) $w['method'], 'destination' => (string) $w['destination'],
        'status' => (string) $w['status'], 'label' => (string) $w['label'], 'tone' => (string) $w['tone'], 'requested_at' => api_v1_time((string) $w['when']),
        'done_at' => api_v1_time($w['done']), 'note' => $w['note'],
    ];
}

function api_org_gifts_withdrawal_by_id(int $orgId, int $id): ?array
{
    foreach (gift_withdraw_history($orgId, 50) as $w) {
        if ((int) $w['id'] === $id) {
            return api_org_gifts_withdrawal_item($w);
        }
    }
    return null;
}

function api_org_gifts_history_item(array $r, string $orgName): array
{
    $thanked = $r['thanked'] ?? null;
    return [
        'id' => (int) $r['id'], 'reference' => (string) $r['reference'], 'paid_at' => api_v1_time((string) $r['paid_at']), 'supporter' => (string) $r['supporter'],
        'anonymous' => !empty($r['is_anonymous']), 'gift' => ['name' => (string) $r['gift_name'], 'emoji' => (string) $r['emoji']], 'quantity' => (int) $r['quantity'],
        'coins' => $r['coins'] !== null ? (int) $r['coins'] : null, 'gross_ugx' => (int) $r['gross_ugx'], 'your_share_ugx' => (int) $r['organizer_ugx'], 'where' => (string) $r['where'],
        'post_id' => $r['post_id'] !== null ? (int) $r['post_id'] : null, 'status' => $r['reversed'] ? 'reversed' : 'received',
        'thanked' => $thanked ? ['message' => (string) $thanked['message'], 'at' => api_v1_time((string) $thanked['at']), 'channel' => (string) $thanked['channel']] : null,
        'can_thank' => (bool) $r['can_thank'], 'suggested_thanks' => $r['can_thank'] ? gift_thanks_default_message((string) $r['gift_name'], $orgName) : null,
    ];
}

function api_org_gifts_auto_thanks(int $orgId): array
{
    return gift_auto_thanks_get($orgId) + ['max_chars' => GIFT_AUTO_THANKS_MAX_CHARS, 'placeholders' => ['{name}', '{gift}', '{org}']];
}

// ---------------------------------------------------------------------------------------------------- overview and lists

/** GET /organizer/gifts */
function api_org_gifts_route_overview(): array
{
    [, $ctx] = api_org_ctx('gifts.view');
    api_org_gifts_ready();
    $orgId = (int) $ctx['organizer_id'];
    $orgName = api_org_display_name($orgId);
    $recent = array_map(static fn (array $r): array => api_org_gifts_history_item($r, $orgName), gift_org_history($orgId, [], 5)['rows']);
    return [
        'gifts' => [
            'enabled' => gifts_enabled(), 'visible' => gift_org_menu_visible($orgId), 'organizer' => ['id' => $orgId, 'name' => $orgName, 'is_owner' => (bool) $ctx['is_owner']],
            'can' => ['thank' => organizer_can($ctx, 'gifts.thank'), 'withdraw' => organizer_can($ctx, 'gifts.withdraw')], 'share_percent' => gift_org_share_percent(),
            'summary' => gift_org_summary($orgId), 'balance' => api_org_gifts_balance($orgId), 'withdraw' => api_org_gifts_withdraw_info($orgId),
            'auto_thanks' => api_org_gifts_auto_thanks($orgId), 'emails' => ['on' => gift_emails_enabled_for($orgId)],
            'top_fans' => ['month' => gift_top_fans_org($orgId, 'month', 3), 'all' => gift_top_fans_org($orgId, 'all', 3)], 'recent' => $recent,
        ],
    ];
}

/** GET /organizer/gifts/history?gift=&days=7|30|90|365&status=all|received|reversed&cursor=&limit= */
function api_org_gifts_route_history(): array
{
    [, $ctx] = api_org_ctx('gifts.view');
    api_org_gifts_ready();
    $orgId = (int) $ctx['organizer_id'];
    $pos = api_v1_cursor_param();
    $days = (int) ($_GET['days'] ?? 0);
    $status = (string) ($_GET['status'] ?? 'all');
    $filters = [
        'gift' => max(0, (int) ($_GET['gift'] ?? 0)), 'days' => in_array($days, [7, 30, 90, 365], true) ? $days : 0, 'status' => in_array($status, ['received', 'reversed'], true) ? $status : 'all',
        'before' => max(0, (int) ($pos['b'] ?? 0)),
    ];
    $page = gift_org_history($orgId, $filters, api_v1_limit_param(API_ORG_GIFTS_PAGE, 50));
    $orgName = api_org_display_name($orgId);
    return api_v1_list(array_map(static fn (array $r): array => api_org_gifts_history_item($r, $orgName), $page['rows']), $page['next'] !== null ? ['b' => $page['next']] : null);
}

/** GET /organizer/gifts/analytics?days=7|30|90 */
function api_org_gifts_route_analytics(): array
{
    [, $ctx] = api_org_ctx('gifts.view');
    api_org_gifts_ready();
    return ['analytics' => gift_org_analytics((int) $ctx['organizer_id'], (int) ($_GET['days'] ?? 30))];
}

/** GET /organizer/gifts/fans?window=all|month */
function api_org_gifts_route_fans(): array
{
    [, $ctx] = api_org_ctx('gifts.view');
    api_org_gifts_ready();
    $window = ($_GET['window'] ?? 'all') === 'month' ? 'month' : 'all';
    return ['window' => $window, 'items' => gift_top_fans_org((int) $ctx['organizer_id'], $window, api_v1_limit_param(10, 50))];
}

// ---------------------------------------------------------------------------------------------------- thank-yous

/** POST /organizer/gifts/{id}/thank {message}: a private thank-you to the supporter (the website's own rules and limits). */
function api_org_gifts_route_thank(array $p): array
{
    [, $ctx] = api_org_ctx('gifts.thank');
    api_org_gifts_ready();
    $b = api_v1_body();
    $r = gift_thank((int) $ctx['organizer_id'], (int) $p['id'], (string) ($b['message'] ?? ''));
    if (!$r['ok']) {
        api_v1_error(422, 'THANK_REFUSED', (string) $r['error']);
    }
    return ['ok' => true, 'channel' => (string) $r['channel'], 'chat_id' => isset($r['chat_id']) ? (int) $r['chat_id'] : null];
}

/** GET /organizer/gifts/auto-thanks */
function api_org_gifts_route_auto_get(): array
{
    [, $ctx] = api_org_ctx('gifts.view');
    api_org_gifts_ready();
    return ['auto_thanks' => api_org_gifts_auto_thanks((int) $ctx['organizer_id'])];
}

/** PUT /organizer/gifts/auto-thanks {on, mode first|every, message} */
function api_org_gifts_route_auto_set(): array
{
    [, $ctx] = api_org_ctx('gifts.thank');
    api_org_gifts_ready();
    $orgId = (int) $ctx['organizer_id'];
    $b = api_v1_body();
    $cur = gift_auto_thanks_get($orgId);
    $r = gift_auto_thanks_set($orgId, array_key_exists('on', $b) ? !empty($b['on']) : $cur['on'], (string) ($b['mode'] ?? $cur['mode']), array_key_exists('message', $b) ? (string) $b['message'] : $cur['message']);
    if (!$r['ok']) {
        api_v1_error(422, 'AUTO_THANKS_REFUSED', (string) $r['error']);
    }
    return ['auto_thanks' => api_org_gifts_auto_thanks($orgId)];
}

/** GET /organizer/gifts/emails */
function api_org_gifts_route_emails_get(): array
{
    [, $ctx] = api_org_ctx('gifts.view');
    api_org_gifts_ready();
    return ['emails' => ['on' => gift_emails_enabled_for((int) $ctx['organizer_id'])]];
}

/** PUT /organizer/gifts/emails {on}: an email to the owner for every gift (the website lets only people who may thank change this). */
function api_org_gifts_route_emails_set(): array
{
    [, $ctx] = api_org_ctx('gifts.thank');
    api_org_gifts_ready();
    $b = api_v1_body();
    if (!array_key_exists('on', $b)) {
        api_v1_error(422, 'INVALID_REQUEST', 'Send {"on": true} or {"on": false}.');
    }
    gift_emails_set((int) $ctx['organizer_id'], !empty($b['on']));
    return ['emails' => ['on' => gift_emails_enabled_for((int) $ctx['organizer_id'])]];
}

/** POST /organizer/gifts/emails/test: sends the owner a sample gift email (3 an hour). */
function api_org_gifts_route_emails_test(): array
{
    [$user, $ctx] = api_org_ctx('gifts.thank');
    api_org_gifts_ready();
    $n = api_v1_counter_hit('gift-email-test:' . (int) $user['id'], 3600);
    if ($n !== null && $n > 3) {
        api_v1_error(429, 'RATE_LIMITED', 'Please try again later.', ['Retry-After' => (string) api_v1_window_left(3600)]);
    }
    $t = gift_email_send_test((int) $ctx['organizer_id']);
    if (!$t['ok']) {
        api_v1_error(422, 'EMAIL_NOT_SENT', (string) $t['error']);
    }
    return ['ok' => true, 'to' => (string) $t['to']];
}

// ---------------------------------------------------------------------------------------------------- withdrawals

/** GET /organizer/gifts/withdrawals: the balance, what the form needs and the history. Settles any withdrawal still processing first. */
function api_org_gifts_route_withdrawals(): array
{
    [, $ctx] = api_org_ctx('gifts.view');
    api_org_gifts_ready();
    $orgId = (int) $ctx['organizer_id'];
    gift_withdraw_poll_open($orgId, 5, gift_disburse_status_fn());
    return [
        'balance' => api_org_gifts_balance($orgId), 'withdraw' => api_org_gifts_withdraw_info($orgId) + ['can' => organizer_can($ctx, 'gifts.withdraw')],
        'items' => array_map('api_org_gifts_withdrawal_item', gift_withdraw_history($orgId, 25)),
    ];
}

/** POST /organizer/gifts/withdrawals {amount, method MTN_MOMO|AIRTEL_MONEY, destination} (Idempotency-Key required) */
function api_org_gifts_route_withdraw(): never
{
    [$user, $ctx] = api_org_ctx('gifts.withdraw');
    api_org_gifts_ready();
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
    $n = api_v1_counter_hit('gift-withdraw:' . $orgId, 3600);
    if ($n !== null && $n > 10) {
        api_v1_error(429, 'RATE_LIMITED', 'Please try again later.', ['Retry-After' => (string) api_v1_window_left(3600)]);
    }
    $hash = hash('sha256', json_encode(['gift-withdraw', $orgId, $amount, (string) ($b['method'] ?? ''), trim((string) ($b['destination'] ?? ''))]));
    api_orders_idem_claim($uid, $key, $hash);
    $done = false;
    register_shutdown_function(static function () use (&$done, $uid, $key) {
        if (!$done) {
            api_orders_idem_release($uid, $key);
        }
    });
    $r = gift_withdraw_request($orgId, $uid, $amount, (string) ($b['method'] ?? ''), (string) ($b['destination'] ?? ''), gift_disburse_fn());
    if (!$r['ok']) {
        api_v1_error(422, 'WITHDRAW_REFUSED', (string) $r['error']);
    }
    $done = true;
    $body = [
        'withdrawal' => api_org_gifts_withdrawal_by_id($orgId, (int) $r['withdrawal_id']), 'state' => (string) $r['state'], 'message' => (string) $r['message'],
        'balance' => api_org_gifts_balance($orgId),
    ];
    api_orders_idem_finish($uid, $key, null, 201, $body);
}

/** GET /organizer/gifts/withdrawals/{id}: asks ioTec how it went (at most every 3 s) and settles it. */
function api_org_gifts_route_withdrawal(array $p): array
{
    [, $ctx] = api_org_ctx('gifts.view');
    api_org_gifts_ready();
    $orgId = (int) $ctx['organizer_id'];
    $id = (int) $p['id'];
    $w = gift_wd_find($id);
    if (!$w || (int) $w['organizer_id'] !== $orgId) {
        api_v1_error(404, 'WITHDRAWAL_NOT_FOUND', 'Withdrawal not found.');
    }
    if ($w['status'] === 'PROCESSING') {
        $n = api_v1_counter_hit('gift-wd-poll:' . $id, 3);
        if ($n === null || $n <= 1) {
            gift_withdraw_poll($id, gift_disburse_status_fn());
        }
    }
    return ['withdrawal' => api_org_gifts_withdrawal_by_id($orgId, $id), 'balance' => api_org_gifts_balance($orgId)];
}

function api_org_gifts_routes(): array
{
    return [
        ['GET', '/organizer/gifts', fn () => api_org_gifts_route_overview()],
        ['GET', '/organizer/gifts/history', fn () => api_org_gifts_route_history()],
        ['GET', '/organizer/gifts/analytics', fn () => api_org_gifts_route_analytics()],
        ['GET', '/organizer/gifts/fans', fn () => api_org_gifts_route_fans()],
        ['POST', '/organizer/gifts/{id}/thank', fn ($p) => api_org_gifts_route_thank($p)],
        ['GET', '/organizer/gifts/auto-thanks', fn () => api_org_gifts_route_auto_get()],
        ['PUT', '/organizer/gifts/auto-thanks', fn () => api_org_gifts_route_auto_set()],
        ['GET', '/organizer/gifts/emails', fn () => api_org_gifts_route_emails_get()],
        ['PUT', '/organizer/gifts/emails', fn () => api_org_gifts_route_emails_set()],
        ['POST', '/organizer/gifts/emails/test', fn () => api_org_gifts_route_emails_test()],
        ['GET', '/organizer/gifts/withdrawals', fn () => api_org_gifts_route_withdrawals()],
        ['POST', '/organizer/gifts/withdrawals', fn () => api_org_gifts_route_withdraw()],
        ['GET', '/organizer/gifts/withdrawals/{id}', fn ($p) => api_org_gifts_route_withdrawal($p)],
    ];
}
