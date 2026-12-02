<?php
declare(strict_types=1);

/**
 * Posting from the phone (Phase G3 of the mobile roadmap, 12/02). Routes are added to /api/v1 by api_publish_routes().
 * For organizers (and their team) only. Every rule is the website's own and lives in includes/socials.php, moments.php and
 * community.php: who may post to an event, the Socials plan (one free month, then UGX 25,000 per 30 days by mobile money), the
 * limits (videos up to 10 minutes and 1 GB, captions up to 300 characters, 20 posts an hour), the real file-type check from the
 * bytes, drafts, comments on/off and the buy-tickets bar.
 *
 * A video goes up in pieces so a dropped connection costs one piece, not the whole video (the website's own way):
 *   POST /uploads  ->  PUT /uploads/{id}/parts/{offset} (raw bytes, any order, a few at once)  ->  POST /organizer/posts
 * Photos and slideshows are sent in the post request itself (multipart).
 *
 * Money: starting the plan payment sends a real mobile money prompt, so on a development computer it is refused (the same
 * rule as tickets) and the tests use the same fakes as the order tests.
 * All picture, video and sound addresses are full https:// URLs.
 */

const API_PUB_PAGE = 20;
const API_PUB_PART_RATE = 300;   // pieces per minute per person (a fast phone sends about 90)

function api_pub_ready(): bool
{
    return function_exists('socials_ready') && socials_ready();
}

/**
 * The organizer account this person acts for, or an error. Owners may do everything; a team member needs the permission.
 * @return array{0:array,1:array} [user, organizer context]
 */
function api_pub_org(string $permission = 'social.view'): array
{
    $me = api_auth_require_user();
    $user = $me['user'];
    $ctx = resolve_organizer_context($user);
    if (!$ctx) {
        api_v1_error(403, 'NOT_AN_ORGANIZER', 'Posting is for organizer accounts. Become an organizer on the website first.');
    }
    if (!organizer_can($ctx, $permission)) {
        api_v1_error(403, 'FORBIDDEN', 'Your team role cannot do this.');
    }
    if (!api_pub_ready()) {
        api_v1_error(503, 'NOT_AVAILABLE_YET', 'Socials is not switched on yet.');
    }
    return [$user, $ctx];
}

/** An event this person may post to, or 404 / 403. */
function api_pub_event(array $user, int $eventId): array
{
    $event = $eventId > 0 ? get_event_by_id($eventId) : null;
    if (!$event) {
        api_v1_error(404, 'EVENT_NOT_FOUND', 'Event not found.');
    }
    if (!can_moderate_event($user, $event)) {
        api_v1_error(403, 'FORBIDDEN', 'You can only post videos for events you manage.');
    }
    return $event;
}

function api_pub_paywall(int $organizerId = 0): never
{
    api_v1_send(402, ['error' => ['code' => 'PLAN_REQUIRED', 'message' => socials_paywall_message(), 'request_id' => api_v1_request_id()], 'plan' => api_pub_plan_payload($organizerId)]);
}

function api_pub_bool($v, bool $default): bool
{
    if ($v === null || $v === '') {
        return $default;
    }
    return in_array($v, [true, 1, '1', 'true', 'on', 'yes'], true);
}

// ---------------------------------------------------------------------------------------------------- the plan

function api_pub_plan_payload(int $organizerId): array
{
    $s = $organizerId > 0 ? socials_status($organizerId) : ['state' => 'none', 'can_post' => false, 'until' => null, 'days_left' => 0, 'trial_used' => false];
    $out = [
        'state' => $s['state'],
        'can_post' => (bool) $s['can_post'],
        'until' => api_v1_time($s['until']),
        'days_left' => (int) $s['days_left'],
        'trial_used' => (bool) $s['trial_used'],
        'price' => SOCIALS_PRICE_UGX,
        'price_label' => socials_price_label(),
        'period_days' => SOCIALS_PERIOD_DAYS,
        'trial_days' => SOCIALS_TRIAL_DAYS,
        'latest_payment' => null,
    ];
    if ($organizerId > 0) {
        $p = socials_latest_payment($organizerId);
        if ($p) {
            $out['latest_payment'] = ['id' => (int) $p['id'], 'status' => (string) $p['status'], 'message' => $p['status_message'], 'created_at' => api_v1_time((string) $p['created_at'])];
        }
    }
    return $out;
}

function api_pub_route_plan(): array
{
    [, $ctx] = api_pub_org('social.view');
    return ['plan' => api_pub_plan_payload((int) $ctx['organizer_id'])];
}

function api_pub_route_trial(): array
{
    [, $ctx] = api_pub_org('social.manage');
    $r = socials_start_trial((int) $ctx['organizer_id']);
    if (!$r['ok']) {
        api_v1_error(409, 'TRIAL_USED', (string) $r['error']);
    }
    return ['plan' => api_pub_plan_payload((int) $ctx['organizer_id'])];
}

