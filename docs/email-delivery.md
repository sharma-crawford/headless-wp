# Email delivery (Resend)

Why: WordPress sends from the web host's servers. The domain's SPF record does not list them and nothing signs the mail, so Gmail and Outlook send it to spam or reject it. Sign-up verification, password reset, enrolment and reminder emails all depend on this.

How it works: `includes/mail.php` sends every `wp_mail()` through Resend when two constants are set in `wp-config.php`. Without them, nothing changes. The key is never in the repo or the database.

Cost: Resend's free plan was 3,000 emails a month, max 100 a day, when checked on 2026-12-21. Check resend.com/pricing before signing up. Past about 80 sign-ups a day, the $20 plan has no daily cap.

## One-time setup (about 30 minutes, plus DNS wait)

1. **Resend:** create an account, then Domains > Add Domain > `mail.thepen-and-swordkc.org` (a subdomain, so Microsoft 365 mail on the main domain is untouched).
2. **GoDaddy (DNS):** add exactly the records Resend lists for that domain: SPF (TXT), DKIM (TXT), and the return-path MX. Copy them from Resend's screen; do not retype from memory. In Resend, press Verify. It can take minutes to a few hours.
3. **GoDaddy:** add a DMARC record. Name `_dmarc`, type TXT, value `v=DMARC1; p=none; rua=mailto:<an address someone reads>`. Tighten `p=none` later, once reports look clean.
4. **Resend:** API Keys > create a key with "Sending access" only.
5. **SiteGround:** add to `wp-config.php`, above the "That's all, stop editing" line:

```php
define( 'PCLE_RESEND_API_KEY', 're_...' );
define( 'PCLE_MAIL_FROM', 'The Armory <no-reply@mail.thepen-and-swordkc.org>' );
// Optional, where replies go (a mailbox someone reads):
// define( 'PCLE_MAIL_REPLY_TO', 'support@thepen-and-swordkc.org' );
```

6. **Test:** with sign-up closed, use WordPress's "Lost your password?" for a test user whose address is at Gmail, then one at Outlook. In each, open the message > Show original (Gmail) or View message source (Outlook). You want `SPF: PASS`, `DKIM: PASS`, `DMARC: PASS`, and the message in the inbox, not spam.

## If it fails

- Resend's Logs page shows each send and why it was refused.
- A refusal is written to the PHP error log as `platform-cle mail: <reason>`, and `wp_mail()` returns false. The reason never includes the recipient or the key.
- Domain not verified: step 2 is incomplete. Check the records in Resend.
- To switch back, delete the two `define` lines. Mail returns to the host's mailer.

## Limits

- Attachments are not sent through Resend; a message with one falls back to the host's mailer. Nothing in the platform sends attachments.
- The From address is always `PCLE_MAIL_FROM`. Another From header is ignored, because only a verified domain may send.
