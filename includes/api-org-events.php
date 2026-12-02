<?php
declare(strict_types=1);

/**
 * Events and ticket types for organizers, in the app (Phase H4 of the mobile roadmap, 12/02): the list, the event form (create and edit with its ticket
 * types, buyer questions, banner and gallery), publishing, cancelling, deleting, duplicating, and the ticket-type overview with pause/resume.
 * Routes are added to /api/v1 by api_org_events_routes().
 *
 * It is the website's own form (public/event-create.php, event-edit.php, my-events.php, org-tickets.php) as data: the JSON is turned into the same
 * rows the form posts and checked by the same functions (parse_tier_submission, validate_tiers, parse_online_fields, validate_online_fields,
 * parse_question_submission), then saved with create_event / update_event / replace_ticket_types / save_event_questions. Permissions are the pages':
 * events.view, events.manage, tickets.view, tickets.manage. Money is whole UGX.
 *
 * Differences from the website form, on purpose: an edit only changes what is sent (the rest stays), a tier's quantity can never be set below what is
 * already sold, a ticket type from another event is refused, and an event under admin review (PENDING_REVIEW, SUSPENDED, REJECTED) keeps that state
 * when it is edited (the website form would turn it back into DRAFT or PUBLISHED).
 */

const API_OEV_PAGE = 20;

function api_oev_bool($v, bool $default): bool
{
    if ($v === null) {
        return $default;
    }
    return is_bool($v) ? $v : in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
}

/** The organizer's own event, or a 404. @return array{0:array,1:array,2:array} [user, ctx, event] */
function api_oev_event(int $eventId, string $permission): array
{
    [$user, $ctx] = api_org_ctx($permission);
    $event = $eventId > 0 ? get_event_by_id($eventId) : null;
    if (!$event || (int) $event['organizer_id'] !== (int) $ctx['organizer_id']) {
        api_v1_error(404, 'EVENT_NOT_FOUND', 'This event does not exist, or is not yours.');
    }
    return [$user, $ctx, $event];
}

/** An ISO time or "2026-12-19 19:00" typed on the phone -> the server's MySQL time (Kampala), or null. */
function api_oev_time($v): ?string
{
    if (!is_string($v) || trim($v) === '') {
        return null;
    }
    try {
        $d = new DateTimeImmutable(trim($v));
    } catch (Throwable $e) {
        return null;
    }
    return $d->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
}

// ---------------------------------------------------------------------------------------------------- shapes

function api_oev_tier_payload(array $t): array
{
    $total = (int) $t['quantity_total'];
    $sold = (int) $t['quantity_sold'];
    return [
        'id' => (int) $t['id'], 'name' => (string) $t['name'], 'description' => (string) ($t['description'] ?? ''), 'price_ugx' => api_org_money_int($t['price']), 'currency' => (string) $t['currency'],
        'quantity_total' => $total, 'quantity_sold' => $sold, 'remaining' => max(0, $total - $sold), 'max_per_person' => isset($t['max_per_person']) && $t['max_per_person'] !== null ? (int) $t['max_per_person'] : null,
        'admits' => (int) ($t['admits'] ?? 1), 'deal_buy' => isset($t['deal_buy']) && $t['deal_buy'] !== null ? (int) $t['deal_buy'] : null, 'deal_pay' => isset($t['deal_pay']) && $t['deal_pay'] !== null ? (int) $t['deal_pay'] : null,
        'sales_paused' => !empty($t['sales_paused']),
    ];
}

