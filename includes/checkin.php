<?php
declare(strict_types=1);

/**
 * Looks up a ticket by its code (what a QR scan or a manual code entry
 * yields) along with everything the check-in desk needs to display and
 * verify it — which event it's for, who bought it, and its current state.
 */
function find_ticket_by_code(string $code): ?array
{
    $code = strtoupper(trim($code));
    if ($code === '') {
        return null;
    }
    // A ticket sent to a friend (migration 039) shows the friend's name at the gate.
    $holder = function_exists('transfers_ready') && transfers_ready();
    $stmt = db()->prepare('
        SELECT t.*, oi.order_id, oi.ticket_type_id, tt.name AS tier_name, tt.event_id,
               e.title AS event_title, e.organizer_id,
               ' . ($holder ? 'COALESCE(h.name, u.name) AS attendee_name, COALESCE(h.email, u.email) AS attendee_email' : 'u.name AS attendee_name, u.email AS attendee_email') . '
        FROM tickets t
        JOIN order_items oi ON oi.id = t.order_item_id
        JOIN ticket_types tt ON tt.id = oi.ticket_type_id
        JOIN events e ON e.id = tt.event_id
        JOIN orders o ON o.id = oi.order_id
        JOIN users u ON u.id = o.user_id
        ' . ($holder ? 'LEFT JOIN users h ON h.id = t.holder_user_id' : '') . '
        WHERE t.ticket_code = ?
    ');
    $stmt->execute([$code]);
    return $stmt->fetch() ?: null;
}

/**
 * Admits a ticket. The UPDATE itself is the decision: it only changes a ticket that is still VALID, so when two
 * scanners read the same code at the same moment exactly one of them gets true. False = someone else admitted
 * it first (or it was cancelled meanwhile): re-read the ticket and show "already checked in".
 */
function check_in_ticket(int $ticketId): bool
{
    $st = db()->prepare("UPDATE tickets SET status = 'USED', checked_in_at = NOW() WHERE id = ? AND status = 'VALID'");
    $st->execute([$ticketId]);
    return $st->rowCount() === 1;
}

/** @return array{total: int, checked_in: int} */
function get_checkin_stats(int $eventId): array
{
    $stmt = db()->prepare("
        SELECT COUNT(*) AS total, SUM(t.status = 'USED') AS checked_in
        FROM tickets t
        JOIN order_items oi ON oi.id = t.order_item_id
        JOIN ticket_types tt ON tt.id = oi.ticket_type_id
        WHERE tt.event_id = ? AND t.status != 'CANCELLED'
    ");
    $stmt->execute([$eventId]);
    $row = $stmt->fetch();
    return ['total' => (int) ($row['total'] ?? 0), 'checked_in' => (int) ($row['checked_in'] ?? 0)];
}

/**
 * Every rejected check-in attempt at this event's door — an already-used
 * code scanned again, a cancelled ticket, one from a different event, or a
 * code that doesn't exist at all — logged via log_organizer_action() (see
 * public/checkin.php) so an organizer has a record of attempted re-entry
 * with a shared/reused ticket, not just successful check-ins. event_id is
 * read out of the JSON `details` column rather than joined through the
 * ticket, since a NOT_FOUND attempt has no ticket row to join to.
 */
function get_checkin_rejections_for_event(int $eventId, int $limit = 10): array
{
    $stmt = db()->prepare("
        SELECT oal.*, u.name AS actor_name
        FROM organizer_activity_log oal
        JOIN users u ON u.id = oal.actor_id
        WHERE oal.action = 'ticket.checkin_rejected'
          AND CAST(JSON_UNQUOTE(JSON_EXTRACT(oal.details, '$.event_id')) AS UNSIGNED) = ?
        ORDER BY oal.created_at DESC
        LIMIT ?
    ");
    $stmt->bindValue(1, $eventId, PDO::PARAM_INT);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function count_checkin_rejections_for_event(int $eventId): int
{
    $stmt = db()->prepare("
        SELECT COUNT(*) FROM organizer_activity_log
        WHERE action = 'ticket.checkin_rejected' AND CAST(JSON_UNQUOTE(JSON_EXTRACT(details, '$.event_id')) AS UNSIGNED) = ?
    ");
    $stmt->bindValue(1, $eventId, PDO::PARAM_INT);
    $stmt->execute();
    return (int) $stmt->fetchColumn();
}
