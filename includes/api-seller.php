<?php
declare(strict_types=1);

/**
 * OBI MARKET for sellers, in the app (Phase H3b of the mobile roadmap, 12/02): the store, products with stock and pictures, orders and their
 * next steps, earnings and withdrawals. Routes are added to /api/v1 by api_seller_routes(). Every rule is the website's own: products are
 * checked and saved by market_product_save() (price range, duplicate variants, stock never below what customers are paying for, a picture
 * before going live), orders move only through market_order_set_status(), withdrawals go through market_withdraw_request() (one at a time,
 * under a lock, real sending refused on a development computer). Permissions are the ones the seller pages check:
 * market.view, market.manage, market.withdraw. A seller only ever sees and changes their own store, products and orders.
 */

const API_SELLER_PAGE = 20;

/** @return array{0:array,1:array,2:array} [user, organizer context, store] */
function api_seller_ctx(string $permission, bool $needStore = true): array
{
    [$user, $ctx] = api_org_ctx($permission);
    if (!function_exists('market_ready') || !market_ready()) {
        api_v1_error(503, 'NOT_AVAILABLE_YET', 'OBI MARKET is not switched on yet.');
    }
    $store = $needStore ? market_store_ensure((int) $ctx['organizer_id']) : null;
    if ($needStore && !$store) {
        api_v1_error(503, 'NOT_AVAILABLE_YET', 'Your store is not available.');
    }
    return [$user, $ctx, $store ?? []];
}

/** The page position of a cursor (pages here, because the website's own seller lists page by number). */
function api_seller_page_param(): int
{
    $pos = api_v1_cursor_param();
    return max(1, (int) ($pos['p'] ?? 1));
}

function api_seller_pager(array $items, int $page, int $pages): array
{
    return api_v1_list($items, $page < $pages ? ['p' => $page + 1] : null);
}