function api_oev_row(array $e, array $totals = []): array
{
    $ended = strtotime((string) $e['ends_at']) < time();
    return [
        'id' => (int) $e['id'], 'title' => (string) $e['title'], 'slug' => (string) $e['slug'], 'status' => (string) $e['status'], 'category' => (string) $e['category'], 'emoji' => (string) ($e['banner_emoji'] ?? ''),
        'image_url' => api_disc_url((string) ($e['banner_image'] ?? '')), 'venue' => (string) ($e['venue_name'] ?? ''), 'district' => (string) (event_district($e) ?? ''), 'attend_mode' => event_attend_mode($e),
        'starts_at' => api_v1_time((string) $e['starts_at']), 'ends_at' => api_v1_time((string) $e['ends_at']), 'ended' => $ended, 'live' => $e['status'] === 'PUBLISHED' && !$ended,
        'tickets_sold' => (int) ($e['tickets_sold'] ?? 0), 'tickets_total' => (int) ($totals[(int) $e['id']] ?? 0), 'revenue_ugx' => api_org_money_int($e['gross_revenue'] ?? 0),
        'share_url' => rtrim(APP_URL, '/') . '/event.php?slug=' . rawurlencode((string) $e['slug']),
    ];
}

function api_oev_question_payload(array $q): array
{
    return ['id' => (int) $q['id'], 'label' => (string) $q['label'], 'kind' => (string) $q['kind'], 'choices' => $q['choices'], 'required' => !empty($q['required'])];
}

/** The whole event as the form shows it. */
function api_oev_payload(int $eventId): array
{
    $e = get_event_by_id($eventId);
    $tiers = get_ticket_types_for_event($eventId);
    $sold = array_sum(array_map(static fn (array $t): int => (int) $t['quantity_sold'], $tiers));
    $rev = db()->prepare("SELECT COALESCE(SUM(subtotal_amount), 0) FROM orders WHERE event_id = ? AND status = 'PAID'");
    $rev->execute([$eventId]);
    $own = in_array($e['status'], ['DRAFT', 'PUBLISHED', 'CANCELLED'], true);
    return [
        'id' => (int) $e['id'], 'title' => (string) $e['title'], 'slug' => (string) $e['slug'], 'status' => (string) $e['status'], 'category' => (string) $e['category'], 'description' => (string) ($e['description'] ?? ''),
        'venue_name' => (string) $e['venue_name'], 'venue_address' => (string) ($e['venue_address'] ?? ''), 'district' => (string) (event_district($e) ?? ''), 'emoji' => (string) $e['banner_emoji'],
        'image_url' => api_disc_url((string) ($e['banner_image'] ?? '')), 'starts_at' => api_v1_time((string) $e['starts_at']), 'ends_at' => api_v1_time((string) $e['ends_at']),
        'attend_mode' => event_attend_mode($e), 'online_platform' => (string) ($e['online_platform'] ?? ''), 'online_url' => (string) ($e['online_url'] ?? ''), 'online_notes' => (string) ($e['online_notes'] ?? ''),
        'show_tickets_left' => event_shows_tickets_left($e), 'allow_transfers' => event_allows_transfers($e),
        'referral' => !empty($e['referral_friends']) ? ['friends' => (int) $e['referral_friends'], 'reward_ugx' => api_org_money_int($e['referral_reward'] ?? 0)] : null,
        'tiers' => array_map('api_oev_tier_payload', $tiers), 'questions' => array_map('api_oev_question_payload', event_questions($eventId)),
        'media' => array_map(static fn (array $m): array => ['id' => (int) $m['id'], 'type' => (string) $m['media_type'], 'url' => api_disc_url((string) $m['file_path'])], get_event_media($eventId)),
        'stats' => ['tickets_sold' => $sold, 'tickets_total' => array_sum(array_map(static fn (array $t): int => (int) $t['quantity_total'], $tiers)), 'gross_ugx' => api_org_money_int($rev->fetchColumn())],
        'can' => ['edit' => true, 'publish' => $own && $e['status'] !== 'PUBLISHED', 'unpublish' => $e['status'] === 'PUBLISHED', 'cancel' => $e['status'] === 'PUBLISHED', 'delete' => $e['status'] === 'DRAFT' && $sold === 0],
        'under_review' => !$own, 'share_url' => rtrim(APP_URL, '/') . '/event.php?slug=' . rawurlencode((string) $e['slug']),
    ];
}

// ---------------------------------------------------------------------------------------------------- list and options

