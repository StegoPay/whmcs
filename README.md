# Crypto payments for WHMCS (StegoPay)

Your customers pay invoices in crypto on a hosted checkout. The money goes straight to your own wallets; your
signer holds the keys. Invoices are marked paid only from signed webhooks, after the payment is re-read through the API.

> **Beta.** Tested against StegoPay in test mode with a simulated WHMCS, not yet in a real WHMCS install. Start in test mode and tell us what breaks.

## Install
1. Copy `modules/gateways/` into your WHMCS folder (it adds `stegopay.php`, `stegopay/` and `callback/stegopay.php`).
2. **Setup > Payments > Payment Gateways > All Payment Gateways**: activate **StegoPay (crypto)**.
3. Paste your API keys. In the StegoPay dashboard set the webhook URL to
   `https://<your WHMCS>/modules/gateways/callback/stegopay.php` and paste its signing secret.
   Test and live webhooks can share that URL.
4. Start with **Test mode** on. Pay a test invoice, check it turns Paid, then switch to live.

Customers see the payment method as **Cryptocurrency** (rename it in WHMCS if you like). Under the pay button on the invoice there is a small, muted "Powered by StegoPay" line that links to stegopay.com. It is on by default; untick **Powered by** in the gateway settings to hide it.

## Currencies
Prices are converted to US dollars with the exchange rates in **Setup > Payments > Currencies**, so USD must be set
up there (WHMCS can update its rates daily). Leave **Convert To For Processing** set to None: the module converts by itself.
The invoice is credited in its own currency (a EUR 46.00 invoice is recorded as EUR 46.00).

## What happens when
| Case | Result |
|---|---|
| Paid in full | Invoice marked paid (transaction id = the payment id), once, however often the webhook repeats |
| Paid after the 30-minute price quote ran out | Marked paid (setting **Accept late payments**, on by default); off: logged for you to check |
| Paid twice (two checkouts) or invoice cancelled meanwhile | The extra payment is added to the client's **credit balance** |
| Underpaid / expired | Logged in the gateway log; the invoice stays unpaid |
| Customer clicks Pay again | The same checkout is reused while it's open |

**Refunds:** crypto can't be sent back by this module. Use the invoice's **Refund** tab with
"Add to Client's Credit Balance".

## Tests
```
php tests/run.php                                   # logic, no WHMCS needed
composer require illuminate/database                # once, anywhere
php tests/bridge_db.php /path/to/vendor/autoload.php
tests/e2e/run.sh /path/to/vendor/autoload.php       # module + callback on PHP's web server, stand-in WHMCS and API
```

## License
MIT. See [LICENSE](LICENSE).