/** A JSON body, or the form fields of a multipart request. */
function api_seller_fields(): array
{
    return str_contains(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data') ? $_POST : api_v1_body();
}

// ---------------------------------------------------------------------------------------------------- shapes

function api_seller_store_payload(array $s): array
{
    return [
        'name' => (string) $s['name'], 'slug' => (string) $s['slug'], 'status' => (string) $s['status'], 'description' => (string) ($s['description'] ?? ''), 'logo_url' => api_mkt_url($s['logo_path'] ?? null),
        'banner_url' => api_mkt_url($s['banner_path'] ?? null), 'contact_email' => (string) ($s['contact_email'] ?? ''), 'contact_phone' => (string) ($s['contact_phone'] ?? ''), 'visible' => (bool) $s['is_visible'],
        'delivery_mode' => (string) $s['delivery_mode'], 'delivery_fee_ugx' => (int) $s['delivery_fee_ugx'], 'delivery_note' => (string) ($s['delivery_note'] ?? ''), 'policies' => (string) ($s['policies'] ?? ''),
        'share_url' => rtrim(APP_URL, '/') . '/market.php?store=' . rawurlencode((string) $s['slug']),
    ];
}

function api_seller_product_row(array $r): array
{
    $available = (int) $r['available'];
    return [
        'id' => (int) $r['id'], 'name' => (string) $r['name'], 'status' => (string) $r['status'], 'image_url' => api_mkt_url($r['primary_image'] ?? null), 'category' => (string) $r['category'],
        'price_from' => (int) $r['price_from'], 'price_to' => (int) $r['price_to'], 'variants' => (int) $r['variants'], 'stock' => (int) $r['stock'], 'available' => $available,
        'low_stock_threshold' => (int) $r['low_stock_threshold'], 'low_stock' => $r['status'] === 'ACTIVE' && $available <= (int) $r['low_stock_threshold'], 'sold_out' => $r['status'] === 'ACTIVE' && $available <= 0,
        'sold_count' => (int) $r['sold_count'], 'updated_at' => api_v1_time((string) $r['updated_at']),
    ];
}

function api_seller_product_payload(array $p): array
{
    $vs = $p['variants'];
    $single = count($vs) === 1 && $vs[0]['size'] === '' && $vs[0]['colour'] === '';
    return [
        'id' => (int) $p['id'], 'name' => (string) $p['name'], 'status' => (string) $p['status'], 'category_id' => (int) $p['category_id'], 'description' => (string) ($p['description'] ?? ''),
        'price_ugx' => (int) $p['base_price_ugx'], 'sku' => (string) ($p['sku'] ?? ''), 'brand' => (string) ($p['brand'] ?? ''), 'tags' => (string) ($p['tags'] ?? ''), 'low_stock_threshold' => (int) $p['low_stock_threshold'],
        'mode' => $single || !$vs ? 'single' : 'variants',
        'stock' => $single ? (int) $vs[0]['stock'] : null,
        'variants' => array_map(static fn (array $v): array => [
            'id' => (int) $v['id'], 'size' => (string) $v['size'], 'colour' => (string) $v['colour'], 'label' => market_variant_label((string) $v['size'], (string) $v['colour']), 'sku' => (string) ($v['sku'] ?? ''),
            'price_ugx' => (int) $v['price_ugx'], 'stock' => (int) $v['stock'], 'reserved' => (int) $v['reserved'], 'available' => max(0, (int) $v['stock'] - (int) $v['reserved']),
        ], $vs),
        'images' => array_map(static fn (string $path): array => ['path' => $path, 'url' => api_mkt_url($path)], $p['images']), 'max_images' => 5, 'event_ids' => $p['event_ids'],
        'share_url' => rtrim(APP_URL, '/') . '/market-product.php?id=' . (int) $p['id'],
    ];
}

function api_seller_status_payload(array $o): array
{
    [$label, $tone] = market_status_label((string) $o['fulfilment'], (string) $o['payment_status']);
    return ['label' => $label, 'tone' => $tone, 'fulfilment' => (string) $o['fulfilment'], 'payment' => (string) $o['payment_status']];
}

function api_seller_order_row(array $r): array
{
    return [
        'number' => (string) $r['order_number'], 'status' => api_seller_status_payload($r), 'customer_name' => (string) $r['customer_name'], 'items' => (int) $r['items'], 'first_item' => (string) ($r['first_name'] ?? ''),
        'image_url' => api_mkt_url($r['first_image'] ?? null), 'merchandise_ugx' => (int) $r['merchandise_ugx'], 'delivery_ugx' => (int) $r['delivery_ugx'], 'total_ugx' => (int) $r['total_ugx'],
        'you_keep_ugx' => (int) $r['seller_ugx'] + (int) $r['delivery_ugx'], 'delivery_method' => (string) $r['delivery_method'], 'earnings_state' => (string) $r['earnings_state'],
        'problem' => ($r['dispute_at'] ?? null) !== null && ($r['received_by'] ?? null) === null || $r['fulfilment'] === 'REFUND_REQUESTED', 'created_at' => api_v1_time((string) $r['created_at']), 'paid_at' => api_v1_time($r['paid_at'] ?? null),
    ];
}

function api_seller_order_payload(array $o, bool $canManage): array
{
    $words = ['NONE' => 'Not earned yet', 'PENDING' => 'Waiting for the customer to confirm delivery', 'AVAILABLE' => 'Released: ready to withdraw', 'REVERSED' => 'Returned to the customer'];
    return [
        'id' => (int) $o['id'], 'number' => (string) $o['order_number'], 'status' => api_seller_status_payload($o), 'delivery_method' => (string) $o['delivery_method'],
        'created_at' => api_v1_time((string) $o['created_at']), 'paid_at' => api_v1_time($o['paid_at'] ?? null), 'shipped_at' => api_v1_time($o['shipped_at'] ?? null), 'received_at' => api_v1_time($o['received_at'] ?? null),
        'customer' => ['name' => (string) $o['customer_name'], 'email' => (string) $o['customer_email'], 'phone' => (string) $o['customer_phone']],
        'delivery' => ['name' => (string) ($o['delivery_name'] ?? ''), 'phone' => (string) ($o['delivery_phone'] ?? ''), 'address' => (string) ($o['delivery_address'] ?? ''), 'district' => (string) ($o['delivery_district'] ?? ''), 'note' => (string) ($o['customer_note'] ?? '')],
        'money' => [
            'merchandise_ugx' => (int) $o['merchandise_ugx'], 'delivery_ugx' => (int) $o['delivery_ugx'], 'total_ugx' => (int) $o['total_ugx'], 'refunded_ugx' => (int) $o['refunded_merch_ugx'],
            'commission_ugx' => (int) $o['commission_ugx'], 'commission_percent' => (float) rtrim(rtrim(number_format((int) $o['commission_bps'] / 100, 2, '.', ''), '0'), '.'), 'you_keep_ugx' => (int) $o['seller_ugx'] + (int) $o['delivery_ugx'],
        ],
        'earnings' => ['state' => (string) $o['earnings_state'], 'label' => $words[$o['earnings_state']] ?? ''],
        'items' => array_map(static fn (array $i): array => [
            'product_id' => (int) $i['product_id'], 'name' => (string) $i['product_name'], 'variant' => (string) ($i['variant_label'] ?? ''), 'sku' => (string) ($i['sku'] ?? ''), 'image_url' => api_mkt_url($i['image_path'] ?? null),
            'unit_price_ugx' => (int) $i['unit_price_ugx'], 'quantity' => (int) $i['quantity'], 'line_ugx' => (int) $i['line_ugx'],
        ], $o['items']),
        'history' => array_map(static fn (array $h): array => ['status' => (string) $h['to_status'], 'by' => (string) $h['actor_role'], 'note' => $h['note'] !== null ? (string) $h['note'] : null, 'at' => api_v1_time((string) $h['created_at'])], $o['history']),
        'seller_note' => $o['seller_note'] !== null ? (string) $o['seller_note'] : null,
        'problem_reported' => ($o['dispute_at'] ?? null) !== null && ($o['received_by'] ?? null) === null, 'problem_reason' => ($o['dispute_reason'] ?? null) !== null ? (string) $o['dispute_reason'] : null,
        'steps' => $canManage ? array_map(static fn (array $s): array => ['to' => $s[0], 'label' => $s[1], 'needs_note' => (bool) $s[2], 'tone' => $s[3]], market_seller_next_steps($o)) : [], 'can_manage' => $canManage,
    ];
}

function api_seller_withdraw_info(int $sellerId): array
{
    $profile = payout_profile($sellerId);
    $savedOk = in_array($profile['payout_provider'] ?? '', ['MTN_MOMO', 'AIRTEL_MONEY'], true) && payout_valid_phone((string) ($profile['payout_phone'] ?? ''));
    return [
        'enabled' => market_withdraw_enabled(), 'min_ugx' => MARKET_WITHDRAW_MIN_UGX, 'withdrawable_ugx' => market_withdrawable($sellerId), 'has_open' => market_withdraw_has_open($sellerId),
        'saved' => $savedOk ? ['method' => (string) $profile['payout_provider'], 'phone' => (string) $profile['payout_phone']] : null, 'methods' => API_ORG_PAY_METHODS, 'poll_seconds' => 3,
    ];
}

function api_seller_balance(int $sellerId): array
{
    $b = market_balance($sellerId);
    return ['waiting_ugx' => $b['pending'], 'available_ugx' => $b['available'], 'reserved_ugx' => $b['reserved'], 'withdrawn_ugx' => $b['withdrawn'], 'withdrawable_ugx' => max(0, $b['available'])];
}

function api_seller_withdrawal_item(array $w): array
{
    return [
        'id' => (int) $w['id'], 'reference' => (string) $w['reference'], 'amount_ugx' => (int) $w['amount'], 'method' => (string) $w['method'], 'destination' => (string) $w['destination'], 'status' => (string) $w['status'],
        'label' => (string) $w['label'], 'tone' => (string) $w['tone'], 'requested_at' => api_v1_time((string) $w['when']), 'done_at' => api_v1_time($w['done'] !== null ? (string) $w['done'] : null),
        'note' => isset($w['note']) && $w['note'] !== null && $w['note'] !== '' ? (string) $w['note'] : null,
    ];
}

function api_seller_withdrawal_by_id(int $sellerId, int $id): ?array
{
    foreach (market_withdraw_history($sellerId, 50) as $w) {
        if ((int) $w['id'] === $id) {
            return api_seller_withdrawal_item($w);
        }
    }
    return null;
}

// ---------------------------------------------------------------------------------------------------- overview and store

/** GET /seller/market?days=7|30|90 (or from=&to=): the dashboard. */
function api_seller_route_overview(): array
{
    [, $ctx, $store] = api_seller_ctx('market.view');
    $sid = (int) $ctx['organizer_id'];
    $range = market_seller_range($_GET);
    $ov = market_seller_overview($sid, $range);
    $chart = market_seller_chart($sid, $range['from'], $range['to']);
    return ['market' => [
        'open' => market_enabled(), 'store' => api_seller_store_payload($store), 'can' => ['manage' => organizer_can($ctx, 'market.manage'), 'withdraw' => organizer_can($ctx, 'market.withdraw')],
        'range' => ['from' => $range['from'], 'to' => $range['to'], 'days' => $range['days']],
        'current' => ['orders' => $ov['cur']['orders'], 'sales_ugx' => $ov['cur']['sales'], 'delivery_ugx' => $ov['cur']['delivery'], 'commission_ugx' => $ov['cur']['commission'], 'you_keep_ugx' => $ov['cur']['net']],
        'previous' => ['orders' => $ov['prev']['orders'], 'sales_ugx' => $ov['prev']['sales'], 'you_keep_ugx' => $ov['prev']['net']],
        'chart' => array_map(static fn (array $d): array => ['date' => $d['d'], 'sales_ugx' => (int) $d['g']], $chart),
        'products' => ['total' => $ov['products_total'], 'active' => $ov['products_active'], 'draft' => $ov['products_draft']], 'orders' => ['new' => $ov['orders_new'], 'processing' => $ov['orders_processing']],
        'balance' => api_seller_balance($sid), 'withdraw' => api_seller_withdraw_info($sid),
        'low_stock' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'available' => (int) $r['available'], 'low_stock_threshold' => (int) $r['low_stock_threshold'], 'image_url' => api_mkt_url($r['primary_image'] ?? null)], market_seller_low_stock($sid)),
        'recent_orders' => array_map('api_seller_order_row', market_seller_recent_orders($sid)),
    ]];
}

