<?php
/**
 * Bridge backed by WHMCS: its database (Capsule) and its gateway functions.
 */

namespace StegoPay\Whmcs;

use WHMCS\Database\Capsule;

final class WhmcsBridge implements Bridge
{
    const TABLE = 'mod_stegopay_payments';

    /** @var string */
    private $gatewayName;

    public function __construct(string $gatewayName)
    {
        $this->gatewayName = $gatewayName;
        self::ensureTable();
    }

    public static function ensureTable(): void
    {
        $schema = Capsule::schema();
        if ($schema->hasTable(self::TABLE)) {
            return;
        }
        $schema->create(self::TABLE, function ($t) {
            $t->increments('id');
            $t->integer('invoice_id')->unsigned()->index();
            $t->string('payment_id', 64)->unique();
            $t->decimal('amount_usd', 16, 2)->nullable();
            $t->decimal('amount', 16, 2)->nullable();
            $t->string('currency', 3)->nullable();
            $t->integer('created_at')->unsigned()->default(0);
            $t->integer('recorded_at')->unsigned()->nullable();
        });
    }

    public function rate(string $code): ?string
    {
        $r = Capsule::table('tblcurrencies')->where('code', $code)->value('rate');
        return $r === null ? null : (string) $r;
    }

    public function invoice(int $id): ?array
    {
        $row = Capsule::table('tblinvoices')
            ->join('tblclients', 'tblclients.id', '=', 'tblinvoices.userid')
            ->join('tblcurrencies', 'tblcurrencies.id', '=', 'tblclients.currency')
            ->where('tblinvoices.id', $id)
            ->first(['tblinvoices.id', 'tblinvoices.userid', 'tblinvoices.status', 'tblcurrencies.code']);
        if (!$row) {
            return null;
        }
        return ['id' => (int) $row->id, 'userid' => (int) $row->userid, 'status' => (string) $row->status,
                'currency' => strtoupper((string) $row->code)];
    }

    public function lastPayment(int $invoiceId): ?array
    {
        $row = Capsule::table(self::TABLE)->where('invoice_id', $invoiceId)->whereNotNull('amount')->orderBy('id', 'desc')->first();
        if (!$row) {
            return null;
        }
        return ['payment_id' => (string) $row->payment_id, 'amount_usd' => Money::norm($row->amount_usd),
                'amount' => Money::norm($row->amount), 'currency' => (string) $row->currency,
                'created_at' => (int) $row->created_at];
    }

    public function savePayment(int $invoiceId, string $paymentId, string $amountUsd, string $amount, string $currency, int $now): void
    {
        Capsule::table(self::TABLE)->insert(['invoice_id' => $invoiceId, 'payment_id' => $paymentId, 'amount_usd' => $amountUsd,
                                             'amount' => $amount, 'currency' => $currency, 'created_at' => $now]);
    }

    public function claim(string $paymentId, int $invoiceId, int $now): bool
    {
        $n = Capsule::table(self::TABLE)->where('payment_id', $paymentId)->whereNull('recorded_at')->update(['recorded_at' => $now]);
        if ($n === 1) {
            return true;
        }
        if (Capsule::table(self::TABLE)->where('payment_id', $paymentId)->exists()) {
            return false;   // already recorded
        }
        try {   // a payment this install didn't save (e.g. lost row): the unique key lets only one caller in
            Capsule::table(self::TABLE)->insert(['invoice_id' => $invoiceId, 'payment_id' => $paymentId, 'created_at' => $now,
                                                 'recorded_at' => $now]);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function unclaim(string $paymentId): void
    {
        Capsule::table(self::TABLE)->where('payment_id', $paymentId)->update(['recorded_at' => null]);
    }

    public function addPayment(int $invoiceId, string $paymentId, string $amount): void
    {
        if (!addInvoicePayment($invoiceId, $paymentId, $amount, '0.00', Gateway::MODULE)) {
            throw new \RuntimeException('addInvoicePayment refused');
        }
    }

    public function addCredit(int $clientId, string $amount, string $description): void
    {
        $r = localAPI('AddCredit', ['clientid' => $clientId, 'amount' => $amount, 'description' => $description]);
        if (($r['result'] ?? '') !== 'success') {
            throw new \RuntimeException('AddCredit: ' . ($r['message'] ?? 'failed'));
        }
    }

    public function log(string $status, array $data): void
    {
        logTransaction($this->gatewayName, $data, $status);
    }
}