/** POST /organizer/socials/plan/payments {phone}: sends the mobile money prompt for one period (a waiting prompt is reused). */
function api_pub_route_pay_start(): never
{
    set_time_limit(45);
    [$user, $ctx] = api_pub_org('social.manage');
    $orgId = (int) $ctx['organizer_id'];
    $b = api_v1_body();
    $phone = trim((string) ($b['phone'] ?? ''));
    if (strlen((string) preg_replace('/\D/', '', $phone)) < 9) {
        api_v1_error(422, 'INVALID_PHONE', 'Enter a valid mobile money number.');
    }
    $n = api_v1_counter_hit('socpay-start:' . $orgId, 3600);
    if ($n !== null && $n > 6) {
        api_v1_error(429, 'RATE_LIMITED', 'Too many payment prompts. Please wait a while before trying again.', ['Retry-After' => (string) api_v1_window_left(3600)]);
    }
    // the same abuse guard as ticket checkout: a prompt goes to whatever number is typed
    if (function_exists('payguard_check') && ($blocked = payguard_check((int) $user['id'], $phone))) {
        api_v1_error(429, 'PAYMENT_BLOCKED', (string) $blocked['message']);
    }
    $r = socials_payment_start($user, $orgId, $phone, api_orders_fake_collect());
    if (!$r['ok']) {
        api_v1_error(502, 'PAYMENT_NOT_STARTED', (string) $r['error']);
    }
    api_v1_send(202, ['payment' => ['id' => (int) $r['id'], 'status' => 'PENDING', 'reused' => !empty($r['reused'])], 'message' => 'Check your phone and approve the mobile money prompt. Please do not pay twice.']);
}

/** GET /organizer/socials/plan/payments/{id}: asks ioTec (at most every 3 seconds) and settles it. */
function api_pub_route_pay_status(array $p): array
{
    set_time_limit(45);
    [, $ctx] = api_pub_org('social.view');
    $orgId = (int) $ctx['organizer_id'];
    $id = (int) $p['id'];
    $own = db()->prepare('SELECT id FROM social_payments WHERE id = ? AND organizer_id = ?');
    $own->execute([$id, $orgId]);
    if (!$own->fetchColumn()) {
        api_v1_error(404, 'PAYMENT_NOT_FOUND', 'Payment not found.');
    }
    $n = api_v1_counter_hit('socpay-poll:' . $id, 3);
    if ($n !== null && $n > 1) {
        api_v1_error(429, 'RATE_LIMITED', 'Please check again in a few seconds.', ['Retry-After' => (string) max(1, api_v1_window_left(3))]);
    }
    $r = socials_payment_poll($orgId, $id, api_orders_fake_status());
    $messages = ['PAID' => 'Payment confirmed. You can post.', 'GRANTED' => 'Your plan is active.', 'FAILED' => 'The payment did not go through.', 'PENDING' => 'Still waiting. Approve the prompt on your phone.'];
    return ['payment' => ['id' => $id, 'status' => $r['status'], 'message' => $r['statusMessage'] ?: ($messages[$r['status']] ?? '')], 'plan' => api_pub_plan_payload($orgId)];
}

// ---------------------------------------------------------------------------------------------------- overview and lists

function api_pub_limits(): array
{
    return [
        'max_video_bytes' => MOMENT_VIDEO_CAP_BYTES,
        'max_video_seconds' => MOMENT_MAX_SECONDS,
        'video_types' => array_keys(MOMENT_VIDEO_EXTENSIONS),
        'chunk_bytes' => moment_chunk_bytes(),
        'parallel_parts' => MOMENT_CHUNK_PARALLEL,
        'max_open_uploads' => MOMENT_CHUNK_MAX_OPEN,
        'upload_expires_hours' => MOMENT_CHUNK_TTL_HOURS,
        'caption_max' => MOMENT_CAPTION_MAX,
        'photo_max_bytes' => MOMENT_MAX_IMAGE_BYTES,
        'photo_types' => ['image/jpeg', 'image/png', 'image/webp'],
        'slideshow_max_photos' => MOMENT_MAX_SLIDES,
        'poster_max_bytes' => MOMENT_POSTER_MAX_BYTES,
        'posts_per_hour' => MOMENT_RATE_LIMIT,
        'per_event_max' => ['videos' => MOMENT_MAX_VIDEOS, 'photos' => MOMENT_MAX_PHOTOS, 'slideshows' => MOMENT_MAX_SLIDESHOWS],
        'slide_beats' => MOMENT_SLIDE_BEATS,
        'slide_fx' => array_map('strtolower', MOMENT_SLIDE_FX),
        'drafts_kept_hours' => 24,
    ];
}

/**
 * Three one-tap captions for an event (the organizer can still write their own): the name, the day and the place for an event
 * that is coming, a thank-you / throwback for one that is over.
 * @return list<string>
 */
