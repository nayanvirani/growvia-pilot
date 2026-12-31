# CommercePilot AI

Multi-tenant SaaS for commerce growth. A shop owner gives a shop address, and an AI agent prepares the listings, keywords, research, buyers, posts, campaigns and automations. Nothing is published or sent before it is approved.

Laravel 13 on PHP 8.4 or newer, React 19 + TypeScript, MySQL 8, Node.js 22 or newer.

## Local setup

```bash
composer install && npm install
cp .env.example .env            # set DB_PASSWORD, then:
php artisan key:generate
php artisan migrate
php artisan db:seed             # optional local sample data, see Sign-in
npm run build
sudo bash deploy/setup-vhost.sh # http://growvia-pilot.test
bash deploy/setup-workers.sh    # background jobs, once and without sudo
```

The last command installs three systemd user services. They start with the machine and restart after a crash.

| Service | Work |
| --- | --- |
| `growvia-pilot-queue` | Store updates, publishing, e-mail, automations |
| `growvia-pilot-agent` | The AI agent, apart from the rest so a long setup never holds up other work |
| `growvia-pilot-scheduler` | Planned posts, billing dates, hourly store updates, weekly reports |

After every update run `php artisan queue:restart`, so the workers load the new code at once.

```bash
systemctl --user status 'growvia-pilot-*'
journalctl --user -u growvia-pilot-queue -f
```

Apache (`www-data`) needs to read `.env` and write to `storage` and `bootstrap/cache`:

```bash
chgrp -R www-data .env storage bootstrap/cache
chmod -R g+rwX storage bootstrap/cache && find storage bootstrap/cache -type d -exec chmod g+s {} +
```

The steps for a live server are also in the app, at `/admin/server`.

## Sign-in

| Who | Address | Sample account (local seed only) |
| --- | --- | --- |
| Workspace members | `/login` | `demo@growvia-pilot.test` / `demo1234` |
| Super admins | `/admin/login` | `admin@growvia-pilot.test` / `admin12345` |

The two use separate account tables and sessions. A super admin account cannot open a workspace, and a workspace account cannot open `/admin`.

Create a super admin, or set a new password for one:

```bash
php artisan growvia:admin you@example.com --name="Your name"
# add --reset-two-factor if the authenticator app is lost
```

## Tests

```bash
php artisan test       # SQLite in memory
composer test:mysql    # needs an empty growvia_pilot_test database
npm run types
```

## Configuration

`.env` holds only what the app needs before it can read the database: `APP_KEY`, `APP_URL`, the database, and the session, queue and cache drivers. Everything else is set at `/admin`: registration and trial, billing, AI and e-mail providers, the agent, and the keys of every store, channel and lead provider. Secrets are encrypted with `APP_KEY`, so back that key up; without it the saved keys cannot be read.

Each page under `/admin/providers` explains the setup step by step and shows the return address to register. Real providers need `APP_URL` to be a public HTTPS address, and most need their own app review before customers can connect.

| Provider | Used for |
| --- | --- |
| Shopify, WooCommerce, Etsy | Products and orders, and approved listing changes |
| Alibaba.com | Products only |
| Meta | Publishing to Facebook Pages, ad results |
| Google | Analytics and Ads results |
| Pinterest | Publishing Pins |
| Mailchimp | E-mail campaigns and results |
| OpenStreetMap | Business directory search for leads |

These integrations are tested against simulated responses. Try each one with a real account before offering it to customers.

## Automatic switching

AI and e-mail providers are kept in an ordered list at `/admin/providers`. The first ready one does the work. When it reaches a limit, runs out of credit, fails or rejects its key, it rests and the next one takes over. It is used again when its limit resets.

- An e-mail moves on only when a provider clearly refused it. If it may have been accepted, it is not sent twice.
- Free tiers that may train on content never receive customer details, unless that rule is switched off.
- Without an AI provider, drafts come from simple templates. Without an e-mail provider, messages are written to `storage/logs/mail.log` and new accounts need no confirmation.

## The AI agent

`app/Agent` runs one specialist per step: business, brand voice, market, keywords, competitors, listings, buyers, content, campaigns and automations. A step that cannot run is left out with a reason, and the others go on. Competitors need web search and buyers need a business directory; both are set at `/admin`.

## Billing

There is no payment gateway. Collect the payment yourself, then record it at `/admin/workspaces`, choosing the plan and the exact cycle it covers. The workspace status follows from the recorded cycles:

- A cycle covering today makes the workspace active on that plan. A future cycle starts by itself.
- After the last cycle or trial ends there is a grace period, then the workspace becomes read-only until the next payment.
- A wrong entry can be corrected or voided. Voided entries stay in the history.

## Moving to PostgreSQL

Install `pdo_pgsql`, set `DB_CONNECTION=pgsql` with its host, port and credentials, then run `php artisan migrate`. Migrations and queries avoid MySQL-only SQL, but run the test suite on PostgreSQL before relying on it. Moving existing rows needs a separate data copy.

## Structure

| Folder | Content |
| --- | --- |
| `app/Agent` | The agent and its specialists |
| `app/Ai`, `app/Mail` | AI and e-mail clients with switching |
| `app/Stores`, `app/Channels` | Store and marketing connections |
| `app/Catalog`, `app/Leads`, `app/Workflows`, `app/Reports` | Products, buyers, automations, weekly reports |
| `app/Approvals` | The only way to an outside action |
| `app/Billing`, `app/Platform`, `app/Tenancy` | Payment cycles, settings and sign-in, workspace separation |
| `app/Http/Controllers/Tenant` | API under `/api` |
| `app/Http/Controllers/Admin` | API under `/api/admin` |
| `resources/js/tenant`, `resources/js/admin`, `resources/js/lib` | The two React apps and what they share |

Rules worth keeping:

- Tenant models are limited to the current workspace. A query without one throws instead of returning everything.
- Outside actions run only through `Approvals`, with the content fixed when approval is requested.
- AI calls run only through `AiRouter`, which counts plan credits, tokens and cost.
- Addresses typed by users are fetched only through `SafeHttp`, which blocks private networks.
