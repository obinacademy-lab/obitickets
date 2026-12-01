<?php
declare(strict_types=1);

/**
 * Socials in the app, part 2: people and private messages (Phase G2 of the mobile roadmap, 12/01). Routes are added to
 * /api/v1 by api_chat_routes(). Everything needs a sign-in. Every rule is the website's own (includes/social.php):
 *  - a stranger's chat is a REQUEST until accepted (unless you already follow them); they may send 3 messages until
 *    then; replying accepts it
 *  - 20 messages a minute and 300 a day per person; 1,000 characters a message
 *  - nobody can message or follow someone when either of them blocked the other; blocked chats leave the inbox
 *  - "delete chat" hides the chat on your side only; the other person keeps their copy
 * Only the two people in a chat can read it: anyone else gets 404.
 * New messages: while a chat is open, the app asks GET /chats/{id}/messages?after=<last id> every few seconds (push
 * notifications for messages come in Phase I).
 */

const API_CHAT_POLL_SECONDS = 3;

function api_chat_require(): array
{
    $me = api_auth_require_user();
    if (!social_ready()) {
        api_v1_error(503, 'NOT_AVAILABLE_YET', 'Messages are not switched on yet.');
    }
    return $me['user'];
}

/** A person as the app sees them. */
function api_chat_person(array $p): array
{
    return [
        'id' => (int) $p['id'],
        'name' => (string) $p['name'],
        'handle' => ($p['handle'] ?? '') !== '' ? $p['handle'] : null,
        'avatar_url' => api_disc_url($p['avatar'] ?? null),
        'is_organizer' => !empty($p['organizer']),
        'verified' => !empty($p['verified']),
    ];
}

function api_chat_message(array $m): array
{
    $ev = $m['event'] ?? null;
    if ($ev) {
        $ev['url'] = api_disc_url($ev['url'] ?? null);
        $ev['image'] = api_disc_url($ev['image'] ?? null);
    }
    return ['id' => (int) $m['id'], 'mine' => (bool) $m['mine'], 'body' => (string) $m['body'], 'event' => $ev, 'sent_at' => date(DATE_ATOM, (int) $m['at']), 'time' => (string) $m['time']];
}

/** The chat the viewer is in, or 404 (also for chats between other people). */
function api_chat_load(int $convId, int $uid): array
{
    $c = dm_conversation($convId, $uid);
    if (!$c) {
        api_v1_error(404, 'CHAT_NOT_FOUND', 'Chat not found.');
    }
    return $c;
}

/** A website function said no: the matching status and code. */
function api_chat_fail(string $msg): never
{
    if (str_contains($msg, 'yourself')) {   // "You can't message yourself." / "...follow yourself." are not blocks
        api_v1_error(422, 'NOT_ALLOWED', $msg);
    }
    if (str_contains($msg, 'too quickly')) {
        api_v1_error(429, 'RATE_LIMITED', $msg);
    }
    if (str_contains($msg, 'accept your message request')) {
        api_v1_error(409, 'REQUEST_LIMIT', $msg);
    }
    if (str_contains($msg, "can't message") || str_contains($msg, "can't follow")) {
        api_v1_error(403, 'BLOCKED', $msg);
    }
    if (str_contains($msg, 'not available') || str_contains($msg, 'not found')) {
        api_v1_error(404, 'NOT_FOUND', $msg);
    }
    api_v1_error(422, 'NOT_ALLOWED', $msg);
}

// ---------------------------------------------------------------------------------------------------- inbox

/** GET /chats?tab=chats|requests */
function api_chat_route_inbox(): array
{
    $u = api_chat_require();
    $tab = ($_GET['tab'] ?? '') === 'requests' ? 'requests' : 'chats';
    $items = array_map(static fn ($i) => [
        'id' => (int) $i['id'],
        'with' => api_chat_person($i['other']),
        'preview' => (string) $i['preview'],
        'last_message_at' => date(DATE_ATOM, (int) $i['at']),
        'ago' => social_ago((int) $i['at']),
        'unread' => (int) $i['unread'],
        'waiting_for_them' => (bool) $i['pending'],      // I started it and they have not accepted yet
    ], dm_inbox((int) $u['id'], $tab));
    return api_v1_list($items, null) + ['tab' => $tab, 'counts' => dm_unread_counts((int) $u['id'])];
}

/** GET /chats/unread : for the tab-bar dot and the badges. */
function api_chat_route_unread(): array
{
    $u = api_chat_require();
    return dm_unread_counts((int) $u['id']) + ['has_unread' => dm_has_unread((int) $u['id'])];
}

