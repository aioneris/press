<p align="center"><img src="public/logos/press-by-c-logo.png" alt="Press by C" width="540"></p>

# Press by C

Press by C is a privacy-first, self-hosted CMS and website builder with structured content blocks, revisions, review, and scheduled publishing.

## Privacy first

Your website, your server, your data. Press by C is built so that nothing about you, your visitors or your content has to leave your own infrastructure.

- **Self-hosted.** Everything runs on a server you control. There is no account to create with us, no licence check and no telemetry. The update check asks GitHub for the latest release only when you click it.
- **Your own AI, if you want it.** **Publish › Build with AI** builds a site from a description using a provider account you already have (Anthropic or OpenAI) or a private model you run yourself (Ollama, vLLM, LM Studio or any OpenAI-compatible server). Requests go straight from your server to the provider you choose, with your key. Press by C runs no AI service in between and never sees your descriptions, keys or content. See [packages/press-ai](packages/press-ai/README.md).
- **Secrets stay encrypted.** Settings entered in the admin, including API keys for email, storage, payments and AI, are stored encrypted in your own database. AI keys are write-only: once saved they can be replaced or removed, never read back.
- **Only the services you choose.** Third-party services (email delivery, cloud storage, payments, external analytics, stock photos, AI) are optional, and each one uses your own account.
- **Open source.** Licensed under the [GNU Affero General Public License v3.0 only](LICENSE.md).

## What you can do with it

- **Write and publish.** Pages, posts and collections, with drafts, review, revisions and scheduled publishing. The admin follows what a publisher does: **Write, Publish, Grow, Earn**.
- **Start from a template.** Twelve website templates, for companies, agencies, portfolios, restaurants, events, nonprofits, magazines, newsletters and more. Each one works with every theme.
- **Send newsletters.** Write one or send a post, to everyone or only to free or paid subscribers, through your own mail service. Unsubscribing takes one click, and addresses that bounce or complain are left out.
- **Earn.** Sell subscriptions with Stripe, Paystack, bank transfer or crypto, on your own accounts.
- **Load fast on phones.** Pictures get smaller copies as you upload them. After updating an existing site, run `php artisan media:make-sizes` once for the pictures you already have.
- **Take it with you.** Export and import content, design, settings, and plans and prices.

**[Read the documentation](https://pressbyc.com)** for the full installation guide and instructions for using Press by C.

## Quick start with Laravel Sail

Requires PHP 8.3+, Composer, and Docker.

```bash
git clone https://github.com/aioneris/press.git press-by-c
cd press-by-c
cp .env.example .env
composer install
php artisan key:generate
```

```bash
./vendor/bin/sail up -d
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan storage:link
./vendor/bin/sail artisan db:seed
./vendor/bin/sail npm install
./vendor/bin/sail npm run dev
```

Open `http://localhost` for the site or `http://localhost/admin` to start the setup wizard. Sign in with `demo@pressbyc.com` and the password `password`.

## Contributing

See the [contribution guide](CONTRIBUTING.md) to report bugs, run tests, or open a pull request.

## Security

Please report vulnerabilities privately. The [security policy](SECURITY.md) explains how.

## License

Press by C, including [Press AI](packages/press-ai/README.md), is licensed under the [GNU Affero General Public License v3.0 only](LICENSE.md) (`AGPL-3.0-only`).

You can use, change and share it, also commercially. If you share it, keep it under the same license and include the source code. If you change it and let people use your version over a network, such as on a public website, you must offer them the source code of that version. The "Source code" link in the website's footer does that: point it to your version under **Site Settings › Site › Miscellaneous**. See section 13 of the license.
