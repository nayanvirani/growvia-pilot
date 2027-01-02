import { useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { download, useGet, useSend } from '../lib/api';
import { ask, toast } from '../lib/feedback';
import { useForm } from '../lib/form';
import { many, number, when } from '../lib/format';
import { Bullets, Button, Card, Field, Files, Grid, How, Load, Mut, Note, Page, Pill, Rich, Row, Select, Split, Steps, Table, type Step } from '../lib/ui';
import { GUIDES, rich, type Guide } from './guides';
import { IndiaMartKey } from './Enquiries';
import { MailboxCard, MailboxForm } from './Mailbox';
import { MarketCards } from './Markets';
import { useMe } from './me';
import { AreaTabs, Status } from './shared';
import { PROVIDERS } from './types';

type Allowed = { name: string; ok: boolean }[] | null;
type Store = { id: number; mode: string; platform: string; name: string; domain: string | null; status: string; products_count: number; last_synced_at: string | null; allowed: Allowed; integration: { health: string; last_error: string | null; checked_at: string | null } | null };
type Choice = { id: string; name: string };
type Channel = { id: number; provider: string; name: string; status: string; options: Record<string, Choice[]> | null; selected: Record<string, string | null> | null; last_error: string | null; synced_at: string | null; allowed: Allowed };
type SyncRun = { id: number; store_id: number; resource: string; status: string; processed: number; error: string | null; created_at: string; store: { name: string } | null };
type State = { countries: Record<string, string>; problem: { provider: string; text: string } | null; providers: Record<string, boolean>; stores: Store[]; channels: Channel[]; history: SyncRun[]; waiting: Record<string, number> };

/** Marketplaces that work with reports until they are connected. */
const MARKETS = ['amazon', 'flipkart', 'ebay'];

const loading = (d?: State) => (d?.history.some((h) => ['queued', 'running', 'retrying'].includes(h.status)) ? 3000 : (false as const));
const useConnections = () => useGet<State>('/connect', loading);
const ready = (d: State, provider: string) => provider === 'csv' || !!d.providers[provider];

/** Figures older than two days mean that an account answers slowly or not at all. */
const old = (at: string | null) => !!at && Date.now() - new Date(at).getTime() > 2 * 864e5;
const May = ({ of }: { of: string }) => <span className="text-sm">{GUIDES[of]?.may.join('. ')}</span>;

const Missing = ({ of }: { of: Allowed }) => (of?.some((a) => !a.ok) ? <Pill tone="wait">Permission missing</Pill> : null);

/** What the person ticked at the other website. Only shown when that website tells us. */
function Permissions({ of, name }: { of: Allowed; name: string }) {
    if (!of) return null;
    return (
        <div className="flex flex-col gap-2">
            <b>What you allowed</b>
            <ul className="flex flex-col gap-1.5">{of.map((a) => <li key={a.name} className="flex flex-wrap items-center gap-2"><Pill tone={a.ok ? 'ok' : 'wait'}>{a.ok ? 'Allowed' : 'Not allowed'}</Pill>{a.name}</li>)}</ul>
            {of.some((a) => !a.ok) && <Note tone="wait">The parts marked “Not allowed” will not work. To allow them, connect {name} again below and leave every box ticked.</Note>}
        </div>
    );
}

export function Integrations() {
    const { can, has } = useMe();
    const edit = can('stores.manage');
    const q = useConnections();
    const { send, now } = useSend();
    return (
        <Page title="Integrations" lead="What works, what each account may do, and how old the figures are.">
            <AreaTabs area="connect" open="/connect" />
            <How steps={['Pick a card and read what you need.', 'Sign in there and approve. You type your password only on their website.', 'You come back here. Products or results load by themselves.']} />
            {!edit && <Note>An owner or admin can connect accounts. You can see what is connected.</Note>}
            <Load q={q}>
                {(d) => {
                    const rows = [
                        ...d.stores.map((s) => [
                            <>{s.name}<span className="text-mut block text-sm font-normal">{PROVIDERS[s.platform]}</span></>, <><Status of={s.status} /> <Missing of={s.allowed} /></>, <>{when(s.last_synced_at) || 'Not yet'} {s.status === 'connected' && s.mode === 'live' && old(s.last_synced_at) && <Pill tone="wait">Slow</Pill>}<span className="text-mut block text-sm">{many(s.products_count, 'product')}</span></>, s.mode === 'file' && !GUIDES[s.platform]?.may ? <span className="text-sm">Keep the figures from your reports</span> : <May of={s.platform} />,
                            edit && (s.status !== 'connected' ? <Button to={`/connect/${s.platform}`}>Fix it</Button> : s.platform === 'csv' ? <Button to="/connect/csv">Upload again</Button> : s.mode === 'file' && s.platform !== 'web' ? <Button to={`/connect/report/${s.platform}`}>Upload again</Button> : s.platform === 'web' ? <Button to="/start">Read again</Button>
                                : <Button busy={now === `/connect/stores/${s.id}/sync`} onClick={() => send({ path: `/connect/stores/${s.id}/sync`, say: 'Update started' })} label={`Update now: ${s.name}`}>Update now</Button>),
                        ]),
                        ...d.channels.map((c) => [<>{c.name}<span className="text-mut block text-sm font-normal">{PROVIDERS[c.provider]}</span></>, <><Status of={c.status} /> <Missing of={c.allowed} /></>, <>{when(c.synced_at) || 'Not yet'} {c.status === 'connected' && old(c.synced_at) && <Pill tone="wait">Slow</Pill>}</>, <May of={c.provider} />, edit && <Button to={`/connect/${c.provider}`} label={`Settings for ${c.name}`}>{c.status === 'connected' ? 'Settings' : 'Fix it'}</Button>]),
                    ];
                    const cards = (kind: Guide['kind']) => (
                        <Grid min={250}>
                            {Object.entries(GUIDES).filter(([key, g]) => g.kind === kind && (key !== 'indiamart' || has('enquiries'))).map(([key, g]) => {
                                const used = kind === 'store' ? d.stores.some((s) => s.platform === key && (s.mode === 'live' || key === 'csv')) : d.channels.some((c) => c.provider === key);
                                const verb = key === 'csv' ? 'Upload' : used ? 'Open' : ready(d, key) ? 'Connect' : 'How it works';
                                return (
                                    <Card key={key} title={g.name} action={used ? <Pill tone="ok">Connected</Pill> : !ready(d, key) && <Pill>Not available yet</Pill>}>
                                        <Mut>{g.about}</Mut>
                                        {!!d.waiting[key] && <Note tone="wait">{many(d.waiting[key], 'approved item')} waiting for this</Note>}
                                        <Button to={`/connect/${key}`} kind={!used && ready(d, key) ? 'main' : 'plain'} label={`${verb}: ${g.name}`}>{verb}</Button>
                                    </Card>
                                );
                            })}
                        </Grid>
                    );
                    return (
                        <>
                            {rows.length > 0 && <Card title="Connected"><Table head={['Connection', 'Status', 'Last figures', 'May do', '']} rows={rows} /></Card>}
                            <Card title="What this app can never do"><Bullets items={['See your passwords', 'Take money or give refunds', 'Delete products or orders']} /></Card>
                            {!!d.waiting.store && <Note tone="wait">{many(d.waiting.store, 'approved listing')} waiting until you connect your store.</Note>}
                            <h2 className="text-xl font-bold">Stores</h2>
                            {cards('store')}
                            {has('markets') && <MarketCards />}
                            <h2 className="text-xl font-bold">Marketing channels</h2>
                            {cards('channel')}
                            <h2 className="text-xl font-bold">Buyers and customer lists</h2>
                            {cards('crm')}
                            {d.history.length > 0 && <Card title="Update history"><Table head={['Time', 'Connection', 'Result']} rows={d.history.map((h) => [when(h.created_at), h.store?.name, h.error ? <span className="text-bad">{h.error}</span> : h.status === 'succeeded' ? `${number(h.processed)} ${h.resource}` : <><Status of={h.status} /> {h.processed > 0 && `${number(h.processed)} ${h.resource} so far`}</>])} /></Card>}
                        </>
                    );
                }}
            </Load>
        </Page>
    );
}

export function Connect() {
    const { provider = '' } = useParams();
    const [params] = useSearchParams();
    const { can } = useMe();
    const q = useConnections();
    const g = GUIDES[provider];
    if (!g) return <Page title="This connection is not known" back={['Integrations', '/connect']} />;
    return (
        <Page title={provider === 'csv' ? 'Upload a CSV or Excel file' : provider === 'mailbox' ? 'Connect your mailbox' : `Connect ${g.name}`} lead={g.lead} back={['Integrations', '/connect']}>
            <Load q={q}>
                {(d) => {
                    const stores = d.stores.filter((s) => s.platform === provider && (s.mode === 'live' || provider === 'csv'));
                    const channels = d.channels.filter((c) => c.provider === provider);
                    const fine = [...stores, ...channels].some((x) => x.status === 'connected');
                    const edit = can('stores.manage');
                    return (
                        <>
                            {params.get('error') && d.problem?.provider === provider && <Note tone="bad"><b>{d.problem.text}</b> Nothing was changed. You can start again below.</Note>}
                            {params.get('connected') && fine && <Note tone="ok"><b>{g.name} is connected.</b> {g.kind === 'store' ? 'Your products are loading now.' : ''}</Note>}
                            {!ready(d, provider) && <Note tone="wait">Your provider has not switched {g.name} on yet. You can read the steps now and connect later. {g.kind === 'store' && <Link className="font-bold underline" to={MARKETS.includes(provider) ? `/connect/report/${provider}` : '/connect/csv'}>{MARKETS.includes(provider) ? 'Upload its reports until then' : 'Use a CSV file until then'}</Link>}</Note>}
                            {!edit && <Note>An owner or admin can connect this.</Note>}
                            <Split side={
                                <>
                                    <Card title="Have this ready"><Bullets items={g.need} /></Card>
                                    <Card title="What we may do"><Bullets items={g.may} /></Card>
                                    <Card title="If it does not work">{rich(g.fix)}</Card>
                                    {provider === 'etsy' && <Mut small>The term “Etsy” is a trademark of Etsy, Inc. This application uses the Etsy API but is not endorsed or certified by Etsy, Inc.</Mut>}
                                </>
                            }>
                                {provider !== 'csv' && stores.map((s) => <StoreCard key={s.id} s={s} history={d.history.filter((h) => h.store_id === s.id)} edit={edit} />)}
                                {channels.map((c) => provider === 'mailbox' ? <MailboxCard key={c.id} c={c} edit={edit} /> : <ChannelCard key={`${c.id}-${JSON.stringify(c.selected)}`} c={c} g={g} edit={edit} />)}
                                {provider === 'csv' ? <Csv names={stores.map((s) => s.name)} edit={edit} /> : provider === 'mailbox' ? <MailboxForm key={channels[0]?.status ?? 'new'} box={channels[0]} allowed={edit && ready(d, provider)} /> : provider === 'indiamart' ? <IndiaMartKey done={fine} allowed={edit && ready(d, provider)} /> : provider === 'woocommerce' ? <Woo broken={stores.find((s) => s.status !== 'connected')} edit={edit} done={fine} /> : <Oauth key={provider} provider={provider} countries={d.countries} g={g} done={fine} allowed={edit && ready(d, provider)} />}
                            </Split>
                        </>
                    );
                }}
            </Load>
        </Page>
    );
}

/** Sign-in at the other website. */
function Oauth({ provider, countries, g, done, allowed }: { provider: string; countries: Record<string, string>; g: Guide; done: boolean; allowed: boolean }) {
    const { send, busy, errors } = useSend<{ url: string }>();
    const [shop, setShop] = useState('');
    const [country, setCountry] = useState('IN');
    const abroad = ['amazon', 'amazonads'].includes(provider);
    const go = () => send({ path: `/connect/${provider}/start`, body: { shop: shop || null, ...(abroad && { country }) }, then: (r) => location.assign(r.url) });
    const name = provider === 'meta' ? 'Facebook' : g.name;
    const steps: Step[] = [
        {
            title: provider === 'shopify' ? 'Enter your store address' : `Go to ${name}`, state: done ? 'done' : 'now',
            body: <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); go(); }}>
                {provider === 'shopify' && <Field label="Store address" value={shop} onValue={setShop} error={errors.shop} placeholder="my-shop.myshopify.com" hint="In Shopify: Settings > Domains" required />}
                {abroad && <div className="max-w-xs"><Select label="Country where you sell" value={country} onValue={setCountry} options={Object.entries(countries)} /></div>}
                <Button submit kind={done ? 'plain' : 'main'} busy={busy} disabled={!allowed}>{done && abroad ? `Connect ${name} again, or another country` : done ? `Connect ${name} again` : `Continue to ${name}`}</Button>
            </form>,
        },
        { title: provider === 'google' ? 'Tick every box' : provider === 'meta' ? 'Choose what to share' : `Approve in ${name}`, body: <p><Rich>{g.approve!}</Rich></p>, state: done ? 'done' : 'todo' },
        { title: 'You come back here', body: <p>{g.pick ? `${g.pick}. If there is only one, it is chosen for you.` : g.after}</p>, state: done ? 'done' : 'todo' },
    ];
    return <Steps steps={steps} />;
}

