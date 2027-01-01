import { useParams } from 'react-router-dom';
import { useGet, useSend } from '../lib/api';
import { toast } from '../lib/feedback';
import { Bullets, Button, Card, Check, CopyLine, Field, Grid, How, Line, Load, Mut, Note, Page, Pill, Rich, Row, Rows, Select, Split, Steps, type Step } from '../lib/ui';
import { useGroup, useSettings, type SettingsData, type Values } from './shared';

type Guide = {
    name: string; about: string; lead: string; callback?: boolean; /** Steps before the return address, and after it. */ before: [string, string[]][]; after?: [string, string[]][];
    where?: string; once?: boolean; id?: string; secret?: string; test: string; rules: string[]; fix: string[]; tenant?: string;
};

const GUIDES: Record<string, Guide> = {
    shopify: {
        name: 'Shopify', about: 'Products and orders', lead: 'About 20 minutes, plus Shopify’s own review.', callback: true,
        before: [['Create the app', ['Open **dev.shopify.com/dashboard** and choose **Apps**.', 'Press **Create app**, then **Start from Dev Dashboard**.', 'Give it a name and press **Create**.']]],
        after: [['Fill in the version page', ['App URL: the address of this app.', 'Scopes: **read_products, write_products, read_orders**', 'Press **Release**.']], ['Choose public distribution', ['Public distribution lets many shops install the app.', 'Custom distribution works for one shop only. This choice cannot be changed later.']]],
        where: 'In the app, open **Settings** and copy both from the Credentials card.', id: 'Client ID', secret: 'Client secret', test: 'Connect a development store from a sample workspace first.',
        rules: ['Shopify reviews public apps and charges a one-time registration fee.', 'Order data counts as protected customer data and needs approval.', 'Your address must use HTTPS.'], fix: ['**Redirect address not allowed:** compare it letter by letter with step 2.', '**Missing permission:** release a new version with the scopes. Shops must approve the change.'], tenant: 'shopify',
    },
    woocommerce: {
        name: 'WooCommerce', about: 'No key needed from you', lead: 'Nothing to register. Each shop owner makes a key in their own WordPress.', before: [['Check your server', ['It must be able to reach shops over HTTPS.', 'Shops on private or local addresses are refused for safety.']]], test: 'Ready at once.',
        rules: [], fix: ['**A shop cannot connect:** send them the WooCommerce steps on the tenant side.'], tenant: 'woocommerce',
    },
    etsy: {
        name: 'Etsy', about: 'Needs commercial access', lead: 'Check your access first. New developers may have to wait.', callback: true,
        before: [['Check that you can get commercial access', ['Your customers’ shops need **Commercial Access**.', 'Etsy gives it only to an approved Personal App, and no longer accepts new Personal Apps.', 'No Personal App yet? Ask Etsy developer support before you promise this to customers.']], ['Request it', ['Open **Apps You’ve Made** at etsy.com/developers.', 'Press **Request Commercial Access** next to your app. Etsy reviews it by hand.']]],
        where: 'Both are on the **Your Apps** page.', id: 'Keystring', secret: 'Shared secret', test: 'Customers can import a CSV file until this is approved.',
        rules: ['The return address must start with https://', 'Etsy requires a trademark line in the app. It is shown on the tenant’s Etsy page.'], fix: ['**Return address rejected:** upper and lower case must match, with no slash at the end.'], tenant: 'etsy',
    },
    alibaba: {
        name: 'Alibaba.com', about: 'Products only', lead: 'Products only. Alibaba.com offers no order list for sellers.', callback: true, before: [['Get an approved app', ['Sign in to the Alibaba.com open platform with your company account.', 'Create an app and wait for approval.']]],
        where: 'Usually under **Basic configuration** in the app console.', id: 'App key', secret: 'App secret', test: 'Test with one seller account first.', rules: ['Access depends on your account and region.'],
        fix: ['**Sign-in page does not open:** the authorization address is probably different for your app.'], tenant: 'alibaba',
    },
    webhooks: {
        name: 'Instant store updates', about: 'Changes arrive in seconds', lead: 'Without this, stores update once an hour. With it, changes arrive in seconds.', before: [], test: 'Change a price in a test store. It should appear here within a minute.',
        rules: ['The address must be reachable from the internet. A .test address does not work.', 'Connect stores again that were connected before you set this.'], fix: ['**Nothing arrives:** check that background jobs run and that a firewall does not block requests.'],
    },
    meta: {
        name: 'Meta', about: 'Facebook Pages and ad results', lead: 'For Facebook Pages and ad results. About 30 minutes, plus Meta’s review.', callback: true,
        before: [['Create the app', ['Open **developers.facebook.com/apps/creation**.', 'Enter a name and contact e-mail.', 'Choose the use case **Manage everything on your Page**.', 'Pick your business portfolio and finish.']], ['Add the permissions', ['Open the use case and press **Customize**.', 'Add **pages_manage_posts** and **pages_read_engagement**.', 'Add **ads_read** for ad results. If it is not listed, add Meta’s ads use case as well.', 'Add **ads_management** only if customers may change ads from here.']]],
        where: 'Open the app’s basic settings to find both.', id: 'App ID', secret: 'App secret', test: 'Until review is finished, only people with a role in your app can connect.',
        rules: ['Become a **Tech Provider** and complete business verification.', 'Submit each permission under **Review > App Review**.', 'Add an icon, a privacy policy address and a data deletion address, then press **Publish**.'],
        fix: ['**Return address:** it goes under Facebook Login for Business > Settings. Use Check URI.', '**No Pages appear:** the person needs permission to create content on the Page.'], tenant: 'meta',
    },
    google: {
        name: 'Google', about: 'Analytics, search words and Ads', lead: 'One project for Analytics, Search Console and Google Ads.', callback: true,
        before: [['Create a project and switch on the APIs', ['Open **console.cloud.google.com** and create a project.', 'Enable **Google Analytics Data API** and **Google Analytics Admin API**.', 'Enable **Google Ads API** if you want ad results.', 'Enable **Google Search Console API** if you want search words.']], ['Apply for Google Ads access', ['Open the **Google Ads API Overview** page in Cloud Console and apply for **Explorer** access.', 'A developer token is no longer needed. Google ended them on 9 September 2026.']], ['Register the app', ['Open **Google Auth Platform** and press **Get started**.', 'App information: your product name and support e-mail.', 'Audience: choose **External**. Internal works only for people in your own Google Workspace.', 'Contact information: your e-mail. Accept the policy and press **Create**.', 'Open **Audience > Test users** and add every Google account that will test. Others are refused until you publish the app.']], ['Create the sign-in client', ['Open **Google Auth Platform > Clients**.', 'Press **Create client** and choose **Web application**.', 'The return address of the next step goes under **Authorized redirect URIs**.']]],
        where: 'Google shows the secret only once. Copy it before you close the window.', once: true, id: 'Client ID', secret: 'Client secret', test: 'New return addresses can take from 5 minutes to a few hours to work.',
        rules: ['While the app is in **Testing**, Google ends each connection after 7 days. Press **Publish app** under Audience before launch.', 'Google verifies apps that read Analytics or Ads data for other people.', 'Explorer access allows 2,880 operations a day. Apply for Basic when you need more.'], fix: ['**redirect_uri_mismatch:** the address differs from the one shown above.', '**Not approved for production:** the project still has Test access.'], tenant: 'google',
    },
    pinterest: {
        name: 'Pinterest', about: 'Pins on boards', lead: 'Start with trial access, then upgrade.', callback: true, before: [['Ask for trial access', ['Sign in to **developers.pinterest.com** with a business account.', 'Open **My apps** and press **Connect app**.', 'Fill in the form and wait for the e-mail. The name must not contain “Pinterest”.']]],
        where: 'After approval both are on **My apps**.', id: 'App ID', secret: 'App secret key', test: 'With trial access, Pins are visible only to the person who made them.', rules: ['Press **Upgrade** on the app card.', 'Upload a video that shows signing in and creating a Pin.'],
        fix: ['**Return address:** My apps > Manage > Configure > Redirect URIs.', '**No Upgrade button:** it appears only when the app is eligible.'], tenant: 'pinterest',
    },
    mailchimp: {
        name: 'Mailchimp', about: 'E-mail campaigns', lead: 'For customers’ e-mail campaigns. About 5 minutes, no review step.', callback: true, before: [['Register the app', ['In Mailchimp open **Account > Extras > Registered apps**.', 'Press **Register An App** and fill in the form.']]],
        where: 'The secret is shown only once, at the bottom of the page after you press **Create**.', once: true, id: 'Client ID', secret: 'Client secret', test: 'Customers can connect right away.', rules: ['Customers may only e-mail people who agreed to it. Mailchimp adds the unsubscribe link.'],
        fix: ['**Lost the secret:** press Edit on the app, then Rotate. The old one stops working.'], tenant: 'mailchimp',
    },
    klaviyo: {
        name: 'Klaviyo', about: 'E-mail campaigns', lead: 'For customers who send their e-mails with Klaviyo. About 15 minutes, plus Klaviyo’s review.', callback: true,
        before: [['Create the app', ['Sign in to Klaviyo and open **Integrations > Developers > Manage apps**.', 'Press **Create app** and give it a name.', 'Copy the client ID and the secret.']]],
        after: [['Add the permissions', ['accounts:read, campaigns:read, campaigns:write', 'lists:read, lists:write, metrics:read', 'profiles:read, profiles:write', 'templates:read, templates:write']]],
        where: 'The secret is shown only once. Copy it before you leave the page.', once: true, id: 'Client ID', secret: 'Client secret', test: 'Connect your own Klaviyo account first and send an e-mail to a list with only you in it.',
        rules: ['Until Klaviyo has reviewed your app, only a few accounts can connect.', 'Adding a customer never changes their consent in Klaviyo. People who unsubscribed there get nothing.'], fix: ['**Invalid scope:** the permissions of the app must match the list in step 3.', '**Return address refused:** compare it letter by letter.'], tenant: 'klaviyo',
    },
    linkedin: {
        name: 'LinkedIn', about: 'Posts on company Pages', lead: 'LinkedIn checks every app. Plan a few weeks for the review.', callback: true,
        before: [['Create the app', ['Open **linkedin.com/developers** and press **Create app**.', 'Choose the LinkedIn Page of your own company and verify it under **Settings**.']], ['Ask for access', ['Open **Products** and request the **Community Management API**.', 'Fill in the form. Say that customers publish posts on their own Pages after approving them.']]],
        where: 'Both are in your app under **Auth**.', id: 'Client ID', secret: 'Primary client secret', test: 'Connect your own Page first and publish one post.', rules: ['The app needs the permissions **rw_organization_admin** and **w_organization_social**. They come with the Community Management API.', 'Each API version works for about a year. LinkedIn writes to you before it ends. Then change the number under Version settings.'],
        fix: ['**Unauthorized scope:** LinkedIn has not approved the product yet.', '**Return address refused:** add it under Auth, OAuth 2.0 settings.'], tenant: 'linkedin',
    },
    youtube: {
        name: 'YouTube', about: 'Upload finished videos', lead: 'Uses Google Cloud. You can use the same project as for Google.', callback: true,
        before: [['Switch on the API', ['Open **console.cloud.google.com** and choose your project.', 'Under **APIs & Services > Library** switch on the **YouTube Data API v3**.']], ['Add the permissions', ['Open **Google Auth Platform > Data Access**.', 'Add **youtube.upload** and **youtube.readonly**.', 'Under **Clients** create a client of the type **Web application**, or use the one you have.']]],
        where: 'Both are shown under **Clients**. The secret is shown only once.', once: true, id: 'Client ID', secret: 'Client secret', test: 'Upload a short video to your own channel first.', rules: ['Until Google has checked your project, every uploaded video stays **private**. Ask for the check with the form “YouTube API Services, Audit and Quota Extension”.', 'Google also verifies the sign-in, because youtube.upload is a sensitive permission.', 'Each project may upload only a limited number of videos a day. You see the number under **Quotas**.'],
        fix: ['**The video is private:** the check above is not finished.', '**Quota exceeded:** wait until the next day or ask Google for more.', '**redirect_uri_mismatch:** the address differs from the one shown above.'], tenant: 'youtube',
    },
    hubspot: {
        name: 'HubSpot', about: 'Companies for the sales team', lead: 'Sends companies from the Lead Finder to HubSpot. About 15 minutes.', callback: true,
        before: [['Create the app', ['Open a free HubSpot developer account at **developers.hubspot.com**.', 'Create an app that signs in with **OAuth** and may be installed in any account.']]],
        after: [['Add the permissions', ['oauth', 'crm.objects.companies.read', 'crm.objects.companies.write']]],
        where: 'Both are on the **Auth** page of your app.', id: 'Client ID', secret: 'Client secret', test: 'Connect a test account and send one company.', rules: ['HubSpot limits how many accounts can install an app before it is listed in its marketplace. Check the limit before you start selling.', 'The app never deletes or replaces anything in HubSpot.'],
        fix: ['**Scopes do not match:** the permissions of the app must match the list above.', '**Return address refused:** compare it letter by letter.'], tenant: 'hubspot',
    },
    directory: {
        name: 'Business directory', about: 'OpenStreetMap search', lead: 'Lets workspaces search shops listed in OpenStreetMap.', before: [['Choose an Overpass server', ['The main public server does not allow commercial apps.', 'Run your own, or use a hosting service that allows it.']]], test: 'Search for gift shops in one city to check it.',
        rules: ['Keep the OpenStreetMap credit line visible. The app shows it for you.'], fix: ['**Too large:** ask people to add a city.'],
    },
};
const rich = (items: string[]) => <Bullets items={items.map((x) => <Rich>{x}</Rich>)} />;