function api_pub_caption_ideas(array $e): array
{
    $title = trim(preg_replace('/\s+/u', ' ', (string) $e['title']));
    if (mb_strlen($title) > 70) {
        $title = rtrim(mb_substr($title, 0, 68)) . '…';
    }
    $place = trim((string) ($e['venue_name'] ?? '')) !== '' ? trim((string) $e['venue_name']) : trim((string) ($e['district'] ?? ''));
    $day = date('D j M', strtotime((string) $e['starts_at']));
    if ((int) $e['ended'] === 1) {
        return ["Throwback to $title ❤️", "What a night at $title! 🔥", "Thank you to everyone who came to $title 🙌"];
    }
    return [
        $title . ' · ' . $day . ($place !== '' ? ' · ' . $place : '') . ' 🔥',
        "$title is coming. Get your tickets now 🎟️",
        "Who is coming to $title? 🙌",
    ];
}

function api_pub_event_rows(int $organizerId): array
{
    $st = db()->prepare("SELECT id, title, slug, banner_image, venue_name, district, starts_at, ends_at, (ends_at < NOW()) AS ended FROM events WHERE organizer_id = ? AND status = 'PUBLISHED' ORDER BY (ends_at < NOW()), starts_at ASC LIMIT 100");
    $st->execute([$organizerId]);
    $rows = $st->fetchAll();
    $used = [];
    if ($rows) {
        $in = implode(',', array_map('intval', array_column($rows, 'id')));
        $c = db()->query("SELECT m.event_id, m.media_type, COUNT(*) AS n FROM event_moments m JOIN event_posts p ON p.id = m.post_id WHERE m.event_id IN ($in) AND p.status <> 'DELETED' GROUP BY m.event_id, m.media_type");
        foreach ($c->fetchAll() as $r) {
            $used[(int) $r['event_id']][$r['media_type']] = (int) $r['n'];
        }
    }
    return array_map(static fn (array $e): array => [
        'id' => (int) $e['id'],
        'title' => (string) $e['title'],
        'image_url' => api_disc_url((string) $e['banner_image']),
        'starts_at' => api_v1_time((string) $e['starts_at']),
        'ends_at' => api_v1_time((string) $e['ends_at']),
        'ended' => (int) $e['ended'] === 1,
        'caption_ideas' => api_pub_caption_ideas($e),
        'posts' => [
            'videos' => $used[(int) $e['id']]['VIDEO'] ?? 0,
            'photos' => $used[(int) $e['id']]['IMAGE'] ?? 0,
            'slideshows' => $used[(int) $e['id']]['SLIDESHOW'] ?? 0,
        ],
    ], $rows);
}

/**
 * The event the Post screen starts on, so posting is not a form to fill in: the event this person last posted to (if it is still
 * on), otherwise the next one that has not ended. Null when there is nothing to post to.
 */
function api_pub_suggest_event(array $events, int $userId): ?int
{
    $open = [];
    foreach ($events as $e) {
        if (!$e['ended']) {
            $open[(int) $e['id']] = true;
        }
    }
    if (!$open) {
        return null;
    }
    $last = db()->prepare("SELECT event_id FROM event_posts WHERE author_id = ? AND post_type = 'MOMENT' AND status <> 'DELETED' ORDER BY id DESC LIMIT 1");
    $last->execute([$userId]);
    $lastId = (int) $last->fetchColumn();
    if ($lastId > 0 && isset($open[$lastId])) {
        return $lastId;
    }
    return (int) array_key_first($open);
}

/** GET /organizer/socials: everything the Post screen needs in one call. */
function api_pub_route_overview(): array
{
    [$user, $ctx] = api_pub_org('social.view');
    $orgId = (int) $ctx['organizer_id'];
    $name = db()->prepare('SELECT org_name FROM organizer_profiles WHERE user_id = ?');
    $name->execute([$orgId]);
    $dash = socials_dashboard_data($orgId, (int) $user['id']);
    $drafts = 0;
    foreach ($dash['rows'] as $r) {
        $drafts += $r['status'] === 'draft' ? 1 : 0;
    }
    $events = api_pub_event_rows($orgId);
    return [
        'organizer' => ['id' => $orgId, 'name' => (string) ($name->fetchColumn() ?: $user['name']), 'is_owner' => (bool) $ctx['is_owner'], 'can_post' => organizer_can($ctx, 'social.manage')],
        'plan' => api_pub_plan_payload($orgId),
        'events' => $events,
        'suggested_event_id' => api_pub_suggest_event($events, (int) $user['id']),
        'stats' => $dash['stats'],
        'drafts' => $drafts,
        'limits' => api_pub_limits(),
    ];
}

function api_pub_row_payload(array $r, array $events): array
{
    return [
        'id' => (int) $r['id'],
        'status' => $r['status'],
        'type' => $r['type'],
        'event' => ['id' => (int) $r['event_id'], 'title' => (string) ($events[(int) $r['event_id']]['title'] ?? '')],
        'share_url' => $r['status'] === 'published' ? socials_watch_url((int) $r['id']) : null,
        'thumb_url' => api_disc_url($r['thumb']),
        'src_url' => api_disc_url($r['src']),
        'duration' => $r['duration'],
        'caption' => $r['title'] === 'Untitled post' ? '' : $r['title'],
        'created_at' => api_v1_time($r['created']),
        'views' => (int) $r['views'],
        'likes' => (int) $r['likes'],
        'comments' => (int) $r['comments'],
    ];
}

