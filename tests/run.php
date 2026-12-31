<?php
/**
 * Tests without WHMCS: a fake Bridge and a fake HTTP transport. Run: php tests/run.php
 */

require __DIR__ . '/../modules/gateways/stegopay/lib/Money.php';
require __DIR__ . '/../modules/gateways/stegopay/lib/Client.php';
require __DIR__ . '/../modules/gateways/stegopay/lib/Bridge.php';
require __DIR__ . '/../modules/gateways/stegopay/lib/Gateway.php';

use StegoPay\Whmcs\{Bridge, Client, Gateway, Money};

final class FakeBridge implements Bridge
{
    public $rates = ['USD' => '1.00000', 'EUR' => '0.92000', 'GBP' => '0.79000'];
    public $invoices = [];
    public $payments = [];   // payment_id => row
    public $paid = [];       // [invoice, payment_id, amount]
    public $credits = [];    // [client, amount, description]
    public $logs = [];
    public $failAdd = false;

    public function rate(string $code): ?string { return $this->rates[$code] ?? null; }
    public function invoice(int $id): ?array { return $this->invoices[$id] ?? null; }
    public function lastPayment(int $invoiceId): ?array
    {
        $last = null;
        foreach ($this->payments as $p) {
            if ($p['invoice_id'] === $invoiceId && $p['amount'] !== null) { $last = $p; }
        }
        return $last;
    }
    public function savePayment(int $i, string $pid, string $usd, string $amt, string $cur, int $now): void
    {
        $this->payments[$pid] = ['invoice_id' => $i, 'payment_id' => $pid, 'amount_usd' => $usd, 'amount' => $amt,
                                 'currency' => $cur, 'created_at' => $now, 'recorded_at' => null];
    }
    public function claim(string $pid, int $invoiceId, int $now): bool
    {
        if (!isset($this->payments[$pid])) {
            $this->payments[$pid] = ['invoice_id' => $invoiceId, 'payment_id' => $pid, 'amount_usd' => null, 'amount' => null,
                                     'currency' => null, 'created_at' => $now, 'recorded_at' => $now];
            return true;
        }
        if ($this->payments[$pid]['recorded_at'] !== null) { return false; }
        $this->payments[$pid]['recorded_at'] = $now;
        return true;
    }
    public function unclaim(string $pid): void { $this->payments[$pid]['recorded_at'] = null; }
    public function addPayment(int $i, string $pid, string $amt): void
    {
        if ($this->failAdd) { throw new RuntimeException('db down'); }
        $this->paid[] = [$i, $pid, $amt];
        $this->invoices[$i]['status'] = 'Paid';
    }
    public function addCredit(int $c, string $amt, string $d): void { $this->credits[] = [$c, $amt, $d]; }
    public function log(string $status, array $data): void { $this->logs[] = [$status, $data]; }
    public function lastLog(): string { return $this->logs ? end($this->logs)[0] : ''; }
}

/** A fake StegoPay API: keeps payments, answers create/get like the engine does. */
final class FakeApi
{
    public $payments = [];
    public $calls = [];
    public $down = false;
    private $n = 0;

    public function __invoke(string $method, string $url, array $headers, $json): array
    {
        $this->calls[] = [$method, $url, $json === null ? null : json_decode($json, true)];
        if ($this->down) { return [502, 'bad gateway']; }
        if (!in_array('Authorization: Bearer stego_test_k', $headers, true)
            && !in_array('Authorization: Bearer stego_live_k', $headers, true)) {
            return [401, '{"detail":"bad key"}'];
        }
        if ($method === 'POST' && substr($url, -12) === '/v1/payments') {
            $b = json_decode($json, true);
            if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $b['amount_usd'])) { return [400, '{"error":"amount_usd"}']; }
            $id = 'pay_' . str_pad((string) ++$this->n, 6, '0', STR_PAD_LEFT);
            $this->payments[$id] = ['payment_id' => $id, 'status' => 'open', 'amount_usd' => $b['amount_usd'],
                                    'metadata' => $b['metadata'] ?? null, 'checkout_url' => 'https://pay.example/checkout/' . $id,
                                    'asset' => null, 'amount' => null, 'received' => '0'];
            return [200, json_encode($this->payments[$id])];
        }
        if ($method === 'GET' && preg_match('#/v1/payments/(pay_\w+)$#', $url, $m)) {
            return isset($this->payments[$m[1]]) ? [200, json_encode($this->payments[$m[1]])] : [404, '{"detail":"no such payment"}'];
        }
        return [404, '{"detail":"?"}'];
    }
}