/** GET /organizer/events?when=live|past&status=DRAFT|PUBLISHED|CANCELLED|...&q=&cursor=&limit= (events.view) */
function api_oev_route_list(): array
{
    [, $ctx] = api_org_ctx('events.view');
    $all = get_events_for_organizer((int) $ctx['organizer_id']);
    $counts = ['all' => count($all), 'live' => 0, 'past' => 0, 'draft' => 0, 'cancelled' => 0, 'review' => 0];
    foreach ($all as $e) {
        $ended = strtotime((string) $e['ends_at']) < time();
        if ($e['status'] === 'PUBLISHED') { $counts[$ended ? 'past' : 'live']++; }
        elseif ($e['status'] === 'DRAFT') { $counts['draft']++; }
        elseif ($e['status'] === 'CANCELLED') { $counts['cancelled']++; }
        else { $counts['review']++; }
    }
    $when = in_array($_GET['when'] ?? '', ['live', 'past'], true) ? (string) $_GET['when'] : '';
    $status = strtoupper((string) ($_GET['status'] ?? ''));
    $q = trim((string) ($_GET['q'] ?? ''));
    $rows = array_values(array_filter($all, static function (array $e) use ($when, $status, $q): bool {
        if ($when !== '' && ($e['status'] !== 'PUBLISHED' || ($when === 'live') === (strtotime((string) $e['ends_at']) < time()))) { return false; }
        if ($status !== '' && $e['status'] !== $status) { return false; }
        return $q === '' || stripos((string) $e['title'], $q) !== false;
    }));
    $per = api_v1_limit_param(API_OEV_PAGE, 50);
    $pos = api_v1_cursor_param();
    $page = max(1, (int) ($pos['p'] ?? 1));
    $total = count($rows);
    $slice = array_slice($rows, ($page - 1) * $per, $per);
    $totals = [];
    if ($slice) {
        $ids = implode(',', array_map(static fn (array $e): int => (int) $e['id'], $slice));
        foreach (db()->query("SELECT event_id, SUM(quantity_total) n FROM ticket_types WHERE event_id IN ($ids) GROUP BY event_id")->fetchAll() as $r) { $totals[(int) $r['event_id']] = (int) $r['n']; }
    }
    return api_v1_list(array_map(static fn (array $e): array => api_oev_row($e, $totals), $slice), $page * $per < $total ? ['p' => $page + 1] : null) + ['total' => $total, 'counts' => $counts];
}

/** GET /organizer/event-options (events.view): what the event form offers. */
function api_oev_route_options(): array
{
    api_org_ctx('events.view');
    return [
        'categories' => EVENT_CATEGORIES, 'emojis' => EVENT_EMOJIS, 'currencies' => TICKET_CURRENCIES, 'districts' => array_keys(uganda_districts()),
        'attend_modes' => array_map(static fn (string $k, string $v): array => ['key' => $k, 'label' => $v], array_keys(ATTEND_MODES), ATTEND_MODES), 'online_platforms' => ONLINE_PLATFORMS,
        'limits' => ['questions' => QUESTIONS_MAX, 'free_limit_default' => FREE_TICKET_DEFAULT_LIMIT, 'per_person_max' => FREE_TICKET_MAX_LIMIT, 'people_per_ticket_max' => 50, 'referral_friends_max' => 50,
            'banner_bytes' => BANNER_MAX_BYTES, 'gallery_images' => EVENT_MEDIA_MAX_IMAGES, 'gallery_videos' => EVENT_MEDIA_MAX_VIDEOS, 'gallery_image_bytes' => EVENT_MEDIA_MAX_IMAGE_BYTES, 'gallery_video_bytes' => EVENT_MEDIA_MAX_VIDEO_BYTES],
    ];
}

/** GET /organizer/events/{id} (events.view) */
function api_oev_route_event(array $p): array
{
    [, , $event] = api_oev_event((int) $p['id'], 'events.view');
    return ['event' => api_oev_payload((int) $event['id'])];
}

// ---------------------------------------------------------------------------------------------------- the form: create and edit

/**
 * The website form's checks, on JSON. Only what is sent changes when $existing is given.
 * @return array{0:array,1:?array,2:?array,3:list<string>} [event fields, valid tiers (null = leave as they are), question rows (null = leave), errors]
 */
