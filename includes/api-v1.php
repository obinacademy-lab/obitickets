<?php
declare(strict_types=1);

/**
 * The mobile app's API, version 1 (Phase A of the mobile roadmap, 12/01). Front controller: public/api/v1/index.php.
 *
 * Rules every /api/v1 route follows, so the app can rely on them:
 *  - JSON in, JSON out (UTF-8). Every response carries X-Request-Id and X-API-Version: 1 and is never cached.
 *  - Errors always look like {"error": {"code": "NOT_FOUND", "message": "...", "request_id": "..."}} with a real HTTP status.
 *    "code" is stable (the app switches on it); "message" is plain English that can be shown to a person.
 *  - Lists look like {"items": [...], "next_cursor": "..." | null}. A cursor is opaque and signed: the app passes it back as
 *    ?cursor=... unchanged. Page size is ?limit= (1-50).
 *  - Money is whole UGX integers. Times are ISO 8601 with the Kampala offset (+03:00).
 *  - No PHP session and no cookie: requests are stateless (login uses tokens, Phase C).
 *  - Requests are rate-limited per address; going over gives 429 RATE_LIMITED with Retry-After.
 *
 * The existing website and the older /api/*.php endpoints are not affected by anything in this file.
 */

const API_V1_VERSION = 1;
const API_V1_MAX_BODY_BYTES = 1024 * 1024;   // JSON bodies; file uploads get their own routes later
const API_V1_RATE_PER_MINUTE = 120;          // per address, all routes together (a busy app screen makes ~10 calls)
const API_V1_LOG_DAYS = 14;

/** The id of this request: the app's own X-Request-Id when it sends a sensible one, otherwise a new one. */
function api_v1_request_id(): string
{
    static $id = null;
    if ($id === null) {
        $given = (string) ($_SERVER['HTTP_X_REQUEST_ID'] ?? '');
        $id = preg_match('/^[A-Za-z0-9_-]{8,64}$/', $given) ? $given : bin2hex(random_bytes(8));
    }
    return $id;
}

/** Remembers request facts for the access log (route pattern, user once tokens exist, start time). */
function api_v1_ctx(?array $set = null): array
{
    static $ctx = ['route' => '(unmatched)', 'user_id' => null, 'started' => null];
    if ($set !== null) {
        $ctx = array_merge($ctx, $set);
    }
    $ctx['started'] ??= $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true);
    return $ctx;
}

/** Sends a JSON response and stops. */
function api_v1_send(int $status, array $payload, array $headers = []): never
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Request-Id: ' . api_v1_request_id());
        header('X-API-Version: ' . API_V1_VERSION);
        header_remove('X-Powered-By');
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
    }
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    api_v1_log($status);
    exit;
}

/** Sends an error in the one shape every route uses, and stops. */
function api_v1_error(int $status, string $code, string $message, array $headers = []): never
{
    api_v1_send($status, ['error' => ['code' => $code, 'message' => $message, 'request_id' => api_v1_request_id()]], $headers);
}

