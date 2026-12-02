<?php
declare(strict_types=1);

/**
 * The organizer's gate scanner in the app (Phase J of the mobile roadmap, 12/02): pick an event, scan a ticket QR (or type the code), see who
 * was admitted, and keep working with no signal. Routes are added to /api/v1 by api_checkin_routes().
 *
 * Every rule is the website's own check-in desk (public/checkin.php): the event must be the organizer's, the member needs checkin.use, a code
 * that does not exist / is for another event / was cancelled / was already used is refused and logged, and the admit is ONE atomic
 * "UPDATE ... WHERE status = 'VALID'" so two scanners reading the same ticket at once admit it exactly once.
 *
 * Offline: the phone downloads a MANIFEST of the event's tickets (hashed codes, no plain codes), checks scans against it while offline, and later
 * sends the queue to POST .../sync. Each queued scan carries its own scan_id, so a retried sync never admits or logs a scan twice, and the
 * server decides for real: first sync wins when two scanners admitted the same ticket offline (the second gets ALREADY_USED).
 * A scan's outcome is stored together with the admit in ONE transaction.
 */

const API_CHECKIN_SYNC_MAX = 200;
const API_CHECKIN_MANIFEST_PAGE = 2000;
const API_CHECKIN_REASONS = ['ALREADY_USED' => 'Already used', 'CANCELLED' => 'Cancelled ticket', 'WRONG_EVENT' => 'Different event', 'NOT_FOUND' => 'Code not found'];

/** @return array{0:array,1:array,2:array} [user, organizer context, event] */
function api_checkin_event(int $eventId): array
{
    [$user, $ctx] = api_org_ctx('checkin.use');
    $event = $eventId > 0 ? get_event_by_id($eventId) : null;
    if (!$event || (int) $event['organizer_id'] !== (int) $ctx['organizer_id']) {
        api_v1_error(404, 'EVENT_NOT_FOUND', 'This event does not exist, or is not yours to check in.');
    }
    return [$user, $ctx, $event];
}

function api_checkin_stats(int $eventId): array
{
    $s = get_checkin_stats($eventId);
    return ['total' => $s['total'], 'checked_in' => $s['checked_in'], 'remaining' => max(0, $s['total'] - $s['checked_in'])];
}

function api_checkin_event_row(array $e): array
{
    $starts = strtotime((string) $e['starts_at']);
    $ends = strtotime((string) $e['ends_at']);
    return [
        'id' => (int) $e['id'], 'title' => (string) $e['title'], 'slug' => (string) $e['slug'], 'image_url' => api_disc_url((string) ($e['banner_image'] ?? '')),
        'venue' => (string) ($e['venue_name'] ?? ''), 'district' => (string) ($e['district'] ?? ''), 'attend_mode' => (string) ($e['attend_mode'] ?? 'IN_PERSON'),
        'starts_at' => api_v1_time((string) $e['starts_at']), 'ends_at' => api_v1_time((string) $e['ends_at']),
        'ended' => $ends !== false && $ends < time(), 'today' => $starts !== false && date('Y-m-d', $starts) === date('Y-m-d'),
        'stats' => api_checkin_stats((int) $e['id']), 'flagged' => count_checkin_rejections_for_event((int) $e['id']),
    ];
}

/** GET /organizer/checkin/events: the events a gate can be opened for (published ones), today and upcoming first. */
function api_checkin_route_events(): array
{
    [, $ctx] = api_org_ctx('checkin.use');
    $rows = array_values(array_filter(get_events_for_organizer((int) $ctx['organizer_id']), static fn (array $e): bool => $e['status'] === 'PUBLISHED'));
    $now = time();
    usort($rows, static function (array $a, array $b) use ($now): int {
        $ea = strtotime((string) $a['ends_at']) < $now; $eb = strtotime((string) $b['ends_at']) < $now;
        if ($ea !== $eb) { return $ea <=> $eb; }                                    // upcoming before past
        $d = strtotime((string) $a['starts_at']) <=> strtotime((string) $b['starts_at']);
        return $ea ? -$d : $d;                                                      // upcoming: soonest first; past: latest first
    });
    return ['items' => array_map('api_checkin_event_row', $rows)];
}

