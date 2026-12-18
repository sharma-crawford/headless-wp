# Phase 6: login limits, search, certificates, plan holders in reports

## Login limiting

- 8 wrong passwords for the same username or email lock it for 15 minutes.
- Keyed by what was typed, not the IP: the app calls WordPress from its own server, so every visitor shares one IP.
- A locked sign-in says "Too many wrong passwords. Try again in N minutes". Guessing during a lock does not extend it.
- Wrong username and wrong password give the same message, so the form does not reveal which accounts exist.
- A correct sign-in clears the count. The change-password form shares the same count.
- Code: `includes/login-throttle.php`. Limits are the constants `PCLE_LOGIN_MAX_FAILURES` and `PCLE_LOGIN_WINDOW`.

## Plan holders in cohort reports

A programme's report lists everyone who can open it: people enrolled by hand and people whose plan covers it.

- The Enrolled column says "Plan: <name>" for plan-only people, and "also Plan: <name>" for both.
- Plan-only people have no Remove button: nothing is enrolled, so there is nothing to remove. End their access by changing their plan.
- The CSV has an Access column.
- Instructors can open a plan holder's participant page and mark modules, same as for enrolled people.

## Search (`/search`)

- Searches programme, unit and module titles and text, and video transcripts.
- Shows only what the reader can open. Drafts, held items (scheduled release) and programmes they have no access to are never searched.
- Staff see every published programme.
- Plain phrase match, titles first, at most 40 results. At least 2 characters.
- Code: `includes/search.php`.

## Certificates

- Participants: a "Your certificate" button appears on a finished programme. It opens `/certificates/<programme>`.
- A participant gets the certificate only when the programme is finished AND accreditation is complete (provider name, provider numbers, signatory, approved credit hours). Otherwise they see "Certificates are not being issued yet". They never get a draft, and are not told what is missing.
- Staff can review a draft for any participant from the participant page ("Review this participant's certificate"). The draft carries a banner and watermark and lists what is missing.
- Nothing here fills in accreditation. Until the `pcle_accreditation` option is set, no participant can get a certificate.
- The document is HTML; the browser's Print to PDF makes the copy.
