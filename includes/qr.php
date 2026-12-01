<?php
declare(strict_types=1);

require_once __DIR__ . '/qr-encode.php';

/**
 * Returns a stable, obitickets-hosted https:// URL for a ticket code's QR
 * PNG, generating and caching the file on first request (idempotent — same
 * ticket always resolves to the same file, so repeat calls just serve what's
 * already there). Previously this hotlinked api.qrserver.com directly from
 * the email; before that it inlined the PNG as a base64 data: URI. Both
 * still left the QR not rendering for some recipients — Gmail's own
 * image-loading proxy in particular still failed to fetch a third-party
 * host even after the recipient allowed remote images, for reasons outside
 * our control (rate limiting, proxy user-agent blocking, etc). Self-hosting
 * removes that dependency at view time entirely: api.qrserver.com is only
 * ever called once per ticket, right here, and every viewer after that
 * loads the PNG from obitickets' own domain like any other image on the
 * site. Returns null only if that one-time generation fails (network error,
 * unwritable disk), so callers can fall back to showing the ticket code as
 * plain text instead.
 *
 * Phase B (12/01): the PNG is now drawn here on our own server (includes/qr-encode.php). api.qrserver.com is no longer
 * called at all, so no outside service ever sees a ticket code. Images made before this stay as they are (same code).
 */
function ticket_qr_image_url(string $ticketCode, int $size = 220): ?string
{
    // ticket_code is always 'OT-' + 10 hex chars (generate_ticket_code() in
    // includes/payments.php) — safe to use directly as a filename.
    $destDir = __DIR__ . '/../uploads/tickets';
    $fullPath = $destDir . '/' . $ticketCode . '.png';

    if (!is_file($fullPath)) {
        if (!is_dir($destDir) && !mkdir($destDir, 0755, true) && !is_dir($destDir)) {
            error_log("[qr] Could not prepare storage for ticket $ticketCode");
            return null;
        }

        try {
            $bytes = qr_png($ticketCode, $size);
        } catch (Throwable $e) {
            error_log("[qr] Could not draw the QR for ticket $ticketCode: " . $e->getMessage());
            return null;
        }
        if ($bytes === '' || file_put_contents($fullPath . '.tmp', $bytes) === false || !rename($fullPath . '.tmp', $fullPath)) {
            @unlink($fullPath . '.tmp');
            error_log("[qr] Could not save the QR for ticket $ticketCode");
            return null;
        }
    }

    return rtrim(APP_URL, '/') . '/uploads/tickets/' . $ticketCode . '.png';
}