/** POST /chats {user_id} : open (or find) the chat with someone. */
function api_chat_route_open(): never
{
    $u = api_chat_require();
    $other = (int) (api_v1_body()['user_id'] ?? 0);
    $existing = $other > 0 ? dm_find((int) $u['id'], $other) : null;
    $r = dm_open((int) $u['id'], $other);
    if (!$r['ok']) {
        api_chat_fail((string) $r['error']);
    }
    api_v1_send($existing ? 200 : 201, ['chat' => api_chat_header(api_chat_load((int) $r['id'], (int) $u['id']), (int) $u['id'])]);
}

/** The chat's header: who, request state, what the other person has seen, typing. */
function api_chat_header(array $c, int $uid): array
{
    $other = social_person((int) $c['other_id']);
    $blocked = social_blocked_between($uid, (int) $c['other_id']);
    return [
        'id' => (int) $c['id'],
        'with' => $other ? api_chat_person($other) : null,
        'accepted' => $c['accepted_at'] !== null,
        'is_request_for_me' => (bool) $c['is_request_for_me'],     // a stranger wrote first: Accept, or reply to accept
        'waiting_for_them' => $c['accepted_at'] === null && (int) $c['started_by'] === $uid,
        'seen_up_to' => dm_other_read_id($c),                     // their last read message id ("Seen")
        'typing' => !$blocked && dm_other_typing($c),
        'i_blocked' => social_i_blocked($uid, (int) $c['other_id']),
        'can_send' => !$blocked && $other !== null,
        'poll_seconds' => API_CHAT_POLL_SECONDS,
    ];
}

function api_chat_route_show(array $p): array
{
    $u = api_chat_require();
    return ['chat' => api_chat_header(api_chat_load((int) $p['id'], (int) $u['id']), (int) $u['id'])];
}

// ---------------------------------------------------------------------------------------------------- messages

/**
 * GET /chats/{id}/messages            the latest 60 (marks them read)
 *                         ?after=<id> only newer ones, for polling (marks them read)
 *                         ?before=<id> 40 older ones, for scrolling up
 */
function api_chat_route_messages(array $p): array
{
    $u = api_chat_require();
    $uid = (int) $u['id'];
    $c = api_chat_load((int) $p['id'], $uid);
    $after = max(0, (int) ($_GET['after'] ?? 0));
    $before = max(0, (int) ($_GET['before'] ?? 0));
    if ($before > 0) {
        $msgs = dm_messages($uid, (int) $c['id'], 0, 40, $before);
    } else {
        $msgs = dm_messages($uid, (int) $c['id'], $after, 60);
        if ($msgs) {
            dm_mark_read($uid, (int) $c['id'], (int) end($msgs)['id']);
        }
    }
    $c = dm_conversation((int) $c['id'], $uid);   // fresh read / typing state
    return [
        'items' => array_map('api_chat_message', $msgs),
        'has_older' => $before > 0 ? count($msgs) === 40 : ($after === 0 && count($msgs) === 60),
        'seen_up_to' => dm_other_read_id($c),
        'typing' => !social_blocked_between($uid, (int) $c['other_id']) && dm_other_typing($c),
        'accepted' => $c['accepted_at'] !== null,
    ];
}

/** POST /chats/{id}/messages {body, event_id?} : send (an event can be shared in a message). */
function api_chat_route_send(array $p): never
{
    $u = api_chat_require();
    $uid = (int) $u['id'];
    $c = api_chat_load((int) $p['id'], $uid);
    $b = api_v1_body();
    $eventId = !empty($b['event_id']) ? (int) $b['event_id'] : null;
    $r = dm_send($uid, (int) $c['id'], (string) ($b['body'] ?? ''), $eventId);
    if (!$r['ok']) {
        api_chat_fail((string) $r['error']);
    }
    api_v1_send(201, ['message' => $r['message'] ? api_chat_message($r['message']) : null]);
}

/** PUT /chats/{id}/typing {typing: true|false} */
function api_chat_route_typing(array $p): array
{
    $u = api_chat_require();
    $c = api_chat_load((int) $p['id'], (int) $u['id']);
    return ['ok' => dm_set_typing((int) $u['id'], (int) $c['id'], !empty(api_v1_body()['typing']))];
}

function api_chat_route_accept(array $p): array
{
    $u = api_chat_require();
    $c = api_chat_load((int) $p['id'], (int) $u['id']);
    if (!dm_accept((int) $u['id'], (int) $c['id'])) {
        api_v1_error(409, 'NOTHING_TO_ACCEPT', 'This chat is not a message request waiting for you.');
    }
    return ['accepted' => true];
}

