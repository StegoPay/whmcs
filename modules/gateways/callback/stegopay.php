<?php
/**
 * Two jobs: the invoice's pay button posts here (action=pay) and is redirected to the checkout,
 * and StegoPay's signed webhooks arrive here.
 */

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/../stegopay/lib/Money.php';
require_once __DIR__ . '/../stegopay/lib/Client.php';
require_once __DIR__ . '/../stegopay/lib/Bridge.php';
require_once __DIR__ . '/../stegopay/lib/WhmcsBridge.php';
require_once __DIR__ . '/../stegopay/lib/Gateway.php';

use StegoPay\Whmcs\Client;
use StegoPay\Whmcs\Gateway;
use StegoPay\Whmcs\WhmcsBridge;

$gatewayModuleName = basename(__FILE__, '.php');
$gatewayParams = getGatewayVariables($gatewayModuleName);
if (empty($gatewayParams['type'])) {
    http_response_code(503);
    die('Module Not Activated');
}

$bridge = new WhmcsBridge($gatewayParams['name']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'pay') {
    $s = Gateway::settings($gatewayParams);
    $api = new Client($s['api'], $s['key']);
    try {
        $url = Gateway::startPayment($_POST, $s, $api, $bridge, time());
        header('Location: ' . $url, true, 303);
        exit;
    } catch (\RuntimeException $e) {
        http_response_code(400);
        header('Content-Type: text/html; charset=utf-8');
        $back = rtrim((string) $gatewayParams['systemurl'], '/') . '/clientarea.php?action=invoices';
        echo '<!DOCTYPE html><meta name="viewport" content="width=device-width"><p>'
            . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</p><p><a href="'
            . htmlspecialchars($back, ENT_QUOTES, 'UTF-8') . '">Back to your invoices</a></p>';
        exit;
    }
}

$raw = (string) file_get_contents('php://input');
$ts = $_SERVER['HTTP_X_STEGO_TIMESTAMP'] ?? null;
$sig = $_SERVER['HTTP_X_STEGO_SIGNATURE'] ?? null;
$s = Gateway::webhookMode($gatewayParams, $raw, $ts, $sig, time());   // live and test webhooks share this URL
if ($s === null) {
    list($code, $text) = [401, 'bad signature'];
} else {
    list($code, $text) = Gateway::webhook($raw, $ts, $sig, $s, new Client($s['api'], $s['key']), $bridge, time());
}
http_response_code($code);
header('Content-Type: text/plain');
echo $text;
