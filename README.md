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
| `growvia-pilot-scheduler` | Planned posts, billing dates, hourly store updates, weekly reports, nightly backup and clean-up |

The queue worker takes `high` first (e-mail), then `default`, then `slow` (store updates). Store updates and sending customers to Mailchimp stop after 30 seconds (`TenantJob::PART`) and go on in a new job, so a large shop does not hold up other workspaces.

`growvia:tick` only starts work and never does slow work itself: anything that asks a provider belongs in a job. Work for one workspace is wrapped in `rescue()`, so faulty data of one customer does not stop the others.

After changing code by hand run `php artisan queue:restart`, so the workers load it at once.

```bash
systemctl --user status 'growvia-pilot-*'
journalctl --user -u growvia-pilot-queue -f
```

Apache (`www-data`) needs to read `.env` and write to `storage` and `bootstrap/cache`:

```bash
chgrp -R www-data .env storage bootstrap/cache
chmod -R g+rwX storage bootstrap/cache && find storage bootstrap/cache -type d -exec chmod g+s {} +
```

The steps for a live server are also in the app, at `/admin/server`. That page also checks whether the server is ready for customers: live mode, HTTPS, background jobs, backups, disk space and leftover sample accounts.

## Updating

```bash
bash deploy/update.sh
```

It gets the newest version of the branch, prepares it beside the running one, makes a backup, switches and updates the tables. Visitors see a maintenance page only during the backup and the switch. If preparing fails, the site is not touched. If a table change fails, the maintenance page stays and the script says what to do.

Do not run `php artisan config:cache` or `php artisan optimize`. They would write the saved provider keys to a plain file and freeze the settings made at `/admin`.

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

## Configuration

`.env` holds only what the app needs before it can read the database: `APP_KEY`, `APP_URL`, the database, and the session, queue and cache drivers. Everything else is set at `/admin`: registration and trial, billing, AI and e-mail providers, the agent, and the keys of every store, channel and lead provider. Secrets are encrypted with `APP_KEY`, so back that key up; without it the saved keys cannot be read.

Each page under `/admin/providers` explains the setup step by step and shows the return address to register. Real providers need `APP_URL` to be a public HTTPS address, and most need their own app review before customers can connect.

| Provider | Used for |
| --- | --- |
| Shopify, WooCommerce, Etsy | Products, orders with what was sold (no buyer data), and approved listing changes |
| Alibaba.com | Products only |
| Meta | Publishing to Facebook Pages, ad results |
| Google | Analytics and Ads results |
| Pinterest | Publishing Pins |
| Mailchimp | E-mail campaigns and results, and customers who agreed to e-mails |
| OpenStreetMap | Business directory search for leads |

These integrations are tested against simulated responses. Try each one with a real account before offering it to customers.

## Automatic switching

AI, picture and e-mail providers are kept in an ordered list at `/admin/providers`. The first ready one does the work. When it reaches a limit, runs out of credit, fails or rejects its key, it rests and the next one takes over. It is used again when its limit resets.

- An e-mail moves on only when a provider clearly refused it. If it may have been accepted, it is not sent twice.
- Free tiers that may train on content never receive customer details, unless that rule is switched off.
- Without an AI provider, drafts come from simple templates. Without an e-mail provider, messages are written to `storage/logs/mail.log` and new accounts need no confirmation.

`App\Platform\Watch` tells the super admins, on the overview and once by e-mail, when a provider has no credit left or rejects its key, when 80% of a monthly limit is used, and when every provider of a kind is resting. When all AI providers in use may train on their input, work with customer details uses the offline templates.

People work in client workspaces because they belong to the agency. `Workspaces::follow()` takes a smaller role or leaving the agency over to its clients. `tenants.credit_limit` is the most AI credits one client may use in a month.

## The AI agent

`app/Agent` runs one specialist per step: business, brand voice, market, keywords, competitors, listings, buyers, content, campaigns and automations. A step that cannot run is left out with a reason, and the others go on. A step may name the steps it `needs`; without their result it is left out. After every draft step of a goal or a weekly plan, the Risk manager checks the drafts by fixed rules. Competitors need web search and buyers need a business directory; both are set at `/admin`.

## Shops without a website

A customer can type products in, one per line (`name, price, a few words`), at the first setup or under `/products/new`. `app/Catalog/OwnList.php` reads such lines and the product file, and keeps them in a list called "My products". Without any products the agent writes posts and an e-mail from the description of the business, and says which steps it left out.