/** GET /seller/store */
function api_seller_route_store(): array
{
    [, , $store] = api_seller_ctx('market.view');
    return ['store' => api_seller_store_payload($store)];
}

/** PUT /seller/store {name?, description?, delivery_mode DELIVERY|COLLECTION|BOTH, delivery_fee_ugx, delivery_note, contact_email, contact_phone, policies, visible} */
function api_seller_route_store_save(): array
{
    [, $ctx] = api_seller_ctx('market.manage');
    $sid = (int) $ctx['organizer_id'];
    $b = api_v1_body();
    $in = [];
    foreach (['name', 'description', 'delivery_mode', 'delivery_fee_ugx', 'delivery_note', 'contact_email', 'contact_phone', 'policies'] as $f) {
        if (array_key_exists($f, $b)) {
            $in[$f] = $b[$f] === null ? '' : $b[$f];
        }
    }
    if (array_key_exists('visible', $b)) {
        $in['is_visible'] = !empty($b['visible']);
    }
    $r = market_store_update($sid, $in);
    if (!$r['ok']) {
        api_v1_error(422, 'STORE_REFUSED', (string) $r['error']);
    }
    return ['store' => api_seller_store_payload(market_store_ensure($sid))];
}

/** POST /seller/store/images (multipart: logo and/or banner files; remove_logo=1 / remove_banner=1): the store's pictures. */
function api_seller_route_store_images(): array
{
    [, $ctx] = api_seller_ctx('market.manage');
    $sid = (int) $ctx['organizer_id'];
    $f = api_seller_fields();
    $in = [];
    $warn = [];
    foreach (['logo' => 'logo_path', 'banner' => 'banner_path'] as $field => $col) {
        if (!empty($f['remove_' . $field])) {
            $in[$col] = null;
        }
        [$ok, $path, $err] = market_image_upload($_FILES[$field] ?? ['error' => UPLOAD_ERR_NO_FILE]);
        if (!$ok) {
            $warn[] = $err;
        } elseif ($path) {
            $in[$col] = $path;
        }
    }
    if ($warn && !$in) {
        api_v1_error(422, 'IMAGE_REFUSED', implode(' ', array_unique($warn)));
    }
    if (!$in && !$warn) {
        api_v1_error(422, 'NOTHING_TO_DO', 'Send a logo or banner picture, or remove_logo / remove_banner.');
    }
    $r = market_store_update($sid, $in);
    if (!$r['ok']) {
        api_v1_error(422, 'STORE_REFUSED', (string) $r['error']);
    }
    return ['store' => api_seller_store_payload(market_store_ensure($sid))] + ($warn ? ['warnings' => array_values(array_unique($warn))] : []);
}

