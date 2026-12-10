# Online payments (PayPal, Stripe & bank)

Customer **Add funds** can top up prepaid balance via PayPal Checkout, Stripe Checkout, or manual bank transfer. Staff still record bank/cash payments under Billing → Payments and Billing → Refills.

## Configure (admin)

1. Ensure `APP_URL` in `/etc/ownswitch` (or portal env) is the public HTTPS base (used for return URLs and webhooks).
2. Run migrations (`php bin/migrate.php` or the usual install path) so `081_payment_gateways.sql` and `082_bank_accounts.sql` apply.
3. Open **Settings → Payments** (tabs per method: **PayPal** / **Stripe** / **Bank**).

### PayPal

1. Open the **PayPal** tab.
2. Create a REST app at [developer.paypal.com](https://developer.paypal.com/).
3. Copy **Client ID** and **Secret**.
4. Set mode to **Sandbox** (testing) or **Live**.
5. Enable PayPal and save.

Users only see PayPal when it is enabled **and** both credentials are present.

### Stripe

1. Open the **Stripe** tab.
2. From the Stripe Dashboard, copy **Publishable** and **Secret** keys (test or live).
3. Add a webhook endpoint: `{APP_URL}/webhooks/stripe`
   - Event: `checkout.session.completed`
4. Paste the webhook signing secret (`whsec_…`).
5. Enable Stripe and save.

Return URL credit still works without the webhook; the webhook covers cases where the browser never returns.

### Bank

1. Open the **Bank** tab.
2. Enable bank transfer and save.
3. Add one or more **International** or **Local** accounts (Bank title, Account number, IBAN, Bank name).
4. Enable each account that should be visible to customers and selectable on staff Refills.

Users only see bank details when bank transfer is enabled **and** at least one account is enabled. Transfers are manual — customers share a screenshot with support; staff credit the balance via Refills or Add payment (with method/bank picker).

## Customer flow

Billing → **Add funds** (also linked from the dashboard and Payments history).

After a successful PayPal capture or Stripe `paid` Checkout Session, the portal posts a ledger `topup` (same path as staff payments / vouchers) and inserts a `payments` row with method `paypal` or `stripe`.

## Staff refill / payment

`/billing/refill` and `/payments/create` accept **Method**, **Reference**, and **Description**. When method is bank transfer and accounts exist, staff must select which bank was used. The chosen `bank_account_id` is stored on the `payments` row.

## Secrets

Gateway secrets are stored in `system_settings` with the same `enc:` + APP_KEY encryption used for SMTP passwords. Blank secret fields on save keep the existing value. Secrets are stripped from audit logs.
