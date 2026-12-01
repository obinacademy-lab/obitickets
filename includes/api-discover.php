<?php
declare(strict_types=1);

/**
 * The app's Discover tab: events, search, categories, places, saved events (Phase D of the mobile roadmap, 12/01).
 * Routes are added to /api/v1 by api_discover_routes(). Anyone may browse; saving needs a sign-in.
 *
 * GET /events uses exactly the website's Browse search (browse_filters + browse_events in includes/discover.php), so the
 * app and obitickets.site/search.php always list the same events in the same order.
 * Only what the public event page shows is returned: never the online meeting link or its notes, and the number of
 * tickets left only when the organizer switched that on.
 */

const API_DISCOVER_MAX_RESULTS = 400;   // the furthest a Browse list pages (same scan as the website's place filter)

function api_disc_url(?string $path): ?string
{
    $path = (string) $path;
    if ($path === '') {
        return null;
    }
    return preg_match('#^https?://#i', $path) ? $path : rtrim(APP_URL, '/') . '/' . ltrim($path, '/');
}

function api_disc_money($v): ?int
{
    return $v === null || $v === '' ? null : (int) round((float) $v);
}

/** The short form of an event, for lists. */
function api_disc_card(array $e): array
{
    $mode = (string) ($e['attend_mode'] ?? 'IN_PERSON');
    $district = $e['_district'] ?? (function_exists('event_district') ? event_district($e) : null);
    $card = [
        'id' => (int) $e['id'],
        'slug' => (string) $e['slug'],
        'title' => (string) $e['title'],
        'category' => (string) $e['category'],
        'starts_at' => api_v1_time($e['starts_at'] ?? null),
        'ends_at' => api_v1_time($e['ends_at'] ?? null),
        'venue_name' => $mode === 'ONLINE' ? null : ($e['venue_name'] ?? null),
        'district' => $district,
        'attend_mode' => $mode,
        'image_url' => api_disc_url($e['banner_image'] ?? null),
        'emoji' => $e['banner_emoji'] ?? null,
        'price_from' => api_disc_money($e['min_price'] ?? null),
        'currency' => (string) ($e['min_price_currency'] ?? 'UGX') ?: 'UGX',
        'is_free' => isset($e['min_price']) && (int) ($e['paid_tier_count'] ?? 1) === 0,
        'web_url' => rtrim(APP_URL, '/') . '/event.php?slug=' . rawurlencode((string) $e['slug']),
    ];
    if (isset($e['_km'])) {
        $card['distance_km'] = (int) round((float) $e['_km']);
    }
    return $card;
}

// ---------------------------------------------------------------------------------------------------- GET /events

function api_disc_flag(string $k): bool
{
    $v = strtolower((string) ($_GET[$k] ?? ''));
    return in_array($v, ['1', 'true', 'yes', 'on'], true);
}

function api_disc_route_events(): array
{
    $s = static fn (string $k): string => is_string($_GET[$k] ?? null) ? trim($_GET[$k]) : '';
    $f = browse_filters($s('q'), $s('category'), api_disc_flag('free'), api_disc_flag('online'), $s('when'), $s('where'), $s('near'));
    $limit = api_v1_limit_param(20, 50);
    $filtersKey = substr(hash('sha256', (string) json_encode($f)), 0, 12);
    $pos = api_v1_cursor_param();
    if ($pos !== null && ($pos['f'] ?? '') !== $filtersKey) {
        api_v1_error(400, 'INVALID_CURSOR', 'The filters changed. Load the list again from the start.');
    }
    $offset = max(0, (int) ($pos['o'] ?? 0));
    $want = min(API_DISCOVER_MAX_RESULTS, $offset + $limit + 1);
    $all = $offset >= API_DISCOVER_MAX_RESULTS ? [] : browse_events($f, $want);
    $page = array_slice($all, $offset, $limit);
    $more = count($all) > $offset + $limit && $offset + $limit < API_DISCOVER_MAX_RESULTS;
    $list = api_v1_list(array_map('api_disc_card', $page), $more ? ['o' => $offset + $limit, 'f' => $filtersKey] : null);
    // the filters as the server understood them (unknown values dropped), so the app can show the right chips
    $list['filters'] = $f;
    return $list;
}