/** POST /seller/store/test-email: a sample "new order" email to the owner (3 a day, the website's own rule). */
function api_seller_route_store_test_email(): array
{
    [, $ctx] = api_seller_ctx('market.manage');
    $r = market_email_send_test((int) $ctx['organizer_id']);
    if (!$r['ok']) {
        api_v1_error(422, 'EMAIL_NOT_SENT', (string) $r['message']);
    }
    return ['ok' => true, 'message' => (string) $r['message']];
}

// ---------------------------------------------------------------------------------------------------- products

/** GET /seller/product-options: what the product form offers. */
function api_seller_route_options(): array
{
    [, $ctx] = api_seller_ctx('market.view');
    $ev = db()->prepare('SELECT id, title FROM events WHERE organizer_id = ? ORDER BY starts_at DESC LIMIT 100');
    $ev->execute([(int) $ctx['organizer_id']]);
    return [
        'categories' => array_map(static fn (array $c): array => ['id' => (int) $c['id'], 'slug' => (string) $c['slug'], 'name' => (string) $c['name']], market_categories()),
        'events' => array_map(static fn (array $e): array => ['id' => (int) $e['id'], 'title' => (string) $e['title']], $ev->fetchAll()),
        'limits' => ['min_price_ugx' => MARKET_MIN_PRICE_UGX, 'max_price_ugx' => MARKET_MAX_PRICE_UGX, 'max_variants' => MARKET_MAX_VARIANTS, 'max_images' => 5, 'max_image_bytes' => MARKET_IMAGE_MAX_BYTES],
    ];
}

