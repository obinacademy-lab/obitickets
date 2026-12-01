<?php
declare(strict_types=1);

require_once __DIR__ . '/iotec.php';

class InsufficientTicketsException extends RuntimeException
{
}

/**
 * obitickets' cut of every ticket sold, owed by the organizer (not the
 * buyer — see the buyer-facing SERVICE_FEE_PER_TICKET below for that
 * separate fee). Applied to subtotal_amount at the moment of purchase and
 * stored on the order, so a rate change never rewrites past orders: orders
 * paid before 4 Nov 2026 keep the 10% they were charged, new ones pay 5%.
 * Free tickets carry no commission at all.
 */
const PLATFORM_COMMISSION_RATE = 0.05;

/** The rate as people read it: "5", or "7.5" if it ever has a decimal. Every page that quotes the rate uses this. */
function commission_percent_label(): string
{
    return rtrim(rtrim(number_format(PLATFORM_COMMISSION_RATE * 100, 2, '.', ''), '0'), '.');
}

/**
 * Flat fee charged to the BUYER on top of every ticket, in UGX (obitickets
 * currently operates in Uganda only — see TICKET_CURRENCIES in events.php).
 * Unlike PLATFORM_COMMISSION_RATE above, this is per ticket, not a
 * percentage of the order — see checkout.php for where it's applied.
 */
const SERVICE_FEE_PER_TICKET = 500; // UGX; was 700 until 2026-11-14 (orders keep the fee they were charged)

/**
 * Stamped by cron/expire-stale-orders.php on an order it failed on its own
 * say-so rather than iotec's. Also how recheck_order_payment() recognises an
 * order that was failed that way while a real transaction existed — the one
 * kind of FAILED order that might secretly have been paid (an earlier version
 * of that cron failed orders on age alone, before it asked iotec).
 */
const STALE_ORDER_EXPIRY_MESSAGE = 'Payment request expired — please try again.';

/**
 * A developer's computer (APP_ENV development): its .env holds the LIVE ioTec keys, so ticket payments there never start,
 * never check a real payment and never text a phone (12/01, same rule as gifts and coins). The live site is unchanged.
 */
function payments_is_development(): bool
{
    return defined('APP_ENV') && APP_ENV === 'development';
}

/** Stands in for ioTec on a development computer: refuses, so the order fails cleanly and nothing is sent. */
function payments_refuse_on_development(): array
{
    throw new IotecException('Real payments are switched off on this development computer.');
}

function generate_ticket_code(): string
{
    return 'OT-' . strtoupper(bin2hex(random_bytes(5)));
}

/**
 * Rebuilds a checkout cart from the session's pending_checkout selection —
 * shared by checkout.php's own page render and api/initiate-payment.php's
 * POST action, so the two can never disagree about the same cart's total.
 * Only tier ids and requested quantities come from $pending; price and
 * availability are always re-read from the DB right here, never trusted
 * from anything client-supplied.
 * @return array{event:array,lineItems:list<array>,subtotal:float,fee:float,total:float,currency:string}|array{error:string}
 */