function api_oev_prepare(array $b, ?array $existing): array
{
    $errors = [];
    $has = static fn (string $k): bool => array_key_exists($k, $b);
    $cur = $existing ?? [];
    $str = static fn (string $k, string $fallback = ''): string => $has($k) ? trim((string) $b[$k]) : $fallback;
    $f = [
        'title' => $str('title', (string) ($cur['title'] ?? '')), 'description' => $str('description', (string) ($cur['description'] ?? '')),
        'venue_name' => $str('venue_name', (string) ($cur['venue_name'] ?? '')), 'venue_address' => $str('venue_address', (string) ($cur['venue_address'] ?? '')),
        'category' => (string) ($cur['category'] ?? EVENT_CATEGORIES[0]), 'banner_emoji' => (string) ($cur['banner_emoji'] ?? EVENT_EMOJIS[0]), 'banner_image' => $cur['banner_image'] ?? null,
        'starts_at' => $cur['starts_at'] ?? '', 'ends_at' => $cur['ends_at'] ?? '', 'status' => (string) ($cur['status'] ?? 'DRAFT'),
    ];
    if ($has('category')) {
        if (!in_array($b['category'], EVENT_CATEGORIES, true)) { $errors[] = 'Choose one of the categories: ' . implode(', ', EVENT_CATEGORIES) . '.'; } else { $f['category'] = (string) $b['category']; }
    }
    if ($has('emoji')) {
        if (!in_array($b['emoji'], EVENT_EMOJIS, true)) { $errors[] = 'Choose one of the event emojis.'; } else { $f['banner_emoji'] = (string) $b['emoji']; }
    }
    foreach (['starts_at', 'ends_at'] as $k) {
        if ($has($k)) {
            $t = api_oev_time($b[$k]);
            if ($t === null) { $errors[] = 'Please set a valid ' . ($k === 'starts_at' ? 'start' : 'end') . ' date and time.'; } else { $f[$k] = $t; }
        }
    }
    if ($has('status')) {
        $want = (string) $b['status'];
        if (!in_array($want, ['DRAFT', 'PUBLISHED'], true)) { $errors[] = 'status must be DRAFT or PUBLISHED (use the status route to cancel).'; }
        elseif (in_array($f['status'], ['DRAFT', 'PUBLISHED', 'CANCELLED'], true)) { $f['status'] = $want; }   // an event under admin review keeps its state
    }
    if ($f['title'] === '') { $errors[] = 'Please give your event a title.'; }
    // where it happens: the website's own online-event rules
    $online = parse_online_fields([
        'attend_mode' => $has('attend_mode') ? $b['attend_mode'] : ($cur['attend_mode'] ?? 'IN_PERSON'), 'online_platform' => $has('online_platform') ? $b['online_platform'] : ($cur['online_platform'] ?? ''),
        'online_url' => $has('online_url') ? $b['online_url'] : ($cur['online_url'] ?? ''), 'online_notes' => $has('online_notes') ? $b['online_notes'] : ($cur['online_notes'] ?? ''),
    ]);
    if ($has('attend_mode') && !isset(ATTEND_MODES[(string) $b['attend_mode']])) { $errors[] = 'attend_mode must be IN_PERSON, ONLINE or HYBRID.'; }
    $f = array_merge($f, $online);
    if (!events_online_ready()) { $f['attend_mode'] = 'IN_PERSON'; }
    if ($f['attend_mode'] !== 'ONLINE' && $f['venue_name'] === '') { $errors[] = 'Please add a venue name.'; }
    $errors = array_merge($errors, validate_online_fields($f));
    if ($f['starts_at'] === '' || $f['ends_at'] === '') { $errors[] = 'Please set a start and end date/time.'; }
    elseif (strtotime((string) $f['ends_at']) < strtotime((string) $f['starts_at'])) { $errors[] = 'The end date must be after the start date.'; }
    // the settings
    $f['show_tickets_left'] = api_oev_bool($b['show_tickets_left'] ?? null, $existing ? event_shows_tickets_left($existing) : false);
    $f['allow_transfers'] = api_oev_bool($b['allow_transfers'] ?? null, $existing ? event_allows_transfers($existing) : true);
    if ($has('referral')) {
        $r = $b['referral'];
        $f['referral_friends'] = is_array($r) ? max(1, min(50, (int) ($r['friends'] ?? 0))) : null;
        $f['referral_reward'] = is_array($r) ? max(0.0, (float) ($r['reward_ugx'] ?? 0)) : null;
    } else {
        $f['referral_friends'] = $cur['referral_friends'] ?? null;
        $f['referral_reward'] = $cur['referral_reward'] ?? null;
    }
    if ($has('district')) {
        $d = (string) $b['district'];
        if ($d !== '' && !is_uganda_district($d)) { $errors[] = 'That district is not in the list (see /organizer/event-options).'; $d = ''; }
        $f['district'] = $d;
    } else {
        $f['district'] = $existing ? (string) ($cur['district'] ?? '') : '';
    }
    // ticket types: the same rows the form posts, the same validation
    $validTiers = null;
    if ($has('tiers')) {
        if (!is_array($b['tiers'])) { $errors[] = 'tiers must be a list.'; }
        else {
            $post = ['tier_name' => [], 'tier_description' => [], 'tier_price' => [], 'tier_currency' => [], 'tier_quantity' => [], 'tier_limit' => [], 'tier_admits' => [], 'tier_deal_buy' => [], 'tier_deal_pay' => [], 'tier_id' => []];
            foreach (array_values($b['tiers']) as $t) {
                $t = is_array($t) ? $t : [];
                $post['tier_name'][] = $t['name'] ?? ''; $post['tier_description'][] = $t['description'] ?? ''; $post['tier_price'][] = isset($t['price_ugx']) ? (string) $t['price_ugx'] : '0';
                $post['tier_currency'][] = $t['currency'] ?? 'UGX'; $post['tier_quantity'][] = isset($t['quantity_total']) ? (string) $t['quantity_total'] : '0'; $post['tier_limit'][] = isset($t['max_per_person']) ? (string) $t['max_per_person'] : '';
                $post['tier_admits'][] = isset($t['admits']) ? (string) $t['admits'] : '1'; $post['tier_deal_buy'][] = isset($t['deal_buy']) ? (string) $t['deal_buy'] : ''; $post['tier_deal_pay'][] = isset($t['deal_pay']) ? (string) $t['deal_pay'] : '';
                $post['tier_id'][] = isset($t['id']) ? (string) $t['id'] : '';
            }
            [$validTiers, $tierErrors] = validate_tiers(parse_tier_submission($post));
            $errors = array_merge($errors, $tierErrors);
            // never lower a quantity below what is sold; never touch another event's ticket type
            $mine = $existing ? array_column(get_ticket_types_for_event((int) $existing['id']), null, 'id') : [];
            foreach ($validTiers as $vt) {
                if (!empty($vt['id'])) {
                    if (!isset($mine[$vt['id']])) { $errors[] = 'Ticket type ' . $vt['id'] . ' is not part of this event.'; }
                    elseif ((int) $vt['quantity_total'] < (int) $mine[$vt['id']]['quantity_sold']) { $errors[] = 'Ticket "' . $vt['name'] . '": the quantity cannot be lower than the ' . (int) $mine[$vt['id']]['quantity_sold'] . ' already sold.'; }
                }
            }
        }
    } elseif (!$existing) {
        $errors[] = 'Add at least one ticket type with a name, price and quantity.';
    }
    // buyer questions
    $qRows = null;
    if ($has('questions')) {
        if (!is_array($b['questions'])) { $errors[] = 'questions must be a list.'; }
        else {
            $post = ['q_label' => [], 'q_kind' => [], 'q_options' => [], 'q_id' => [], 'q_required' => []];
            foreach (array_values($b['questions']) as $q) {
                $q = is_array($q) ? $q : [];
                $post['q_label'][] = $q['label'] ?? ''; $post['q_kind'][] = $q['kind'] ?? 'TEXT'; $post['q_id'][] = isset($q['id']) ? (string) $q['id'] : '';
                $post['q_options'][] = is_array($q['choices'] ?? null) ? implode(',', $q['choices']) : (string) ($q['choices'] ?? ''); $post['q_required'][] = api_oev_bool($q['required'] ?? null, false) ? '1' : '0';
            }
            [$qRows, $qErrors] = parse_question_submission($post);
            $errors = array_merge($errors, $qErrors);
        }
    }
    return [$f, $validTiers, $qRows, $errors];
}