/** GET /seller/products?status=ALL|ACTIVE|DRAFT|INACTIVE|ARCHIVED|OUT&q=&cursor=&limit= */
function api_seller_route_products(): array
{
    [, $ctx] = api_seller_ctx('market.view');
    $sid = (int) $ctx['organizer_id'];
    $status = strtoupper((string) ($_GET['status'] ?? 'ALL'));
    $status = in_array($status, ['ACTIVE', 'DRAFT', 'INACTIVE', 'ARCHIVED', 'OUT'], true) ? $status : 'ALL';
    $page = api_seller_page_param();
    $r = market_seller_products($sid, $status, (string) ($_GET['q'] ?? ''), $page, api_v1_limit_param(API_SELLER_PAGE, 50));
    return api_seller_pager(array_map('api_seller_product_row', $r['rows']), $r['page'], $r['pages']) + ['total' => $r['total'], 'counts' => market_seller_product_counts($sid)];
}

/** GET /seller/products/{id} */
function api_seller_route_product(array $p): array
{
    [, $ctx] = api_seller_ctx('market.view');
    $prod = market_seller_product((int) $ctx['organizer_id'], (int) $p['id']);
    if (!$prod) {
        api_v1_error(404, 'PRODUCT_NOT_FOUND', 'Product not found.');
    }
    return ['product' => api_seller_product_payload($prod)];
}

/** What market_product_save() takes: what the app sent, with everything it left out kept as it is now. */
function api_seller_product_input(array $b, ?array $cur): array
{
    $in = [];
    foreach (['name', 'category_id', 'description', 'price_ugx', 'sku', 'brand', 'tags', 'low_stock_threshold'] as $f) {
        if (array_key_exists($f, $b)) {
            $in[$f] = $b[$f] === null ? '' : $b[$f];
        } elseif ($cur !== null) {
            $in[$f] = match ($f) { 'price_ugx' => $cur['base_price_ugx'], default => $cur[$f] ?? '' };
        }
    }
    $in['event_ids'] = array_key_exists('event_ids', $b) ? (array) $b['event_ids'] : ($cur['event_ids'] ?? []);
    if (isset($b['variants']) && is_array($b['variants'])) {
        $in['variants'] = array_map(static fn ($v): array => [
            'size' => (string) ($v['size'] ?? ''), 'colour' => (string) ($v['colour'] ?? ''), 'stock' => $v['stock'] ?? 0, 'price_ugx' => ($v['price_ugx'] ?? '') === null ? '' : ($v['price_ugx'] ?? ''), 'sku' => (string) ($v['sku'] ?? ''),
        ], $b['variants']);
    } elseif (array_key_exists('stock', $b)) {
        $in['stock'] = $b['stock'];
    } elseif ($cur !== null) {
        $vs = $cur['variants'];
        if (count($vs) === 1 && $vs[0]['size'] === '' && $vs[0]['colour'] === '') {
            $in['stock'] = $vs[0]['stock'];
        } else {
            $in['variants'] = array_map(static fn (array $v): array => [
                'size' => $v['size'], 'colour' => $v['colour'], 'stock' => $v['stock'], 'price_ugx' => (int) $v['price_ugx'] === (int) $cur['base_price_ugx'] ? '' : $v['price_ugx'], 'sku' => (string) ($v['sku'] ?? ''),
            ], $vs);
        }
    }
    $in['publish'] = !empty($b['publish']);
    return $in;
}

/** POST /seller/products (Idempotency-Key required): a new product, saved as a draft (or live with publish:true once it has a picture). */
function api_seller_route_product_create(): never
{
    [$user, $ctx] = api_seller_ctx('market.manage');
    $sid = (int) $ctx['organizer_id'];
    $uid = (int) $user['id'];
    $key = api_org_idem_key();
    $b = api_v1_body();
    $n = api_v1_counter_hit('seller-product-new:' . $sid, 3600);
    if ($n !== null && $n > 60) {
        api_v1_error(429, 'RATE_LIMITED', 'Please try again later.', ['Retry-After' => (string) api_v1_window_left(3600)]);
    }
    api_orders_idem_claim($uid, $key, hash('sha256', json_encode(['seller-product', $sid, $b])));
    $done = false;
    register_shutdown_function(static function () use (&$done, $uid, $key) {
        if (!$done) {
            api_orders_idem_release($uid, $key);
        }
    });
    $r = market_product_save($sid, null, api_seller_product_input($b, null));
    if (!$r['ok']) {
        api_v1_error(422, 'PRODUCT_REFUSED', (string) $r['error']);
    }
    $done = true;
    $body = ['product' => api_seller_product_payload(market_seller_product($sid, (int) $r['id']))] + (isset($r['warning']) ? ['warning' => (string) $r['warning']] : []);
    api_orders_idem_finish($uid, $key, null, 201, $body);
}

