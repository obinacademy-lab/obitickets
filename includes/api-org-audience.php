<?php
declare(strict_types=1);

/**
 * The organizer's audience, in the app (Phase H5a of the mobile roadmap, 12/02): Attendees (list, search, filters, CSV), Interested (people who looked at
 * an event and never bought, with an email or a WhatsApp message to each) and Analytics. Routes are added to /api/v1 by api_org_audience_routes().
 *
 * It is the website's own pages as data (public/org-attendees.php, org-interested.php, org-analytics.php) and uses their functions, so their rules are
 * the same: get_attendees_for_organizer, audience_events / audience_list / audience_handle (the cooldown, the per-person and per-day limits, the message
 * rules and the log all live there), get_organizer_sales_summary and friends. Permissions are the pages': attendees.view, audience.use, analytics.view.
 *
 * Differences from the website, on purpose: the Interested list sends the app a person's name and what can be done (can_email, can_whatsapp, when it
 * may be done again), never their raw email address or phone number; and every message send is counted per organizer per hour on top of the daily limit.
 */

const API_OAU_PAGE = 30;
const API_OAU_SENDS_PER_HOUR = 120;

// ---------------------------------------------------------------------------------------------------- attendees

/** One attendee row as the app gets it. @param array<int,array<string,string>> $answers buyer answers by order id */
function api_oau_attendee_item(array $a, ?array $joinedByUser, array $answers): array
{
    $joined = $joinedByUser === null ? null : (int) ($joinedByUser[(int) $a['attendee_user_id']] ?? 0);
    return [
        'ticket_id' => (int) $a['id'],
        'ticket_code' => (string) $a['ticket_code'],
        'status' => (string) $a['status'],
        'checked_in_at' => api_v1_time($a['checked_in_at'] ?? null),
        'name' => (string) $a['attendee_name'],
        'email' => (string) $a['attendee_email'],
        'phone' => $a['attendee_phone'] !== null && $a['attendee_phone'] !== '' ? (string) $a['attendee_phone'] : null,
        'event' => ['id' => (int) $a['event_id'], 'title' => (string) $a['event_title']],
        'tier' => (string) $a['tier_name'],
        'order_id' => (int) $a['order_id'],
        'payment_status' => (string) $a['payment_status'],
        'purchased_at' => api_v1_time($a['purchased_at'] ?? null),
        'joined_online' => $joined,
        'answers' => (object) ($answers[(int) $a['order_id']] ?? []),
    ];
}

/** For an online event, who pressed Join and how often (by user id); null when the event is not online. Cached per event. */
function api_oau_joiners(int $eventId): ?array
{
    static $cache = [];
    if (!events_online_ready()) {
        return null;
    }
    if (!array_key_exists($eventId, $cache)) {
        $ev = get_event_by_id($eventId);
        $cache[$eventId] = ($ev && event_is_online($ev)) ? get_online_joiners($eventId) : null;
    }
    return $cache[$eventId];
}

/** @return array{status:string, q:string, event_id:int} the filters from the query string, checked */
function api_oau_attendee_filters(int $organizerId): array
{
    $status = strtoupper(trim((string) ($_GET['status'] ?? '')));
    if ($status !== '' && !in_array($status, ['VALID', 'USED', 'CANCELLED'], true)) {
        api_v1_error(422, 'INVALID_REQUEST', 'status must be VALID, USED or CANCELLED.');
    }
    $eventId = (int) ($_GET['event_id'] ?? 0);
    if ($eventId > 0) {
        $e = get_event_by_id($eventId);
        if (!$e || (int) $e['organizer_id'] !== $organizerId) {
            api_v1_error(404, 'EVENT_NOT_FOUND', 'This event does not exist, or is not yours.');
        }
    }
    return ['status' => $status, 'q' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100), 'event_id' => $eventId];
}

