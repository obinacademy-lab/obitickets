<?php
declare(strict_types=1);

/**
 * Signing in to the mobile app (Phase C of the mobile roadmap, 12/01). Routes are added to /api/v1 by api_auth_routes().
 *
 * How it works:
 *  - Signing in (password, new account, or Google) creates a SESSION for that phone and returns two tokens:
 *      access token  "oat_..."  15 minutes, sent with every request as  Authorization: Bearer <token>
 *      refresh token "ort_..."  30 days,   swapped at POST /auth/refresh for a new pair (it is used up by that swap)
 *  - Tokens are random (32 bytes) and stored ONLY as sha256 hashes.
 *  - A refresh token that comes back after it was already swapped means someone has a copy: that whole session is
 *    ended (both the thief and the phone are signed out). Exception: within 60 seconds of the swap, if the new token has
 *    not been used yet, it is treated as the app retrying after a dropped connection and a fresh pair is issued.
 *  - Ending a session (log out, remove device, password change, suspension) works at once: its access tokens are deleted.
 *  - Admin accounts cannot use the app API (they sign in on the website, with two-factor).
 *  - Wrong passwords: 5 per email and 30 per address per 15 minutes, then 429 LOGIN_LOCKED until the window ends.
 *    New accounts: 5 per address per hour. Google sign-in follows the website's rules (no automatic merge with a password
 *    account: the password is asked once to connect Google).
 *
 * The website's own login (includes/auth.php) is not changed by this file.
 */

const API_ACCESS_TTL = 15 * 60;
const API_REFRESH_TTL = 30 * 24 * 3600;
const API_REFRESH_REUSE_GRACE = 60;
const API_MAX_SESSIONS_PER_USER = 20;
const API_LOGIN_FAILS_PER_EMAIL = 5;
const API_LOGIN_FAILS_PER_IP = 30;
const API_LOGIN_WINDOW = 15 * 60;
const API_SIGNUPS_PER_IP_HOUR = 5;
const API_PASSWORD_MIN = 8;
const API_PASSWORD_MAX = 200;   // password_hash only reads 72 bytes; this just stops absurd bodies

/** Is migration 054 applied? */
function api_auth_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) db()->query("SHOW TABLES LIKE 'api_sessions'")->fetchColumn();
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

function api_auth_require_ready(): void
{
    if (!api_auth_ready()) {
        api_v1_error(503, 'NOT_AVAILABLE_YET', 'App sign-in is not switched on yet. Please try again later.');
    }
}

function api_auth_hash(string $token): string
{
    return hash('sha256', $token);
}

function api_auth_new_token(string $prefix): string
{
    return $prefix . api_v1_b64u_encode(random_bytes(32));
}

function api_auth_db_time(int $ts): string
{
    return date('Y-m-d H:i:s', $ts);
}

// ---------------------------------------------------------------------------------------------------- input checks

/** The device block every sign-in sends: {"id": "...", "name": "Pixel 7", "platform": "android"}. */
function api_auth_device(array $body): array
{
    $d = is_array($body['device'] ?? null) ? $body['device'] : [];
    $id = (string) ($d['id'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id)) {
        api_v1_error(422, 'INVALID_DEVICE', 'The app did not send a valid device id.');
    }
    $name = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($d['name'] ?? '')) ?? '');
    $platform = strtolower((string) ($d['platform'] ?? 'other'));
    return [
        'id' => $id,
        'name' => mb_substr($name, 0, 100),
        'platform' => in_array($platform, ['android', 'ios', 'web'], true) ? $platform : 'other',
    ];
}

function api_auth_email(array $body): string
{
    $email = strtolower(trim((string) ($body['email'] ?? '')));
    if ($email === '' || strlen($email) > 191 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        api_v1_error(422, 'INVALID_EMAIL', 'Please enter a valid email address.');
    }
    return $email;
}

function api_auth_password(array $body, string $field = 'password'): string
{
    $p = $body[$field] ?? '';
    if (!is_string($p) || $p === '') {
        api_v1_error(422, 'INVALID_PASSWORD', 'Please enter your password.');
    }
    if (strlen($p) > API_PASSWORD_MAX) {
        api_v1_error(422, 'INVALID_PASSWORD', 'That password is too long.');
    }
    return $p;
}

// ---------------------------------------------------------------------------------------------------- users

