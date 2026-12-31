<?php
/**
 * The module's logic, free of WHMCS globals (they live in WhmcsBridge), so it can be tested on its own.
 *
 * Flow: the invoice's pay button posts a signed form to the callback file, which creates (or reuses) a
 * hosted-checkout payment priced in USD and redirects there. Webhooks come back to the same file; a paid
 * payment is re-read through the API before the invoice is marked paid, and each payment is recorded once.
 */

namespace StegoPay\Whmcs;

final class Gateway
{
    const VERSION = '0.2.0';
    const POWERED_BY_URL = 'https://stegopay.com';
    const MODULE = 'stegopay';
    const DEFAULT_API = 'https://api.stegopay.com';
    const MIN_USD = '0.50';
    const REUSE_SECONDS = 20 * 3600;   // payment links last 24 h; start a new one well before that
    const SIG_MAX_AGE = 300;

    /** The settings for the active mode, from the gateway's configuration params. */
    public static function settings(array $params, ?bool $test = null): array
    {
        if ($test === null) {
            $test = in_array(strtolower((string) ($params['testMode'] ?? '')), ['on', 'yes', '1', 'true'], true);
        }
        $late = strtolower((string) ($params['acceptLate'] ?? 'on'));
        $base = trim((string) ($params['apiBase'] ?? ''));
        return [
            'test' => $test,
            'key' => trim((string) ($test ? ($params['testApiKey'] ?? '') : ($params['liveApiKey'] ?? ''))),
            'secret' => trim((string) ($test ? ($params['testWebhookSecret'] ?? '') : ($params['liveWebhookSecret'] ?? ''))),
            'accept_late' => in_array($late, ['on', 'yes', '1', 'true'], true),
            // on unless the merchant switched it off (a yes/no field saved unticked is '')
            'powered_by' => in_array(strtolower((string) ($params['poweredBy'] ?? 'on')), ['on', 'yes', '1', 'true'], true),
            'api' => self::apiBase($base),
        ];
    }

    /**
     * The small, muted "Powered by StegoPay" line shown under the payment option at checkout, or '' when the merchant
     * switched it off. Fixed HTML: nothing in it comes from the shop or the buyer.
     */
    public static function poweredBy(array $s): string
    {
        if (empty($s['powered_by'])) {
            return '';
        }
        return '<p class="crypto-powered-by" style="margin:4px 0 0;font-size:12px;line-height:1.4;opacity:.7">Powered by '
            . '<a href="' . self::POWERED_BY_URL . '" target="_blank" rel="noopener" style="color:inherit;text-decoration:underline">StegoPay</a></p>';
    }