function StoreCard({ s, history, edit }: { s: Store; history: SyncRun[]; edit: boolean }) {
    const { send, now, busy } = useSend<{ ok: boolean; error: string | null }>();
    const active = history.find((h) => ['queued', 'running', 'retrying'].includes(h.status));
    const path = `/connect/stores/${s.id}`;
    const remove = async () => { if ((await ask({ title: `Disconnect ${s.name}?`, text: 'We stop reading and changing it. Products already loaded stay here until you connect again.', action: 'Disconnect', danger: true })) !== null) send({ method: 'DELETE', path, say: 'Disconnected' }); };
    return (
        <Card title={s.name} action={<Status of={s.status} />}>
            {s.integration?.last_error && s.status !== 'connected' && <Note tone="bad">{s.integration.last_error} Your products are safe, but no longer update. Connect again below.</Note>}
            <Permissions of={s.allowed} name={PROVIDERS[s.platform]} />
            {active ? <Note>Loading {active.resource}: {number(active.processed)} so far. You can leave this page.</Note> : <Mut>{many(s.products_count, 'product')}. Last update: {when(s.last_synced_at) || 'not yet'}.</Mut>}
            <Row>
                {s.products_count > 0 && <Button to="/products" kind="main">Look at your products</Button>}
                {edit && s.status === 'connected' && <><Button busy={now === `${path}/sync`} onClick={() => send({ path: `${path}/sync`, say: 'Update started' })}>Update now</Button><Button busy={now === `${path}/check`} onClick={() => send({ path: `${path}/check`, then: (r) => toast(r.ok ? 'The connection works' : (r.error ?? 'It does not work'), r.ok ? 'ok' : 'bad') })}>Test connection</Button></>}
                {edit && <Button kind="danger" disabled={busy} onClick={() => void remove()}>Disconnect</Button>}
            </Row>
        </Card>
    );
}

