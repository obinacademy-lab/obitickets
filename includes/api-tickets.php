<?php
declare(strict_types=1);

/**
 * The app's My Tickets tab (Phase F of the mobile roadmap, 12/01). Routes are added to /api/v1 by api_tickets_routes().
 *
 * One rule decides everything: a ticket belongs to its HOLDER, the friend it was sent to (tickets.holder_user_id), or,
 * when it was never sent, the buyer. Only the holder ever gets the ticket's code. A buyer who sent a ticket away sees
 * "sent to <name>" and no code (the friend's ticket got a new code when they accepted it). Someone else's ticket
 * answers 404, never "forbidden", so ids cannot be probed.
 *
 * Sending, taking back and accepting use the website's own functions (includes/transfers.php), so the rules are the
 * same: unused, paid, before the event starts, the organizer allows it, 10 sends an hour, a new code on accepting.
 * The QR is drawn by the app from the code; it is never fetched from anywhere.
 * Online events: the meeting link is given only to the holder of a valid ticket, and only while the join window is
 * open (30 minutes before the start until the end), through POST /tickets/{id}/join which counts the press.
 */

const API_TICKETS_OFFLINE_MAX = 200;

/** SQL pieces shared by every query here. "holder" = the friend it was sent to, else the buyer. */
function api_tk_from_sql(): string
{
    $mode = events_online_ready() ? 'e.attend_mode' : "'IN_PERSON'";
    return "SELECT t.id, t.ticket_code, t.status, t.checked_in_at, t.holder_user_id,
               o.id AS order_id, o.user_id AS buyer_id, o.status AS order_status,
               tt.name AS tier_name,
               e.id AS event_id, e.title AS event_title, e.slug AS event_slug, e.starts_at AS event_starts_at, e.ends_at AS event_ends_at,
               e.venue_name, e.venue_address, e.banner_image, e.allow_transfers, e.organizer_id, {$mode} AS attend_mode,
               e.online_platform, " . (places_ready() ? 'e.district' : 'NULL') . " AS district
        FROM tickets t
        JOIN order_items oi ON oi.id = t.order_item_id
        JOIN orders o ON o.id = oi.order_id AND o.status = 'PAID'
        JOIN ticket_types tt ON tt.id = oi.ticket_type_id
        JOIN events e ON e.id = o.event_id";
}

/** One ticket the person holds, or 404 (also for someone else's ticket). */
function api_tk_load(int $ticketId, int $userId): array
{
    $st = db()->prepare(api_tk_from_sql() . ' WHERE t.id = ? AND COALESCE(t.holder_user_id, o.user_id) = ?');
    $st->execute([$ticketId, $userId]);
    $row = $st->fetch();
    if (!$row) {
        api_v1_error(404, 'TICKET_NOT_FOUND', 'This ticket is not in your account.');
    }
    return $row;
}

/** Facts about many tickets at once: open sends and who sent received tickets. */
function api_tk_extras(array $ids): array
{
    $out = ['pending' => [], 'from' => []];
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids || !transfers_ready()) {
        return $out;
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = db()->prepare("SELECT ticket_id, to_contact, token FROM ticket_transfers WHERE status = 'PENDING' AND ticket_id IN ($in) ORDER BY id");
    $st->execute($ids);
    foreach ($st->fetchAll() as $r) {
        $out['pending'][(int) $r['ticket_id']] = $r;
    }
    $st = db()->prepare("SELECT tr.ticket_id, u.name FROM ticket_transfers tr JOIN users u ON u.id = tr.from_user_id WHERE tr.status = 'CLAIMED' AND tr.ticket_id IN ($in) ORDER BY tr.id");
    $st->execute($ids);
    foreach ($st->fetchAll() as $r) {
        $out['from'][(int) $r['ticket_id']] = (string) $r['name'];
    }
    return $out;
}

