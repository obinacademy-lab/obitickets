<?php
declare(strict_types=1);

/**
 * The organizer's account, in the app (Phase H5b of the mobile roadmap, 12/02): the Team (invite, change a role, activate, remove), Settings (profile,
 * organization, payout method), a password change for any signed-in person, and the Failed payments follow-ups (tickets and OBI MARKET) with an email or
 * a WhatsApp message to each buyer. Routes are added to /api/v1 by api_org_account_routes().
 *
 * It is the website's own pages as data (public/org-team.php, org-settings.php, org-followups.php) and uses their functions: invite_team_member,
 * update_team_member_role, revoke_team_member, update_organizer_profile (which emails the owner when the payout number changes), change_own_password,
 * followup_ticket_list / followup_handle and market_followup_list / market_followup_handle (the limits, the message rules and the log are theirs).
 * Permissions are the pages': team.manage (the owner only), dashboard.view (Settings, owner-only edits), tickets.view and market.manage (follow-ups).
 *
 * Differences from the website, on purpose: a changed payout method or number needs the current password in the same request (a stolen phone cannot
 * quietly redirect the money); wrong passwords are limited to 5 an hour per person; the follow-up list sends the app a name and what can be done, never
 * the buyer's raw email address or phone; every follow-up send is counted per organizer per hour on top of the per-order limits; inviting a team member
 * is limited to 20 a day; and a password change keeps the phone that made it signed in (with fresh tokens) while every other phone is signed out.
 */

const API_OAC_INVITES_PER_DAY = 20;
const API_OAC_SENDS_PER_HOUR = 120;
const API_OAC_WRONG_PASSWORDS_PER_HOUR = 5;

// ---------------------------------------------------------------------------------------------------- team

function api_oac_member(array $m, array $registeredEmails): array
{
    $name = trim((string) (($m['name'] ?? '') !== '' ? $m['name'] : ($m['user_name'] ?? '')));
    return [
        'id' => (int) $m['id'], 'name' => $name !== '' ? $name : null, 'email' => (string) $m['email'], 'role' => (string) $m['role'], 'role_label' => ORGANIZER_ROLES[$m['role']] ?? (string) $m['role'],
        'status' => (string) $m['status'], 'invited_at' => api_v1_time($m['invited_at'] ?? null), 'joined_at' => api_v1_time($m['joined_at'] ?? null),
        'can_activate' => $m['status'] === 'INVITED' && isset($registeredEmails[strtolower((string) $m['email'])]),
    ];
}

/** @return list<array<string,mixed>> the whole team, shaped for the app */
function api_oac_members(int $organizerId): array
{
    $rows = get_team_members($organizerId);
    $emails = [];
    $invited = array_values(array_filter(array_column($rows, 'email'), static fn ($e) => $e !== null && $e !== ''));
    if ($invited) {
        $st = db()->prepare('SELECT LOWER(email) FROM users WHERE email IN (' . implode(',', array_fill(0, count($invited), '?')) . ')');
        $st->execute($invited);
        $emails = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
    }
    return array_map(static fn (array $m): array => api_oac_member($m, $emails), $rows);
}

/** One member of this organizer's team, or a 404. */
function api_oac_member_by_id(int $organizerId, int $id): array
{
    foreach (api_oac_members($organizerId) as $m) {
        if ($m['id'] === $id) {
            return $m;
        }
    }
    api_v1_error(404, 'TEAM_MEMBER_NOT_FOUND', 'This person is not on your team.');
}

function api_oac_team_payload(int $organizerId): array
{
    $items = api_oac_members($organizerId);
    $counts = ['active' => 0, 'invited' => 0, 'removed' => 0];
    foreach ($items as $m) {
        $counts[['ACTIVE' => 'active', 'INVITED' => 'invited', 'REVOKED' => 'removed'][$m['status']] ?? 'removed']++;
    }
    return ['items' => $items, 'counts' => $counts, 'roles' => array_map(static fn (string $k, string $l): array => ['key' => $k, 'label' => $l, 'blurb' => ORGANIZER_ROLE_BLURBS[$k] ?? ''], array_keys(ORGANIZER_ROLES), ORGANIZER_ROLES)];
}