$params = ['testMode' => 'on', 'testApiKey' => 'stego_test_k', 'testWebhookSecret' => 'whsec_test',
           'liveApiKey' => 'stego_live_k', 'liveWebhookSecret' => 'whsec_live', 'acceptLate' => 'on'];
const NOW = 1798700000;

function setup(array $over = []): array
{
    global $params;
    $p = array_merge($params, $over);
    $w = new FakeBridge();
    $w->invoices[42] = ['id' => 42, 'userid' => 7, 'status' => 'Unpaid', 'currency' => 'EUR'];
    $w->invoices[43] = ['id' => 43, 'userid' => 7, 'status' => 'Unpaid', 'currency' => 'USD'];
    $fake = new FakeApi();
    $s = Gateway::settings($p);
    return [$p, $s, $w, $fake, new Client($s['api'], $s['key'], $fake)];
}

/** The pay button's fields, as the browser would post them. */
function buttonPost(array $p, int $invoice, string $amount, string $cur): array
{
    $html = Gateway::button($p + ['invoiceid' => $invoice, 'amount' => $amount, 'currency' => $cur,
                                   'returnurl' => 'https://billing.example/viewinvoice.php?id=' . $invoice, 'langpaynow' => 'Pay Now'],
                            'https://billing.example/modules/gateways/callback/stegopay.php');
    preg_match_all('/name="([^"]+)" value="([^"]*)"/', $html, $m, PREG_SET_ORDER);
    $post = [];
    foreach ($m as $x) { $post[$x[1]] = html_entity_decode($x[2], ENT_QUOTES); }
    return $post;
}

function signed(array $event, string $secret, int $ts = NOW): array
{
    $raw = json_encode($event);
    return [$raw, (string) $ts, hash_hmac('sha256', $ts . '.' . $raw, $secret)];
}

function paidEvent(string $pid, string $type = 'payment.paid'): array
{
    return ['event_id' => 'e1', 'type' => $type, 'created_at' => 'x', 'data' => ['payment_id' => $pid, 'status' => 'paid']];
}

$tests = [];
$t = function (string $name, callable $f) use (&$tests) { $tests[$name] = $f; };
function ok($cond, string $msg = '') { if (!$cond) { throw new Exception('assert failed ' . $msg); } }
function eq($a, $b, string $msg = '') { if ($a !== $b) { throw new Exception("expected " . var_export($b, true) . ", got " . var_export($a, true) . " $msg"); } }
function throwsMsg(callable $f): string { try { $f(); } catch (RuntimeException $e) { return $e->getMessage(); } throw new Exception('did not throw'); }

// ---------------------------------------------------------------- money

$t('money rounds half up and refuses junk', function () {
    eq(Money::norm('12.345'), '12.35');
    eq(Money::norm('12.344'), '12.34');
    eq(Money::norm('7'), '7.00');
    foreach (['-1', '1e3', '', 'abc', '1,00', ' 1. '] as $bad) {
        try { Money::norm($bad); throw new Exception("accepted $bad"); } catch (InvalidArgumentException $e) {}
    }
});

