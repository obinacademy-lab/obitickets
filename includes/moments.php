<?php
// Moments: 9:16 photos and videos on an event. A moment is a community post
// (event_posts.post_type = 'MOMENT') plus an event_moments row holding the media,
// so comments, reactions, reports and moderation all reuse the feed's own tables.
// Only the organizer (or their team / an admin) can add moments; everyone can
// watch, and any logged-in account can react and comment.

const MOMENT_CAPTION_MAX = 300;
const MOMENT_MAX_VIDEOS = 30;
const MOMENT_MAX_PHOTOS = 60;
const MOMENT_MAX_IMAGE_BYTES = 5 * 1024 * 1024;
// 11/18 owner: videos up to 10 minutes and 1 GB. Big videos are sent in pieces (see "Uploads in pieces" below), so
// the hosting server's own per-request limit no longer caps them.
const MOMENT_VIDEO_CAP_BYTES = 1024 * 1024 * 1024;
const MOMENT_MAX_SECONDS = 600;
const MOMENT_CHUNK_BYTES = 5 * 1024 * 1024;      // one piece (kept under the server's per-request limit)
const MOMENT_CHUNK_MAX_OPEN = 3;                 // unfinished uploads one person may have at a time
const MOMENT_CHUNK_PARALLEL = 3;                 // pieces the browser sends at the same time (11/27: faster on mobile networks)
const MOMENT_CHUNK_TTL_HOURS = 6;                // unfinished pieces are thrown away after this
const MOMENT_POSTER_MAX_BYTES = 600 * 1024;
const MOMENT_RATE_LIMIT = 20; // uploads per hour per person
const MOMENT_MAX_SLIDES = 10;
const MOMENT_MAX_SLIDESHOWS = 30;
const MOMENT_SLIDE_BEATS = [1, 2, 4, 8];
const MOMENT_SLIDE_FX = ['CUT', 'FADE', 'ZOOM', 'FLASH'];

const MOMENT_IMAGE_EXTENSIONS = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
// iPhone videos are .mov (QuickTime): the same kind of file as an MP4 inside, so they are kept with an .mp4 name and play like one (11/18)
const MOMENT_VIDEO_EXTENSIONS = ['video/mp4' => 'mp4', 'video/quicktime' => 'mp4', 'video/webm' => 'webm'];

/** php.ini sizes ("40M", "2G", "512K") as bytes; 0 or empty means no limit. */
function moment_ini_bytes(string $key): int
{
    $v = trim((string) ini_get($key));
    $n = (int) $v;
    if ($v === '' || $n <= 0) {
        return PHP_INT_MAX;
    }
    return match (strtolower(substr($v, -1))) {
        'g' => $n * 1024 ** 3,
        'm' => $n * 1024 ** 2,
        'k' => $n * 1024,
        default => $n,
    };
}

/**
 * The biggest video one ordinary request can carry: our cap, held under both php.ini limits (a request over
 * post_max_size is dropped before PHP sees it). Bigger videos go up in pieces instead (moment_chunk_*).
 */
function moment_video_max_bytes(): int
{
    $limit = min(MOMENT_VIDEO_CAP_BYTES, moment_ini_bytes('upload_max_filesize'), moment_ini_bytes('post_max_size') - 2 * 1024 * 1024);
    return max(1024 * 1024, $limit);
}

// =====================================================================
// Uploads in pieces (11/18): videos up to MOMENT_VIDEO_CAP_BYTES whatever the server's per-request limit.
// The browser asks for an upload id, sends the file in MOMENT_CHUNK_BYTES pieces (a few at once since 11/27), then posts the
// moment as usual with the id instead of the file. Pieces live in private-uploads/chunks (never reachable by
// URL); the finished file then goes through moment_store_media's normal checks (real type from the bytes, size).
// =====================================================================

/** The size of one piece this server can take. */
function moment_chunk_bytes(): int
{
    $limit = min(MOMENT_CHUNK_BYTES, moment_ini_bytes('upload_max_filesize'), moment_ini_bytes('post_max_size') - 512 * 1024);
    return max(256 * 1024, $limit);
}

function moment_chunk_root(): ?string
{
    $base = __DIR__ . '/../private-uploads';
    $dir = $base . '/chunks';
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        return null;
    }
    // on the live site the project root is also the web root: make sure nothing here can be fetched by URL
    if (!is_file($base . '/.htaccess')) {
        @file_put_contents($base . '/.htaccess', "# Private uploads in progress: never fetched by URL.\nRequire all denied\n");
    }
    return $dir;
}

/** The folder of one upload, only if it belongs to this person. */
function moment_chunk_dir(int $userId, string $id): ?string
{
    $root = moment_chunk_root();
    if ($root === null || !preg_match('/^[a-f0-9]{32}$/', $id)) {
        return null;
    }
    $dir = $root . '/' . $userId . '-' . $id;
    return is_dir($dir) ? $dir : null;
}

function moment_chunk_meta(string $dir): ?array
{
    $m = json_decode((string) @file_get_contents($dir . '/meta.json'), true);
    return is_array($m) ? $m : null;
}

function moment_chunk_remove(string $dir): void
{
    foreach (['data', 'meta.json', 'lock', 'poster'] as $f) {
        if (is_file($dir . '/' . $f)) {
            @unlink($dir . '/' . $f);
        }
    }
    @rmdir($dir);
}

/** Throws away pieces older than MOMENT_CHUNK_TTL_HOURS (everyone's), so abandoned uploads don't fill the disk. */
function moment_chunk_purge(): void
{
    $root = moment_chunk_root();
    if ($root === null) {
        return;
    }
    foreach (glob($root . '/*-*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (filemtime($dir . '/meta.json') < time() - MOMENT_CHUNK_TTL_HOURS * 3600) {
            moment_chunk_remove($dir);
        }
    }
}

/**
 * Starts an upload in pieces. $size is the file size, or 0 with $stream = true when the browser is still making the file (a video being
 * made lighter is uploaded while it is recorded; its size is only known at "finish").
 * @return array{ok:bool, id?:string, chunk?:int, parallel?:int, error?:string}
 */
function moment_chunk_start(int $userId, int $size, string $mime, bool $stream = false): array
{
    if ($size <= 0 && !$stream) {
        return ['ok' => false, 'error' => 'Choose a video first.'];
    }
    if ($size > MOMENT_VIDEO_CAP_BYTES) {
        return ['ok' => false, 'error' => 'Videos can be up to ' . round(MOMENT_VIDEO_CAP_BYTES / 1073741824, 1) . ' GB.'];
    }
    if (!isset(MOMENT_VIDEO_EXTENSIONS[$mime])) {   // the same types moment_store_media accepts, so nobody uploads 1 GB for nothing
        return ['ok' => false, 'error' => 'Please use an MP4, MOV (iPhone) or WebM video.'];
    }
    $root = moment_chunk_root();
    if ($root === null) {
        return ['ok' => false, 'error' => "We couldn't prepare storage. Please try again."];
    }
    moment_chunk_purge();
    if (count(glob($root . '/' . $userId . '-*', GLOB_ONLYDIR) ?: []) >= MOMENT_CHUNK_MAX_OPEN) {
        return ['ok' => false, 'error' => 'You have other videos still uploading. Wait for them to finish, then try again.'];
    }
    $id = bin2hex(random_bytes(16));
    $dir = $root . '/' . $userId . '-' . $id;
    $meta = ['size' => $stream ? null : $size, 'received' => 0, 'parts' => []];
    if (!@mkdir($dir, 0750) || file_put_contents($dir . '/meta.json', json_encode($meta)) === false) {
        return ['ok' => false, 'error' => "We couldn't prepare storage. Please try again."];
    }
    touch($dir . '/data');
    return ['ok' => true, 'id' => $id, 'chunk' => moment_chunk_bytes(), 'parallel' => MOMENT_CHUNK_PARALLEL];
}