/** A ticket as the app sees it. Only called for tickets the person holds. */
function api_tk_payload(array $r, int $userId, array $extras, bool $full = false): array
{
    $mode = (string) ($r['attend_mode'] ?? 'IN_PERSON');
    $ends = (string) ($r['event_ends_at'] ?: $r['event_starts_at']);
    $pending = $extras['pending'][(int) $r['id']] ?? null;
    $blockRow = $r + ['buyer_id' => $r['buyer_id']];
    $canSend = !$pending && transfers_ready() && transfer_block_reason($blockRow, $userId) === null;
    $out = [
        'id' => (int) $r['id'],
        'code' => (string) $r['ticket_code'],
        'show_qr' => $mode !== 'ONLINE',                 // an online-only ticket is used through Join, not at a gate
        'status' => (string) $r['status'],               // VALID, USED, CANCELLED
        'checked_in_at' => api_v1_time($r['checked_in_at'] ?? null),
        'ticket_type' => (string) $r['tier_name'],
        'order_id' => (int) $r['order_id'],
        'bought_by_me' => (int) $r['buyer_id'] === $userId,
        'received_from' => (int) $r['buyer_id'] === $userId ? null : ($extras['from'][(int) $r['id']] ?? 'a friend'),
        'upcoming' => strtotime($ends) >= time(),
        'can_send' => $canSend,
        'pending_send' => $pending ? ['to' => (string) $pending['to_contact']] + ($full ? ['claim_url' => transfer_claim_url((string) $pending['token'])] : []) : null,
        'event' => [
            'id' => (int) $r['event_id'],
            'title' => (string) $r['event_title'],
            'slug' => (string) $r['event_slug'],
            'starts_at' => api_v1_time($r['event_starts_at']),
            'ends_at' => api_v1_time($r['event_ends_at']),
            'venue_name' => $mode === 'ONLINE' ? null : ($r['venue_name'] ?? null),
            'district' => $r['district'] ?? null,
            'attend_mode' => $mode,
            'image_url' => api_disc_url($r['banner_image'] ?? null),
        ],
    ];
    if ($full) {
        $out['event']['venue_address'] = $mode === 'ONLINE' ? null : ($r['venue_address'] ?? null);
        if ($mode !== 'IN_PERSON') {
            $w = online_join_window(['starts_at' => $r['event_starts_at'], 'ends_at' => $r['event_ends_at']]);
            $out['online'] = [
                'platform' => ($r['online_platform'] ?? '') !== '' ? $r['online_platform'] : null,
                'join_state' => $w['state'],             // before, open, ended
                'opens_at' => date(DATE_ATOM, $w['opens']),
                'closes_at' => date(DATE_ATOM, $w['closes']),
            ];
        }
        if (!$canSend && !$pending && transfers_ready()) {
            $out['cannot_send_because'] = transfer_block_reason($blockRow, $userId);
        }
    }
    return $out;
}

// ---------------------------------------------------------------------------------------------------- routes

/** GET /me/tickets?when=upcoming|past : upcoming soonest first, past newest first. */
function api_tk_route_list(): array
{
    $me = api_auth_require_user();
    $uid = (int) $me['user']['id'];
    $past = ($_GET['when'] ?? 'upcoming') === 'past';
    $limit = api_v1_limit_param(20, 50);
    $offset = max(0, (int) (api_v1_cursor_param()['o'] ?? 0));
    $st = db()->prepare(api_tk_from_sql() . ' WHERE COALESCE(t.holder_user_id, o.user_id) = ?
        AND COALESCE(e.ends_at, e.starts_at) ' . ($past ? '<' : '>=') . ' NOW()
        ORDER BY e.starts_at ' . ($past ? 'DESC' : 'ASC') . ', t.id ASC LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset);
    $st->execute([$uid]);
    $rows = $st->fetchAll();
    $more = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    $extras = api_tk_extras(array_column($rows, 'id'));
    return api_v1_list(array_map(static fn ($r) => api_tk_payload($r, $uid, $extras), $rows), $more ? ['o' => $offset + $limit, 'w' => $past ? 'p' : 'u'] : null);
}

function api_tk_route_show(array $p): array
{
    $me = api_auth_require_user();
    $uid = (int) $me['user']['id'];
    $r = api_tk_load((int) $p['id'], $uid);
    return ['ticket' => api_tk_payload($r, $uid, api_tk_extras([(int) $r['id']]), true)];
}

/**
 * GET /me/tickets/offline : every upcoming valid ticket in one small answer, for the phone to keep for the gate.
 * Sends an ETag; with If-None-Match the answer is 304 when nothing changed.
 */