$t('EUR is converted to USD with the WHMCS rates', function () {
    [, , $w] = setup();
    eq(Gateway::toUsd('92.00', 'EUR', $w), '100.00');      // EUR rate 0.92 vs USD 1.00
    $w->rates = ['EUR' => '1.00000', 'USD' => '1.08700'];   // EUR is the WHMCS default currency
    eq(Gateway::toUsd('10.00', 'EUR', $w), '10.87');
    eq(Gateway::toUsd('19.99', 'USD', $w), '19.99');
});

$t('no USD currency in WHMCS: refused with a setup note', function () {
    [, , $w] = setup();
    unset($w->rates['USD']);
    throwsMsg(function () use ($w) { Gateway::toUsd('10.00', 'EUR', $w); });
    eq($w->lastLog(), 'Setup error');
});

// ---------------------------------------------------------------- pay button

$t('button escapes everything; with "Powered by" off it names no payment company', function () use ($params) {
    $html = Gateway::button(['poweredBy' => ''] + $params + ['invoiceid' => 42, 'amount' => '10', 'currency' => 'EUR',
                                       'returnurl' => 'https://x/"><script>', 'langpaynow' => '<b>Pay</b>'], 'https://x/cb.php');
    ok(stripos($html, 'stego') === false, 'brand visible');
    ok(strpos($html, '<script>') === false && strpos($html, '<b>') === false, 'not escaped');
});

$t('button: the small "Powered by StegoPay" line under it, on by default (also when never saved)', function () use ($params) {
    $line = Gateway::poweredBy(['powered_by' => true]);
    foreach ([[], ['poweredBy' => 'on']] as $extra) {
        $html = Gateway::button($extra + $params + ['invoiceid' => 42, 'amount' => '10', 'currency' => 'EUR', 'returnurl' => 'https://x'], 'https://x/cb.php');
        eq(substr($html, -strlen($line)), $line);
        ok(strpos($html, '</form>' . $line) !== false, 'after the form');
    }
    $html = Gateway::button(['poweredBy' => ''] + $params + ['invoiceid' => 42, 'amount' => '10', 'currency' => 'EUR', 'returnurl' => 'https://x'], 'https://x/cb.php');
    ok(strpos($html, 'Powered by') === false, 'switched off');
});

$t('button without keys says it is not set up', function () use ($params) {
    $html = Gateway::button(['testMode' => 'on'] + ['invoiceid' => 1, 'amount' => '1', 'currency' => 'USD'], 'https://x');
    ok(strpos($html, 'not set up') !== false);
});

$t('pay: EUR invoice becomes a USD payment with the invoice in metadata', function () {
    [$p, $s, $w, $api, $c] = setup();
    $url = Gateway::startPayment(buttonPost($p, 42, '46.00', 'EUR'), $s, $c, $w, NOW);
    eq($url, 'https://pay.example/checkout/pay_000001');
    $body = $api->calls[0][2];
    eq($body['amount_usd'], '50.00');
    eq($body['metadata'], ['whmcs_invoice_id' => 42, 'amount' => '46.00', 'currency' => 'EUR']);
    eq($body['description'], 'Invoice #42');
    eq($body['success_url'], 'https://billing.example/viewinvoice.php?id=42');
});

$t('pay: tampered amount, invoice or currency is refused before any API call', function () {
    [$p, $s, $w, $api, $c] = setup();
    foreach (['amount' => '0.01', 'invoiceid' => '43', 'currency' => 'USD', 'returnurl' => 'https://evil', 'sig' => 'x'] as $k => $v) {
        $post = buttonPost($p, 42, '46.00', 'EUR');
        $post[$k] = $v;
        throwsMsg(function () use ($post, $s, $c, $w) { Gateway::startPayment($post, $s, $c, $w, NOW); });
    }
    eq(count($api->calls), 0);
});

$t('pay: a button signed with the other mode\'s secret is refused', function () {
    [$p, , $w, $api] = setup();
    $live = Gateway::settings($p, false);
    $post = buttonPost($p, 42, '46.00', 'EUR');   // signed in test mode
    throwsMsg(function () use ($post, $live, $api, $w) { Gateway::startPayment($post, $live, new Client($live['api'], $live['key'], $api), $w, NOW); });
});