/** The user as the app sees it. */
function api_auth_user_payload(array $u): array
{
    $avatar = (string) ($u['avatar_url'] ?? '');
    if ($avatar !== '' && str_starts_with($avatar, '/')) {
        $avatar = rtrim(APP_URL, '/') . $avatar;
    }
    return [
        'id' => (int) $u['id'],
        'name' => (string) $u['name'],
        'username' => $u['username'] ?? null,
        'email' => (string) $u['email'],
        'phone' => $u['phone'] ?? null,
        'role' => (string) $u['role'],
        'is_organizer' => ($u['role'] ?? '') === 'ORGANIZER',
        'avatar_url' => $avatar !== '' ? $avatar : null,
        'bio' => $u['bio'] ?? null,
        'email_verified' => !empty($u['email_verified_at']),
        'created_at' => api_v1_time($u['created_at'] ?? null),
    ];
}

function api_auth_load_user(int $userId): ?array
{
    $st = db()->prepare('SELECT id, name, username, email, phone, role, totp_enabled, account_status, avatar_url, bio, email_verified_at, created_at FROM users WHERE id = ?');
    $st->execute([$userId]);
    return $st->fetch() ?: null;
}

/** Refuses accounts the app must not sign in: admins (and anyone with two-factor) and suspended accounts. */
function api_auth_check_allowed(array $u): void
{
    if (($u['role'] ?? '') === 'ADMIN' || (int) ($u['totp_enabled'] ?? 0) === 1) {
        api_v1_error(403, 'ADMIN_NOT_ALLOWED', 'Admin accounts sign in on the website, with two-factor authentication.');
    }
    if (($u['account_status'] ?? '') === 'SUSPENDED') {
        api_v1_error(403, 'ACCOUNT_SUSPENDED', 'This account has been suspended. Contact support for help.');
    }
}

// ---------------------------------------------------------------------------------------------------- sessions + tokens

/**
 * Starts a session for this phone and returns its first token pair. A previous session of the same user on the same
 * device is ended (signing in again on one phone never leaves an old session behind). Keeps at most 20 per user.
 */