/** PUT /seller/products/{id}: change what is sent; the rest stays as it is (so "stock only" is {"stock": 12}). */
function api_seller_route_product_save(array $p): array
{
    [, $ctx] = api_seller_ctx('market.manage');
    $sid = (int) $ctx['organizer_id'];
    $cur = market_seller_product($sid, (int) $p['id']);
    if (!$cur) {
        api_v1_error(404, 'PRODUCT_NOT_FOUND', 'Product not found.');
    }
    $r = market_product_save($sid, (int) $cur['id'], api_seller_product_input(api_v1_body(), $cur));
    if (!$r['ok']) {
        api_v1_error(422, 'PRODUCT_REFUSED', (string) $r['error']);
    }
    return ['product' => api_seller_product_payload(market_seller_product($sid, (int) $cur['id']))] + (isset($r['warning']) ? ['warning' => (string) $r['warning']] : []);
}

/** POST /seller/products/{id}/status {to: ACTIVE|INACTIVE|DRAFT|ARCHIVED}: show, hide, restore or archive (a product with orders is never deleted). */
function api_seller_route_product_status(array $p): array
{
    [, $ctx] = api_seller_ctx('market.manage');
    $sid = (int) $ctx['organizer_id'];
    $b = api_v1_body();
    $to = strtoupper((string) ($b['to'] ?? ''));
    if (!market_seller_product($sid, (int) $p['id'])) {
        api_v1_error(404, 'PRODUCT_NOT_FOUND', 'Product not found.');
    }
    $r = market_product_set_status($sid, (int) $p['id'], $to);
    if (!$r['ok']) {
        api_v1_error(422, 'STATUS_REFUSED', (string) $r['error']);
    }
    return ['product' => api_seller_product_payload(market_seller_product($sid, (int) $p['id']))];
}

/** POST /seller/products/{id}/images (multipart: images[] or image): adds pictures, five at most; the first becomes the main one if there is none. */
function api_seller_route_product_images_add(array $p): array
{
    [, $ctx] = api_seller_ctx('market.manage');
    $sid = (int) $ctx['organizer_id'];
    $cur = market_seller_product($sid, (int) $p['id']);
    if (!$cur) {
        api_v1_error(404, 'PRODUCT_NOT_FOUND', 'Product not found.');
    }
    $files = array_merge(market_files_list($_FILES['images'] ?? null), market_files_list($_FILES['image'] ?? null));
    if (!$files) {
        api_v1_error(422, 'IMAGE_REQUIRED', 'Send one or more pictures (images[]).');
    }
    $keep = $cur['images'];
    $errors = [];
    $added = 0;
    foreach ($files as $file) {
        if (count($keep) >= 5) {
            $errors[] = 'You can have at most 5 pictures; the extra ones were not added.';
            break;
        }
        [$ok, $path, $err] = market_image_upload($file);
        if (!$ok) {
            $errors[] = $err;
        } elseif ($path) {
            $keep[] = $path;
            $added++;
        }
    }
    if ($added === 0) {
        api_v1_error(422, 'IMAGE_REFUSED', implode(' ', array_unique($errors)) ?: 'No picture was added.');
    }
    market_product_images_set($sid, (int) $cur['id'], $keep);
    return ['product' => api_seller_product_payload(market_seller_product($sid, (int) $cur['id']))] + ($errors ? ['warnings' => array_values(array_unique($errors))] : []);
}

/** PUT /seller/products/{id}/images {paths: [...]}: the pictures to keep, in order (the first is the main one). Paths must be ones the product already has. */
function api_seller_route_product_images_set(array $p): array
{
    [, $ctx] = api_seller_ctx('market.manage');
    $sid = (int) $ctx['organizer_id'];
    $cur = market_seller_product($sid, (int) $p['id']);
    if (!$cur) {
        api_v1_error(404, 'PRODUCT_NOT_FOUND', 'Product not found.');
    }
    $b = api_v1_body();
    $keep = array_values(array_unique(array_filter(array_map('strval', (array) ($b['paths'] ?? [])), static fn (string $x): bool => in_array($x, $cur['images'], true))));
    if ($cur['status'] === 'ACTIVE' && !$keep) {
        api_v1_error(422, 'IMAGE_REQUIRED', 'A live product needs at least one picture. Hide it first, or keep one picture.');
    }
    market_product_images_set($sid, (int) $cur['id'], $keep);
    return ['product' => api_seller_product_payload(market_seller_product($sid, (int) $cur['id']))];
}