/** GET /organizer/team (team.manage: the owner only) */
function api_oac_route_team(): array
{
    [, $ctx] = api_org_ctx('team.manage');
    return api_oac_team_payload((int) $ctx['organizer_id']);
}

/** POST /organizer/team (team.manage) {email, role, name?}: invites someone; if they already have an account they are active at once. */
function api_oac_route_team_invite(): array
{
    [$user, $ctx] = api_org_ctx('team.manage');
    $org = (int) $ctx['organizer_id'];
    $b = api_v1_body();
    $email = strtolower(trim((string) ($b['email'] ?? '')));
    $name = isset($b['name']) ? mb_substr(trim((string) $b['name']), 0, 100) : '';
    if (($hits = api_v1_counter_hit('oac-invite:' . $org, 86400)) !== null && $hits > API_OAC_INVITES_PER_DAY) {
        api_v1_error(429, 'RATE_LIMITED', 'You can invite ' . API_OAC_INVITES_PER_DAY . ' people a day. Please try again tomorrow.', ['Retry-After' => (string) api_v1_window_left(86400)]);
    }
    [$ok, $err, $became] = invite_team_member($org, (int) $user['id'], $email, (string) ($b['role'] ?? ''), $name !== '' ? $name : null) + [2 => null];
    if (!$ok) {
        api_v1_error(422, 'TEAM_REFUSED', (string) $err);
    }
    $member = null;
    foreach (api_oac_members($org) as $m) {
        if (strtolower($m['email']) === $email) {
            $member = $m;
        }
    }
    api_v1_send(201, ['member' => $member, 'became' => $became]);
}

/** PUT /organizer/team/{id} (team.manage) {role} */
function api_oac_route_team_role(array $p): array
{
    [$user, $ctx] = api_org_ctx('team.manage');
    $org = (int) $ctx['organizer_id'];
    $m = api_oac_member_by_id($org, (int) $p['id']);
    $role = (string) (api_v1_body()['role'] ?? '');
    if (!array_key_exists($role, ORGANIZER_ROLES)) {
        api_v1_error(422, 'TEAM_REFUSED', 'Choose a valid role.');
    }
    if ($m['status'] === 'REVOKED') {
        api_v1_error(422, 'TEAM_REFUSED', 'This person was removed. Invite them again to give them a role.');
    }
    update_team_member_role($org, (int) $user['id'], $m['id'], $role);
    return ['member' => api_oac_member_by_id($org, $m['id'])];
}

/** POST /organizer/team/{id}/activate (team.manage): a waiting invitation becomes active once that email has an account. */
function api_oac_route_team_activate(array $p): array
{
    [, $ctx] = api_org_ctx('team.manage');
    $org = (int) $ctx['organizer_id'];
    $m = api_oac_member_by_id($org, (int) $p['id']);
    if ($m['status'] === 'ACTIVE') {
        return ['member' => $m];
    }
    if (!activate_team_member_if_registered($org, $m['id'])) {
        api_v1_error(422, 'NOT_YET', 'This person has not created an obitickets account with that email yet.');
    }
    return ['member' => api_oac_member_by_id($org, $m['id'])];
}

/** DELETE /organizer/team/{id} (team.manage): removes access at once (their phone is refused on its next request). */
function api_oac_route_team_remove(array $p): array
{
    [$user, $ctx] = api_org_ctx('team.manage');
    $org = (int) $ctx['organizer_id'];
    $m = api_oac_member_by_id($org, (int) $p['id']);
    if ($m['status'] !== 'REVOKED') {
        revoke_team_member($org, (int) $user['id'], $m['id']);
    }
    return ['member' => api_oac_member_by_id($org, $m['id'])];
}

// ---------------------------------------------------------------------------------------------------- settings

function api_oac_profile(int $organizerId): array
{
    $st = db()->prepare('SELECT * FROM organizer_profiles WHERE user_id = ?');
    $st->execute([$organizerId]);
    return $st->fetch() ?: [];
}

