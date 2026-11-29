# What is left to switch on in production

For whoever has access to the server (SiteGround) and to the GitHub and Vercel settings.

**The plugin is already deployed.** Every merge to `main` that touches the plugin runs
the "Deploy plugin" workflow, which has its five secrets and has passed on every merge
(the last one on 2026-11-27). On 2026-11-29 the live site answered `health: ok` and listed
the newest routes (password reset, direct upload, quiz study mode). So nothing needs
deploying. What follows is the server-side setup that no merge can do.

Do them in this order. Each has a check that tells you it worked.

## 1. Email (about 20 minutes)

Without it, new learners never get their "set your password" link and nobody gets the
enrolment or reset emails.

1. In wp-admin, install an SMTP plugin (WP Mail SMTP) or use the host's mailer.
2. Send its test email to an address you can read.
3. Check: matriculate a test address from People; the email arrives and its link opens
   `armory.thepen-and-swordkc.org`, not WordPress.

## 2. Upload limit (about 10 minutes)

A study song is 4 to 7 MB. PHP's stock limit is 2 MB and would refuse it.

1. In SiteGround Site Tools, set PHP `upload_max_filesize` and `post_max_size` to at
   least 16M (64M is what local and CI use).
2. Check: in the builder, upload one song to a lesson. It plays in the lesson.

## 3. The settings the plugin reads (about 5 minutes)

- `PCLE_APP_URL` in `wp-config.php` is optional. Without it, emails point to
  `https://armory.thepen-and-swordkc.org`, which is right today. Set it only if the app
  moves.
- Real cron for reminders, per section 4 of `apps/wordpress/plugins/platform-cle/docs/DEPLOYMENT.md`.
- Protected files rule (nginx) or `AllowOverride` (Apache), same section. Check that a
  raw `/wp-content/uploads/pcle-protected/...` address returns 403 or 404.

## 4. Move the art and songs (after 1 and 2; needs the owner's go-ahead)

138 MB of art and songs for the nine law-school courses are still only in the app's
repository. `scripts/migrate-course-media.py` uploads them. Full runbook:
`docs/course-media-migration.md`.

1. Take a host backup (files and database).
2. Dry run, which writes nothing: `WP_PASSWORD=... python3 scripts/migrate-course-media.py --wp https://platform.thepen-and-swordkc.org --user <admin>`
3. If the list looks right, run one course with `--only contracts --apply`, and look at
   it in the builder.
4. Then the rest, one at a time. It never deletes and can be run again.

## 5. Not before the owner says so

Deleting the old quiz and study data files, and the bespoke `/study/<slug>` rooms
(Phase 4 in `docs/armory-sitemap.md`). They stay until the courses run fully from
WordPress.