// ---------------------------------------------------------------------------------------------------- orders

/** GET /seller/orders?group=all|new|processing|sent|done|problem|cancelled&q=&from=&to=&cursor=&limit= */
function api_seller_route_orders(): array
{
    [, $ctx] = api_seller_ctx('market.view');
    $sid = (int) $ctx['organizer_id'];
    $page = api_seller_page_param();
    $r = market_seller_orders($sid, ['group' => (string) ($_GET['group'] ?? 'all'), 'q' => (string) ($_GET['q'] ?? ''), 'from' => $_GET['from'] ?? null, 'to' => $_GET['to'] ?? null], $page, api_v1_limit_param(API_SELLER_PAGE, 50));
    return api_seller_pager(array_map('api_seller_order_row', $r['rows']), $r['page'], $r['pages']) + ['total' => $r['total'], 'counts' => market_seller_order_counts($sid)];
}

/** GET /seller/orders/{number} */
function api_seller_route_order(array $p): array
{
    [, $ctx] = api_seller_ctx('market.view');
    $o = market_seller_order((int) $ctx['organizer_id'], (string) $p['number']);
    if (!$o) {
        api_v1_error(404, 'ORDER_NOT_FOUND', 'Order not found.');
    }
    return ['order' => api_seller_order_payload($o, organizer_can($ctx, 'market.manage'))];
}

/** POST /seller/orders/{number}/status {to: PROCESSING|SHIPPED|READY_FOR_COLLECTION|CANCELLED, note?}: the customer is told; cancelling needs a note and refunds. */
function api_seller_route_order_status(array $p): array
{
    [, $ctx] = api_seller_ctx('market.manage');
    $sid = (int) $ctx['organizer_id'];
    $o = market_seller_order($sid, (string) $p['number']);
    if (!$o) {
        api_v1_error(404, 'ORDER_NOT_FOUND', 'Order not found.');
    }
    $b = api_v1_body();
    $to = strtoupper((string) ($b['to'] ?? ''));
    if (!in_array($to, array_column(market_seller_next_steps($o), 0), true)) {
        api_v1_error(422, 'STEP_NOT_AVAILABLE', 'That step is not available for this order.');
    }
    $r = market_order_set_status($sid, (int) $o['id'], $to, isset($b['note']) ? trim((string) $b['note']) : null);
    if (!$r['ok']) {
        api_v1_error(422, 'STATUS_REFUSED', (string) $r['error']);
    }
    return ['order' => api_seller_order_payload(market_seller_order($sid, (string) $p['number']), true)];
}

// ---------------------------------------------------------------------------------------------------- earnings and withdrawals

/** GET /seller/earnings: the money buckets, the withdraw form's details and the history. Settles any withdrawal still processing first. */
function api_seller_route_earnings(): array
{
    [, $ctx] = api_seller_ctx('market.view');
    $sid = (int) $ctx['organizer_id'];
    market_withdraw_poll_open($sid, 5);
    return [
        'balance' => api_seller_balance($sid), 'withdraw' => api_seller_withdraw_info($sid) + ['can' => organizer_can($ctx, 'market.withdraw')],
        'withdrawals' => array_map('api_seller_withdrawal_item', market_withdraw_history($sid, 15)),
    ];
}

/** GET /seller/earnings/statement?cursor=&limit=: every movement of the seller's money, newest first. */
function api_seller_route_statement(): array
{
    [, $ctx] = api_seller_ctx('market.view');
    $r = market_seller_ledger((int) $ctx['organizer_id'], api_seller_page_param(), api_v1_limit_param(25, 50));
    $items = array_map(static function (array $row): array {
        [$label, $amount, $tone] = market_ledger_words($row);
        return ['id' => (int) $row['id'], 'type' => (string) $row['entry_type'], 'label' => $label, 'amount_ugx' => $amount, 'tone' => $tone, 'order_number' => $row['order_number'] !== null ? (string) $row['order_number'] : null, 'note' => $row['note'] !== null ? (string) $row['note'] : null, 'at' => api_v1_time((string) $row['created_at'])];
    }, $r['rows']);
    return api_seller_pager($items, $r['page'], $r['pages']) + ['total' => $r['total']];
}