export function Providers() {
    const q = useSettings();
    const ai = useGet<{ providers: { id: number; name: string; state: string }[] }>('/providers/ai');
    const mail = useGet<{ providers: { id: number; name: string; state: string }[] }>('/providers/mail');
    const image = useGet<{ providers: { id: number; name: string; state: string }[] }>('/providers/image');
    const words: Record<string, [string, 'ok' | 'info' | 'wait' | 'off']> = { in_use: ['In use', 'ok'], ready: ['Ready', 'info'], resting: ['Resting', 'wait'], off: ['Off', 'off'] };
    return (
        <Page title="Providers" lead="Set each one up once. Then every workspace can connect with a click.">
            <How steps={['Create an app or key at the provider. Each page here shows where to click.', 'Paste the keys here.', 'Switch it on for workspaces.']} />
            <Load q={q}>
                {(d) => {
                    const line = (key: string) => {
                        const g = GUIDES[key];
                        const s = d.status[key];
                        const hook = key === 'webhooks' ? !!d.values.webhooks['growvia.webhook_base_url'] : null;
                        const [text, tone] = hook !== null ? (hook ? ['On', 'ok'] as const : ['Off', 'off'] as const) : s.enabled && s.configured ? ['On', 'ok'] as const : s.enabled ? ['Keys missing', 'wait'] as const : ['Off', 'off'] as const;
                        return <Line key={key} title={g.name} text={g.about}><Pill tone={tone}>{text}</Pill><Button to={`/providers/${key}`} label={`${tone === 'ok' ? 'Manage' : 'Set up'} ${g.name}`}>{tone === 'ok' ? 'Manage' : 'Set up'}</Button></Line>;
                    };
                    const pool = (list?: { id: number; name: string; state: string }[]) => list?.length ? <Rows>{list.map((p, i) => <Line key={p.id} title={`${i + 1}. ${p.name}`}><Pill tone={words[p.state][1]}>{words[p.state][0]}</Pill></Line>)}</Rows> : <Mut>None yet.</Mut>;
                    return (
                        <Grid min={420}>
                            <Card title="AI, with automatic switching">{pool(ai.data?.providers)}<Button to="/providers/ai" kind="main">Manage AI providers</Button></Card>
                            <Card title="Pictures, with automatic switching">{pool(image.data?.providers)}<Button to="/providers/image" kind="main">Manage picture providers</Button></Card>
                            <Card title="E-mail, with automatic switching">{pool(mail.data?.providers)}<Button to="/providers/mail" kind="main">Manage e-mail providers</Button></Card>
                            <Card title="AI agent and leads"><Rows><Line title="AI agent" text="Sets up each workspace">{d.values.agent['growvia.agent.enabled'] ? d.search_ready ? <Pill tone="ok">On</Pill> : <Pill tone="wait">No web search</Pill> : <Pill>Off</Pill>}<Button to="/providers/agent">Manage</Button></Line>{line('directory')}{line('hubspot')}</Rows></Card>
                            <Card title="Stores"><Rows>{['shopify', 'woocommerce', 'etsy', 'alibaba', 'webhooks'].map(line)}</Rows></Card>
                            <Card title="Marketing channels"><Rows>{['meta', 'google', 'pinterest', 'mailchimp', 'klaviyo', 'linkedin', 'youtube'].map(line)}</Rows></Card>
                        </Grid>
                    );
                }}
            </Load>
        </Page>
    );
}