function api_oac_settings_payload(array $user, array $ctx): array
{
    $org = (int) $ctx['organizer_id'];
    $profile = api_oac_profile($org);
    $verification = (string) ($profile['verification_status'] ?? 'UNVERIFIED');
    $base = ['is_owner' => (bool) $ctx['is_owner'], 'role' => $ctx['role'], 'role_label' => $ctx['role'] === null ? 'Owner' : (ORGANIZER_ROLES[$ctx['role']] ?? (string) $ctx['role']), 'can_edit' => (bool) $ctx['is_owner']];
    if (!$ctx['is_owner']) {
        return $base + ['profile' => ['org_name' => (string) ($profile['org_name'] ?? ''), 'bio' => (string) ($profile['bio'] ?? ''), 'verification_status' => $verification]];
    }
    $st = db()->prepare('SELECT name, email, phone FROM users WHERE id = ?');
    $st->execute([$org]);
    $u = $st->fetch() ?: ['name' => '', 'email' => '', 'phone' => ''];
    return $base + [
        'profile' => ['name' => (string) $u['name'], 'email' => (string) $u['email'], 'phone' => (string) ($u['phone'] ?? ''), 'org_name' => (string) ($profile['org_name'] ?? ''), 'bio' => (string) ($profile['bio'] ?? ''),
            'verification_status' => $verification],
        'payout' => ['provider' => (string) ($profile['payout_provider'] ?? 'MTN_MOMO'), 'phone' => (string) ($profile['payout_phone'] ?? ''),
            'providers' => [['key' => 'MTN_MOMO', 'label' => 'MTN MoMo'], ['key' => 'AIRTEL_MONEY', 'label' => 'Airtel Money'], ['key' => 'BANK', 'label' => 'Bank transfer']]],
    ];
}

/** GET /organizer/settings (dashboard.view): the owner sees everything; a team member sees the organization's public details only. */
function api_oac_route_settings(): array
{
    [$user, $ctx] = api_org_ctx('dashboard.view');
    return api_oac_settings_payload($user, $ctx);
}

/** Counts a wrong password; 429 after too many. @param bool $failed true to count a failure */
function api_oac_password_guard(int $userId, bool $failed): void
{
    $bucket = 'oac-pw-wrong:' . $userId;
    if ($failed) {
        api_v1_counter_hit($bucket, 3600);
    }
    if (api_v1_counter_value($bucket, 3600) >= API_OAC_WRONG_PASSWORDS_PER_HOUR && !$failed) {
        api_v1_error(429, 'RATE_LIMITED', 'Too many wrong passwords. Please wait an hour, or reset your password on the website.', ['Retry-After' => (string) api_v1_window_left(3600)]);
    }
}

/** True when this is the person's real password (counted and limited). */
function api_oac_password_ok(int $userId, string $password): bool
{
    api_oac_password_guard($userId, false);
    $st = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
    $st->execute([$userId]);
    $hash = (string) $st->fetchColumn();
    $good = $password !== '' && $hash !== '' && password_verify($password, $hash);
    if (!$good) {
        api_oac_password_guard($userId, true);
    }
    return $good;
}