/** The settings the form saves after the event row itself. */
function api_oev_save_settings(int $eventId, array $f): void
{
    set_event_show_tickets_left($eventId, (bool) $f['show_tickets_left']);
    set_event_allow_transfers($eventId, (bool) $f['allow_transfers']);
    set_event_referrals($eventId, $f['referral_friends'], $f['referral_reward'] !== null && $f['referral_reward'] > 0 ? (float) $f['referral_reward'] : null);
    set_event_district($eventId, ($f['attend_mode'] ?? '') === 'ONLINE' ? null : ($f['district'] !== '' ? $f['district'] : detect_district((string) $f['venue_address'], (string) $f['venue_name'])));
}

/** POST /organizer/events (events.manage; Idempotency-Key required): a new event with its ticket types (and questions). Banner and gallery are added afterwards. */
function api_oev_route_create(): never
{
    [$user, $ctx] = api_org_ctx('events.manage');
    $orgId = (int) $ctx['organizer_id'];
    $uid = (int) $user['id'];
    $key = api_org_idem_key();
    $b = api_v1_body();
    $n = api_v1_counter_hit('event-create:' . $orgId, 3600);
    if ($n !== null && $n > 30) {
        api_v1_error(429, 'RATE_LIMITED', 'Please try again later.', ['Retry-After' => (string) api_v1_window_left(3600)]);
    }
    api_orders_idem_claim($uid, $key, hash('sha256', json_encode(['event-create', $orgId, $b])));
    $done = false;
    register_shutdown_function(static function () use (&$done, $uid, $key) {
        if (!$done) {
            api_orders_idem_release($uid, $key);
        }
    });
    [$f, $tiers, $qRows, $errors] = api_oev_prepare($b, null);
    if ($errors) {
        api_v1_error(422, 'EVENT_REFUSED', implode(' ', array_unique($errors)));
    }
    $eventId = create_event($orgId, $f, $tiers);
    api_oev_save_settings($eventId, $f);
    if ($qRows !== null) {
        save_event_questions($eventId, $qRows);
    }
    log_organizer_action($orgId, $uid, 'event.create', 'event', $eventId, ['title' => $f['title']]);
    $done = true;
    api_orders_idem_finish($uid, $key, null, 201, ['event' => api_oev_payload($eventId)]);
}

