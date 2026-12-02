<?php
declare(strict_types=1);

/**
 * Event Community — the social layer around an event.
 *
 * Everything here is enforced on the server; the pages only render what these
 * functions allow. Who may do what:
 *
 *   guest            read posts and comments, share
 *   logged-in user   follow, react, comment, post, report, block — a ticket is
 *                    NOT required; anyone with an account can take part
 *   ticket holder    same, plus the "Verified attendee" badge (derived from a
 *                    PAID order for this event, never stored or settable by the
 *                    client) so readers can tell buyers from everyone else
 *   organizer owner  all of the above for their own event + official
 *                    announcements, pin, comment controls, hide/delete anyone's
 *                    content on their event
 *   admin            everything, on every event
 *
 * Names shown publicly are "First L." — a ticket purchase never exposes a
 * full name or any contact detail.
 */

const REACTION_TYPES = [
    'LOVE' => "\u{2764}\u{FE0F}",
    'FIRE' => "\u{1F525}",
    'FUNNY' => "\u{1F602}",
    'EXCITED' => "\u{1F60D}",
    'APPLAUSE' => "\u{1F44F}",
    'PARTY' => "\u{1F389}",
    'WOW' => "\u{1F62E}",
];

const SOCIAL_PLATFORMS = [
    'INSTAGRAM' => ['label' => 'Instagram', 'short' => 'IG', 'hosts' => ['instagram.com']],
    'TIKTOK' => ['label' => 'TikTok', 'short' => 'TT', 'hosts' => ['tiktok.com']],
    'FACEBOOK' => ['label' => 'Facebook', 'short' => 'FB', 'hosts' => ['facebook.com', 'fb.com', 'fb.me']],
    'X' => ['label' => 'X', 'short' => 'X', 'hosts' => ['x.com', 'twitter.com']],
    'YOUTUBE' => ['label' => 'YouTube', 'short' => 'YT', 'hosts' => ['youtube.com', 'youtu.be']],
    'WHATSAPP' => ['label' => 'WhatsApp', 'short' => 'WA', 'hosts' => ['wa.me', 'whatsapp.com']],
    'WEBSITE' => ['label' => 'Website', 'short' => 'Web', 'hosts' => []],
];

const REPORT_REASONS = [
    'SPAM' => 'Spam',
    'HARASSMENT' => 'Harassment or bullying',
    'NUDITY' => 'Nudity or sexual content',
    'VIOLENCE' => 'Violence',
    'HATE' => 'Hate or abuse',
    'SCAM' => 'Scam or fraud',
    'COPYRIGHT' => 'Copyright',
    'OTHER' => 'Something else',
];

const POST_MAX_CHARS = 2000;
const COMMENT_MAX_CHARS = 1000;
const MAX_PINNED_POSTS = 2;
const POST_RATE_LIMIT = 5;        // posts per user per 10 minutes
const COMMENT_RATE_LIMIT = 10;    // comments per user per 5 minutes
const REPORT_RATE_LIMIT = 10;     // reports per user per hour
const FEED_PAGE_SIZE = 10;

/**
 * Accounts aren't email-verified, so anyone can register in seconds and spam is
 * almost always a link. People without a ticket may still post and comment freely,
 * but not include web links; ticket holders, the organizer and admins can. Set to
 * false to allow links for everyone.
 */
const COMMUNITY_BLOCK_LINKS_FOR_NON_BUYERS = true;

// =====================================================================
// Names, counts, permissions
// =====================================================================

/** "Amina Kato" -> "Amina K." — all the public ever sees of a person. */
function community_display_name(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $first = $parts[0] ?? 'Someone';
    if (count($parts) < 2) {
        return $first;
    }
    return $first . ' ' . mb_strtoupper(mb_substr(end($parts), 0, 1)) . '.';
}

function community_initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $a = mb_strtoupper(mb_substr($parts[0] ?? '?', 0, 1));
    $b = count($parts) > 1 ? mb_strtoupper(mb_substr(end($parts), 0, 1)) : '';
    return $a . $b;
}

function user_has_ticket_for_event(int $userId, int $eventId): bool
{
    $stmt = db()->prepare("SELECT 1 FROM orders WHERE user_id = ? AND event_id = ? AND status = 'PAID' LIMIT 1");
    $stmt->execute([$userId, $eventId]);
    return (bool) $stmt->fetchColumn();
}

function is_event_owner(?array $user, array $event): bool
{
    return $user !== null && (int) $user['id'] === (int) $event['organizer_id'];
}

/**
 * The organizer, an admin, or an active team member whose role carries
 * social.manage (Event Manager, Marketing Manager) for THIS event's organizer.
 */
function can_moderate_event(?array $user, array $event): bool
{
    if ($user === null) {
        return false;
    }
    if (is_event_owner($user, $event) || $user['role'] === 'ADMIN') {
        return true;
    }
    static $contexts = [];
    $uid = (int) $user['id'];
    if (!array_key_exists($uid, $contexts)) {
        $contexts[$uid] = resolve_organizer_context($user);
    }
    $ctx = $contexts[$uid];
    return $ctx !== null && (int) $ctx['organizer_id'] === (int) $event['organizer_id'] && organizer_can($ctx, 'social.manage');
}

/**
 * Anyone logged in may post on a published event — a ticket is not required.
 * (Suspended accounts never get here: current_user() treats them as logged out.)
 * What a ticket buys is the Verified attendee badge, not the right to speak.
 */
function can_post_to_event(?array $user, array $event): bool
{
    return $user !== null && ($event['status'] ?? '') === 'PUBLISHED';
}