/** PUT /organizer/settings (dashboard.view, owner only): only what is sent changes. A changed payout provider or number needs current_password. */
function api_oac_route_settings_save(): array
{
    [$user, $ctx] = api_org_ctx('dashboard.view');
    if (!$ctx['is_owner']) {
        api_v1_error(403, 'FORBIDDEN', 'Only the account owner can change organization settings.');
    }
    $org = (int) $ctx['organizer_id'];
    $b = api_v1_body();
    $now = api_oac_settings_payload($user, $ctx);
    $cur = $now['profile'] + ['payout_provider' => $now['payout']['provider'], 'payout_phone' => $now['payout']['phone']];
    $has = static fn (string $k): bool => array_key_exists($k, $b);
    $str = static fn (string $k): string => $has($k) ? trim((string) $b[$k]) : (string) $cur[$k];
    $f = ['name' => $str('name'), 'phone' => $str('phone'), 'org_name' => $str('org_name'), 'bio' => $str('bio'), 'payout_provider' => $str('payout_provider'), 'payout_phone' => $str('payout_phone')];

    $errors = [];
    if ($f['name'] === '' || mb_strlen($f['name']) > 100) { $errors[] = 'Your name must be 1 to 100 characters.'; }
    if ($f['phone'] !== '' && !preg_match('/^[0-9+() \-]{7,20}$/', $f['phone'])) { $errors[] = 'Enter a valid phone number.'; }
    if ($f['org_name'] === '' || mb_strlen($f['org_name']) > 120) { $errors[] = 'The organization name must be 1 to 120 characters.'; }
    if (mb_strlen($f['bio']) > 1000) { $errors[] = 'The description can be up to 1000 characters.'; }
    if (!in_array($f['payout_provider'], ['MTN_MOMO', 'AIRTEL_MONEY', 'BANK'], true)) {
        $errors[] = 'Choose MTN_MOMO, AIRTEL_MONEY or BANK as the payout provider.';
    } elseif ($f['payout_phone'] !== '') {
        if ($f['payout_provider'] === 'BANK') {
            if (!preg_match('/^[A-Za-z0-9 .\/\-]{4,60}$/', $f['payout_phone'])) { $errors[] = 'Enter the bank account details (4 to 60 letters, digits or spaces).'; }
        } elseif (!payout_valid_phone($f['payout_phone'])) {
            $errors[] = 'Enter a valid Uganda mobile money number, like 0772 123 456.';
        }
    }
    if ($errors) {
        api_v1_error(422, 'SETTINGS_REFUSED', implode(' ', $errors));
    }

    $payoutChanged = $f['payout_provider'] !== $cur['payout_provider'] || payout_digits($f['payout_phone']) !== payout_digits((string) $cur['payout_phone']);
    if ($payoutChanged) {
        $pw = (string) ($b['current_password'] ?? '');
        if ($pw === '') {
            api_v1_error(422, 'PASSWORD_REQUIRED', 'Enter your current password to change where your money is paid.');
        }
        if (!api_oac_password_ok((int) $user['id'], $pw)) {
            api_v1_error(403, 'INVALID_PASSWORD', 'That password is not right.');
        }
    }
    update_organizer_profile($org, $f);
    return api_oac_settings_payload($user, $ctx);
}

/**
 * POST /me/password {current_password, new_password} (any signed-in person): the website's rules (8+ characters). Every other phone is signed out; this
 * phone gets fresh tokens in the answer and stays signed in.
 */
function api_oac_route_password(): array
{
    $me = api_auth_require_user();
    $uid = (int) $me['user']['id'];
    $b = api_v1_body();
    $cur = (string) ($b['current_password'] ?? '');
    $new = (string) ($b['new_password'] ?? '');
    if ($cur === '' || $new === '') {
        api_v1_error(422, 'INVALID_PASSWORD', 'Enter your current password and a new one.');
    }
    if (strlen($new) < 8 || strlen($new) > API_PASSWORD_MAX) {
        api_v1_error(422, 'INVALID_PASSWORD', 'The new password must be 8 to ' . API_PASSWORD_MAX . ' characters.');
    }
    if ($new === $cur) {
        api_v1_error(422, 'INVALID_PASSWORD', 'Choose a password different from your current one.');
    }
    if (!api_oac_password_ok($uid, $cur)) {
        api_v1_error(403, 'INVALID_PASSWORD', 'Your current password is not right.');
    }
    $st = db()->prepare('SELECT device_id, device_name, platform FROM api_sessions WHERE id = ?');
    $st->execute([$me['session_id']]);
    $dev = $st->fetch() ?: ['device_id' => 'device-' . bin2hex(random_bytes(6)), 'device_name' => 'This phone', 'platform' => 'android'];
    [$ok, $err] = change_own_password($uid, $cur, $new);
    if (!$ok) {
        api_v1_error(422, 'INVALID_PASSWORD', (string) $err);
    }
    $tokens = api_auth_start_session($uid, ['id' => (string) $dev['device_id'], 'name' => (string) $dev['device_name'], 'platform' => (string) $dev['platform']]);
    return ['ok' => true, 'tokens' => $tokens, 'signed_out_other_devices' => true];
}

// ---------------------------------------------------------------------------------------------------- failed payments (follow-ups)

