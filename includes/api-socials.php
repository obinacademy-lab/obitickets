<?php
declare(strict_types=1);

/**
 * Socials in the app, part 1: watching and reacting (Phase G1 of the mobile roadmap, 12/01). Routes are added to /api/v1
 * by api_socials_routes(). Anyone may watch; reacting, commenting, saving, boosting, following, reporting and blocking
 * need a sign-in. Every rule is the website's own (includes/socials.php, community.php, moments.php, video-viewers.php,
 * gift-fans.php): the feed ranking, comment limits, report reasons, the blocked-people filter, who may see viewers.
 *
 * The website counts a view or a share once per browser session. The app has no session, so it counts once per person
 * (or, for a guest, once per network address) per video per hour.
 * All picture, video and sound addresses are full https:// URLs.
 */

const API_SOC_PAGE = 8;            // videos per feed page (the website's SOCIALS_FEED_PAGE)
const API_SOC_MAX_OFFSET = 400;
const API_SOC_COUNT_WINDOW = 3600; // one view / share / ticket tap per viewer per video per hour

/** Makes every address in a feed item absolute (the website's items carry "/uploads/..." paths). */
function api_soc_abs(array $it): array
{
    foreach (['src', 'poster'] as $k) {
        if (isset($it[$k]) && is_string($it[$k])) {
            $it[$k] = api_disc_url($it[$k]);
        }
    }
    if (!empty($it['slides'])) {
        $it['slides'] = array_map('api_disc_url', $it['slides']);
    }
    if (!empty($it['sound']['src'])) {
        $it['sound']['src'] = api_disc_url($it['sound']['src']);
    }
    foreach (['url', 'banner'] as $k) {
        if (!empty($it['event'][$k])) {
            $it['event'][$k] = api_disc_url($it['event'][$k]);
        }
    }
    foreach (['avatar', 'url'] as $k) {
        if (!empty($it['org'][$k])) {
            $it['org'][$k] = api_disc_url($it['org'][$k]);
        }
    }
    return $it;
}

/**
 * Which of these organizers have an OPEN shop on OBI MARKET: the market is switched on, their store is active and visible,
 * and it has at least one live product. Returns organizer id => ['slug' => ..., 'name' => ...]. The app shows the shop button
 * on their videos only for these.
 * @param list<int> $orgIds
 * @return array<int, array{slug:string, name:string}>
 */
function api_soc_open_shops(array $orgIds): array
{
    $orgIds = array_values(array_unique(array_filter(array_map('intval', $orgIds))));
    if (!$orgIds || !function_exists('api_mkt_open') || !api_mkt_open()) {
        return [];
    }
    try {
        $in = implode(',', array_fill(0, count($orgIds), '?'));
        $st = db()->prepare("SELECT s.seller_id, s.slug, s.name FROM market_stores s
            WHERE s.seller_id IN ($in) AND s.status = 'ACTIVE' AND s.is_visible = 1
              AND EXISTS (SELECT 1 FROM market_products p WHERE p.seller_id = s.seller_id AND p.status = 'ACTIVE')");
        $st->execute($orgIds);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[(int) $r['seller_id']] = ['slug' => (string) $r['slug'], 'name' => (string) $r['name']];
        }
        return $out;
    } catch (Throwable $e) {
        error_log('[api] open shops: ' . $e->getMessage());
        return [];
    }
}

function api_soc_items(array $rows): array
{
    $items = array_map('socials_item_public', $rows);
    if (function_exists('gift_attach_top_fans')) {
        $items = gift_attach_top_fans($items);
    }
    $shops = api_soc_open_shops(array_map(static fn (array $it): int => (int) ($it['org']['id'] ?? 0), $items));
    foreach ($items as &$it) {
        $it['org']['shop'] = $shops[(int) ($it['org']['id'] ?? 0)] ?? null;
    }
    unset($it);
    return array_map('api_soc_abs', $items);
}

