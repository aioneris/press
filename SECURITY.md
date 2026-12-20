# Security policy

## Report a vulnerability

Please report security problems privately, not in a public issue or pull request.

**[Report a vulnerability on GitHub](https://github.com/aioneris/press/security/advisories/new)**

You need a GitHub account. Only you and the maintainers can see the report.

Include what you can of the following:

- The version or commit you tested. It’s shown in the admin under **Site Settings › Updates**.
- The steps or a small example that shows the problem.
- What an attacker could do with it, and whether they need an account or a certain role.
- Any settings that matter, such as member accounts, uploads or a payment provider.

Leave out real passwords, API keys and personal data.

## What happens next

We look into the report and may ask questions there. If we confirm the problem, we prepare a fix, release it and publish an advisory. We credit you unless you’d rather not be named. Please keep the details private until the fix is released.

## Supported versions

Security fixes go into the latest release. Older releases, including 1.x, don’t get separate fixes, so update to the latest one. The release notes are on the [releases page](https://github.com/aioneris/press/releases).

## What this policy covers

It covers the code in this repository, including Press AI in `packages/press-ai/`.

- **Websites built with Press by C** are run by their owners. Report a problem with one website to its owner, unless the cause is in this code.
- **Third-party packages:** report the problem to that project. Tell us too if it affects Press by C.

Test only on your own installation. Don’t test on websites or data that belong to someone else.

## Keep your own website secure

- Install new releases soon after they come out.
- In production, set `APP_ENV=production`, `APP_DEBUG=false` and `SESSION_SECURE_COOKIE=true` in `.env`, and serve the site over HTTPS. The example file is set up for local development.
- Keep `.env` private and point your web server at the `public/` folder only.
- Finish the setup wizard before you open the site to visitors. A new installation starts with a demo account whose password is public.
- Turn on two-factor authentication and give staff only the roles they need.
- Back up the database, uploaded files and `APP_KEY`. Encrypted settings can’t be read without the key.