/** GET /organizer/posts?status=draft|published&cursor=&limit=: your videos and photos, drafts first. */
function api_pub_route_posts(): array
{
    [$user, $ctx] = api_pub_org('social.view');
    $dash = socials_dashboard_data((int) $ctx['organizer_id'], (int) $user['id']);
    $status = (string) ($_GET['status'] ?? '');
    $rows = array_values(array_filter($dash['rows'], static fn (array $r): bool => $status === '' || $r['status'] === $status));
    $pos = api_v1_cursor_param();
    $offset = max(0, (int) ($pos['o'] ?? 0));
    $limit = api_v1_limit_param(API_PUB_PAGE, 50);
    $slice = array_slice($rows, $offset, $limit);
    $next = $offset + $limit < count($rows) ? ['o' => $offset + $limit] : null;
    return api_v1_list(array_map(static fn (array $r): array => api_pub_row_payload($r, $dash['events']), $slice), $next);
}

// ---------------------------------------------------------------------------------------------------- a post as the app sees it

/** One of your posts (published or draft) in the website's own shape, with full addresses. */
function api_pub_post_payload(int $postId, array $user): ?array
{
    $row = (moments_draft_ready() ? get_moment_draft($postId, $user) : null) ?? get_moment($postId, (int) $user['id']);
    if (!$row) {
        return null;
    }
    $draft = moments_draft_ready() && get_moment_draft($postId, $user) !== null;
    $m = api_soc_abs(moment_public($row));
    $m['status'] = $draft ? 'draft' : 'published';
    $m['share_url'] = $draft ? null : socials_watch_url($postId);
    $m['event_id'] = (int) $row['event_id'];
    $m['created_at'] = api_v1_time((string) $row['created_at']);
    return $m;
}

/** A post this person may change (published, or their own draft); 404 / 403 otherwise. */
function api_pub_load_post(array $user, int $id): array
{
    $post = get_post($id);
    if (!$post || $post['post_type'] !== 'MOMENT' || $post['status'] === 'DELETED') {
        api_v1_error(404, 'POST_NOT_FOUND', 'Post not found.');
    }
    $event = get_event_for_post($post);
    if (!$event || !can_moderate_event($user, $event)) {
        api_v1_error(403, 'FORBIDDEN', "You can't change this post.");
    }
    return [$post, $event];
}

/**
 * The refusals create_moment() would give AFTER it has moved the video out of the pieces, answered before that, so a too-long
 * caption or a full event never throws away a big upload (the website's own rules, same constants).
 */
function api_pub_precheck(array $event, array $user, string $caption, ?int $duration): void
{
    if (!socials_can_post_event($event, $user)) {
        api_pub_paywall((int) $event['organizer_id']);
    }
    if (mb_strlen(community_clean_text($caption)) > MOMENT_CAPTION_MAX) {
        api_v1_error(422, 'POST_REJECTED', 'That caption is too long (limit ' . MOMENT_CAPTION_MAX . ' characters).');
    }
    if ($duration !== null && $duration > MOMENT_MAX_SECONDS) {
        api_v1_error(422, 'POST_REJECTED', 'Videos can be up to ' . (MOMENT_MAX_SECONDS / 60) . ' minutes long.');
    }
    $recent = db()->prepare("SELECT COUNT(*) FROM event_posts WHERE author_id = ? AND post_type = 'MOMENT' AND created_at >= (NOW() - INTERVAL 1 HOUR)");
    $recent->execute([(int) $user['id']]);
    if ((int) $recent->fetchColumn() >= MOMENT_RATE_LIMIT) {
        api_v1_error(429, 'RATE_LIMITED', "You're adding moments too quickly. Please wait a few minutes.");
    }
    $have = db()->prepare("SELECT COUNT(*) FROM event_moments m JOIN event_posts p ON p.id = m.post_id WHERE m.event_id = ? AND m.media_type = 'VIDEO' AND p.status <> 'DELETED'");
    $have->execute([(int) $event['id']]);
    if ((int) $have->fetchColumn() >= MOMENT_MAX_VIDEOS) {
        api_v1_error(422, 'EVENT_LIMIT_REACHED', 'This event already has the maximum of ' . MOMENT_MAX_VIDEOS . ' videos. Delete one to add another.');
    }
}

/** Maps the website's refusal text to an app error. */
function api_pub_refuse(array $r, int $organizerId = 0): never
{
    if (!empty($r['paywall'])) {
        api_pub_paywall($organizerId);
    }
    $msg = (string) ($r['error'] ?? 'We could not post that.');
    $code = str_contains($msg, 'too quickly') ? 'RATE_LIMITED' : (str_contains($msg, 'maximum of') ? 'EVENT_LIMIT_REACHED' : 'POST_REJECTED');
    api_v1_error($code === 'RATE_LIMITED' ? 429 : 422, $code, $msg);
}

