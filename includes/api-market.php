<?php
declare(strict_types=1);

/**
 * OBI MARKET for the customer in the app (Phase H2 of the mobile roadmap, 12/02): browse the shop window, look at a store or a
 * product, fill the cart, check out with mobile money, follow the orders and confirm or report them. Routes are added to /api/v1 by
 * api_market_routes(). Every rule is the website's own (includes/market.php and market-orders.php): only live products of live
 * stores are shown, prices and stock are always re-read from the database (the app never sends a price), one order is made per
 * seller, the stock is reserved under a lock, the money limits and throttles are the website's, an order is confirmed only after OUR
 * server has asked ioTec and heard "paid" (once), and the seller's earnings are released only when the customer confirms.
 *
 * Money: whole UGX integers. Paying needs the Idempotency-Key header (8-64 letters, digits, - or _): the same key never charges twice.
 * Real payments are refused on a development computer by the website's own code; the tests use the order tests' fakes.
 * All picture addresses are full https:// URLs. Selling (a store, products, the seller's orders) stays on the website for now.
 */

const API_MKT_PAGE = 24;

function api_mkt_ready(): void
{
    if (!function_exists('market_ready') || !market_ready()) {
        api_v1_error(503, 'NOT_AVAILABLE_YET', 'OBI MARKET is not available right now.');
    }
}

/** True when the shop is open to everyone (the admin's switch); a closed shop shows nothing. */
function api_mkt_open(): bool
{
    return function_exists('market_ready') && market_ready() && market_enabled();
}

/** The signed-in person, and the shop must be open for them (an admin can see it before launch; admins do not sign in to the app). */
function api_mkt_user(): array
{
    $me = api_auth_require_user();
    api_mkt_ready();
    if (!market_visible($me['user'])) {
        api_v1_error(503, 'MARKET_CLOSED', 'OBI MARKET is not open yet.');
    }
    return $me['user'];
}

function api_mkt_url(?string $path): ?string
{
    $p = market_img($path);
    return $p === '' ? null : api_disc_url($p);
}

function api_mkt_key(): string
{
    $key = (string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $key)) {
        api_v1_error(422, 'IDEMPOTENCY_KEY_REQUIRED', 'The app must send an Idempotency-Key header (8-64 letters, digits, - or _) with every payment.');
    }
    return $key;
}

// ---------------------------------------------------------------------------------------------------- the shop window

/** GET /market: is the shop open, the categories, the filters and the limits. */
function api_mkt_route_meta(): array
{
    $open = api_mkt_open();
    return [
        'open' => $open,
        'categories' => $open ? array_map(static fn (array $c): array => ['id' => (int) $c['id'], 'slug' => (string) $c['slug'], 'name' => (string) $c['name']], market_categories()) : [],
        'sorts' => ['newest', 'price_asc', 'price_desc', 'popular'],
        'limits' => ['max_qty_per_item' => MARKET_MAX_QTY_LINE, 'min_price_ugx' => MARKET_MIN_PRICE_UGX, 'max_payment_ugx' => MARKET_MAX_CHECKOUT_UGX, 'daily_ugx' => MARKET_DAILY_CAP_UGX],
        'poll_seconds' => 3,
    ];
}

function api_mkt_card(array $p): array
{
    return [
        'id' => (int) $p['id'], 'name' => (string) $p['name'], 'image_url' => api_mkt_url($p['image'] ?? null), 'category' => (string) $p['category'],
        'store' => ['name' => (string) $p['store'], 'slug' => (string) $p['store_slug']], 'price_from' => (int) $p['price_from'],
        'in_stock' => (bool) $p['in_stock'], 'featured' => (bool) ($p['featured'] ?? false),
    ];
}

/** GET /market/products?q&category&sort&min&max&in_stock&store&event&cursor&limit */
function api_mkt_route_products(): array
{
    if (!api_mkt_open()) {
        return api_v1_list([], null);
    }
    $f = [
        'q' => trim((string) ($_GET['q'] ?? '')), 'category' => trim((string) ($_GET['category'] ?? '')),
        'sort' => in_array($_GET['sort'] ?? '', ['newest', 'price_asc', 'price_desc', 'popular'], true) ? (string) $_GET['sort'] : 'newest',
        'min' => max(0, (int) preg_replace('/\D/', '', (string) ($_GET['min'] ?? ''))), 'max' => max(0, (int) preg_replace('/\D/', '', (string) ($_GET['max'] ?? ''))),
        'in_stock' => !empty($_GET['in_stock']), 'event' => max(0, (int) ($_GET['event'] ?? 0)),
    ];
    $slug = trim((string) ($_GET['store'] ?? ''));
    if ($slug !== '') {
        $store = market_store_by_slug($slug);
        if (!$store || !market_store_active($store)) {
            return api_v1_list([], null);
        }
        $f['seller'] = (int) $store['seller_id'];
    }
    $pos = api_v1_cursor_param();
    $page = max(1, (int) ($pos['p'] ?? 1));
    $per = api_v1_limit_param(API_MKT_PAGE, 50);
    $list = market_products_list($f, $page, $per);
    return api_v1_list(array_map('api_mkt_card', $list['rows']), $list['page'] < $list['pages'] ? ['p' => $list['page'] + 1] : null) + ['total' => $list['total']];
}