const KINDS: Record<string, Record<string, string>> = {
    publish: { meta: 'Page or Instagram account for your posts', pinterest: 'Board for your Pins', mailchimp: 'Audience for your e-mails', klaviyo: 'List for your e-mails', linkedin: 'LinkedIn Page for your posts', youtube: 'Channel for your videos' }, ads: { meta: 'Ad account', google: 'Google Ads account', amazonads: 'Amazon ad account' }, analytics: { google: 'Analytics property' }, search: { google: 'Website in Search Console' },
};

function ChannelCard({ c, g, edit }: { c: Channel; g: Guide; edit: boolean }) {
    const { send, now, busy } = useSend();
    const [chosen, setChosen] = useState<Record<string, string>>(Object.fromEntries(Object.entries(c.selected ?? {}).map(([k, v]) => [k, v ?? ''])));
    const path = `/connect/channels/${c.id}`;
    const kinds = Object.entries(c.options ?? {});
    const missing = kinds.some(([k, list]) => k === 'publish' && list.length > 1 && !c.selected?.publish);
    const remove = async () => { if ((await ask({ title: `Disconnect ${c.name}?`, text: 'Nothing more is published there, and its results are removed from Analytics.', action: 'Disconnect', danger: true })) !== null) send({ method: 'DELETE', path, say: 'Disconnected' }); };
    return (
        <Card title={c.name} action={<Status of={c.status} />}>
            {c.last_error && <Note tone="bad">{c.last_error}</Note>}
            <Permissions of={c.allowed} name={PROVIDERS[c.provider]} />
            {missing && <Note tone="wait">One more step: choose where your approved texts go, then press Save.</Note>}
            {kinds.length > 0 && (
                <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); send({ method: 'PUT', path, body: { selected: Object.fromEntries(Object.entries(chosen).map(([k, v]) => [k, v || null])) }, then: (r) => toast(r.released ? `Saved. ${many(r.released, 'waiting item')} on the way.` : 'Saved') }); }}>
                    <Grid min={230}>{kinds.map(([k, list]) => <Select key={k} label={KINDS[k]?.[c.provider] ?? k} value={chosen[k]} onValue={(v) => setChosen({ ...chosen, [k]: v })} options={[['', list.length ? 'None' : 'Nothing found'], ...list.map((o): [string, string] => [o.id, o.name])]} />)}</Grid>
                    {edit && <Button submit kind="main" busy={now === path}>Save</Button>}
                </form>
            )}
            <Row>
                {edit && g.kind !== 'crm' && <Button busy={now === `${path}/refresh`} onClick={() => send({ path: `${path}/refresh`, say: 'List refreshed' })}>Refresh the list</Button>}
                {g.make && <Button to={`/studio/new?type=${g.make}`}>Make something for it</Button>}
                {edit && <Button kind="danger" disabled={busy} onClick={() => void remove()}>Disconnect</Button>}
            </Row>
            <Mut small>{c.provider === 'indiamart' ? `Read ${when(c.synced_at)}. Every 15 minutes.` : g.kind === 'crm' ? 'Companies are sent from the Lead Finder.' : ['linkedin', 'youtube'].includes(c.provider) ? 'Results are not read from here. Look at them there.' : c.provider === 'amazonads' && !c.synced_at ? 'Amazon prepares the first figures. This can take up to an hour after you chose the ad account.' : c.synced_at ? `Results read ${when(c.synced_at)}` : 'Results appear within an hour.'}</Mut>
        </Card>
    );
}