// ---------------------------------------------------------------------------------------------------- GET /events/{id}

function api_disc_load_event(string $by, $value): ?array
{
    $st = db()->prepare("
        SELECT e.*, u.name AS organizer_user_name, u.avatar_url AS organizer_avatar,
               op.org_name, op.slug AS organizer_slug, op.verified AS organizer_verified
        FROM events e
        JOIN users u ON u.id = e.organizer_id
        LEFT JOIN organizer_profiles op ON op.user_id = u.id
        WHERE e." . ($by === 'slug' ? 'slug' : 'id') . " = ? AND e.status = 'PUBLISHED'");
    $st->execute([$value]);
    return $st->fetch() ?: null;
}

/** The full public event page, as data. */
function api_disc_event_detail(array $e, ?array $viewer): array
{
    $eventId = (int) $e['id'];
    $tiers = get_ticket_types_for_event($eventId);
    $showLeft = event_shows_tickets_left($e);
    $min = null; $paid = 0;
    $tickets = [];
    foreach ($tiers as $t) {
        $left = max(0, (int) $t['quantity_total'] - (int) $t['quantity_sold']);
        $price = (int) round((float) $t['price']);
        $min = $min === null ? $price : min($min, $price);
        $paid += $price > 0 ? 1 : 0;
        $deal = tier_deal($t);
        $tickets[] = [
            'id' => (int) $t['id'],
            'name' => (string) $t['name'],
            'description' => ($t['description'] ?? '') !== '' ? (string) $t['description'] : null,
            'price' => $price,
            'currency' => (string) ($t['currency'] ?: 'UGX'),
            'sold_out' => $left === 0,
            'on_sale' => $left > 0 && empty($t['sales_paused']) && !event_has_ended($e),
            'tickets_left' => $showLeft ? $left : null,
            'max_per_person' => tier_person_limit($t),   // the website's rule: free tickets have a default limit
            'admits' => tier_admits($t),
            'deal' => $deal ? ['buy' => $deal[0], 'pay' => $deal[1]] : null,
        ];
    }
    $mode = (string) ($e['attend_mode'] ?? 'IN_PERSON');
    $media = array_map(static fn ($m) => ['type' => $m['media_type'] === 'VIDEO' ? 'video' : 'image', 'url' => api_disc_url($m['file_path'])], get_event_media($eventId));
    $followers = db()->prepare('SELECT COUNT(*) FROM event_follows WHERE event_id = ?');
    $followers->execute([$eventId]);

    $card = api_disc_card($e + ['min_price' => $min, 'paid_tier_count' => $paid, 'min_price_currency' => 'UGX']);
    return $card + [
        'description' => (string) ($e['description'] ?? ''),
        'venue_address' => $mode === 'ONLINE' ? null : ($e['venue_address'] ?? null),
        'online' => $mode === 'IN_PERSON' ? null : ['platform' => ($e['online_platform'] ?? '') !== '' ? $e['online_platform'] : null, 'note' => 'The link arrives with your ticket.'],
        'has_ended' => event_has_ended($e),
        'allows_transfers' => event_allows_transfers($e),
        'shows_tickets_left' => $showLeft,
        'tickets' => $tickets,
        'organizer' => [
            'id' => (int) $e['organizer_id'],
            'name' => (string) (($e['org_name'] ?? '') !== '' ? $e['org_name'] : $e['organizer_user_name']),
            'slug' => $e['organizer_slug'] ?? null,
            'verified' => !empty($e['organizer_verified']),
            'avatar_url' => api_disc_url($e['organizer_avatar'] ?? null),
        ],
        'media' => $media,
        'followers' => (int) $followers->fetchColumn(),
        'is_saved' => $viewer ? is_following_event($eventId, (int) $viewer['id']) : false,
    ];
}

function api_disc_route_event(string $by, $value): array
{
    $viewer = api_auth_optional_user();
    $e = api_disc_load_event($by, $value);
    if (!$e) {
        api_v1_error(404, 'EVENT_NOT_FOUND', 'This event is not available.');
    }
    if ($viewer) {
        event_view_record($e, $viewer, true);   // signed-in views count for the organizer's "Interested" list, like the website
    }
    return ['event' => api_disc_event_detail($e, $viewer)];
}

// ---------------------------------------------------------------------------------------------------- categories, places

function api_disc_route_categories(): array
{
    $counts = get_category_counts();
    $items = [];
    foreach (category_icon_map() as $name => $icon) {
        $items[] = ['name' => (string) $name, 'icon_key' => (string) $icon, 'upcoming_events' => (int) ($counts[$name] ?? 0)];
    }
    return api_v1_list($items, null);
}

function api_disc_route_places(): array
{
    $districts = [];
    foreach (uganda_districts() as $name => $info) {
        $districts[] = ['name' => (string) $name, 'region' => district_region((string) $name)];
    }
    usort($districts, static fn ($a, $b) => strcmp($a['name'], $b['name']));
    $when = [];
    foreach (SEARCH_WHEN as $k => $label) {
        $when[] = ['key' => $k, 'label' => $label];
    }
    return ['regions' => UG_REGIONS, 'districts' => $districts, 'when' => $when, 'near_km' => BROWSE_NEAR_KM];
}

/** GET /places/nearest?lat=&lng= : the district for "Near me". The position is used for this answer only, never stored. */
function api_disc_route_nearest(): array
{
    $lat = filter_var($_GET['lat'] ?? null, FILTER_VALIDATE_FLOAT);
    $lng = filter_var($_GET['lng'] ?? null, FILTER_VALIDATE_FLOAT);
    if ($lat === false || $lng === false || $lat === null || $lng === null || abs($lat) > 90 || abs($lng) > 180) {
        api_v1_error(422, 'INVALID_POSITION', 'Send lat and lng as numbers.');
    }
    $d = nearest_district((float) $lat, (float) $lng);
    return ['district' => $d, 'region' => $d !== null ? district_region($d) : null];
}

// ---------------------------------------------------------------------------------------------------- saved events

function api_disc_route_saved(): array
{
    $me = api_auth_require_user();
    $limit = api_v1_limit_param(20, 50);
    $offset = max(0, (int) (api_v1_cursor_param()['o'] ?? 0));
    // same list as the website's Saved page (public/saved.php): upcoming first, soonest first, then past ones
    $st = db()->prepare("
        SELECT " . event_select_sql() . ", e.venue_address" . (places_ready() ? ', e.district' : '') . "
        FROM event_follows f
        JOIN events e ON e.id = f.event_id
        WHERE f.user_id = ? AND e.status = 'PUBLISHED'
        ORDER BY (e.ends_at < NOW()) ASC, e.starts_at ASC, e.id ASC
        LIMIT " . ($limit + 1) . ' OFFSET ' . $offset);
    $st->execute([(int) $me['user']['id']]);
    $rows = $st->fetchAll();
    $more = count($rows) > $limit;
    return api_v1_list(array_map(static fn ($e) => api_disc_card($e) + ['has_ended' => event_has_ended($e)], array_slice($rows, 0, $limit)), $more ? ['o' => $offset + $limit] : null);
}

function api_disc_route_save(array $p, bool $save): array
{
    $me = api_auth_require_user();
    $r = set_event_follow((int) $p['id'], (int) $me['user']['id'], $save);
    if (!$r['ok']) {
        api_v1_error(404, 'EVENT_NOT_FOUND', 'This event is not available.');
    }
    return ['saved' => $r['following'], 'followers' => $r['followers']];
}

/** @return list<array{0:string,1:string,2:callable}> */
function api_discover_routes(): array
{
    return [
        ['GET', '/events', fn () => api_disc_route_events()],
        ['GET', '/events/{id}', fn ($p) => api_disc_route_event('id', (int) $p['id'])],
        ['GET', '/events/by-slug/{slug}', fn ($p) => api_disc_route_event('slug', $p['slug'])],
        ['GET', '/categories', fn () => api_disc_route_categories()],
        ['GET', '/places', fn () => api_disc_route_places()],
        ['GET', '/places/nearest', fn () => api_disc_route_nearest()],
        ['GET', '/me/saved', fn () => api_disc_route_saved()],
        ['PUT', '/events/{id}/save', fn ($p) => api_disc_route_save($p, true)],
        ['DELETE', '/events/{id}/save', fn ($p) => api_disc_route_save($p, false)],
    ];
}