export function Setup() {
    const { name = '' } = useParams();
    const q = useSettings();
    if (!GUIDES[name]) return <Page title="This provider is not known" back={['Providers', '/providers']} />;
    return <Load q={q}>{(d) => <SetupPage key={name} name={name} d={d} />}</Load>;
}

function SetupPage({ name, d }: { name: string; d: SettingsData }) {
    const g = GUIDES[name];
    const s = useGroup(name, d.values[name]);
    const { send, busy } = useSend<{ message: string }>();
    const steps: Step[] = g.before.map(([title, list]) => ({ title, body: rich(list), state: 'now' }));
    const secure = d.address.startsWith('https://');
    if (g.callback) steps.push({ title: 'Add this return address at the provider', state: 'now', body: <><CopyLine label="Copy it exactly, with no slash at the end" value={`${d.address}/integrations/${name}/callback`} />{!secure && <Note tone="wait">This address does not start with https://, so the provider will probably refuse it. Do this step on your live server.{name === 'google' && ' To test on this computer, Google also accepts http://localhost:8000/integrations/google/callback. Open the app at http://localhost:8000 then.'}</Note>}</> });
    g.after?.forEach(([title, list]) => steps.push({ title, body: rich(list), state: 'now' }));
    if (g.id) {
        steps.push({
            title: 'Paste the keys here', state: d.status[name].configured ? 'done' : 'now',
            body: <>
                {g.once ? <Note tone="wait"><Rich>{g.where!}</Rich></Note> : <p><Rich>{g.where!}</Rich></p>}
                <Grid min={240}><Field label={g.id} {...s.at(`${name}.client_id`)} autoComplete="off" /><Field label={g.secret!} {...s.at(`${name}.client_secret`)} hint="Encrypted, and never shown again" /></Grid>
                {name === 'alibaba' && <><Note tone="wait">We could not confirm these two addresses in official documents. Compare them with your app console.</Note><Grid min={260}><Field label="API gateway" type="url" {...s.at('alibaba.gateway')} /><Field label="Authorization page" type="url" {...s.at('alibaba.authorize_url')} /></Grid></>}
                {name === 'pinterest' && <Field label="API address" type="url" {...s.at('pinterest.base_url')} hint="Leave it as it is, unless Pinterest gives you another one" />}
                {name === 'google' && <Check label="Also read Google Ads results" hint="Needs Google Ads access, see step 2. Analytics works without it" value={s.value('google.ads')} onValue={(v) => s.set('google.ads', v)} />}
                {name === 'google' && <Check label="Read search words from Search Console" hint="Needs the Search Console API and the permission webmasters.readonly in your app. Customers must connect again afterwards" value={s.value('google.search')} onValue={(v) => s.set('google.search', v)} />}
                {['google', 'meta'].includes(name) && <Check label="Customers may change ads from here" hint={name === 'meta' ? 'Switch off or on and daily budget, after approval. Needs ads_management, which Meta reviews. Customers must connect again afterwards' : 'Switch off or on and daily budget, after approval. Works only together with Google Ads results'} value={s.value(`${name}.ads_write`)} onValue={(v) => s.set(`${name}.ads_write`, v)} />}
                {name === 'youtube' && <Field label="Largest video in MB" type="number" min={10} max={2000} {...s.at('youtube.max_mb')} hint="The file waits on your server until it is online. Each workspace can have five waiting" />}
                {name === 'shopify' && <Check label="Recognise returning customers" hint="Needs Shopify’s approval for protected customer data (name and e-mail) and the scope read_customers in your app version. Shops must connect again afterwards. Without it, everything else works" value={s.value('shopify.customers')} onValue={(v) => s.set('shopify.customers', v)} />}
                {['shopify', 'meta', 'google', 'klaviyo', 'linkedin', 'hubspot'].includes(name) && (
                    <details><summary className="link min-h-8 w-fit">Version settings</summary><div className="flex flex-col gap-3.5 pt-3">
                        <Field label="API version" {...s.at(name === 'google' ? 'google.ads_version' : `${name}.version`)} hint="Change it only when the provider ends the old version" />
                        {name === 'shopify' && <Field label="Scopes" {...s.at('shopify.scopes')} hint="Must match the version you released" />}
                    </div></details>
                )}
            </>,
        });
    }
    if (name === 'webhooks') steps.push({ title: 'Enter your public address', state: 'now', body: <Field label="Public HTTPS address" type="url" {...s.at('webhook_base_url')} placeholder={secure ? d.address : 'https://your-domain.com'} hint="Empty switches it off" /> });
    if (name === 'directory') steps.push({ title: 'Enter its address', state: 'now', body: <><Field label="Overpass address" type="url" {...s.at('directory.endpoint')} placeholder="https://.../api/interpreter" /><Button busy={busy} disabled={s.changed} onClick={() => send({ path: '/test/directory', then: (r) => toast(r.message) })}>Test the directory</Button>{s.changed && <Mut small>Save first, then test.</Mut>}</> });
    steps.push({
        title: name === 'webhooks' ? 'Save' : 'Switch it on',
        body: <>
            {name !== 'webhooks' && <Check label="Available to workspaces" value={s.value(`${name}.enabled`)} onValue={(v) => s.set(`${name}.enabled`, v)} />}
            <Row><Button submit kind="main" busy={s.busy} disabled={!s.changed}>Save</Button>{g.tenant && <Button href={`${location.origin}/connect/${g.tenant}`}>See the customer’s steps</Button>}</Row>
            <Mut>{g.test}</Mut>
        </>,
    });
    return (
        <Page title={`Set up ${g.name}`} lead={g.lead} back={['Providers', '/providers']}>
            <Split side={<>{g.rules.length > 0 && <Card title="Before customers can use it">{rich(g.rules)}</Card>}<Card title="If something goes wrong">{rich(g.fix)}</Card></>}>
                <form onSubmit={(e) => { e.preventDefault(); s.save(); }}><Steps steps={steps} /></form>
            </Split>
        </Page>
    );
}

/* ---------- the AI agent ---------- */
export const AgentSettings = () => <Load q={useSettings()}>{(d) => <AgentForm values={d.values.agent} d={d} />}</Load>;

function AgentForm({ values, d }: { values: Values; d: SettingsData }) {
    const g = useGroup('agent', values);
    const ai = useGet<{ providers: { enabled: boolean }[] }>('/providers/ai').data?.providers.filter((p) => p.enabled).length ?? 0;
    const { send, busy } = useSend<{ message: string }>();
    const how = g.value('agent.search');
    return (
        <Page title="AI agent" lead="One master agent sets up every workspace. Decide what it may use and how much it may cost." back={['Providers', '/providers']}>
            <form onSubmit={(e) => { e.preventDefault(); g.save(); }}>
                <Split side={
                    <>
                        <Card title="Limits">
                            <Field label="AI credits for one full setup, at most" type="number" min={5} {...g.at('agent.max_credits')} required />
                            <Field label="Cost for one full setup, at most, USD" type="number" min={0} step="0.01" {...g.at('agent.max_cost')} required />
                            <Field label="Setups at the same time" type="number" min={1} {...g.at('agent.max_parallel')} hint="Others wait in line" required />
                        </Card>
                        <Card title="Rules for every workspace">
                            <Bullets items={['Never publish, send or spend without the approval the tenant chose', 'Show the source of every fact', 'Never invent companies, contacts or numbers', 'Mark guesses as guesses']} />
                            <Mut>These are built in and cannot be switched off.</Mut>
                        </Card>
                    </>
                }>
                    <Card title="What it needs">
                        <Rows>
                            <Line title="AI provider" text={ai > 1 ? `${ai} connected, switching is on` : ai ? '1 connected, no backup yet' : 'Without one it uses simple templates'}><Pill tone={ai ? 'ok' : 'bad'}>{ai ? 'Ready' : 'Missing'}</Pill><Button to="/providers/ai">Open</Button></Line>
                            <Line title="Web search" text="To find keywords and similar shops"><Pill tone={d.search_ready ? 'ok' : 'wait'}>{d.search_ready ? 'Ready' : 'Missing'}</Pill></Line>
                            <Line title="Business directory" text="To find buyers"><Pill tone={d.status.directory.enabled && d.status.directory.configured ? 'ok' : 'wait'}>{d.status.directory.enabled && d.status.directory.configured ? 'Ready' : 'Missing'}</Pill><Button to="/providers/directory">Open</Button></Line>
                        </Rows>
                        <Mut>Steps with something missing are left out. The tenant sees why.</Mut>
                        <Check label={<b>The AI agent is on</b>} value={g.value('agent.enabled')} onValue={(v) => g.set('agent.enabled', v)} />
                    </Card>
                    <Card title="Web search">
                        <Select label="Search with" {...g.at('agent.search')} options={[['off', 'No web search'], ['ai', 'The web search of Anthropic, billed by Anthropic'], ['brave', 'Brave Search'], ['tavily', 'Tavily'], ['searxng', 'Your own SearXNG server']]} />
                        {how === 'ai' && <Note>Add Anthropic under AI providers first. Its key is used for searching.</Note>}
                        {['brave', 'tavily'].includes(how) && <Field label="Search key" {...g.at('agent.search_key')} hint={how === 'brave' ? 'Create one at brave.com/search/api' : 'Create one at tavily.com'} />}
                        {how === 'searxng' && <Field label="SearXNG address" type="url" {...g.at('agent.search_url')} placeholder="https://" hint="The server must allow answers in JSON format" />}
                        <Row><Button busy={busy} disabled={g.changed || how === 'off'} onClick={() => send({ path: '/test/search', then: (r) => toast(r.message) })}>Test the search</Button>{g.changed && <Mut small>Save first, then test.</Mut>}</Row>
                    </Card>
                    <Card title="If a step fails"><p>The agent tries the next AI provider, then goes on with the other steps. The tenant sees what is missing and can press <b>Try again</b>.</p></Card>
                    <Button submit kind="main" busy={g.busy} disabled={!g.changed}>Save</Button>
                </Split>
            </form>
        </Page>
    );
}