/**
 * Adds one piece at its place in the file. Pieces may arrive in any order (the browser sends a few at once, 11/27), but they may not
 * overlap, and together they must cover the whole file with no gap (checked when the video is posted). The same piece again (a retry
 * after a dropped connection) is accepted without being written twice.
 * @return array{ok:bool, received?:int, error?:string}
 */
function moment_chunk_add(int $userId, string $id, int $offset, string $tmpFile, int $len, bool $isUpload = true): array
{
    $dir = moment_chunk_dir($userId, $id);
    if ($dir === null) {
        return ['ok' => false, 'error' => 'That upload has expired. Please start again.'];
    }
    if ($isUpload && !is_uploaded_file($tmpFile)) {
        return ['ok' => false, 'error' => "That upload couldn't be verified. Please try again."];
    }
    $lock = fopen($dir . '/lock', 'c');   // a separate lock file: Windows locks are strict, so the progress file itself stays readable
    if (!$lock || !flock($lock, LOCK_EX)) {
        return ['ok' => false, 'error' => 'Please try again.'];
    }
    try {
        $meta = moment_chunk_meta($dir);
        if (!$meta) {
            return ['ok' => false, 'error' => 'That upload has expired. Please start again.'];
        }
        $parts = is_array($meta['parts'] ?? null) ? $meta['parts'] : [];
        if (!$parts && (int) $meta['received'] > 0) {
            $parts = ['0' => (int) $meta['received']];   // an upload started before 11/27 (one piece after another)
        }
        $have = (int) $meta['received'];
        $size = $meta['size'] === null ? null : (int) $meta['size'];
        if (isset($parts[(string) $offset]) && (int) $parts[(string) $offset] === $len) {
            return ['ok' => true, 'received' => $have];   // already have this piece
        }
        if ($offset < 0 || $len <= 0 || $len > moment_chunk_bytes() || ($size !== null && $offset + $len > $size) || $offset + $len > MOMENT_VIDEO_CAP_BYTES) {
            return ['ok' => false, 'error' => 'That piece is the wrong size.'];
        }
        foreach ($parts as $o => $l) {
            if ($offset < (int) $o + (int) $l && (int) $o < $offset + $len) {
                return ['ok' => false, 'error' => 'That piece overlaps another one.', 'received' => $have];
            }
        }
        $in = fopen($tmpFile, 'rb');
        $out = fopen($dir . '/data', 'c+b');
        $copied = false;
        if ($in && $out && fseek($out, $offset) === 0) {
            $copied = stream_copy_to_stream($in, $out);
        }
        if ($in) { fclose($in); }
        if ($out) { fclose($out); }
        if ($copied !== $len) {
            return ['ok' => false, 'error' => "We couldn't save that piece. Please try again."];
        }
        $parts[(string) $offset] = $len;
        $meta['parts'] = $parts;
        $meta['received'] = $have + $len;
        if (file_put_contents($dir . '/meta.json', json_encode($meta)) === false) {
            return ['ok' => false, 'error' => "We couldn't save that piece. Please try again."];
        }
        return ['ok' => true, 'received' => $meta['received']];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** True when the pieces cover 0 .. $size exactly, with no gap and no overlap. */
function moment_chunk_complete(array $meta, int $size): bool
{
    $parts = is_array($meta['parts'] ?? null) ? $meta['parts'] : [];
    if (!$parts) {
        return (int) $meta['received'] === $size;   // an upload started before 11/27
    }
    ksort($parts, SORT_NUMERIC);
    $at = 0;
    foreach ($parts as $o => $l) {
        if ((int) $o !== $at) {
            return false;
        }
        $at += (int) $l;
    }
    return $at === $size;
}

/**
 * "Finish" for an upload whose size was not known at the start (a video uploaded while it was being made lighter): the browser says
 * how big the file ended up, and the pieces must cover exactly that.
 * @return array{ok:bool, error?:string}
 */
function moment_chunk_finish(int $userId, string $id, int $size): array
{
    $dir = moment_chunk_dir($userId, $id);
    if ($dir === null) {
        return ['ok' => false, 'error' => 'That upload has expired. Please start again.'];
    }
    $lock = fopen($dir . '/lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        return ['ok' => false, 'error' => 'Please try again.'];
    }
    try {
        $meta = moment_chunk_meta($dir);
        if (!$meta || $size <= 0 || $size > MOMENT_VIDEO_CAP_BYTES || ($meta['size'] !== null && (int) $meta['size'] !== $size) || !moment_chunk_complete($meta, $size)) {
            return ['ok' => false, 'error' => 'The video did not finish uploading. Please try again.'];
        }
        $meta['size'] = $size;
        file_put_contents($dir . '/meta.json', json_encode($meta));
        return ['ok' => true];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * The finished file as a $_FILES-style entry for create_moment(..., $isUpload = false), or an error.
 * @return array{ok:bool, file?:array, dir?:string, error?:string}
 */
function moment_chunk_file(int $userId, string $id): array
{
    $dir = moment_chunk_dir($userId, $id);
    $meta = $dir ? moment_chunk_meta($dir) : null;
    if (!$dir || !$meta) {
        return ['ok' => false, 'error' => 'That upload has expired. Please start again.'];
    }
    clearstatcache(true, $dir . '/data');
    $size = $meta['size'] === null ? -1 : (int) $meta['size'];
    if ($size <= 0 || (int) $meta['received'] !== $size || !moment_chunk_complete($meta, $size) || filesize($dir . '/data') !== $size) {
        return ['ok' => false, 'error' => 'The video did not finish uploading. Please try again.'];
    }
    return ['ok' => true, 'dir' => $dir, 'file' => ['name' => 'video', 'tmp_name' => $dir . '/data', 'size' => $size, 'error' => UPLOAD_ERR_OK]];
}

/** True once migration 017 has been run (the event page falls back to the old gallery without it). */
function moments_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            db()->query('SELECT 1 FROM event_moments LIMIT 0');
            $ready = true;
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/** True once migration 019 (promo flag, buy bar, sales tracking) has been run. */
function moments_sales_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            db()->query('SELECT is_promo, buy_bar, cta_taps, checkouts FROM event_moments LIMIT 0');
            db()->query('SELECT source_moment_id FROM orders LIMIT 0');
            $ready = true;
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/** True once migration 020 (drafts) has been run. */
function moments_draft_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            db()->query('SELECT is_draft FROM event_moments LIMIT 0');
            $ready = true;
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

function moment_select_sql(bool $drafts = false): string
{
    // Sound and slideshow columns exist after migration 018; before it they read as empty.
    $v2 = sounds_ready()
        ? "m.sound_id, m.sound_start, m.sound_mix, m.slide_beats, m.slide_fx,
               sd.title AS sound_title, sd.artist AS sound_artist, sd.file_path AS sound_path, sd.bpm AS sound_bpm, sd.beat_offset AS sound_offset, sd.duration_seconds AS sound_duration, sd.status AS sound_status, sd.source AS sound_source,"
        : "NULL AS sound_id, 0 AS sound_start, 70 AS sound_mix, 2 AS slide_beats, 'ZOOM' AS slide_fx,
               NULL AS sound_title, NULL AS sound_artist, NULL AS sound_path, NULL AS sound_bpm, NULL AS sound_offset, NULL AS sound_duration, NULL AS sound_status, NULL AS sound_source,";
    $join = sounds_ready() ? 'LEFT JOIN sounds sd ON sd.id = m.sound_id' : '';
    $v3 = moments_sales_ready()
        ? 'm.is_promo, m.buy_bar, m.cta_taps, m.checkouts,'
        : '0 AS is_promo, 0 AS buy_bar, 0 AS cta_taps, 0 AS checkouts,';
    return "
        SELECT p.id, p.event_id, p.author_id, p.body AS caption, p.comments_enabled, p.created_at,
               m.media_type, m.media_path, m.poster_path, m.focus_x, m.fit_mode, m.duration_seconds, m.view_count, m.share_count,
               $v2
               $v3
               (SELECT COUNT(*) FROM post_reactions r WHERE r.post_id = p.id) AS reaction_count,
               (SELECT COUNT(*) FROM post_comments c WHERE c.post_id = p.id AND c.status = 'PUBLISHED') AS comment_count,
               (SELECT r.reaction FROM post_reactions r WHERE r.post_id = p.id AND r.user_id = :viewer) AS my_reaction
        FROM event_moments m
        JOIN event_posts p ON p.id = m.post_id
        JOIN users u ON u.id = p.author_id
        $join
        WHERE p.status = 'PUBLISHED' AND m.media_path <> '' AND u.account_status = 'ACTIVE'" . (moments_draft_ready() ? ($drafts ? ' AND m.is_draft = 1' : ' AND m.is_draft = 0') : '');
}

/** Adds the 'slides' list (paths in order) to slideshow rows. */
function moment_attach_slides(array $rows): array
{
    $ids = [];
    foreach ($rows as $r) {
        if ($r['media_type'] === 'SLIDESHOW') {
            $ids[] = (int) $r['id'];
        }
    }
    $by = [];
    if ($ids && sounds_ready()) {
        $in = implode(',', $ids); // integers only
        foreach (db()->query("SELECT post_id, media_path FROM moment_slides WHERE post_id IN ($in) ORDER BY post_id, position")->fetchAll() as $sl) {
            $by[(int) $sl['post_id']][] = $sl['media_path'];
        }
    }
    foreach ($rows as &$r) {
        $r['slides'] = $by[(int) $r['id']] ?? [];
    }
    unset($r);
    return $rows;
}

/** @return list<array<string,mixed>> newest first */
function get_event_moments(int $eventId, ?int $viewerId = null, int $limit = 60): array
{
    $limit = max(1, min(100, $limit));
    $stmt = db()->prepare(moment_select_sql() . " AND m.event_id = :event ORDER BY p.id DESC LIMIT $limit");
    $stmt->bindValue(':viewer', $viewerId ?? 0, PDO::PARAM_INT);
    $stmt->bindValue(':event', $eventId, PDO::PARAM_INT);
    $stmt->execute();
    return moment_attach_slides($stmt->fetchAll());
}

function get_moment(int $postId, ?int $viewerId = null): ?array
{
    $stmt = db()->prepare(moment_select_sql() . ' AND p.id = :id');
    $stmt->bindValue(':viewer', $viewerId ?? 0, PDO::PARAM_INT);
    $stmt->bindValue(':id', $postId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch();
    return $row ? moment_attach_slides([$row])[0] : null;
}

/** The shape the viewer script (and the share previews) use for one moment. */
function moment_public(array $m): array
{
    $slideshow = $m['media_type'] === 'SLIDESHOW';
    $sound = null;
    if (!empty($m['sound_id']) && ($m['sound_status'] ?? '') === 'ACTIVE' && !empty($m['sound_path'])) {
        $sound = [
            'id' => (int) $m['sound_id'],
            'title' => (string) $m['sound_title'],
            'artist' => (string) $m['sound_artist'],
            'src' => (string) $m['sound_path'],
            'bpm' => (float) $m['sound_bpm'],
            'offset' => (float) $m['sound_offset'],
            'duration' => (int) $m['sound_duration'],
            'start' => (float) $m['sound_start'],
            'mix' => (int) $m['sound_mix'],
        ];
    }
    return [
        'id' => (int) $m['id'],
        'type' => $slideshow ? 'slideshow' : ($m['media_type'] === 'VIDEO' ? 'video' : 'image'),
        'src' => (string) $m['media_path'],
        'poster' => $m['poster_path'] ?: null,
        'slides' => $slideshow ? array_values($m['slides'] ?? []) : [],
        'beats' => (int) ($m['slide_beats'] ?? 2),
        'fx' => strtolower((string) ($m['slide_fx'] ?? 'ZOOM')),
        'sound' => $sound,
        'promo' => (int) ($m['is_promo'] ?? 0) === 1,
        'buyBar' => (int) ($m['buy_bar'] ?? 0) === 1,
        'focus' => (int) $m['focus_x'],
        'fit' => $m['fit_mode'] === 'FIT' ? 'fit' : 'fill',
        'caption' => (string) ($m['caption'] ?? ''),
        'duration' => $m['duration_seconds'] !== null ? (int) $m['duration_seconds'] : null,
        'views' => (int) $m['view_count'],
        'shares' => (int) $m['share_count'],
        'reactions' => (int) $m['reaction_count'],
        'comments' => (int) $m['comment_count'],
        'mine' => $m['my_reaction'] ?: null,
        'commentsOn' => (int) $m['comments_enabled'] === 1,
        'when' => community_time_ago((string) $m['created_at']),
    ];
}
/** "1.2K" style counts for tiles and the viewer rail. */
function moment_compact(int $n): string
{
    if ($n >= 1000000) {
        return rtrim(rtrim(number_format($n / 1000000, 1), '0'), '.') . 'M';
    }
    if ($n >= 1000) {
        return rtrim(rtrim(number_format($n / 1000, 1), '0'), '.') . 'K';
    }
    return (string) $n;
}

/**
 * Validates and stores one moment file. Never trusts the browser's filename, extension or
 * MIME type: photos are sniffed with getimagesize(), videos by magic bytes through finfo.
 * $isUpload=false is the test seam (a plain file on disk instead of an HTTP upload).
 *
 * @return array{ok:bool, type?:string, path?:string, error?:string}
 */
function moment_store_media(array $file, bool $isUpload = true): array
{
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'error' => 'Choose a photo or video first.'];
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        return ['ok' => false, 'error' => 'That file is too large for this server. Videos can be up to ' . round(moment_video_max_bytes() / 1048576) . ' MB.'];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => "We couldn't upload that file. Please try again."];
    }
    $tmp = (string) $file['tmp_name'];
    if ($isUpload && !is_uploaded_file($tmp)) {
        return ['ok' => false, 'error' => "That upload couldn't be verified. Please try again."];
    }
    $size = (int) $file['size'];

    $info = @getimagesize($tmp);
    if ($info !== false) {
        $ext = MOMENT_IMAGE_EXTENSIONS[$info[2]] ?? null;
        if ($ext === null) {
            return ['ok' => false, 'error' => 'Please use a JPG, PNG or WEBP photo.'];
        }
        if ($size > MOMENT_MAX_IMAGE_BYTES) {
            return ['ok' => false, 'error' => 'Photos must be under 5 MB.'];
        }
        if ($info[0] > 8000 || $info[1] > 8000) {
            return ['ok' => false, 'error' => 'That photo is too large in pixels. Please use a smaller one.'];
        }
        $type = 'IMAGE';
    } else {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = (string) finfo_file($finfo, $tmp);
        finfo_close($finfo);
        $ext = MOMENT_VIDEO_EXTENSIONS[$mime] ?? null;
        if ($ext === null) {
            return ['ok' => false, 'error' => 'Please use an MP4, MOV (iPhone) or WebM video, or a JPG, PNG or WEBP photo.'];
        }
        $videoLimit = $isUpload ? moment_video_max_bytes() : MOMENT_VIDEO_CAP_BYTES;   // pieces join into one file first
        if ($size > $videoLimit) {
            return ['ok' => false, 'error' => 'Videos must be under ' . ($videoLimit >= 1073741824 ? round($videoLimit / 1073741824, 1) . ' GB' : round($videoLimit / 1048576) . ' MB') . '.'];
        }
        $type = 'VIDEO';
    }

    $dir = __DIR__ . '/../uploads/moments';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => "We couldn't prepare storage. Please try again."];
    }
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    $moved = $isUpload ? move_uploaded_file($tmp, $dir . '/' . $name) : rename($tmp, $dir . '/' . $name);
    if (!$moved) {
        return ['ok' => false, 'error' => "We couldn't save that file. Please try again."];
    }
    // 11/27: a video a browser recorded is a "fragmented" MP4 that many phones cannot play from a link: rewrite it as a normal MP4
    // (same picture and sound bytes, no quality change). Any other file is left exactly as it was uploaded.
    if ($type === 'VIDEO' && $ext === 'mp4' && function_exists('mp4_defragment_in_place')) {
        try {
            $fix = mp4_defragment_in_place($dir . '/' . $name);
            if (!$fix['ok']) {
                error_log('[moments] could not rewrite a fragmented MP4 (' . $name . '): ' . ($fix['error'] ?? '?'));
            }
        } catch (Throwable $e) {
            error_log('[moments] mp4 rewrite: ' . $e->getMessage());
        }
    }
    return ['ok' => true, 'type' => $type, 'path' => '/uploads/moments/' . $name];
}