/** @return array{going:int, following:int, reactions:int, comments:int, posts:int} real counts only */
function get_event_social_counts(int $eventId): array
{
    $stmt = db()->prepare("
        SELECT
          (SELECT COUNT(DISTINCT user_id) FROM orders WHERE event_id = :e1 AND status = 'PAID') AS going,
          (SELECT COUNT(*) FROM event_follows WHERE event_id = :e2) AS following,
          (SELECT COUNT(*) FROM post_reactions r JOIN event_posts p ON p.id = r.post_id
              WHERE p.event_id = :e3 AND p.status = 'PUBLISHED') AS reactions,
          (SELECT COUNT(*) FROM post_comments c JOIN event_posts p ON p.id = c.post_id
              WHERE p.event_id = :e4 AND p.status = 'PUBLISHED' AND c.status = 'PUBLISHED') AS comments,
          (SELECT COUNT(*) FROM event_posts WHERE event_id = :e5 AND status = 'PUBLISHED' AND post_type <> 'MOMENT') AS posts
    ");
    $stmt->execute([':e1' => $eventId, ':e2' => $eventId, ':e3' => $eventId, ':e4' => $eventId, ':e5' => $eventId]);
    $row = $stmt->fetch();
    return array_map('intval', $row);
}

// =====================================================================
// Organizer social links
// =====================================================================

/**
 * Turns whatever an organizer typed into a safe https URL for that platform.
 * Only https is ever stored — javascript:, data:, ftp:, http:// (upgraded),
 * credentials in the URL, odd ports and look-alike hosts are all refused.
 *
 * @return array{0: ?string, 1: ?string} [normalized url, error message]
 */
function normalize_social_url(string $platform, string $input): array
{
    $input = trim($input);
    if ($input === '') {
        return [null, null];
    }
    if (!isset(SOCIAL_PLATFORMS[$platform])) {
        return [null, 'Unknown platform.'];
    }
    $label = SOCIAL_PLATFORMS[$platform]['label'];
    if (mb_strlen($input) > 300 || preg_match('/[\x00-\x20\x7F]/', $input)) {
        return [null, "$label: that link isn't valid."];
    }

    // WhatsApp: a phone number becomes a wa.me link.
    if ($platform === 'WHATSAPP' && preg_match('/^\+?[0-9()\-]{7,20}$/', $input)) {
        $digits = preg_replace('/\D/', '', $input);
        if (str_starts_with($digits, '0')) {
            $digits = '256' . substr($digits, 1);
        }
        return ['https://wa.me/' . $digits, null];
    }

    // Allow "instagram.com/name" without a scheme, but nothing with another scheme.
    if (preg_match('~^http://~i', $input)) {
        $input = 'https://' . substr($input, 7);
    } elseif (!preg_match('~^https://~i', $input)) {
        if (preg_match('~^[a-z][a-z0-9+.\-]*:~i', $input)) {
            return [null, "$label: only https:// links are accepted."];
        }
        $input = 'https://' . $input;
    }

    $parts = parse_url($input);
    if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
        return [null, "$label: that link isn't valid."];
    }
    if (isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
        return [null, "$label: that link isn't valid."];
    }
    $host = strtolower($parts['host']);
    if (!preg_match('/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+$/', $host) || filter_var($host, FILTER_VALIDATE_IP)) {
        return [null, "$label: that link isn't valid."];
    }

    $allowed = SOCIAL_PLATFORMS[$platform]['hosts'];
    if ($allowed) {
        $ok = false;
        foreach ($allowed as $h) {
            if ($host === $h || str_ends_with($host, '.' . $h)) {
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            return [null, "$label: that doesn't look like a $label link."];
        }
    }

    $url = 'https://' . $host . ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    return [mb_strlen($url) > 500 ? null : $url, mb_strlen($url) > 500 ? "$label: that link is too long." : null];
}

/** @return list<array{platform:string,label:string,short:string,url:string,is_enabled:bool}> in a fixed platform order */
function get_organizer_social_links(int $organizerUserId, bool $enabledOnly = true): array
{
    $stmt = db()->prepare('SELECT platform, url, is_enabled FROM organizer_social_links WHERE organizer_user_id = ?');
    $stmt->execute([$organizerUserId]);
    $byPlatform = [];
    foreach ($stmt->fetchAll() as $row) {
        $byPlatform[$row['platform']] = $row;
    }
    $out = [];
    foreach (SOCIAL_PLATFORMS as $key => $meta) {
        if (!isset($byPlatform[$key])) {
            continue;
        }
        $enabled = (int) $byPlatform[$key]['is_enabled'] === 1;
        if ($enabledOnly && !$enabled) {
            continue;
        }
        $out[] = ['platform' => $key, 'label' => $meta['label'], 'short' => $meta['short'], 'url' => $byPlatform[$key]['url'], 'is_enabled' => $enabled];
    }
    return $out;
}

/**
 * @param array<string, array{url?: string, enabled?: mixed}> $input keyed by platform
 * @return list<string> error messages; nothing is saved unless the list is empty
 */
function save_organizer_social_links(int $organizerUserId, array $input): array
{
    $errors = [];
    $clean = [];
    foreach (SOCIAL_PLATFORMS as $key => $meta) {
        $row = $input[$key] ?? [];
        [$url, $err] = normalize_social_url($key, (string) ($row['url'] ?? ''));
        if ($err) {
            $errors[] = $err;
        }
        $clean[$key] = [$url, !empty($row['enabled'])];
    }
    if ($errors) {
        return $errors;
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        foreach ($clean as $key => [$url, $enabled]) {
            if ($url === null) {
                $pdo->prepare('DELETE FROM organizer_social_links WHERE organizer_user_id = ? AND platform = ?')->execute([$organizerUserId, $key]);
                continue;
            }
            $pdo->prepare('
                INSERT INTO organizer_social_links (organizer_user_id, platform, url, is_enabled) VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE url = VALUES(url), is_enabled = VALUES(is_enabled)
            ')->execute([$organizerUserId, $key, $url, $enabled ? 1 : 0]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return [];
}

// =====================================================================
// Follows
// =====================================================================

function is_following_event(int $eventId, ?int $userId): bool
{
    if (!$userId) {
        return false;
    }
    $stmt = db()->prepare('SELECT 1 FROM event_follows WHERE event_id = ? AND user_id = ?');
    $stmt->execute([$eventId, $userId]);
    return (bool) $stmt->fetchColumn();
}

/** @return array{ok:bool, following?:bool, followers?:int, error?:string} */
function set_event_follow(int $eventId, int $userId, bool $follow): array
{
    $stmt = db()->prepare("SELECT id FROM events WHERE id = ? AND status = 'PUBLISHED'");
    $stmt->execute([$eventId]);
    if (!$stmt->fetchColumn()) {
        return ['ok' => false, 'error' => 'This event is not available.'];
    }
    if ($follow) {
        db()->prepare('INSERT IGNORE INTO event_follows (event_id, user_id) VALUES (?, ?)')->execute([$eventId, $userId]);
    } else {
        db()->prepare('DELETE FROM event_follows WHERE event_id = ? AND user_id = ?')->execute([$eventId, $userId]);
    }
    $count = db()->prepare('SELECT COUNT(*) FROM event_follows WHERE event_id = ?');
    $count->execute([$eventId]);
    return ['ok' => true, 'following' => $follow, 'followers' => (int) $count->fetchColumn()];
}

function is_following_organizer(int $organizerUserId, ?int $userId): bool
{
    if (!$userId) {
        return false;
    }
    $stmt = db()->prepare('SELECT 1 FROM organizer_follows WHERE organizer_user_id = ? AND user_id = ?');
    $stmt->execute([$organizerUserId, $userId]);
    return (bool) $stmt->fetchColumn();
}

function count_organizer_followers(int $organizerUserId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM organizer_follows WHERE organizer_user_id = ?');
    $stmt->execute([$organizerUserId]);
    return (int) $stmt->fetchColumn();
}

/** @return array{ok:bool, following?:bool, followers?:int, error?:string} */
function set_organizer_follow(int $organizerUserId, int $userId, bool $follow): array
{
    if ($organizerUserId === $userId) {
        return ['ok' => false, 'error' => "You can't follow yourself."];
    }
    $stmt = db()->prepare("SELECT 1 FROM organizer_profiles WHERE user_id = ?");
    $stmt->execute([$organizerUserId]);
    if (!$stmt->fetchColumn()) {
        return ['ok' => false, 'error' => 'This organizer is not available.'];
    }
    if ($follow) {
        $ins = db()->prepare('INSERT IGNORE INTO organizer_follows (organizer_user_id, user_id) VALUES (?, ?)');
        $ins->execute([$organizerUserId, $userId]);
        if ($ins->rowCount() > 0) {
            community_notify($organizerUserId, $userId, 'follow', community_user_name($userId) . ' started following you', null, '/u.php?id=' . $userId, true);
        }
    } else {
        db()->prepare('DELETE FROM organizer_follows WHERE organizer_user_id = ? AND user_id = ?')->execute([$organizerUserId, $userId]);
    }
    return ['ok' => true, 'following' => $follow, 'followers' => count_organizer_followers($organizerUserId)];
}

// =====================================================================
// Blocks
// =====================================================================

function set_user_block(int $blockerId, int $blockedId, bool $block): bool
{
    if ($blockerId === $blockedId) {
        return false;
    }
    if ($block) {
        db()->prepare('INSERT IGNORE INTO user_blocks (blocker_id, blocked_id) VALUES (?, ?)')->execute([$blockerId, $blockedId]);
    } else {
        db()->prepare('DELETE FROM user_blocks WHERE blocker_id = ? AND blocked_id = ?')->execute([$blockerId, $blockedId]);
    }
    return true;
}

/** SQL fragment: hides content authored by someone the viewer blocked, or who blocked the viewer. */
function community_block_filter(string $authorColumn): string
{
    return "NOT EXISTS (SELECT 1 FROM user_blocks ub
        WHERE (ub.blocker_id = :viewer_b1 AND ub.blocked_id = $authorColumn)
           OR (ub.blocked_id = :viewer_b2 AND ub.blocker_id = $authorColumn))";
}

// =====================================================================
// Posts
// =====================================================================

/** True if the text contains something that works as a link (a URL, www., a bare domain, or a chat-invite link). */
function community_contains_link(string $text): bool
{
    return (bool) preg_match('~(https?://|www\.|\b(?:wa\.me|t\.me|bit\.ly)\b|\b[a-z0-9-]{2,}\.(?:com|net|org|io|co|ug|site|info|xyz|me|ly|link|click|top|shop|online|app)\b)~i', $text);
}

/** Whether this person's text must be link-free: no ticket and not the organizer/admin. */
function community_links_blocked_for(array $user, array $event): bool
{
    return COMMUNITY_BLOCK_LINKS_FOR_NON_BUYERS
        && !can_moderate_event($user, $event)
        && !user_has_ticket_for_event((int) $user['id'], (int) $event['id']);
}

const COMMUNITY_LINK_MESSAGE = 'Links can be shared by ticket holders and the organizer. Please remove the link and try again.';

/** Strips control characters and runaway blank lines; returns trimmed text. */
function community_clean_text(string $text): string
{
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
    $text = str_replace("\r\n", "\n", $text);
    $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? '';
    return trim($text);
}

function community_rate_limited(string $table, string $userColumn, int $userId, int $max, int $seconds): bool
{
    // $table / $userColumn are internal constants, never user input.
    $stmt = db()->prepare("SELECT COUNT(*) FROM $table WHERE $userColumn = ? AND created_at >= (NOW() - INTERVAL $seconds SECOND)");
    $stmt->execute([$userId]);
    return (int) $stmt->fetchColumn() >= $max;
}

/**
 * @return array{ok:bool, id?:int, error?:string}
 */
function create_event_post(array $event, array $user, string $type, string $body, ?string $imagePath = null, bool $pin = false, bool $commentsEnabled = true): array
{
    $type = in_array($type, ['TEXT', 'IMAGE', 'ORGANIZER_UPDATE'], true) ? $type : 'TEXT';
    if (!can_post_to_event($user, $event)) {
        return ['ok' => false, 'error' => 'You need to be logged in to post here.'];
    }
    $isOfficial = $type === 'ORGANIZER_UPDATE';
    if ($isOfficial && !can_moderate_event($user, $event)) {
        return ['ok' => false, 'error' => 'Only the organizer can post official updates.'];
    }

    $body = community_clean_text($body);
    if ($body === '' && !$imagePath) {
        return ['ok' => false, 'error' => 'Write something first.'];
    }
    if (mb_strlen($body) > POST_MAX_CHARS) {
        return ['ok' => false, 'error' => 'That post is too long (limit ' . POST_MAX_CHARS . ' characters).'];
    }
    if (community_contains_link($body) && community_links_blocked_for($user, $event)) {
        return ['ok' => false, 'error' => COMMUNITY_LINK_MESSAGE];
    }
    if ($imagePath && $type === 'TEXT') {
        $type = 'IMAGE';
    }
    $recentPosts = db()->prepare("SELECT COUNT(*) FROM event_posts WHERE author_id = ? AND post_type <> 'MOMENT' AND created_at >= (NOW() - INTERVAL 600 SECOND)");
    $recentPosts->execute([(int) $user['id']]);
    if ((int) $recentPosts->fetchColumn() >= POST_RATE_LIMIT) { // moments have their own limit
        return ['ok' => false, 'error' => "You're posting too quickly. Please wait a few minutes."];
    }

    $pin = $pin && $isOfficial;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($pin) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM event_posts WHERE event_id = ? AND is_pinned = 1 AND status = 'PUBLISHED' FOR UPDATE");
            $stmt->execute([(int) $event['id']]);
            if ((int) $stmt->fetchColumn() >= MAX_PINNED_POSTS) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'You can pin up to ' . MAX_PINNED_POSTS . ' posts. Unpin one first.'];
            }
        }
        $pdo->prepare('INSERT INTO event_posts (event_id, author_id, post_type, body, image_path, is_pinned, comments_enabled) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([(int) $event['id'], (int) $user['id'], $type, $body !== '' ? $body : null, $imagePath, $pin ? 1 : 0, $commentsEnabled ? 1 : 0]);
        $postId = (int) $pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    if ($isOfficial) {
        try {
            notify_event_followers_of_update($event, $body);
        } catch (Throwable $e) {
            error_log('[community] follower notification failed: ' . $e->getMessage());
        }
    }
    return ['ok' => true, 'id' => $postId];
}

/**
 * Tells followers about an official update — at most one such notification
 * per event every 3 hours, so a burst of announcements never spams anyone.
 */
function notify_event_followers_of_update(array $event, string $body): void
{
    $link = '/event.php?slug=' . urlencode($event['slug']) . '#community';
    $recent = db()->prepare("SELECT 1 FROM notifications WHERE type = 'event_update' AND link = ? AND created_at >= (NOW() - INTERVAL 3 HOUR) LIMIT 1");
    $recent->execute([$link]);
    if ($recent->fetchColumn()) {
        return;
    }
    $title = 'New update: ' . mb_substr((string) $event['title'], 0, 120);
    $snippet = mb_substr(preg_replace('/\s+/', ' ', $body) ?? '', 0, 200);
    db()->prepare("
        INSERT INTO notifications (user_id, type, title, body, link)
        SELECT f.user_id, 'event_update', ?, ?, ?
        FROM event_follows f WHERE f.event_id = ? AND f.user_id <> ?
        LIMIT 5000
    ")->execute([$title, $snippet, $link, (int) $event['id'], (int) $event['organizer_id']]);
    if (function_exists('push_enqueue_followers')) {
        push_enqueue_followers((int) $event['id'], (int) $event['organizer_id'], 'social', $title, $snippet, push_route($link), 'upd:' . (int) $event['id'] . ':' . date('YmdH'));
    }
}

/**
 * One page of an event's feed. First page (no $beforeId): pinned posts, then newest.
 * Later pages: older unpinned posts only. Counts and the viewer's own reaction
 * arrive in the same query, and reaction breakdowns in one more — no per-post queries.
 *
 * @return list<array<string,mixed>>
 */
function get_event_feed(int $eventId, ?int $viewerId, int $limit = FEED_PAGE_SIZE, ?int $beforeId = null): array
{
    $limit = max(1, min(30, $limit));
    $viewer = $viewerId ?? 0;
    $paging = $beforeId ? 'AND p.is_pinned = 0 AND p.id < :before' : '';
    $sql = "
        SELECT p.id, p.event_id, p.author_id, p.post_type, p.body, p.image_path, p.is_pinned, p.comments_enabled, p.created_at,
               u.name AS author_name,
               (e.organizer_id = p.author_id) AS is_organizer,
               EXISTS(SELECT 1 FROM orders o WHERE o.user_id = p.author_id AND o.event_id = p.event_id AND o.status = 'PAID') AS is_verified_attendee,
               (SELECT COUNT(*) FROM post_reactions r WHERE r.post_id = p.id) AS reaction_count,
               (SELECT COUNT(*) FROM post_comments c WHERE c.post_id = p.id AND c.status = 'PUBLISHED') AS comment_count,
               (SELECT r.reaction FROM post_reactions r WHERE r.post_id = p.id AND r.user_id = :viewer) AS my_reaction
        FROM event_posts p
        JOIN users u ON u.id = p.author_id
        JOIN events e ON e.id = p.event_id
        WHERE p.event_id = :event AND p.status = 'PUBLISHED' AND p.post_type <> 'MOMENT' AND u.account_status = 'ACTIVE'
          AND " . community_block_filter('p.author_id') . "
          $paging
        ORDER BY p.is_pinned DESC, p.id DESC
        LIMIT $limit";
    $stmt = db()->prepare($sql);
    $stmt->bindValue(':viewer', $viewer, PDO::PARAM_INT);
    $stmt->bindValue(':viewer_b1', $viewer, PDO::PARAM_INT);
    $stmt->bindValue(':viewer_b2', $viewer, PDO::PARAM_INT);
    $stmt->bindValue(':event', $eventId, PDO::PARAM_INT);
    if ($beforeId) {
        $stmt->bindValue(':before', $beforeId, PDO::PARAM_INT);
    }
    $stmt->execute();
    $posts = $stmt->fetchAll();

    if ($posts) {
        $ids = array_map(static fn ($p) => (int) $p['id'], $posts);
        $in = implode(',', $ids); // integers only, cast above
        $breakdown = [];
        foreach (db()->query("SELECT post_id, reaction, COUNT(*) AS n FROM post_reactions WHERE post_id IN ($in) GROUP BY post_id, reaction ORDER BY n DESC")->fetchAll() as $r) {
            $breakdown[(int) $r['post_id']][$r['reaction']] = (int) $r['n'];
        }
        foreach ($posts as &$p) {
            $p['reactions'] = array_slice($breakdown[(int) $p['id']] ?? [], 0, 3, true);
        }
        unset($p);
    }
    return $posts;
}

function get_post(int $postId): ?array
{
    $stmt = db()->prepare("
        SELECT p.*, e.organizer_id AS event_organizer_id, e.slug AS event_slug, e.title AS event_title, e.status AS event_status
        FROM event_posts p JOIN events e ON e.id = p.event_id WHERE p.id = ?
    ");
    $stmt->execute([$postId]);
    return $stmt->fetch() ?: null;
}

function get_event_for_post(array $post): array
{
    return ['id' => (int) $post['event_id'], 'organizer_id' => (int) $post['event_organizer_id'], 'slug' => $post['event_slug'], 'title' => $post['event_title'], 'status' => $post['event_status']];
}

function set_post_pinned(array $user, int $postId, bool $pin): array
{
    $post = get_post($postId);
    if (!$post || $post['status'] !== 'PUBLISHED') {
        return ['ok' => false, 'error' => 'Post not found.'];
    }
    $event = get_event_for_post($post);
    if (!can_moderate_event($user, $event)) {
        return ['ok' => false, 'error' => "You can't change this post."];
    }
    if ($pin) {
        $stmt = db()->prepare("SELECT COUNT(*) FROM event_posts WHERE event_id = ? AND is_pinned = 1 AND status = 'PUBLISHED' AND id <> ?");
        $stmt->execute([$event['id'], $postId]);
        if ((int) $stmt->fetchColumn() >= MAX_PINNED_POSTS) {
            return ['ok' => false, 'error' => 'You can pin up to ' . MAX_PINNED_POSTS . ' posts. Unpin one first.'];
        }
    }
    db()->prepare('UPDATE event_posts SET is_pinned = ? WHERE id = ?')->execute([$pin ? 1 : 0, $postId]);
    return ['ok' => true];
}

function set_post_comments_enabled(array $user, int $postId, bool $enabled): array
{
    $post = get_post($postId);
    if (!$post || !can_moderate_event($user, get_event_for_post($post))) {
        return ['ok' => false, 'error' => "You can't change this post."];
    }
    db()->prepare('UPDATE event_posts SET comments_enabled = ? WHERE id = ?')->execute([$enabled ? 1 : 0, $postId]);
    return ['ok' => true];
}

// =====================================================================
// Saved videos (the Save button in the feed; migration 032)
// =====================================================================

/** True once migration 032 (post_saves) has run. */
function post_saves_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) db()->query("SHOW TABLES LIKE 'post_saves'")->fetch();
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/** Save or un-save a published post for this person. @return array{ok:bool, error?:string, saved?:bool} */
function set_post_save(int $postId, int $userId, bool $save): array
{
    if (!post_saves_ready()) {
        return ['ok' => false, 'error' => 'Saving is not available yet.'];
    }
    $post = get_post($postId);
    if (!$post || $post['status'] !== 'PUBLISHED') {
        return ['ok' => false, 'error' => 'Post not found.'];
    }
    if ($save) {
        db()->prepare('INSERT IGNORE INTO post_saves (post_id, user_id) VALUES (?, ?)')->execute([$postId, $userId]);
    } else {
        db()->prepare('DELETE FROM post_saves WHERE post_id = ? AND user_id = ?')->execute([$postId, $userId]);
    }
    $n = db()->prepare('SELECT COUNT(*) FROM post_saves WHERE post_id = ?');
    $n->execute([$postId]);
    return ['ok' => true, 'saved' => $save, 'count' => (int) $n->fetchColumn()];
}

// =====================================================================
// Boost (our "repost", migration 033): anyone except the video's own organizer can push it to more people
// =====================================================================

/** True once migration 033 (post_boosts) has run. */
function post_boosts_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) db()->query("SHOW TABLES LIKE 'post_boosts'")->fetch();
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * The videos someone boosted, newest boost first (the Boosts tab on profiles, 11/18). Boosts are public, like
 * reposts: only published, non-draft videos of published events are listed.
 */
function user_boosted_videos(int $userId, int $limit = 30): array
{
    if (!post_boosts_ready() || !function_exists('moment_select_sql')) {
        return [];
    }
    return profile_video_list('post_boosts', $userId, $limit);
}

/**
 * Videos a person boosted, saved or liked ($table = post_boosts | post_saves | post_reactions), newest first.
 * moment_select_sql() already keeps only published, non-draft videos and uses the named :viewer parameter, so
 * everything here is named too (PDO refuses a mix of named and ? placeholders).
 */
function profile_video_list(string $table, int $userId, int $limit = 30): array
{
    if (!in_array($table, ['post_boosts', 'post_saves', 'post_reactions'], true) || !function_exists('moment_select_sql')) {
        return [];
    }
    try {
        $st = db()->prepare('SELECT x.* FROM (' . moment_select_sql() . ') x
            JOIN ' . $table . ' t ON t.post_id = x.id AND t.user_id = :uid
            JOIN events e ON e.id = x.event_id AND e.status = \'PUBLISHED\'
            ORDER BY t.created_at DESC LIMIT ' . max(1, min(60, $limit)));
        $st->bindValue(':viewer', $userId, PDO::PARAM_INT);
        $st->bindValue(':uid', $userId, PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll();
    } catch (Throwable $e) {
        error_log('[community] boosted videos: ' . $e->getMessage());
        return [];
    }
}

/** Boost or un-boost a published post. @return array{ok:bool, error?:string, boosted?:bool, boost_count?:int} */
function set_post_boost(int $postId, int $userId, bool $boost): array
{
    if (!post_boosts_ready()) {
        return ['ok' => false, 'error' => 'Boosting is not available yet.'];
    }
    $post = get_post($postId);
    if (!$post || $post['status'] !== 'PUBLISHED') {
        return ['ok' => false, 'error' => 'Post not found.'];
    }
    $event = get_event_for_post($post);
    if ((int) $post['author_id'] === $userId || (int) ($event['organizer_id'] ?? 0) === $userId) {
        return ['ok' => false, 'error' => 'You cannot boost your own video.'];
    }
    if ($boost) {
        $ins = db()->prepare('INSERT IGNORE INTO post_boosts (post_id, user_id) VALUES (?, ?)');
        $ins->execute([$postId, $userId]);
        // tell the organizer once, the first time this person boosts it
        if ($ins->rowCount() > 0 && !empty($event['organizer_id'])) {
            community_notify((int) $event['organizer_id'], $userId, 'boost', community_user_name($userId) . ' boosted your video',
                (string) ($event['title'] ?? ''), '/socials.php?v=' . $postId, true);
        }
    } else {
        db()->prepare('DELETE FROM post_boosts WHERE post_id = ? AND user_id = ?')->execute([$postId, $userId]);
    }
    $count = db()->prepare('SELECT COUNT(*) FROM post_boosts WHERE post_id = ?');
    $count->execute([$postId]);
    return ['ok' => true, 'boosted' => $boost, 'boost_count' => (int) $count->fetchColumn()];
}

// =====================================================================
// Social notifications (Phase 3, 11/18): likes, comment likes, follows, comments, replies, boosts
// =====================================================================

/** Where a post lives: organizer videos (Moments) open in the home feed, other posts on their event page. */
function community_post_link(array $post, ?int $commentId = null): string
{
    if (($post['post_type'] ?? '') === 'MOMENT') {
        // the same link the Share button gives; with a comment it opens the comments on that video and shows that comment (like Instagram or TikTok)
        return '/socials.php?v=' . (int) $post['id'] . ($commentId ? '&c=' . (int) $commentId : '');
    }
    return '/event.php?slug=' . urlencode((string) ($post['event_slug'] ?? '')) . ($commentId ? '#comment-' . $commentId : '#post-' . (int) $post['id']);
}

/**
 * Where tapping a notification should go. New notifications already carry the exact place; this also repairs older ones:
 *  - someone followed you: their profile (older ones pointed at your own followers page);
 *  - a comment, reply or comment like on a video: that video with that comment shown (the comment is found again from who wrote it and what it said).
 * Always a path on this site.
 */
function notification_target(array $n): string
{
    $link = (string) ($n['link'] ?? '');
    $type = (string) ($n['type'] ?? '');
    $actor = (int) ($n['actor_id'] ?? 0);
    $safe = static fn (string $l): bool => $l !== '' && $l[0] === '/' && !str_starts_with($l, '//') && !str_contains($l, '\\');
    if ($type === 'follow' && $actor > 0 && ($link === '' || $link === '/org-social.php' || $link === '/me.php')) {
        $p = function_exists('social_person') ? social_person($actor) : null;
        return $p && !empty($p['url']) && $safe((string) $p['url']) ? (string) $p['url'] : '/u.php?id=' . $actor;
    }
    if (in_array($type, ['post_comment', 'comment_reply', 'comment_like'], true) && $actor > 0 && preg_match('#^/socials\.php\?v=(\d+)$#', $link, $m)) {
        $body = trim(html_entity_decode((string) ($n['body'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($body !== '') {
            try {
                // a like on your comment: the comment is yours; a comment or reply: it is the actor's
                $author = $type === 'comment_like' ? (int) ($n['user_id'] ?? 0) : $actor;
                $st = db()->prepare('SELECT id FROM post_comments WHERE post_id = ? AND user_id = ? AND body LIKE ? ORDER BY id DESC LIMIT 1');
                $st->execute([(int) $m[1], $author, addcslashes($body, '%_\\') . '%']);
                if (($cid = (int) $st->fetchColumn()) > 0) {
                    return $link . '&c=' . $cid;
                }
            } catch (Throwable $e) {
                error_log('[notifications] could not find the comment again: ' . $e->getMessage());
            }
        }
    }
    return $safe($link) ? $link : '';
}

function community_user_name(int $userId): string
{
    $s = db()->prepare('SELECT name FROM users WHERE id = ?');
    $s->execute([$userId]);
    return community_display_name((string) $s->fetchColumn());
}

/**
 * Tell someone what another person did. Never tells people about themselves. With $once, the same
 * person doing the same thing to the same item again within a week (like, unlike, like) is not repeated.
 */
function community_notify(int $toUserId, int $actorId, string $type, string $title, ?string $body, string $link, bool $once = false): void
{
    if ($toUserId <= 0 || $toUserId === $actorId || !function_exists('create_notification')) {
        return;
    }
    try {
        if ($once) {
            // the same person (by id once migration 034 is in; by name before that) doing the same thing again
            $byWho = function_exists('notifications_have_actor') && notifications_have_actor() ? 'actor_id = ?' : 'title = ?';
            $dup = db()->prepare('SELECT 1 FROM notifications WHERE user_id = ? AND type = ? AND ' . $byWho . ' AND link = ? AND created_at > (NOW() - INTERVAL 7 DAY) LIMIT 1');
            $dup->execute([$toUserId, $type, $byWho === 'actor_id = ?' ? $actorId : $title, $link]);
            if ($dup->fetchColumn()) {
                return;
            }
        }
        create_notification($toUserId, $type, $title, $body, $link, $actorId);
    } catch (Throwable $e) {
        error_log('[community] ' . $type . ' notification failed: ' . $e->getMessage());
    }
}

// =====================================================================
// Reactions
// =====================================================================

/** Set (or with null, clear) the user's one reaction on a post. @return array{ok:bool, error?:string, reaction_count?:int, my_reaction?:?string} */
function set_post_reaction(int $postId, int $userId, ?string $reaction): array
{
    if ($reaction !== null && !isset(REACTION_TYPES[$reaction])) {
        return ['ok' => false, 'error' => 'Unknown reaction.'];
    }
    $post = get_post($postId);
    if (!$post || $post['status'] !== 'PUBLISHED') {
        return ['ok' => false, 'error' => 'Post not found.'];
    }
    if ($reaction === null) {
        db()->prepare('DELETE FROM post_reactions WHERE post_id = ? AND user_id = ?')->execute([$postId, $userId]);
    } else {
        $ins = db()->prepare('INSERT INTO post_reactions (post_id, user_id, reaction) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE reaction = VALUES(reaction)');
        $ins->execute([$postId, $userId, $reaction]);
        if ($ins->rowCount() === 1) {   // a new like (1), not a changed reaction (2) or the same again (0)
            $isMoment = ($post['post_type'] ?? '') === 'MOMENT';
            community_notify((int) $post['author_id'], $userId, 'like',
                community_user_name($userId) . ' liked your ' . ($isMoment ? 'video' : 'post'),
                (string) ($post['event_title'] ?? ''), community_post_link($post), true);
        }
    }
    $count = db()->prepare('SELECT COUNT(*) FROM post_reactions WHERE post_id = ?');
    $count->execute([$postId]);
    return ['ok' => true, 'reaction_count' => (int) $count->fetchColumn(), 'my_reaction' => $reaction, 'breakdown' => post_reaction_breakdown($postId)];
}

/** Top three reactions on a post, most used first. @return array<string,int> */
function post_reaction_breakdown(int $postId): array
{
    $stmt = db()->prepare('SELECT reaction, COUNT(*) AS n FROM post_reactions WHERE post_id = ? GROUP BY reaction ORDER BY n DESC LIMIT 3');
    $stmt->execute([$postId]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[$r['reaction']] = (int) $r['n'];
    }
    return $out;
}

function set_comment_reaction(int $commentId, int $userId, ?string $reaction): array
{
    if ($reaction !== null && !isset(REACTION_TYPES[$reaction])) {
        return ['ok' => false, 'error' => 'Unknown reaction.'];
    }
    $stmt = db()->prepare("SELECT c.id, c.user_id, c.body, c.post_id FROM post_comments c JOIN event_posts p ON p.id = c.post_id WHERE c.id = ? AND c.status = 'PUBLISHED' AND p.status = 'PUBLISHED'");
    $stmt->execute([$commentId]);
    $cm = $stmt->fetch();
    if (!$cm) {
        return ['ok' => false, 'error' => 'Comment not found.'];
    }
    if ($reaction === null) {
        db()->prepare('DELETE FROM comment_reactions WHERE comment_id = ? AND user_id = ?')->execute([$commentId, $userId]);
    } else {
        $ins = db()->prepare('INSERT INTO comment_reactions (comment_id, user_id, reaction) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE reaction = VALUES(reaction)');
        $ins->execute([$commentId, $userId, $reaction]);
        if ($ins->rowCount() === 1 && ($cpost = get_post((int) $cm['post_id']))) {
            community_notify((int) $cm['user_id'], $userId, 'comment_like',
                community_user_name($userId) . ' liked your comment', mb_substr((string) $cm['body'], 0, 150),
                community_post_link($cpost, $commentId), true);
        }
    }
    $count = db()->prepare('SELECT COUNT(*) FROM comment_reactions WHERE comment_id = ?');
    $count->execute([$commentId]);
    return ['ok' => true, 'reaction_count' => (int) $count->fetchColumn(), 'my_reaction' => $reaction];
}

// =====================================================================
// Comments (top level + one level of replies)
// =====================================================================

/** True once migration 016 has added post_comments.reply_to_comment_id (the page works without it). */
function community_comments_have_reply_to(): bool
{
    static $has = null;
    if ($has === null) {
        try {
            db()->query('SELECT reply_to_comment_id FROM post_comments LIMIT 0');
            $has = true;
        } catch (Throwable $e) {
            $has = false;
        }
    }
    return $has;
}

/**
 * SELECT columns and JOIN for "replying to": the answered comment's author, a short quote and its
 * status (a hidden or deleted original never leaks its text). Without the column they are NULL.
 * @return array{0:string,1:string} [columns, join]
 */
function community_reply_to_sql(): array
{
    if (!community_comments_have_reply_to()) {
        return ['NULL AS reply_to_comment_id, NULL AS reply_to_name, NULL AS reply_to_body, NULL AS reply_to_status, 0 AS reply_to_is_organizer', ''];
    }
    return [
        "c.reply_to_comment_id, ru.name AS reply_to_name,
               IF(rc.status = 'PUBLISHED', LEFT(rc.body, 140), NULL) AS reply_to_body, rc.status AS reply_to_status,
               (rc.user_id = e.organizer_id) AS reply_to_is_organizer",
        'LEFT JOIN post_comments rc ON rc.id = c.reply_to_comment_id LEFT JOIN users ru ON ru.id = rc.user_id',
    ];
}

/** @return array{ok:bool, id?:int, error?:string} */
function add_comment(array $user, int $postId, string $body, ?int $parentId = null): array
{
    $post = get_post($postId);
    if (!$post || $post['status'] !== 'PUBLISHED' || $post['event_status'] !== 'PUBLISHED') {
        return ['ok' => false, 'error' => 'Post not found.'];
    }
    if ((int) $post['comments_enabled'] !== 1) {
        return ['ok' => false, 'error' => 'Comments are turned off for this post.'];
    }
    $body = community_clean_text($body);
    if ($body === '') {
        return ['ok' => false, 'error' => 'Write a comment first.'];
    }
    if (mb_strlen($body) > COMMENT_MAX_CHARS) {
        return ['ok' => false, 'error' => 'That comment is too long (limit ' . COMMENT_MAX_CHARS . ' characters).'];
    }
    if (community_contains_link($body) && community_links_blocked_for($user, get_event_for_post($post))) {
        return ['ok' => false, 'error' => COMMUNITY_LINK_MESSAGE];
    }
    if (community_rate_limited('post_comments', 'user_id', (int) $user['id'], COMMENT_RATE_LIMIT, 300)) {
        return ['ok' => false, 'error' => "You're commenting too quickly. Please wait a moment."];
    }
    // $parentId is the comment being answered. Threads stay one level deep: the reply is filed
    // under the top-level comment, and reply_to_comment_id remembers exactly who was answered.
    $replyTo = null;
    $replyToAuthor = null;
    if ($parentId !== null) {
        $stmt = db()->prepare("SELECT id, post_id, parent_id, user_id, status FROM post_comments WHERE id = ?");
        $stmt->execute([$parentId]);
        $target = $stmt->fetch();
        if (!$target || (int) $target['post_id'] !== $postId || $target['status'] !== 'PUBLISHED') {
            return ['ok' => false, 'error' => "You can't reply to that comment."];
        }
        $replyTo = (int) $target['id'];
        $replyToAuthor = (int) $target['user_id'];
        $parentId = $target['parent_id'] !== null ? (int) $target['parent_id'] : (int) $target['id'];
    }
    if (community_comments_have_reply_to()) {
        db()->prepare('INSERT INTO post_comments (post_id, user_id, parent_id, reply_to_comment_id, body) VALUES (?, ?, ?, ?, ?)')
            ->execute([$postId, (int) $user['id'], $parentId, $replyTo, $body]);
    } else {
        db()->prepare('INSERT INTO post_comments (post_id, user_id, parent_id, body) VALUES (?, ?, ?, ?)')
            ->execute([$postId, (int) $user['id'], $parentId, $body]);
    }
    $commentId = (int) db()->lastInsertId();

    // Tell the person who was answered (the post's author already hears about every comment below).
    if ($replyToAuthor !== null && $replyToAuthor !== (int) $user['id'] && $replyToAuthor !== (int) $post['author_id']) {
        community_notify($replyToAuthor, (int) $user['id'], 'comment_reply',
            community_display_name((string) $user['name']) . ' replied to your comment',
            mb_substr($body, 0, 150), community_post_link($post, $commentId));
    }

    // Tell the post's author (not for their own comment) — one row per comment, never grouped silently away.
    if ((int) $post['author_id'] !== (int) $user['id']) {
        $isMoment = ($post['post_type'] ?? '') === 'MOMENT';
        community_notify((int) $post['author_id'], (int) $user['id'], 'post_comment',
            community_display_name((string) $user['name']) . ' commented on your ' . ($isMoment ? 'video' : 'post'),
            mb_substr($body, 0, 150), community_post_link($post, $commentId));
    }
    return ['ok' => true, 'id' => $commentId, 'parent_id' => $parentId];
}

/**
 * Comments for one post, oldest first, with replies attached to their parent.
 * @return list<array<string,mixed>> each top-level comment has a 'replies' list
 */
function get_post_comments(int $postId, ?int $viewerId, int $limit = 20, ?int $afterId = null): array
{
    $limit = max(1, min(50, $limit));
    $viewer = $viewerId ?? 0;
    [$replyCols, $replyJoin] = community_reply_to_sql();
    $select = "
        SELECT c.id, c.post_id, c.user_id, c.parent_id, c.body, c.created_at, u.name AS author_name,
               $replyCols,
               (e.organizer_id = c.user_id) AS is_organizer,
               EXISTS(SELECT 1 FROM orders o WHERE o.user_id = c.user_id AND o.event_id = p.event_id AND o.status = 'PAID') AS is_verified_attendee,
               (SELECT COUNT(*) FROM comment_reactions r WHERE r.comment_id = c.id) AS reaction_count,
               (SELECT r.reaction FROM comment_reactions r WHERE r.comment_id = c.id AND r.user_id = :viewer) AS my_reaction
        FROM post_comments c
        JOIN users u ON u.id = c.user_id
        JOIN event_posts p ON p.id = c.post_id
        JOIN events e ON e.id = p.event_id
        $replyJoin
        WHERE c.post_id = :post AND c.status = 'PUBLISHED' AND u.account_status = 'ACTIVE'
          AND " . community_block_filter('c.user_id');

    $stmt = db()->prepare($select . ' AND c.parent_id IS NULL' . ($afterId ? ' AND c.id > :after' : '') . " ORDER BY c.id ASC LIMIT $limit");
    $stmt->bindValue(':viewer', $viewer, PDO::PARAM_INT);
    $stmt->bindValue(':viewer_b1', $viewer, PDO::PARAM_INT);
    $stmt->bindValue(':viewer_b2', $viewer, PDO::PARAM_INT);
    $stmt->bindValue(':post', $postId, PDO::PARAM_INT);
    if ($afterId) {
        $stmt->bindValue(':after', $afterId, PDO::PARAM_INT);
    }
    $stmt->execute();
    $top = $stmt->fetchAll();
    foreach ($top as &$c) {
        $c['replies'] = [];
    }
    unset($c);
    if (!$top) {
        return [];
    }

    $in = implode(',', array_map(static fn ($c) => (int) $c['id'], $top));
    $rs = db()->prepare($select . " AND c.parent_id IN ($in) ORDER BY c.id ASC LIMIT 200");
    $rs->bindValue(':viewer', $viewer, PDO::PARAM_INT);
    $rs->bindValue(':viewer_b1', $viewer, PDO::PARAM_INT);
    $rs->bindValue(':viewer_b2', $viewer, PDO::PARAM_INT);
    $rs->bindValue(':post', $postId, PDO::PARAM_INT);
    $rs->execute();
    $byParent = [];
    foreach ($rs->fetchAll() as $reply) {
        $byParent[(int) $reply['parent_id']][] = $reply;
    }
    foreach ($top as &$c) {
        $c['replies'] = $byParent[(int) $c['id']] ?? [];
    }
    unset($c);
    return $top;
}

// =====================================================================
// Reports and moderation
// =====================================================================

/** @return array{0: ?array, 1: ?array} [content row with author_id/status/event_id, event row] */
function community_load_content(string $type, int $contentId): array
{
    if ($type === 'POST') {
        $stmt = db()->prepare("SELECT id, event_id, author_id AS owner_id, status, COALESCE(NULLIF(body, ''), IF(post_type = 'MOMENT', '[Photo or video moment]', '')) AS body FROM event_posts WHERE id = ?");
    } elseif ($type === 'COMMENT') {
        $stmt = db()->prepare('SELECT c.id, p.event_id, c.user_id AS owner_id, c.status, c.body FROM post_comments c JOIN event_posts p ON p.id = c.post_id WHERE c.id = ?');
    } else {
        return [null, null];
    }
    $stmt->execute([$contentId]);
    $content = $stmt->fetch();
    if (!$content) {
        return [null, null];
    }
    $ev = db()->prepare('SELECT id, organizer_id, slug, title, status FROM events WHERE id = ?');
    $ev->execute([(int) $content['event_id']]);
    return [$content, $ev->fetch() ?: null];
}

/** @return array{ok:bool, error?:string} */
function report_content(string $type, int $contentId, int $reporterId, string $reason, ?string $details = null): array
{
    if (!isset(REPORT_REASONS[$reason])) {
        return ['ok' => false, 'error' => 'Choose a reason.'];
    }
    [$content, $event] = community_load_content($type, $contentId);
    if (!$content || $content['status'] !== 'PUBLISHED') {
        return ['ok' => false, 'error' => 'That content is no longer available.'];
    }
    if ((int) $content['owner_id'] === $reporterId) {
        return ['ok' => false, 'error' => "You can't report your own content."];
    }
    if (community_rate_limited('content_reports', 'reporter_id', $reporterId, REPORT_RATE_LIMIT, 3600)) {
        return ['ok' => false, 'error' => 'You have sent a lot of reports. Please try again later.'];
    }
    $details = $details !== null ? mb_substr(community_clean_text($details), 0, 500) : null;
    db()->prepare('INSERT IGNORE INTO content_reports (event_id, content_type, content_id, reporter_id, reason, details) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([(int) $content['event_id'], $type, $contentId, $reporterId, $reason, $details !== '' ? $details : null]);
    return ['ok' => true];
}

/**
 * The open-report queue for one event: one row per reported item, with how
 * many people reported it and why.
 * @return list<array<string,mixed>>
 */
function get_event_reports(int $eventId): array
{
    $stmt = db()->prepare("
        SELECT r.content_type, r.content_id, COUNT(*) AS report_count, MAX(r.created_at) AS last_reported,
               GROUP_CONCAT(DISTINCT r.reason ORDER BY r.reason SEPARATOR ',') AS reasons
        FROM content_reports r
        WHERE r.event_id = ? AND r.status = 'OPEN'
        GROUP BY r.content_type, r.content_id
        ORDER BY last_reported DESC LIMIT 50
    ");
    $stmt->execute([$eventId]);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$row) {
        [$content] = community_load_content($row['content_type'], (int) $row['content_id']);
        $row['snippet'] = $content ? mb_substr((string) $content['body'], 0, 200) : '';
        $row['content_status'] = $content['status'] ?? 'DELETED';
        $row['author_name'] = '';
        if ($content) {
            $a = db()->prepare('SELECT name FROM users WHERE id = ?');
            $a->execute([(int) $content['owner_id']]);
            $row['author_name'] = community_display_name((string) $a->fetchColumn());
        }
        $row['reasons'] = array_filter(explode(',', (string) $row['reasons']));
    }
    unset($row);
    return $rows;
}

/**
 * Hide / restore / delete a post or comment. The author may delete their own;
 * the event's organizer and admins may do any of the three on their event.
 * Every action is written to moderation_log and closes the item's open reports.
 *
 * @return array{ok:bool, error?:string}
 */
function moderate_content(array $actor, string $type, int $contentId, string $action): array
{
    if (!in_array($action, ['HIDE', 'RESTORE', 'DELETE'], true)) {
        return ['ok' => false, 'error' => 'Unknown action.'];
    }
    [$content, $event] = community_load_content($type, $contentId);
    if (!$content || !$event) {
        return ['ok' => false, 'error' => 'That content no longer exists.'];
    }

    $isAuthor = (int) $content['owner_id'] === (int) $actor['id'];
    $isAdmin = $actor['role'] === 'ADMIN';
    $canModerate = can_moderate_event($actor, $event);
    if (!$canModerate && !($isAuthor && $action === 'DELETE')) {
        return ['ok' => false, 'error' => "You can't do that."];
    }
    if ($content['status'] === 'DELETED' && !$isAdmin) {
        return ['ok' => false, 'error' => 'That content has been deleted.'];
    }
    if ($action === 'RESTORE' && $content['status'] === 'PUBLISHED') {
        return ['ok' => true];
    }
    if ($action === 'RESTORE' && $content['status'] === 'DELETED' && !$isAdmin) {
        return ['ok' => false, 'error' => 'Only an admin can restore deleted content.'];
    }

    $newStatus = ['HIDE' => 'HIDDEN', 'RESTORE' => 'PUBLISHED', 'DELETE' => 'DELETED'][$action];
    $table = $type === 'POST' ? 'event_posts' : 'post_comments';
    $role = $isAdmin ? 'ADMIN' : ($canModerate ? 'ORGANIZER' : 'AUTHOR');

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE $table SET status = ? WHERE id = ?")->execute([$newStatus, $contentId]);
        if ($type === 'POST' && $newStatus !== 'PUBLISHED') {
            $pdo->prepare('UPDATE event_posts SET is_pinned = 0 WHERE id = ?')->execute([$contentId]);
        }
        $pdo->prepare('INSERT INTO moderation_log (event_id, actor_id, actor_role, content_type, content_id, action) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([(int) $event['id'], (int) $actor['id'], $role, $type, $contentId, $action]);
        if ($action !== 'RESTORE') {
            $pdo->prepare("UPDATE content_reports SET status = 'ACTIONED', handled_by = ?, handled_at = NOW() WHERE content_type = ? AND content_id = ? AND status = 'OPEN'")
                ->execute([(int) $actor['id'], $type, $contentId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['ok' => true];
}

/** "Keep it": close an item's open reports without touching the content. */
function dismiss_reports(array $actor, string $type, int $contentId): array
{
    [$content, $event] = community_load_content($type, $contentId);
    if (!$content || !$event || !can_moderate_event($actor, $event)) {
        return ['ok' => false, 'error' => "You can't do that."];
    }
    db()->prepare("UPDATE content_reports SET status = 'DISMISSED', handled_by = ?, handled_at = NOW() WHERE content_type = ? AND content_id = ? AND status = 'OPEN'")
        ->execute([(int) $actor['id'], $type, $contentId]);
    return ['ok' => true];
}

/** Content hidden by moderators that can still be restored, newest first. @return list<array<string,mixed>> */
function get_hidden_content(int $eventId, int $limit = 20): array
{
    $stmt = db()->prepare("
        SELECT 'POST' AS content_type, p.id AS content_id, COALESCE(NULLIF(p.body, ''), IF(p.post_type = 'MOMENT', '[Photo or video moment]', '')) AS body, u.name AS author_name, p.created_at
        FROM event_posts p JOIN users u ON u.id = p.author_id WHERE p.event_id = :e1 AND p.status = 'HIDDEN'
        UNION ALL
        SELECT 'COMMENT', c.id, c.body, u.name, c.created_at
        FROM post_comments c JOIN event_posts p ON p.id = c.post_id JOIN users u ON u.id = c.user_id
        WHERE p.event_id = :e2 AND c.status = 'HIDDEN'
        ORDER BY created_at DESC LIMIT " . (int) $limit);
    $stmt->execute([':e1' => $eventId, ':e2' => $eventId]);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$r) {
        $r['author_name'] = community_display_name((string) $r['author_name']);
        $r['body'] = mb_substr((string) $r['body'], 0, 200);
    }
    return $rows;
}

/** One comment in the same shape get_post_comments() returns, for showing a just-posted comment. */
function get_comment_for_render(int $commentId, ?int $viewerId): ?array
{
    [$replyCols, $replyJoin] = community_reply_to_sql();
    $stmt = db()->prepare("
        SELECT c.id, c.post_id, c.user_id, c.parent_id, c.body, c.created_at, u.name AS author_name,
               $replyCols,
               (e.organizer_id = c.user_id) AS is_organizer,
               EXISTS(SELECT 1 FROM orders o WHERE o.user_id = c.user_id AND o.event_id = p.event_id AND o.status = 'PAID') AS is_verified_attendee,
               (SELECT COUNT(*) FROM comment_reactions r WHERE r.comment_id = c.id) AS reaction_count,
               (SELECT r.reaction FROM comment_reactions r WHERE r.comment_id = c.id AND r.user_id = :viewer) AS my_reaction
        FROM post_comments c
        JOIN users u ON u.id = c.user_id
        JOIN event_posts p ON p.id = c.post_id
        JOIN events e ON e.id = p.event_id
        $replyJoin
        WHERE c.id = :id AND c.status = 'PUBLISHED'");
    $stmt->bindValue(':viewer', $viewerId ?? 0, PDO::PARAM_INT);
    $stmt->bindValue(':id', $commentId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    $row['replies'] = [];
    return $row;
}

/** The published event row (with the organizer's display name) the community renders against. */
function get_community_event(int $eventId): ?array
{
    $stmt = db()->prepare("
        SELECT e.*, COALESCE(op.org_name, u.name) AS org_name
        FROM events e
        JOIN users u ON u.id = e.organizer_id
        LEFT JOIN organizer_profiles op ON op.user_id = e.organizer_id
        WHERE e.id = ? AND e.status = 'PUBLISHED'");
    $stmt->execute([$eventId]);
    return $stmt->fetch() ?: null;
}

// =====================================================================
// Organizer profile + admin moderation helpers
// =====================================================================

/** @param list<int> $eventIds @return array<int,int> event id => people who bought (distinct paid buyers) */
function get_events_going_counts(array $eventIds): array
{
    $ids = array_values(array_filter(array_map('intval', $eventIds)));
    if (!$ids) {
        return [];
    }
    $in = implode(',', $ids); // integers only
    $out = [];
    foreach (db()->query("SELECT event_id, COUNT(DISTINCT user_id) AS n FROM orders WHERE status = 'PAID' AND event_id IN ($in) GROUP BY event_id")->fetchAll() as $r) {
        $out[(int) $r['event_id']] = (int) $r['n'];
    }
    return $out;
}

/** @param list<int> $eventIds @return array<int,array{average:float,count:int}> */
function get_events_review_stats(array $eventIds): array
{
    $ids = array_values(array_filter(array_map('intval', $eventIds)));
    if (!$ids) {
        return [];
    }
    $in = implode(',', $ids);
    $out = [];
    try {
        foreach (db()->query("SELECT event_id, ROUND(AVG(rating), 1) AS avg_rating, COUNT(*) AS n FROM event_reviews WHERE event_id IN ($in) GROUP BY event_id")->fetchAll() as $r) {
            $out[(int) $r['event_id']] = ['average' => (float) $r['avg_rating'], 'count' => (int) $r['n']];
        }
    } catch (Throwable $e) {
        error_log('[community] review stats: ' . $e->getMessage());
    }
    return $out;
}

/** Real totals for an organizer's public profile. @return array{events:int, tickets_sold:int} */
function get_organizer_public_stats(int $organizerUserId): array
{
    $stmt = db()->prepare("
        SELECT COUNT(*) AS events,
               COALESCE((SELECT SUM(t.quantity_sold) FROM ticket_types t JOIN events e2 ON e2.id = t.event_id
                         WHERE e2.organizer_id = :o2 AND e2.status = 'PUBLISHED'), 0) AS tickets_sold
        FROM events WHERE organizer_id = :o1 AND status = 'PUBLISHED'");
    $stmt->execute([':o1' => $organizerUserId, ':o2' => $organizerUserId]);
    $row = $stmt->fetch();
    return ['events' => (int) $row['events'], 'tickets_sold' => (int) $row['tickets_sold']];
}

/**
 * Open reports across every event, grouped per reported item, for the admin queue.
 * @return list<array<string,mixed>>
 */
function get_all_open_reports(int $limit = 60): array
{
    $stmt = db()->prepare("
        SELECT r.event_id, e.title AS event_title, e.slug AS event_slug, r.content_type, r.content_id,
               COUNT(*) AS report_count, MAX(r.created_at) AS last_reported,
               GROUP_CONCAT(DISTINCT r.reason ORDER BY r.reason SEPARATOR ',') AS reasons
        FROM content_reports r JOIN events e ON e.id = r.event_id
        WHERE r.status = 'OPEN'
        GROUP BY r.event_id, r.content_type, r.content_id
        ORDER BY last_reported DESC LIMIT " . (int) $limit);
    $stmt->execute();
    $rows = $stmt->fetchAll();
    foreach ($rows as &$row) {
        [$content] = community_load_content($row['content_type'], (int) $row['content_id']);
        $row['snippet'] = $content ? mb_substr((string) $content['body'], 0, 240) : '';
        $row['content_status'] = $content['status'] ?? 'DELETED';
        $row['author_id'] = $content ? (int) $content['owner_id'] : 0;
        $row['author_name'] = '';
        if ($content) {
            $a = db()->prepare('SELECT name FROM users WHERE id = ?');
            $a->execute([(int) $content['owner_id']]);
            $row['author_name'] = (string) $a->fetchColumn();
        }
        $row['reasons'] = array_filter(explode(',', (string) $row['reasons']));
    }
    unset($row);
    return $rows;
}

/** Hidden or deleted posts/comments anywhere, newest first, so an admin can restore a wrong call. */
function get_removed_content_all(int $limit = 40): array
{
    $stmt = db()->prepare("
        SELECT * FROM (
          SELECT 'POST' AS content_type, p.id AS content_id, p.status, COALESCE(NULLIF(p.body, ''), IF(p.post_type = 'MOMENT', '[Photo or video moment]', '')) AS body, u.name AS author_name, e.title AS event_title, e.slug AS event_slug, p.updated_at AS at
          FROM event_posts p JOIN users u ON u.id = p.author_id JOIN events e ON e.id = p.event_id WHERE p.status IN ('HIDDEN','DELETED')
          UNION ALL
          SELECT 'COMMENT', c.id, c.status, c.body, u.name, e.title, e.slug, c.created_at
          FROM post_comments c JOIN event_posts p ON p.id = c.post_id JOIN users u ON u.id = c.user_id JOIN events e ON e.id = p.event_id WHERE c.status IN ('HIDDEN','DELETED')
        ) x ORDER BY at DESC LIMIT " . (int) $limit);
    $stmt->execute();
    return $stmt->fetchAll();
}

/** @return list<array<string,mixed>> */
function get_recent_moderation_actions(int $limit = 30): array
{
    $stmt = db()->prepare("
        SELECT m.*, e.title AS event_title, u.name AS actor_name
        FROM moderation_log m JOIN events e ON e.id = m.event_id LEFT JOIN users u ON u.id = m.actor_id
        ORDER BY m.id DESC LIMIT " . (int) $limit);
    $stmt->execute();
    return $stmt->fetchAll();
}

/** Platform-wide counts for the admin overview. @return array<string,int> */
function get_community_admin_totals(): array
{
    $row = db()->query("
        SELECT (SELECT COUNT(*) FROM event_posts WHERE status = 'PUBLISHED') AS posts,
               (SELECT COUNT(*) FROM post_comments WHERE status = 'PUBLISHED') AS comments,
               (SELECT COUNT(*) FROM post_reactions) + (SELECT COUNT(*) FROM comment_reactions) AS reactions,
               (SELECT COUNT(*) FROM event_follows) AS event_follows,
               (SELECT COUNT(*) FROM organizer_follows) AS organizer_follows,
               (SELECT COUNT(DISTINCT content_type, content_id) FROM content_reports WHERE status = 'OPEN') AS open_reports
    ")->fetch();
    return array_map('intval', $row);
}

// =====================================================================
// Reactions on the event itself — open to every logged-in account
// =====================================================================

/**
 * Set (or with null, clear) the user's one reaction on a published event.
 * No ticket is needed: this is how anyone shows interest in an upcoming event.
 *
 * @return array{ok:bool, error?:string, my_reaction?:?string, total?:int, breakdown?:array<string,int>}
 */
function set_event_reaction(int $eventId, int $userId, ?string $reaction): array
{
    if ($reaction !== null && !isset(REACTION_TYPES[$reaction])) {
        return ['ok' => false, 'error' => 'Unknown reaction.'];
    }
    $stmt = db()->prepare("SELECT id FROM events WHERE id = ? AND status = 'PUBLISHED'");
    $stmt->execute([$eventId]);
    if (!$stmt->fetchColumn()) {
        return ['ok' => false, 'error' => 'This event is not available.'];
    }
    if ($reaction === null) {
        db()->prepare('DELETE FROM event_reactions WHERE event_id = ? AND user_id = ?')->execute([$eventId, $userId]);
    } else {
        db()->prepare('INSERT INTO event_reactions (event_id, user_id, reaction) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE reaction = VALUES(reaction)')
            ->execute([$eventId, $userId, $reaction]);
    }
    $summary = get_event_reaction_summary($eventId, $userId);
    return ['ok' => true, 'my_reaction' => $summary['mine'], 'total' => $summary['total'], 'breakdown' => $summary['breakdown']];
}

/** @return array{total:int, breakdown:array<string,int>, mine:?string} top three reactions, most used first */
function get_event_reaction_summary(int $eventId, ?int $viewerId): array
{
    $stmt = db()->prepare('SELECT reaction, COUNT(*) AS n FROM event_reactions WHERE event_id = ? GROUP BY reaction ORDER BY n DESC');
    $stmt->execute([$eventId]);
    $total = 0;
    $breakdown = [];
    foreach ($stmt->fetchAll() as $r) {
        $total += (int) $r['n'];
        if (count($breakdown) < 3) {
            $breakdown[$r['reaction']] = (int) $r['n'];
        }
    }
    $mine = null;
    if ($viewerId) {
        $m = db()->prepare('SELECT reaction FROM event_reactions WHERE event_id = ? AND user_id = ?');
        $m->execute([$eventId, $viewerId]);
        $mine = $m->fetchColumn() ?: null;
    }
    return ['total' => $total, 'breakdown' => $breakdown, 'mine' => $mine];
}