/** PUT /organizer/events/{id} (events.manage): changes what is sent; ticket types are replaced only when "tiers" is sent (a tier with sales is never deleted). */
function api_oev_route_update(array $p): array
{
    [$user, $ctx, $existing] = api_oev_event((int) $p['id'], 'events.manage');
    $orgId = (int) $ctx['organizer_id'];
    $id = (int) $existing['id'];
    $b = api_v1_body();
    [$f, $tiers, $qRows, $errors] = api_oev_prepare($b, $existing);
    if ($errors) {
        api_v1_error(422, 'EVENT_REFUSED', implode(' ', array_unique($errors)));
    }
    $before = array_column(get_ticket_types_for_event($id), null, 'id');
    update_event($id, $f);
    api_oev_save_settings($id, $f);
    if ($qRows !== null) {
        save_event_questions($id, $qRows);
    }
    $kept = [];
    if ($tiers !== null) {
        replace_ticket_types($id, $tiers);
        $sentIds = array_filter(array_column($tiers, 'id'));
        foreach ($before as $tid => $t) {
            if (!in_array($tid, $sentIds, true) && (int) $t['quantity_sold'] > 0) { $kept[] = (string) $t['name']; }
        }
    }
    log_organizer_action($orgId, (int) $user['id'], 'event.update', 'event', $id);
    return ['event' => api_oev_payload($id)] + ($kept ? ['warnings' => ['These ticket types have sales, so they were kept: ' . implode(', ', $kept) . '.']] : []);
}