function api_checkin_recent(int $eventId, int $limit = 15): array
{
    $st = db()->prepare("
        SELECT t.id, t.ticket_code, t.checked_in_at, tt.name AS tier_name, COALESCE(h.name, u.name) AS attendee_name
        FROM tickets t JOIN order_items oi ON oi.id = t.order_item_id JOIN ticket_types tt ON tt.id = oi.ticket_type_id
        JOIN orders o ON o.id = oi.order_id JOIN users u ON u.id = o.user_id LEFT JOIN users h ON h.id = t.holder_user_id
        WHERE tt.event_id = ? AND t.status = 'USED' ORDER BY t.checked_in_at DESC, t.id DESC LIMIT " . max(1, min(50, $limit)));
    $st->execute([$eventId]);
    return array_map(static fn (array $r): array => ['ticket_id' => (int) $r['id'], 'code_tail' => substr((string) $r['ticket_code'], -4), 'tier' => (string) $r['tier_name'], 'attendee' => (string) $r['attendee_name'], 'checked_in_at' => api_v1_time((string) $r['checked_in_at'])], $st->fetchAll());
}

/** GET /organizer/checkin/events/{id}: the gate screen: counts, the latest admitted and how many attempts were flagged. */
function api_checkin_route_event(array $p): array
{
    [, , $event] = api_checkin_event((int) $p['id']);
    return ['event' => api_checkin_event_row($event), 'recent' => api_checkin_recent((int) $event['id'])];
}

// ---------------------------------------------------------------------------------------------------- scanning

/** The device's own clock for an offline scan, if it is believable (not in the future, not older than a week); otherwise null = use the server's time. */
function api_checkin_scan_time(?string $at): ?string
{
    if ($at === null || trim($at) === '') {
        return null;
    }
    $t = strtotime($at);
    if ($t === false || $t > time() + 300 || $t < time() - 7 * 86400) {
        return null;
    }
    return date('Y-m-d H:i:s', $t);
}

/** Admits a ticket (the website's own atomic rule), stamping the scan time when the phone scanned it offline. */
function api_checkin_admit(int $ticketId, ?string $at): bool
{
    $st = db()->prepare("UPDATE tickets SET status = 'USED', checked_in_at = COALESCE(?, NOW()) WHERE id = ? AND status = 'VALID'");
    $st->execute([$at, $ticketId]);
    return $st->rowCount() === 1;
}

function api_checkin_who_admitted(int $ticketId): ?string
{
    $st = db()->prepare("SELECT u.name FROM organizer_activity_log oal JOIN users u ON u.id = oal.actor_id WHERE oal.action = 'ticket.checkin' AND oal.entity_type = 'ticket' AND oal.entity_id = ? ORDER BY oal.id DESC LIMIT 1");
    $st->execute([$ticketId]);
    $n = $st->fetchColumn();
    return $n !== false ? community_display_name((string) $n) : null;
}

function api_checkin_ticket_card(array $t): array
{
    return ['tier' => (string) $t['tier_name'], 'attendee' => (string) $t['attendee_name'], 'code_tail' => substr((string) $t['ticket_code'], -4)];
}

/**
 * The decision for one scanned code. Nothing here is new: it is the website desk's logic, as data.
 * @return array{result:string, admitted:bool, message:string, ticket:?array, checked_in_at:?string, by:?string}
 */
function api_checkin_evaluate(array $ctx, int $actorId, array $event, string $code, ?string $scanTime, bool $offline): array
{
    $orgId = (int) $ctx['organizer_id'];
    $eventId = (int) $event['id'];
    $code = strtoupper(trim($code));
    $out = static fn (string $result, string $message, ?array $ticket = null, ?string $at = null, ?string $by = null): array => ['result' => $result, 'admitted' => $result === 'ADMITTED', 'message' => $message, 'ticket' => $ticket, 'checked_in_at' => api_v1_time($at), 'by' => $by];
    $reject = static function (string $reason, ?array $ticket) use ($orgId, $actorId, $eventId, $code, $offline): void {
        log_organizer_action($orgId, $actorId, 'ticket.checkin_rejected', $ticket ? 'ticket' : null, $ticket ? (int) $ticket['id'] : null, ['code' => $code, 'reason' => $reason, 'event_id' => $eventId] + ($offline ? ['offline' => true] : []));
    };

    $ticket = find_ticket_by_code($code);
    if (!$ticket) {
        $reject('NOT_FOUND', null);
        return $out('NOT_FOUND', 'No ticket found for this code.');
    }
    if ((int) $ticket['event_id'] !== $eventId) {
        $reject('WRONG_EVENT', $ticket);
        // another organizer's ticket is never described; one of this organizer's own other events may be named
        return $out('WRONG_EVENT', (int) $ticket['organizer_id'] === $orgId ? 'That ticket is for a different event ("' . $ticket['event_title'] . '"), not this one.' : 'That ticket is not for this event.');
    }
    if ($ticket['status'] === 'CANCELLED') {
        $reject('CANCELLED', $ticket);
        return $out('CANCELLED', 'This ticket has been cancelled and cannot be used.', api_checkin_ticket_card($ticket));
    }
    if ($ticket['status'] === 'USED' || !api_checkin_admit((int) $ticket['id'], $scanTime)) {
        // a VALID ticket that another scanner admitted a moment ago lands here too
        $ticket = find_ticket_by_code($code) ?? $ticket;
        if ($ticket['status'] === 'CANCELLED') {
            $reject('CANCELLED', $ticket);
            return $out('CANCELLED', 'This ticket has been cancelled and cannot be used.', api_checkin_ticket_card($ticket));
        }
        $reject('ALREADY_USED', $ticket);
        $when = $ticket['checked_in_at'] !== null ? strtotime((string) $ticket['checked_in_at']) : false;
        return $out('ALREADY_USED', 'Already checked in' . ($when ? ' at ' . date('g:ia \o\n D j M', $when) : '') . '.', api_checkin_ticket_card($ticket), $ticket['checked_in_at'] !== null ? (string) $ticket['checked_in_at'] : null, api_checkin_who_admitted((int) $ticket['id']));
    }
    log_organizer_action($orgId, $actorId, 'ticket.checkin', 'ticket', (int) $ticket['id'], $offline ? ['offline' => true, 'scanned_at' => $scanTime] : null);
    $fresh = find_ticket_by_code($code) ?? $ticket;
    return $out('ADMITTED', 'Checked in.', api_checkin_ticket_card($ticket), (string) ($fresh['checked_in_at'] ?? date('Y-m-d H:i:s')), null);
}

/**
 * One scan, exactly once: the scan_id is claimed, the ticket admitted and the outcome stored in ONE transaction, so a retry (a sync that
 * timed out, the same scan sent twice) returns the first outcome and never admits or logs twice.
 */
function api_checkin_scan_once(array $ctx, int $actorId, array $event, string $code, ?string $scanId, ?string $scannedAt, bool $offline): array
{
    $at = api_checkin_scan_time($scannedAt);
    if ($scanId === null || $scanId === '') {
        return api_checkin_evaluate($ctx, $actorId, $event, $code, $at, $offline);
    }
    $pdo = db();
    $key = 'scan-' . $scanId;
    $hash = hash('sha256', (int) $event['id'] . '|' . strtoupper(trim($code)));
    $pdo->beginTransaction();
    try {
        try {
            $pdo->prepare('INSERT INTO api_idempotency (user_id, idem_key, request_hash) VALUES (?, ?, ?)')->execute([$actorId, $key, $hash]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }
            $pdo->rollBack();
            $row = $pdo->prepare('SELECT request_hash, status, response_body FROM api_idempotency WHERE user_id = ? AND idem_key = ?');
            $row->execute([$actorId, $key]);
            $r = $row->fetch();
            if (!$r || !hash_equals((string) $r['request_hash'], $hash)) {
                return ['result' => 'CONFLICT', 'admitted' => false, 'message' => 'This scan_id was already used for a different ticket.', 'ticket' => null, 'checked_in_at' => null, 'by' => null];
            }
            if ($r['status'] === 'DONE') {
                return (array) json_decode((string) $r['response_body'], true) + ['replayed' => true];
            }
            return ['result' => 'IN_PROGRESS', 'admitted' => false, 'message' => 'This scan is still being processed. Send it again in a moment.', 'ticket' => null, 'checked_in_at' => null, 'by' => null];
        }
        $res = api_checkin_evaluate($ctx, $actorId, $event, $code, $at, $offline);
        $pdo->prepare("UPDATE api_idempotency SET status = 'DONE', response_code = 200, response_body = ? WHERE user_id = ? AND idem_key = ?")->execute([json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $actorId, $key]);
        $pdo->commit();
        return $res;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function api_checkin_scan_limit(int $uid, int $limit, int $window = 60): void
{
    $n = api_v1_counter_hit('checkin:' . $uid, $window);
    if ($n !== null && $n > $limit) {
        api_v1_error(429, 'RATE_LIMITED', 'Too many scans at once. Please wait a moment.', ['Retry-After' => (string) api_v1_window_left($window)]);
    }
}

/** POST /organizer/checkin/events/{id}/scan {code, scan_id?, scanned_at?}: always 200 with a "result" (the refusal reasons are normal at a gate). */
function api_checkin_route_scan(array $p): array
{
    [$user, $ctx, $event] = api_checkin_event((int) $p['id']);
    api_checkin_scan_limit((int) $user['id'], 300);
    $b = api_v1_body();
    $code = trim((string) ($b['code'] ?? ''));
    if ($code === '' || strlen($code) > 64) {
        api_v1_error(422, 'CODE_REQUIRED', 'Scan or type a ticket code.');
    }
    $scanId = isset($b['scan_id']) ? (string) $b['scan_id'] : null;
    if ($scanId !== null && $scanId !== '' && !preg_match('/^[A-Za-z0-9_-]{8,48}$/', $scanId)) {
        api_v1_error(422, 'INVALID_SCAN_ID', 'scan_id must be 8-48 letters, digits, - or _.');
    }
    $res = api_checkin_scan_once($ctx, (int) $user['id'], $event, $code, $scanId, isset($b['scanned_at']) ? (string) $b['scanned_at'] : null, false);
    return ['scan' => $res, 'stats' => api_checkin_stats((int) $event['id'])];
}

/** POST /organizer/checkin/events/{id}/sync {scans: [{scan_id, code, scanned_at}]}: the queue a phone kept while offline, up to 200 at a time. */
function api_checkin_route_sync(array $p): array
{
    [$user, $ctx, $event] = api_checkin_event((int) $p['id']);
    api_checkin_scan_limit((int) $user['id'], 30);
    $b = api_v1_body();
    $scans = $b['scans'] ?? null;
    if (!is_array($scans) || !$scans || count($scans) > API_CHECKIN_SYNC_MAX) {
        api_v1_error(422, 'INVALID_SCANS', 'Send {"scans": [...]} with 1 to ' . API_CHECKIN_SYNC_MAX . ' scans.');
    }
    $results = [];
    $counts = ['ADMITTED' => 0, 'ALREADY_USED' => 0, 'CANCELLED' => 0, 'WRONG_EVENT' => 0, 'NOT_FOUND' => 0, 'IN_PROGRESS' => 0, 'CONFLICT' => 0, 'INVALID' => 0];
    foreach ($scans as $s) {
        $scanId = is_array($s) ? (string) ($s['scan_id'] ?? '') : '';
        $code = is_array($s) ? trim((string) ($s['code'] ?? '')) : '';
        if (!preg_match('/^[A-Za-z0-9_-]{8,48}$/', $scanId) || $code === '' || strlen($code) > 64) {
            $results[] = ['scan_id' => $scanId, 'result' => 'INVALID', 'admitted' => false, 'message' => 'Every scan needs a scan_id (8-48 letters, digits, - or _) and a code.'];
            $counts['INVALID']++;
            continue;
        }
        $res = api_checkin_scan_once($ctx, (int) $user['id'], $event, $code, $scanId, isset($s['scanned_at']) ? (string) $s['scanned_at'] : null, true);
        $results[] = ['scan_id' => $scanId] + $res;
        $counts[$res['result']] = ($counts[$res['result']] ?? 0) + 1;
    }
    return ['results' => $results, 'counts' => $counts, 'stats' => api_checkin_stats((int) $event['id'])];
}

// ---------------------------------------------------------------------------------------------------- offline manifest

/** The key the phone needs to look a scanned code up in the manifest (one per event, from the server's own secret). */
function api_checkin_hash_key(int $eventId): string
{
    return hash_hmac('sha256', 'checkin-manifest:' . $eventId, api_v1_cursor_key());
}

function api_checkin_code_hash(string $code, string $key): string
{
    return substr(hash_hmac('sha256', strtoupper(trim($code)), $key), 0, 16);
}

/**
 * GET /organizer/checkin/events/{id}/manifest?cursor=&limit=&since=
 * Every ticket of the event, for checking scans while offline: {h, tier, name, st V|U|C, at}. The codes themselves are NOT sent: h is the first 16
 * hex characters of HMAC-SHA256(code in capitals, hash_key). (Codes are short, so this keeps them off the phone's storage in clear text but is not
 * a strong secret: the download needs the checkin.use permission, is limited and is written to the activity log.)
 * With since=<ISO time> only tickets admitted at or after that time come back: a cheap refresh of what other scanners did. Cancellations need
 * a full refresh.
 */
function api_checkin_route_manifest(array $p): array
{
    [$user, $ctx, $event] = api_checkin_event((int) $p['id']);
    $eventId = (int) $event['id'];
    $uid = (int) $user['id'];
    $pos = api_v1_cursor_param();
    $after = max(0, (int) ($pos['a'] ?? 0));
    $limit = api_v1_limit_param(API_CHECKIN_MANIFEST_PAGE, API_CHECKIN_MANIFEST_PAGE);
    if ($after === 0) {
        $n = api_v1_counter_hit('checkin-manifest:' . $uid . ':' . $eventId, 3600);
        if ($n !== null && $n > 40) {
            api_v1_error(429, 'RATE_LIMITED', 'The list was downloaded too many times. Please try again later.', ['Retry-After' => (string) api_v1_window_left(3600)]);
        }
    }
    $sinceTs = isset($_GET['since']) ? strtotime((string) $_GET['since']) : false;
    $since = $sinceTs !== false ? date('Y-m-d H:i:s', $sinceTs) : null;
    $key = api_checkin_hash_key($eventId);
    $sql = "SELECT t.id, t.ticket_code, t.status, t.checked_in_at, tt.name AS tier_name, COALESCE(h.name, u.name) AS attendee_name
            FROM tickets t JOIN order_items oi ON oi.id = t.order_item_id JOIN ticket_types tt ON tt.id = oi.ticket_type_id
            JOIN orders o ON o.id = oi.order_id JOIN users u ON u.id = o.user_id LEFT JOIN users h ON h.id = t.holder_user_id
            WHERE tt.event_id = ? AND t.id > ?" . ($since !== null ? " AND t.status = 'USED' AND t.checked_in_at >= ?" : '') . ' ORDER BY t.id LIMIT ' . ($limit + 1);
    $st = db()->prepare($sql);
    $st->execute($since !== null ? [$eventId, $after, $since] : [$eventId, $after]);
    $rows = $st->fetchAll();
    $next = null;
    if (count($rows) > $limit) {
        array_pop($rows);
        $next = ['a' => (int) $rows[count($rows) - 1]['id']];
    }
    if ($after === 0) {
        try {
            log_organizer_action((int) $ctx['organizer_id'], $uid, 'checkin.manifest', 'event', $eventId, ['since' => $since]);
        } catch (Throwable $e) {
            error_log('[checkin] manifest log failed: ' . $e->getMessage());
        }
    }
    $items = array_map(static fn (array $r): array => [
        'h' => api_checkin_code_hash((string) $r['ticket_code'], $key), 'tier' => (string) $r['tier_name'], 'name' => community_display_name((string) $r['attendee_name']),
        'st' => ['VALID' => 'V', 'USED' => 'U', 'CANCELLED' => 'C'][$r['status']] ?? 'C', 'at' => api_v1_time($r['checked_in_at'] !== null ? (string) $r['checked_in_at'] : null),
    ], $rows);
    return api_v1_list($items, $next) + ['event_id' => $eventId, 'hash_key' => $key, 'hash' => 'first 16 hex of HMAC-SHA256(code in capitals, hash_key)', 'generated_at' => api_v1_time(date('Y-m-d H:i:s')), 'partial' => $since !== null, 'stats' => api_checkin_stats($eventId)];
}

// ---------------------------------------------------------------------------------------------------- flagged attempts

/** GET /organizer/checkin/events/{id}/flagged?cursor=&limit=: reused, cancelled, other-event and unknown codes at this gate, newest first. */
function api_checkin_route_flagged(array $p): array
{
    [, , $event] = api_checkin_event((int) $p['id']);
    $pos = api_v1_cursor_param();
    $before = max(0, (int) ($pos['b'] ?? 0));
    $limit = api_v1_limit_param(25, 50);
    $st = db()->prepare("SELECT oal.id, oal.created_at, oal.details, oal.entity_id, u.name AS actor_name
        FROM organizer_activity_log oal JOIN users u ON u.id = oal.actor_id
        WHERE oal.action = 'ticket.checkin_rejected' AND CAST(JSON_UNQUOTE(JSON_EXTRACT(oal.details, '$.event_id')) AS UNSIGNED) = ?" . ($before > 0 ? ' AND oal.id < ?' : '') . ' ORDER BY oal.id DESC LIMIT ' . ($limit + 1));
    $st->execute($before > 0 ? [(int) $event['id'], $before] : [(int) $event['id']]);
    $rows = $st->fetchAll();
    $next = null;
    if (count($rows) > $limit) {
        array_pop($rows);
        $next = ['b' => (int) $rows[count($rows) - 1]['id']];
    }
    $items = array_map(static function (array $r): array {
        $d = json_decode((string) $r['details'], true) ?: [];
        $reason = (string) ($d['reason'] ?? '');
        return ['id' => (int) $r['id'], 'at' => api_v1_time((string) $r['created_at']), 'reason' => $reason, 'label' => API_CHECKIN_REASONS[$reason] ?? $reason, 'code_tail' => substr((string) ($d['code'] ?? ''), -4), 'by' => community_display_name((string) $r['actor_name']), 'offline' => !empty($d['offline'])];
    }, $rows);
    return api_v1_list($items, $next) + ['total' => count_checkin_rejections_for_event((int) $event['id'])];
}

function api_checkin_routes(): array
{
    return [
        ['GET', '/organizer/checkin/events', fn () => api_checkin_route_events()],
        ['GET', '/organizer/checkin/events/{id}', fn ($p) => api_checkin_route_event($p)],
        ['POST', '/organizer/checkin/events/{id}/scan', fn ($p) => api_checkin_route_scan($p)],
        ['POST', '/organizer/checkin/events/{id}/sync', fn ($p) => api_checkin_route_sync($p)],
        ['GET', '/organizer/checkin/events/{id}/manifest', fn ($p) => api_checkin_route_manifest($p)],
        ['GET', '/organizer/checkin/events/{id}/flagged', fn ($p) => api_checkin_route_flagged($p)],
    ];
}