$t('pay: paid or cancelled invoices get no new payment', function () {
    [$p, $s, $w, $api, $c] = setup();
    foreach (['Paid', 'Cancelled', 'Refunded'] as $st) {
        $w->invoices[42]['status'] = $st;
        throwsMsg(function () use ($p, $s, $c, $w) { Gateway::startPayment(buttonPost($p, 42, '46.00', 'EUR'), $s, $c, $w, NOW); });
    }
    eq(count($api->calls), 0);
});

$t('pay: "Convert To For Processing" (currency mismatch) is refused and logged', function () {
    [$p, $s, $w, $api, $c] = setup();
    throwsMsg(function () use ($p, $s, $c, $w) { Gateway::startPayment(buttonPost($p, 42, '50.00', 'USD'), $s, $c, $w, NOW); });
    eq($w->lastLog(), 'Setup error');
    eq(count($api->calls), 0);
});

$t('pay: under $0.50 refused', function () {
    [$p, $s, $w, , $c] = setup();
    throwsMsg(function () use ($p, $s, $c, $w) { Gateway::startPayment(buttonPost($p, 43, '0.49', 'USD'), $s, $c, $w, NOW); });
});

$t('pay: clicking again reuses the open payment; a new amount or an expired one starts a new one', function () {
    [$p, $s, $w, $api, $c] = setup();
    $a = Gateway::startPayment(buttonPost($p, 43, '10.00', 'USD'), $s, $c, $w, NOW);
    $b = Gateway::startPayment(buttonPost($p, 43, '10.00', 'USD'), $s, $c, $w, NOW + 60);
    eq($a, $b);
    $api->payments['pay_000001']['status'] = 'expired';
    $d = Gateway::startPayment(buttonPost($p, 43, '10.00', 'USD'), $s, $c, $w, NOW + 120);
    ok($d !== $a, 'expired reused');
    $e = Gateway::startPayment(buttonPost($p, 43, '12.00', 'USD'), $s, $c, $w, NOW + 180);
    ok($e !== $d, 'new amount reused');
    $f = Gateway::startPayment(buttonPost($p, 43, '12.00', 'USD'), $s, $c, $w, NOW + 180 + 21 * 3600);
    ok($f !== $e, 'old link reused');
});

$t('pay: API down gives a customer-safe message and a log line, no key in it', function () {
    [$p, $s, $w, $api, $c] = setup();
    $api->down = true;
    $msg = throwsMsg(function () use ($p, $s, $c, $w) { Gateway::startPayment(buttonPost($p, 43, '10.00', 'USD'), $s, $c, $w, NOW); });
    ok(strpos($msg, 'unavailable') !== false);
    ok(strpos(json_encode($w->logs), 'stego_test_k') === false, 'key logged');
});

// ---------------------------------------------------------------- webhooks

function payAndEvent(string $status = 'paid'): array
{
    [$p, $s, $w, $api, $c] = setup();
    Gateway::startPayment(buttonPost($p, 42, '46.00', 'EUR'), $s, $c, $w, NOW);
    $api->payments['pay_000001'] = array_merge($api->payments['pay_000001'],
        ['status' => $status, 'asset' => 'USDT-TRON', 'amount' => '50000000', 'received' => '50000000']);
    return [$p, $s, $w, $api, $c];
}

$t('webhook: paid marks the invoice paid once, in the invoice currency', function () {
    [$p, $s, $w, $api, $c] = payAndEvent();
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001'), 'whsec_test');
    eq(Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'ok']);
    eq($w->paid, [[42, 'pay_000001', '46.00']]);
    eq(Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW + 5), [200, 'already recorded']);   // retry
    eq(count($w->paid), 1);
    eq($w->credits, []);
});

