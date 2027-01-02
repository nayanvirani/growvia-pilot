import { useState } from 'react';
import { useParams } from 'react-router-dom';
import { useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { day, many, money, number, when } from '../lib/format';
import { Bullets, Button, Card, Field, Files, Grid, Line, Load, Mut, Note, Out, Page, Pill, Row, Rows, Select, Split, Steps, Table, type Tone } from '../lib/ui';
import { useMe } from './me';
import { AreaTabs } from './shared';

export type Market = { key: string; name: string; panel: string; group: 'india' | 'quick' | 'world'; currency: string; stores: { id: number; name: string; mode: string; status: string }[] };
type Kind = { name: string; fields: Record<string, { name: string; needed: boolean; one_of: string | null }> };
type Upload = { id: number; kind: string; file: string; saved: number; left_out: number; from: string | null; to: string | null; created_at: string; store: { name: string; platform: string } | null };
type State = { markets: Market[]; actions: Record<string, string>; kinds: Record<string, Kind>; allowed: { name: string; live: boolean; yours: boolean; can: Record<string, string> }[]; uploads: Upload[]; levels: Level[]; rules: { id: number; name: string; text: string; source: string; checked_on: string; old: boolean }[] };
type Level = { name: string; level: string; read_at: string | null; state: string; file: boolean; link: string };
export const useMarkets = () => useGet<State>('/markets');

const LEVEL: [string, string, string, Tone][] = [
    ['C0', 'Public pages only', 'Nothing', 'off'], ['C1', 'Reads your figures, or a report you upload', 'Connect once, or upload again each month', 'wait'], ['C2', 'Prepares a change, you enter it yourself', 'Copy it or upload a file', 'wait'],
    ['C3', 'Makes exactly the change you approved', 'Say yes', 'info'], ['C4', 'Does things alone, inside your limits', 'Make a rule first', 'ok'],
];
/** Old figures are worse than none, so their age is always shown. */
function Fresh({ l }: { l: Level }) {
    const age = l.read_at ? (Date.now() - new Date(l.read_at).getTime()) / 864e5 : null;
    if (l.state !== 'connected') return <Pill tone="bad">Connect again</Pill>;
    if (age === null) return <Pill>No data yet</Pill>;
    return age > (l.file ? 10 : 2) ? <Pill tone="wait">Old</Pill> : <Pill tone="ok">Works</Pill>;
}

const CAN: Record<string, [string, Tone]> = { yes: ['Yes', 'ok'], approval: ['After approval', 'info'], file: ['By file', 'wait'], no: ['No', 'off'] };
const MEANS: [string, string][] = [['yes', 'Works by itself'], ['approval', 'You see it first, unless your own rules allow it alone'], ['file', 'You upload or download a file'], ['no', 'Not possible here, or not allowed']];
const Can = ({ of }: { of: string }) => <Pill tone={CAN[of][1]}>{CAN[of][0]}</Pill>;

/** Which place to sell lets the app read or change what. */
export function Allowed() {
    const q = useMarkets();
    return (
        <Page title="What each channel allows" lead="Reading and changing are two different permissions. The app never assumes one from the other.">
            <AreaTabs area="connect" open="/connect/allowed" />
            <Load q={q}>
                {(d) => (
                    <>
                        {d.levels.length > 0 && <Card title="Your connections"><Table head={['Where', 'It can', 'Newest data', 'State', '']} rows={d.levels.map((l) => { const x = LEVEL.find(([k]) => k === l.level)!; return [l.name, <><Pill tone={x[3]}>{l.level}</Pill> {x[1]}</>, l.read_at ? when(l.read_at) : 'Never', <Fresh key="f" l={l} />, <Button key="b" to={l.link} label={`${l.file ? 'Upload a report for' : 'Settings of'} ${l.name}`}>{l.file ? 'Upload' : 'Settings'}</Button>]; })} /></Card>}
                        <Card title="What the levels mean"><Table head={['Level', 'What it is', 'What you do']} rows={LEVEL.map(([k, a, b, t]) => [<Pill key={k} tone={t}>{k}</Pill>, a, b])} /><Mut small>C4 appears when you allowed the agent to work alone under AI Agent, What it may do. Refunds, payments and contracts are never done by the app.</Mut></Card>
                        {d.rules.length > 0 && <Card title="Rules of your platforms"><Rows>{d.rules.map((r) => <Line key={r.id} title={r.name} text={<>{r.text} <Out to={r.source}>Read it there</Out>. Checked on {day(r.checked_on)}.</>}>{r.old && <Pill tone="wait">May have changed</Pill>}</Line>)}</Rows></Card>}
                        <Card title="In detail"><Table head={['Channel', ...Object.values(d.actions)]} rows={d.allowed.map((a) => [<>{a.name}<span className="text-mut block text-sm font-normal">{a.yours ? (a.live ? 'Connected' : 'From your reports') : a.live ? 'Not connected yet' : 'For every marketplace without a connection'}</span></>, ...Object.keys(d.actions).map((k) => <Can key={k} of={a.can[k]} />)])} /></Card>
                        <Grid>
                            <Card title="What the words mean"><ul className="flex flex-col gap-3">{MEANS.map(([k, text]) => <li key={k} className="flex flex-wrap items-center gap-2.5"><Can of={k} />{text}</li>)}</ul></Card>
                            <Card title="Why files?"><Mut>Some marketplaces have no direct connection for sellers, or must approve this app first. The app never copies their pages by force. That protects your seller account.</Mut></Card>
                        </Grid>
                    </>
                )}
            </Load>
        </Page>
    );
}

export function Uploads() {
    const q = useMarkets();
    return (
        <Page title="Reports you uploaded" lead="The app keeps the figures, not the files." actions={<Button to="/connect" kind="main">Upload a report</Button>}>
            <AreaTabs area="connect" open="/connect/uploads" />
            <Load q={q}>
                {(d) => <Card><Table head={['Marketplace', 'Report', 'Days', 'Result', 'Uploaded']} empty="No report yet. Choose your marketplace under Connections and upload the first one." keys={d.uploads.map((u) => u.id)} rows={d.uploads.map((u) => [
                    u.store?.name, <>{d.kinds[u.kind]?.name}<span className="text-mut block text-sm [overflow-wrap:anywhere]">{u.file}</span></>, u.from && u.to ? `${day(u.from)} to ${day(u.to)}` : '', <>{number(u.saved)} saved{u.left_out > 0 && <span className="text-mut block text-sm">{many(u.left_out, 'row')} left out</span>}</>, when(u.created_at),
                ])} /></Card>}
            </Load>
        </Page>
    );
}

type Opened = { columns: { name: string; example: string }[]; match: Record<string, number>; rows: number };
type Result = { ready: number; problem_count: number; problems: { row: number; title: string; problem: string }[]; from: string | null; to: string | null; money: number | null; saved?: number };
const ABOUT: Record<string, string> = {
    orders: 'Sales, fees and profit', products: 'Names, prices and stock', returns: 'Why products come back', figures: 'How often products are seen', words: 'What buyers type', reviews: 'What buyers write', ads: 'What each campaign cost and sold',
};

export function Report() {
    const { platform = '' } = useParams();
    const { can } = useMe();
    const q = useMarkets();
    return (
        <Load q={q}>
            {(d) => {
                const m = d.markets.find((x) => x.key === platform);
                if (!m) return <Page title="This marketplace is not known" back={['Integrations', '/connect']} />;
                return <Form key={platform} m={m} kinds={d.kinds} edit={can('stores.manage')} />;
            }}
        </Load>
    );
}

function Form({ m, kinds, edit }: { m: Market; kinds: Record<string, Kind>; edit: boolean }) {
    const { send, busy, errors, clear } = useSend<any>();
    const [kind, setKind] = useState('orders');
    const [file, setFile] = useState<File | null>(null);
    const [name, setName] = useState(m.stores[0]?.name ?? (m.key === 'other' ? '' : m.name));
    const [currency, setCurrency] = useState(m.currency);
    const [opened, setOpened] = useState<Opened | null>(null);
    const [match, setMatch] = useState<Record<string, number | null>>({});
    const [days, setDays] = useState({ from: '', to: '' });
    const [result, setResult] = useState<Result | null>(null);
    const fields = kinds[kind].fields;
    const reset = () => { setOpened(null); setResult(null); clear(); };
    const body = (extra: Record<string, string> = {}) => {
        const b = new FormData();
        b.append('file', file!);
        b.append('platform', m.key);
        b.append('kind', kind);
        Object.entries(extra).forEach(([k, v]) => b.append(k, v));
        return b;
    };
    const open = () => send({ path: '/markets/open', body: body(), then: (r: Opened) => { setOpened(r); setMatch(r.match); setResult(null); } });
    const save = (check: boolean) => {
        const b = body({ name, currency: currency.toUpperCase(), ...(days.from && { from: days.from }), ...(days.to && { to: days.to }), ...(check && { check: '1' }) });
        Object.entries(match).forEach(([k, v]) => v !== null && b.append(`match[${k}]`, String(v)));
        send({ path: '/markets/save', body: b, then: (r: Result) => setResult(r) });
    };
    // Each column has one meaning. Choosing it again moves it.
    const means = (column: number, field: string) => { setResult(null); setMatch({ ...Object.fromEntries(Object.entries(match).filter(([k, v]) => v !== column && k !== field)), ...(field && { [field]: column }) }); };
    const has = (k: string) => match[k] !== undefined && match[k] !== null;
    const period = ['figures', 'words'].includes(kind) || (kind === 'ads' && !has('date'));
    const groups = [...new Set(Object.values(fields).map((f) => f.one_of).filter(Boolean))] as string[];
    const missing = [
        ...Object.entries(fields).filter(([k, f]) => f.needed && !has(k)).map(([, f]) => f.name),
        ...groups.filter((g) => !Object.entries(fields).some(([k, f]) => f.one_of === g && has(k))).map((g) => Object.values(fields).filter((f) => f.one_of === g).map((f) => f.name).join(' or ')),
    ];
    const remove = async (s: Market['stores'][number]) => { if ((await ask({ title: `Remove ${s.name}?`, text: 'It no longer counts as a channel. Figures already read stay in your reports.', action: 'Remove', danger: true })) !== null) send({ method: 'DELETE', path: `/connect/stores/${s.id}`, say: 'Removed' }); };
    const files = m.stores.filter((s) => s.mode === 'file');
    return (
        <Page title={m.key === 'other' ? 'Upload a marketplace report' : `Upload a ${m.name} report`} lead="CSV and Excel both work. Next month the columns match by themselves." back={['Integrations', '/connect']}>
            {!edit && <Note>An owner or admin can upload reports.</Note>}
            <Split side={
                <>
                    <Card title="Where do I find this?"><ol className="flex list-decimal flex-col gap-1.5 pl-5"><li>Open {m.panel}.</li><li>Look for <b>Reports</b>, <b>Downloads</b> or <b>Payments</b>.</li><li>Choose the days and download the file.</li><li>Upload it here without changing it.</li></ol><Mut small>Menu names change from time to time. If you cannot find a report, ask the seller support of the marketplace.</Mut></Card>
                    <Card title="Private data stays out"><Bullets items={['Names, addresses and phone numbers of buyers are never saved', 'The file itself is not kept', 'Uploading the same file twice changes nothing']} /></Card>
                    {edit && files.length > 0 && <Card title="Your channel">{files.map((s) => <Row key={s.id} between><b>{s.name}</b><Button kind="danger" disabled={busy} onClick={() => void remove(s)}>Remove</Button></Row>)}</Card>}
                </>
            }>
                <Steps steps={[
                    {
                        title: 'Choose the file', state: opened ? 'done' : 'now',
                        body: <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); if (file) open(); }}>
                            <Select label="What does it show?" value={kind} onValue={(v) => { setKind(v); reset(); }} options={Object.entries(kinds).map(([k, x]) => [k, `${x.name}: ${ABOUT[k]}`])} />
                            <Files label="Report, as CSV or Excel" accept=".csv,.txt,.tsv,.xlsx" error={errors.file} onFile={(f) => { setFile(f); reset(); }} />
                            <Grid min={200}><Field label="Name of this channel" value={name} onValue={setName} error={errors.name} placeholder="For example Meesho" required /><Field label="Currency" value={currency} onValue={setCurrency} error={errors.currency} required /></Grid>
                            <div><Button submit kind={opened ? 'plain' : 'main'} busy={busy && !opened} disabled={!file || !edit}>Read the file</Button></div>
                        </form>,
                    },
                    {
                        title: 'Match the columns', state: result ? 'done' : opened ? 'now' : 'todo',
                        body: !opened ? <p>Say what each column means. Most are recognised.</p> : (
                            <>
                                <p>I recognised {Object.keys(opened.match).length} of {many(opened.columns.length, 'column')}. Please check them.</p>
                                <Table head={['In your file', 'Means', 'Example']} rows={opened.columns.map((c, i) => [
                                    <span className="break-words">{c.name}</span>,
                                    <select aria-label={`Meaning of ${c.name}`} className="field min-w-44" value={Object.keys(match).find((k) => match[k] === i) ?? ''} onChange={(e) => means(i, e.target.value)}><option value="">Leave out</option>{Object.entries(fields).map(([k, f]) => <option key={k} value={k}>{f.name}</option>)}</select>,
                                    <span className="text-mut [overflow-wrap:anywhere]">{c.example}</span>,
                                ])} />
                                {period && <Grid min={180}><Field label="First day of this report" type="date" value={days.from} onValue={(v) => { setDays({ ...days, from: v }); setResult(null); }} error={errors.from} required /><Field label="Last day" type="date" value={days.to} onValue={(v) => { setDays({ ...days, to: v }); setResult(null); }} error={errors.to} required /></Grid>}
                                {missing.length > 0 && <Note tone="wait">Still needed: {missing.join(', ')}.</Note>}
                                <div><Button kind={result ? 'plain' : 'main'} busy={busy && !result} disabled={missing.length > 0 || (period && (!days.from || !days.to))} onClick={() => save(true)}>Check every row</Button></div>
                            </>
                        ),
                    },
                    {
                        title: 'Check and import', state: result?.saved !== undefined ? 'done' : result ? 'now' : 'todo',
                        body: !result ? <p>You see the result first. Nothing is saved before you press Import.</p> : result.saved !== undefined ? (
                            <><Note tone="ok">{number(result.saved)} saved from {kinds[kind].name.toLowerCase()}.</Note><Row><Button kind="main" to={kind === 'products' ? '/products' : kind === 'ads' ? '/campaigns/ads' : '/analytics'}>{kind === 'products' ? 'Look at your products' : kind === 'ads' ? 'Look at your ads' : 'Look at your figures'}</Button><Button onClick={() => { setFile(null); reset(); }}>Upload another report</Button></Row></>
                        ) : (
                            <>
                                <p><b>{many(result.ready, 'row')} ready.</b>{result.from && result.to && ` ${day(result.from)} to ${day(result.to)}.`}{result.money !== null && ` Together ${money(result.money, currency.toUpperCase())}.`}</p>
                                {result.problem_count > 0 && <><Note tone="wait">{many(result.problem_count, 'row')} will be left out.</Note><Table head={['Row', 'What', 'Problem']} rows={result.problems.slice(0, 10).map((p) => [p.row, p.title, p.problem])} /></>}
                                {result.ready > 0 && <div><Button kind="main" busy={busy} onClick={() => save(false)}>Import {many(result.ready, 'row')}</Button></div>}
                            </>
                        ),
                    },
                ]} />
            </Split>
        </Page>
    );
}

const GROUPS: [Market['group'], string][] = [['india', 'Marketplaces in India'], ['quick', 'Fast delivery apps'], ['world', 'Other marketplaces']];

/** The marketplaces on the connections page. */
export function MarketCards() {
    const q = useMarkets();
    if (!q.data) return null;
    return <>{GROUPS.map(([group, title]) => (
        <section key={group} className="flex flex-col gap-4">
            <h2 className="text-xl font-bold">{title}</h2>
            <Grid min={230}>{q.data!.markets.filter((m) => m.group === group).map((m) => <Card key={m.key} title={m.name} action={m.stores.some((s) => s.mode === 'live') ? <Pill tone="ok">Connected</Pill> : m.stores.length > 0 && <Pill tone="ok">In use</Pill>}><Mut>{m.stores.some((s) => s.mode === 'live') ? 'Products and orders arrive by themselves. Upload its other reports here' : 'Upload its reports as CSV or Excel'}</Mut><Button to={`/connect/report/${m.key}`} label={`Upload a report: ${m.name}`}>Upload a report</Button></Card>)}</Grid>
        </section>
    ))}</>;
}