/** GET /market/products/{id}: one product with its variants, pictures, delivery and the events it is for. */
function api_mkt_route_product(array $p): array
{
    if (!api_mkt_open()) {
        api_v1_error(404, 'PRODUCT_NOT_FOUND', 'This product is not available.');
    }
    $x = market_product_public((int) $p['id']);
    if (!$x) {
        api_v1_error(404, 'PRODUCT_NOT_FOUND', 'This product is not available.');
    }
    return ['product' => [
        'id' => $x['id'], 'name' => $x['name'], 'description' => $x['description'], 'category' => $x['category'], 'brand' => $x['brand'] ?? null,
        'store' => ['name' => $x['store'], 'slug' => $x['store_slug']], 'price_from' => (int) $x['price_from'], 'price_to' => isset($x['price_to']) ? (int) $x['price_to'] : (int) $x['price_from'],
        'images' => array_values(array_filter(array_map('api_mkt_url', $x['images']))), 'variants' => $x['variants'],
        'in_stock' => (bool) $x['in_stock'], 'low_stock' => (bool) $x['low_stock'], 'available' => (int) $x['available'],
        'delivery' => ['mode' => $x['delivery_mode'], 'fee' => (int) $x['delivery_fee'], 'note' => $x['delivery_note']], 'policies' => $x['policies'],
        'events' => array_map(static fn (array $e): array => ['id' => (int) $e['id'], 'title' => (string) $e['title']], (array) ($x['events'] ?? [])),
    ]];
}

/** GET /market/stores/{slug} */
function api_mkt_route_store(array $p): array
{
    if (!api_mkt_open()) {
        api_v1_error(404, 'STORE_NOT_FOUND', 'This store is not available.');
    }
    $s = market_store_by_slug((string) $p['slug']);
    if (!$s || !market_store_active($s) || !(int) $s['is_visible']) {
        api_v1_error(404, 'STORE_NOT_FOUND', 'This store is not available.');
    }
    $n = db()->prepare("SELECT COUNT(*) FROM market_products WHERE seller_id = ? AND status = 'ACTIVE'");
    $n->execute([(int) $s['seller_id']]);
    return ['store' => [
        'name' => (string) $s['name'], 'slug' => (string) $s['slug'], 'description' => $s['description'], 'logo_url' => api_mkt_url($s['logo_path']), 'banner_url' => api_mkt_url($s['banner_path']),
        'delivery' => ['mode' => (string) $s['delivery_mode'], 'fee' => (int) $s['delivery_fee_ugx'], 'note' => $s['delivery_note']], 'policies' => $s['policies'], 'products' => (int) $n->fetchColumn(),
    ]];
}

// ---------------------------------------------------------------------------------------------------- the cart

function api_mkt_quote_payload(array $q, int $count): array
{
    $lines = array_map(static function (array $l): array {
        return [
            'variant_id' => (int) $l['variant_id'], 'product_id' => (int) $l['product_id'], 'name' => $l['name'], 'label' => $l['label'], 'image_url' => api_mkt_url($l['image'] ?? null),
            'store' => ['name' => $l['store'], 'slug' => $l['store_slug']], 'unit' => (int) $l['unit'], 'quantity' => (int) $l['quantity'], 'line' => (int) $l['line'],
            'available' => (int) $l['available'], 'problem' => $l['problem'],
        ];
    }, $q['lines']);
    $stores = array_map(static fn (array $s): array => [
        'name' => $s['store'], 'slug' => $s['slug'], 'mode' => $s['mode'], 'can_deliver' => (bool) $s['can_deliver'], 'can_collect' => (bool) $s['can_collect'],
        'merchandise' => (int) $s['merch'], 'delivery' => (int) $s['delivery'], 'total' => (int) $s['total'],
    ], $q['stores']);
    return ['count' => $count, 'lines' => $lines, 'stores' => $stores, 'merchandise' => (int) $q['merch'], 'delivery' => (int) $q['delivery'], 'total' => (int) $q['total'], 'buyable' => (bool) $q['buyable'], 'methods' => $q['methods'], 'problems' => $q['problems']];
}

