<?php
/**
 * Everything the module needs from WHMCS, behind one interface so the logic can be tested without WHMCS.
 */

namespace StegoPay\Whmcs;

interface Bridge
{
    /** Exchange rate of a currency code relative to the WHMCS default currency, or null if WHMCS doesn't have it. */
    public function rate(string $code): ?string;

    /** ['id', 'userid', 'status', 'currency' (code)] or null. */
    public function invoice(int $id): ?array;

    /** The newest payment this module made for the invoice: ['payment_id', 'amount_usd', 'amount', 'currency', 'created_at' (unix)] or null. */
    public function lastPayment(int $invoiceId): ?array;

    public function savePayment(int $invoiceId, string $paymentId, string $amountUsd, string $amount, string $currency, int $now): void;

    /** Atomically mark a payment as recorded in WHMCS. True only for the one caller that gets to record it. */
    public function claim(string $paymentId, int $invoiceId, int $now): bool;

    /** Undo claim() when recording failed, so a retried webhook can try again. */
    public function unclaim(string $paymentId): void;

    public function addPayment(int $invoiceId, string $paymentId, string $amount): void;

    public function addCredit(int $clientId, string $amount, string $description): void;

    public function log(string $status, array $data): void;
}