/** Which kinds the person may use, and the sender for the messages. @return array{0:array,1:bool,2:bool,3:array} [ctx, tickets, market, sender] */
function api_oac_followup_access(): array
{
    [, $ctx] = api_org_ctx('dashboard.view');
    $tickets = organizer_can($ctx, 'tickets.view');
    $market = organizer_can($ctx, 'market.manage') && market_followup_ready();
    if (!$tickets && !$market) {
        api_v1_error(403, 'FORBIDDEN', 'Your team role cannot do this.');
    }
    if (!followup_ready()) {
        api_v1_error(503, 'NOT_AVAILABLE_YET', 'Follow-ups are being set up. Please check back soon.');
    }
    return [$ctx, $tickets, $market, followup_sender((int) $ctx['actor_id'], $ctx['is_owner'] ? 'ORGANIZER' : 'TEAM')];
}

function api_oac_followup_item(string $kind, array $r, array $sender): array
{
    $id = (int) $r['id'];
    if ($kind === 'tickets') {
        [$canE, $whyE] = followup_channel_check($id, 'EMAIL');
        [$canW, $whyW] = followup_channel_check($id, 'WHATSAPP');
        $eligible = true;
        $whyNot = '';
        $what = (string) $r['event_title'] . ($r['items'] ? ' · ' . $r['items'] : '');
        $extra = ['order_id' => $id, 'event' => ['title' => (string) $r['event_title'], 'slug' => (string) $r['event_slug'], 'starts_at' => api_v1_time($r['starts_at'])],
            'amount' => api_org_money_int($r['total_amount']), 'currency' => (string) ($r['currency'] ?: 'UGX')];
        $message = followup_default_message(['buyer_name' => $r['buyer_name'], 'org_name' => $r['org_name'], 'event_title' => $r['event_title'], 'event_slug' => $r['event_slug']], $sender);
    } else {
        [$canE, $whyE] = market_followup_channel_check($id, 'EMAIL');
        [$canW, $whyW] = market_followup_channel_check($id, 'WHATSAPP');
        $eligible = (bool) $r['eligible'];
        $whyNot = (string) $r['why_not'];
        $what = market_followup_items_text($r);
        $extra = ['order_number' => (string) $r['order_number'], 'store' => (string) $r['store_name'], 'amount' => (int) $r['total_ugx'], 'currency' => 'UGX'];
        $message = market_followup_default_message($r, $sender);
    }
    $hasNumber = ($r['wa'] ?? null) !== null;
    $hasEmail = (bool) filter_var((string) $r['buyer_email'], FILTER_VALIDATE_EMAIL);
    return ['kind' => $kind, 'id' => $id, 'buyer_name' => trim((string) $r['buyer_name']), 'what' => $what, 'created_at' => api_v1_time($r['created_at']), 'emails_sent' => (int) $r['emails'], 'whatsapps_opened' => (int) $r['whatsapps'],
        'last_contact_at' => api_v1_time($r['last_contact'] ?? null), 'eligible' => $eligible, 'why_not' => $eligible ? null : $whyNot,
        'email' => ['can' => $eligible && $hasEmail && $canE, 'why' => !$hasEmail ? 'This buyer has no usable email address.' : ($canE ? null : $whyE)],
        'whatsapp' => ['can' => $eligible && $hasNumber && $canW, 'why' => !$hasNumber ? 'This buyer has no mobile number we can use for WhatsApp.' : ($canW ? null : $whyW)],
        'default_message' => $message] + $extra;
}

/** GET /organizer/followups ?kind=tickets|market: people whose payment failed, newest first, with what can be done for each. */
function api_oac_route_followups(): array
{
    [$ctx, $tickets, $market, $sender] = api_oac_followup_access();
    $org = (int) $ctx['organizer_id'];
    $kind = (string) ($_GET['kind'] ?? '');
    if ($kind !== '' && !in_array($kind, ['tickets', 'market'], true)) {
        api_v1_error(422, 'INVALID_REQUEST', 'kind must be tickets or market.');
    }
    $kind = $kind === 'market' && $market ? 'market' : ($kind === 'tickets' && $tickets ? 'tickets' : ($tickets ? 'tickets' : 'market'));
    $tRows = $tickets ? followup_ticket_list($org) : [];
    $mRows = $market ? market_followup_list($org) : [];
    $rows = $kind === 'market' ? $mRows : $tRows;
    return [
        'kind' => $kind,
        'kinds' => [['key' => 'tickets', 'label' => 'Tickets', 'available' => $tickets, 'count' => count($tRows)], ['key' => 'market', 'label' => 'OBI MARKET', 'available' => $market, 'count' => count($mRows)]],
        'items' => array_map(static fn (array $r): array => api_oac_followup_item($kind, $r, $sender), $rows),
        'limits' => ['max_message' => FOLLOWUP_MAX_MESSAGE, 'cooldown_hours' => FOLLOWUP_COOLDOWN_HOURS, 'max_per_channel' => FOLLOWUP_MAX_PER_CHANNEL, 'list_days' => FOLLOWUP_LIST_DAYS],
    ];
}