/** GET /organizer/attendees (attendees.view) ?status=VALID|USED|CANCELLED ?q= ?event_id= ?cursor ?limit */
function api_oau_route_attendees(): array
{
    [, $ctx] = api_org_ctx('attendees.view');
    $org = (int) $ctx['organizer_id'];
    $filters = api_oau_attendee_filters($org);
    $per = api_v1_limit_param(API_OAU_PAGE, 50);
    $page = max(1, (int) (api_v1_cursor_param()['p'] ?? 1));
    $total = count_attendees_for_organizer($org, $filters);
    $rows = get_attendees_for_organizer($org, $filters, $per, ($page - 1) * $per);
    $answers = $rows ? answers_for_orders(array_column($rows, 'order_id')) : [];
    $items = array_map(static fn (array $a): array => api_oau_attendee_item($a, api_oau_joiners((int) $a['event_id']), $answers), $rows);
    $c = get_organizer_attendee_counts($org);
    return api_v1_list($items, $page * $per < $total ? ['p' => $page + 1] : null)
        + ['total' => $total, 'counts' => ['all' => array_sum($c), 'valid' => $c['VALID'], 'used' => $c['USED'], 'cancelled' => $c['CANCELLED']]];
}

/** GET /organizer/attendees/export (attendees.view): the website's CSV (same columns, one more per buyer question), ?status ?q ?event_id. */
function api_oau_route_attendees_export(): never
{
    [, $ctx] = api_org_ctx('attendees.view');
    $org = (int) $ctx['organizer_id'];
    $filters = api_oau_attendee_filters($org);
    if (($hits = api_v1_counter_hit('oau-csv:' . $org, 3600)) !== null && $hits > 10) {
        api_v1_error(429, 'RATE_LIMITED', 'You can export 10 times an hour. Please try again later.', ['Retry-After' => (string) api_v1_window_left(3600)]);
    }
    $rows = get_attendees_for_organizer($org, $filters, 10000, 0);
    $answers = answers_for_orders(array_column($rows, 'order_id'));
    $labels = [];
    foreach ($answers as $byLabel) {
        foreach (array_keys($byLabel) as $l) {
            $labels[$l] = true;
        }
    }
    $labels = array_keys($labels);
    api_v1_log(200);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="attendees.csv"');
    header('X-Request-Id: ' . api_v1_request_id());
    $safe = static fn ($v): string => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v;   // a cell that starts with = + - @ would be run as a formula by Excel
    $out = fopen('php://output', 'w');
    fputcsv($out, array_merge(['Name', 'Email', 'Phone', 'Event', 'Tier', 'Ticket code', 'Order #', 'Payment status', 'Check-in status', 'Purchased at', 'Joined online'], $labels));
    foreach ($rows as $r) {
        $j = api_oau_joiners((int) $r['event_id']);
        $ans = $answers[(int) $r['order_id']] ?? [];
        fputcsv($out, array_merge([$safe($r['attendee_name']), $r['attendee_email'], $r['attendee_phone'], $safe($r['event_title']), $safe($r['tier_name']), $r['ticket_code'], $r['order_id'], $r['payment_status'], $r['status'], $r['purchased_at'],
            $j === null ? '' : (int) ($j[(int) $r['attendee_user_id']] ?? 0)], array_map(static fn ($l) => $safe($ans[$l] ?? ''), $labels)));
    }
    fclose($out);
    exit;
}

// ---------------------------------------------------------------------------------------------------- interested

function api_oau_audience_ready(): void
{
    if (!audience_ready()) {
        api_v1_error(503, 'NOT_AVAILABLE_YET', 'This is not switched on yet.');
    }
}

function api_oau_limits(): array
{
    return ['max_message' => AUDIENCE_MAX_MESSAGE, 'cooldown_hours' => AUDIENCE_COOLDOWN_HOURS, 'max_per_channel' => AUDIENCE_MAX_PER_CHANNEL, 'organizer_per_day' => AUDIENCE_ORGANIZER_PER_DAY];
}