// ---------------------------------------------------------------------------------------------------- uploads in pieces

/** POST /uploads {event_id, size, type, duration?}: starts a video upload (every check happens now, before any big upload). */
function api_pub_route_upload_start(): never
{
    [$user] = api_pub_org('social.manage');
    $b = api_v1_body();
    $event = api_pub_event($user, (int) ($b['event_id'] ?? 0));
    if (($event['status'] ?? '') !== 'PUBLISHED') {
        api_v1_error(422, 'EVENT_NOT_PUBLISHED', 'Videos can be added once the event is published.');
    }
    if (!socials_can_post_event($event, $user)) {
        api_pub_paywall((int) $event['organizer_id']);
    }
    $duration = (float) ($b['duration'] ?? 0);
    if ($duration > MOMENT_MAX_SECONDS + 1) {
        api_v1_error(422, 'VIDEO_TOO_LONG', 'Videos can be up to ' . (MOMENT_MAX_SECONDS / 60) . ' minutes long.');
    }
    $n = api_v1_counter_hit('upload-start:' . (int) $user['id'], 3600);
    if ($n !== null && $n > 30) {
        api_v1_error(429, 'RATE_LIMITED', 'Too many uploads started. Please wait a while.', ['Retry-After' => (string) api_v1_window_left(3600)]);
    }
    $r = moment_chunk_start((int) $user['id'], (int) ($b['size'] ?? 0), (string) ($b['type'] ?? ''));
    if (!$r['ok']) {
        $code = str_contains((string) $r['error'], 'still uploading') ? 'TOO_MANY_UPLOADS' : (str_contains((string) $r['error'], 'GB') ? 'VIDEO_TOO_LARGE' : 'UPLOAD_REFUSED');
        api_v1_error($code === 'TOO_MANY_UPLOADS' ? 409 : 422, $code, (string) $r['error']);
    }
    api_v1_send(201, ['upload' => ['id' => $r['id'], 'size' => (int) $b['size'], 'chunk_bytes' => (int) $r['chunk'], 'parallel_parts' => (int) $r['parallel'], 'expires_in' => MOMENT_CHUNK_TTL_HOURS * 3600]]);
}

/** The folder of one of your uploads, or 404. */
function api_pub_upload_dir(int $userId, string $id): string
{
    $dir = moment_chunk_dir($userId, $id);
    if ($dir === null) {
        api_v1_error(404, 'UPLOAD_NOT_FOUND', 'That upload has expired. Please start again.');
    }
    return $dir;
}

function api_pub_upload_payload(string $dir, string $id): array
{
    $meta = moment_chunk_meta($dir) ?: ['size' => null, 'received' => 0, 'parts' => []];
    $parts = is_array($meta['parts'] ?? null) ? $meta['parts'] : [];
    ksort($parts, SORT_NUMERIC);
    $list = [];
    foreach ($parts as $o => $l) {
        $list[] = ['offset' => (int) $o, 'length' => (int) $l];
    }
    $size = $meta['size'] === null ? null : (int) $meta['size'];
    return ['id' => $id, 'size' => $size, 'received' => (int) $meta['received'], 'parts' => $list, 'complete' => $size !== null && moment_chunk_complete($meta, $size), 'has_cover' => is_file($dir . '/poster'), 'chunk_bytes' => moment_chunk_bytes()];
}

/** GET /uploads/{uid}: what has arrived, so an interrupted upload can carry on from the right place. */
function api_pub_route_upload_show(array $p): array
{
    [$user] = api_pub_org('social.manage');
    $id = (string) $p['uid'];
    return ['upload' => api_pub_upload_payload(api_pub_upload_dir((int) $user['id'], $id), $id)];
}

/** Reads the request body (at most $max bytes) into a temp file. @return array{0:string,1:int}|null [path, length], or null when larger than $max */
function api_pub_body_to_file(int $max): ?array
{
    $in = fopen('php://input', 'rb');
    $path = tempnam(sys_get_temp_dir(), 'obp');
    $out = fopen($path, 'wb');
    $len = 0;
    while (!feof($in)) {
        $buf = fread($in, 65536);
        if ($buf === false || $buf === '') {
            break;
        }
        $len += strlen($buf);
        if ($len > $max) {
            fclose($in); fclose($out); @unlink($path);
            return null;
        }
        fwrite($out, $buf);
    }
    fclose($in);
    fclose($out);
    return [$path, $len];
}

