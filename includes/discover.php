<?php
declare(strict_types=1);

/**
 * Discover (the app's second tab), built to the owner's dark app mockup (11/18, Phase 2): search, category circles,
 * quick picks, Trending events, Trending videos, Popular organizers and Events around you. Everything is real data;
 * a section with nothing to show is left out.
 */

/** How many times each event's page was opened (event_views), for the eye count on trending cards. @param int[] $ids */
function dsc_view_counts(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) {
        return [];
    }
    try {
        $in = implode(',', $ids);
        $rows = db()->query("SELECT event_id, SUM(view_count) AS n FROM event_views WHERE event_id IN ($in) GROUP BY event_id")->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($rows as $r) {
        $out[(int) $r['event_id']] = (int) $r['n'];
    }
    return $out;
}

/** Upcoming events, most popular first (tickets sold, likes, soonest), with their page views. */
function dsc_trending_events(int $limit = 10): array
{
    $events = array_slice(st_feed_events(40), 0, $limit);
    $views = dsc_view_counts(array_column($events, 'id'));
    foreach ($events as &$e) {
        $e['views'] = $views[(int) $e['id']] ?? 0;
    }
    unset($e);
    return $events;
}

/** The most engaging videos (Trending, or For You when nothing is trending yet), as tiles. */
function dsc_trending_videos(int $limit = 10): array
{
    if (!(function_exists('socials_ready') && moments_ready())) {
        return [];
    }
    $rows = socials_feed(null, 'trending', 0, $limit);
    if (count($rows) < 3) {
        $rows = socials_feed(null, 'foryou', 0, $limit);
    }
    return array_map('socials_item_public', $rows);
}

/** Organizers with something on sale, most followed first. */
function dsc_organizers(int $limit = 10): array
{
    try {
        $stmt = db()->prepare("
            SELECT op.user_id, op.org_name, op.slug, (op.verification_status = 'VERIFIED') AS verified,
                   (SELECT COUNT(*) FROM organizer_follows f WHERE f.organizer_user_id = op.user_id) AS followers,
                   (SELECT COUNT(*) FROM events e WHERE e.organizer_id = op.user_id AND e.status = 'PUBLISHED' AND e.ends_at >= NOW()) AS upcoming
            FROM organizer_profiles op
            WHERE op.slug IS NOT NULL AND op.slug <> '' AND op.org_name <> ''
            HAVING upcoming > 0
            ORDER BY followers DESC, upcoming DESC, op.org_name ASC
            LIMIT " . (int) $limit);
        $stmt->execute();
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Events around the buyer: in the place they last picked (cookie ot_place: a district or a region) when it has events,
 * otherwise everything coming up, soonest first. @return array{0:array,1:string} [events, label]
 */
function dsc_around(string $place, int $limit = 8): array
{
    $events = st_feed_events(60);
    usort($events, static fn ($a, $b) => strcmp((string) $a['starts_at'], (string) $b['starts_at']));
    if ($place !== '') {
        $isRegion = in_array($place, UG_REGIONS, true);
        $here = array_values(array_filter($events, static function ($e) use ($place, $isRegion) {
            $d = event_district($e);
            return $d !== null && ($isRegion ? district_region($d) === $place : $d === $place);
        }));
        if ($here) {
            return [array_slice($here, 0, $limit), $isRegion ? 'Events in the ' . $place . ' region' : 'Events in ' . $place];
        }
    }
    return [array_slice($events, 0, $limit), 'Events coming up'];
}

/** "4 – 5 Dec 2026" or "Sat, 13 Dec 2026". */
function dsc_when(array $e): string
{
    $s = strtotime((string) $e['starts_at']);
    $t = strtotime((string) ($e['ends_at'] ?? $e['starts_at']));
    if (date('Y-m-d', $s) !== date('Y-m-d', $t) && $t - $s > 6 * 3600) {
        return date('M Y', $s) === date('M Y', $t) ? date('j', $s) . ' – ' . date('j M Y', $t) : date('j M', $s) . ' – ' . date('j M Y', $t);
    }
    return date('D, j M Y', $s);
}

// ---------------------------------------------------------------------------------------------------- Browse (shared)
// The search/Browse page (public/search.php) and the mobile app (GET /api/v1/events) both call these two functions,
// so the same filters always give the same events in the same order (Phase D of the mobile roadmap, 12/01).

const BROWSE_NEAR_KM = 100;        // "Near me": events within this many km of the buyer's district
const BROWSE_PLACE_SCAN = 400;     // with a place filter, this many upcoming events are checked for their district

/**
 * Cleans the Browse filters. Anything unknown becomes "not set". "near" wins over "where".
 * @return array{q:string, category:string, free:bool, online:bool, when:string, where:string, near:string}
 */
function browse_filters(string $q, string $category, bool $free, bool $online, string $when, string $where, string $near): array
{
    $q = mb_substr(trim($q), 0, 100);
    $category = in_array($category, EVENT_CATEGORIES, true) ? $category : '';
    $when = isset(SEARCH_WHEN[$when]) ? $when : '';
    $where = (in_array($where, UG_REGIONS, true) || is_uganda_district($where)) ? $where : '';
    $near = is_uganda_district($near) ? $near : '';
    if ($near !== '') {
        $where = '';
    }
    return ['q' => $q, 'category' => $category, 'free' => $free, 'online' => $online, 'when' => $when, 'where' => $where, 'near' => $near];
}

/**
 * Upcoming published events for the Browse filters, in Browse order: soonest first, or with "near", the buyer's own
 * district first, then the closest towns (15 km bands), soonest first within each. Events found by a place filter
 * carry _district (and _km with "near"). At most $limit events.
 */
function browse_events(array $f, int $limit = 60): array
{
    $window = $f['when'] !== '' ? search_when_window($f['when']) : null;
    $byPlace = $f['where'] !== '' || $f['near'] !== '';
    $results = search_events($f['q'], $f['category'] ?: null, $f['free'], $byPlace ? max(BROWSE_PLACE_SCAN, $limit) : $limit, $f['online'], $window);
    if (!$byPlace) {
        return $results;
    }
    $kept = [];
    foreach ($results as $ev) {
        $d = event_district($ev);
        if ($d === null) {
            continue;
        }
        if ($f['near'] !== '') {
            $km = district_distance_km($f['near'], $d);
            if ($km > BROWSE_NEAR_KM) {
                continue;
            }
            $ev['_km'] = $d === $f['near'] ? 0.0 : $km;
        } elseif (in_array($f['where'], UG_REGIONS, true) ? district_region($d) !== $f['where'] : $d !== $f['where']) {
            continue;
        }
        $ev['_district'] = $d;
        $kept[] = $ev;
    }
    if ($f['near'] !== '') {
        usort($kept, static fn ($a, $b) => [(int) round($a['_km'] / 15), $a['starts_at']] <=> [(int) round($b['_km'] / 15), $b['starts_at']]);
    }
    return array_slice($kept, 0, $limit);
}