// ---------------------------------------------------------------------------------------------------- picture, gallery, status

/** POST /organizer/events/{id}/banner (multipart: banner_image) (events.manage): replaces the banner. DELETE removes it. */
function api_oev_route_banner(array $p): array
{
    [$user, $ctx, $e] = api_oev_event((int) $p['id'], 'events.manage');
    [$ok, $path, $err] = handle_event_banner_upload($_FILES['banner_image'] ?? ['error' => UPLOAD_ERR_NO_FILE]);
    if (!$ok) {
        api_v1_error(422, 'IMAGE_REFUSED', (string) $err);
    }
    if ($path === null) {
        api_v1_error(422, 'IMAGE_REQUIRED', 'Send the picture as banner_image.');
    }
    delete_event_banner($e['banner_image'] ?? null);
    db()->prepare('UPDATE events SET banner_image = ? WHERE id = ?')->execute([$path, (int) $e['id']]);
    log_organizer_action((int) $ctx['organizer_id'], (int) $user['id'], 'event.update', 'event', (int) $e['id'], ['banner' => true]);
    return ['event' => api_oev_payload((int) $e['id'])];
}

function api_oev_route_banner_delete(array $p): array
{
    [$user, $ctx, $e] = api_oev_event((int) $p['id'], 'events.manage');
    delete_event_banner($e['banner_image'] ?? null);
    db()->prepare('UPDATE events SET banner_image = NULL WHERE id = ?')->execute([(int) $e['id']]);
    log_organizer_action((int) $ctx['organizer_id'], (int) $user['id'], 'event.update', 'event', (int) $e['id'], ['banner' => false]);
    return ['event' => api_oev_payload((int) $e['id'])];
}

/** POST /organizer/events/{id}/media (multipart: gallery[]) (events.manage): adds photos and videos within the website's limits. */
function api_oev_route_media_add(array $p): array
{
    [, , $e] = api_oev_event((int) $p['id'], 'events.manage');
    $files = $_FILES['gallery'] ?? null;
    if (!$files || !is_array($files['name'] ?? null)) {
        api_v1_error(422, 'FILE_REQUIRED', 'Send the files as gallery[].');
    }
    [$items, $warnings] = handle_event_media_uploads($files, count_event_media_by_type((int) $e['id']));
    if (!$items) {
        api_v1_error(422, 'MEDIA_REFUSED', implode(' ', array_unique($warnings)) ?: 'No file was added.');
    }
    add_event_media((int) $e['id'], $items);
    return ['event' => api_oev_payload((int) $e['id'])] + ($warnings ? ['warnings' => array_values(array_unique($warnings))] : []);
}

function api_oev_route_media_delete(array $p): array
{
    [, , $e] = api_oev_event((int) $p['id'], 'events.manage');
    $path = delete_event_media((int) $p['mid'], (int) $e['id']);
    if ($path === null) {
        api_v1_error(404, 'MEDIA_NOT_FOUND', 'That file is not in this event\'s gallery.');
    }
    delete_event_media_file($path);
    return ['event' => api_oev_payload((int) $e['id'])];
}

/** POST /organizer/events/{id}/status {status: DRAFT|PUBLISHED|CANCELLED} (events.manage). Admin-review states can only be changed by an admin. */
function api_oev_route_status(array $p): array
{
    [$user, $ctx, $e] = api_oev_event((int) $p['id'], 'events.manage');
    $b = api_v1_body();
    [$ok, $err] = set_event_status_by_organizer((int) $ctx['organizer_id'], (int) $user['id'], (int) $e['id'], strtoupper((string) ($b['status'] ?? '')));
    if (!$ok) {
        api_v1_error(422, 'STATUS_REFUSED', (string) $err);
    }
    return ['event' => api_oev_payload((int) $e['id'])];
}