$t('webhook: bad, stale, missing or other-secret signatures are refused', function () {
    [$p, $s, $w, $api, $c] = payAndEvent();
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001'), 'whsec_test');
    eq(Gateway::webhook($raw . ' ', $ts, $sig, $s, $c, $w, NOW)[0], 401);
    eq(Gateway::webhook($raw, $ts, strrev($sig), $s, $c, $w, NOW)[0], 401);
    eq(Gateway::webhook($raw, $ts, null, $s, $c, $w, NOW)[0], 401);
    eq(Gateway::webhook($raw, null, $sig, $s, $c, $w, NOW)[0], 401);
    eq(Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW + 301)[0], 401);
    eq(Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW - 301)[0], 401);
    [$raw2, $ts2, $sig2] = signed(paidEvent('pay_000001'), 'whsec_live');
    eq(Gateway::webhook($raw2, $ts2, $sig2, $s, $c, $w, NOW)[0], 401);
    eq(Gateway::webhook($raw, $ts, $sig, ['secret' => ''] + $s, $c, $w, NOW)[0], 401);
    eq($w->paid, []);
});

$t('webhook: the mode is chosen by which secret signed it', function () {
    [$p] = setup();
    [$raw, $ts, $sig] = signed(paidEvent('pay_1'), 'whsec_live');
    eq(Gateway::webhookMode($p, $raw, $ts, $sig, NOW)['key'], 'stego_live_k');
    [$raw, $ts, $sig] = signed(paidEvent('pay_1'), 'whsec_test');
    eq(Gateway::webhookMode($p, $raw, $ts, $sig, NOW)['key'], 'stego_test_k');
    [$raw, $ts, $sig] = signed(paidEvent('pay_1'), 'nope');
    eq(Gateway::webhookMode($p, $raw, $ts, $sig, NOW), null);
});

$t('webhook: a signed "paid" event is not trusted if the API says otherwise', function () {
    [$p, $s, $w, $api, $c] = payAndEvent('pending');
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001'), 'whsec_test');
    eq(Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'ignored']);
    eq($w->paid, []);
});

$t('webhook: event data is ignored; amount and invoice come from the API copy', function () {
    [$p, $s, $w, $api, $c] = payAndEvent();
    $ev = paidEvent('pay_000001');
    $ev['data']['metadata'] = ['whmcs_invoice_id' => 43, 'amount' => '9999.00', 'currency' => 'USD'];
    [$raw, $ts, $sig] = signed($ev, 'whsec_test');
    Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW);
    eq($w->paid, [[42, 'pay_000001', '46.00']]);
});

$t('webhook: unknown payment or API down -> retry later, nothing recorded', function () {
    [$p, $s, $w, $api, $c] = payAndEvent();
    [$raw, $ts, $sig] = signed(paidEvent('pay_999999'), 'whsec_test');
    eq(Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW)[0], 503);
    $api->down = true;
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001'), 'whsec_test');
    eq(Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW)[0], 503);
    eq($w->paid, []);
});

$t('webhook: payments not made by this module are ignored', function () {
    [$p, $s, $w, $api, $c] = payAndEvent();
    $api->payments['pay_000001']['metadata'] = ['cart' => 'abc'];
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001'), 'whsec_test');
    eq(Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'ignored']);
    eq($w->paid, []);
});

$t('webhook: paid twice -> second goes to account credit, once', function () {
    [$p, $s, $w, $api, $c] = payAndEvent();
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001'), 'whsec_test');
    Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW);
    // a second checkout for the same invoice, also paid
    $api->payments['pay_000002'] = ['payment_id' => 'pay_000002', 'status' => 'paid', 'amount_usd' => '50.00',
                                    'metadata' => ['whmcs_invoice_id' => 42, 'amount' => '46.00', 'currency' => 'EUR']];
    [$raw, $ts, $sig] = signed(paidEvent('pay_000002'), 'whsec_test');
    eq(Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'ok']);
    eq(Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'already recorded']);
    eq(count($w->paid), 1);
    eq(count($w->credits), 1);
    eq([$w->credits[0][0], $w->credits[0][1]], [7, '46.00']);
});