/** POST /seller/withdrawals {amount, method MTN_MOMO|AIRTEL_MONEY, destination} (Idempotency-Key required) */
function api_seller_route_withdraw(): never
{
    [$user, $ctx] = api_seller_ctx('market.withdraw');
    $sid = (int) $ctx['organizer_id'];
    $uid = (int) $user['id'];
    $key = api_org_idem_key();
    $b = api_v1_body();
    $amount = $b['amount'] ?? null;
    if (is_string($amount) && ctype_digit($amount)) {
        $amount = (int) $amount;
    }
    if (!is_int($amount)) {
        api_v1_error(422, 'INVALID_AMOUNT', 'Send amount as a whole number of shillings.');
    }
    $n = api_v1_counter_hit('market-withdraw:' . $sid, 3600);
    if ($n !== null && $n > 10) {
        api_v1_error(429, 'RATE_LIMITED', 'Please try again later.', ['Retry-After' => (string) api_v1_window_left(3600)]);
    }
    api_orders_idem_claim($uid, $key, hash('sha256', json_encode(['market-withdraw', $sid, $amount, (string) ($b['method'] ?? ''), trim((string) ($b['destination'] ?? ''))])));
    $done = false;
    register_shutdown_function(static function () use (&$done, $uid, $key) {
        if (!$done) {
            api_orders_idem_release($uid, $key);
        }
    });
    $r = market_withdraw_request($sid, $uid, $amount, (string) ($b['method'] ?? ''), (string) ($b['destination'] ?? ''), gift_disburse_fn());
    if (!$r['ok']) {
        api_v1_error(422, 'WITHDRAW_REFUSED', (string) $r['error']);
    }
    $done = true;
    api_orders_idem_finish($uid, $key, null, 201, [
        'withdrawal' => api_seller_withdrawal_by_id($sid, (int) $r['withdrawal_id']), 'state' => (string) $r['state'], 'message' => (string) $r['message'], 'balance' => api_seller_balance($sid),
    ]);
}

/** GET /seller/withdrawals/{id}: asks ioTec how it went (at most every 3 s) and settles it. */
function api_seller_route_withdrawal(array $p): array
{
    [, $ctx] = api_seller_ctx('market.view');
    $sid = (int) $ctx['organizer_id'];
    $id = (int) $p['id'];
    $w = market_wd_find($id);
    if (!$w || (int) $w['seller_id'] !== $sid) {
        api_v1_error(404, 'WITHDRAWAL_NOT_FOUND', 'Withdrawal not found.');
    }
    if ($w['status'] === 'PROCESSING') {
        $n = api_v1_counter_hit('market-wd-poll:' . $id, 3);
        if ($n === null || $n <= 1) {
            market_withdraw_poll($id, gift_disburse_status_fn());
        }
    }
    return ['withdrawal' => api_seller_withdrawal_by_id($sid, $id), 'balance' => api_seller_balance($sid)];
}

function api_seller_routes(): array
{
    return [
        ['GET', '/seller/market', fn () => api_seller_route_overview()],
        ['GET', '/seller/store', fn () => api_seller_route_store()],
        ['PUT', '/seller/store', fn () => api_seller_route_store_save()],
        ['POST', '/seller/store/images', fn () => api_seller_route_store_images()],
        ['POST', '/seller/store/test-email', fn () => api_seller_route_store_test_email()],
        ['GET', '/seller/product-options', fn () => api_seller_route_options()],
        ['GET', '/seller/products', fn () => api_seller_route_products()],
        ['POST', '/seller/products', fn () => api_seller_route_product_create()],
        ['GET', '/seller/products/{id}', fn ($p) => api_seller_route_product($p)],
        ['PUT', '/seller/products/{id}', fn ($p) => api_seller_route_product_save($p)],
        ['POST', '/seller/products/{id}/status', fn ($p) => api_seller_route_product_status($p)],
        ['POST', '/seller/products/{id}/images', fn ($p) => api_seller_route_product_images_add($p)],
        ['PUT', '/seller/products/{id}/images', fn ($p) => api_seller_route_product_images_set($p)],
        ['GET', '/seller/orders', fn () => api_seller_route_orders()],
        ['GET', '/seller/orders/{number}', fn ($p) => api_seller_route_order($p)],
        ['POST', '/seller/orders/{number}/status', fn ($p) => api_seller_route_order_status($p)],
        ['GET', '/seller/earnings', fn () => api_seller_route_earnings()],
        ['GET', '/seller/earnings/statement', fn () => api_seller_route_statement()],
        ['POST', '/seller/withdrawals', fn () => api_seller_route_withdraw()],
        ['GET', '/seller/withdrawals/{id}', fn ($p) => api_seller_route_withdrawal($p)],
    ];
}
