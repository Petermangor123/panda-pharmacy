# Paystack

New orders are charged in Ghana cedis. Paystack receives the order total in pesewas (100 pesewas = GH₵1), including any delivery charge, and the channel list `card` and `mobile_money`. The customer chooses card or Mobile Money on Paystack's hosted page. Historical SSP orders are not sent to Paystack and are not converted.

The local site stays in test mode. Order 0032 is a verified test payment. That does not approve live Mobile Money or settlement.

## Configuration

Keys and URLs are read from `.env` or from the process environment. See `.env.example` and `docs/DEPLOYMENT.md`.

- `PAYSTACK_MODE` must be `test`. Any other value disables checkout. Live keys (`pk_live_` / `sk_live_`) are rejected and are never used as a fallback.
- `PAYSTACK_CURRENCY` must be `GHS`.
- The callback sent to Paystack is `APP_BASE_URL` plus `/paystack/callback.php`. `APP_ENV=production` does not turn test checkout off.
- Paystack's test checkout can offer card and Ghana Mobile Money (MTN, ATMoney/AirtelTigo, and Telecel). The test MTN number is `0551234987`. If Paystack refuses the channel, checkout stops with an error and the order stays unpaid.
- `PAYSTACK_WEBHOOK_URL` stays empty while the public site is plain HTTP. An HTTP address is not a Paystack webhook endpoint. A failed or missing webhook does not mark an order paid.

The secret key is not printed on the checkout page, in JavaScript, or in Git.

## Callback and webhook

`public/paystack/callback.php` calls Paystack `GET /transaction/verify/` before an order can become paid. The browser redirect is not trusted on its own. The verified reference, amount, currency, customer email, and order id must match the stored order.

`public/paystack/webhook.php` remains available and is optional for the first test. It requires a valid `x-paystack-signature` HMAC-SHA512 of the raw body. An invalid signature returns HTTP 401. A valid signature does not settle the payment. The webhook calls the same `paystack_verify_reference()` path as the callback. A Paystack outage returns HTTP 500 so Paystack retries. A confirmed, duplicate, or rejected result returns HTTP 200. A reversed event does not unpay a payment that is already verified. A second paid payment for one order is rejected by the payment row and by `uq_payments_one_paid`. Commission is not written at payment time.

An unpaid checkout reuses a stored Paystack URL while Paystack still reports it as pending. It is replaced only when Paystack reports the attempt abandoned, failed, or reversed.

The public Ashesi address is `http://169.239.251.102:442/~peter.mayen/panda_pharmacy`. Its callback path is `/paystack/callback.php` under that base. It is HTTP on Apache port 442. Port 443 on that machine is the Lab Operations Platform, so it is not used.

Paystack can redirect a browser to that HTTP callback. Paystack cannot send webhooks to it. There is no public HTTPS hostname for this application.

## Live payments

Live mode is not available in this application. Test keys stay in server environment configuration. The secret is not sent to the browser. Commission is still recorded only when a pharmacist completes a paid order, not when Paystack verifies the payment.

Customers are not charged the platform commission. Delivery fees and clinic bulk orders are outside that ledger.