/** GET /me/cart?method=DELIVERY|COLLECTION: the cart, priced from the database, per store, with what is wrong (if anything). */
function api_mkt_route_cart(): array
{
    $user = api_mkt_user();
    $uid = (int) $user['id'];
    $method = ($_GET['method'] ?? 'DELIVERY') === 'COLLECTION' ? 'COLLECTION' : 'DELIVERY';
    return ['cart' => api_mkt_quote_payload(market_checkout_quote($uid, null, $method), market_cart_count($uid))];
}

/** POST /me/cart/items {variant_id, quantity} adds; PUT /me/cart/items/{id} {quantity} sets (0 removes); DELETE removes. */
function api_mkt_cart_change(string $how, ?int $variantId): array
{
    $user = api_mkt_user();
    if (($user['account_status'] ?? 'ACTIVE') !== 'ACTIVE') {
        api_v1_error(403, 'ACCOUNT_RESTRICTED', 'Your account cannot order right now.');
    }
    $uid = (int) $user['id'];
    $b = $how === 'delete' ? [] : api_v1_body();
    $vid = $variantId ?? max(0, (int) ($b['variant_id'] ?? 0));
    $qty = $how === 'delete' ? 0 : max(0, (int) ($b['quantity'] ?? 0));
    if ($how === 'add') {
        $have = db()->prepare('SELECT quantity FROM market_cart_items WHERE user_id = ? AND variant_id = ?');
        $have->execute([$uid, $vid]);
        $qty += (int) ($have->fetchColumn() ?: 0);
    }
    $r = market_cart_set($uid, $vid, $qty);
    if (!$r['ok']) {
        api_v1_error(422, 'CART_REFUSED', (string) $r['error']);
    }
    return ['quantity' => (int) $r['quantity'], 'cart' => api_mkt_quote_payload(market_checkout_quote($uid, null, 'DELIVERY'), market_cart_count($uid))];
}

/** POST /market/quote {lines?: [{variant_id, quantity}], method}: what a checkout would cost, for "Buy now" (lines) or the cart (no lines). */
function api_mkt_route_quote(): array
{
    $user = api_mkt_user();
    $b = api_v1_body();
    $only = null;
    if (!empty($b['lines']) && is_array($b['lines'])) {
        $only = [];
        foreach (array_slice($b['lines'], 0, 30) as $l) {
            if (is_array($l)) {
                $only[] = ['variant_id' => (int) ($l['variant_id'] ?? 0), 'quantity' => (int) ($l['quantity'] ?? 0)];
            }
        }
    }
    $method = ($b['method'] ?? 'DELIVERY') === 'COLLECTION' ? 'COLLECTION' : 'DELIVERY';
    return ['quote' => api_mkt_quote_payload(market_checkout_quote((int) $user['id'], $only, $method), market_cart_count((int) $user['id']))];
}

// ---------------------------------------------------------------------------------------------------- checkout

/** POST /market/checkouts (Idempotency-Key required): the checkout is made under locks and ioTec prompts the phone. */
function api_mkt_route_checkout(): never
{
    set_time_limit(45);
    $user = api_mkt_user();
    if (!market_enabled()) {
        api_v1_error(503, 'MARKET_CLOSED', 'OBI MARKET is not available right now.');
    }
    if (($user['account_status'] ?? 'ACTIVE') !== 'ACTIVE') {
        api_v1_error(403, 'ACCOUNT_RESTRICTED', 'Your account cannot order right now.');
    }
    $key = api_mkt_key();
    $b = api_v1_body();
    $in = ['key' => $key];
    foreach (['customer_name', 'customer_email', 'customer_phone', 'delivery_method', 'delivery_name', 'delivery_phone', 'delivery_address', 'delivery_district', 'delivery_note', 'phone', 'method'] as $k) {
        if (isset($b[$k]) && is_scalar($b[$k])) {
            $in[$k] = (string) $b[$k];
        }
    }
    if (!empty($b['lines']) && is_array($b['lines'])) {   // "Buy now": only these items, not the whole cart
        $in['lines'] = [];
        foreach (array_slice($b['lines'], 0, 30) as $l) {
            if (is_array($l)) {
                $in['lines'][] = ['variant_id' => (int) ($l['variant_id'] ?? 0), 'quantity' => (int) ($l['quantity'] ?? 0)];
            }
        }
    }
    $res = market_checkout_start($user, $in, api_orders_fake_collect() ?? gift_collect_fn());
    if (!$res['ok']) {
        if (!empty($res['throttled'])) {
            if (function_exists('ipguard_note')) {
                ipguard_note('pay_refused');
            }
            api_v1_error(429, 'RATE_LIMITED', (string) $res['error']);
        }
        api_v1_error(422, 'CHECKOUT_REFUSED', (string) $res['error']);
    }
    api_v1_send(!empty($res['reused']) ? 200 : 202, ['checkout' => ['id' => (int) $res['id'], 'reference' => $res['reference'], 'total' => (int) $res['total'], 'orders' => $res['orders'], 'status' => 'PENDING'],
        'message' => 'Check your phone and approve the mobile money prompt. Please do not pay twice.']);
}

