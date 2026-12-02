<?php
// The mobile app's API, version 1: every /api/v1/... request comes here (see .htaccess). Rules: includes/api-v1.php.
// Stateless: no session, no cookie. The site's own pages and the older /api/*.php endpoints are not affected.

define('OBI_STATELESS', true);

// Find the project root by walking up to includes/ (this file sits one folder deeper on the dev copy than on the live copy).
$root = __DIR__;
while (!is_file($root . '/includes/bootstrap.php') && dirname($root) !== $root) {
    $root = dirname($root);
}
require_once $root . '/includes/bootstrap.php';
require_once $root . '/includes/api-v1.php';
require_once $root . '/includes/api-discover.php';
require_once $root . '/includes/api-orders.php';
require_once $root . '/includes/api-tickets.php';
require_once $root . '/includes/api-socials.php';
require_once $root . '/includes/api-chat.php';
require_once $root . '/includes/api-publish.php';
require_once $root . '/includes/api-wallet.php';
require_once $root . '/includes/api-market.php';
require_once $root . '/includes/api-push.php';
require_once $root . '/includes/api-org-gifts.php';
require_once $root . '/includes/api-seller.php';
require_once $root . '/includes/api-checkin.php';
require_once $root . '/includes/api-org-money.php';
require_once $root . '/includes/api-org-events.php';
require_once $root . '/includes/api-org-audience.php';
require_once $root . '/includes/api-org-account.php';

ini_set('display_errors', '0');   // a PHP warning must never break the JSON; it goes to the error log instead
set_exception_handler(function (Throwable $e): void {
    error_log('[api-v1] ' . api_v1_request_id() . ' ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    api_v1_error(500, 'INTERNAL_ERROR', 'Something went wrong on our side. Please try again.');
});

api_v1_ctx(['started' => $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)]);
// the pieces of a big video are limited per person in api-publish.php (a fast phone sends dozens a minute), not per address
if (!($_SERVER['REQUEST_METHOD'] === 'PUT' && preg_match('#^/uploads/[a-f0-9]{32}/parts/[0-9]+$#', api_v1_path()))) {
    api_v1_rate_limit('ip:' . ipguard_client_ip());
}
api_v1_dispatch(api_v1_routes(), strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), api_v1_path());