## Pictures

Every photo or AI picture is cut to the size of each platform (square, tall post, story, Pin, link). Cutting the shop's own photo needs no provider; AI pictures need one at `/admin/providers/image`. The owner confirms that an AI picture is honest before it can be approved. Files are kept in `storage/app/private/media`, which the nightly backup includes. Channels fetch pictures from `/media/...`, which needs a public address.

## Checking an AI model

`/admin/providers/ai` runs seven fixed tasks against a provider and lists every rule it broke, such as an invented number. Run it after changing a model. The rules are automatic checks, not a judgement of style.

Every AI text and every check records the version of the prompts it was made with. When `app/Ai/Prompts.php` changes, the version changes by itself and older checks are marked as outdated.

## Leads

A score comes from the ideal customer: words, country, kind of business and whether the website was read. Once three similar companies have answered, their answers move the score by at most 15 points, and the reason is shown on the lead.

## Billing

There is no payment gateway. Collect the payment yourself, then record it at `/admin/workspaces`, choosing the plan and the exact cycle it covers. The workspace status follows from the recorded cycles:

- A customer presses **I have paid** under Plan and usage and gives the reference. It arrives at `/admin/requests` and by e-mail. **Record the payment** opens the form filled in; saving it also answers the customer. Nothing changes before a super admin records it.
- The owner gets an e-mail before the end, at the end, two days before the workspace becomes read-only, and when it does. Each names the exact dates, the price and your text under **How to pay**. While **I have paid** is not answered yet, it says that you are checking the payment instead.
- A cycle covering today makes the workspace active on that plan. A future cycle starts by itself.
- After the last cycle or trial ends there is a grace period, then the workspace becomes read-only until the next payment.
- A wrong entry can be corrected or voided. Voided entries stay in the history.
- Extra AI credits are recorded on the workspace too. They are used after the monthly ones and do not run out of date.
- A plan can cap AI credits per day as well as per month. At the cap, the agent waits and continues the next day.
- `/admin/business` works out recurring revenue, lost customers and AI cost from these entries.

## Help and requests

`/help` answers common questions, links every connection guide and takes requests: a payment, another plan, more credits or a question. Super admins answer at `/admin/requests`. A read-only workspace can still send them. People of a client workspace are sent to their agency.

Search (the button in the header, or Ctrl+K) covers products, texts, companies, campaigns, research, automations, and customers for roles that may see them.

A new sign-in address is used only after the link sent to it was opened. The old address is told about the change.

Announcements (super admin, Requests > Announcements) show at the top of every page until each person closes them or the last day is over. They can go to chosen plans and, once, by e-mail to owners and admins. Client workspaces never see them, because their agency speaks to them. Taking one down also stops e-mails that still wait in the queue.

## Customers, campaigns and automations

- Somebody who said no to e-mails can never be set back by an import or a form.
- Sending to Mailchimp follows the country and orders chosen in the list. Only the last audience of a person is remembered, so use one audience for each group.
- Campaign dates are checked once an hour in the workspace's time zone: planned becomes active, active becomes finished. Nothing is published and no ad spend is changed by this.
- A target shows the highest figure one connected account reports, because several accounts count the same sale. Accounts only report the last 30 days.
- **Test it** on an automation runs `WorkflowEngine::preview()` with the newest real event. A new action needs a line there too.

## Invoices and offers

`/documents` reads invoices and offers of suppliers with fixed rules (`app/Growth/Paper.php`), because costs never go to an AI. PDF files need `pdftotext` on the server (`apt install poppler-utils`). Only the figures are kept, never the file.

## Forecast, chances, risks, decisions and money

- **Forecast** (`app/Reports/Forecast.php`) counts from orders only, without AI: the last 13 weeks, newer ones more, and the season from about 15 months of orders. Below 8 weeks or too few orders it says what is missing. It also guesses the last months again from the days before them. When most of them fell outside the range, the trust becomes low and the page says so.
- **Chances** and **risks** (`Chances.php`, `Risks.php`) are found by fixed rules. Nothing is ordered, priced or sent from there.
- **Decisions** (`app/Growth/Decisions.php`) keep the choice and the reason. About a month later the scheduler compares the sales.
- **Money in the bank** (`app/Growth/Cash.php`) is only for owners and admins. Others do not see its risk or its amounts either. No figure of it goes to an AI.
- **New products** (`app/Growth/Ideas.php`) costs 3 AI credits for a search. The AI gets names, never costs. Checking an own idea needs no credit.