/** The organizer's event that is open for marketing, or a 404. */
function api_oau_event(int $eventId, int $organizerId): array
{
    foreach (audience_events($organizerId) as $e) {
        if ((int) $e['id'] === $eventId) {
            return $e;
        }
    }
    api_v1_error(404, 'EVENT_NOT_FOUND', 'This event is not open for marketing: it is not yours, not published, or already over.');
}

function api_oau_event_card(array $e): array
{
    return ['id' => (int) $e['id'], 'title' => (string) $e['title'], 'starts_at' => api_v1_time($e['starts_at']), 'never_bought' => (int) $e['never_bought'], 'viewed_known' => (int) $e['viewed_known'],
        'bought' => (int) $e['bought'], 'anonymous' => (int) $e['anonymous']];
}

/** When this channel may be used again for this person (an ISO time), or null when it may be now. */
function api_oau_again_at(?string $lastAt): ?string
{
    $t = $lastAt ? strtotime($lastAt) + AUDIENCE_COOLDOWN_HOURS * 3600 : 0;
    return $t > time() ? date(DATE_ATOM, $t) : null;
}

/** GET /organizer/interested (audience.use): the events open for marketing, with how many viewers never bought. */
function api_oau_route_interested(): array
{
    [, $ctx] = api_org_ctx('audience.use');
    api_oau_audience_ready();
    $events = audience_events((int) $ctx['organizer_id']);
    return ['items' => array_map('api_oau_event_card', $events), 'limits' => api_oau_limits()];
}

/** GET /organizer/interested/{event} (audience.use) ?cursor ?limit: who looked and never bought, most promising first. */
function api_oau_route_interested_event(array $p): array
{
    [, $ctx] = api_org_ctx('audience.use');
    api_oau_audience_ready();
    $org = (int) $ctx['organizer_id'];
    $eventId = (int) $p['event'];
    $e = api_oau_event($eventId, $org);
    $per = api_v1_limit_param(API_OAU_PAGE, 50);
    $page = max(1, (int) (api_v1_cursor_param()['p'] ?? 1));
    $total = (int) $e['never_bought'];
    $people = audience_list($eventId, $per, ($page - 1) * $per);
    $items = array_map(static fn (array $r): array => [
        'user_id' => (int) $r['user_id'], 'name' => trim((string) $r['name']), 'view_count' => (int) $r['view_count'],
        'first_viewed_at' => api_v1_time($r['first_viewed_at']), 'last_viewed_at' => api_v1_time($r['last_viewed_at']), 'tried_to_pay' => (int) $r['tried_to_pay'] > 0,
        'email' => ['can' => (bool) $r['can_email'], 'last_at' => api_v1_time($r['emailed_at']), 'again_at' => api_oau_again_at($r['emailed_at'])],
        'whatsapp' => ['can' => $r['whatsapp'] !== null, 'last_at' => api_v1_time($r['whatsapped_at']), 'again_at' => api_oau_again_at($r['whatsapped_at'])],
    ], $people);
    $orgEvent = audience_event($eventId, $org);
    $sender = followup_sender((int) $ctx['actor_id'], $ctx['is_owner'] ? 'ORGANIZER' : 'TEAM');
    return api_v1_list($items, $page * $per < $total ? ['p' => $page + 1] : null)
        + ['event' => api_oau_event_card($e), 'total' => $total, 'default_message' => $orgEvent ? audience_default_message($orgEvent, $sender) : '', 'limits' => api_oau_limits()];
}

