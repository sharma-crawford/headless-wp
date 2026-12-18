# Self sign-up

For administrators. Public sign-up is **closed** until you open it.

## Turning it on

1. Sign in as an administrator and open **Plans** (menu → Plans).
2. Under **Public sign-up**, press **Open sign-up**. Press **Close sign-up** to stop it.

While it is closed, `/signup` says "Sign-up is not open" and the sign-in page shows
no "Create an account" link. Invitations (enrolling by email) work either way.

## What a person sees

1. Sign-in page → **New here? Create an account** (or go to `/signup`).
2. They give a name and an email. We email a link.
3. They open the link and press **Confirm my email**. The account is made.
4. They choose a password on the same screen a forgotten password uses, and sign in.

Nothing is created until step 3, so mistyped or someone else's addresses never
become accounts. The link works once and lasts 24 hours. A new account is a plain
student, enrolled in nothing; what they can open depends on enrolment or a plan.

## Protections

- Five sign-ups an hour per network address, one email a minute per address.
- A hidden field that people never see and bots fill: such sign-ups are ignored.
- The screen answers the same for an address that already has an account; that
  person is emailed that they already have one.

## Before opening it to the public

- **Email delivery must work.** Sign-up depends on the confirmation email arriving.
  Send yourself a sign-up first, to an address outside the Pen & Sword, and check it
  is not in spam. SPF and DKIM for the sending domain have not been verified.
- Decide what a new, unpaid account should be able to see. Until payments exist,
  that is only what is public in the Library.