/** A published post (moment or event post), or 404. */
function api_soc_post(int $id): array
{
    $p = get_post($id);
    if (!$p || ($p['status'] ?? '') !== 'PUBLISHED') {
        api_v1_error(404, 'POST_NOT_FOUND', 'This post is not available.');
    }
    return $p;
}

/** A website function said no: its message, as a 422 (or 404 when it was "not found"). */
function api_soc_fail(array $r): never
{
    $msg = (string) ($r['error'] ?? 'That did not work. Please try again.');
    if (stripos($msg, 'not found') !== false || stripos($msg, 'not available') !== false) {
        api_v1_error(404, 'NOT_FOUND', $msg);
    }
    if (stripos($msg, 'too quickly') !== false || stripos($msg, 'too many') !== false || stripos($msg, 'slow down') !== false) {
        api_v1_error(429, 'RATE_LIMITED', $msg);
    }
    api_v1_error(422, 'NOT_ALLOWED', $msg);
}

/** Counts something once per viewer per video per hour. True when this one counts. */
function api_soc_first(string $what, int $postId, ?array $viewer): bool
{
    $who = $viewer ? 'u' . (int) $viewer['id'] : 'ip' . api_v1_ip_hash(ipguard_client_ip());
    $n = api_v1_counter_hit($what . ':' . $who . ':' . $postId, API_SOC_COUNT_WINDOW);
    return $n === null || $n === 1;
}

// ---------------------------------------------------------------------------------------------------- feed

/** GET /feed?tab=foryou|following|trending|near&near=<district>&seed=<n>&category=<name> */
function api_soc_route_feed(): array
{
    $viewer = api_auth_optional_user();
    $uid = $viewer ? (int) $viewer['id'] : null;
    $tab = in_array($_GET['tab'] ?? '', ['following', 'trending', 'near'], true) ? (string) $_GET['tab'] : 'foryou';
    $near = $tab === 'near' && is_uganda_district((string) ($_GET['near'] ?? '')) ? (string) $_GET['near'] : null;
    // For You is shuffled per visit: the app picks a seed when the feed opens and keeps it while scrolling
    $seed = $tab === 'foryou' && isset($_GET['seed']) && ctype_digit((string) $_GET['seed']) ? max(1, min(2000000000, (int) $_GET['seed'])) : null;
    $category = in_array((string) ($_GET['category'] ?? ''), EVENT_CATEGORIES, true) ? (string) $_GET['category'] : null;
    $limit = api_v1_limit_param(API_SOC_PAGE, 24);
    $key = substr(hash('sha256', (string) json_encode([$tab, $near, $seed, $category])), 0, 12);
    $pos = api_v1_cursor_param();
    if ($pos !== null && ($pos['f'] ?? '') !== $key) {
        api_v1_error(400, 'INVALID_CURSOR', 'The feed changed. Load it again from the top.');
    }
    $offset = max(0, (int) ($pos['o'] ?? 0));
    if ($tab === 'following' && !$uid) {
        return api_v1_list([], null) + ['needs_sign_in' => true];
    }
    $rows = $offset >= API_SOC_MAX_OFFSET ? [] : socials_feed($uid, $tab, $offset, $limit + 1, null, null, $category, $near, $seed);
    $more = count($rows) > $limit && $offset + $limit < API_SOC_MAX_OFFSET;
    return api_v1_list(api_soc_items(array_slice($rows, 0, $limit)), $more ? ['o' => $offset + $limit, 'f' => $key] : null);
}

/** GET /posts/{id}: one video (a shared /watch/ID link). */
function api_soc_route_post(array $p): array
{
    $viewer = api_auth_optional_user();
    $rows = socials_feed($viewer ? (int) $viewer['id'] : null, 'foryou', 0, 1, (int) $p['id']);
    if (!$rows || (int) $rows[0]['id'] !== (int) $p['id']) {
        api_v1_error(404, 'POST_NOT_FOUND', 'This video is not available.');
    }
    return ['post' => api_soc_items($rows)[0]];
}