    private static function apiBase(string $base): string
    {
        if (preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $base)) {
            return $base;
        }
        // Local tests only: plain http to this machine, when the server's environment allows it.
        if (getenv('STEGOPAY_WHMCS_ALLOW_LOCAL_HTTP') === '1' && preg_match('#^http://127\.0\.0\.1:\d+$#', $base)) {
            return $base;
        }
        return self::DEFAULT_API;
    }

    // ------------------------------------------------------------------ pay button

    private static function buttonSig(string $secret, array $f): string
    {
        return hash_hmac('sha256', implode('|', ['pay', $f['invoiceid'], $f['amount'], $f['currency'], $f['returnurl']]),
                         'whmcs-pay-button:' . $secret);
    }

    /** The invoice page's pay button. It names no payment company: customers only see the merchant. */
    public static function button(array $params, string $actionUrl): string
    {
        $s = self::settings($params);
        if ($s['key'] === '' || $s['secret'] === '') {
            return '<p>This payment method is not set up yet.</p>';
        }
        $f = [
            'invoiceid' => (string) (int) $params['invoiceid'],
            'amount' => Money::norm($params['amount']),
            'currency' => strtoupper((string) $params['currency']),
            'returnurl' => (string) ($params['returnurl'] ?? ''),
        ];
        $f['sig'] = self::buttonSig($s['secret'], $f);
        $h = function ($v) {
            return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        };
        $out = '<form method="post" action="' . $h($actionUrl) . '"><input type="hidden" name="action" value="pay">';
        foreach ($f as $k => $v) {
            $out .= '<input type="hidden" name="' . $h($k) . '" value="' . $h($v) . '">';
        }
        return $out . '<button type="submit" class="btn btn-primary">' . $h($params['langpaynow'] ?? 'Pay now') . '</button></form>'
            . self::poweredBy($s);   // the small "Powered by StegoPay" line (fixed HTML), or '' when switched off
    }

    /** The pay button's POST: returns the checkout URL to redirect to. Throws \RuntimeException with a customer-safe message. */
    public static function startPayment(array $post, array $s, Client $api, Bridge $w, int $now): string
    {
        $f = [
            'invoiceid' => (string) ($post['invoiceid'] ?? ''),
            'amount' => (string) ($post['amount'] ?? ''),
            'currency' => (string) ($post['currency'] ?? ''),
            'returnurl' => (string) ($post['returnurl'] ?? ''),
        ];
        if (!hash_equals(self::buttonSig($s['secret'], $f), (string) ($post['sig'] ?? ''))
            || !preg_match('/^[1-9]\d{0,9}$/', $f['invoiceid']) || !preg_match('/^[A-Z]{3}$/', $f['currency'])) {
            throw new \RuntimeException('This payment link is not valid. Please go back to the invoice and try again.');
        }
        $invoiceId = (int) $f['invoiceid'];
        $amount = Money::norm($f['amount']);
        $inv = $w->invoice($invoiceId);
        if (!$inv) {
            throw new \RuntimeException('Invoice not found.');
        }
        if ($inv['status'] !== 'Unpaid') {
            throw new \RuntimeException('This invoice is not awaiting payment.');
        }
        if ($inv['currency'] !== $f['currency']) {
            // "Convert To For Processing" changed the currency: this module converts by itself, so it must be off.
            $w->log('Setup error', ['problem' => 'invoice is in ' . $inv['currency'] . ' but the pay button got ' . $f['currency']
                . '. Set "Convert To For Processing" to None for this gateway.', 'invoice' => $invoiceId]);
            throw new \RuntimeException('This payment method is not available for this invoice. Please contact us.');
        }
        $usd = self::toUsd($amount, $f['currency'], $w);
        if (Money::cmp($usd, self::MIN_USD) < 0) {
            throw new \RuntimeException('This amount is too small to pay in crypto.');
        }

        $last = $w->lastPayment($invoiceId);
        if ($last && $last['amount_usd'] === $usd && $last['amount'] === $amount && $last['currency'] === $f['currency']
            && $now - (int) $last['created_at'] < self::REUSE_SECONDS) {
            try {
                $p = $api->getPayment($last['payment_id']);
                if (in_array($p['status'] ?? '', ['open', 'pending', 'confirming', 'underpaid_pending'], true)) {
                    return (string) $p['checkout_url'];
                }
            } catch (ApiError $e) {
                // fall through and start a new payment
            }
        }

        $body = [
            'amount_usd' => $usd,
            'description' => 'Invoice #' . $invoiceId,
            'metadata' => ['whmcs_invoice_id' => $invoiceId, 'amount' => $amount, 'currency' => $f['currency']],
        ];
        if (preg_match('#^https?://#i', $f['returnurl'])) {
            $body['success_url'] = $f['returnurl'];
            $body['cancel_url'] = $f['returnurl'];
        }
        try {
            $p = $api->createPayment($body);
        } catch (ApiError $e) {
            $w->log('Error', ['problem' => 'could not create the payment', 'error' => $e->getMessage(), 'invoice' => $invoiceId]);
            throw new \RuntimeException('Crypto payments are unavailable right now. Please try again in a few minutes.');
        }
        $w->savePayment($invoiceId, (string) $p['payment_id'], $usd, $amount, $f['currency'], $now);
        return (string) $p['checkout_url'];
    }

    /** Invoice amount -> USD, with the exchange rates set in WHMCS (Setup > Payments > Currencies). */
    public static function toUsd(string $amount, string $currency, Bridge $w): string
    {
        if ($currency === 'USD') {
            return $amount;
        }
        $from = $w->rate($currency);
        $usd = $w->rate('USD');
        if ($from === null || $usd === null) {
            $w->log('Setup error', ['problem' => 'add USD as a currency in WHMCS (Setup > Payments > Currencies) '
                . 'so ' . $currency . ' invoices can be converted to US dollars']);
            throw new \RuntimeException('This payment method is not available for this invoice. Please contact us.');
        }
        return Money::convert($amount, $from, $usd);
    }

    // ------------------------------------------------------------------ webhooks

    public static function verify(string $raw, ?string $ts, ?string $sig, string $secret, int $now): bool
    {
        return $secret !== '' && $ts !== null && $sig !== null && preg_match('/^\d{1,12}$/', $ts)
            && abs($now - (int) $ts) <= self::SIG_MAX_AGE
            && hash_equals(hash_hmac('sha256', $ts . '.' . $raw, $secret), strtolower(trim($sig)));
    }

    /** Settings of the mode (live or test) whose webhook secret signed this request, or null. */
    public static function webhookMode(array $params, string $raw, ?string $ts, ?string $sig, int $now): ?array
    {
        foreach ([false, true] as $test) {
            $s = self::settings($params, $test);
            if (self::verify($raw, $ts, $sig, $s['secret'], $now)) {
                return $s;
            }
        }
        return null;
    }

    /** Returns [http status, short text]. */
    public static function webhook(string $raw, ?string $ts, ?string $sig, array $s, Client $api, Bridge $w, int $now): array
    {
        if (!self::verify($raw, $ts, $sig, $s['secret'], $now)) {
            return [401, 'bad signature'];
        }
        $ev = json_decode($raw, true);
        if (!is_array($ev) || !is_string($ev['type'] ?? null) || !is_array($ev['data'] ?? null)) {
            return [400, 'bad body'];
        }
        $type = $ev['type'];
        if (strpos($type, 'payment.') !== 0) {
            return [200, 'ignored'];
        }
        $pid = (string) ($ev['data']['payment_id'] ?? '');
        if (!in_array($type, ['payment.paid', 'payment.paid_late'], true)) {
            $w->log(ucfirst(substr($type, 8)), self::summary($ev['data']));
            return [200, 'noted'];
        }

        // Don't trust the webhook's copy: read the payment back with our own key.
        try {
            $p = $api->getPayment($pid);
        } catch (ApiError $e) {
            return [503, 'could not confirm the payment'];   // retried later
        }
        $status = $p['status'] ?? '';
        $meta = is_array($p['metadata'] ?? null) ? $p['metadata'] : [];
        $invoiceId = (int) ($meta['whmcs_invoice_id'] ?? 0);
        if (!in_array($status, ['paid', 'paid_late'], true) || $invoiceId <= 0
            || !is_string($meta['amount'] ?? null) || !is_string($meta['currency'] ?? null)) {
            $w->log('Ignored', ['problem' => 'not a paid payment from this module'] + self::summary($p));
            return [200, 'ignored'];
        }
        if ($status === 'paid_late' && !$s['accept_late']) {
            $w->log('Late - review', ['problem' => 'paid in full after the price quote ran out; not applied (setting). '
                . 'Check the amount and add the payment by hand if it is right.', 'invoice' => $invoiceId] + self::summary($p));
            return [200, 'held for review'];
        }
        $amount = Money::norm($meta['amount']);
        $inv = $w->invoice($invoiceId);
        if (!$inv) {
            $w->log('Error', ['problem' => 'invoice not found', 'invoice' => $invoiceId] + self::summary($p));
            return [200, 'invoice not found'];
        }
        if ($inv['currency'] !== $meta['currency']) {
            $w->log('Error', ['problem' => 'the invoice\'s currency changed since the payment started; add the payment by hand',
                              'invoice' => $invoiceId] + self::summary($p));
            return [200, 'needs review'];
        }
        if (!$w->claim($pid, $invoiceId, $now)) {
            return [200, 'already recorded'];
        }
        try {
            if ($inv['status'] === 'Unpaid') {
                $w->addPayment($invoiceId, $pid, $amount);
                $w->log('Success', ['invoice' => $invoiceId, 'amount' => $amount . ' ' . $meta['currency']] + self::summary($p));
            } else {
                // Paid twice (two checkouts), or the invoice was cancelled: keep the money as account credit.
                $w->addCredit((int) $inv['userid'], $amount,
                              'Crypto payment ' . $pid . ' for invoice #' . $invoiceId . ', which was already ' . $inv['status']);
                $w->log('Credited', ['invoice' => $invoiceId, 'invoice_status' => $inv['status'],
                                     'amount' => $amount . ' ' . $meta['currency']] + self::summary($p));
            }
        } catch (\Throwable $e) {
            $w->unclaim($pid);
            $w->log('Error', ['problem' => 'could not record the payment: ' . $e->getMessage(), 'invoice' => $invoiceId]);
            return [500, 'could not record'];
        }
        return [200, 'ok'];
    }

    private static function summary(array $d): array
    {
        $out = [];
        foreach (['payment_id', 'status', 'amount_usd', 'asset', 'amount', 'received', 'overpaid'] as $k) {
            if (isset($d[$k]) && is_scalar($d[$k])) {
                $out[$k] = (string) $d[$k];
            }
        }
        return $out;
    }
}