/** GET /market/checkouts/{id}: asks ioTec (at most every 3 seconds); the orders are confirmed once, on "paid". */
function api_mkt_route_checkout_poll(array $p): array
{
    set_time_limit(45);
    $user = api_mkt_user();
    $uid = (int) $user['id'];
    $id = (int) $p['id'];
    $own = db()->prepare('SELECT 1 FROM market_checkouts WHERE id = ? AND user_id = ?');
    $own->execute([$id, $uid]);
    if (!$own->fetchColumn()) {
        api_v1_error(404, 'CHECKOUT_NOT_FOUND', 'Checkout not found.');
    }
    $n = api_v1_counter_hit('mktpoll:' . $id, 3);
    if ($n !== null && $n > 1) {
        return ['checkout' => ['id' => $id, 'status' => 'PENDING'], 'message' => null, 'throttled' => true];
    }
    $r = market_checkout_poll($id, $uid, api_orders_fake_status() ?? gift_status_fn());
    $out = ['checkout' => ['id' => $id, 'status' => $r['status']], 'message' => $r['message']];
    if ($r['status'] === 'PAID') {
        $out['checkout']['orders'] = $r['orders'];
    }
    return $out;
}

// ---------------------------------------------------------------------------------------------------- my orders

function api_mkt_order_card(array $o): array
{
    [$label, $tone] = market_status_label((string) $o['fulfilment'], (string) $o['payment_status']);
    return [
        'number' => (string) $o['order_number'], 'status' => ['label' => $label, 'tone' => $tone, 'fulfilment' => (string) $o['fulfilment'], 'payment' => (string) $o['payment_status']],
        'store' => ['name' => (string) $o['store_name'], 'slug' => (string) $o['store_slug']], 'first_item' => (string) $o['first_name'], 'items' => (int) $o['items'],
        'image_url' => api_mkt_url($o['first_image'] ?? null), 'total' => (int) $o['total_ugx'], 'delivery_method' => (string) $o['delivery_method'], 'created_at' => api_v1_time((string) $o['created_at']),
    ];
}

/** GET /me/market/orders?cursor= */
function api_mkt_route_orders(): array
{
    $me = api_auth_require_user();
    api_mkt_ready();
    $all = market_customer_orders((int) $me['user']['id'], 100);
    $pos = api_v1_cursor_param();
    $offset = max(0, (int) ($pos['o'] ?? 0));
    $limit = api_v1_limit_param(20, 50);
    $slice = array_slice($all, $offset, $limit);
    return api_v1_list(array_map('api_mkt_order_card', $slice), $offset + $limit < count($all) ? ['o' => $offset + $limit] : null);
}

function api_mkt_order_load(string $number, int $uid): array
{
    $o = market_customer_order($number, $uid);
    if (!$o) {
        api_v1_error(404, 'ORDER_NOT_FOUND', 'Order not found.');
    }
    return $o;
}