/** PUT /uploads/{uid}/parts/{offset}: one piece as raw bytes. The same piece again (a retry) is accepted and not written twice. */
function api_pub_route_upload_part(array $p): array
{
    [$user] = api_pub_org('social.manage');
    $uid = (int) $user['id'];
    $id = (string) $p['uid'];
    api_pub_upload_dir($uid, $id);
    if (!ctype_digit((string) $p['offset'])) {
        api_v1_error(422, 'BAD_OFFSET', 'The offset must be a whole number of bytes.');
    }
    $n = api_v1_counter_hit('upload-part:' . $uid, 60);
    if ($n !== null && $n > API_PUB_PART_RATE) {
        api_v1_error(429, 'RATE_LIMITED', 'Sending pieces too fast. Please slow down.', ['Retry-After' => (string) api_v1_window_left(60)]);
    }
    $max = moment_chunk_bytes();
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $max) {
        api_v1_error(413, 'PART_TOO_LARGE', 'Send pieces of at most ' . $max . ' bytes.');
    }
    $body = api_pub_body_to_file($max);
    if ($body === null) {
        api_v1_error(413, 'PART_TOO_LARGE', 'Send pieces of at most ' . $max . ' bytes.');
    }
    [$tmp, $len] = $body;
    try {
        $r = moment_chunk_add($uid, $id, (int) $p['offset'], $tmp, $len, false);
    } finally {
        @unlink($tmp);
    }
    if (!$r['ok']) {
        $overlap = str_contains((string) $r['error'], 'overlaps');
        api_v1_error($overlap ? 409 : 422, $overlap ? 'PART_OVERLAPS' : 'PART_REFUSED', (string) $r['error']);
    }
    return ['received' => (int) $r['received']];
}

/** PUT /uploads/{uid}/cover: the picture shown before the video plays (a JPG, PNG or WEBP of at most 600 KB, up to 2000 px). */
function api_pub_route_upload_cover(array $p): array
{
    [$user] = api_pub_org('social.manage');
    $dir = api_pub_upload_dir((int) $user['id'], (string) $p['uid']);
    $body = api_pub_body_to_file(MOMENT_POSTER_MAX_BYTES);
    if ($body === null) {
        api_v1_error(413, 'COVER_TOO_LARGE', 'The cover picture can be up to ' . round(MOMENT_POSTER_MAX_BYTES / 1024) . ' KB.');
    }
    [$tmp, $len] = $body;
    $info = $len > 0 ? @getimagesize($tmp) : false;
    if ($info === false || !isset(MOMENT_IMAGE_EXTENSIONS[$info[2]]) || $info[0] > 2000 || $info[1] > 2000) {
        @unlink($tmp);
        api_v1_error(422, 'COVER_REFUSED', 'Use a JPG, PNG or WEBP picture of at most 2000 pixels.');
    }
    @unlink($dir . '/poster');
    rename($tmp, $dir . '/poster');
    return ['ok' => true];
}

/** POST /uploads/{uid}/finish {size}: closes an upload whose size was not known at the start. */
function api_pub_route_upload_finish(array $p): array
{
    [$user] = api_pub_org('social.manage');
    $id = (string) $p['uid'];
    $b = api_v1_body();
    $r = moment_chunk_finish((int) $user['id'], $id, (int) ($b['size'] ?? 0));
    if (!$r['ok']) {
        api_v1_error(409, 'UPLOAD_INCOMPLETE', (string) $r['error']);
    }
    return ['upload' => api_pub_upload_payload(api_pub_upload_dir((int) $user['id'], $id), $id)];
}

/** DELETE /uploads/{uid}: throws the pieces away. */
function api_pub_route_upload_cancel(array $p): array
{
    [$user] = api_pub_org('social.manage');
    $dir = moment_chunk_dir((int) $user['id'], (string) $p['uid']);
    if ($dir) {
        api_pub_upload_remove($dir);
    }
    return ['ok' => true];
}

function api_pub_upload_remove(string $dir): void
{
    @unlink($dir . '/poster');
    moment_chunk_remove($dir);
}

// ---------------------------------------------------------------------------------------------------- posting

/** The fields of a post request: JSON for a video, multipart for photos. */
function api_pub_fields(): array
{
    $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_starts_with($type, 'multipart/form-data')) {
        return $_POST;
    }
    return api_v1_body();
}

/** The post options the website's composer sends (comments, buy bar, sound). */
function api_pub_opts(array $b): array
{
    $opts = ['draft' => api_pub_bool($b['draft'] ?? null, false) && moments_draft_ready()];
    if (array_key_exists('buy_bar', $b)) {
        $opts['buy_bar'] = api_pub_bool($b['buy_bar'], false);
    }
    if (!empty($b['sound_id'])) {
        $opts['sound_id'] = (int) $b['sound_id'];
        $opts['sound_start'] = (float) ($b['sound_start'] ?? 0);
        $opts['sound_mix'] = (int) ($b['sound_mix'] ?? 70);
        $opts['slide_beats'] = (int) ($b['slide_beats'] ?? 2);
        $opts['slide_fx'] = strtoupper((string) ($b['slide_fx'] ?? 'ZOOM'));
    }
    return $opts;
}

/**
 * POST /organizer/posts (Idempotency-Key required).
 *   JSON  {event_id, upload_id, caption, duration, focus_x, fit, comments, buy_bar, draft, sound_id ...}  a video sent in pieces
 *   multipart  fields as above + photos[] (one photo, or 2-10 for a slideshow)
 * Comments are on unless "comments" is false. "draft": true keeps it hidden until POST /organizer/posts/{id}/publish.
 */