/**
 * Repairs videos already posted that are fragmented MP4s (made by a browser before 11/27): each is rewritten as a normal MP4 in
 * place, same address, same quality. Run by the background job (cron/process-gifts.php); a few per run so a run stays short.
 * @return array{checked:int, fixed:int, failed:int}
 */
function moment_repair_fragmented(int $limit = 5): array
{
    $out = ['checked' => 0, 'fixed' => 0, 'failed' => 0];
    if (!moments_ready() || !function_exists('mp4_is_fragmented')) {
        return $out;
    }
    $rows = db()->query("SELECT post_id, media_path FROM event_moments WHERE media_type = 'VIDEO' AND media_path LIKE '/uploads/moments/%.mp4' ORDER BY post_id DESC")->fetchAll();
    foreach ($rows as $r) {
        if ($out['fixed'] + $out['failed'] >= $limit) {
            break;
        }
        if (!preg_match('#^/uploads/moments/[a-f0-9]{32}\.mp4$#', (string) $r['media_path'])) {
            continue;
        }
        $path = __DIR__ . '/../public' . $r['media_path'];
        $out['checked']++;
        if (!is_file($path) || !mp4_is_fragmented($path)) {
            continue;
        }
        $fix = mp4_defragment_in_place($path);
        if ($fix['ok'] && !empty($fix['changed'])) {
            $out['fixed']++;
            if (!empty($fix['seconds'])) {
                db()->prepare('UPDATE event_moments SET duration_seconds = ? WHERE post_id = ? AND (duration_seconds IS NULL OR duration_seconds = 0)')->execute([(int) round($fix['seconds']), (int) $r['post_id']]);
            }
        } else {
            $out['failed']++;
            error_log('[moments] repair of post ' . (int) $r['post_id'] . ' failed: ' . ($fix['error'] ?? '?'));
        }
    }
    return $out;
}