/** GET /me/market/orders/{number}: the order, its items, delivery details and tracking history. */
function api_mkt_route_order(array $p): array
{
    $me = api_auth_require_user();
    api_mkt_ready();
    $o = api_mkt_order_load((string) $p['number'], (int) $me['user']['id']);
    [$label, $tone] = market_status_label((string) $o['fulfilment'], (string) $o['payment_status']);
    $sent = in_array($o['fulfilment'], ['SHIPPED', 'READY_FOR_COLLECTION'], true);
    return ['order' => [
        'number' => (string) $o['order_number'], 'status' => ['label' => $label, 'tone' => $tone, 'fulfilment' => (string) $o['fulfilment'], 'payment' => (string) $o['payment_status']],
        'store' => ['name' => (string) $o['store_name'], 'slug' => (string) $o['store_slug'], 'delivery_note' => $o['delivery_note'], 'policies' => $o['policies']],
        'merchandise' => (int) $o['merchandise_ugx'], 'delivery_fee' => (int) $o['delivery_ugx'], 'total' => (int) $o['total_ugx'], 'delivery_method' => (string) $o['delivery_method'],
        'delivery' => (string) $o['delivery_method'] === 'DELIVERY' ? ['name' => $o['delivery_name'], 'phone' => $o['delivery_phone'], 'address' => $o['delivery_address'], 'district' => $o['delivery_district'], 'note' => $o['customer_note'] ?? null] : null,
        'items' => array_map(static fn (array $i): array => ['product_id' => (int) $i['product_id'], 'name' => (string) $i['product_name'], 'label' => (string) $i['variant_label'], 'image_url' => api_mkt_url($i['image_path']), 'unit' => (int) $i['unit_price_ugx'], 'quantity' => (int) $i['quantity'], 'line' => (int) $i['line_ugx']], $o['items']),
        'history' => array_map(static fn (array $h): array => ['status' => (string) $h['to_status'], 'by' => (string) $h['actor_role'], 'note' => $h['note'], 'at' => api_v1_time((string) $h['created_at'])], $o['history']),
        'created_at' => api_v1_time((string) $o['created_at']), 'release_after' => api_v1_time($o['release_after'] ?? null),
        'problem_reported' => $o['dispute_at'] !== null, 'can_confirm' => $sent && $o['dispute_at'] === null, 'can_report' => $sent && $o['dispute_at'] === null,
    ]];
}

/** POST /me/market/orders/{number}/received: the customer confirms; this releases the seller's earnings. */
function api_mkt_route_received(array $p): array
{
    $me = api_auth_require_user();
    api_mkt_ready();
    $uid = (int) $me['user']['id'];
    $o = api_mkt_order_load((string) $p['number'], $uid);
    $r = market_order_confirm_received($uid, (int) $o['id']);
    if (!$r['ok']) {
        api_v1_error(409, 'NOT_YET', (string) $r['error']);
    }
    return ['ok' => true, 'order' => api_mkt_route_order($p)['order']];
}

/** POST /me/market/orders/{number}/problem {reason}: freezes the automatic release until an admin decides. */
function api_mkt_route_problem(array $p): array
{
    $me = api_auth_require_user();
    api_mkt_ready();
    $uid = (int) $me['user']['id'];
    $o = api_mkt_order_load((string) $p['number'], $uid);
    $b = api_v1_body();
    $r = market_order_report_problem($uid, (int) $o['id'], (string) ($b['reason'] ?? ''));
    if (!$r['ok']) {
        api_v1_error(422, 'PROBLEM_REFUSED', (string) $r['error']);
    }
    return ['ok' => true, 'order' => api_mkt_route_order($p)['order']];
}

function api_market_routes(): array
{
    return [
        ['GET', '/market', fn () => api_mkt_route_meta()],
        ['GET', '/market/products', fn () => api_mkt_route_products()],
        ['GET', '/market/products/{id}', fn ($p) => api_mkt_route_product($p)],
        ['GET', '/market/stores/{slug}', fn ($p) => api_mkt_route_store($p)],
        ['GET', '/me/cart', fn () => api_mkt_route_cart()],
        ['POST', '/me/cart/items', fn () => api_mkt_cart_change('add', null)],
        ['PUT', '/me/cart/items/{id}', fn ($p) => api_mkt_cart_change('set', (int) $p['id'])],
        ['DELETE', '/me/cart/items/{id}', fn ($p) => api_mkt_cart_change('delete', (int) $p['id'])],
        ['POST', '/market/quote', fn () => api_mkt_route_quote()],
        ['POST', '/market/checkouts', fn () => api_mkt_route_checkout()],
        ['GET', '/market/checkouts/{id}', fn ($p) => api_mkt_route_checkout_poll($p)],
        ['GET', '/me/market/orders', fn () => api_mkt_route_orders()],
        ['GET', '/me/market/orders/{number}', fn ($p) => api_mkt_route_order($p)],
        ['POST', '/me/market/orders/{number}/received', fn ($p) => api_mkt_route_received($p)],
        ['POST', '/me/market/orders/{number}/problem', fn ($p) => api_mkt_route_problem($p)],
    ];
}
