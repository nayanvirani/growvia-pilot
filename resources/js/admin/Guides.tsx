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
    amazon: {
        name: 'Amazon', about: 'Products, orders and prices', lead: 'Amazon checks you and your app first. Plan some weeks, and keep the report upload until then.', callback: true,
        before: [['Apply as a developer', ['Sign in to **Seller Central** or the **Solution Provider Portal** and open **Develop Apps**.', 'Fill in the **developer profile**. Say that you are a company that offers an app to other sellers.', 'Choose the roles **Product Listing**, **Pricing** and **Inventory and Order Tracking**. Do not ask for roles with personal data of buyers. The app does not need them.', 'Amazon asks how you protect data. Answer exactly what is true for your server.']], ['Create the app', ['After Amazon accepted you, press **Add new app client**.', 'API type: **SP API**. Choose the same roles.', 'Login address: the address of this app. Return address: the one in the next step.']]],
        where: 'The App ID starts with amzn1.sp.solution. The other two are behind **View** next to your app.', id: 'Client ID', secret: 'Client secret', test: 'Keep “still a draft” on and connect one real seller account. Then list the app in Amazon’s appstore and switch it off.',
        rules: ['While the app is a draft, only a few sellers can connect.', 'Amazon ends the secret after 180 days and writes to you before. Then paste the new one here.', 'Never ask customers for their own keys.'], fix: ['**Error MD1000:** the app is a draft. Keep the tick below on until it is published.', '**Error MD5101:** the return address at Amazon is a different one.'], tenant: 'amazon',
    },
    amazonads: {
        name: 'Amazon ads', about: 'Costs and sales of sponsored ads', lead: 'Separate from the Amazon shop connection. Amazon checks your application first.', callback: true,
        before: [['Create a sign-in app', ['Open **developer.amazon.com** and choose **Login with Amazon**.', 'Press **Create a New Security Profile**. Enter the name of this app and the address of your privacy text.', 'Open **Web Settings** of the new profile. The return address of the next step goes under **Allowed Return URLs**.']], ['Apply for the Amazon Ads API', ['Open **advertising.amazon.com** and look for **Amazon Ads API**, then apply for access.', 'Say that you offer a tool to other advertisers, and that it only reads reports.', 'After Amazon accepted you, assign the access to the sign-in app you created.']]],
        where: 'Both are in the security profile, under **Web Settings**.', id: 'Client ID', secret: 'Client secret', test: 'Connect one real ad account. The first figures can take an hour.',
        rules: ['One app works for all countries.', 'The app only reads. It never changes an ad at Amazon.'], fix: ['**unauthorized_client or invalid scope:** the Ads API access is not assigned to this sign-in app yet.', '**No ad accounts:** the person who signed in has no access to ads in that part of the world.'], tenant: 'amazonads',
    },
    flipkart: {
        name: 'Flipkart', about: 'Products, orders and prices', lead: 'Flipkart must accept you as a partner for apps.', callback: true,
        before: [['Register as a partner', ['Open the **Flipkart Partner Dashboard** and register.', 'Answer **Yes** to “Are you an API partner?”.', 'Never use the own access of a single seller for this. Flipkart can close such accounts.']], ['Wait for the check', ['Flipkart writes that its team contacts you within 72 hours.']], ['Create the app', ['Choose **Profile > Manage API Access > Create Application**.', 'Type of access: **third party application**.']]],
        where: 'Both are shown after you created the application.', id: 'Application ID', secret: 'Application secret', test: 'Connect one real seller first. Only then switch it on for everyone.', rules: ['Flipkart does not give orders from its own warehouses. Customers add those with a report.', 'Texts cannot be changed there by an app.'],
        fix: ['**Redirect address refused:** it must be the same letter by letter.', '**Invalid scope:** the application has no right to use the Seller API yet. Ask Flipkart.'], tenant: 'flipkart',
    },
    ebay: {
        name: 'eBay', about: 'Listings, orders and fees', lead: 'A free developer account. Usually ready within a day.', callback: true,
        before: [['Create a developer account', ['Register at **developer.ebay.com** and wait for the confirmation.', 'Under **Application Keys** create keys for **Production**.', 'eBay asks about account deletion notices. The app keeps no eBay user data of buyers, so you can choose the exemption if this is true for you.']]],
        after: [['Get the RuName', ['Next to your App ID open **User Tokens**, then **Get a Token from eBay via Your Application**.', 'Enter the return address from the step before as **Auth accepted URL**, and your privacy page.', 'eBay makes a short name from it, the **RuName**.']]],
        where: 'App ID and Cert ID are on the page **Application Keys**.', id: 'App ID (Client ID)', secret: 'Cert ID (Client secret)', test: 'Connect your own eBay account first.', rules: ['eBay limits calls a day. Ask for more under **Application growth check** when you have many customers.'],
        fix: ['**The page shows “invalid request”:** the RuName is wrong or belongs to the sandbox.', '**invalid_client:** the keys are for the sandbox. Use the Production keys.'], tenant: 'ebay',
    },
    mailbox: {
        name: 'Mailboxes of customers', about: 'For messages to companies', lead: 'Nothing to register. Each customer connects the own mailbox with a password of it.', before: [['Check your server', ['It must be able to open connections to the ports **465**, **587** and **993**. Many hosting companies block them, and some open them only in a larger plan.', 'This is separate from **E-mail**, where the e-mails of the app itself go out.']]], test: 'Connect your own mailbox in a workspace first, and write to a second address of yours. Answer it and wait 15 minutes.',
        rules: ['Every message is approved by a person. The agent cannot send one alone.', 'A customer can send at most 50 a day. When you switch this off, approved messages become tasks again.'], fix: ['**No customer can connect:** your server blocks the ports. Ask your hosting company.', '**One customer cannot connect:** most services want an app password. Microsoft usually refuses this kind of sign-in.'], tenant: 'mailbox',
    },
    indiamart: {
        name: 'IndiaMART', about: 'No key needed from you', lead: 'Nothing to register. Each customer with a paid package makes a key at IndiaMART.', before: [['Check your server', ['It must be able to reach **mapi.indiamart.com** over HTTPS.']]], test: 'Test it with one real customer first.',
        rules: [], fix: ['**A customer cannot connect:** free IndiaMART accounts have no key. Send them the steps on the customer side.'], tenant: 'indiamart',
    },
    webhooks: {
        name: 'Instant store updates', about: 'Changes arrive in seconds', lead: 'Without this, stores update once an hour. With it, changes arrive in seconds.', before: [], test: 'Change a price in a test store. It should appear here within a minute.',
        rules: ['The address must be reachable from the internet. A .test address does not work.', 'Connect stores again that were connected before you set this.'], fix: ['**Nothing arrives:** check that background jobs run and that a firewall does not block requests.'],
    },
    meta: {
        name: 'Meta', about: 'Facebook, Instagram and ad results', lead: 'For Facebook Pages, Instagram and ad results. About 30 minutes, plus Meta’s review.', callback: true,
        before: [['Create the app', ['Open **developers.facebook.com/apps/creation**.', 'Enter a name and contact e-mail.', 'Choose the use case **Manage everything on your Page**.', 'Pick your business portfolio and finish.']], ['Add the permissions', ['Open the use case and press **Customize**.', 'Add **pages_manage_posts** and **pages_read_engagement**.', 'Add **ads_read** for ad results. If it is not listed, add Meta’s ads use case as well.', 'Add **ads_management** only if customers may change ads from here.', 'For Instagram posts add **instagram_basic**, **instagram_content_publish**, **instagram_manage_insights** and **read_insights**.', 'For comments and messages add **pages_read_user_content**, **pages_manage_engagement**, **pages_manage_metadata** and **pages_messaging**. With Instagram also **instagram_manage_comments** and **instagram_manage_messages**.']]],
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
    const film = useGet<{ providers: { id: number; name: string; state: string }[] }>('/providers/video');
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
                            <Card title="Films, with automatic switching">{pool(film.data?.providers)}<Button to="/providers/video" kind="main">Manage film providers</Button></Card>
                            <Card title="E-mail, with automatic switching">{pool(mail.data?.providers)}<Button to="/providers/mail" kind="main">Manage e-mail providers</Button></Card>
                            <Card title="AI agent and leads"><Rows><Line title="AI agent" text="Sets up each workspace">{d.values.agent['growvia.agent.enabled'] ? d.search_ready ? <Pill tone="ok">On</Pill> : <Pill tone="wait">No web search</Pill> : <Pill>Off</Pill>}<Button to="/providers/agent">Manage</Button></Line>{line('directory')}{line('hubspot')}{line('mailbox')}</Rows></Card>
                            <Card title="Stores"><Rows>{['shopify', 'woocommerce', 'etsy', 'alibaba', 'webhooks'].map(line)}</Rows></Card>
                            <Card title="Marketplaces"><Rows>{['amazon', 'flipkart', 'ebay', 'indiamart'].map(line)}</Rows><Row><Button to="/providers/access">Where your applications stand</Button><Button to="/providers/rules">Rules of the platforms</Button></Row></Card>
                            <Card title="Marketing channels"><Rows>{['meta', 'google', 'amazonads', 'pinterest', 'mailchimp', 'klaviyo', 'linkedin', 'youtube'].map(line)}</Rows></Card>
                        </Grid>
                    );
                }}
            </Load>
        </Page>
    );
}