function api_pub_route_post_create(): never
{
    set_time_limit(120);
    [$user] = api_pub_org('social.manage');
    $uid = (int) $user['id'];
    $key = (string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $key)) {
        api_v1_error(422, 'IDEMPOTENCY_KEY_REQUIRED', 'The app must send an Idempotency-Key header (8-64 letters, digits, - or _) with every new post.');
    }
    $b = api_pub_fields();
    $photos = moment_normalize_files($_FILES['photos'] ?? null);
    $photos = array_values(array_filter($photos, static fn ($f) => ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE));
    $uploadId = (string) ($b['upload_id'] ?? '');
    if ($uploadId === '' && !$photos) {
        api_v1_error(422, 'MEDIA_REQUIRED', 'Send a finished video upload (upload_id) or photos.');
    }
    if ($uploadId !== '' && $photos) {
        api_v1_error(422, 'MEDIA_CONFLICT', 'Send either a video or photos, not both.');
    }
    $hashParts = [];
    foreach ($photos as $f) {
        $hashParts[] = is_file((string) $f['tmp_name']) ? hash_file('sha256', (string) $f['tmp_name']) : '';
    }
    $hash = hash('sha256', (string) json_encode([
        'event_id' => (int) ($b['event_id'] ?? 0), 'upload_id' => $uploadId, 'caption' => (string) ($b['caption'] ?? ''), 'draft' => $b['draft'] ?? null,
        'comments' => $b['comments'] ?? null, 'buy_bar' => $b['buy_bar'] ?? null, 'sound_id' => $b['sound_id'] ?? null, 'photos' => $hashParts,
    ]));
    api_orders_idem_claim($uid, $key, $hash);
    $created = false;
    register_shutdown_function(static function () use (&$created, $uid, $key) {
        if (!$created) {
            api_orders_idem_release($uid, $key);
        }
    });

    $event = api_pub_event($user, (int) ($b['event_id'] ?? 0));
    $opts = api_pub_opts($b);
    $duration = isset($b['duration']) && $b['duration'] !== '' ? max(0, (int) round((float) $b['duration'])) : null;
    $focus = (int) ($b['focus_x'] ?? 50);
    $fit = strtoupper((string) ($b['fit'] ?? '')) === 'FIT' ? 'FIT' : 'FILL';
    $caption = (string) ($b['caption'] ?? '');
    $dir = null;
    $isUpload = true;
    $media = [];
    $poster = null;
    if ($uploadId !== '') {
        api_pub_precheck($event, $user, $caption, $duration);
        $joined = moment_chunk_file($uid, $uploadId);
        if (!$joined['ok']) {
            $gone = str_contains((string) $joined['error'], 'expired');
            api_v1_error($gone ? 404 : 409, $gone ? 'UPLOAD_NOT_FOUND' : 'UPLOAD_INCOMPLETE', (string) $joined['error']);
        }
        $media = $joined['file'];
        $dir = $joined['dir'];
        $isUpload = false;
        if (is_file($dir . '/poster')) {
            $poster = ['name' => 'cover', 'tmp_name' => $dir . '/poster', 'size' => filesize($dir . '/poster'), 'error' => UPLOAD_ERR_OK];
        }
        $opts['photos'] = null;
    } else {
        $opts['photos'] = $_FILES['photos'];
        $media = [];
    }
    $r = create_moment($event, $user, $media, $poster, $caption, $focus, $fit, $duration, $isUpload, $opts);
    if ($dir !== null) {
        api_pub_upload_remove($dir);   // the video was moved out (or refused): the pieces are no longer needed
    }
    if (!$r['ok']) {
        api_pub_refuse($r, (int) $event['organizer_id']);
    }
    $created = true;
    // comments are on by default; a post made with comments off is set right away
    if (array_key_exists('comments', $b) && !api_pub_bool($b['comments'], true)) {
        db()->prepare('UPDATE event_posts SET comments_enabled = 0 WHERE id = ?')->execute([(int) $r['id']]);
    }
    $body = ['post' => api_pub_post_payload((int) $r['id'], $user)];
    api_orders_idem_finish($uid, $key, null, 201, $body);
}

