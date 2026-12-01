<?php
// Browsers send Content-Security-Policy reports here (see includes/csp.php). No login: any visitor's browser may report.
// Only POST, small bodies; repeated senders are slowed by the IP guard like any other request.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/csp.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}
csp_record_report((string) file_get_contents('php://input', false, null, 0, CSP_REPORT_MAX_BYTES + 1));
http_response_code(204);
