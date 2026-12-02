<?php
declare(strict_types=1);

// The settings must load before session_start() — they define APP_ENV, which
// the session cookie's "secure" flag below depends on. Secrets come from the .env file (includes/env.php).
require_once __DIR__ . '/../config/app.php';

// The mobile API (/api/v1, includes/api-v1.php) defines OBI_STATELESS first: no session and no cookie there, every
// request stands alone (login uses tokens). Everything else keeps the normal session.
if (defined('OBI_STATELESS')) {
    $_SESSION = [];
} else {
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'cookie_secure' => APP_ENV === 'production',
    ]);
}

// No page takes an array-style query parameter, but bots and typos send them (?q[]=1). Left in place they
// became "Array to string conversion" warnings and the word "Array" in search boxes, so drop them up front.
foreach ($_GET as $getKey => $getValue) {
    if (is_array($getValue)) {
        unset($_GET[$getKey]);
    }
}

// Same for form posts: only these fields are ever arrays (ticket tiers, cart quantities, gallery removals,
// social links). An array sent to any other field (name[]=x) used to be a fatal error inside trim() on
// login, signup and every other form, so drop it before the page sees it.
$arrayPostFields = ['qty', 'v_size', 'v_colour', 'v_stock', 'v_price', 'v_sku', 'keep', 'event_ids', 'tier_id', 'tier_name', 'tier_description', 'tier_price', 'tier_currency', 'tier_quantity', 'tier_limit', 'tier_admits', 'tier_deal_buy', 'tier_deal_pay', 'q_id', 'q_label', 'q_kind', 'q_options', 'q_required', 'remove_media', 'link_url', 'link_on'];
foreach ($_POST as $postKey => $postValue) {
    if (is_array($postValue) && !in_array($postKey, $arrayPostFields, true)) {
        unset($_POST[$postKey]);
    }
}

// Baseline hardening headers on every response.
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
// The live site is HTTPS-only, so tell browsers to never try plain http for it again (one year; not
// applied to subdomains or the preload list, so nothing else on the domain is affected).
if (APP_ENV === 'production' && (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) {
    header('Strict-Transport-Security: max-age=31536000');
}
// Content-Security-Policy, report-only until CSP_ENFORCE is switched on (includes/csp.php, Phase B 12/01)
require_once __DIR__ . '/csp.php';
csp_send_header();

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/geo.php';
require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/totp.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/google-auth.php';
require_once __DIR__ . '/api.php';
require_once __DIR__ . '/qr.php';
require_once __DIR__ . '/email.php';
require_once __DIR__ . '/sms.php';
require_once __DIR__ . '/events.php';
require_once __DIR__ . '/payments.php';
require_once __DIR__ . '/checkin.php';
require_once __DIR__ . '/reviews.php';
require_once __DIR__ . '/waitlist.php';
require_once __DIR__ . '/community.php';
require_once __DIR__ . '/community-render.php';
require_once __DIR__ . '/moments.php';
require_once __DIR__ . '/sounds.php';
require_once __DIR__ . '/socials.php';
require_once __DIR__ . '/push.php';
require_once __DIR__ . '/places.php';
require_once __DIR__ . '/admin.php';
require_once __DIR__ . '/admin-layout.php';
require_once __DIR__ . '/uploads.php';
require_once __DIR__ . '/contact.php';
require_once __DIR__ . '/online.php';
require_once __DIR__ . '/landing.php';
require_once __DIR__ . '/home-stories.php';
require_once __DIR__ . '/discover.php';
require_once __DIR__ . '/social.php';
require_once __DIR__ . '/video-viewers.php';
require_once __DIR__ . '/mp4-remux.php';
require_once __DIR__ . '/features.php';
require_once __DIR__ . '/share-image.php';
require_once __DIR__ . '/organizer.php';
require_once __DIR__ . '/organizer-layout.php';
require_once __DIR__ . '/followup.php';
require_once __DIR__ . '/event-views.php';
require_once __DIR__ . '/notify.php';
require_once __DIR__ . '/profile.php';
require_once __DIR__ . '/payguard.php';
require_once __DIR__ . '/turnstile.php';
require_once __DIR__ . '/ipguard.php';
require_once __DIR__ . '/calendar.php';
require_once __DIR__ . '/transfers.php';
require_once __DIR__ . '/referrals.php';
require_once __DIR__ . '/questions.php';
require_once __DIR__ . '/payouts.php';
require_once __DIR__ . '/gifts.php';
require_once __DIR__ . '/gifts-organizer.php';
require_once __DIR__ . '/gift-payouts.php';
require_once __DIR__ . '/gifts-admin.php';
require_once __DIR__ . '/coins.php';
require_once __DIR__ . '/coins-admin.php';
require_once __DIR__ . '/coins-monitor.php';
require_once __DIR__ . '/gift-thanks.php';
require_once __DIR__ . '/gift-fans.php';
require_once __DIR__ . '/gift-emails.php';
require_once __DIR__ . '/market.php';
require_once __DIR__ . '/market-orders.php';
require_once __DIR__ . '/market-payouts.php';
require_once __DIR__ . '/market-seller.php';
require_once __DIR__ . '/market-emails.php';
require_once __DIR__ . '/market-admin.php';
require_once __DIR__ . '/followup-hub.php';
require_once __DIR__ . '/api-v1.php';     // mobile API core (Phase A)
require_once __DIR__ . '/api-auth.php';   // mobile app sign-in (Phase C): pages call api_auth_end_all_sessions() on a password change

ipguard_enforce(); // a blocked address stops here, before anything is tracked or rendered
if (!defined('OBI_STATELESS')) {
    track_site_visit();   // counts browser visits by session; the stateless API has none
}