/** A small JPEG cover frame the browser captured from the video. Optional; returns null path on any problem. */
function moment_store_poster(?array $file, bool $isUpload = true): ?string
{
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return null;
    }
    $tmp = (string) $file['tmp_name'];
    if (($isUpload && !is_uploaded_file($tmp)) || (int) $file['size'] > MOMENT_POSTER_MAX_BYTES) {
        return null;
    }
    $info = @getimagesize($tmp);
    $ext = $info !== false ? (MOMENT_IMAGE_EXTENSIONS[$info[2]] ?? null) : null;
    if ($ext === null || $info[0] > 2000 || $info[1] > 2000) {
        return null;
    }
    $dir = __DIR__ . '/../uploads/moments';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        return null;
    }
    $name = bin2hex(random_bytes(16)) . '-cover.' . $ext;
    $moved = $isUpload ? move_uploaded_file($tmp, $dir . '/' . $name) : rename($tmp, $dir . '/' . $name);
    return $moved ? '/uploads/moments/' . $name : null;
}

/** Deletes a stored moment file, only ever inside the moments folder. */
function moment_delete_file(?string $publicPath): void
{
    if (!$publicPath) {
        return;
    }
    $full = __DIR__ . '/../uploads/moments/' . basename($publicPath);
    if (is_file($full)) {
        unlink($full);
    }
}

/**
 * Normalises $_FILES['photos'] (multi-file shape) into a list of single-file arrays.
 * @return list<array<string,mixed>>
 */
function moment_normalize_files(?array $files): array
{
    if (!$files || !isset($files['name'])) {
        return [];
    }
    if (!is_array($files['name'])) {
        return [$files];
    }
    $out = [];
    foreach (array_keys($files['name']) as $i) {
        $out[] = ['name' => $files['name'][$i], 'type' => $files['type'][$i] ?? '', 'tmp_name' => $files['tmp_name'][$i], 'error' => $files['error'][$i], 'size' => $files['size'][$i]];
    }
    return $out;
}

/**
 * Works out the sound settings of a new or edited moment. Either an existing sound the person may use
 * (sound_id) or a brand-new upload ('own_audio' in $opts, with the browser's beat analysis).
 * @return array{ok:bool, sound_id?:?int, start?:float, mix?:int, beats?:int, fx?:string, new_sound?:?int, error?:string}
 */