function Woo({ broken, edit, done }: { broken?: Store; edit: boolean; done: boolean }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ name: broken?.name ?? '', url: broken?.domain ?? '', consumer_key: '', consumer_secret: '', currency: 'INR' }, errors);
    return (
        <Steps steps={[
            { title: 'Check your permalinks', state: 'now', body: <p>In WordPress open <b>Settings &gt; Permalinks</b>. Any option except <b>Plain</b> works.</p> },
            { title: 'Create a key', body: rich(['Open **WooCommerce > Settings > Advanced > REST API**.', 'Press **Add key** or **Create an API key**.', 'Give it any description. Permissions: **Read/Write**.', 'Press **Generate API key** and keep the page open. The secret is shown only once.']) },
            {
                title: broken ? 'Paste the new key here' : 'Paste it here',
                body: <form className="flex flex-col gap-4" onSubmit={f.submit((body) => send({ path: '/connect/woocommerce', body, say: 'Connected. Your products are loading.', then: () => f.setValues({ name: '', url: '', consumer_key: '', consumer_secret: '', currency: 'INR' }) }))}>
                    <Grid min={230}>
                        <Field label="Shop name" {...f.at('name')} required />
                        <Field label="Shop address" type="url" {...f.at('url')} placeholder="https://" required />
                        <Field label="Consumer key" {...f.at('consumer_key')} placeholder="ck_" autoComplete="off" required />
                        <Field label="Consumer secret" type="password" {...f.at('consumer_secret')} placeholder="cs_" autoComplete="off" required />
                        <Field label="Currency" {...f.at('currency')} hint="Three letters, for example INR" required />
                    </Grid>
                    <Button submit kind="main" busy={busy} disabled={!edit}>{broken ? 'Test and reconnect' : done ? 'Test and connect another shop' : 'Test and connect'}</Button>
                </form>,
            },
            { title: 'You are done', body: <p>{GUIDES.woocommerce.after}</p> },
        ]} />
    );
}

