<?php
// Renders the invoice's pay button the way WHMCS would: the module file's _link().
require __DIR__ . '/root/init.php';
require __DIR__ . '/root/modules/gateways/stegopay.php';
$params = json_decode(file_get_contents(getenv('E2E_PARAMS')), true) + ['systemurl' => getenv('E2E_SYSTEMURL'),
    'invoiceid' => (int) $argv[1], 'amount' => $argv[2], 'currency' => $argv[3], 'langpaynow' => 'Pay Now',
    'returnurl' => getenv('E2E_SYSTEMURL') . '/viewinvoice.php?id=' . $argv[1]];
echo stegopay_link($params);
$cfg = stegopay_config();
fwrite(STDERR, 'customer-facing name: ' . $cfg['FriendlyName']['Value'] . "\n");