/** GET /organizers/{id}/posts: one organizer's videos, newest first. */
function api_soc_route_org_posts(array $p): array
{
    $viewer = api_auth_optional_user();
    $orgId = (int) $p['id'];
    $limit = api_v1_limit_param(API_SOC_PAGE, 24);
    $offset = max(0, (int) (api_v1_cursor_param()['o'] ?? 0));
    $rows = socials_feed($viewer ? (int) $viewer['id'] : null, 'profile', $offset, $limit + 1, null, $orgId);
    $more = count($rows) > $limit;
    return api_v1_list(api_soc_items(array_slice($rows, 0, $limit)), $more ? ['o' => $offset + $limit] : null);
}

/**
 * GET /organizers/{id}/tiles?tab=videos|liked|boosts: the grids on an organizer's profile (the website's Videos, Liked
 * and Boosts tabs). Light tiles only (a picture, the kind, the caption, the views); the app opens a tile through
 * GET /posts/{id}. Videos pages by cursor; Liked and Boosts are the newest 30, like the website.
 */
function api_soc_route_org_tiles(array $p): array
{
    $orgId = (int) $p['id'];
    $tab = in_array($_GET['tab'] ?? '', ['liked', 'boosts'], true) ? (string) $_GET['tab'] : 'videos';
    $more = false;
    $offset = 0;
    try {
        if ($tab === 'liked') {
            $rows = function_exists('profile_video_list') ? profile_video_list('post_reactions', $orgId, 30) : [];
        } elseif ($tab === 'boosts') {
            $rows = function_exists('user_boosted_videos') ? user_boosted_videos($orgId, 30) : [];
        } else {
            $viewer = api_auth_optional_user();
            $limit = api_v1_limit_param(API_SOC_PAGE * 3, 36);
            $offset = max(0, (int) (api_v1_cursor_param()['o'] ?? 0));
            $rows = socials_feed($viewer ? (int) $viewer['id'] : null, 'profile', $offset, $limit + 1, null, $orgId);
            $more = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);
        }
    } catch (Throwable $e) {
        error_log('[api] organizer tiles: ' . $e->getMessage());
        $rows = [];
    }
    $tiles = array_map(static function (array $r): array {
        $isVideo = ($r['media_type'] ?? '') === 'VIDEO';
        $thumb = (string) ($isVideo ? ($r['poster_path'] ?? '') : ($r['media_path'] ?? ''));
        $thumb = preg_match('#^/uploads/[A-Za-z0-9/_.\-]+$#', $thumb) ? api_disc_url($thumb) : null;
        return [
            'id' => (int) $r['id'],
            'type' => $isVideo ? 'video' : (($r['media_type'] ?? '') === 'SLIDESHOW' ? 'slideshow' : 'photo'),
            'thumb' => $thumb,
            'caption' => mb_substr(trim((string) ($r['caption'] ?? '')), 0, 120),
            'views' => (int) ($r['view_count'] ?? 0),
        ];
    }, $rows);
    return api_v1_list($tiles, $more ? ['o' => $offset + count($rows)] : null);
}