All three parts can be switched off for everybody under Settings in the super admin.

## Try before you do

- **What if** (`app/Growth/Scenarios.php`) counts a price, an ad budget, delivery, a new product or a new country with three outcomes. Everything counted is listed with its source. Nothing changes in a shop: a started price goes to the approvals, the rest becomes a task. After 30 days the scheduler compares what was said with what happened.
- **The model** (`ShopModel.php`) holds the figures behind it. How buyers react to a price is measured from earlier price changes that went through the approvals, next to the rest of the shop. Without any, 10% dearer means 10% fewer pieces, and the page says that this is an assumption.
- **Ad budget** (`Budget.php`) moves money in small steps to where the next coin brings most. The sum stays the same, no ad goes up by more than the limit of the owner, and an ad with fewer than 3 sales gets no more.
- **Goals** (`Targets.php`) take their steps from the chances. Running plans are looked at after each Monday.
- **One answer for many changes**: approvals with the same `bundle` are decided together. The money limit of a person counts for their sum.

No AI is used in this part.

## Suppliers, launch plans and countries

All three are under **New products**. They use no AI and show costs, so only people who may edit see them.

- **Suppliers** (`app/Growth/Suppliers.php`) puts offers for the same thing side by side. Names count as the same when 60% of the words fit. Orders are only notes of the owner. After 3 deliveries the forecast uses the days they really took, unless the owner entered a number.
- **Launch plans** (`app/Growth/Launches.php`) count the money like “What if”. Starting a plan makes tasks. After 14 and 30 days the hourly run compares the sold pieces with the careful case.
- **Countries** (`app/Growth/Countries.php`) give points for own orders, what stays, delivery and papers. What nobody looked up counts as weak. Facts older than 180 days need a new look. The app gives no legal advice.

## Marketing checks

These pages count and compare. They use no AI.

- **Ads that get tired** (`app/Growth/TiredAds.php`) keeps clicks and views of each whole week in `ad_weeks`, because the ad figures themselves are replaced at every sync. Below 70% of the best week an ad is tired. It needs 3 weeks with 500 views each.
- **Which ad sold?** (`app/Growth/WhichAd.php`) puts the sales the platforms report next to those of Google Analytics. Ads are recognised by source and medium, such as `google / cpc` and `facebook / paid`.
- **Best time to post** (`app/Growth/PostTimes.php`) needs 8 posts in a network and 2 at the same time.
- **Brand check** (`app/Growth/BrandCheck.php`) looks for avoided words and loud writing in products and posts.
- Offers of watched shops come from their home pages. Their ads are only linked in the public libraries of Meta and Google, nothing is read there.

## Connections, meetings and learning

- **How things connect** (`app/Growth/Connected.php`) shows one product with its suppliers, places, ads and buyers. Suppliers come from invoices with a linked product. Missing facts stay missing. The late delivery uses the forecast and the open order. No AI.
- **Meeting notes** (`app/Growth/Meetings.php`): a line is kept only when its quote occurs in the notes word for word. The notes are not stored. A yes makes a decision (`shop_facts`) or a task.
- **Better automations** (`app/Workflows/Brought.php`) counts 30 days. After 3 rejections with reasons, and at least a quarter of all answers, the AI writes one instruction. It goes into a draft version and only touches the text of writing steps.
- **Connection levels** C1 to C4 (`app/Platform/Levels.php`) are worked out from what each connection can do and the rules of the workspace, never typed in.
- **Rules of the platforms** (`platform_rules`) are written and dated by a super admin under Providers. They count as old after 180 days.

## On the phone

- The workspace side can be installed (`/app.webmanifest`, `public/icon-*.png`). `public/sw.js` only shows messages and keeps nothing for offline use.
- **Messages** (`app/Platform/Push.php`, `SendPush`) use Web Push without content. The phone asks `/api/phone/message` for the words with its own sign-in. The server key is made once and kept encrypted in `platform_settings`, group `push`. When it is lost, people must switch messages on again. Only the push services of Google, Mozilla, Apple and Microsoft are called.
- Messages and the microphone need `https://` (or localhost).
- Approvals within two minutes become one message. At night messages wait until 7:00 in the time zone of the shop, small news is dropped.
- **Talking** uses the browser for speech. `app/Growth/Commands.php` understands pausing and starting one ad, and only prepares an approval.