function api_tk_route_offline(): never
{
    $me = api_auth_require_user();
    $uid = (int) $me['user']['id'];
    $st = db()->prepare(api_tk_from_sql() . " WHERE COALESCE(t.holder_user_id, o.user_id) = ? AND t.status = 'VALID'
        AND COALESCE(e.ends_at, e.starts_at) >= NOW() ORDER BY e.starts_at ASC, t.id ASC LIMIT " . API_TICKETS_OFFLINE_MAX);
    $st->execute([$uid]);
    $items = array_map(static fn ($r) => [
        'id' => (int) $r['id'],
        'code' => (string) $r['ticket_code'],
        'show_qr' => ($r['attend_mode'] ?? 'IN_PERSON') !== 'ONLINE',
        'ticket_type' => (string) $r['tier_name'],
        'holder_name' => (string) $me['user']['name'],
        'event' => ['id' => (int) $r['event_id'], 'title' => (string) $r['event_title'], 'starts_at' => api_v1_time($r['event_starts_at']), 'ends_at' => api_v1_time($r['event_ends_at']), 'venue_name' => $r['venue_name']],
    ], $st->fetchAll());
    $etag = '"' . substr(hash('sha256', (string) json_encode($items)), 0, 32) . '"';
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        api_v1_ctx(['route' => 'GET /me/tickets/offline']);
        http_response_code(304);
        header('ETag: ' . $etag);
        header('X-Request-Id: ' . api_v1_request_id());
        header('Cache-Control: no-store');
        api_v1_log(304);
        exit;
    }
    // Codes change when a ticket is sent on, so the app refreshes this whenever it is online (at least hourly).
    api_v1_send(200, ['tickets' => $items, 'generated_at' => date(DATE_ATOM), 'refresh_after_seconds' => 3600], ['ETag' => $etag]);
}

/** POST /tickets/{id}/send {to: email or Ugandan phone}. */
function api_tk_route_send(array $p): array
{
    $me = api_auth_require_user();
    $user = $me['user'];
    $r = api_tk_load((int) $p['id'], (int) $user['id']);
    $b = api_v1_body();
    $to = trim((string) ($b['to'] ?? ''));
    if (transfer_parse_contact($to) === null) {
        api_v1_error(422, 'INVALID_CONTACT', 'Type your friend\'s email address or Ugandan phone number (07XX XXX XXX).');
    }
    $res = transfer_create((int) $r['id'], $user, $to);
    if (isset($res['error'])) {
        $code = str_contains($res['error'], 'last hour') ? 429 : (str_contains($res['error'], 'own email') ? 422 : 409);
        api_v1_error($code, $code === 429 ? 'RATE_LIMITED' : ($code === 422 ? 'INVALID_CONTACT' : 'CANNOT_SEND'), $res['error']);
    }
    return ['sent' => true, 'via' => $res['via'], 'to' => $res['contact'], 'claim_url' => $res['url'],
        'message' => $res['via'] === 'email' ? 'Sent. They will get an email to accept it.' : ($res['via'] === 'sms' ? 'Sent by SMS.' : 'Ready. Share the link with your friend.')];
}

/** DELETE /tickets/{id}/send : take back an open send (the link stops working). */
function api_tk_route_unsend(array $p): array
{
    $me = api_auth_require_user();
    $uid = (int) $me['user']['id'];
    $r = api_tk_load((int) $p['id'], $uid);
    if (!transfer_cancel((int) $r['id'], $uid)) {
        api_v1_error(409, 'NOTHING_TO_TAKE_BACK', 'That send was already accepted or taken back.');
    }
    return ['taken_back' => true];
}

function api_tk_token(array $p): string
{
    $t = strtolower((string) ($p['token'] ?? ''));
    if (!preg_match('/^[a-f0-9]{64}$/', $t)) {
        api_v1_error(404, 'CLAIM_NOT_FOUND', 'This ticket link is not valid.');
    }
    return $t;
}