/** The route path without the /api/v1 prefix: "/health", "/events/12". Query string removed; no trailing slash. */
function api_v1_path(?string $uri = null): string
{
    $path = (string) parse_url($uri ?? (string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $path = rawurldecode($path);
    $pos = strpos($path, '/api/v1');
    $path = $pos === false ? $path : substr($path, $pos + 7);
    if (str_starts_with($path, '/index.php')) {
        $path = substr($path, 10);
    }
    $path = '/' . trim($path, '/');
    return preg_replace('#/+#', '/', $path) ?? '/';
}

/**
 * Finds the route for a method + path. Patterns use {id} (digits) and {slug} (lowercase letters, digits, dashes).
 * @param list<array{0:string,1:string,2:callable}> $routes
 * @return array{status:int, handler?:callable, params?:array<string,string>, pattern?:string, allow?:list<string>}
 */
function api_v1_match(array $routes, string $method, string $path): array
{
    $allowed = [];
    foreach ($routes as [$m, $pattern, $handler]) {
        $regex = '#^' . preg_replace(['#\{id\}#', '#\{slug\}#', '#\{([a-z_]+)\}#'], ['(?P<id>[0-9]{1,18})', '(?P<slug>[a-z0-9-]{1,120})', '(?P<$1>[^/]{1,120})'], $pattern) . '$#';
        if (!preg_match($regex, $path, $mm)) {
            continue;
        }
        if ($m !== $method) {
            $allowed[] = $m;
            continue;
        }
        return ['status' => 200, 'handler' => $handler, 'pattern' => $pattern, 'params' => array_filter($mm, 'is_string', ARRAY_FILTER_USE_KEY)];
    }
    return $allowed ? ['status' => 405, 'allow' => array_values(array_unique($allowed))] : ['status' => 404];
}

/** Runs the matching route (handler receives the path params) or answers 404 / 405. */
function api_v1_dispatch(array $routes, string $method, string $path): never
{
    $m = api_v1_match($routes, $method, $path);
    if ($m['status'] === 404) {
        api_v1_error(404, 'NOT_FOUND', 'There is nothing at this address.');
    }
    if ($m['status'] === 405) {
        api_v1_error(405, 'METHOD_NOT_ALLOWED', 'This address does not accept ' . $method . '.', ['Allow' => implode(', ', $m['allow'])]);
    }
    api_v1_ctx(['route' => $method . ' ' . $m['pattern']]);
    $result = ($m['handler'])($m['params']);
    api_v1_send(200, is_array($result) ? $result : []);
}

/**
 * Reads a JSON request body. Pure: the caller passes the raw body and Content-Type.
 * @return array{ok:true, data:array}|array{ok:false, status:int, code:string, message:string}
 */
function api_v1_parse_json(string $raw, ?string $contentType): array
{
    if (strlen($raw) > API_V1_MAX_BODY_BYTES) {
        return ['ok' => false, 'status' => 413, 'code' => 'BODY_TOO_LARGE', 'message' => 'The request is too large.'];
    }
    if (trim($raw) === '') {
        return ['ok' => true, 'data' => []];
    }
    if ($contentType === null || !preg_match('#^application/json\s*(;|$)#i', trim($contentType))) {
        return ['ok' => false, 'status' => 415, 'code' => 'UNSUPPORTED_MEDIA_TYPE', 'message' => 'Send the body as JSON (Content-Type: application/json).'];
    }
    try {
        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return ['ok' => false, 'status' => 400, 'code' => 'INVALID_JSON', 'message' => 'The request body is not valid JSON.'];
    }
    if (!is_array($data) || ($data !== [] && array_is_list($data))) {
        return ['ok' => false, 'status' => 400, 'code' => 'INVALID_JSON', 'message' => 'The request body must be a JSON object.'];
    }
    return ['ok' => true, 'data' => $data];
}

/** The JSON body of this request, or a 4xx error response. */
function api_v1_body(): array
{
    $raw = (string) file_get_contents('php://input', false, null, 0, API_V1_MAX_BODY_BYTES + 1);
    $r = api_v1_parse_json($raw, $_SERVER['CONTENT_TYPE'] ?? null);
    if (!$r['ok']) {
        api_v1_error($r['status'], $r['code'], $r['message']);
    }
    return $r['data'];
}

// ---------------------------------------------------------------------------------------------------- cursors + paging

function api_v1_b64u_encode(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function api_v1_b64u_decode(string $s): ?string
{
    if (!preg_match('/^[A-Za-z0-9_-]*$/', $s)) {
        return null;
    }
    $d = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    return $d === false ? null : $d;
}

function api_v1_cursor_key(): string
{
    return hash('sha256', 'obitickets-api-v1-cursor|' . (defined('APP_SECRET') ? APP_SECRET : ''), true);
}

/** An opaque, signed cursor for "the next page starts after this". The app cannot read or forge it. */
function api_v1_cursor_encode(array $position): string
{
    $body = api_v1_b64u_encode((string) json_encode($position));
    return $body . '.' . api_v1_b64u_encode(substr(hash_hmac('sha256', $body, api_v1_cursor_key(), true), 0, 16));
}

/** The position inside a cursor, or null when it is missing, damaged or forged. */
function api_v1_cursor_decode(?string $cursor): ?array
{
    if ($cursor === null || $cursor === '' || strlen($cursor) > 512 || substr_count($cursor, '.') !== 1) {
        return null;
    }
    [$body, $sig] = explode('.', $cursor);
    $want = api_v1_b64u_encode(substr(hash_hmac('sha256', $body, api_v1_cursor_key(), true), 0, 16));
    if (!hash_equals($want, $sig)) {
        return null;
    }
    $json = api_v1_b64u_decode($body);
    $data = $json === null ? null : json_decode($json, true);
    return is_array($data) ? $data : null;
}

/** ?cursor= of this request: null for the first page, the position for later pages, 400 when it was tampered with. */
function api_v1_cursor_param(): ?array
{
    $c = $_GET['cursor'] ?? null;
    if ($c === null || $c === '') {
        return null;
    }
    $pos = api_v1_cursor_decode((string) $c);
    if ($pos === null) {
        api_v1_error(400, 'INVALID_CURSOR', 'This page link has expired. Load the list again from the start.');
    }
    return $pos;
}

/** ?limit= clamped to 1..$max. */
function api_v1_limit_param(int $default = 20, int $max = 50): int
{
    $n = filter_var($_GET['limit'] ?? $default, FILTER_VALIDATE_INT);
    return max(1, min($max, $n === false ? $default : (int) $n));
}

/** A list response: items plus the cursor for the next page (null on the last page). */
function api_v1_list(array $items, ?array $nextPosition): array
{
    return ['items' => array_values($items), 'next_cursor' => $nextPosition === null ? null : api_v1_cursor_encode($nextPosition)];
}

/** A database DATETIME (Kampala time) as ISO 8601, or null. */
function api_v1_time(?string $dbTime): ?string
{
    if ($dbTime === null || $dbTime === '' || str_starts_with($dbTime, '0000')) {
        return null;
    }
    try {
        return (new DateTimeImmutable($dbTime, new DateTimeZone(date_default_timezone_get())))->format(DATE_ATOM);
    } catch (Throwable $e) {
        return null;
    }
}

// ---------------------------------------------------------------------------------------------------- rate limit + log

/** Are the Phase A tables there (migration 053)? Everything here keeps working without them, just unlimited and unlogged. */
function api_v1_tables_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) db()->query("SHOW TABLES LIKE 'api_rate_limits'")->fetchColumn();
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/** Hashes an address so the log never stores a raw IP. */
function api_v1_ip_hash(string $ip): string
{
    return substr(hash('sha256', 'api-v1-ip|' . $ip . '|' . (defined('APP_SECRET') ? APP_SECRET : '')), 0, 32);
}

/**
 * Counts one request against $bucket (e.g. "ip:<hash>") in the current minute. Over $limit: 429 with Retry-After.
 * Returns the remaining count. $now is for tests.
 */
function api_v1_rate_limit(string $bucket, int $limit = API_V1_RATE_PER_MINUTE, ?int $now = null): int
{
    if (!api_v1_tables_ready()) {
        return $limit;
    }
    $now ??= time();
    $window = intdiv($now, 60) * 60;
    $hits = api_v1_counter_hit($bucket, 60, $now);
    if ($hits === null) {
        return $limit;   // never lock the app out because the counter failed
    }
    $remaining = max(0, $limit - $hits);
    if (!headers_sent()) {
        header('X-RateLimit-Limit: ' . $limit);
        header('X-RateLimit-Remaining: ' . $remaining);
    }
    if ($hits > $limit) {
        api_v1_error(429, 'RATE_LIMITED', 'Too many requests. Please wait a moment and try again.', ['Retry-After' => (string) max(1, $window + 60 - $now)]);
    }
    return $remaining;
}

/**
 * Adds one to a counter for the current fixed window of $windowSec seconds (60 = per minute, 900 = per 15 minutes) and
 * returns the new count, or null when counting is unavailable (tables missing, database hiccup). The window length is
 * part of the key, so per-minute and per-15-minute counters for the same bucket never mix.
 */
function api_v1_counter_hit(string $bucket, int $windowSec, ?int $now = null): ?int
{
    if (!api_v1_tables_ready()) {
        return null;
    }
    $now ??= time();
    $window = intdiv($now, $windowSec) * $windowSec;
    $key = hash('sha256', $windowSec === 60 ? $bucket : $windowSec . '|' . $bucket);
    try {
        $pdo = db();
        $pdo->prepare('INSERT INTO api_rate_limits (bucket_key, window_start, hits) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE hits = hits + 1')->execute([$key, $window]);
        $st = $pdo->prepare('SELECT hits FROM api_rate_limits WHERE bucket_key = ? AND window_start = ?');
        $st->execute([$key, $window]);
        return (int) $st->fetchColumn();
    } catch (Throwable $e) {
        error_log('[api-v1] counter unavailable: ' . $e->getMessage());
        return null;
    }
}

/** The current count of a counter without adding to it (0 when unavailable). */
function api_v1_counter_value(string $bucket, int $windowSec, ?int $now = null): int
{
    if (!api_v1_tables_ready()) {
        return 0;
    }
    $now ??= time();
    $key = hash('sha256', $windowSec === 60 ? $bucket : $windowSec . '|' . $bucket);
    try {
        $st = db()->prepare('SELECT hits FROM api_rate_limits WHERE bucket_key = ? AND window_start = ?');
        $st->execute([$key, intdiv($now, $windowSec) * $windowSec]);
        return (int) $st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/** Seconds until the current window of $windowSec ends (for Retry-After). */
function api_v1_window_left(int $windowSec, ?int $now = null): int
{
    $now ??= time();
    return max(1, intdiv($now, $windowSec) * $windowSec + $windowSec - $now);
}

/** One line per request in api_request_log: route pattern (never the raw path or query), status, time taken. */
function api_v1_log(int $status): void
{
    static $done = false;
    if ($done || PHP_SAPI === 'cli' || !api_v1_tables_ready()) {
        return;
    }
    $done = true;
    $ctx = api_v1_ctx();
    try {
        db()->prepare('INSERT INTO api_request_log (request_id, method, route, status, duration_ms, ip_hash, user_id) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([
            api_v1_request_id(),
            substr((string) ($_SERVER['REQUEST_METHOD'] ?? ''), 0, 8),
            substr((string) $ctx['route'], 0, 120),
            $status,
            (int) round((microtime(true) - (float) $ctx['started']) * 1000),
            api_v1_ip_hash(ipguard_client_ip()),
            $ctx['user_id'],
        ]);
    } catch (Throwable $e) {
        error_log('[api-v1] request log failed: ' . $e->getMessage());
    }
}

/** Old rate-limit windows and log lines are removed (cron). Returns rows removed. */
function api_v1_housekeeping(): int
{
    if (!api_v1_tables_ready()) {
        return 0;
    }
    $pdo = db();
    $n = $pdo->exec('DELETE FROM api_rate_limits WHERE window_start < ' . (time() - 7200));   // longest window is 1 hour
    $n += $pdo->exec('DELETE FROM api_request_log WHERE created_at < NOW() - INTERVAL ' . API_V1_LOG_DAYS . ' DAY LIMIT 20000');
    if (function_exists('api_auth_housekeeping')) {
        $n += api_auth_housekeeping();
    }
    if (!function_exists('api_orders_housekeeping') && is_file(__DIR__ . '/api-orders.php')) {
        require_once __DIR__ . '/api-orders.php';
    }
    if (function_exists('api_orders_housekeeping')) {
        $n += api_orders_housekeeping();
    }
    if (function_exists('push_worker_run')) {
        try {
            $w = push_worker_run();
            $n += (int) $w['sent']['sent'] + (int) $w['purged'];
        } catch (Throwable $e) {
            error_log('[push] worker: ' . $e->getMessage());
        }
    }
    return (int) $n;
}

// ---------------------------------------------------------------------------------------------------- routes

/** GET /health: is the API up and can it reach the database? Used by the app on start and by uptime checks. */
function api_v1_health(): array
{
    $db = 'ok';
    try {
        db()->query('SELECT 1')->fetchColumn();
    } catch (Throwable $e) {
        $db = 'unavailable';
    }
    $body = ['status' => $db === 'ok' ? 'ok' : 'degraded', 'api_version' => API_V1_VERSION, 'server_time' => (new DateTimeImmutable('now'))->format(DATE_ATOM), 'database' => $db];
    if ($db !== 'ok') {
        api_v1_send(503, $body, ['Retry-After' => '30']);
    }
    return $body;
}

/** @return list<array{0:string,1:string,2:callable}> every v1 route */
function api_v1_routes(): array
{
    $routes = [
        ['GET', '/', fn () => ['api_version' => API_V1_VERSION, 'health' => '/api/v1/health']],
        ['GET', '/health', fn () => api_v1_health()],
    ];
    if (function_exists('api_auth_routes')) {   // Phase C: sign-in (includes/api-auth.php)
        $routes = array_merge($routes, api_auth_routes());
    }
    if (function_exists('api_discover_routes')) {   // Phase D: events, search, saved (includes/api-discover.php)
        $routes = array_merge($routes, api_discover_routes());
    }
    if (function_exists('api_orders_routes')) {   // Phase E: quote, order, pay, payment status (includes/api-orders.php)
        $routes = array_merge($routes, api_orders_routes());
    }
    if (function_exists('api_socials_routes')) {   // Phase G1: Socials feed, comments, reactions, follows (includes/api-socials.php)
        $routes = array_merge($routes, api_socials_routes());
    }
    if (function_exists('api_chat_routes')) {   // Phase G2: people, follows and private messages (includes/api-chat.php)
        $routes = array_merge($routes, api_chat_routes());
    }
    if (function_exists('api_tickets_routes')) {   // Phase F: My Tickets, send to a friend, accept, join, offline (includes/api-tickets.php)
        $routes = array_merge($routes, api_tickets_routes());
    }
    if (function_exists('api_wallet_routes')) {   // Phase H1: OBI COINS wallet and OBI GIFTS (includes/api-wallet.php)
        $routes = array_merge($routes, api_wallet_routes());
    }
    if (function_exists('api_market_routes')) {   // Phase H2: OBI MARKET for the customer (includes/api-market.php)
        $routes = array_merge($routes, api_market_routes());
    }
    if (function_exists('api_org_events_routes')) {   // Phase H4: events and ticket types for organizers (includes/api-org-events.php)
        $routes = array_merge($routes, api_org_events_routes());
    }
    if (function_exists('api_org_audience_routes')) {   // Phase H5a: attendees, interested people and analytics for organizers (includes/api-org-audience.php)
        $routes = array_merge($routes, api_org_audience_routes());
    }
    if (function_exists('api_org_account_routes')) {   // Phase H5b: team, settings, password and failed-payment follow-ups for organizers (includes/api-org-account.php)
        $routes = array_merge($routes, api_org_account_routes());
    }
    if (function_exists('api_org_money_routes')) {   // Phase H3c: ticket earnings, sales, orders, refund requests and payouts (includes/api-org-money.php)
        $routes = array_merge($routes, api_org_money_routes());
    }
    if (function_exists('api_checkin_routes')) {   // Phase J: the organizer's gate scanner, online and offline (includes/api-checkin.php)
        $routes = array_merge($routes, api_checkin_routes());
    }
    if (function_exists('api_org_gifts_routes')) {   // Phase H3a: gifts and support for organizers (includes/api-org-gifts.php)
        $routes = array_merge($routes, api_org_gifts_routes());
    }
    if (function_exists('api_seller_routes')) {   // Phase H3b: OBI MARKET for sellers (includes/api-seller.php)
        $routes = array_merge($routes, api_seller_routes());
    }
    if (function_exists('api_push_routes')) {   // Phase I: push addresses, notification settings and the notification list (includes/api-push.php)
        $routes = array_merge($routes, api_push_routes());
    }
    if (function_exists('api_publish_routes')) {   // Phase G3: posting from the phone, plan, uploads in pieces (includes/api-publish.php)
        $routes = array_merge($routes, api_publish_routes());
    }
    return $routes;
}