function resolve_checkout_cart(array $pending, ?int $userId = null): array
{
    $event = get_event_by_slug((string) ($pending['event_slug'] ?? ''));
    if (!$event) {
        return ['error' => 'event_not_found'];
    }
    // A finished event can't sell: guards the checkout page and the payment
    // API even if someone replays an old cart or posts the form by hand.
    if (event_has_ended($event)) {
        return ['error' => 'event_ended'];
    }

    $tiersById = [];
    foreach (get_ticket_types_for_event((int) $event['id']) as $t) {
        $tiersById[(int) $t['id']] = $t;
    }

    $lineItems = [];
    $subtotal = 0.0;
    $ticketCount = 0;      // every ticket in the cart
    $paidTicketCount = 0;  // only these carry the service fee
    $currency = null;
    $notices = [];
    $hitLimit = false;
    foreach (($pending['qty'] ?? []) as $tierId => $qty) {
        $qty = (int) $qty;
        $tierId = (int) $tierId;
        if ($qty < 1 || !isset($tiersById[$tierId])) {
            continue;
        }
        $tier = $tiersById[$tierId];
        $available = !empty($tier['sales_paused']) ? 0 : max(0, (int) $tier['quantity_total'] - (int) $tier['quantity_sold']);
        $qty = min($qty, $available); // never let a stale cart request more than is actually left (paused tiers show 0 available)
        // A per-person limit (free tickets default to a few each) also counts what this person already holds.
        $limit = tier_person_limit($tier);
        if ($limit !== null && $qty > 0) {
            $allowed = $userId !== null ? max(0, $limit - tickets_held_by_user_for_tier($userId, $tierId)) : $limit;
            if ($qty > $allowed) {
                $notices[] = $allowed > 0
                    ? "\"{$tier['name']}\" is limited to {$limit} per person, so we kept {$allowed} in your order."
                    : "You already have the maximum of {$limit} \"{$tier['name']}\" ticket(s) for this event.";
                $qty = $allowed;
                $hitLimit = true;
            }
        }
        if ($qty < 1) {
            continue;
        }
        $lineTotal = $qty * (float) $tier['price'];
        $subtotal += $lineTotal;
        // A group ticket ("Table for 4") lets in several people: one QR each, and the buyer fee per person (migration 042).
        $admits = function_exists('tier_admits') ? tier_admits($tier) : 1;
        $ticketCount += $qty * $admits;
        if ((float) $tier['price'] > 0) {
            $paidTicketCount += $qty * $admits;
        }
        $currency = $currency ?? $tier['currency'];
        $lineItems[] = [
            'tier_id' => $tierId,
            'name' => $tier['name'],
            'quantity' => $qty,
            'admits' => $admits,
            'unit_price' => (float) $tier['price'],
            'line_total' => $lineTotal,
            'deal' => function_exists('tier_deal') ? tier_deal($tier) : null,
        ];
    }

    if (!$lineItems) {
        return ['error' => $hitLimit ? 'limit_reached' : 'no_tickets_selected', 'notices' => $notices];
    }

    $currency = $currency ?? 'UGX';
    // The service fee is charged per PAID ticket. A free ticket costs nothing, and a cart of only free tickets
    // totals zero, which skips the payment step entirely.
    $fee = $paidTicketCount * SERVICE_FEE_PER_TICKET;

    // Discounts (migration 040) come off the ticket money only, never the service fee. 'subtotal' below is AFTER
    // discounts: it is what the organizer earns before commission, exactly what orders.subtotal_amount stores.
    $gross = $subtotal;
    $discounts = [];      // [label, amount] lines shown at checkout
    $promo = null;
    $promoError = null;
    // "Buy 5, pay for 4" deals first (migration 042): every full group of 5 gets 1 free.
    if (discounts_ready()) {
        foreach ($lineItems as $li) {
            if (!empty($li['deal']) && $li['unit_price'] > 0) {
                [$buy, $pay] = $li['deal'];
                $free = intdiv((int) $li['quantity'], $buy) * ($buy - $pay);
                if ($free > 0) {
                    $discounts[] = ['Buy ' . $buy . ', pay ' . $pay . ' (' . $li['name'] . ')', $free * $li['unit_price']];
                }
            }
        }
    }
    $afterDeals = $gross - array_sum(array_column($discounts, 1));
    $promoCode = strtoupper(trim((string) ($pending['promo'] ?? '')));
    if ($promoCode !== '' && discounts_ready() && $afterDeals > 0) {
        [$promo, $promoError] = promo_lookup($promoCode, (int) $event['id'], $afterDeals);
        if ($promo) {
            $amount = $promo['discount_type'] === 'PERCENT'
                ? round($afterDeals * min(100.0, (float) $promo['discount_value']) / 100, 0)
                : (float) $promo['discount_value'];
            $discounts[] = ['Promo ' . $promo['code'], min($amount, $afterDeals)];
        }
    }
    $discount = min($gross, array_sum(array_column($discounts, 1)));
    $subtotal = $gross - $discount;

    return [
        'event' => $event,
        'lineItems' => $lineItems,
        'gross' => $gross,
        'discount' => $discount,
        'discounts' => $discounts,
        'promo' => $promo,
        'promoCode' => $promoCode,
        'promoError' => $promoError,
        'subtotal' => $subtotal,
        'fee' => $fee,
        'total' => $subtotal + $fee,
        'currency' => $currency,
        'paidTicketCount' => $paidTicketCount,
        'isFree' => ($subtotal + $fee) <= 0.0,
        'notices' => $notices,
    ];
}