/** GET /claims/{token} : what a ticket link holds, before accepting (no code is shown). */
function api_tk_route_claim_preview(array $p): array
{
    $me = api_auth_require_user();
    $tr = transfer_by_token(api_tk_token($p));
    if (!$tr) {
        api_v1_error(404, 'CLAIM_NOT_FOUND', 'This ticket link is not valid.');
    }
    $t = $tr['ticket'];
    $own = (int) $tr['from_user_id'] === (int) $me['user']['id'];
    $why = $tr['status'] !== 'PENDING' ? 'This ticket link has already been used or was taken back by the sender.'
        : ($own ? 'This is your own ticket. Share the link with your friend so they can accept it.' : transfer_block_reason($t, (int) $tr['from_user_id']));
    return [
        'from_name' => (string) $tr['from_name'],
        'status' => (string) $tr['status'],
        'can_accept' => $why === null,
        'cannot_accept_because' => $why,
        'ticket_type' => (string) $t['tier_name'],
        'event' => ['id' => (int) $t['event_id'], 'title' => (string) $t['event_title'], 'starts_at' => api_v1_time($t['event_starts_at']), 'venue_name' => $t['venue_name'], 'image_url' => api_disc_url($t['banner_image'] ?? null)],
    ];
}

/** POST /claims/{token} : accept a ticket a friend sent. It gets a new code and moves to My Tickets. */
function api_tk_route_claim(array $p): array
{
    $me = api_auth_require_user();
    $user = $me['user'];
    $res = transfer_claim(api_tk_token($p), $user);
    if (isset($res['error'])) {
        api_v1_error(409, 'CANNOT_ACCEPT', $res['error']);
    }
    $r = api_tk_load((int) $res['ticket_id'], (int) $user['id']);
    return ['ticket' => api_tk_payload($r, (int) $user['id'], api_tk_extras([(int) $r['id']]), true)];
}

/** POST /tickets/{id}/join : the meeting link of an online event, only for a valid ticket while the window is open. */
function api_tk_route_join(array $p): array
{
    $me = api_auth_require_user();
    $uid = (int) $me['user']['id'];
    $r = api_tk_load((int) $p['id'], $uid);
    if (($r['attend_mode'] ?? 'IN_PERSON') === 'IN_PERSON') {
        api_v1_error(409, 'NOT_ONLINE', 'This event is in person. Show your QR code at the gate.');
    }
    if ($r['status'] === 'CANCELLED') {
        api_v1_error(409, 'TICKET_CANCELLED', 'This ticket has been cancelled.');
    }
    $st = db()->prepare('SELECT online_url, online_notes, online_platform, starts_at, ends_at FROM events WHERE id = ?');
    $st->execute([(int) $r['event_id']]);
    $e = $st->fetch();
    $w = online_join_window($e);
    if ($w['state'] !== 'open' || empty($e['online_url'])) {
        api_v1_error(409, $w['state'] === 'ended' ? 'JOIN_ENDED' : 'JOIN_NOT_OPEN',
            $w['state'] === 'ended' ? 'This event has ended.' : 'Joining opens ' . ONLINE_JOIN_OPENS_MINUTES . ' minutes before the start (' . date('D j M, g:i A', $w['opens']) . ').');
    }
    record_online_join((int) $r['event_id'], $uid);
    return ['url' => (string) $e['online_url'], 'platform' => $e['online_platform'] ?: null, 'notes' => ($e['online_notes'] ?? '') !== '' ? $e['online_notes'] : null, 'closes_at' => date(DATE_ATOM, $w['closes'])];
}

/** @return list<array{0:string,1:string,2:callable}> */
function api_tickets_routes(): array
{
    return [
        ['GET', '/me/tickets', fn () => api_tk_route_list()],
        ['GET', '/me/tickets/offline', fn () => api_tk_route_offline()],
        ['GET', '/tickets/{id}', fn ($p) => api_tk_route_show($p)],
        ['POST', '/tickets/{id}/send', fn ($p) => api_tk_route_send($p)],
        ['DELETE', '/tickets/{id}/send', fn ($p) => api_tk_route_unsend($p)],
        ['POST', '/tickets/{id}/join', fn ($p) => api_tk_route_join($p)],
        ['GET', '/claims/{token}', fn ($p) => api_tk_route_claim_preview($p)],
        ['POST', '/claims/{token}', fn ($p) => api_tk_route_claim($p)],
    ];
}