/** PUT /organizer/posts/{id}: edit the caption, comments, picture position, buy bar or sound of a post or draft. */
function api_pub_route_post_update(array $p): array
{
    [$user] = api_pub_org('social.manage');
    $id = (int) $p['id'];
    api_pub_load_post($user, $id);
    $b = api_v1_body();
    $cur = api_pub_post_payload($id, $user);
    if (!$cur) {
        api_v1_error(404, 'POST_NOT_FOUND', 'Post not found.');
    }
    $opts = [];
    if (array_key_exists('buy_bar', $b)) {
        $opts['buy_bar'] = api_pub_bool($b['buy_bar'], false);
    }
    if (array_key_exists('sound_id', $b)) {
        $opts['sound_id'] = (int) $b['sound_id'];
        $opts['sound_start'] = (float) ($b['sound_start'] ?? 0);
        $opts['sound_mix'] = (int) ($b['sound_mix'] ?? 70);
        $opts['slide_beats'] = (int) ($b['slide_beats'] ?? 2);
        $opts['slide_fx'] = strtoupper((string) ($b['slide_fx'] ?? 'ZOOM'));
    }
    $r = update_moment(
        $user, $id,
        array_key_exists('caption', $b) ? (string) $b['caption'] : (string) $cur['caption'],
        array_key_exists('focus_x', $b) ? (int) $b['focus_x'] : (int) $cur['focus'],
        array_key_exists('fit', $b) ? (strtoupper((string) $b['fit']) === 'FIT' ? 'FIT' : 'FILL') : ($cur['fit'] === 'fit' ? 'FIT' : 'FILL'),
        array_key_exists('comments', $b) ? api_pub_bool($b['comments'], true) : (bool) $cur['commentsOn'],
        $opts
    );
    if (!$r['ok']) {
        api_pub_refuse($r);
    }
    return ['post' => api_pub_post_payload($id, $user)];
}

/** POST /organizer/posts/{id}/publish {caption?, comments?, buy_bar?, sound_id ...}: posts a draft (followers are told, once per 3 hours). */
function api_pub_route_post_publish(array $p): array
{
    [$user] = api_pub_org('social.manage');
    $id = (int) $p['id'];
    $b = api_v1_body();
    $draft = moments_draft_ready() ? get_moment_draft($id, $user) : null;
    if (!$draft) {
        api_v1_error(404, 'DRAFT_NOT_FOUND', 'Draft not found.');
    }
    $opts = ['comments' => api_pub_bool($b['comments'] ?? null, true)] + api_pub_opts($b);
    unset($opts['draft']);
    $r = finish_moment_draft($user, $id, array_key_exists('caption', $b) ? (string) $b['caption'] : (string) ($draft['caption'] ?? ''), $opts);
    if (!$r['ok']) {
        api_pub_refuse($r);
    }
    return ['post' => api_pub_post_payload($id, $user)];
}

/** DELETE /organizer/posts/{id}: a draft is discarded for good; a published post is removed (logged like any moderation). */
function api_pub_route_post_delete(array $p): array
{
    [$user] = api_pub_org('social.manage');
    $id = (int) $p['id'];
    if (moments_draft_ready() && get_moment_draft($id, $user)) {
        discard_moment_draft($user, $id);
        return ['ok' => true];
    }
    api_pub_load_post($user, $id);
    $r = delete_moment($user, $id);
    if (!$r['ok']) {
        api_pub_refuse($r);
    }
    return ['ok' => true];
}

/** GET /organizer/sounds: the sound library and your own sounds, to pick one for a post. */
function api_pub_route_sounds(): array
{
    [$user] = api_pub_org('social.view');
    if (!sounds_ready()) {
        return ['library' => [], 'mine' => []];
    }
    $abs = static function (array $s): array {
        $s = sound_public($s);
        $s['src'] = api_disc_url($s['src']);
        return $s;
    };
    return ['library' => array_map($abs, get_library_sounds()), 'mine' => array_map($abs, get_user_sounds((int) $user['id']))];
}

function api_publish_routes(): array
{
    return [
        ['GET', '/organizer/socials', fn () => api_pub_route_overview()],
        ['GET', '/organizer/socials/plan', fn () => api_pub_route_plan()],
        ['POST', '/organizer/socials/plan/trial', fn () => api_pub_route_trial()],
        ['POST', '/organizer/socials/plan/payments', fn () => api_pub_route_pay_start()],
        ['GET', '/organizer/socials/plan/payments/{id}', fn ($p) => api_pub_route_pay_status($p)],
        ['GET', '/organizer/posts', fn () => api_pub_route_posts()],
        ['POST', '/organizer/posts', fn () => api_pub_route_post_create()],
        ['PUT', '/organizer/posts/{id}', fn ($p) => api_pub_route_post_update($p)],
        ['POST', '/organizer/posts/{id}/publish', fn ($p) => api_pub_route_post_publish($p)],
        ['DELETE', '/organizer/posts/{id}', fn ($p) => api_pub_route_post_delete($p)],
        ['GET', '/organizer/sounds', fn () => api_pub_route_sounds()],
        ['POST', '/uploads', fn () => api_pub_route_upload_start()],
        ['GET', '/uploads/{uid}', fn ($p) => api_pub_route_upload_show($p)],
        ['PUT', '/uploads/{uid}/parts/{offset}', fn ($p) => api_pub_route_upload_part($p)],
        ['PUT', '/uploads/{uid}/cover', fn ($p) => api_pub_route_upload_cover($p)],
        ['POST', '/uploads/{uid}/finish', fn ($p) => api_pub_route_upload_finish($p)],
        ['DELETE', '/uploads/{uid}', fn ($p) => api_pub_route_upload_cancel($p)],
    ];
}