const STATES: [string, string][] = [['not_started', 'Not started'], ['waiting', 'Waiting for an answer'], ['accepted', 'Accepted'], ['refused', 'Refused']];
const APPLY: [string, string, string][] = [['amazon', 'Amazon', 'Developer profile and app'], ['flipkart', 'Flipkart', 'Partner account for apps'], ['ebay', 'eBay', 'Free developer account'], ['meesho', 'Meesho', 'No open way. Ask their partner team'], ['myntra', 'Myntra', 'No open way. Ask their partner team']];

/** How far each marketplace has accepted the app. */
export const Access = () => <Load q={useSettings()}>{(d) => <AccessForm key={JSON.stringify(d.values.access)} d={d} />}</Load>;

function AccessForm({ d }: { d: SettingsData }) {
    const s = useGroup('access', d.values.access);
    const on = (key: string) => !!d.status[key]?.enabled && d.status[key].configured;
    return (
        <Page title="Marketplace access" lead="Each marketplace must accept your app once. After that, all your customers can sign in." back={['Providers', '/providers']}>
            <How steps={['Apply at the marketplace. The steps are behind each button.', 'Write down here how far you are, so your team knows it too.', 'Enter the keys, test with one real seller, then switch it on for everyone.']} />
            <form className="flex flex-col gap-5" onSubmit={(e) => { e.preventDefault(); s.save(); }}>
                <Card title="Where you stand">
                    <Rows>
                        {APPLY.map(([key, name, what]) => (
                            <li key={key} className="grid items-center gap-3 py-3.5 first:pt-0 last:pb-0 md:grid-cols-[1.4fr_1fr_1fr_6rem]">
                                <div><b>{name}</b><Mut small>{what}</Mut></div>
                                <Select label={`State at ${name}`} {...s.at(`access.${key}`)} options={STATES} />
                                <div><Mut small>Customers see</Mut><Pill tone={on(key) ? 'ok' : 'off'}>{on(key) ? 'Connect' : 'Report upload'}</Pill></div>
                                {GUIDES[key] ? <Button to={`/providers/${key}`} label={`Steps for ${name}`}>Steps</Button> : <span />}
                            </li>
                        ))}
                        <Line title="IndiaMART" text="Nothing to apply for. Each customer has a key"><Pill tone={on('indiamart') ? 'ok' : 'off'}>{on('indiamart') ? 'On' : 'Off'}</Pill><Button to="/providers/indiamart" label="Steps for IndiaMART">Steps</Button></Line>
                    </Rows>
                    <Button submit kind="main" busy={s.busy} disabled={!s.changed}>Save</Button>
                </Card>
            </form>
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
                {name === 'amazon' && <><Field label="App ID" {...s.at('amazon.app_id')} placeholder="amzn1.sp.solution." autoComplete="off" /><Check label="The app is still a draft at Amazon" hint="Switch this off when Amazon has published it" value={s.value('amazon.draft')} onValue={(v) => s.set('amazon.draft', v)} /></>}
                {name === 'ebay' && <Field label="RuName" {...s.at('ebay.ru_name')} hint="From step 3, not the web address" autoComplete="off" />}
                {name === 'alibaba' && <><Note tone="wait">We could not confirm these two addresses in official documents. Compare them with your app console.</Note><Grid min={260}><Field label="API gateway" type="url" {...s.at('alibaba.gateway')} /><Field label="Authorization page" type="url" {...s.at('alibaba.authorize_url')} /></Grid></>}
                {name === 'pinterest' && <Field label="API address" type="url" {...s.at('pinterest.base_url')} hint="Leave it as it is, unless Pinterest gives you another one" />}
                {name === 'google' && <Check label="Also read Google Ads results" hint="Needs Google Ads access, see step 2. Analytics works without it" value={s.value('google.ads')} onValue={(v) => s.set('google.ads', v)} />}
                {name === 'google' && <Check label="Read search words from Search Console" hint="Needs the Search Console API and the permission webmasters.readonly in your app. Customers must connect again afterwards" value={s.value('google.search')} onValue={(v) => s.set('google.search', v)} />}
                {['google', 'meta'].includes(name) && <Check label="Customers may change and start ads from here" hint={name === 'meta' ? 'Switch off or on, daily budget and new campaigns, after approval. Each part can be switched off under Features. Needs ads_management, which Meta reviews. Customers must connect again afterwards' : 'Switch off or on, daily budget and new campaigns, after approval. Each part can be switched off under Features. Works only together with Google Ads results'} value={s.value(`${name}.ads_write`)} onValue={(v) => s.set(`${name}.ads_write`, v)} />}
                {name === 'meta' && <Check label="Posts on Instagram" hint="Needs the Instagram permissions of step 2, which Meta reviews. Customers must connect again afterwards" value={s.value('meta.instagram')} onValue={(v) => s.set('meta.instagram', v)} />}
                {name === 'meta' && <Check label="Comments and messages" hint="Read them here and answer after approval. Needs the permissions of step 2, which Meta reviews. Customers must connect again afterwards" value={s.value('meta.inbox')} onValue={(v) => s.set('meta.inbox', v)} />}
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
