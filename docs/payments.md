# Payments (PayPal subscriptions)

For the administrator who sets this up. Do it in **sandbox first**, end to end,
before touching live.

## How it behaves

- A plan is sold as a **PayPal subscription plan**. You make that in PayPal, then
  paste its id (`P-...`) on the plan in the Armory (Manage → Billing → the plan → "PayPal plan id").
  A plan with no id is not sold online; it still works by assigning it on People.
- A subscriber presses **Subscribe with PayPal**, approves at PayPal, and is sent back
  to **Billing**. Nothing is charged until they approve there.
- Access to a plan is **until a date**. While payments keep arriving the date keeps
  moving: **next charge date + grace days**.
- **Missed payment:** access is not cut on the day. They keep it for the **grace
  period** past the date the payment was due. Default **14 days**. Change it under
  Manage → Billing → Payments. A new value applies from each person's next payment.
- **Cancelled by the subscriber:** access runs to the end of what they paid for, no
  grace (cancelling is a choice).
- **Refunds are made by a person in PayPal.** The Armory never refunds. Decide the
  policy (see "Decisions") and tell subscribers; the billing page says "contact us".

One subscription at a time. Someone with an active one must cancel before choosing
another plan. Changing plan mid-subscription is not built.

## Setting it up

1. In PayPal (developer dashboard for sandbox, business account for live), create an
   **app** to get a **Client ID** and **Secret**.
2. Create a **product** and one **subscription plan** per Armory plan (price, monthly
   or yearly). Copy each plan's id.
3. Create a **webhook** pointing at the address shown under Manage → Billing → Payments
   (`.../wp-json/platform-cle/v1/billing/webhook`), subscribed to:
   - Billing subscription: activated, updated, re-activated, cancelled, suspended, expired, payment failed
   - Payment sale: completed

   Copy the **Webhook ID**.
4. Put the credentials in `wp-config.php` on the WordPress host. **Never** in the
   repo, the Billing screen or chat:

   ```php
   define( 'PCLE_PAYPAL_CLIENT_ID',  '...' );
   define( 'PCLE_PAYPAL_SECRET',     '...' );
   define( 'PCLE_PAYPAL_WEBHOOK_ID', '...' );
   define( 'PCLE_PAYPAL_MODE',       'sandbox' ); // 'live' only when going live
   ```
5. Manage → Billing → Payments should now say **connected (sandbox)** and webhook **ready**.
   That only means the settings exist. Press **Test connection**: it asks PayPal and
   shows each answer: whether the Client ID and Secret are accepted, whether each
   plan id saved on a plan exists and is ACTIVE, and whether the webhook points at
   this site. Fix every ✗ before trying a payment.
6. Paste each PayPal plan id on its Armory plan. The Pricing page shows
   **Subscribe with PayPal** for those.

## Test it in sandbox before going live

With a sandbox *buyer* account:
1. Subscribe from Pricing. Approve at PayPal. You land on Billing showing the plan.
2. People shows the plan with an end date a little over a cycle plus grace away.
3. In the PayPal sandbox dashboard, simulate a failed payment and a cancellation.
   Billing should show the matching message, and access should not be removed early.
4. Cancel from Billing. It should say access continues to the paid date.

## Going live

1. Repeat steps 1 to 3 in your **live** PayPal account (live app, live plans, live webhook).
2. Replace the four `define` lines with the live values and `PCLE_PAYPAL_MODE` = `'live'`.
3. Replace every plan's PayPal plan id with the live one. Sandbox ids do not work live.
4. Make one real subscription yourself and cancel it.

## Safety properties (what the code guarantees)

- Credentials are never stored in the database and never returned by any route.
- A webhook is accepted only if PayPal verifies its signature; the body is verified
  exactly as received.
- Webhooks and the return page do not grant anything from what they carry. The
  subscription is re-read from PayPal with our credentials, and it must be one this
  person started. Replays and out-of-order events end in the same state.
- A plan with paying subscribers cannot be deleted.

## Decisions still needed from leadership

- **Refund policy** (full refund window? prorated? none?), and who handles requests.
- **Terms of service, privacy policy and a refund page** text. Link them from Pricing
  before taking real money. PayPal requires them for live approval.
- Whether a subscription should be switchable between plans (upgrade/downgrade).
- Sales tax / VAT handling, if it applies. PayPal can add tax to a plan.

## If a subscription fails

Press **Test connection** first. It names the cause. The common ones:
- Credentials refused: the Client ID and Secret are not a pair from the same app's
  Sandbox (or Live) tab.
- Plan not found: the plan id was made in a different PayPal account than the app.
- The page a subscriber sees says "We could not reach PayPal" for most failures,
  including these. That wording is for subscribers; the test is for you.
- Sandbox accounts should be in the United States; other countries can fail at
  PayPal's checkout with a generic error.

## Known limits

- Tested against a faked PayPal and not against real sandbox: the first real
  sandbox run is the real test.
- No receipts or invoices beyond PayPal's own emails.
- No payment-event history or monthly subscriber count yet; that is phase 5.