/** Discounts at checkout are switched on by migration 040. */
function discounts_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) db()->query("SHOW COLUMNS FROM orders LIKE 'discount_amount'")->fetch();
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * Checks a promo code for this event and this order size. Returns [row, null] when it applies, else [null, reason].
 * Only codes made for this event apply: their discount comes out of that event's ticket money. Site-wide admin codes
 * (no event) are refused until the owner decides who pays for them.
 */
function promo_lookup(string $code, int $eventId, float $gross): array
{
    if (!preg_match('/^[A-Z0-9_-]{3,32}$/', $code)) {
        return [null, 'That promo code is not valid.'];
    }
    $stmt = db()->prepare('SELECT * FROM promo_codes WHERE code = ?');
    $stmt->execute([$code]);
    $p = $stmt->fetch();
    if (!$p || !(int) $p['active']) {
        return [null, 'That promo code is not valid.'];
    }
    if ((int) ($p['event_id'] ?? 0) !== $eventId) {
        return [null, 'That promo code is not for this event.'];
    }
    $now = time();
    if (!empty($p['starts_at']) && strtotime((string) $p['starts_at']) > $now) {
        return [null, 'That promo code is not open yet.'];
    }
    if (!empty($p['ends_at']) && strtotime((string) $p['ends_at']) < $now) {
        return [null, 'That promo code has expired.'];
    }
    if ($p['max_uses'] !== null && (int) $p['used_count'] >= (int) $p['max_uses']) {
        return [null, 'That promo code has been fully used.'];
    }
    if ($p['min_order_amount'] !== null && $gross < (float) $p['min_order_amount']) {
        return [null, 'That promo code needs an order of at least UGX ' . number_format((float) $p['min_order_amount']) . '.'];
    }
    return [$p, null];
}

/**
 * Reserves stock and creates a PENDING order, then kicks off a real iotec
 * mobile money collection request against the buyer's phone. Reservation
 * happens now — not when the payment later confirms — inside the same
 * row-locked (SELECT ... FOR UPDATE) transaction the old simulated-payment
 * version used, so two attendees racing for the last ticket still can't
 * both succeed even though confirmation is now async (one of them approving
 * a prompt on their phone for the next several seconds). If the payment
 * later fails, release_order_or_noop() below releases this same reservation.
 *
 * Known gap, flagged rather than silently left unhandled: an attendee who
 * simply abandons the mobile money prompt (closes the tab, never approves
 * or declines) leaves their order PENDING and its stock reserved forever —
 * there's no cron sweep yet to expire a stale PENDING order and release it.
 * Worth building once this is deployed somewhere a real cron can run.
 *
 * @param list<array{tier_id:int,name:string,quantity:int,unit_price:float,line_total:float}> $lineItems
 * @return int the new order's id — check its `status` afterwards, since an
 *             immediate iotec failure (bad credentials, network error) is
 *             reported by leaving the order FAILED rather than by throwing.
 * @throws InsufficientTicketsException if any line item no longer has enough stock
 */