$t('webhook: late payment applied by default, held when the setting is off', function () {
    [$p, $s, $w, $api, $c] = payAndEvent('paid_late');
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001', 'payment.paid_late'), 'whsec_test');
    eq(Gateway::webhook($raw, $ts, $sig, ['accept_late' => false] + $s, $c, $w, NOW), [200, 'held for review']);
    eq($w->paid, []);
    eq($w->lastLog(), 'Late - review');
    eq(Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'ok']);
    eq(count($w->paid), 1);
});

$t('webhook: underpaid, expired and confirming are only logged', function () {
    [$p, $s, $w, $api, $c] = payAndEvent('underpaid');
    foreach (['payment.underpaid' => 'Underpaid', 'payment.expired' => 'Expired', 'payment.confirming' => 'Confirming'] as $type => $log) {
        [$raw, $ts, $sig] = signed(['event_id' => 'x', 'type' => $type, 'data' => ['payment_id' => 'pay_000001', 'received' => '1']], 'whsec_test');
        eq(Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'noted']);
        eq($w->lastLog(), $log);
    }
    [$raw, $ts, $sig] = signed(['event_id' => 'x', 'type' => 'deposit.confirmed', 'data' => []], 'whsec_test');
    eq(Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'ignored']);
    eq($w->paid, []);
});

$t('webhook: recording fails -> 500 and the claim is released for the retry', function () {
    [$p, $s, $w, $api, $c] = payAndEvent();
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001'), 'whsec_test');
    $w->failAdd = true;
    eq(Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW)[0], 500);
    $w->failAdd = false;
    eq(Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'ok']);
    eq(count($w->paid), 1);
});

$t('webhook: invoice currency changed since the payment started -> held, not recorded', function () {
    [$p, $s, $w, $api, $c] = payAndEvent();
    $w->invoices[42]['currency'] = 'GBP';
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001'), 'whsec_test');
    eq(Gateway::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'needs review']);
    eq($w->paid, []);
});

$t('webhook: junk bodies', function () {
    [$p, $s, $w, $api, $c] = setup();
    foreach (['', 'null', '[]', '{"type":1}', '{"type":"payment.paid"}'] as $raw) {
        $ts = (string) NOW;
        eq(Gateway::webhook($raw, $ts, hash_hmac('sha256', $ts . '.' . $raw, 'whsec_test'), $s, $c, $w, NOW)[0], 400, $raw);
    }
});

$t('settings: API base must be https; default is the public API', function () {
    eq(Gateway::settings(['apiBase' => 'http://evil'])['api'], Gateway::DEFAULT_API);
    eq(Gateway::settings(['apiBase' => 'https://api.example.com'])['api'], 'https://api.example.com');
    eq(Gateway::settings(['apiBase' => 'https://x.com/@evil'])['api'], Gateway::DEFAULT_API);
});

$failed = 0;
$t('powered-by line: on by default (also for installs from before the setting), off when switched off', function () {
    $on = Gateway::poweredBy(Gateway::settings([]));
    eq((bool) preg_match('#^<p class="crypto-powered-by" style="[^"<>]*">Powered by <a href="https://stegopay\.com" target="_blank" rel="noopener" style="[^"<>]*">StegoPay</a></p>$#', $on), true, $on);
    foreach (['on', 'yes', '1'] as $v) {
        eq(Gateway::poweredBy(Gateway::settings(['poweredBy' => $v] + [])), $on, var_export($v, true));
    }
    foreach (['', 'off', '0', 'no'] as $v) {
        eq(Gateway::poweredBy(Gateway::settings(['poweredBy' => $v] + [])), '', var_export($v, true));
    }
});

foreach ($tests as $name => $f) {
    try {
        $f();
        echo "ok   $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL $name: " . $e->getMessage() . "\n";
    }
}
echo count($tests) - $failed . " passed, $failed failed\n";
exit($failed ? 1 : 0);