/** GET /organizers/{id}: the organizer's card. */
function api_soc_route_org(array $p): array
{
    $viewer = api_auth_optional_user();
    $orgId = (int) $p['id'];
    $st = db()->prepare("SELECT u.id, u.name, u.avatar_url, op.org_name, op.slug, op.bio, op.headline, op.location, op.verification_status
        FROM users u JOIN organizer_profiles op ON op.user_id = u.id WHERE u.id = ? AND u.account_status = 'ACTIVE'");
    $st->execute([$orgId]);
    $o = $st->fetch();
    if (!$o) {
        api_v1_error(404, 'ORGANIZER_NOT_FOUND', 'This organizer is not available.');
    }
    $count = static function (string $sql) use ($orgId): int {
        $s = db()->prepare($sql);
        $s->execute([$orgId]);
        return (int) $s->fetchColumn();
    };
    $events = db()->prepare("SELECT " . event_select_sql() . ", e.venue_address" . (places_ready() ? ', e.district' : '') . "
        FROM events e WHERE e.organizer_id = ? AND e.status = 'PUBLISHED' AND e.ends_at >= NOW() ORDER BY e.starts_at ASC LIMIT 20");
    $events->execute([$orgId]);
    $past = db()->prepare("SELECT " . event_select_sql() . ", e.venue_address" . (places_ready() ? ', e.district' : '') . "
        FROM events e WHERE e.organizer_id = ? AND e.status = 'PUBLISHED' AND e.ends_at < NOW() ORDER BY e.starts_at DESC LIMIT 12");
    $past->execute([$orgId]);
    $name =(string) (($o['org_name'] ?? '') !== '' ? $o['org_name'] : $o['name']);
    return ['organizer' => [
        'id' => $orgId,
        'name' => $name,
        'handle' => '@' . (preg_replace('/[^\p{L}\p{N}_]+/u', '', ucwords(strtolower($name))) ?: (string) $o['slug']),
        'slug' => $o['slug'],
        'headline' => $o['headline'] ?? null,
        'bio' => $o['bio'] ?? null,
        'location' => $o['location'] ?? null,
        'verified' => ($o['verification_status'] ?? '') === 'VERIFIED',
        'avatar_url' => api_disc_url($o['avatar_url'] ?? null),
        'followers' => $count('SELECT COUNT(*) FROM organizer_follows WHERE organizer_user_id = ?'),
        'following' => $viewer ? is_following_organizer($orgId, (int) $viewer['id']) : false,
        'upcoming_events' => array_map('api_disc_card', $events->fetchAll()),
        'past_events' => array_map('api_disc_card', $past->fetchAll()),
        'video_count' => function_exists('socials_profile_counts') ? (int) (socials_profile_counts($orgId)['posts'] ?? 0) : 0,
        'web_url' => !empty($o['slug']) ? rtrim(APP_URL, '/') . '/organizer.php?slug=' . rawurlencode((string) $o['slug']) : null,
    ]];
}

function api_soc_route_org_follow(array $p, bool $on): array
{
    $me = api_auth_require_user();
    $r = set_organizer_follow((int) $p['id'], (int) $me['user']['id'], $on);
    if (!$r['ok']) {
        api_soc_fail($r);
    }
    return ['following' => (bool) ($r['following'] ?? $on), 'followers' => (int) ($r['followers'] ?? 0)];
}

// ---------------------------------------------------------------------------------------------------- comments

function api_soc_comment(array $c): array
{
    return [
        'id' => (int) $c['id'],
        'user' => [
            'id' => (int) $c['user_id'],
            'name' => community_display_name((string) $c['author_name']),
            'initials' => community_initials((string) $c['author_name']),
            'avatar_url' => api_disc_url(function_exists('user_avatar_url') ? user_avatar_url((int) $c['user_id']) : null),
            'is_organizer' => (int) ($c['is_organizer'] ?? 0) === 1,
            'has_ticket' => (int) ($c['is_verified_attendee'] ?? 0) === 1,
        ],
        'body' => socials_sticker_of((string) $c['body']) ? '' : (string) $c['body'],
        'sticker' => socials_sticker_of((string) $c['body']),
        'created_at' => api_v1_time($c['created_at'] ?? null),
        'when' => community_time_ago((string) $c['created_at']),
        'likes' => (int) ($c['reaction_count'] ?? 0),
        'my_reaction' => $c['my_reaction'] ?? null,
        'reply_to' => !empty($c['reply_to_name']) ? community_display_name((string) $c['reply_to_name']) : null,
        'replies' => array_map('api_soc_comment', $c['replies'] ?? []),
    ];
}

/** GET /posts/{id}/comments?cursor : 20 at a time, oldest first, replies inside their comment. */
function api_soc_route_comments(array $p): array
{
    $viewer = api_auth_optional_user();
    $post = api_soc_post((int) $p['id']);
    $after = (int) (api_v1_cursor_param()['id'] ?? 0) ?: null;
    $rows = get_post_comments((int) $post['id'], $viewer ? (int) $viewer['id'] : null, 20, $after);
    $list = api_v1_list(array_map('api_soc_comment', $rows), count($rows) === 20 ? ['id' => (int) end($rows)['id']] : null);
    return $list + ['comments_open' => (int) $post['comments_enabled'] === 1];
}

/** POST /posts/{id}/comments {body} or {sticker} (+ parent_id to reply). */
function api_soc_route_comment_add(array $p): never
{
    $me = api_auth_require_user();
    $post = api_soc_post((int) $p['id']);
    $b = api_v1_body();
    $text = (string) ($b['body'] ?? '');
    if (!empty($b['sticker'])) {
        if (!isset(SOCIALS_STICKERS[(string) $b['sticker']])) {
            api_v1_error(422, 'UNKNOWN_STICKER', 'Unknown sticker.');
        }
        $text = '[sticker:' . $b['sticker'] . ']';
    }
    $parent = !empty($b['parent_id']) ? (int) $b['parent_id'] : null;
    $r = add_comment($me['user'], (int) $post['id'], $text, $parent);
    if (!$r['ok']) {
        api_soc_fail($r);
    }
    $row = get_comment_for_render((int) $r['id'], (int) $me['user']['id']);
    $total = db()->prepare("SELECT COUNT(*) FROM post_comments WHERE post_id = ? AND status = 'PUBLISHED'");
    $total->execute([(int) $post['id']]);
    api_v1_send(201, ['comment' => $row ? api_soc_comment($row) : null, 'thread_id' => $r['parent_id'] ?? null, 'comments' => (int) $total->fetchColumn()]);
}

// ---------------------------------------------------------------------------------------------------- reactions, saves, boosts

function api_soc_route_react(array $p, bool $on, string $target): array
{
    $me = api_auth_require_user();
    $uid = (int) $me['user']['id'];
    $reaction = null;
    if ($on) {
        $reaction = strtoupper((string) (api_v1_body()['reaction'] ?? 'LOVE'));
        if (!isset(REACTION_TYPES[$reaction])) {
            api_v1_error(422, 'UNKNOWN_REACTION', 'Pick one of: ' . implode(', ', array_keys(REACTION_TYPES)) . '.');
        }
    }
    $r = $target === 'comment' ? set_comment_reaction((int) $p['id'], $uid, $reaction) : set_post_reaction((int) $p['id'], $uid, $reaction);
    if (!$r['ok']) {
        api_soc_fail($r);
    }
    unset($r['ok'], $r['summary_html']);
    return ['my_reaction' => $reaction] + $r;
}

function api_soc_route_toggle(array $p, string $what, bool $on): array
{
    $me = api_auth_require_user();
    $r = $what === 'save' ? set_post_save((int) $p['id'], (int) $me['user']['id'], $on) : set_post_boost((int) $p['id'], (int) $me['user']['id'], $on);
    if (!$r['ok']) {
        api_soc_fail($r);
    }
    unset($r['ok']);
    return $r;
}

// ---------------------------------------------------------------------------------------------------- views, shares, ticket taps

/** POST /posts/{id}/view : counts a view (and puts a signed-in viewer on the owner's "who viewed" list). */
function api_soc_route_view(array $p): array
{
    $viewer = api_auth_optional_user();
    $id = (int) $p['id'];
    if ($viewer && function_exists('vv_record') && api_soc_first('vv', $id, $viewer)) {
        try {
            vv_record($id, (int) $viewer['id']);
        } catch (Throwable $e) {
            error_log('[viewers] app: ' . $e->getMessage());   // never breaks the view counter
        }
    }
    $counted = api_soc_first('view', $id, $viewer) && record_moment_stat($id, 'view');
    return ['counted' => $counted];
}

function api_soc_route_share(array $p): array
{
    $viewer = api_auth_optional_user();
    $counted = api_soc_first('share', (int) $p['id'], $viewer) && record_moment_stat((int) $p['id'], 'share');
    return ['counted' => $counted, 'share_url' => socials_watch_url((int) $p['id'])];
}

/**
 * POST /posts/{id}/ticket-tap : "Get tickets" was tapped on a video. Counts the tap (once an hour per viewer) and tells
 * the app which event to open. The app then sends source_moment_id with the order, so the sale is credited to the
 * video like on the website.
 */
function api_soc_route_ticket_tap(array $p): array
{
    $viewer = api_auth_optional_user();
    $id = (int) $p['id'];
    $st = db()->prepare("SELECT m.event_id FROM event_moments m JOIN event_posts x ON x.id = m.post_id WHERE m.post_id = ? AND x.status = 'PUBLISHED'");
    $st->execute([$id]);
    $eventId = $st->fetchColumn();
    if ($eventId === false) {
        api_v1_error(404, 'POST_NOT_FOUND', 'This video is not available.');
    }
    $first = api_soc_first('tap', $id, $viewer);
    if (function_exists('moment_record_tap')) {
        moment_record_tap($id, $first);
    }
    return ['counted' => $first, 'event_id' => (int) $eventId, 'source_moment_id' => $id];
}

/**
 * Used by the app's orders (includes/api-orders.php): a checkout that came from a video. Valid only for a published
 * video of that same event. $count = also count "checkout started" (once an hour per viewer).
 */
function api_soc_moment_for_order(?int $momentId, int $eventId, int $userId, bool $count): ?int
{
    if (!$momentId || !function_exists('moments_sales_ready') || !moments_sales_ready()) {
        return null;
    }
    $st = db()->prepare("SELECT m.post_id FROM event_moments m JOIN event_posts x ON x.id = m.post_id WHERE m.post_id = ? AND m.event_id = ? AND x.status = 'PUBLISHED'");
    $st->execute([$momentId, $eventId]);
    if (!$st->fetchColumn()) {
        return null;
    }
    if ($count && api_soc_first('checkout', $momentId, ['id' => $userId])) {
        db()->prepare('UPDATE event_moments SET checkouts = checkouts + 1 WHERE post_id = ?')->execute([$momentId]);
    }
    return $momentId;
}

// ---------------------------------------------------------------------------------------------------- safety

function api_soc_route_report(array $p, string $type): array
{
    $me = api_auth_require_user();
    $b = api_v1_body();
    $reason = strtoupper((string) ($b['reason'] ?? ''));
    if (!isset(REPORT_REASONS[$reason])) {
        api_v1_error(422, 'UNKNOWN_REASON', 'Pick one of: ' . implode(', ', array_keys(REPORT_REASONS)) . '.');
    }
    $r = report_content($type, (int) $p['id'], (int) $me['user']['id'], $reason, isset($b['details']) ? mb_substr((string) $b['details'], 0, 500) : null);
    if (!$r['ok']) {
        api_soc_fail($r);
    }
    return ['reported' => true, 'message' => 'Thanks. Our team will look at it.'];
}

function api_soc_route_block(array $p, bool $on): array
{
    $me = api_auth_require_user();
    if (!set_user_block((int) $me['user']['id'], (int) $p['id'], $on)) {
        api_v1_error(422, 'NOT_ALLOWED', "You can't block yourself.");
    }
    return ['blocked' => $on];
}

// ---------------------------------------------------------------------------------------------------- viewers, fans, meta

/** GET /posts/{id}/viewers : who viewed this video. Only its owner (the website's rule, vv_list). */
function api_soc_route_viewers(array $p): array
{
    $me = api_auth_require_user();
    $res = vv_list((int) $p['id'], (int) $me['user']['id'], isset($_GET['cursor']) ? (string) $_GET['cursor'] : null);
    if (!$res['ok']) {
        api_v1_error(403, 'NOT_YOUR_VIDEO', (string) ($res['error'] ?? 'Only the person who posted this video can see who viewed it.'));
    }
    unset($res['ok']);
    foreach ($res['rows'] ?? [] as $i => $v) {
        if (!empty($v['avatar'])) {
            $res['rows'][$i]['avatar'] = api_disc_url($v['avatar']);
        }
    }
    return $res;
}

function api_soc_route_top_fans(array $p): array
{
    api_auth_optional_user();
    $post = api_soc_post((int) $p['id']);
    if (!function_exists('gift_fans_visible') || !gift_fans_visible()) {
        return ['fans' => []];
    }
    $ev = db()->prepare('SELECT organizer_id FROM events WHERE id = ?');
    $ev->execute([(int) $post['event_id']]);
    return ['fans' => gift_top_fans_post((int) $post['id'], (int) $ev->fetchColumn(), GIFT_FANS_LIST)];
}

/** GET /socials/meta : the reactions, stickers and report reasons the app offers. */
function api_soc_route_meta(): array
{
    $r = [];
    foreach (REACTION_TYPES as $k => $emoji) {
        $r[] = ['key' => $k, 'emoji' => $emoji];
    }
    $reasons = [];
    foreach (REPORT_REASONS as $k => $label) {
        $reasons[] = ['key' => $k, 'label' => $label];
    }
    return ['reactions' => $r, 'stickers' => array_keys(SOCIALS_STICKERS), 'report_reasons' => $reasons, 'comment_max_chars' => COMMENT_MAX_CHARS];
}

/** @return list<array{0:string,1:string,2:callable}> */
function api_socials_routes(): array
{
    return [
        ['GET', '/socials/meta', fn () => api_soc_route_meta()],
        ['GET', '/feed', fn () => api_soc_route_feed()],
        ['GET', '/posts/{id}', fn ($p) => api_soc_route_post($p)],
        ['GET', '/posts/{id}/comments', fn ($p) => api_soc_route_comments($p)],
        ['POST', '/posts/{id}/comments', fn ($p) => api_soc_route_comment_add($p)],
        ['PUT', '/posts/{id}/reaction', fn ($p) => api_soc_route_react($p, true, 'post')],
        ['DELETE', '/posts/{id}/reaction', fn ($p) => api_soc_route_react($p, false, 'post')],
        ['PUT', '/comments/{id}/reaction', fn ($p) => api_soc_route_react($p, true, 'comment')],
        ['DELETE', '/comments/{id}/reaction', fn ($p) => api_soc_route_react($p, false, 'comment')],
        ['PUT', '/posts/{id}/save', fn ($p) => api_soc_route_toggle($p, 'save', true)],
        ['DELETE', '/posts/{id}/save', fn ($p) => api_soc_route_toggle($p, 'save', false)],
        ['PUT', '/posts/{id}/boost', fn ($p) => api_soc_route_toggle($p, 'boost', true)],
        ['DELETE', '/posts/{id}/boost', fn ($p) => api_soc_route_toggle($p, 'boost', false)],
        ['POST', '/posts/{id}/view', fn ($p) => api_soc_route_view($p)],
        ['POST', '/posts/{id}/share', fn ($p) => api_soc_route_share($p)],
        ['POST', '/posts/{id}/ticket-tap', fn ($p) => api_soc_route_ticket_tap($p)],
        ['POST', '/posts/{id}/report', fn ($p) => api_soc_route_report($p, 'POST')],
        ['POST', '/comments/{id}/report', fn ($p) => api_soc_route_report($p, 'COMMENT')],
        ['GET', '/posts/{id}/viewers', fn ($p) => api_soc_route_viewers($p)],
        ['GET', '/posts/{id}/top-fans', fn ($p) => api_soc_route_top_fans($p)],
        ['GET', '/organizers/{id}', fn ($p) => api_soc_route_org($p)],
        ['GET', '/organizers/{id}/posts', fn ($p) => api_soc_route_org_posts($p)],
        ['GET', '/organizers/{id}/tiles', fn ($p) => api_soc_route_org_tiles($p)],
        ['PUT', '/organizers/{id}/follow', fn ($p) => api_soc_route_org_follow($p, true)],
        ['DELETE', '/organizers/{id}/follow', fn ($p) => api_soc_route_org_follow($p, false)],
        ['PUT', '/users/{id}/block', fn ($p) => api_soc_route_block($p, true)],
        ['DELETE', '/users/{id}/block', fn ($p) => api_soc_route_block($p, false)],
    ];
}
