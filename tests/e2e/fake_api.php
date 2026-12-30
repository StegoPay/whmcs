<?php
// Stand-in StegoPay API for the end-to-end test (php -S router). State in a JSON file.
$f = getenv('E2E_API_STATE');
$st = is_file($f) ? json_decode(file_get_contents($f), true) : ['n' => 0, 'payments' => []];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$out = function ($code, $body) use (&$st, $f) { file_put_contents($f, json_encode($st)); http_response_code($code);
    header('Content-Type: application/json'); echo json_encode($body); exit; };
if ($path === '/__pay' ) {   // test hook: the customer paid
    $id = $_GET['id']; $st['payments'][$id]['status'] = $_GET['status'] ?? 'paid'; $out(200, $st['payments'][$id]);
}
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer stego_test_e2e') { $out(401, ['detail' => 'bad key']); }
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $path === '/v1/payments') {
    $b = json_decode(file_get_contents('php://input'), true);
    $id = 'pay_e2e' . (++$st['n']);
    $st['payments'][$id] = ['payment_id' => $id, 'status' => 'open', 'amount_usd' => $b['amount_usd'], 'metadata' => $b['metadata'],
        'checkout_url' => 'https://pay.example/checkout/' . $id, 'success_url' => $b['success_url'] ?? null, 'description' => $b['description']];
    $out(200, $st['payments'][$id]);
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && preg_match('#^/v1/payments/(pay_\w+)$#', $path, $m) && isset($st['payments'][$m[1]])) {
    $out(200, $st['payments'][$m[1]]);
}
$out(404, ['detail' => 'not found']);