function moment_resolve_sound(array $user, array $opts, bool $isUpload): array
{
    $beats = (int) ($opts['slide_beats'] ?? 2);
    $beats = in_array($beats, MOMENT_SLIDE_BEATS, true) ? $beats : 2;
    $fx = strtoupper((string) ($opts['slide_fx'] ?? 'ZOOM'));
    $fx = in_array($fx, MOMENT_SLIDE_FX, true) ? $fx : 'ZOOM';
    $out = ['ok' => true, 'sound_id' => null, 'start' => 0.0, 'mix' => max(0, min(100, (int) ($opts['sound_mix'] ?? 70))), 'beats' => $beats, 'fx' => $fx, 'new_sound' => null];

    if (!empty($opts['own_audio']) && ($opts['own_audio']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $made = create_sound($user, $opts['own_audio'], (string) ($opts['own_title'] ?? ''), (string) ($opts['own_artist'] ?? ''), (float) ($opts['own_bpm'] ?? 100), (float) ($opts['own_offset'] ?? 0), (int) ($opts['own_duration'] ?? 0), 'USER', null, !empty($opts['rights']), $isUpload);
        if (!$made['ok']) {
            return $made;
        }
        $out['sound_id'] = $out['new_sound'] = $made['id'];
    } elseif (!empty($opts['sound_id'])) {
        $sound = get_sound((int) $opts['sound_id']);
        if (!$sound || !can_use_sound($user, $sound)) {
            return ['ok' => false, 'error' => 'That sound is not available.'];
        }
        $out['sound_id'] = (int) $sound['id'];
    }
    if ($out['sound_id'] !== null) {
        $sound = get_sound($out['sound_id']);
        $max = max(0.0, (float) $sound['duration_seconds'] - 1);
        $start = max(0.0, min($max > 0 ? $max : 600.0, (float) ($opts['sound_start'] ?? 0)));
        // Snap the start onto a beat so slide changes (counted from here) land on the music's beats.
        $spb = 60 / max(40.0, (float) $sound['bpm']);
        $offset = (float) $sound['beat_offset'];
        $start = $start <= $offset ? $offset : $offset + round(($start - $offset) / $spb) * $spb;
        $out['start'] = round(max(0.0, min($max > 0 ? $max : 600.0, $start)), 2);
    }
    return $out;
}

/**
 * Adds a moment to an event: one video, one photo, or a slideshow of 2-10 photos, optionally with a sound.
 * $file is the $_FILES entry for a video/photo; for a slideshow pass an empty $file and 'photos' in $opts.
 * $opts: photos, sound_id | own_audio(+own_title/own_artist/own_bpm/own_offset/own_duration/rights),
 *        sound_start, sound_mix, slide_beats, slide_fx.
 * @return array{ok:bool, id?:int, error?:string}
 */
function create_moment(array $event, array $user, array $file, ?array $poster, string $caption, int $focusX = 50, string $fit = 'FILL', ?int $duration = null, bool $isUpload = true, array $opts = []): array
{
    if (($event['status'] ?? '') !== 'PUBLISHED') {
        return ['ok' => false, 'error' => 'Moments can be added once the event is published.'];
    }
    if (!can_moderate_event($user, $event)) {
        return ['ok' => false, 'error' => 'Only the organizer and their team can add moments.'];
    }
    // Socials is a paid plan: the event's organizer needs an active plan (or the free month) to post.
    if (function_exists('socials_can_post_event') && !socials_can_post_event($event, $user)) {
        return ['ok' => false, 'error' => socials_paywall_message(), 'paywall' => true];
    }
    $caption = community_clean_text($caption);
    if (mb_strlen($caption) > MOMENT_CAPTION_MAX) {
        return ['ok' => false, 'error' => 'That caption is too long (limit ' . MOMENT_CAPTION_MAX . ' characters).'];
    }
    $recent = db()->prepare("SELECT COUNT(*) FROM event_posts WHERE author_id = ? AND post_type = 'MOMENT' AND created_at >= (NOW() - INTERVAL 1 HOUR)");
    $recent->execute([(int) $user['id']]);
    if ((int) $recent->fetchColumn() >= MOMENT_RATE_LIMIT) {
        return ['ok' => false, 'error' => "You're adding moments too quickly. Please wait a few minutes."];
    }

    $photos = moment_normalize_files($opts['photos'] ?? null);
    $photos = array_values(array_filter($photos, static fn ($p) => ($p['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE));
    $wantsSlideshow = count($photos) >= 2;
    if ($photos && count($photos) > MOMENT_MAX_SLIDES) {
        return ['ok' => false, 'error' => 'A slideshow can have up to ' . MOMENT_MAX_SLIDES . ' photos.'];
    }
    if (!$wantsSlideshow && count($photos) === 1) {
        $file = $photos[0]; // a single photo is simply a photo moment
    }
    $hasSoundInput = !empty($opts['sound_id']) || (!empty($opts['own_audio']) && ($opts['own_audio']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE);
    if ($hasSoundInput && !sounds_ready()) {
        return ['ok' => false, 'error' => 'Sounds are not switched on yet.'];
    }

    // 1. store the media (and remember every path so a failure cleans up after itself)
    $paths = [];
    $slidePaths = [];
    $isVideo = false;
    $cleanup = static function () use (&$paths): void {
        foreach ($paths as $p) {
            moment_delete_file($p);
        }
    };
    if ($wantsSlideshow) {
        foreach ($photos as $ph) {
            $one = moment_store_media($ph, $isUpload);
            if ($one['ok']) {
                $paths[] = $one['path']; // tracked first so a refusal below removes it too
            }
            if (!$one['ok'] || $one['type'] !== 'IMAGE') {
                $cleanup();
                return $one['ok'] ? ['ok' => false, 'error' => 'Slideshows are made of photos only.'] : $one;
            }
            $slidePaths[] = $one['path'];
        }
        $type = 'SLIDESHOW';
        $mediaPath = $slidePaths[0];
    } else {
        $stored = moment_store_media($file, $isUpload);
        if (!$stored['ok']) {
            return $stored;
        }
        $paths[] = $stored['path'];
        $type = $stored['type'];
        $mediaPath = $stored['path'];
        $isVideo = $type === 'VIDEO';
    }

    // 2. limits per type
    $counts = db()->prepare("SELECT m.media_type, COUNT(*) FROM event_moments m JOIN event_posts p ON p.id = m.post_id WHERE m.event_id = ? AND p.status <> 'DELETED' GROUP BY m.media_type");
    $counts->execute([(int) $event['id']]);
    $have = $counts->fetchAll(PDO::FETCH_KEY_PAIR);
    $cap = ['VIDEO' => MOMENT_MAX_VIDEOS, 'IMAGE' => MOMENT_MAX_PHOTOS, 'SLIDESHOW' => MOMENT_MAX_SLIDESHOWS][$type];
    if ((int) ($have[$type] ?? 0) >= $cap) {
        $cleanup();
        return ['ok' => false, 'error' => 'This event already has the maximum of ' . $cap . ' ' . ['VIDEO' => 'videos', 'IMAGE' => 'photos', 'SLIDESHOW' => 'slideshows'][$type] . '. Delete one to add another.'];
    }
    if ($duration !== null && $duration > MOMENT_MAX_SECONDS && $isVideo) {
        $cleanup();
        return ['ok' => false, 'error' => 'Videos can be up to ' . (MOMENT_MAX_SECONDS % 60 === 0 ? (MOMENT_MAX_SECONDS / 60) . ' minutes' : MOMENT_MAX_SECONDS . ' seconds') . ' long.'];
    }
    $posterPath = $isVideo ? moment_store_poster($poster, $isUpload) : null;
    if ($posterPath) {
        $paths[] = $posterPath;
    }

    // 3. the sound (a new upload is stored here too)
    $snd = ['sound_id' => null, 'start' => 0.0, 'mix' => 70, 'beats' => 2, 'fx' => 'ZOOM', 'new_sound' => null];
    if (sounds_ready()) {
        $resolved = moment_resolve_sound($user, $opts, $isUpload);
        if (!$resolved['ok']) {
            $cleanup();
            return $resolved;
        }
        $snd = $resolved;
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO event_posts (event_id, author_id, post_type, body, comments_enabled) VALUES (?, ?, 'MOMENT', ?, 1)")
            ->execute([(int) $event['id'], (int) $user['id'], $caption !== '' ? $caption : null]);
        $postId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO event_moments (post_id, event_id, media_type, media_path, poster_path, focus_x, fit_mode, duration_seconds) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$postId, (int) $event['id'], $type, $mediaPath, $posterPath, max(0, min(100, $focusX)), $fit === 'FIT' ? 'FIT' : 'FILL', $duration !== null ? max(0, min(65000, $duration)) : null]);
        if (sounds_ready()) {
            $pdo->prepare('UPDATE event_moments SET sound_id = ?, sound_start = ?, sound_mix = ?, slide_beats = ?, slide_fx = ? WHERE post_id = ?')
                ->execute([$snd['sound_id'], $snd['start'], $snd['mix'], $snd['beats'], $snd['fx'], $postId]);
            $slideStmt = $pdo->prepare('INSERT INTO moment_slides (post_id, position, media_path) VALUES (?, ?, ?)');
            foreach ($slidePaths as $i => $sp) {
                $slideStmt->execute([$postId, $i, $sp]);
            }
        }
        if (!empty($opts['draft']) && moments_draft_ready()) {
            $pdo->prepare('UPDATE event_moments SET is_draft = 1 WHERE post_id = ?')->execute([$postId]);
        }
        if (moments_sales_ready()) {
            $promo = !empty($opts['promo']) ? 1 : 0;
            $buyBar = array_key_exists('buy_bar', $opts) ? (!empty($opts['buy_bar']) ? 1 : 0) : $promo; // promo videos get the bar unless switched off
            $pdo->prepare('UPDATE event_moments SET is_promo = ?, buy_bar = ? WHERE post_id = ?')->execute([$promo, $buyBar, $postId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        $cleanup();
        if (!empty($snd['new_sound'])) {
            remove_sound($user, (int) $snd['new_sound']);
        }
        throw $e;
    }

    if (empty($opts['draft'])) {
        try {
            notify_event_followers_of_moment($event, $caption);
        } catch (Throwable $e) {
            error_log('[moments] follower notification failed: ' . $e->getMessage());
        }
    }
    return ['ok' => true, 'id' => $postId];
}
/** At most one "new moment" notification per event every 3 hours. */
function notify_event_followers_of_moment(array $event, string $caption): void
{
    $link = '/event.php?slug=' . urlencode($event['slug']) . '#moments';
    $recent = db()->prepare("SELECT 1 FROM notifications WHERE type = 'event_moment' AND link = ? AND created_at >= (NOW() - INTERVAL 3 HOUR) LIMIT 1");
    $recent->execute([$link]);
    if ($recent->fetchColumn()) {
        return;
    }
    $snippet = mb_substr(preg_replace('/\s+/', ' ', $caption) ?? '', 0, 200);
    db()->prepare("
        INSERT INTO notifications (user_id, type, title, body, link)
        SELECT f.user_id, 'event_moment', ?, ?, ?
        FROM event_follows f WHERE f.event_id = ? AND f.user_id <> ?
        LIMIT 5000
    ")->execute(['New moment: ' . mb_substr((string) $event['title'], 0, 120), $snippet, $link, (int) $event['id'], (int) $event['organizer_id']]);
    if (function_exists('push_enqueue_followers')) {
        push_enqueue_followers((int) $event['id'], (int) $event['organizer_id'], 'social', 'New moment: ' . mb_substr((string) $event['title'], 0, 120), $snippet, push_route($link), 'mom:' . (int) $event['id'] . ':' . date('YmdH'));
    }
}

/**
 * Caption, framing, comments switch, and (after migration 018) the sound and slideshow pace.
 * $opts: sound_id (0 = none), sound_start, sound_mix, slide_beats, slide_fx.
 * @return array{ok:bool, error?:string}
 */
function update_moment(array $user, int $postId, string $caption, int $focusX, string $fit, bool $commentsEnabled, array $opts = []): array
{
    $post = get_post($postId);
    if (!$post || $post['post_type'] !== 'MOMENT' || $post['status'] === 'DELETED') {
        return ['ok' => false, 'error' => 'Moment not found.'];
    }
    if (!can_moderate_event($user, get_event_for_post($post))) {
        return ['ok' => false, 'error' => "You can't change this moment."];
    }
    $caption = community_clean_text($caption);
    if (mb_strlen($caption) > MOMENT_CAPTION_MAX) {
        return ['ok' => false, 'error' => 'That caption is too long (limit ' . MOMENT_CAPTION_MAX . ' characters).'];
    }
    $sound = null;
    if (sounds_ready() && array_key_exists('sound_id', $opts)) {
        $sound = moment_resolve_sound($user, ['sound_id' => (int) $opts['sound_id'] ?: null, 'sound_start' => $opts['sound_start'] ?? 0, 'sound_mix' => $opts['sound_mix'] ?? 70, 'slide_beats' => $opts['slide_beats'] ?? 2, 'slide_fx' => $opts['slide_fx'] ?? 'ZOOM'], false);
        if (!$sound['ok']) {
            return $sound;
        }
    }
    db()->prepare('UPDATE event_posts SET body = ?, comments_enabled = ? WHERE id = ?')->execute([$caption !== '' ? $caption : null, $commentsEnabled ? 1 : 0, $postId]);
    db()->prepare('UPDATE event_moments SET focus_x = ?, fit_mode = ? WHERE post_id = ?')->execute([max(0, min(100, $focusX)), $fit === 'FIT' ? 'FIT' : 'FILL', $postId]);
    if (moments_sales_ready() && array_key_exists('buy_bar', $opts)) {
        db()->prepare('UPDATE event_moments SET buy_bar = ? WHERE post_id = ?')->execute([!empty($opts['buy_bar']) ? 1 : 0, $postId]);
    }
    if ($sound) {
        db()->prepare('UPDATE event_moments SET sound_id = ?, sound_start = ?, sound_mix = ?, slide_beats = ?, slide_fx = ? WHERE post_id = ?')
            ->execute([$sound['sound_id'], $sound['start'], $sound['mix'], $sound['beats'], $sound['fx'], $postId]);
    }
    return ['ok' => true];
}

/**
 * Removes a moment from view (logged like any moderation action) and frees its files.
 * @return array{ok:bool, error?:string}
 */
function delete_moment(array $user, int $postId): array
{
    $post = get_post($postId);
    if (!$post || $post['post_type'] !== 'MOMENT') {
        return ['ok' => false, 'error' => 'Moment not found.'];
    }
    $row = db()->prepare('SELECT media_path, poster_path, legacy_media_id FROM event_moments WHERE post_id = ?');
    $row->execute([$postId]);
    $media = $row->fetch();
    $slides = [];
    if (sounds_ready()) {
        $sl = db()->prepare('SELECT media_path FROM moment_slides WHERE post_id = ?');
        $sl->execute([$postId]);
        $slides = $sl->fetchAll(PDO::FETCH_COLUMN);
    }
    $result = moderate_content($user, 'POST', $postId, 'DELETE');
    if (!$result['ok']) {
        return $result;
    }
    if ($media) {
        moment_delete_file($media['media_path']);
        moment_delete_file($media['poster_path']);
        foreach ($slides as $sp) {
            moment_delete_file($sp);
        }
        if ($slides) {
            db()->prepare('DELETE FROM moment_slides WHERE post_id = ?')->execute([$postId]);
        }
        db()->prepare("UPDATE event_moments SET media_path = '', poster_path = NULL, legacy_media_id = NULL WHERE post_id = ?")->execute([$postId]);
        if ($media['legacy_media_id']) {
            db()->prepare('DELETE FROM event_media WHERE id = ?')->execute([(int) $media['legacy_media_id']]); // keep the event form's gallery list in step
        }
    }
    return ['ok' => true];
}
/** Counts a view or a share. Callers throttle per visitor; guests count too. */
function record_moment_stat(int $postId, string $stat): bool
{
    $column = $stat === 'share' ? 'share_count' : 'view_count';
    $stmt = db()->prepare("UPDATE event_moments m JOIN event_posts p ON p.id = m.post_id SET m.$column = m.$column + 1 WHERE m.post_id = ? AND p.status = 'PUBLISHED'");
    $stmt->execute([$postId]);
    return $stmt->rowCount() > 0;
}

// ---- keeping the old event gallery (event_media) and moments in step ----

/** The event form still adds gallery files; each one also becomes a moment. */
function moment_sync_legacy_add(int $eventId, int $mediaId, string $type, string $path): void
{
    if (!moments_ready()) {
        return;
    }
    $organizer = db()->prepare('SELECT organizer_id FROM events WHERE id = ?');
    $organizer->execute([$eventId]);
    $organizerId = (int) $organizer->fetchColumn();
    if (!$organizerId) {
        return;
    }
    $pdo = db();
    $pdo->prepare("INSERT INTO event_posts (event_id, author_id, post_type, body, comments_enabled) VALUES (?, ?, 'MOMENT', NULL, 1)")->execute([$eventId, $organizerId]);
    $postId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO event_moments (post_id, event_id, media_type, media_path, legacy_media_id) VALUES (?, ?, ?, ?, ?)')
        ->execute([$postId, $eventId, $type === 'VIDEO' ? 'VIDEO' : 'IMAGE', $path, $mediaId]);
}

function moment_sync_legacy_remove(int $mediaId): void
{
    if (!moments_ready()) {
        return;
    }
    db()->prepare('DELETE p FROM event_posts p JOIN event_moments m ON m.post_id = p.id WHERE m.legacy_media_id = ?')->execute([$mediaId]);
}

// ---- the event page shelf ----

/** "0:38" for a video length. */
function moment_clock(?int $seconds): string
{
    if ($seconds === null) {
        return '';
    }
    return intdiv($seconds, 60) . ':' . str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
}

/** Inline style that frames a 9:16 crop around the chosen horizontal point. */
function moment_frame_style(array $m): string
{
    return 'object-position:' . (int) $m['focus_x'] . '% 50%';
}

/**
 * The Moments shelf: a row of tall 9:16 cards. Tapping one opens the viewer (assets/js/moments.js),
 * which reads the same moments from the JSON block rendered next to the shelf.
 *
 * @param list<array<string,mixed>> $moments rows from get_event_moments()
 */
function moments_shelf_html(array $moments, string $orgName, string $orgInitials): string
{
    $videos = 0;
    $photos = 0;
    foreach ($moments as $m) {
        $m['media_type'] === 'VIDEO' ? $videos++ : $photos++;
    }
    $summary = [];
    if ($videos) {
        $summary[] = $videos . ' video' . ($videos === 1 ? '' : 's');
    }
    if ($photos) {
        $summary[] = $photos . ' photo' . ($photos === 1 ? '' : 's');
    }

    $h = '<div class="mv-band"><div class="mv-head"><div><h2 class="ev-h2">Moments</h2><p>' . ev_h(implode(' and ', $summary)) . '</p></div>';
    if ($videos && $photos) {
        $h .= '<div class="mv-chips" role="group" aria-label="Filter moments"><button type="button" data-mv-filter="all" aria-pressed="true">All</button><button type="button" data-mv-filter="video" aria-pressed="false">Videos</button><button type="button" data-mv-filter="image" aria-pressed="false">Photos</button></div>';
    }
    $h .= '</div><div class="mv-stripwrap">'
        . '<button type="button" class="mv-nav mv-prev" aria-label="Scroll left"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M15 18l-6-6 6-6"/></svg></button>'
        . '<div class="mv-strip" id="mvStrip">';
    foreach ($moments as $m) {
        $video = $m['media_type'] === 'VIDEO';
        $slideshow = $m['media_type'] === 'SLIDESHOW';
        $hasSound = !empty($m['sound_id']) && (($m['sound_status'] ?? '') === 'ACTIVE');
        $fit = $m['fit_mode'] === 'FIT';
        $thumb = $video ? ($m['poster_path'] ?: null) : $m['media_path'];
        $caption = trim((string) ($m['caption'] ?? ''));
        $h .= '<button type="button" class="mv-card' . ($fit ? ' is-fit' : '') . '" data-moment="' . (int) $m['id'] . '" data-kind="' . ($video ? 'video' : ($slideshow ? 'slideshow' : 'image')) . '"'
            . ' aria-label="Open ' . ($video ? 'video' : 'photo') . ($caption !== '' ? ': ' . ev_h(mb_substr($caption, 0, 80)) : '') . '"'
            . ($fit && $thumb ? ' style="--mv-bg:url(\'' . ev_h($thumb) . '\')"' : '') . '>';
        if ($thumb) {
            $h .= '<img src="' . ev_h($thumb) . '" alt="" loading="lazy" style="' . ev_h(moment_frame_style($m)) . '">';
        } else {
            $h .= '<video src="' . ev_h($m['media_path']) . '#t=0.5" muted playsinline preload="metadata" tabindex="-1" aria-hidden="true" style="' . ev_h(moment_frame_style($m)) . '"></video>';
        }
        $h .= '<span class="mv-shade"></span>'
            . '<span class="mv-tag' . ($video ? '' : ' is-photo') . '">' . ($video
                ? '<svg width="11" height="11" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg> ' . ev_h(moment_compact((int) $m['view_count']))
                : ($slideshow ? '&#9638; ' . count($m['slides'] ?? []) . ' photos' : 'Photo')) . ($hasSound ? ' &middot; &#9835;' : '') . '</span>'
            . '<span class="mv-info">'
            . ($caption !== '' ? '<span class="mv-cap">' . ev_h($caption) . '</span>' : '')
            . ($hasSound ? '<span class="mv-snd">&#9835; ' . ev_h($m['sound_title']) . '</span>' : '')
            . '<span class="mv-by"><i>' . ev_h($orgInitials) . '</i>' . ev_h($orgName) . '</span>'
            . '<span class="mv-stats"><span>&#10084;&#65039; ' . ev_h(moment_compact((int) $m['reaction_count'])) . '</span><span>&#128172; ' . ev_h(moment_compact((int) $m['comment_count'])) . '</span><span>&#8599; ' . ev_h(moment_compact((int) $m['share_count'])) . '</span></span>'
            . '</span></button>';
    }
    $h .= '</div><button type="button" class="mv-nav mv-next" aria-label="Scroll right"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M9 18l6-6-6-6"/></svg></button></div></div>';
    return $h;
}

// ---- selling from a moment (migration 019) ----

/**
 * What the viewer's "Get tickets" bar and ticket picker need, or null when there is nothing to sell
 * (event over, no tickets on sale, or sold out). The urgency numbers are only given when they are true
 * and small enough to matter, so the page can show them without inventing anything.
 *
 * @return array<string,mixed>|null
 */
function moment_buy_info(array $event): ?array
{
    if (($event['status'] ?? '') !== 'PUBLISHED' || strtotime((string) $event['ends_at']) < time()) {
        return null;
    }
    $tiers = [];
    $left = 0;
    $capacity = 0;
    // Ticket counts reach the page only when the organizer chose to show them; otherwise each tier carries just
    // enough for the quantity buttons (they stop at 10 anyway).
    $showLeft = event_shows_tickets_left($event);
    $currency = 'UGX';
    foreach (get_ticket_types_for_event((int) $event['id']) as $t) {
        $remaining = max(0, (int) $t['quantity_total'] - (int) $t['quantity_sold']);
        $capacity += (int) $t['quantity_total'];
        if (!empty($t['sales_paused']) || $remaining === 0) {
            continue;
        }
        $left += $remaining;
        $currency = (string) $t['currency'];
        $tiers[] = ['id' => (int) $t['id'], 'name' => (string) $t['name'], 'price' => (float) $t['price'], 'left' => $showLeft ? $remaining : min($remaining, 10), 'limit' => tier_person_limit($t)];
    }
    if (!$tiers) {
        return null;
    }
    $starts = strtotime((string) $event['starts_at']);
    $days = null;
    $now = false;
    if ($starts !== false) {
        if ($starts > time()) {
            $d = (int) floor(($starts - time()) / 86400);
            $days = $d <= 7 ? $d : null;
        } else {
            $now = true;
        }
    }
    return [
        'slug' => (string) $event['slug'],
        'title' => (string) $event['title'],
        'when' => format_event_date_range($event['starts_at'], $event['ends_at']),
        'where' => event_is_online($event) ? (event_attend_mode($event) === 'ONLINE' ? event_online_label($event) : (string) ($event['venue_name'] ?? '') . ' + online') : (string) ($event['venue_name'] ?? ''),
        'currency' => $currency,
        'fee' => SERVICE_FEE_PER_TICKET,
        'from' => min(array_column($tiers, 'price')),
        'tiers' => $tiers,
        'left' => ($showLeft && ($left <= 50 || ($capacity > 0 && $left / $capacity <= 0.25))) ? $left : null,
        'showLeft' => $showLeft,
        'days' => $days,
        'now' => $now,
    ];
}

/** A visitor tapped "Get tickets" on a moment: count it once per visit and remember where they came from. */
function moment_record_tap(int $postId, bool $count = true): bool
{
    if (!moments_sales_ready()) {
        return false;
    }
    $stmt = db()->prepare("SELECT m.event_id FROM event_moments m JOIN event_posts p ON p.id = m.post_id WHERE m.post_id = ? AND p.status = 'PUBLISHED'");
    $stmt->execute([$postId]);
    $eventId = $stmt->fetchColumn();
    if ($eventId === false) {
        return false;
    }
    $_SESSION['moment_src'] = ['id' => $postId, 'event' => (int) $eventId, 'at' => time(), 'checkout_counted' => false];
    if ($count) {
        db()->prepare('UPDATE event_moments SET cta_taps = cta_taps + 1 WHERE post_id = ?')->execute([$postId]);
    }
    return true;
}

/** The checkout page opened for the event the visitor came from a moment about: count it once. */
function moment_record_checkout(int $eventId): void
{
    $src = $_SESSION['moment_src'] ?? null;
    if (!$src || (int) $src['event'] !== $eventId || time() - (int) $src['at'] > 86400 || !empty($src['checkout_counted']) || !moments_sales_ready()) {
        return;
    }
    db()->prepare('UPDATE event_moments SET checkouts = checkouts + 1 WHERE post_id = ?')->execute([(int) $src['id']]);
    $_SESSION['moment_src']['checkout_counted'] = true;
}

/** Credits a new order to the moment the buyer tapped within the last 24 hours (same event only). */
function moment_attribute_order(int $orderId, int $eventId): void
{
    $src = $_SESSION['moment_src'] ?? null;
    if (!$src || (int) $src['event'] !== $eventId || time() - (int) $src['at'] > 86400 || !moments_sales_ready()) {
        return;
    }
    db()->prepare('UPDATE orders SET source_moment_id = ? WHERE id = ? AND source_moment_id IS NULL')->execute([(int) $src['id'], $orderId]);
}

/**
 * What each moment did for sales: views, taps on Get tickets, checkouts started, tickets sold and ticket
 * revenue from paid orders credited to it. Newest first.
 * @return list<array<string,mixed>>
 */
function get_moment_results(int $eventId): array
{
    if (!moments_sales_ready()) {
        return [];
    }
    $stmt = db()->prepare("
        SELECT p.id, p.body AS caption, m.media_type, m.media_path, m.poster_path, m.is_promo, m.buy_bar, m.view_count, m.cta_taps, m.checkouts, p.created_at,
               (SELECT COUNT(*) FROM orders o WHERE o.source_moment_id = p.id) AS orders_started,
               (SELECT COALESCE(SUM(oi.quantity), 0) FROM orders o JOIN order_items oi ON oi.order_id = o.id WHERE o.source_moment_id = p.id AND o.status = 'PAID') AS tickets,
               (SELECT COALESCE(SUM(o.subtotal_amount), 0) FROM orders o WHERE o.source_moment_id = p.id AND o.status = 'PAID') AS revenue
        FROM event_moments m JOIN event_posts p ON p.id = m.post_id
        WHERE m.event_id = ? AND p.status = 'PUBLISHED' AND m.media_path <> ''" . (moments_draft_ready() ? ' AND m.is_draft = 0' : '') . "
        ORDER BY p.id DESC LIMIT 100");
    $stmt->execute([$eventId]);
    return $stmt->fetchAll();
}

// ---- drafts: uploaded in the background while the organizer writes the caption (migration 020) ----

/** A draft the person started on this event, or null. Drafts are private to whoever uploaded them. */
function get_moment_draft(int $postId, array $user): ?array
{
    if (!moments_draft_ready()) {
        return null;
    }
    $stmt = db()->prepare(moment_select_sql(true) . ' AND p.id = :id AND p.author_id = :me');
    $stmt->bindValue(':viewer', (int) $user['id'], PDO::PARAM_INT);
    $stmt->bindValue(':id', $postId, PDO::PARAM_INT);
    $stmt->bindValue(':me', (int) $user['id'], PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch();
    return $row ? moment_attach_slides([$row])[0] : null;
}

/** @return list<array<string,mixed>> the person's own unposted drafts for one event, newest first */
function get_user_drafts(int $eventId, array $user): array
{
    if (!moments_draft_ready()) {
        return [];
    }
    $stmt = db()->prepare(moment_select_sql(true) . ' AND m.event_id = :event AND p.author_id = :me ORDER BY p.id DESC LIMIT 20');
    $stmt->bindValue(':viewer', (int) $user['id'], PDO::PARAM_INT);
    $stmt->bindValue(':event', $eventId, PDO::PARAM_INT);
    $stmt->bindValue(':me', (int) $user['id'], PDO::PARAM_INT);
    $stmt->execute();
    return moment_attach_slides($stmt->fetchAll());
}

/** Removes a draft's files and rows for good (nothing was ever public). */
function moment_drop_draft_rows(int $postId): void
{
    $row = db()->prepare('SELECT media_path, poster_path FROM event_moments WHERE post_id = ?');
    $row->execute([$postId]);
    $m = $row->fetch();
    $paths = [];
    if ($m) {
        $paths = [$m['media_path'], $m['poster_path']];
    }
    if (sounds_ready()) {
        $sl = db()->prepare('SELECT media_path FROM moment_slides WHERE post_id = ?');
        $sl->execute([$postId]);
        $paths = array_merge($paths, $sl->fetchAll(PDO::FETCH_COLUMN));
    }
    db()->prepare("DELETE FROM event_posts WHERE id = ? AND post_type = 'MOMENT'")->execute([$postId]); // cascades the moment, slides, reactions
    foreach ($paths as $p) {
        moment_delete_file($p);
    }
}

/** @return array{ok:bool, error?:string} */
function discard_moment_draft(array $user, int $postId): array
{
    if (!get_moment_draft($postId, $user)) {
        return ['ok' => false, 'error' => 'Draft not found.'];
    }
    moment_drop_draft_rows($postId);
    return ['ok' => true];
}

/** Drafts nobody finished within a day are cleared out (run whenever a new one is started). */
function purge_stale_drafts(): int
{
    if (!moments_draft_ready()) {
        return 0;
    }
    $ids = db()->query("SELECT m.post_id FROM event_moments m WHERE m.is_draft = 1 AND m.created_at < (NOW() - INTERVAL 1 DAY) LIMIT 50")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        moment_drop_draft_rows((int) $id);
    }
    return count($ids);
}

/**
 * Posts a draft: sets the caption and options, makes it visible, and tells followers (once per 3 hours).
 * $opts as for update_moment (buy_bar, sound_id, sound_start, sound_mix, slide_beats, slide_fx), plus 'comments' (bool).
 * @return array{ok:bool, error?:string}
 */
function finish_moment_draft(array $user, int $postId, string $caption, array $opts = []): array
{
    $draft = get_moment_draft($postId, $user);
    if (!$draft) {
        return ['ok' => false, 'error' => 'Draft not found.'];
    }
    $post = get_post($postId);
    if (!$post || !can_moderate_event($user, get_event_for_post($post))) {
        return ['ok' => false, 'error' => "You can't post to this event."];
    }
    if (function_exists('socials_can_post_event') && !socials_can_post_event(get_event_for_post($post), $user)) {
        return ['ok' => false, 'error' => socials_paywall_message(), 'paywall' => true];
    }
    $updated = update_moment($user, $postId, $caption, (int) $draft['focus_x'], $draft['fit_mode'], array_key_exists('comments', $opts) ? !empty($opts['comments']) : true, $opts);
    if (!$updated['ok']) {
        return $updated;
    }
    db()->prepare('UPDATE event_moments SET is_draft = 0 WHERE post_id = ?')->execute([$postId]);
    $event = get_event_by_id((int) $draft['event_id']);
    if ($event) {
        try {
            notify_event_followers_of_moment($event, community_clean_text($caption));
        } catch (Throwable $e) {
            error_log('[moments] follower notification failed: ' . $e->getMessage());
        }
    }
    return ['ok' => true];
}