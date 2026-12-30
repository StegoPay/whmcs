<?php
/**
 * WhmcsBridge against a real database through Laravel's query builder (what WHMCS's Capsule is), on SQLite,
 * with WHMCS's tables reduced to the columns the module reads.
 * Run: php tests/bridge_db.php /path/to/vendor/autoload.php   (composer require illuminate/database)
 */

require $argv[1];

use Illuminate\Database\Capsule\Manager;

class_alias(Manager::class, 'WHMCS\Database\Capsule');
$db = new Manager();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$db->setAsGlobal();

// WHMCS's gateway functions, recording what they were asked.
$GLOBALS['calls'] = [];
function addInvoicePayment($i, $t, $a, $f, $g) { $GLOBALS['calls'][] = ['addInvoicePayment', $i, $t, $a, $f, $g]; return true; }
function localAPI($cmd, $args) { $GLOBALS['calls'][] = ['localAPI', $cmd, $args]; return ['result' => 'success']; }
function logTransaction($g, $d, $s) { $GLOBALS['calls'][] = ['logTransaction', $g, $s]; }

require __DIR__ . '/../modules/gateways/stegopay/lib/Money.php';
require __DIR__ . '/../modules/gateways/stegopay/lib/Bridge.php';
require __DIR__ . '/../modules/gateways/stegopay/lib/Client.php';
require __DIR__ . '/../modules/gateways/stegopay/lib/Gateway.php';
require __DIR__ . '/../modules/gateways/stegopay/lib/WhmcsBridge.php';

use StegoPay\Whmcs\WhmcsBridge;

$s = Manager::schema();
$s->create('tblcurrencies', function ($t) { $t->increments('id'); $t->string('code'); $t->decimal('rate', 10, 5); });
$s->create('tblclients', function ($t) { $t->increments('id'); $t->integer('currency'); });
$s->create('tblinvoices', function ($t) { $t->increments('id'); $t->integer('userid'); $t->string('status'); });
Manager::table('tblcurrencies')->insert([['code' => 'EUR', 'rate' => '1.00000'], ['code' => 'USD', 'rate' => '1.08700']]);
Manager::table('tblclients')->insert([['currency' => 1], ['currency' => 2]]);
Manager::table('tblinvoices')->insert([['userid' => 1, 'status' => 'Unpaid'], ['userid' => 2, 'status' => 'Paid']]);

function eq($a, $b, $m = '') { if ($a !== $b) { echo "FAIL $m: expected " . var_export($b, true) . ' got ' . var_export($a, true) . "\n"; exit(1); } }

$w = new WhmcsBridge('Cryptocurrency');
new WhmcsBridge('Cryptocurrency');   // table creation runs once
eq($w->rate('USD'), '1.087', 'rate');   // SQLite drops trailing zeros; MySQL gives "1.08700": both fine for bcmath
eq($w->rate('GBP'), null, 'missing rate');
eq($w->invoice(1), ['id' => 1, 'userid' => 1, 'status' => 'Unpaid', 'currency' => 'EUR'], 'invoice 1');
eq($w->invoice(2)['currency'], 'USD', 'invoice 2 currency');
eq($w->invoice(99), null, 'no invoice');

eq($w->lastPayment(1), null, 'no payment yet');
$w->savePayment(1, 'pay_a', '10.87', '10.00', 'EUR', 100);
$w->savePayment(1, 'pay_b', '11.96', '11.00', 'EUR', 200);
eq($w->lastPayment(1), ['payment_id' => 'pay_b', 'amount_usd' => '11.96', 'amount' => '11.00', 'currency' => 'EUR', 'created_at' => 200], 'last');

eq($w->claim('pay_b', 1, 300), true, 'first claim');
eq($w->claim('pay_b', 1, 301), false, 'second claim');
$w->unclaim('pay_b');
eq($w->claim('pay_b', 1, 302), true, 'claim after unclaim');
eq($w->claim('pay_zz', 1, 303), true, 'unknown payment claimed once');
eq($w->claim('pay_zz', 1, 304), false, 'unknown payment second claim');
eq($w->lastPayment(1)['payment_id'], 'pay_b', 'claim-only rows are not reused for checkout');

$w->addPayment(1, 'pay_b', '11.00');
$w->addCredit(2, '5.00', 'extra');
$w->log('Success', ['x' => 1]);
eq($GLOBALS['calls'][0], ['addInvoicePayment', 1, 'pay_b', '11.00', '0.00', 'stegopay'], 'addInvoicePayment args');
eq($GLOBALS['calls'][1], ['localAPI', 'AddCredit', ['clientid' => 2, 'amount' => '5.00', 'description' => 'extra']], 'AddCredit args');
eq($GLOBALS['calls'][2], ['logTransaction', 'Cryptocurrency', 'Success'], 'log args');

// The whole Gateway::toUsd with the real rates: EUR default currency, USD at 1.087.
eq(StegoPay\Whmcs\Gateway::toUsd('46.00', 'EUR', $w), '50.00', 'toUsd');
echo "bridge: all passed\n";
