<?php
declare(strict_types=1);

/**
 * Content-Security-Policy (Phase B, 12/01).
 *
 * The policy tells the browser which outside sites a page may load scripts, styles, fonts, frames and connections
 * from. If someone ever manages to slip their own script onto a page, the browser refuses to send data to their
 * server and refuses to load their files.
 *
 * It starts in REPORT-ONLY mode: browsers block nothing, they only send a report when something would have been
 * blocked. Reports are saved to storage/csp-reports.log (see tools/csp-report-summary.php). When a week of reports
 * shows only expected things, set CSP_ENFORCE = true in the live config/.env to switch blocking on.
 *
 * Inline <script> and style="" are still allowed: the site uses many of them. Removing them (nonces) is a later step.
 */

const CSP_LOG_MAX_BYTES = 2 * 1024 * 1024;   // the log stops growing here, so a flood of reports cannot fill the disk
const CSP_REPORT_MAX_BYTES = 16 * 1024;      // one report bigger than this is ignored

function csp_policy(): string
{
    return implode('; ', [
        "default-src 'self'",
        "script-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com https://cdn.jsdelivr.net https://challenges.cloudflare.com",
        "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com",
        "font-src 'self' https://fonts.gstatic.com data:",
        "img-src 'self' data: blob:",
        "media-src 'self' data: blob:",
        "connect-src 'self' https://challenges.cloudflare.com",
        "frame-src https://challenges.cloudflare.com",
        "worker-src 'self' blob:",
        "manifest-src 'self'",
        "object-src 'none'",
        "base-uri 'self'",
        "form-action 'self'",
        "frame-ancestors 'none'",
        'report-uri /api/csp-report.php',
    ]);
}

function csp_enforced(): bool
{
    // config.php can define a real true; a .env line CSP_ENFORCE=true arrives as the text "true"
    return defined('CSP_ENFORCE') && in_array(CSP_ENFORCE, [true, 1, '1', 'true', 'on', 'yes'], true);
}

function csp_send_header(): void
{
    if (headers_sent() || PHP_SAPI === 'cli') {
        return;
    }
    header((csp_enforced() ? 'Content-Security-Policy: ' : 'Content-Security-Policy-Report-Only: ') . csp_policy());
}

function csp_log_path(): string
{
    return __DIR__ . '/../storage/csp-reports.log';
}

/** A URL without its query string or fragment: reports can carry reset tokens or search terms, which are never stored. */
function csp_strip_url(string $url): string
{
    if ($url === '' || !str_contains($url, ':') && !str_starts_with($url, '/')) {
        return substr($url, 0, 60);   // keywords like "inline", "eval", "data"
    }
    $p = parse_url($url);
    if ($p === false || !isset($p['scheme'])) {
        return substr(strtok($url, '?#') ?: '', 0, 200);
    }
    if (in_array($p['scheme'], ['data', 'blob'], true)) {
        return $p['scheme'];
    }
    return substr($p['scheme'] . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '') . ($p['path'] ?? ''), 0, 200);
}

/**
 * Saves one browser report as a single tab-separated line. Returns false when it was ignored (bad JSON, too big,
 * log full). Accepts the classic format {"csp-report": {...}} and the newer list format [{"type": "csp-violation", "body": {...}}].
 */
function csp_record_report(string $raw, ?string $logPath = null): bool
{
    if ($raw === '' || strlen($raw) > CSP_REPORT_MAX_BYTES) {
        return false;
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return false;
    }
    $reports = [];
    if (isset($data['csp-report']) && is_array($data['csp-report'])) {
        $r = $data['csp-report'];
        $reports[] = [$r['effective-directive'] ?? $r['violated-directive'] ?? '', $r['blocked-uri'] ?? '', $r['document-uri'] ?? '', $r['source-file'] ?? '', $r['line-number'] ?? ''];
    } elseif (array_is_list($data)) {
        foreach (array_slice($data, 0, 10) as $item) {
            if (!is_array($item) || ($item['type'] ?? '') !== 'csp-violation' || !is_array($item['body'] ?? null)) {
                continue;
            }
            $b = $item['body'];
            $reports[] = [$b['effectiveDirective'] ?? '', $b['blockedURL'] ?? '', $b['documentURL'] ?? '', $b['sourceFile'] ?? '', $b['lineNumber'] ?? ''];
        }
    }
    if (!$reports) {
        return false;
    }
    $path = $logPath ?? csp_log_path();
    if (is_file($path) && filesize($path) >= CSP_LOG_MAX_BYTES) {
        return false;
    }
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return false;
    }
    $lines = '';
    foreach ($reports as [$directive, $blocked, $doc, $src, $line]) {
        $clean = fn ($v) => str_replace(["\t", "\r", "\n"], ' ', (string) $v);
        $lines .= implode("\t", [
            date('Y-m-d H:i:s'),
            $clean(substr((string) $directive, 0, 40)),
            $clean(csp_strip_url((string) $blocked)),
            $clean(csp_strip_url((string) $doc)),
            $clean(csp_strip_url((string) $src)),
            (int) $line,
        ]) . "\n";
    }
    return file_put_contents($path, $lines, FILE_APPEND | LOCK_EX) !== false;
}