## Facts and tasks

- An answer to "Is this true?" is kept on the product (`products.facts` and `not_true`), goes into every later request about it, and is not asked again. A shop sync never touches it.
- A task can belong to one person, who gets an e-mail. When that person leaves the workspace, the task is open to everyone again.
- Private notes of super admins live in `workspace_notes`. They are never part of a workspace's screens or export. A note with a due reminder shows on the Overview.

## Texts, stock and repeated research

- `App\Studio\Versions` keeps the last 20 wordings of a text (`content_versions`). Every change of wording must go through `Versions::keep`. A restored version is a draft and needs approval again.
- Comments (`content_comments`) stay inside the workspace. The note of a rejection becomes a comment, so the writer sees the reason.
- `App\Catalog\Stock` compares stock with the sales of the last 28 days. It says nothing before a shop has 14 days of orders or a product has sold 3 pieces. The hourly run writes one notice, and names the same product again after 14 days at the earliest. `standingStill()` lists products in stock without a sale for 60 days, only for shops whose orders go back that far.
- `App\Campaigns\Experiments` keeps small tests and what the owner saw. Finished ones go to the AI as `tried`.
- `App\Reports\Unusual` compares the orders of the last 7 days with the eight weeks before, once a day and without AI. It stays silent when a shop has not synced its orders within a day.
- `App\Platform\Opinions` decides when a person is asked for feedback and counts the answers for super admins.
- `App\Reports\Buyers` shows when, where and how people buy, from at least 30 orders together. Countries with fewer than 5 orders are never named. Shopify's buyer country is not read, because it needs a stricter customer data approval.
- `App\Platform\Permissions` names what a customer allowed at Shopify, Meta, Google and Pinterest. A new scope needs an entry there.
- `App\Reports\Progress` compares the month before a customer started with the months since (`month_figures`, `tenants.progress`). Typed figures count before counted ones, and a figure that does not cover the whole month stays unknown instead of 0.
- A research question with `repeat_at` runs again each month and saves what is different in `changes`. A workspace can repeat 5 questions.

## Keywords

- `App\Catalog\Keywords` keeps the words from research and from the team (`keywords`, at most 500 for each workspace). Listings get the 40 that fit the product best. A word somebody hid stays out, even when research finds it again.
- The page counts products that contain every part of a word. It never claims how often a word is searched, because nothing here measures that.

## Prices and ratings

- `App\Catalog\Prices` works out what stays of a price after cost (`products.unit_cost`), fees, shipping and tax (`tenants.pricing`). It only advises: nothing changes a price in a shop, and costs never go to an AI.
- `App\Studio\Ratings` keeps what people think of the AI's texts (`text_ratings`), including the reason of a rejection. The newest 8 remarks go into new requests as `team_remarks`. The team can take a remark out under Brand voice.
- Super admins see counts over all workspaces under Business, Text quality (`App\Platform\TextQuality`), never a text or a remark.

## Agencies

A plan with client workspaces lets its owner add one workspace per client under Settings, Clients. Clients follow the agency's plan and cycle and share its limits, while their data stays apart. If the plan also allows an own brand, clients see the agency's name and logo in the app and in e-mails. The sign-in page and password e-mails keep the platform's name.

## Old data

`growvia:clean` runs every night at 03:20 and deletes what is older than the months set at `/admin/settings/privacy`. 0 keeps it for good.

| Data | Default |
| --- | --- |
| Leads nobody works with | 24 months |
| Activity and notices | 24 months |
| AI records | 13 months |
| Customers, orders | Kept |

## Backups

Every night at 02:30 the database and the pictures are copied to `storage/app/backups`. The newest 7 are kept; change this at `/admin/settings/backups`. Every Sunday the newest copy is loaded into a temporary `<database>_restore_check` database, compared and removed. The result is on the Overview.

```bash
php artisan growvia:backup          # make one now
php artisan growvia:backup --check  # test the newest one
```

- Copy the folder off the server. A backup on the same disk is lost with it.
- `APP_KEY` is not included. Keep it elsewhere, or the saved provider keys cannot be read.
- The server needs `mysqldump` and `mysql`, or `pg_dump` and `psql`. The test also needs a database user that may create databases.

## Use and health

`/admin/business/health` shows how often store updates, publishing, automations and the agent worked, how fast store messages were handled, and which features workspaces use.

