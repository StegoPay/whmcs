<?php
use WHMCS\Database\Capsule;
function addInvoicePayment($invoiceId, $transId, $amount, $fee, $gateway)
{
    Capsule::table('tblaccounts')->insert(['invoiceid' => $invoiceId, 'transid' => $transId, 'amountin' => $amount,
                                           'fees' => $fee, 'gateway' => $gateway]);
    Capsule::table('tblinvoices')->where('id', $invoiceId)->update(['status' => 'Paid']);
    return true;
}
function localAPI($cmd, $args)
{
    if ($cmd !== 'AddCredit') { return ['result' => 'error', 'message' => 'unknown']; }
    Capsule::table('tblcredit')->insert(['clientid' => $args['clientid'], 'amount' => $args['amount'], 'description' => $args['description']]);
    return ['result' => 'success'];
}