/** DELETE /organizer/events/{id} (events.manage): drafts without sales only. */
function api_oev_route_delete(array $p): array
{
    [$user, $ctx, $e] = api_oev_event((int) $p['id'], 'events.manage');
    [$ok, $err] = delete_event_for_organizer((int) $ctx['organizer_id'], (int) $user['id'], (int) $e['id']);
    if (!$ok) {
        api_v1_error(422, 'DELETE_REFUSED', (string) $err);
    }
    return ['ok' => true];
}

/** POST /organizer/events/{id}/duplicate (events.manage): a draft copy with the same ticket types. */
function api_oev_route_duplicate(array $p): never
{
    [$user, $ctx, $e] = api_oev_event((int) $p['id'], 'events.manage');
    [$ok, $res] = duplicate_event_for_organizer((int) $ctx['organizer_id'], (int) $user['id'], (int) $e['id']);
    if (!$ok) {
        api_v1_error(422, 'DUPLICATE_REFUSED', (string) $res);
    }
    api_v1_send(201, ['event' => api_oev_payload((int) $res)]);
}

// ---------------------------------------------------------------------------------------------------- ticket types across events

/** GET /organizer/ticket-types (tickets.view): every ticket type of every event, with sales and revenue. */
function api_oev_route_ticket_types(): array
{
    [, $ctx] = api_org_ctx('tickets.view');
    $rows = get_ticket_types_for_organizer((int) $ctx['organizer_id']);
    return ['items' => array_map(static fn (array $t): array => api_oev_tier_payload($t) + [
        'event' => ['id' => (int) $t['event_id'], 'title' => (string) $t['event_title'], 'status' => (string) $t['event_status']], 'revenue_ugx' => api_org_money_int($t['revenue']),
    ], $rows)];
}

/** POST /organizer/ticket-types/{id}/pause {paused: bool} (tickets.manage): stops or resumes sales of one ticket type. */
function api_oev_route_pause(array $p): array
{
    [$user, $ctx] = api_org_ctx('tickets.manage');
    $b = api_v1_body();
    if (!array_key_exists('paused', $b)) {
        api_v1_error(422, 'INVALID_REQUEST', 'Send {"paused": true} or {"paused": false}.');
    }
    [$ok, $err] = set_ticket_type_paused((int) $ctx['organizer_id'], (int) $user['id'], (int) $p['id'], api_oev_bool($b['paused'], false));
    if (!$ok) {
        api_v1_error(404, 'TICKET_TYPE_NOT_FOUND', (string) $err);
    }
    foreach (get_ticket_types_for_organizer((int) $ctx['organizer_id']) as $t) {
        if ((int) $t['id'] === (int) $p['id']) {
            return ['ticket_type' => api_oev_tier_payload($t)];
        }
    }
    return ['ok' => true];
}

function api_org_events_routes(): array
{
    return [
        ['GET', '/organizer/events', fn () => api_oev_route_list()],
        ['POST', '/organizer/events', fn () => api_oev_route_create()],
        ['GET', '/organizer/event-options', fn () => api_oev_route_options()],
        ['GET', '/organizer/events/{id}', fn ($p) => api_oev_route_event($p)],
        ['PUT', '/organizer/events/{id}', fn ($p) => api_oev_route_update($p)],
        ['DELETE', '/organizer/events/{id}', fn ($p) => api_oev_route_delete($p)],
        ['POST', '/organizer/events/{id}/banner', fn ($p) => api_oev_route_banner($p)],
        ['DELETE', '/organizer/events/{id}/banner', fn ($p) => api_oev_route_banner_delete($p)],
        ['POST', '/organizer/events/{id}/media', fn ($p) => api_oev_route_media_add($p)],
        ['DELETE', '/organizer/events/{id}/media/{mid}', fn ($p) => api_oev_route_media_delete($p)],
        ['POST', '/organizer/events/{id}/status', fn ($p) => api_oev_route_status($p)],
        ['POST', '/organizer/events/{id}/duplicate', fn ($p) => api_oev_route_duplicate($p)],
        ['GET', '/organizer/ticket-types', fn () => api_oev_route_ticket_types()],
        ['POST', '/organizer/ticket-types/{id}/pause', fn ($p) => api_oev_route_pause($p)],
    ];
}