`App\Platform\Quiet` finds customers who stopped using the app (Overview and the **Last used** filter under Workspaces). It counts entries in the activity log that a person made, and work for a client counts for its agency.

## Broken connections

When a shop or channel refuses the saved connection, approved work waits and goes out after the same account is connected again (`Approvals::release`). It never goes to another place than the approved one. `App\Platform\Trouble` tells the customer once in the app and once by e-mail: at the next hourly run when the connection must be made again, and after a day when a shop only does not answer.

## Data from outside

- Every address a person, a shop or a search result supplies is opened with `App\Support\SafeHttp`. It refuses private networks, checks each redirect, and limits the size after unpacking.
- Links and pictures of products are kept only when they start with `http://` or `https://` (`SafeHttp::link`).
- Names and comments cannot turn into links in e-mails (`Markdown::withSecuredEncoding`).
- Pages never show a text that comes from the address bar.

## Limits under load

Limits are counted after a row lock (`PlanLimits::within()`, `PlanLimits::spend()`, `WorkflowEngine::start()`). MySQL runs with `READ COMMITTED`, as PostgreSQL does by default. With MySQL's own default, a count after the lock can come from old figures, and parallel jobs pass the limit.

Records of one shop are saved one after the other (`Catalog` locks the shop), and so are changes to one subscription (`Billing::refresh()`). A job whose worker was stopped cleans up in `interrupted()`: publishing is then marked as failed and never repeated by itself, because it may already have gone out.

## Start page, terms and privacy policy

Visitors see a start page with the plans at `/`. Its texts are under **Settings > Start page**. The terms and the privacy policy are published under **Settings > Terms and privacy** (`legal_texts`); a published text is never changed. `legal_acceptances` keeps who agreed to which version and when. After an important change everybody is asked once more when they open the app.

## Languages

`Prompts::LANGUAGES` lists the languages people can choose (also in `resources/js/tenant/types.ts`). A translation is a new draft that points to its original with `parent_id`. `Writer::numbers` warns when a price or size changed on the way. Translated product texts (`translated_listing`) are never sent to a shop.

## Failed jobs

`/admin/business/jobs` lists background jobs that gave up. `App\Platform\FailedJobs` decides which may run again: only those that cannot do something twice. New jobs have to be added there.

## Errors

`/admin/business/errors` lists errors of the app: pages, background jobs, commands and pages that crashed in a browser. `App\Platform\ErrorLog` keeps one row for each problem (`app_errors`), counts it, and opens it again if it happens after it was marked as solved. E-mail addresses, keys and database values are removed before saving. The log file in `storage/logs` still has every error in full. `UserError` is a message for the user and is not listed.

## Moving to PostgreSQL

Install `pdo_pgsql`, set `DB_CONNECTION=pgsql` with its host, port and credentials, then run `php artisan migrate`. This starts with an empty database; moving existing rows needs a separate data copy.

The app runs on PostgreSQL 18.

## Structure

| Folder | Content |
| --- | --- |
| `app/Agent` | The agent and its specialists |
| `app/Ai`, `app/Mail` | AI and e-mail clients with switching |
| `app/Stores`, `app/Channels` | Store and marketing connections |
| `app/Catalog`, `app/Leads`, `app/Workflows`, `app/Reports` | Products, buyers, automations, weekly reports |
| `app/Approvals` | The only way to an outside action |
| `app/Contacts`, `app/Pictures` | Customers and their consent, pictures and sizes |
| `app/Billing`, `app/Platform`, `app/Tenancy` | Payment cycles, settings, sign-in and support, workspace separation |
| `app/Http/Controllers/Tenant` | API under `/api` |
| `app/Http/Controllers/Admin` | API under `/api/admin` |
| `resources/js/tenant`, `resources/js/admin`, `resources/js/lib` | The two React apps and what they share |

Rules worth keeping:

- Tenant models are limited to the current workspace. A query without one throws instead of returning everything.
- Every status change of a lead goes through `Leads::move`, which keeps its history, tasks and automations in step.
- Outside actions run only through `Approvals`, with the content fixed when approval is requested.
- Before a listing is changed, the shop's own text is saved on the approval, so it can be undone (Shopify, WooCommerce, Etsy). An undo stops if the shop's text was changed since.
- AI calls run only through `AiRouter`, which counts plan credits, tokens and cost.
- Addresses typed by users are fetched only through `SafeHttp`, which blocks private networks.
