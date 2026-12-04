<?php

declare(strict_types=1);

/**
 * Router for the local stub HTTP server used by coverage tests.
 * Serves canned provider responses (GHN, ViettelPost, DHL, Meilisearch, ERP Lite).
 * Control flags via query string:
 *   fail=<code>     -> respond with that HTTP status and {"message":"stub failure"}
 *   empty=1         -> respond 200 with body '{}' (decodes to [])
 *   malformed=1     -> respond 200 with body 'not-json'
 *   task_status=failed|canceled -> /tasks/{uid} reports that status
 *   no_token=1      -> ViettelPost login returns no token
 * Every request is appended as one JSON line to $SIRO_STUB_CAPTURE (if set).
 */

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$parts = parse_url($uri);
$path = (string) ($parts['path'] ?? '/');
parse_str((string) ($parts['query'] ?? ''), $query);
$rawBody = (string) file_get_contents('php://input');

$capture = getenv('SIRO_STUB_CAPTURE');
if (is_string($capture) && $capture !== '') {
    $headers = [];
    foreach ($_SERVER as $key => $value) {
        if (str_starts_with($key, 'HTTP_')) {
            $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
        }
    }
    file_put_contents($capture, json_encode([
        'method' => $method, 'path' => $path, 'query' => $query,
        'headers' => $headers, 'body' => $rawBody,
    ], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
}

header('Content-Type: application/json');

$fail = (int) ($query['fail'] ?? 0);
if ($fail > 0) {
    http_response_code($fail);
    echo '{"message":"stub failure"}';
    return;
}
if (($query['empty'] ?? '') === '1') {
    echo '{}';
    return;
}
if (($query['malformed'] ?? '') === '1') {
    echo 'not-json';
    return;
}

/* Body-driven failure hooks (transports build fixed paths, so failures are
 * triggered through the JSON payload): {"stub_fail": <code>} -> that HTTP
 * status; {"stub_empty": true} -> body '{}' (decodes to []). */
$decodedBody = json_decode($rawBody, true);
if (is_array($decodedBody) && isset($decodedBody['stub_fail']) && is_numeric($decodedBody['stub_fail'])) {
    http_response_code((int) $decodedBody['stub_fail']);
    echo '{"message":"stub failure"}';
    return;
}
if (is_array($decodedBody) && ($decodedBody['stub_empty'] ?? false) === true) {
    echo '{}';
    return;
}
/* A documents batch containing a doc with id "stub-fail" fails (used by the
 * search:index-products batch-failure test). */
if (is_array($decodedBody) && array_is_list($decodedBody)) {
    foreach ($decodedBody as $doc) {
        if (is_array($doc) && ($doc['id'] ?? '') === 'stub-fail') {
            http_response_code(500);
            echo '{"message":"stub index failure"}';
            return;
        }
        if (is_array($doc) && ($doc['stub_raw'] ?? false) === true) {
            echo 'plain-text-non-json';
            return;
        }
    }
}
if (is_array($decodedBody) && ($decodedBody['stub_raw'] ?? false) === true) {
    echo 'plain-text-non-json';
    return;
}

/* Provider-certification live-smoke fixtures (ProviderCertificationTest):
 * /provider-cert?provider=<name>&protocol=health|webhook returns the
 * contract fixture for that provider. The ?fail= / ?malformed= hooks above
 * still apply, so FAIL / NOT_PROVEN paths can be driven per URL. */
if ($path === '/provider-cert') {
    $provider = (string) ($query['provider'] ?? 'stripe');
    if ((string) ($query['protocol'] ?? 'health') === 'webhook') {
        echo json_encode(['provider' => $provider, 'accepted' => true, 'authenticated' => true, 'protocol' => 'webhook', 'event_id' => 'provider-certification-fixture']);
    } else {
        echo json_encode(['provider' => $provider, 'status' => 'healthy', 'authenticated' => true, 'protocol' => 'health']);
    }
    return;
}

$taskStatus = (string) ($query['task_status'] ?? 'succeeded');

$respond = static function (array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
};

if (preg_match('#^/tasks/(\d+)$#', $path, $m) === 1) {
    $payload = ['taskUid' => (int) $m[1], 'status' => $taskStatus];
    if ($taskStatus !== 'succeeded') {
        $payload['error'] = ['message' => 'stub task ' . $taskStatus];
    }
    $respond($payload);
    return;
}

if ($path === '/indexes/siro_products' && $method === 'DELETE') { $respond(['taskUid' => 11]); return; }
if ($path === '/indexes/siro_products' && $method === 'POST') { $respond(['taskUid' => 12], 202); return; }
if ($path === '/indexes/siro_products/settings' && $method === 'PATCH') { $respond(['taskUid' => 13], 202); return; }
if ($path === '/indexes/siro_products/documents' && $method === 'POST') { $respond(['taskUid' => 14], 202); return; }

if (str_starts_with($path, '/shiip/public-api/v2/shipping-order/fee')) { $respond(['code' => 200, 'data' => ['total' => 50000]]); return; }
if (str_starts_with($path, '/shiip/public-api/v2/shipping-order/create')) { $respond(['code' => 200, 'data' => ['order_code' => 'GHN-1']]); return; }
if (str_starts_with($path, '/shiip/public-api/v2/shipping-order/detail')) {
    if (($query['order_code'] ?? '') === 'FAIL') { http_response_code(500); echo '{"message":"stub failure"}'; return; }
    $respond(['code' => 200, 'data' => ['order_code' => 'GHN-1', 'status' => 'delivered']]);
    return;
}
if (str_starts_with($path, '/shiip/public-api/v2/switch-status/cancel')) { $respond(['code' => 200, 'data' => ['order_code' => 'GHN-1']]); return; }

if ($path === '/v2/user/Login' && $method === 'POST') {
    $username = is_array($decodedBody) ? (string) ($decodedBody['USERNAME'] ?? '') : '';
    if ($username === 'bad-user') { http_response_code(500); echo '{"message":"stub failure"}'; return; }
    if ($username === 'notoken-user' || ($query['no_token'] ?? '') === '1') { $respond(['data' => []]); return; }
    $respond(['data' => ['token' => 'vtp-token-1']]);
    return;
}
if ($path === '/v2/order/getPriceAll') { $respond(['data' => [['price' => 10000]]]); return; }
if ($path === '/v2/order/createOrder') { $respond(['data' => ['orderCode' => 'VTP-1']]); return; }
if ($path === '/v2/order/cancelOrder') { $respond(['data' => true]); return; }
if ($path === '/v2/order/getOrderTracking') { $respond(['data' => [['status' => 'ok']]]); return; }

if ($path === '/shipping/v4/rates') { $respond(['rates' => [['totalPrice' => 12345]]]); return; }
if ($path === '/shipping/v4/shipments' && $method === 'POST') { $respond(['shipmentId' => 'DHL-1']); return; }
if ($path === '/shipping/v4/shipments/return') { $respond(['labelId' => 'DHL-R1']); return; }
if ($path === '/shipping/v4/shipments/cancel') { $respond(['cancelled' => true]); return; }
if ($path === '/tracking/v3/shipments') { $respond(['shipments' => [['status' => 'transit']]]); return; }

if (str_starts_with($path, '/api/v2/loyalty/tiers/evaluate')) { $respond(['tier' => 'gold', 'points' => 100]); return; }
if (preg_match('#^/api/v2/billing/subscriptions/[^/]+/renew$#', $path) === 1) { $respond(['state' => 'active']); return; }
if ($path === '/api/v2/pos/orders') { $respond(['order_id' => 'pos-1']); return; }

$respond(['ok' => true, 'method' => $method, 'path' => $path]);