/** DELETE /chats/{id} : "delete chat" on my side only. */
function api_chat_route_clear(array $p): array
{
    $u = api_chat_require();
    $c = api_chat_load((int) $p['id'], (int) $u['id']);
    dm_clear((int) $u['id'], (int) $c['id']);
    return ['cleared' => true];
}

/** POST /chats/{id}/report {reason, block?} */
function api_chat_route_report(array $p): array
{
    $u = api_chat_require();
    $c = api_chat_load((int) $p['id'], (int) $u['id']);
    $b = api_v1_body();
    $reason = (string) ($b['reason'] ?? '');
    $key = null;
    foreach (array_keys(DM_REPORT_REASONS) as $k) {
        if (strcasecmp($k, $reason) === 0) {
            $key = $k;
        }
    }
    if ($key === null) {
        api_v1_error(422, 'UNKNOWN_REASON', 'Pick one of: ' . implode(', ', array_keys(DM_REPORT_REASONS)) . '.');
    }
    $r = dm_report((int) $u['id'], (int) $c['id'], $key, !empty($b['block']));
    if (!$r['ok']) {
        api_chat_fail((string) $r['error']);
    }
    return ['reported' => true, 'blocked' => !empty($b['block'])];
}

// ---------------------------------------------------------------------------------------------------- people

/** GET /users/{id} : a person's card. */
function api_chat_route_user(array $p): array
{
    $viewer = api_auth_optional_user();
    $id = (int) $p['id'];
    $person = social_ready() ? social_person($id) : null;
    if (!$person) {
        api_v1_error(404, 'USER_NOT_FOUND', 'This person is not available.');
    }
    $vid = $viewer ? (int) $viewer['id'] : 0;
    return ['user' => api_chat_person($person) + social_counts($id) + [
        'is_me' => $vid === $id,
        'i_follow' => $vid ? social_is_following($vid, $id) : false,
        'follows_me' => $vid ? social_is_following($id, $vid) : false,
        'i_blocked' => $vid ? social_i_blocked($vid, $id) : false,
    ]];
}

function api_chat_route_follow(array $p, bool $on): array
{
    $u = api_chat_require();
    $r = social_follow((int) $u['id'], (int) $p['id'], $on);
    if (!$r['ok']) {
        api_chat_fail((string) $r['error']);
    }
    return ['following' => (bool) $r['following'], 'followers' => (int) $r['followers']];
}

/** GET /users/{id}/followers and /following : 50 at a time. */
function api_chat_route_follow_list(array $p, string $which): array
{
    $viewer = api_auth_optional_user();
    if (!social_ready() || !social_person((int) $p['id'])) {
        api_v1_error(404, 'USER_NOT_FOUND', 'This person is not available.');
    }
    $offset = max(0, (int) (api_v1_cursor_param()['o'] ?? 0));
    $rows = social_follow_list((int) $p['id'], $which, $viewer ? (int) $viewer['id'] : null, 51, $offset);
    $more = count($rows) > 50;
    $items = array_map(static fn ($r) => api_chat_person($r) + ['i_follow' => !empty($r['i_follow']), 'is_me' => !empty($r['is_me'])], array_slice($rows, 0, 50));
    return api_v1_list($items, $more ? ['o' => $offset + 50] : null);
}

/** @return list<array{0:string,1:string,2:callable}> */
function api_chat_routes(): array
{
    return [
        ['GET', '/chats', fn () => api_chat_route_inbox()],
        ['POST', '/chats', fn () => api_chat_route_open()],
        ['GET', '/chats/unread', fn () => api_chat_route_unread()],
        ['GET', '/chats/{id}', fn ($p) => api_chat_route_show($p)],
        ['DELETE', '/chats/{id}', fn ($p) => api_chat_route_clear($p)],
        ['GET', '/chats/{id}/messages', fn ($p) => api_chat_route_messages($p)],
        ['POST', '/chats/{id}/messages', fn ($p) => api_chat_route_send($p)],
        ['PUT', '/chats/{id}/typing', fn ($p) => api_chat_route_typing($p)],
        ['POST', '/chats/{id}/accept', fn ($p) => api_chat_route_accept($p)],
        ['POST', '/chats/{id}/report', fn ($p) => api_chat_route_report($p)],
        ['GET', '/users/{id}', fn ($p) => api_chat_route_user($p)],
        ['PUT', '/users/{id}/follow', fn ($p) => api_chat_route_follow($p, true)],
        ['DELETE', '/users/{id}/follow', fn ($p) => api_chat_route_follow($p, false)],
        ['GET', '/users/{id}/followers', fn ($p) => api_chat_route_follow_list($p, 'followers')],
        ['GET', '/users/{id}/following', fn ($p) => api_chat_route_follow_list($p, 'following')],
    ];
}