function api_auth_start_session(int $userId, array $device): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE api_sessions SET revoked_at = NOW(), revoked_reason = 'REPLACED' WHERE user_id = ? AND device_id = ? AND revoked_at IS NULL")->execute([$userId, $device['id']]);
        $pdo->prepare('INSERT INTO api_sessions (user_id, device_id, device_name, platform) VALUES (?, ?, ?, ?)')->execute([$userId, $device['id'], $device['name'], $device['platform']]);
        $sessionId = (int) $pdo->lastInsertId();
        // over the limit: end the least recently used sessions
        $st = $pdo->prepare('SELECT id FROM api_sessions WHERE user_id = ? AND revoked_at IS NULL ORDER BY last_seen_at DESC, id DESC LIMIT 1000 OFFSET ' . API_MAX_SESSIONS_PER_USER);
        $st->execute([$userId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $old) {
            $pdo->prepare("UPDATE api_sessions SET revoked_at = NOW(), revoked_reason = 'LIMIT' WHERE id = ?")->execute([(int) $old]);
        }
        $pdo->prepare('DELETE a FROM api_access_tokens a JOIN api_sessions s ON s.id = a.session_id WHERE s.user_id = ? AND s.revoked_at IS NOT NULL')->execute([$userId]);
        $tokens = api_auth_issue($sessionId, $userId, null);
        $pdo->commit();
        return $tokens;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** A new access + refresh token pair for a session (inside the caller's transaction). */
function api_auth_issue(int $sessionId, int $userId, ?int $parentRefreshId): array
{
    $now = time();
    $access = api_auth_new_token('oat_');
    $refresh = api_auth_new_token('ort_');
    $pdo = db();
    $pdo->prepare('INSERT INTO api_access_tokens (token_hash, session_id, user_id, expires_at) VALUES (?, ?, ?, ?)')
        ->execute([api_auth_hash($access), $sessionId, $userId, api_auth_db_time($now + API_ACCESS_TTL)]);
    $pdo->prepare('INSERT INTO api_refresh_tokens (session_id, token_hash, parent_id, expires_at) VALUES (?, ?, ?, ?)')
        ->execute([$sessionId, api_auth_hash($refresh), $parentRefreshId, api_auth_db_time($now + API_REFRESH_TTL)]);
    $pdo->prepare('UPDATE api_sessions SET last_seen_at = NOW() WHERE id = ?')->execute([$sessionId]);
    return [
        'token_type' => 'Bearer',
        'access_token' => $access,
        'access_expires_at' => date(DATE_ATOM, $now + API_ACCESS_TTL),
        'refresh_token' => $refresh,
        'refresh_expires_at' => date(DATE_ATOM, $now + API_REFRESH_TTL),
    ];
}

/** Ends one session now: its access tokens stop working immediately, its refresh tokens can never be swapped again. */
function api_auth_end_session(int $sessionId, string $reason): void
{
    db()->prepare('UPDATE api_sessions SET revoked_at = COALESCE(revoked_at, NOW()), revoked_reason = COALESCE(revoked_reason, ?) WHERE id = ?')->execute([substr($reason, 0, 20), $sessionId]);
    db()->prepare('DELETE FROM api_access_tokens WHERE session_id = ?')->execute([$sessionId]);
    if (function_exists('push_remove_session')) {
        push_remove_session($sessionId);
    }
}

/**
 * Signs a person out of the app on every phone (password changed or reset, "log out everywhere"). Safe to call from
 * website pages: does nothing before migration 054. Returns how many sessions were ended.
 */
function api_auth_end_all_sessions(int $userId, string $reason): int
{
    if (!api_auth_ready()) {
        return 0;
    }
    try {
        $st = db()->prepare('UPDATE api_sessions SET revoked_at = NOW(), revoked_reason = ? WHERE user_id = ? AND revoked_at IS NULL');
        $st->execute([substr($reason, 0, 20), $userId]);
        db()->prepare('DELETE FROM api_access_tokens WHERE user_id = ?')->execute([$userId]);
        if (function_exists('push_remove_user_devices')) {
            push_remove_user_devices($userId);
        }
        return $st->rowCount();
    } catch (Throwable $e) {
        error_log('[api-auth] could not end sessions for user ' . $userId . ': ' . $e->getMessage());
        return 0;
    }
}

/**
 * Swaps a refresh token for a new pair.
 * @return array{ok:true, tokens:array, user_id:int}|array{ok:false, code:string, message:string}
 */
function api_auth_refresh(string $refreshToken, ?int $now = null): array
{
    $now ??= time();
    $ended = ['ok' => false, 'code' => 'SESSION_ENDED', 'message' => 'You have been signed out. Please sign in again.'];
    if (!preg_match('/^ort_[A-Za-z0-9_-]{43}$/', $refreshToken)) {
        return ['ok' => false, 'code' => 'INVALID_REFRESH_TOKEN', 'message' => 'Please sign in again.'];
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT r.*, s.user_id, s.revoked_at AS session_revoked_at FROM api_refresh_tokens r JOIN api_sessions s ON s.id = r.session_id WHERE r.token_hash = ? FOR UPDATE');
        $st->execute([api_auth_hash($refreshToken)]);
        $r = $st->fetch();
        if (!$r) {
            $pdo->commit();
            return ['ok' => false, 'code' => 'INVALID_REFRESH_TOKEN', 'message' => 'Please sign in again.'];
        }
        $sessionId = (int) $r['session_id'];
        $userId = (int) $r['user_id'];
        if ($r['session_revoked_at'] !== null || strtotime((string) $r['expires_at']) <= $now) {
            $pdo->commit();
            return $ended;
        }
        $user = api_auth_load_user($userId);
        if (!$user || $user['account_status'] === 'SUSPENDED' || $user['role'] === 'ADMIN' || (int) $user['totp_enabled'] === 1) {
            api_auth_end_session($sessionId, 'NOT_ALLOWED');
            $pdo->commit();
            return $ended;
        }
        if ($r['used_at'] !== null) {
            // already swapped once. A quick retry (lost response) is fine if the replacement was never used.
            $child = $pdo->prepare('SELECT id, used_at FROM api_refresh_tokens WHERE parent_id = ? FOR UPDATE');
            $child->execute([(int) $r['id']]);
            $c = $child->fetch();
            $retry = strtotime((string) $r['used_at']) >= $now - API_REFRESH_REUSE_GRACE && $c && $c['used_at'] === null;
            if (!$retry) {
                api_auth_end_session($sessionId, 'REUSE');   // a copy of an old token is in someone else's hands
                $pdo->commit();
                error_log('[api-auth] refresh token reuse: session ' . $sessionId . ' of user ' . $userId . ' ended');
                return $ended;
            }
            // The replacement is deleted (not marked used), so it can never claim this grace itself: only the original
            // token can, and only within 60 s of its first swap. Its old access tokens stop too.
            $pdo->prepare('DELETE FROM api_refresh_tokens WHERE id = ?')->execute([(int) $c['id']]);
            $pdo->prepare('DELETE FROM api_access_tokens WHERE session_id = ?')->execute([$sessionId]);
            $tokens = api_auth_issue($sessionId, $userId, (int) $r['id']);
            $pdo->commit();
            return ['ok' => true, 'tokens' => $tokens, 'user_id' => $userId];
        }
        $pdo->prepare('UPDATE api_refresh_tokens SET used_at = ? WHERE id = ?')->execute([api_auth_db_time($now), (int) $r['id']]);
        $tokens = api_auth_issue($sessionId, $userId, (int) $r['id']);
        $pdo->commit();
        return ['ok' => true, 'tokens' => $tokens, 'user_id' => $userId];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** The Bearer token of this request, or null. */
function api_auth_bearer(): ?string
{
    $h = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($h === '' && function_exists('getallheaders')) {
        foreach ((array) getallheaders() as $k => $v) {
            if (strcasecmp((string) $k, 'Authorization') === 0) { $h = (string) $v; }
        }
    }
    return preg_match('/^Bearer\s+(oat_[A-Za-z0-9_-]{43})$/', trim($h), $m) ? $m[1] : null;
}

/**
 * The signed-in user of this request (Authorization: Bearer oat_...), or 401. The app reacts to 401 TOKEN_EXPIRED or
 * INVALID_TOKEN by calling POST /auth/refresh once and repeating the request.
 * @return array{user:array, session_id:int}
 */
function api_auth_require_user(): array
{
    api_auth_require_ready();
    $token = api_auth_bearer();
    if ($token === null) {
        api_v1_error(401, 'UNAUTHENTICATED', 'Please sign in.', ['WWW-Authenticate' => 'Bearer']);
    }
    $st = db()->prepare('SELECT a.session_id, a.user_id, a.expires_at, s.revoked_at FROM api_access_tokens a JOIN api_sessions s ON s.id = a.session_id WHERE a.token_hash = ?');
    $st->execute([api_auth_hash($token)]);
    $a = $st->fetch();
    if (!$a || $a['revoked_at'] !== null) {
        api_v1_error(401, 'INVALID_TOKEN', 'Please sign in again.', ['WWW-Authenticate' => 'Bearer error="invalid_token"']);
    }
    if (strtotime((string) $a['expires_at']) <= time()) {
        api_v1_error(401, 'TOKEN_EXPIRED', 'Your sign-in needs refreshing.', ['WWW-Authenticate' => 'Bearer error="invalid_token"']);
    }
    $user = api_auth_load_user((int) $a['user_id']);
    if (!$user || $user['account_status'] === 'SUSPENDED' || $user['role'] === 'ADMIN' || (int) $user['totp_enabled'] === 1) {
        api_auth_end_session((int) $a['session_id'], 'NOT_ALLOWED');
        api_v1_error(401, 'INVALID_TOKEN', 'Please sign in again.');
    }
    api_v1_ctx(['user_id' => (int) $user['id']]);
    // "last seen" for the device list, at most once a minute per session
    db()->prepare('UPDATE api_sessions SET last_seen_at = NOW() WHERE id = ? AND last_seen_at < NOW() - INTERVAL 1 MINUTE')->execute([(int) $a['session_id']]);
    return ['user' => $user, 'session_id' => (int) $a['session_id']];
}

/**
 * For routes anyone may call (event lists, event pages): no Authorization header = a guest (null). A header that is
 * sent must be valid, so the app still gets TOKEN_EXPIRED and refreshes instead of silently seeing a guest view.
 */
function api_auth_optional_user(): ?array
{
    $h = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (trim($h) === '' && api_auth_bearer() === null) {
        return null;
    }
    return api_auth_require_user()['user'];
}

// ---------------------------------------------------------------------------------------------------- password sign-in

/** 429 when this email or address has too many wrong passwords in the current 15 minutes. */
function api_auth_check_login_lock(string $email): void
{
    $ip = ipguard_client_ip();
    $byEmail = api_v1_counter_value('loginfail-email:' . $email, API_LOGIN_WINDOW);
    $byIp = api_v1_counter_value('loginfail-ip:' . $ip, API_LOGIN_WINDOW);
    $siteLocked = function_exists('login_is_locked') && login_is_locked($email);   // the website's own lock, where it exists
    if ($byEmail >= API_LOGIN_FAILS_PER_EMAIL || $byIp >= API_LOGIN_FAILS_PER_IP || $siteLocked) {
        api_v1_error(429, 'LOGIN_LOCKED', 'Too many wrong passwords. Please wait a few minutes, or reset your password.', ['Retry-After' => (string) api_v1_window_left(API_LOGIN_WINDOW)]);
    }
}

function api_auth_note_login_fail(string $email): void
{
    api_v1_counter_hit('loginfail-email:' . $email, API_LOGIN_WINDOW);
    api_v1_counter_hit('loginfail-ip:' . ipguard_client_ip(), API_LOGIN_WINDOW);
    if (function_exists('record_failed_login')) {
        record_failed_login($email);
    }
}

/** Checks email + password. Returns the user row or answers 401 (same message whether the email exists or not). */
function api_auth_verify_password(string $email, string $password): array
{
    api_auth_check_login_lock($email);
    $st = db()->prepare('SELECT id, password_hash FROM users WHERE email = ?');
    $st->execute([$email]);
    $row = $st->fetch();
    // a wrong email costs the same time as a wrong password, so timing does not reveal which emails have accounts
    $hash = $row ? (string) $row['password_hash'] : '$2y$10$eXqusrl9LtFqxqhYP6LxuO7scBuQuV8te3DcdzLofzIvbqFgV7A22';
    $good = password_verify($password, $hash) && $row;
    if (!$good) {
        api_auth_note_login_fail($email);
        api_v1_error(401, 'INVALID_CREDENTIALS', 'Incorrect email or password.');
    }
    if (function_exists('clear_failed_logins')) {
        clear_failed_logins($email);
    }
    return api_auth_load_user((int) $row['id']) ?? api_v1_error(401, 'INVALID_CREDENTIALS', 'Incorrect email or password.');
}

/** Records the sign-in like the website does (login history, last login). Never breaks the sign-in itself. */
function api_auth_record_login(int $userId, string $role, string $event): void
{
    try {
        if ($event === 'LOGIN') {
            db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$userId]);
        }
        log_login_event($userId, $role, $event);
    } catch (Throwable $e) {
        error_log('[api-auth] login record failed: ' . $e->getMessage());
    }
}

function api_auth_signed_in(array $user, array $device, int $status = 200, array $extra = []): never
{
    $tokens = api_auth_start_session((int) $user['id'], $device);
    api_v1_ctx(['user_id' => (int) $user['id']]);
    api_v1_send($status, ['user' => api_auth_user_payload($user), 'tokens' => $tokens] + $extra);
}

/** New accounts from one address: at most 5 per hour. */
function api_auth_signup_allowed(): void
{
    $n = api_v1_counter_hit('signup-ip:' . ipguard_client_ip(), 3600);
    if ($n !== null && $n > API_SIGNUPS_PER_IP_HOUR) {
        api_v1_error(429, 'TOO_MANY_SIGNUPS', 'Too many new accounts from this network. Please try again later.', ['Retry-After' => (string) api_v1_window_left(3600)]);
    }
}

/** A new account with the same rules as the website's sign-up page (includes/auth.php register_user()). */
function api_auth_create_user(string $name, string $email, string $password, string $role, ?string $phone): array
{
    $role = $role === 'ORGANIZER' ? 'ORGANIZER' : 'ATTENDEE';
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO users (name, email, phone, password_hash, role) VALUES (?, ?, ?, ?, ?)')->execute([$name, $email, $phone, password_hash($password, PASSWORD_DEFAULT), $role]);
        $userId = (int) $pdo->lastInsertId();
        if ($role === 'ORGANIZER') {
            $pdo->prepare('INSERT INTO organizer_profiles (user_id, org_name, slug) VALUES (?, ?, ?)')->execute([$userId, $name, generate_unique_organizer_slug($name)]);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        if (($e->errorInfo[1] ?? 0) === 1062) {   // two sign-ups with the same email at the same moment
            api_v1_error(409, 'EMAIL_TAKEN', 'An account with this email already exists. Sign in instead.');
        }
        throw $e;
    }
    return api_auth_load_user($userId);
}

// ---------------------------------------------------------------------------------------------------- Google

/** Client ids whose Google ID tokens are accepted: the app's (GOOGLE_APP_CLIENT_IDS, comma-separated) and the website's. */
function api_auth_google_audiences(): array
{
    $ids = [];
    if (defined('GOOGLE_APP_CLIENT_IDS')) {
        $ids = array_map('trim', explode(',', (string) GOOGLE_APP_CLIENT_IDS));
    }
    if (defined('GOOGLE_CLIENT_ID')) {
        $ids[] = (string) GOOGLE_CLIENT_ID;
    }
    return array_values(array_filter(array_unique($ids), fn ($s) => $s !== ''));
}

/** Asks Google to check an ID token (tokeninfo). Returns Google's JSON or null. */
function api_auth_google_tokeninfo(string $idToken): ?array
{
    $ch = curl_init('https://oauth2.googleapis.com/tokeninfo?' . http_build_query(['id_token' => $idToken]));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($status !== 200 || !is_string($body)) {
        return null;
    }
    $data = json_decode($body, true);
    return is_array($data) ? $data : null;
}

/**
 * The checked claims of a Google ID token: {sub, email, name}, or null when Google does not vouch for it, it was made
 * for another app, it has expired, or the email is not verified. $fetch replaces the call to Google in tests.
 */
function api_auth_google_claims(string $idToken, ?callable $fetch = null, ?int $now = null): ?array
{
    if (strlen($idToken) < 20 || strlen($idToken) > 4096 || substr_count($idToken, '.') !== 2) {
        return null;
    }
    $info = ($fetch ?? 'api_auth_google_tokeninfo')($idToken);
    $now ??= time();
    if (!is_array($info)
        || !in_array((string) ($info['aud'] ?? ''), api_auth_google_audiences(), true)
        || !in_array((string) ($info['iss'] ?? ''), ['https://accounts.google.com', 'accounts.google.com'], true)
        || (int) ($info['exp'] ?? 0) <= $now
        || !in_array($info['email_verified'] ?? false, [true, 'true'], true)
        || !preg_match('/^[0-9]{5,40}$/', (string) ($info['sub'] ?? ''))
        || !filter_var((string) ($info['email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
        return null;
    }
    $email = strtolower((string) $info['email']);
    $name = trim((string) ($info['name'] ?? ''));
    return ['sub' => (string) $info['sub'], 'email' => $email, 'name' => $name !== '' ? mb_substr($name, 0, 100) : strstr($email, '@', true)];
}

// ---------------------------------------------------------------------------------------------------- routes

function api_auth_route_register(): never
{
    api_auth_require_ready();
    $b = api_v1_body();
    $device = api_auth_device($b);
    $name = trim(preg_replace('/\s+/u', ' ', (string) ($b['name'] ?? '')) ?? '');
    $email = api_auth_email($b);
    $password = api_auth_password($b);
    $phone = trim((string) ($b['phone'] ?? ''));
    if ($name === '') {
        api_v1_error(422, 'INVALID_NAME', 'Please enter your name.');
    }
    if (mb_strlen($name) > 100) {
        api_v1_error(422, 'INVALID_NAME', 'Please use a shorter name (100 characters or fewer).');
    }
    if (strlen($password) < API_PASSWORD_MIN) {
        api_v1_error(422, 'WEAK_PASSWORD', 'Your password must be at least 8 characters.');
    }
    if ($phone !== '' && !preg_match('/^\+?[0-9][0-9 ()\-]{7,19}$/', $phone)) {
        api_v1_error(422, 'INVALID_PHONE', 'Please enter a valid phone number, for example +256 7xx xxx xxx, or leave it blank.');
    }
    $st = db()->prepare('SELECT 1 FROM users WHERE email = ?');
    $st->execute([$email]);
    if ($st->fetchColumn()) {
        api_v1_error(409, 'EMAIL_TAKEN', 'An account with this email already exists. Sign in instead.');
    }
    api_auth_signup_allowed();
    $user = api_auth_create_user($name, $email, $password, (string) ($b['role'] ?? 'ATTENDEE'), $phone !== '' ? $phone : null);
    api_auth_record_login((int) $user['id'], $user['role'], 'SIGNUP');
    api_auth_signed_in($user, $device, 201);
}

function api_auth_route_login(): never
{
    api_auth_require_ready();
    $b = api_v1_body();
    $device = api_auth_device($b);
    $user = api_auth_verify_password(api_auth_email($b), api_auth_password($b));
    api_auth_check_allowed($user);
    api_auth_record_login((int) $user['id'], $user['role'], 'LOGIN');
    api_auth_signed_in($user, $device);
}

function api_auth_route_google(): never
{
    api_auth_require_ready();
    if (!api_auth_google_audiences()) {
        api_v1_error(503, 'GOOGLE_NOT_CONFIGURED', 'Sign-in with Google is not available yet.');
    }
    $b = api_v1_body();
    $device = api_auth_device($b);
    $ip = ipguard_client_ip();
    $tries = api_v1_counter_hit('google-ip:' . $ip, API_LOGIN_WINDOW);
    if ($tries !== null && $tries > 30) {
        api_v1_error(429, 'RATE_LIMITED', 'Too many sign-in attempts. Please wait a few minutes.', ['Retry-After' => (string) api_v1_window_left(API_LOGIN_WINDOW)]);
    }
    // tools/test-api-router.php (local tests only, never deployed) can stand in for Google here
    $claims = api_auth_google_claims((string) ($b['id_token'] ?? ''), $GLOBALS['API_AUTH_GOOGLE_FETCH'] ?? null);
    if ($claims === null) {
        api_v1_error(401, 'GOOGLE_TOKEN_INVALID', 'Google sign-in did not work. Please try again.');
    }

    $st = db()->prepare('SELECT id FROM users WHERE google_id = ?');
    $st->execute([$claims['sub']]);
    $id = $st->fetchColumn();
    if ($id) {
        $user = api_auth_load_user((int) $id);
        api_auth_check_allowed($user);
        api_auth_record_login((int) $user['id'], $user['role'], 'LOGIN');
        api_auth_signed_in($user, $device, 200, ['created' => false]);
    }

    $st = db()->prepare('SELECT id, google_id FROM users WHERE email = ?');
    $st->execute([$claims['email']]);
    $byEmail = $st->fetch();
    if (!$byEmail) {
        api_auth_signup_allowed();
        $user = api_auth_create_user($claims['name'], $claims['email'], bin2hex(random_bytes(32)), (string) ($b['role'] ?? 'ATTENDEE'), null);
        db()->prepare('UPDATE users SET google_id = ?, email_verified_at = NOW() WHERE id = ?')->execute([$claims['sub'], (int) $user['id']]);
        $user = api_auth_load_user((int) $user['id']);
        api_auth_record_login((int) $user['id'], $user['role'], 'SIGNUP');
        api_auth_signed_in($user, $device, 201, ['created' => true]);
    }

    $user = api_auth_load_user((int) $byEmail['id']);
    api_auth_check_allowed($user);
    if ($byEmail['google_id'] !== null) {
        api_v1_error(409, 'GOOGLE_ACCOUNT_MISMATCH', 'This email is linked to a different Google account.');
    }
    // An account with this email already exists, made with a password. Same rule as the website: no automatic merge.
    // The person proves the account is theirs by entering its password once; then Google is connected to it.
    if (!isset($b['password']) || $b['password'] === '') {
        api_v1_error(409, 'LINK_REQUIRED', 'You already have an obitickets account with this email. Enter its password once to connect Google.');
    }
    $user = api_auth_verify_password($claims['email'], api_auth_password($b));
    db()->prepare('UPDATE users SET google_id = ? WHERE id = ? AND google_id IS NULL')->execute([$claims['sub'], (int) $user['id']]);
    api_auth_record_login((int) $user['id'], $user['role'], 'LOGIN');
    api_auth_signed_in($user, $device, 200, ['created' => false, 'google_connected' => true]);
}

function api_auth_route_refresh(): array
{
    api_auth_require_ready();
    $b = api_v1_body();
    $r = api_auth_refresh((string) ($b['refresh_token'] ?? ''));
    if (!$r['ok']) {
        api_v1_error(401, $r['code'], $r['message']);
    }
    api_v1_ctx(['user_id' => $r['user_id']]);
    return ['tokens' => $r['tokens']];
}

function api_auth_route_logout(): array
{
    $me = api_auth_require_user();
    $b = api_v1_body();
    if (!empty($b['all_devices'])) {
        return ['signed_out_sessions' => api_auth_end_all_sessions((int) $me['user']['id'], 'LOGOUT_ALL')];
    }
    api_auth_end_session($me['session_id'], 'LOGOUT');
    return ['signed_out_sessions' => 1];
}

function api_auth_route_me(): array
{
    $me = api_auth_require_user();
    return ['user' => api_auth_user_payload($me['user'])];
}

/**
 * PUT /me {name?, phone?, username?, bio?}: changes only the fields that are sent, with the website's own checks
 * (profile.php). The first problem found is returned as a 422 naming the field in the message.
 */
function api_auth_route_me_update(): array
{
    $me = api_auth_require_user();
    $uid = (int) $me['user']['id'];
    $cur = api_auth_load_user($uid) ?? $me['user'];
    $body = api_v1_body();
    foreach (['name', 'phone', 'username', 'bio'] as $k) {
        if (array_key_exists($k, $body) && $body[$k] !== null && !is_string($body[$k])) {
            api_v1_error(422, 'INVALID_FIELD', 'Send ' . $k . ' as text.');
        }
    }
    if (array_key_exists('name', $body) || array_key_exists('phone', $body)) {
        [$errors, $clean] = validate_profile_details(
            array_key_exists('name', $body) ? (string) $body['name'] : (string) $cur['name'],
            array_key_exists('phone', $body) ? (string) ($body['phone'] ?? '') : (string) ($cur['phone'] ?? '')
        );
        if ($errors) {
            api_v1_error(422, 'INVALID_PROFILE', (string) reset($errors));
        }
        update_own_profile($uid, $clean['name'], $clean['phone']);
    }
    if (array_key_exists('username', $body) || array_key_exists('bio', $body)) {
        $errors = set_user_about(
            $uid,
            array_key_exists('username', $body) ? (string) ($body['username'] ?? '') : (string) ($cur['username'] ?? ''),
            array_key_exists('bio', $body) ? (string) ($body['bio'] ?? '') : (string) ($cur['bio'] ?? '')
        );
        if ($errors) {
            api_v1_error(422, 'INVALID_PROFILE', (string) reset($errors));
        }
    }
    return ['user' => api_auth_user_payload(api_auth_load_user($uid) ?? $cur)];
}

/** POST /me/avatar (multipart: avatar): the profile picture, checked and resized like the website's. DELETE /me/avatar removes it. */
function api_auth_route_avatar_set(): array
{
    $me = api_auth_require_user();
    $uid = (int) $me['user']['id'];
    if (empty($_FILES['avatar']) || (int) ($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        api_v1_error(422, 'IMAGE_REQUIRED', 'Send the picture as avatar.');
    }
    [$ok, $err] = set_user_avatar($uid, $_FILES['avatar']);
    if (!$ok) {
        api_v1_error(422, 'IMAGE_REFUSED', (string) $err);
    }
    return ['user' => api_auth_user_payload(api_auth_load_user($uid) ?? $me['user'])];
}

function api_auth_route_avatar_remove(): array
{
    $me = api_auth_require_user();
    $uid = (int) $me['user']['id'];
    remove_user_avatar($uid);
    return ['user' => api_auth_user_payload(api_auth_load_user($uid) ?? $me['user'])];
}

function api_auth_route_devices(): array
{
    $me = api_auth_require_user();
    $st = db()->prepare('SELECT id, device_name, platform, created_at, last_seen_at FROM api_sessions WHERE user_id = ? AND revoked_at IS NULL ORDER BY last_seen_at DESC, id DESC LIMIT 50');
    $st->execute([(int) $me['user']['id']]);
    $items = array_map(fn ($s) => [
        'id' => (int) $s['id'],
        'device_name' => $s['device_name'] !== '' ? $s['device_name'] : 'Phone',
        'platform' => $s['platform'],
        'signed_in_at' => api_v1_time($s['created_at']),
        'last_seen_at' => api_v1_time($s['last_seen_at']),
        'current' => (int) $s['id'] === $me['session_id'],
    ], $st->fetchAll());
    return api_v1_list($items, null);
}

function api_auth_route_remove_device(array $p): array
{
    $me = api_auth_require_user();
    $st = db()->prepare('SELECT id FROM api_sessions WHERE id = ? AND user_id = ? AND revoked_at IS NULL');
    $st->execute([(int) $p['id'], (int) $me['user']['id']]);
    if (!$st->fetchColumn()) {
        api_v1_error(404, 'NOT_FOUND', 'That device is not signed in.');
    }
    api_auth_end_session((int) $p['id'], 'DEVICE_REMOVED');
    return ['signed_out_sessions' => 1];
}

/** @return list<array{0:string,1:string,2:callable}> */
function api_auth_routes(): array
{
    return [
        ['POST', '/auth/register', fn () => api_auth_route_register()],
        ['POST', '/auth/login', fn () => api_auth_route_login()],
        ['POST', '/auth/google', fn () => api_auth_route_google()],
        ['POST', '/auth/refresh', fn () => api_auth_route_refresh()],
        ['POST', '/auth/logout', fn () => api_auth_route_logout()],
        ['GET', '/me', fn () => api_auth_route_me()],
        ['PUT', '/me', fn () => api_auth_route_me_update()],
        ['POST', '/me/avatar', fn () => api_auth_route_avatar_set()],
        ['DELETE', '/me/avatar', fn () => api_auth_route_avatar_remove()],
        ['GET', '/me/devices', fn () => api_auth_route_devices()],
        ['DELETE', '/me/devices/{id}', fn ($p) => api_auth_route_remove_device($p)],
    ];
}

/** Expired tokens and long-ended sessions are removed (cron, via api_v1_housekeeping()). */
function api_auth_housekeeping(): int
{
    if (!api_auth_ready()) {
        return 0;
    }
    $pdo = db();
    $n = $pdo->exec('DELETE FROM api_access_tokens WHERE expires_at < NOW() - INTERVAL 1 DAY LIMIT 20000');
    $n += $pdo->exec('DELETE FROM api_refresh_tokens WHERE (expires_at < NOW() - INTERVAL 1 DAY) OR (used_at IS NOT NULL AND used_at < NOW() - INTERVAL 7 DAY) LIMIT 20000');
    $n += $pdo->exec('DELETE FROM api_sessions WHERE revoked_at IS NOT NULL AND revoked_at < NOW() - INTERVAL 30 DAY LIMIT 5000');
    $n += $pdo->exec("DELETE s FROM api_sessions s WHERE s.revoked_at IS NULL AND s.last_seen_at < NOW() - INTERVAL 45 DAY AND NOT EXISTS (SELECT 1 FROM api_refresh_tokens r WHERE r.session_id = s.id AND r.used_at IS NULL AND r.expires_at > NOW())");
    return (int) $n;
}
