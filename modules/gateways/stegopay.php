<?php
/**
 * StegoPay crypto payments for WHMCS (third-party gateway).
 *
 * Customers pay invoices in crypto on a hosted checkout. Money goes straight to the merchant's own wallets:
 * the merchant's signer holds the keys. Invoices are marked paid from signed webhooks only.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/stegopay/lib/Money.php';
require_once __DIR__ . '/stegopay/lib/Client.php';
require_once __DIR__ . '/stegopay/lib/Bridge.php';
require_once __DIR__ . '/stegopay/lib/Gateway.php';

use StegoPay\Whmcs\Gateway;

function stegopay_MetaData()
{
    return [
        'DisplayName' => 'StegoPay (crypto)',
        'APIVersion' => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
    ];
}

function stegopay_config()
{
    $hook = rtrim((string) \WHMCS\Config\Setting::getValue('SystemURL'), '/') . '/modules/gateways/callback/stegopay.php';
    return [
        // What customers see as the payment method: nothing about StegoPay.
        'FriendlyName' => ['Type' => 'System', 'Value' => 'Cryptocurrency'],
        'liveApiKey' => ['FriendlyName' => 'Live API key', 'Type' => 'password', 'Size' => '60',
                         'Description' => 'stego_live_… from the StegoPay dashboard.'],
        'liveWebhookSecret' => ['FriendlyName' => 'Live webhook secret', 'Type' => 'password', 'Size' => '60',
                                'Description' => 'Set your webhook URL to <code>' . htmlspecialchars($hook) . '</code> and paste its signing secret here.'],
        'testMode' => ['FriendlyName' => 'Test mode', 'Type' => 'yesno',
                       'Description' => 'Use the test keys below. No real money moves.'],
        'testApiKey' => ['FriendlyName' => 'Test API key', 'Type' => 'password', 'Size' => '60',
                         'Description' => 'stego_test_…'],
        'testWebhookSecret' => ['FriendlyName' => 'Test webhook secret', 'Type' => 'password', 'Size' => '60'],
        'acceptLate' => ['FriendlyName' => 'Accept late payments', 'Type' => 'yesno', 'Default' => 'on',
                         'Description' => 'Mark the invoice paid when the full amount arrives after the 30-minute price quote ran out. '
                             . 'Off: these are logged for you to check.'],
        'poweredBy' => ['FriendlyName' => 'Powered by', 'Type' => 'yesno', 'Default' => 'on',
                        'Description' => 'Show a small "Powered by StegoPay" line under the pay button on invoices.'],
        'usageNotes' => ['Type' => 'System', 'Value' => 'Prices are converted to US dollars with the exchange rates in '
            . 'Setup > Payments > Currencies, so USD must be set up there. Leave "Convert To For Processing" set to None. '
            . 'Refunds: use the invoice\'s Refund tab with "Add to Client\'s Credit Balance".'],
    ];
}

function stegopay_link($params)
{
    $action = rtrim((string) $params['systemurl'], '/') . '/modules/gateways/callback/stegopay.php';
    try {
        return Gateway::button($params, $action);
    } catch (\Throwable $e) {
        return '<p>This payment method is not available for this invoice.</p>';
    }
}