/** POST /organizer/interested/{event}/people/{user}/{email|whatsapp} (audience.use) {message}: one message to one person. */
function api_oau_route_interested_send(array $p): array
{
    [, $ctx] = api_org_ctx('audience.use');
    api_oau_audience_ready();
    $org = (int) $ctx['organizer_id'];
    $action = (string) $p['channel'];
    api_oau_event((int) $p['event'], $org);
    if (($hits = api_v1_counter_hit('oau-send:' . $org, 3600)) !== null && $hits > API_OAU_SENDS_PER_HOUR) {
        api_v1_error(429, 'RATE_LIMITED', 'That is a lot of messages in an hour. Please slow down.', ['Retry-After' => (string) api_v1_window_left(3600)]);
    }
    $message = (string) (api_v1_body()['message'] ?? '');
    $r = audience_handle((int) $p['event'], (int) $p['user'], $ctx, $action, $message);
    if (!$r['ok']) {
        api_v1_error(422, 'OUTREACH_REFUSED', (string) $r['error']);
    }
    return $action === 'whatsapp' ? ['ok' => true, 'whatsapp_url' => (string) $r['redirect']] : ['ok' => true, 'message' => (string) ($r['flash'] ?? 'Email sent.')];
}

// ---------------------------------------------------------------------------------------------------- analytics

/** GET /organizer/analytics (analytics.view): the Analytics page as data. */
function api_oau_route_analytics(): array
{
    [, $ctx] = api_org_ctx('analytics.view');
    $org = (int) $ctx['organizer_id'];
    $sales = get_organizer_sales_summary($org, 30);
    $cust = get_organizer_customer_stats($org, 30);
    $c = get_organizer_attendee_counts($org);
    $pool = array_sum($c) - $c['CANCELLED'];
    $events = array_map(static function (array $e): array {
        $pool = (int) $e['attendance_pool'];
        $orders = (int) $e['total_orders'];
        return ['id' => (int) $e['id'], 'title' => (string) $e['title'], 'status' => (string) $e['status'], 'starts_at' => api_v1_time($e['starts_at']),
            'tickets_sold' => (int) $e['tickets_sold'], 'capacity' => (int) $e['capacity'], 'revenue_ugx' => api_org_money_int($e['revenue']),
            'attendance_pct' => $pool > 0 ? (int) round((int) $e['checked_in'] / $pool * 100) : null, 'refund_rate_pct' => $orders > 0 ? (int) round((int) $e['refunded_orders'] / $orders * 100) : 0];
    }, get_organizer_event_performance($org));
    return [
        'last_30_days' => ['revenue_ugx' => api_org_money_int($sales['gross']), 'tickets_sold' => (int) $sales['tickets_sold']],
        'attendance' => ['tickets' => $pool, 'checked_in' => (int) $c['USED'], 'not_checked_in' => (int) $c['VALID'], 'rate_pct' => $pool > 0 ? (int) round($c['USED'] / $pool * 100) : 0],
        'customers' => ['total' => (int) $cust['total_customers'], 'new_30_days' => (int) $cust['new_customers'], 'returning' => (int) $cust['returning_customers'], 'average_spend_ugx' => api_org_money_int($cust['average_spend'])],
        'events' => $events,
    ];
}

// ---------------------------------------------------------------------------------------------------- routes

/** @return list<array{0:string,1:string,2:callable}> */
function api_org_audience_routes(): array
{
    return [
        ['GET', '/organizer/attendees', fn () => api_oau_route_attendees()],
        ['GET', '/organizer/attendees/export', fn () => api_oau_route_attendees_export()],
        ['GET', '/organizer/interested', fn () => api_oau_route_interested()],
        ['GET', '/organizer/interested/{event}', fn ($p) => api_oau_route_interested_event($p)],
        ['POST', '/organizer/interested/{event}/people/{user}/email', fn ($p) => api_oau_route_interested_send($p + ['channel' => 'email'])],
        ['POST', '/organizer/interested/{event}/people/{user}/whatsapp', fn ($p) => api_oau_route_interested_send($p + ['channel' => 'whatsapp'])],
        ['GET', '/organizer/analytics', fn () => api_oau_route_analytics()],
    ];
}