function create_pending_order(
    int $userId,
    int $eventId,
    string $eventTitle,
    array $lineItems,
    float $subtotal,
    float $fee,
    float $total,
    string $currency,
    string $phone,
    array $extra = [],          // ['discount' => float, 'promo_id' => ?int, 'note' => ?string] from the cart (migration 040)
    ?callable $collect = null    // test hook with the signature of iotec_initiate_collection(); null = real ioTec (refused on a development computer)
): int {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // A promo code with a use limit is re-checked under a lock so two buyers cannot both take its last use.
        if (!empty($extra['promo_id'])) {
            $p = $pdo->prepare('SELECT max_uses, used_count, active FROM promo_codes WHERE id = ? FOR UPDATE');
            $p->execute([(int) $extra['promo_id']]);
            $pr = $p->fetch();
            if (!$pr || !(int) $pr['active'] || ($pr['max_uses'] !== null && (int) $pr['used_count'] >= (int) $pr['max_uses'])) {
                throw new InsufficientTicketsException('That promo code was just used up. Please start your order again without it.');
            }
        }
        foreach ($lineItems as $item) {
            $stmt = $pdo->prepare('SELECT * FROM ticket_types WHERE id = ? FOR UPDATE');
            $stmt->execute([$item['tier_id']]);
            $row = $stmt->fetch();
            if (!$row || !empty($row['sales_paused']) || ($row['quantity_sold'] + $item['quantity']) > $row['quantity_total']) {
                throw new InsufficientTicketsException(
                    "Sorry, \"{$item['name']}\" no longer has enough tickets available. Please go back and adjust your order."
                );
            }
            // Re-check the per-person limit now that this ticket type is locked, so two quick submissions
            // cannot both slip under it.
            $limit = tier_person_limit($row);
            if ($limit !== null && tickets_held_by_user_for_tier($userId, (int) $item['tier_id']) + $item['quantity'] > $limit) {
                throw new InsufficientTicketsException(
                    "\"{$item['name']}\" is limited to {$limit} per person and you already have your share."
                );
            }
        }

        $commission = round($subtotal * PLATFORM_COMMISSION_RATE, 2);

        $stmt = $pdo->prepare('
            INSERT INTO orders (user_id, event_id, status, subtotal_amount, service_fee_amount, commission_amount, total_amount, currency, payment_method, phone)
            VALUES (?, ?, "PENDING", ?, ?, ?, ?, ?, ?, ?)
        ');
        // A free order has no payment method and no phone to charge.
        $stmt->execute([$userId, $eventId, $subtotal, $fee, $commission, $total, $currency, $total > 0 ? 'MOBILE_MONEY' : null, $total > 0 ? $phone : null]);
        $orderId = (int) $pdo->lastInsertId();
        if (discounts_ready() && ((float) ($extra['discount'] ?? 0) > 0 || !empty($extra['promo_id']))) {
            $pdo->prepare('UPDATE orders SET discount_amount = ?, promo_code_id = ?, discount_note = ? WHERE id = ?')
                ->execute([round((float) ($extra['discount'] ?? 0), 2), $extra['promo_id'] ?? null, isset($extra['note']) ? mb_substr((string) $extra['note'], 0, 160) : null, $orderId]);
        }

        foreach ($lineItems as $item) {
            $stmt = $pdo->prepare('INSERT INTO order_items (order_id, ticket_type_id, quantity, unit_price) VALUES (?, ?, ?, ?)');
            $stmt->execute([$orderId, $item['tier_id'], $item['quantity'], $item['unit_price']]);
            if (bundles_ready() && (int) ($item['admits'] ?? 1) > 1) {
                $pdo->prepare('UPDATE order_items SET admits = ? WHERE id = ?')->execute([(int) $item['admits'], (int) $pdo->lastInsertId()]);
            }

            $pdo->prepare('UPDATE ticket_types SET quantity_sold = quantity_sold + ? WHERE id = ?')
                ->execute([$item['quantity'], $item['tier_id']]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    if ($total <= 0.0) {
        // Free: nothing to collect. Confirm straight away so the tickets and emails go out; if that fails for any
        // reason, release the reserved stock instead of leaving the order stuck.
        try {
            finalize_order_success($orderId, 'Free ticket');
        } catch (Throwable $e) {
            error_log('[free] finalize failed for order ' . $orderId . ': ' . $e->getMessage());
            fail_order($orderId, 'We could not confirm your free ticket. Please try again.');
        }
        return $orderId;
    }

    try {
        // The payer sees this note in their mobile money prompt/receipt, so it
        // names the event they're actually paying for rather than a bare
        // internal order number.
        $note = mb_substr('Ticket(s) for ' . $eventTitle . ' — obitickets order #' . $orderId, 0, 100);
        $collector = $collect ?? (payments_is_development() ? 'payments_refuse_on_development' : 'iotec_initiate_collection');
        $result = $collector($total, $phone, (string) $orderId, $note);
        db()->prepare('UPDATE orders SET payment_reference = ? WHERE id = ?')->execute([$result['transactionId'], $orderId]);
    } catch (Throwable $e) {
        error_log('[iotec] initiateCollection failed for order ' . $orderId . ': ' . $e->getMessage());
        fail_order($orderId, "We couldn't start the mobile money payment. Please try again.");
    }

    return $orderId;
}

/**
 * Mints one scannable ticket per unit purchased and marks the order PAID —
 * called only once iotec has actually confirmed the charge. Row-locks the
 * order itself first and no-ops if it has already left PENDING, so a stray
 * duplicate call (a callback arriving after the browser's own poll already
 * resolved it, say) can never mint tickets twice for the same order.
 */
function finalize_order_success(int $orderId, ?string $statusMessage): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT status FROM orders WHERE id = ? FOR UPDATE');
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();
        if (!$order || $order['status'] !== 'PENDING') {
            $pdo->commit();
            return;
        }

        // one QR per person: a "Table for 4" bought twice mints 8 tickets (order_items.admits, migration 042)
        $stmt = $pdo->prepare('SELECT id, quantity' . (bundles_ready() ? ', admits' : ', 1 AS admits') . ' FROM order_items WHERE order_id = ?');
        $stmt->execute([$orderId]);
        foreach ($stmt->fetchAll() as $item) {
            $ticketStmt = $pdo->prepare('INSERT INTO tickets (order_item_id, ticket_code) VALUES (?, ?)');
            for ($i = 0; $i < (int) $item['quantity'] * max(1, (int) $item['admits']); $i++) {
                $ticketStmt->execute([$item['id'], generate_ticket_code()]);
            }
        }

        $pdo->prepare("UPDATE orders SET status = 'PAID', status_message = ?, paid_at = NOW() WHERE id = ?")
            ->execute([$statusMessage, $orderId]);
        // a promo code counts as used once the order is actually paid
        if (discounts_ready()) {
            $pdo->prepare('UPDATE promo_codes SET used_count = used_count + 1 WHERE id = (SELECT promo_code_id FROM orders WHERE id = ?)')
                ->execute([$orderId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    // came through a friend's invite link: maybe that friend just earned a reward (includes/referrals.php)
    try {
        referral_after_paid($orderId);
    } catch (Throwable $e) {
        error_log('[referral] after paid failed for order ' . $orderId . ': ' . $e->getMessage());
    }

    try {
        send_order_tickets_email($orderId);
    } catch (Throwable $e) {
        // A broken ticket email must never fail the payment itself — the
        // order is already PAID and the tickets already exist (visible on
        // my-tickets.php/order.php either way); just log it for follow-up.
        error_log('[email] send_order_tickets_email failed for order ' . $orderId . ': ' . $e->getMessage());
    }

    // tell the organizer and the platform admins that a ticket was just bought (never lets a mail problem touch the sale)
    try {
        send_sale_notification_emails($orderId);
    } catch (Throwable $e) {
        error_log('[email] send_sale_notification_emails failed for order ' . $orderId . ': ' . $e->getMessage());
    }

    try {
        send_order_tickets_sms($orderId);
    } catch (Throwable $e) {
        error_log('[sms] send_order_tickets_sms failed for order ' . $orderId . ': ' . $e->getMessage());
    }
}

/**
 * Releases a PENDING order's ticket-type reservation and marks it FAILED.
 * Same no-op-if-already-resolved guard as finalize_order_success(), so it's
 * safe to call from both an immediate iotec error and a later "Failed"
 * status check without ever double-releasing the same reserved stock.
 */
function fail_order(int $orderId, string $message): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT status FROM orders WHERE id = ? FOR UPDATE');
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();
        if (!$order || $order['status'] !== 'PENDING') {
            $pdo->commit();
            return;
        }

        $releasedTierIds = [];
        $stmt = $pdo->prepare('SELECT ticket_type_id, quantity FROM order_items WHERE order_id = ?');
        $stmt->execute([$orderId]);
        foreach ($stmt->fetchAll() as $item) {
            $pdo->prepare('UPDATE ticket_types SET quantity_sold = quantity_sold - ? WHERE id = ?')
                ->execute([$item['quantity'], $item['ticket_type_id']]);
            $releasedTierIds[] = (int) $item['ticket_type_id'];
        }

        $pdo->prepare("UPDATE orders SET status = 'FAILED', status_message = ? WHERE id = ?")
            ->execute([$message, $orderId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    // Seats just came back — tell whoever is waiting on those tiers. Like the
    // ticket email in finalize_order_success(), a failure here must never
    // turn an already-handled order into an error.
    foreach (array_unique($releasedTierIds) as $tierId) {
        try {
            notify_waitlist_for_tier($tierId);
        } catch (Throwable $e) {
            error_log('[waitlist] notify failed for tier ' . $tierId . ': ' . $e->getMessage());
        }
    }
}

/**
 * Reconciles one order against iotec's real transaction status and applies
 * the matching side effect. Safe to call repeatedly — every browser poll
 * calls this, and finalize_order_success()/fail_order() are themselves
 * idempotent — so calling it on an order that's already PAID/FAILED just
 * hands back that same status without touching anything.
 * $statusCheck exists only so tests can stand in for iotec — production
 * callers never pass it.
 * @return array{status:string, statusMessage:?string}
 */
function resolve_order_with_iotec(array $order, ?callable $statusCheck = null): array
{
    if ($order['status'] !== 'PENDING') {
        return ['status' => $order['status'], 'statusMessage' => $order['status_message']];
    }
    if (!$order['payment_reference']) {
        // iotec_initiate_collection() hasn't recorded a transaction id yet —
        // either the request is still in flight or it already failed and
        // fail_order() will have moved this order off PENDING by now.
        return ['status' => 'PENDING', 'statusMessage' => null];
    }

    if ($statusCheck === null && payments_is_development()) {
        return ['status' => 'PENDING', 'statusMessage' => null];   // a development computer never asks ioTec
    }
    try {
        $result = ($statusCheck ?? 'iotec_check_collection_status')($order['payment_reference']);
    } catch (Throwable $e) {
        error_log('[iotec] checkCollectionStatus failed for order ' . $order['id'] . ': ' . $e->getMessage());
        return ['status' => 'PENDING', 'statusMessage' => null];
    }

    if ($result['status'] === 'Success') {
        finalize_order_success((int) $order['id'], $result['statusMessage']);
        return ['status' => 'PAID', 'statusMessage' => $result['statusMessage']];
    }

    if ($result['status'] === 'Failed') {
        fail_order((int) $order['id'], $result['statusMessage'] ?? 'The payment was not completed.');
        return ['status' => 'FAILED', 'statusMessage' => $result['statusMessage']];
    }

    // Pending / SentToVendor — still waiting on the payer's phone.
    return ['status' => 'PENDING', 'statusMessage' => $result['statusMessage']];
}

/**
 * @return array{status:string, statusMessage:?string}
 * @throws RuntimeException if the order doesn't exist or isn't this user's
 */
function poll_order_payment(int $userId, int $orderId): array
{
    $stmt = db()->prepare('SELECT * FROM orders WHERE id = ? AND user_id = ?');
    $stmt->execute([$orderId, $userId]);
    $order = $stmt->fetch();
    if (!$order) {
        throw new RuntimeException('Order not found.');
    }
    return resolve_order_with_iotec($order);
}

/** Whether it's worth asking iotec again about this order (see STALE_ORDER_EXPIRY_MESSAGE). */
function order_can_recheck_payment(array $order): bool
{
    if (empty($order['payment_reference'])) {
        return false;
    }
    return $order['status'] === 'PENDING'
        || ($order['status'] === 'FAILED' && $order['status_message'] === STALE_ORDER_EXPIRY_MESSAGE);
}

/**
 * A FAILED order that iotec now confirms was actually paid: put its seats
 * back and run it through the normal finalizer, so the buyer ends up exactly
 * where they'd have been had they stayed on the page. If the seats are gone
 * by now (or the event has finished) the sale can't be honoured — the order
 * stays FAILED and the caller must get the money back to the buyer.
 * @return 'paid'|'refund_needed'|'unchanged'
 */
function revive_paid_order(int $orderId, ?string $statusMessage): string
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT status, event_id FROM orders WHERE id = ? FOR UPDATE');
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();
        if (!$order || $order['status'] !== 'FAILED') {
            $pdo->commit();
            return $order && $order['status'] === 'PAID' ? 'paid' : 'unchanged';
        }

        $stmt = $pdo->prepare('SELECT status, ends_at FROM events WHERE id = ?');
        $stmt->execute([$order['event_id']]);
        $event = $stmt->fetch();
        $viable = $event && $event['status'] === 'PUBLISHED' && strtotime($event['ends_at']) >= time();

        $stmt = $pdo->prepare('SELECT ticket_type_id, quantity FROM order_items WHERE order_id = ?');
        $stmt->execute([$orderId]);
        $items = $stmt->fetchAll();

        // Capacity only — a paused tier still has to honour money already taken.
        foreach ($viable ? $items : [] as $item) {
            $stmt = $pdo->prepare('SELECT quantity_total, quantity_sold FROM ticket_types WHERE id = ? FOR UPDATE');
            $stmt->execute([$item['ticket_type_id']]);
            $tier = $stmt->fetch();
            if (!$tier || ((int) $tier['quantity_sold'] + (int) $item['quantity']) > (int) $tier['quantity_total']) {
                $viable = false;
                break;
            }
        }

        if (!$viable) {
            $pdo->commit();
            return 'refund_needed';
        }

        foreach ($items as $item) {
            $pdo->prepare('UPDATE ticket_types SET quantity_sold = quantity_sold + ? WHERE id = ?')
                ->execute([$item['quantity'], $item['ticket_type_id']]);
        }
        $pdo->prepare("UPDATE orders SET status = 'PENDING', status_message = NULL WHERE id = ?")->execute([$orderId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    // Back to PENDING with its seats held — the ordinary finalizer takes it from
    // here (and if it were to throw, the order is still PENDING, so the next
    // recheck or the stale-orders cron simply finishes the job).
    finalize_order_success($orderId, $statusMessage);
    return 'paid';
}

/**
 * The buyer's "did my payment go through?" button. Asks iotec directly, so it
 * works for someone who paid and then lost the checkout page — the case
 * nothing else on the server covers, since only a browser ever polls iotec.
 * Besides PENDING orders it re-checks the one kind of FAILED order that may
 * have been paid (see STALE_ORDER_EXPIRY_MESSAGE); a FAILED order iotec
 * itself declined is final and is never second-guessed.
 *
 * @return 'paid'|'pending'|'failed'|'refund_needed'|'unavailable'
 * @throws RuntimeException if the order doesn't exist or isn't this user's
 */
function recheck_order_payment(int $userId, int $orderId, ?callable $statusCheck = null): string
{
    $stmt = db()->prepare('SELECT * FROM orders WHERE id = ? AND user_id = ?');
    $stmt->execute([$orderId, $userId]);
    $order = $stmt->fetch();
    if (!$order) {
        throw new RuntimeException('Order not found.');
    }

    if ($order['status'] === 'PAID') {
        return 'paid';
    }
    if (!order_can_recheck_payment($order)) {
        return $order['status'] === 'PENDING' ? 'pending' : 'failed';
    }

    if ($order['status'] === 'PENDING') {
        return match (resolve_order_with_iotec($order, $statusCheck)['status']) {
            'PAID' => 'paid',
            'FAILED' => 'failed',
            default => 'pending',
        };
    }

    if ($statusCheck === null && payments_is_development()) {
        return 'unavailable';   // a development computer never asks ioTec
    }
    try {
        $result = ($statusCheck ?? 'iotec_check_collection_status')($order['payment_reference']);
    } catch (Throwable $e) {
        error_log('[iotec] recheck failed for order ' . $orderId . ': ' . $e->getMessage());
        return 'unavailable';
    }
    if ($result['status'] !== 'Success') {
        return 'failed';
    }

    $outcome = revive_paid_order($orderId, $result['statusMessage'] ?? null);
    if ($outcome === 'refund_needed') {
        flag_paid_order_needing_refund($order);
        return 'refund_needed';
    }
    return $outcome === 'paid' ? 'paid' : 'failed';
}

/**
 * Money was taken but the tickets can't be issued — makes sure a human sees
 * it, by putting a message in the admin Contact Messages inbox (once per
 * order, however many times the buyer clicks the button).
 */
function flag_paid_order_needing_refund(array $order): void
{
    $marker = 'Order #' . (int) $order['id'] . ' ';
    $stmt = db()->prepare("SELECT 1 FROM contact_messages WHERE topic = 'Payment issue' AND message LIKE ? LIMIT 1");
    $stmt->execute([$marker . '%']);
    if ($stmt->fetchColumn()) {
        return;
    }

    $stmt = db()->prepare('SELECT name, email FROM users WHERE id = ?');
    $stmt->execute([$order['user_id']]);
    $buyer = $stmt->fetch() ?: ['name' => 'Unknown', 'email' => 'unknown@invalid'];

    create_contact_message(
        $buyer['name'],
        $buyer['email'],
        'Payment issue',
        $marker . '(' . $order['currency'] . ' ' . number_format((float) $order['total_amount'], 0) . ', iotec ref ' . $order['payment_reference'] . ') '
        . 'was PAID at iotec but its tickets could not be issued — the seats sold out, or the event is over. Needs a manual refund to the buyer.'
    );
    error_log('[payments] REFUND NEEDED for order ' . (int) $order['id'] . ' (paid at iotec, tickets unavailable)');
}

function get_order_for_user(int $orderId, int $userId): ?array
{
    $stmt = db()->prepare('
        SELECT o.*, e.title AS event_title, e.slug AS event_slug, e.starts_at AS event_starts_at, e.ends_at AS event_ends_at, e.venue_name, e.venue_address
        FROM orders o
        JOIN events e ON e.id = o.event_id
        WHERE o.id = ? AND o.user_id = ?
    ');
    $stmt->execute([$orderId, $userId]);
    $order = $stmt->fetch();
    if (!$order) {
        return null;
    }

    $stmt = db()->prepare('
        SELECT oi.*, tt.name AS tier_name
        FROM order_items oi
        JOIN ticket_types tt ON tt.id = oi.ticket_type_id
        WHERE oi.order_id = ?
        ORDER BY oi.id
    ');
    $stmt->execute([$orderId]);
    $order['items'] = $stmt->fetchAll();

    foreach ($order['items'] as &$item) {
        $stmt = db()->prepare('SELECT * FROM tickets WHERE order_item_id = ? ORDER BY id');
        $stmt->execute([$item['id']]);
        $item['tickets'] = $stmt->fetchAll();
    }
    unset($item);

    return $order;
}

/**
 * Everything send_order_tickets_email() needs to render the ticket email —
 * same shape as get_order_for_user() above, minus the user_id scoping
 * (this runs server-side right after payment confirmation, not on behalf of
 * a logged-in request) and with the buyer's name/email joined in.
 */
function get_order_ticket_details(int $orderId): ?array
{
    $online = events_online_ready() ? ', e.attend_mode, e.online_platform, e.online_url, e.online_notes' : '';
    $stmt = db()->prepare('
        SELECT o.*, e.title AS event_title, e.slug AS event_slug, e.category, e.banner_emoji, e.banner_image,
               e.starts_at AS event_starts_at, e.ends_at AS event_ends_at, e.venue_name, e.venue_address,
               u.name AS buyer_name, u.email AS buyer_email' . $online . '
        FROM orders o
        JOIN events e ON e.id = o.event_id
        JOIN users u ON u.id = o.user_id
        WHERE o.id = ?
    ');
    $stmt->execute([$orderId]);
    $order = $stmt->fetch();
    if (!$order) {
        return null;
    }

    $stmt = db()->prepare('
        SELECT oi.*, tt.name AS tier_name
        FROM order_items oi
        JOIN ticket_types tt ON tt.id = oi.ticket_type_id
        WHERE oi.order_id = ?
        ORDER BY oi.id
    ');
    $stmt->execute([$orderId]);
    $order['items'] = $stmt->fetchAll();

    foreach ($order['items'] as &$item) {
        $stmt = db()->prepare('SELECT * FROM tickets WHERE order_item_id = ? ORDER BY id');
        $stmt->execute([$item['id']]);
        $item['tickets'] = $stmt->fetchAll();
    }
    unset($item);

    return $order;
}

function get_orders_for_user(int $userId): array
{
    $stmt = db()->prepare('
        SELECT o.*, e.title AS event_title, e.slug AS event_slug, e.starts_at AS event_starts_at,
               e.venue_name AS event_venue, e.banner_image AS event_banner,
               (e.ends_at >= NOW()) AS event_upcoming, DATEDIFF(e.starts_at, NOW()) AS event_days_to,
               (SELECT COALESCE(SUM(oi.quantity), 0) FROM order_items oi WHERE oi.order_id = o.id) AS ticket_count
        FROM orders o
        JOIN events e ON e.id = o.event_id
        WHERE o.user_id = ?
        ORDER BY o.created_at DESC
    ');
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}