/** POST /organizer/followups/{kind}/{id}/{email|whatsapp} {message}: one message about one failed order. */
function api_oac_route_followup_send(array $p): array
{
    [$ctx, $tickets, $market, $sender] = api_oac_followup_access();
    $org = (int) $ctx['organizer_id'];
    $id = (int) $p['id'];
    $kind = (string) $p['kind'];
    $action = $p['channel'] === 'whatsapp' ? 'followup_whatsapp' : 'followup_email';
    if (($hits = api_v1_counter_hit('oac-send:' . $org, 3600)) !== null && $hits > API_OAC_SENDS_PER_HOUR) {
        api_v1_error(429, 'RATE_LIMITED', 'That is a lot of messages in an hour. Please slow down.', ['Retry-After' => (string) api_v1_window_left(3600)]);
    }
    $message = (string) (api_v1_body()['message'] ?? '');
    if ($kind === 'tickets') {
        if (!$tickets || !followup_ticket_owned_by($id, $org)) {
            api_v1_error(404, 'ORDER_NOT_FOUND', 'This order is not yours, or does not exist.');
        }
        $r = followup_handle($id, $sender, $action, $message);
    } elseif ($kind === 'market') {
        if (!$market) {
            api_v1_error(404, 'ORDER_NOT_FOUND', 'This order is not yours, or does not exist.');
        }
        $r = market_followup_handle($id, $org, $sender, $action, $message);
        if (!$r['ok'] && ($r['error'] ?? '') === 'Order not found.') {
            api_v1_error(404, 'ORDER_NOT_FOUND', 'This order is not yours, or does not exist.');
        }
    } else {
        api_v1_error(404, 'ORDER_NOT_FOUND', 'kind must be tickets or market.');
    }
    if (!$r['ok']) {
        api_v1_error(422, 'FOLLOWUP_REFUSED', (string) $r['error']);
    }
    return $p['channel'] === 'whatsapp' ? ['ok' => true, 'whatsapp_url' => (string) $r['redirect']] : ['ok' => true, 'message' => (string) ($r['flash'] ?? 'Email sent.')];
}

// ---------------------------------------------------------------------------------------------------- routes

/** @return list<array{0:string,1:string,2:callable}> */
function api_org_account_routes(): array
{
    return [
        ['GET', '/organizer/team', fn () => api_oac_route_team()],
        ['POST', '/organizer/team', fn () => api_oac_route_team_invite()],
        ['PUT', '/organizer/team/{id}', fn ($p) => api_oac_route_team_role($p)],
        ['POST', '/organizer/team/{id}/activate', fn ($p) => api_oac_route_team_activate($p)],
        ['DELETE', '/organizer/team/{id}', fn ($p) => api_oac_route_team_remove($p)],
        ['GET', '/organizer/settings', fn () => api_oac_route_settings()],
        ['PUT', '/organizer/settings', fn () => api_oac_route_settings_save()],
        ['POST', '/me/password', fn () => api_oac_route_password()],
        ['GET', '/organizer/followups', fn () => api_oac_route_followups()],
        ['POST', '/organizer/followups/{kind}/{id}/email', fn ($p) => api_oac_route_followup_send($p + ['channel' => 'email'])],
        ['POST', '/organizer/followups/{kind}/{id}/whatsapp', fn ($p) => api_oac_route_followup_send($p + ['channel' => 'whatsapp'])],
    ];
}