type Checked = { ready: number; problems: { row: number; title: string; problem: string }[]; sample: string[] };

function Csv({ names, edit }: { names: string[]; edit: boolean }) {
    const { send, busy, errors, clear } = useSend<Checked & { saved?: number }>();
    const [file, setFile] = useState<File | null>(null);
    const [name, setName] = useState(names[0] ?? 'My products');
    const [currency, setCurrency] = useState('INR');
    const [checked, setChecked] = useState<Checked | null>(null);
    const [saved, setSaved] = useState<number | null>(null);
    const post = (check: boolean) => {
        const body = new FormData();
        body.append('file', file!);
        body.append('name', name);
        body.append('currency', currency.toUpperCase());
        if (check) body.append('check', '1');
        send({ path: '/connect/csv', body, then: (r) => (check ? setChecked(r) : setSaved(r.saved ?? 0)) });
    };
    return (
        <Steps steps={[
            { title: 'Get the template', state: file ? 'done' : 'now', body: <><p>Columns: sku, title, description, price, stock, image, url. Only the title is always needed.</p><Button href={download('/connect/csv/template')}>Download template</Button></> },
            {
                title: 'Choose your file', state: checked ? 'done' : file ? 'now' : 'todo',
                body: <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); if (file) post(true); }}>
                    <Files label="CSV or Excel file" accept=".csv,.xlsx" error={errors.file} onFile={(x) => { setFile(x); setChecked(null); setSaved(null); clear(); }} />
                    <Grid min={220}><Field label="Name for this catalogue" value={name} onValue={setName} error={errors.name} hint={names.length ? `Use “${names[0]}” again to update it` : undefined} required /><Field label="Currency" value={currency} onValue={setCurrency} error={errors.currency} required /></Grid>
                    <Button submit kind="main" busy={busy && !checked} disabled={!file || !edit}>Check the file</Button>
                </form>,
            },
            checked && {
                title: 'Check and import', state: saved !== null ? 'done' : 'now',
                body: saved !== null ? <><Note tone="ok">{many(saved, 'product')} saved.</Note><Button to="/products" kind="main">Look at your products</Button></> : (
                    <>
                        <p><b>{many(checked.ready, 'product')} ready.</b> {checked.sample.length > 0 && `For example: ${checked.sample.join(', ')}.`}</p>
                        {checked.problems.length > 0 && <><Note tone="wait">These rows are left out.</Note><Table head={['Row', 'Title', 'Problem']} rows={checked.problems.map((p) => [p.row, p.title || 'Empty', p.problem])} /></>}
                        {checked.ready > 0 && <Button kind="main" busy={busy} onClick={() => post(false)}>Import {many(checked.ready, 'product')}</Button>}
                    </>
                ),
            },
            { title: 'Update later', body: <p>Upload a new file under the same name with the same SKUs. Matching products are updated, not doubled.</p> },
        ]} />
    );
}
