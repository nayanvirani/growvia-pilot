import { useState, type ReactNode } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { ask, toast } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day, many, money, number } from '../lib/format';
import { Bar, Button, Bullets, Card, Check, Field, Grid, How, Line, Load, Mut, Note, Page, Pill, Row, Rows, Select, Split, Table, Tabs, Tile, type Tone } from '../lib/ui';
import { useMe } from './me';
import { AreaTabs, PickProduct } from './shared';

const signed = (n: number, c: string) => (n < 0 ? `− ${money(-n, c)}` : money(n, c));
const range = (a: number, b: number, c: string) => (a === b ? signed(a, c) : `${signed(a, c)} to ${signed(b, c)}`);
const TRUST: Record<string, [string, Tone]> = { high: ['High trust', 'ok'], medium: ['Medium trust', 'wait'], low: ['Low trust', 'off'] };

/* ---------- what if ---------- */
type Kind = 'price' | 'ads' | 'delivery' | 'launch' | 'country';
type Side = { left: number; pieces?: number; orders?: number; sales?: number };
type Result = { now: Side; low: Side; likely: Side; high: Side; money: number; undo: string; trust: string; trust_why: string; even: string | null; loses: boolean; used: { name: string; value: string; from: string }[]; risks: string[]; unknown: string[]; can: boolean };
type Counted = { missing: { text: string; link: string } | null; title: string; product: { id: number; title: string; price: string | null } | null; result: Result | null; currency: string };
type Saved = { id: number; kind: Kind; title: string; currency: string; input: Record<string, string | number | null>; result: Result; status: 'saved' | 'started' | 'done'; started_on: string | null; check_on: string | null; after: number | null; came: 'in' | 'less' | 'more' | null; note: string | null };
type Begin = { currency: string; countries: Record<string, string>; ads: { key: string; name: string; spend: number }[] };
type F = [key: string, label: string, more: { hint?: string; optional?: boolean; text?: boolean; options?: [string, string][]; step?: string }];

const KINDS: [Kind, string, string][] = [
    ['price', 'Price', 'What if a product had another price?'], ['ads', 'Ad budget', 'What if you spent more or less on ads?'], ['delivery', 'Delivery', 'What if delivery was free from an amount?'],
    ['launch', 'New product', 'What if you started a new product?'], ['country', 'New country', 'What if you sold a product in another country?'],
];
const TryTabs = ({ open }: { open: string }) => <Tabs label="What to try" items={[...KINDS.map(([k, name]): [string, string, boolean] => [name, `/what-if?kind=${k}`, open === k]), ['Saved', '/what-if/saved', open === 'saved'], ['Your shop as a model', '/what-if/model', open === 'model'], ['Your own figures', '/what-if/own', open === 'own']]} />;

export function WhatIf() {
    const [params, setParams] = useSearchParams();
    const kind = KINDS.find(([k]) => k === params.get('kind')) ?? KINDS[0];
    const { kind: _, ...given } = Object.fromEntries(params);
    const begin = useGet<Begin>('/try');
    return (
        <Page title="What if?" lead="Try a change here first. Nothing in your shop changes.">
            <TryTabs open={kind[0]} />
            <Load q={begin}>{(b) => <Case key={kind[0] + (given.product ?? '')} kind={kind} given={given} b={b} go={(v) => setParams({ kind: kind[0], ...v }, { replace: true })} />}</Load>
        </Page>
    );
}

function Case({ kind: [kind, , question], given, b, go }: { kind: [Kind, string, string]; given: Record<string, string>; b: Begin; go: (v: Record<string, string>) => void }) {
    const product = kind === 'price' || kind === 'country';
    const c = b.currency;
    const fields: F[] = {
        price: [['price', `New price, ${c}`, {}]] as F[],
        ads: [['source', 'Where', { options: b.ads.map((a): [string, string] => [a.key, `${a.name}, ${money(a.spend, c)} in 30 days`]) }], ['amount', `New amount for a month, ${c}`, {}]] as F[],
        delivery: [['fee', `Buyers pay for delivery today, ${c}`, { hint: '0 if it is free already' }], ['from', `Free from an order of, ${c}`, {}]] as F[],
        launch: [['name', 'Name', { text: true }], ['price', `Price, ${c}`, {}], ['cost', `Cost of one piece, ${c}`, {}], ['pieces', 'Pieces in the first order', { step: '1' }], ['ads', `Ads in a month, ${c}`, { optional: true }], ['expect', 'Pieces you expect in a month', { optional: true, step: '1', hint: 'Empty: counted from your other products' }]] as F[],
        country: [['country', 'Country', { options: Object.entries(b.countries) }], ['price', `Price there, ${c}`, {}], ['delivery', `Delivery of one piece there, ${c}`, {}], ['duty', 'Duty and the like, % of the price', { optional: true }], ['once', `Paid once, for papers or tests, ${c}`, { optional: true }], ['expect', 'Pieces you expect in a month', { optional: true, step: '1', hint: 'Empty: counted from orders that came from there' }]] as F[],
    }[kind];
    const f = useForm(Object.fromEntries(fields.map(([k, , m]) => [k, given[k] ?? m.options?.[0]?.[0] ?? ''])));
    const ready = (!product || given.product) && fields.every(([k, , m]) => m.optional || given[k]);
    const q = useGet<Counted>(ready ? `/try/count${search({ kind, ...given })}` : null);
    if (product && !given.product) return <Card title={question}><PickProduct busy={false} action="Choose" pick={(p) => go({ product: String(p.id) })} /></Card>;
    if (kind === 'ads' && !b.ads.length) return <Card title={question}><p>There are no ads with costs in the last 30 days.</p><Row><Button kind="main" to="/connect">Connect an ad account</Button></Row></Card>;
    return (
        <Split side={<><Card title="Change this">
            <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => go({ ...(given.product ? { product: given.product } : {}), ...Object.fromEntries(Object.entries(v).filter(([, x]) => x !== '')) }))}>
                {fields.map(([k, label, m]) => m.options ? <Select key={k} label={label} {...f.at(k)} options={m.options} /> : <Field key={k} label={m.optional ? `${label} (optional)` : label} hint={m.hint} type={m.text ? 'text' : 'number'} min={m.text ? undefined : 0} step={m.text ? undefined : m.step ?? 'any'} maxLength={m.text ? 150 : undefined} {...f.at(k)} required={!m.optional} />)}
                <Row><Button submit kind="main">Show me</Button>{product && <Button onClick={() => go({})}>Another product</Button>}</Row>
            </form>
        </Card>{q.data?.result && <Used r={q.data.result} />}</>}>
            {ready ? <Load q={q}>{(d) => <Outcome d={d} kind={kind} given={given} />}</Load> : <Card title={question}><Mut>{kind === 'price' ? 'Enter a new price and press Show me.' : 'Fill in the fields and press Show me.'} You get three outcomes: a bad, a likely and a good one.</Mut></Card>}
        </Split>
    );
}

const count = (s: Side) => (s.pieces !== undefined ? many(s.pieces, 'piece') : s.orders !== undefined ? many(s.orders, 'order') : null);

function Outcome({ d, kind, given }: { d: Counted; kind: Kind; given: Record<string, string> }) {
    const { can } = useMe();
    const go = useNavigate();
    const { send, busy } = useSend<{ id: number }>();
    const r = d.result;
    if (!r) return <Card title={d.product?.title ?? d.title}><p>{d.missing!.text}</p><Row><Button kind="main" to={d.missing!.link}>Open it</Button></Row></Card>;
    const c = d.currency;
    const say = (s: Side) => `${s.sales !== undefined ? `stays a month, from sales of ${money(s.sales, c)}` : `stays a month${count(s) ? `, with ${count(s)}` : ''}`}`;
    const fresh = kind === 'launch' || kind === 'country';
    return (
        <>
            <Card title={d.title} action={<Pill tone={TRUST[r.trust][1]}>{TRUST[r.trust][0]}</Pill>}>
                <Grid min={170}>
                    <Tile name="If it goes badly" value={signed(r.low.left, c)} text={say(r.low)} />
                    <Tile name="Likely" value={signed(r.likely.left, c)} text={say(r.likely)} />
                    <Tile name="If it goes well" value={signed(r.high.left, c)} text={say(r.high)} />
                </Grid>
                {!fresh && <p>As it is now: <b>{signed(r.now.left, c)}</b> {say(r.now)}. Likely that is <b>{r.likely.left === r.now.left ? 'no difference' : `${money(Math.abs(r.likely.left - r.now.left), c)} ${r.likely.left > r.now.left ? 'more' : 'less'}`}</b>.</p>}
                {r.even && <Note tone={r.loses ? 'bad' : 'info'}>{r.even}</Note>}
                {can('content.write') && <Row><Button kind="main" busy={busy} onClick={() => send({ path: '/try', body: { kind, ...given }, say: 'Saved. Nothing has changed yet.', then: () => go('/what-if/saved') })}>Save it</Button><Mut small>Then you can compare it, and start it when you are sure.</Mut></Row>}
            </Card>
            <Card title="Before you decide">
                <Rows>
                    <Line title="Money needed first" text={r.money ? money(r.money, c) : 'None'} />
                    <Line title="Can you undo it?" text={r.undo} />
                    <Line title="How far can you trust it?" text={r.trust_why} />
                    {r.risks.length > 0 && <Line title="What could go wrong" text={r.risks.join(' ')} />}
                    <Line title="What we do not know" text={r.unknown.join(' ')} />
                </Rows>
            </Card>
        </>
    );
}

const Used = ({ r }: { r: Result }) => <Card title="What we counted with"><Rows>{r.used.map((u) => <Line key={u.name} title={`${u.name}: ${u.value}`} text={u.from} />)}</Rows><Link className="link" to="/what-if/model">See your whole model</Link></Card>;

const CAME: Record<string, [string, Tone]> = { in: ['In the range', 'ok'], less: ['Less than said', 'bad'], more: ['More than said', 'ok'] };

export function SavedTries() {
    const q = useGet<Saved[]>('/try/saved');
    const { can } = useMe();
    const { send, busy } = useSend<{ as: string }>();
    const start = async (s: Saved) => {
        const sure = await ask({ title: 'Start this?', text: s.kind === 'price' && s.result.can ? 'The new price goes to the approvals. It changes in your shop after the yes there.' : 'You get a task, and you make the change yourself.', action: 'Start it' });
        if (sure !== null) send({ path: `/try/${s.id}/start`, then: (r) => toast(r.as === 'approval' ? 'It waits under Approvals' : 'You have a task for it now') });
    };
    const drop = async (s: Saved) => (await ask({ title: 'Delete this?', text: s.title, action: 'Delete', danger: true })) !== null && send({ method: 'DELETE', path: `/try/${s.id}`, say: 'Deleted' });
    return (
        <Page title="What if? Saved ones" lead="Put them side by side. After 30 days you see what really happened.">
            <TryTabs open="saved" />
            <Load q={q}>
                {(all) => {
                    const open = all.filter((s) => s.status === 'saved');
                    const on = all.filter((s) => s.status === 'started');
                    const done = all.filter((s) => s.status === 'done');
                    if (!all.length) return <Card><p>Nothing is saved yet.</p><Row><Button kind="main" to="/what-if">Try something</Button></Row></Card>;
                    return (
                        <>
                            {open.length > 0 && <Card title="Side by side" action={<Button to="/what-if">Add another one</Button>}>
                                <Table head={['What you tried', 'Badly', 'Likely', 'Well', 'Money first', '']} keys={open.map((s) => s.id)} rows={open.map((s) => [
                                    <span key="t">{s.title}<Mut small>{TRUST[s.result.trust][0]}</Mut></span>, signed(s.result.low.left, s.currency), signed(s.result.likely.left, s.currency), signed(s.result.high.left, s.currency), s.result.money ? money(s.result.money, s.currency) : 'None',
                                    can('content.write') ? <Row key="b" end><Button kind="main" busy={busy} label={`Start: ${s.title}`} onClick={() => void start(s)}>Start it</Button><Button kind="danger" label={`Delete: ${s.title}`} onClick={() => void drop(s)}>Delete</Button></Row> : '',
                                ])} />
                                <Mut small>The amounts are what stays in a month. They were counted on the day you saved them.</Mut>
                            </Card>}
                            {on.length > 0 && <Card title="Running now"><Rows>{on.map((s) => (
                                <Line key={s.id} title={s.title} text={s.note ?? `Started on ${day(s.started_on)}. We compare on ${day(s.check_on)}.`}>
                                    {can('content.write') && Object.entries(CAME).map(([k, [name]]) => <Button key={k} busy={busy} label={`${name}: ${s.title}`} onClick={() => send({ path: `/try/${s.id}/came`, body: { came: k }, say: 'Thank you' })}>{name}</Button>)}
                                </Line>
                            ))}</Rows></Card>}
                            {done.length > 0 && <Card title="What came of earlier ones">
                                <Table head={['What you tried', 'Said', 'Happened', 'Result']} keys={done.map((s) => s.id)} rows={done.map((s) => [s.title, range(s.result.low.left, s.result.high.left, s.currency), s.after === null ? 'You said it' : signed(s.after, s.currency), <Pill key="p" tone={CAME[s.came!][1]}>{CAME[s.came!][0]}</Pill>])} />
                                <Mut small>Other things may have played a part. Price changes that went through the approvals make the next “what if” more exact.</Mut>
                            </Card>}
                        </>
                    );
                }}
            </Load>
        </Page>
    );
}

/* ---------- the model ---------- */
type Model = { currency: string; known: number; all: number; old: { name: string; days: number }[]; checked_on: string | null; pack: number | null; stays: number | null; parts: { name: string; value: string | number | null; from: string | null; trust: 'measured' | 'yours' | 'guess' | 'missing'; link: string | null }[] };
const FROM: Record<string, [string, Tone]> = { measured: ['Measured', 'ok'], yours: ['From you', 'info'], guess: ['Estimate', 'wait'], missing: ['Missing', 'off'] };

export function ShopModel() {
    const q = useGet<Model>('/try/model');
    return (
        <Page title="Your shop as a model" lead="The figures every “what if” starts from. Simple on purpose: it is a model, not your real shop.">
            <TryTabs open="model" />
            <Load q={q}>{(d) => <Parts key={String(d.pack)} d={d} />}</Load>
        </Page>
    );
}

function Parts({ d }: { d: Model }) {
    const { can } = useMe();
    const { send, busy, errors } = useSend();
    const f = useForm({ pack: d.pack === null ? '' : String(d.pack) }, errors);
    return (
        <>
            <Grid min={200}>
                <Tile name="Complete" value={`${Math.round((100 * d.known) / d.all)}%`} text={`${d.known} of ${d.all} parts are known`} />
                <Tile name="Stays of your sales" value={d.stays === null ? 'Not known' : `${number(d.stays)}%`} text="Before ads, rent and wages" />
                <Tile name="Checked by you" value={d.checked_on ? day(d.checked_on) : 'Not yet'} text="Look again every three months" />
            </Grid>
            {d.old.length > 0 && <Note tone="wait">Some figures are old: {d.old.map((o) => `${o.name}, ${many(o.days, 'day')}`).join('. ')}.</Note>}
            <Split side={can('workspace.manage') && <>
                <Card title="How much can you pack?">
                    <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ method: 'PUT', path: '/try/model', body: { pack: v.pack === '' ? null : Number(v.pack) }, say: 'Saved' }))}>
                        <Field label="Parcels in a day" type="number" min={1} step="1" {...f.at('pack')} />
                        <Row><Button submit busy={busy}>Save</Button></Row>
                    </form>
                </Card>
                <Card title="Is everything right?"><Mut>Read the list once. Then you know what a “what if” is built on.</Mut><Row><Button kind="main" busy={busy} onClick={() => send({ method: 'PUT', path: '/try/model', body: { right: true }, say: 'Saved' })}>Yes, it is right</Button></Row></Card>
            </>}>
                <Card title="What the model knows">
                    <Table head={['Part', 'Value', 'Trust', '']} keys={d.parts.map((p) => p.name)} rows={d.parts.map((p) => [
                        <span key="n">{p.name}{p.from && <Mut small>{p.from}</Mut>}</span>, p.value === null ? 'Not known' : typeof p.value === 'number' ? money(p.value, d.currency) : p.value, <Pill key="p" tone={FROM[p.trust][1]}>{FROM[p.trust][0]}</Pill>,
                        p.link ? <Button key="b" to={p.link} label={`${p.value === null ? 'Add' : 'Change'}: ${p.name}`}>{p.value === null ? 'Add it' : 'Change'}</Button> : '',
                    ])} />
                    <Mut small>When a part is missing, a “what if” that needs it says that it cannot count this yet. No AI sees these figures.</Mut>
                </Card>
            </Split>
        </>
    );
}

/* ---------- ad budget ---------- */
type AdRow = { id: number; name: string; from: string; now: number; new: number; sales: number; return: number; trend: 'rising' | 'falling' | 'steady' | null; low: number; likely: number; high: number; few: boolean; steps: number; self: boolean };
type Shared = { currency: string; rows: AdRow[]; others: { name: string; from: string; spend: number }[]; up: number; total: { now: number; new: number; sales: number; low: number; likely: number; high: number } | null; stays: number | null; suggested: boolean };
const TREND: Record<string, string> = { rising: ', rising', falling: ', falling', steady: ', steady' };

export function Budget() {
    const q = useGet<Shared>('/budget');
    return (
        <Page title="Share out your ad budget" lead="Move money between ads and see what may happen. Nothing changes before you approve it.">
            <AreaTabs area="campaigns" open="/campaigns/budget" />
            <Load q={q}>{(d) => d.total ? <Share d={d} /> : <Card><p>This page needs ads that report costs and sales of the last 30 days.</p><Row><Button kind="main" to="/campaigns/ads">See your ads</Button></Row></Card>}</Load>
        </Page>
    );
}

function Share({ d: first }: { d: Shared }) {
    const { can } = useMe();
    const go = useNavigate();
    const count = useSend<Shared>();
    const asks = useSend<{ asked: number; by_hand: number; left: string[] }>();
    const [d, setD] = useState(first);
    const [own, setOwn] = useState<Record<number, string>>(() => Object.fromEntries(first.rows.map((r) => [r.id, String(r.new)])));
    const [left, setLeft] = useState<string[]>([]);
    const c = d.currency;
    const t = d.total!;
    const amounts = d.rows.map((r) => ({ id: r.id, amount: Number(own[r.id]) || 0 }));
    const changed = d.rows.some((r) => String(r.new) !== own[r.id]);
    const same = d.rows.every((r) => Math.abs(r.new - r.now) < 0.02 * r.now);
    const profit = (sales: number, spend: number) => (d.stays === null ? null : Math.round(sales * d.stays - spend));
    const ask = () => asks.send({ path: '/budget/ask', body: { amounts }, then: (r) => { setLeft(r.left); toast([r.asked && `${many(r.asked, 'change')} under Approvals`, r.by_hand && `${many(r.by_hand, 'change')} as a task`].filter(Boolean).join(', ') || 'Nothing was asked'); if (!r.left.length) go(r.asked ? '/approvals?show=ads' : '/tasks'); } });
    return (
        <Split side={<>
            <Card title="What we counted with"><Bullets items={['The last 30 days, as each platform counted them.', 'More money brings less for each coin: twice the money brings 1.4 to 1.9 times the sales.', `An ad goes up by ${d.up}% at a time at most. That is your limit.`, 'An ad with fewer than 3 sales gets no more money, because its figures are chance.']} /></Card>
            <Card title="Take care"><Bullets items={['Each platform counts its own sales, so the same order can be counted twice.', 'Ads need some days to learn after a change.', 'You can undo it at once.']} /></Card>
        </>}>
            <Grid min={160}>
                <Tile name="Ads bring now" value={money(t.sales, c)} text={`For ${money(t.now, c)} in 30 days`} />
                <Tile name={d.suggested ? 'With the suggestion' : 'With your amounts'} value={money(t.likely, c)} text={`${range(t.low, t.high, c)}, for ${money(t.new, c)}`} />
                {d.stays !== null && <Tile name="Stays after ads" value={signed(profit(t.likely, t.new)!, c)} text={`Now ${signed(profit(t.sales, t.now)!, c)}`} />}
            </Grid>
            <Card title="Where the money goes">
                {d.suggested && same && <Note tone="ok">Your money is shared out well. We found no better split. You can still try your own amounts.</Note>}
                <Table head={['Ad', 'Now', 'New, 30 days', 'Likely sales']} keys={d.rows.map((r) => r.id)} rows={d.rows.map((r) => [
                    <span key="n">{r.name}<Mut small>{r.from}. Each 100 brought {number(Math.round(100 * r.return))}{r.trend ? TREND[r.trend] : ''}{r.few ? '. Few sales yet' : ''}</Mut></span>, money(r.now, c),
                    can('content.write') ? <input key="i" type="number" min={0} step="any" className="field max-w-32" aria-label={`New amount for ${r.name}`} value={own[r.id]} onChange={(e) => setOwn({ ...own, [r.id]: e.target.value })} /> : money(r.new, c),
                    <span key="s">{range(r.low, r.high, c)}{r.steps > 1 && <Mut small>In {r.steps} steps</Mut>}{!r.self && Math.abs(r.new - r.now) >= 0.02 * r.now && <Mut small>You change it yourself</Mut>}</span>,
                ])} />
                {left.map((x) => <Note key={x} tone="wait">{x}</Note>)}
                {can('content.write') && <Row>
                    {changed ? <Button kind="main" busy={count.busy} onClick={() => count.send({ path: '/budget/count', body: { amounts }, then: (r) => { setD(r); setOwn(Object.fromEntries(r.rows.map((x) => [x.id, String(x.new)]))); } })}>Count my amounts</Button> : <Button kind="main" busy={asks.busy} disabled={same} onClick={ask}>Ask for this change</Button>}
                    {!d.suggested && <Button onClick={() => { setD(first); setOwn(Object.fromEntries(first.rows.map((r) => [r.id, String(r.new)]))); }}>Back to the suggestion</Button>}
                </Row>}
            </Card>
            {d.others.length > 0 && <Card title="Left out"><Mut>These ads report no sales, so nobody can say what more money would bring.</Mut><Rows>{d.others.map((o) => <Line key={o.from + o.name} title={o.name} text={`${o.from}, ${money(o.spend, c)}`} />)}</Rows></Card>}
        </Split>
    );
}

/* ---------- goals ---------- */
type Goal = { id: number; amount: number; currency: string; month: string; name: string; of: 'shop' | 'channel' | 'product'; now: number; end: { low: number; likely: number; high: number } | null; over: boolean; started: boolean; state: string };
type PlanStep = { key: string; title: string; text: string; link: string; until: string; low: number | null; high: number | null; done: boolean };
type GoalPlan = { target: Goal; plan: { steps: PlanStep[]; marks: { day: string; amount: number; was?: number }[] }; adds: { low: number; likely: number; high: number }; with: { low: number; likely: number; high: number } | null; late: { day: string; amount: number } | null; more: PlanStep[] };
const STATE: Record<string, [string, Tone]> = { reached: ['Reached', 'ok'], well: ['On its way', 'ok'], close: ['Possible', 'wait'], behind: ['Behind', 'bad'], missed: ['Missed', 'bad'], unknown: ['Too early to say', 'off'] };
const month = (d: string) => new Date(`${d}T00:00:00`).toLocaleDateString('en-IN', { month: 'long', year: 'numeric' });

export function Goals() {
    const q = useGet<{ items: Goal[]; currency: string; stores: { id: number; name: string }[]; months: string[] }>('/targets');
    const { can } = useMe();
    return (
        <Page title="Goals" lead="What you want to reach in a month. A goal can become a plan, and we look every Monday whether it works.">
            <How steps={['Set a goal for the whole shop, one shop or one product.', 'Open it to see what will probably come by itself, and which steps could help.', 'Choose the steps and start the plan. Each step becomes a task with a day.']} />
            <Load q={q}>
                {(d) => (
                    <Split side={can('content.write') && <NewGoal key={d.items.length} d={d} />}>
                        {d.items.map((g) => (
                            <Card key={g.id} title={g.name} action={<Pill tone={STATE[g.state][1]}>{STATE[g.state][0]}</Pill>}>
                                <Bar label={month(g.month)} value={g.now} max={g.amount} text={`${money(g.now, g.currency)} of ${money(g.amount, g.currency)}`} />
                                <Mut small>{g.over ? 'This month is over.' : g.end ? `It will probably end at ${range(g.end.low, g.end.high, g.currency)}.` : 'There are too few orders for a forecast.'}</Mut>
                                <Row><Button kind={g.started || g.state === 'reached' ? undefined : 'main'} to={`/goals/${g.id}`} label={`Open: ${g.name}, ${month(g.month)}`}>{g.started ? 'See the plan' : g.over ? 'Open' : 'Make a plan'}</Button></Row>
                            </Card>
                        ))}
                        {!d.items.length && <Card><Mut>No goal yet. Start with the whole shop and this month.</Mut></Card>}
                    </Split>
                )}
            </Load>
        </Page>
    );
}

function NewGoal({ d }: { d: { currency: string; stores: { id: number; name: string }[]; months: string[] } }) {
    const { send, busy, errors } = useSend<{ id: number }>();
    const go = useNavigate();
    const f = useForm({ month: d.months[0], of: 'shop', store: String(d.stores[0]?.id ?? ''), amount: '' }, errors);
    const [product, setProduct] = useState<{ id: number; title: string } | null>(null);
    const of = f.values.of;
    return (
        <Card title="New goal">
            <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ path: '/targets', body: { month: v.month, amount: v.amount, store_id: of === 'channel' ? Number(v.store) : null, product_id: of === 'product' ? product?.id ?? null : null }, say: 'Saved', then: (r) => go(`/goals/${r.id}`) }))}>
                <Select label="Month" {...f.at('month')} options={d.months.map((m): [string, string] => [m, month(m)])} />
                <Select label="For" {...f.at('of')} options={[['shop', 'The whole shop'], ...(d.stores.length ? [['channel', 'One shop or marketplace'] as [string, string]] : []), ['product', 'One product']]} />
                {of === 'channel' && <Select label="Which one?" {...f.at('store')} options={d.stores.map((s): [string, string] => [String(s.id), s.name])} />}
                {of === 'product' && (product ? <Line title={product.title}><Button onClick={() => setProduct(null)}>Another one</Button></Line> : <PickProduct busy={false} action="Choose" pick={setProduct} />)}
                <Field label={`Sales to reach, ${d.currency}`} type="number" min={1} step="any" {...f.at('amount')} required />
                <Row><Button submit kind="main" busy={busy} disabled={of === 'product' && !product}>Save the goal</Button></Row>
                {of === 'shop' && <Mut small>For this month, it is also the goal on your first page.</Mut>}
            </form>
        </Card>
    );
}

export function GoalPage() {
    const { id } = useParams();
    const q = useGet<GoalPlan>(`/targets/${id}`);
    return <Load q={q}>{(d) => <Plan key={`${d.target.started}${d.plan.steps.length}`} d={d} />}</Load>;
}

function Plan({ d }: { d: GoalPlan }) {
    const { can } = useMe();
    const go = useNavigate();
    const { send, busy } = useSend();
    const g = d.target;
    const c = g.currency;
    const offer = g.started ? d.more : d.plan.steps;
    const [on, setOn] = useState<string[]>(() => (g.started ? [] : d.plan.steps.map((s) => s.key)));
    const write = can('content.write') && !g.over;
    const brings = (s: PlanStep) => (s.high === null ? 'Not known' : range(s.low ?? 0, s.high, c));
    const change = async () => {
        const v = await ask({ title: 'Change the goal', text: `Sales to reach in ${month(g.month)}, ${c}`, action: 'Save', input: 'Amount' });
        if (v) send({ method: 'PUT', path: `/targets/${g.id}`, body: { amount: v }, say: 'Saved' });
    };
    const drop = async () => (await ask({ title: 'Delete this goal?', text: 'Its tasks stay.', action: 'Delete', danger: true })) !== null && send({ method: 'DELETE', path: `/targets/${g.id}`, say: 'Deleted', then: () => go('/goals') });
    return (
        <Page title={`${g.name}: ${money(g.amount, c)}`} lead={`Goal for ${month(g.month)}.`} back={['Goals', '/goals']} actions={can('content.write') && <>{write && <Button onClick={() => void change()}>Change the goal</Button>}<Button kind="danger" onClick={() => void drop()}>Delete</Button></>}>
            <Grid min={200}>
                <Tile name="Reached so far" value={money(g.now, c)} text={`${Math.round((100 * g.now) / g.amount)}% of the goal`} />
                <Tile name="Without a plan" value={g.end ? money(g.end.likely, c) : 'Not known'} text={g.end ? `${range(g.end.low, g.end.high, c)} at the end of the month` : 'Too few orders for a forecast'} />
                <Tile name="With the plan" value={d.with ? money(d.with.likely, c) : `${money(d.adds.likely, c)} more`} text={d.with ? range(d.with.low, d.with.high, c) : range(d.adds.low, d.adds.high, c)} />
            </Grid>
            {d.late && <Note tone="wait">On {day(d.late.day)} it should have been {money(d.late.amount, c)}. {d.more.length ? 'Look at the steps below that could still help.' : 'We found no further step that still helps in this month.'} <Link className="font-bold underline" to="/problems/why">Why are sales different?</Link></Note>}
            <Split side={<Card title="Check dates"><Rows>{d.plan.marks.map((m) => <Line key={m.day} title={day(m.day)} text={`Should be at ${money(m.amount, c)}`}>{m.was !== undefined && <Pill tone={m.was >= m.amount ? 'ok' : 'wait'}>It was {money(m.was, c)}</Pill>}</Line>)}</Rows><Mut small>{g.started ? 'The day after, you get a message if it is behind.' : 'We look on these days once the plan runs.'}</Mut></Card>}>
                {g.started && <Card title="The plan"><Steps list={d.plan.steps} brings={brings} /></Card>}
                {offer.length > 0 && !g.over && <Card title={g.started ? 'More that could help' : 'Steps that could help'}>
                    {write ? <div className="flex flex-col gap-3.5">{offer.map((s) => <div key={s.key} className="flex flex-col gap-0.5"><Check label={s.title} value={on.includes(s.key)} onValue={(v) => setOn(v ? [...on, s.key] : on.filter((k) => k !== s.key))} /><Mut small>{s.text} Until {day(s.until)}. Brings: {brings(s)}.</Mut></div>)}</div> : <Steps list={offer} brings={brings} />}
                    <Mut small>Together we count only 90% of the sum, because steps often help the same buyers. Nothing is sent, ordered or changed by this.</Mut>
                    {write && <Row><Button kind="main" busy={busy} disabled={!on.length} onClick={() => send({ path: `/targets/${g.id}/start`, body: { steps: on }, say: 'Each step is a task now' })}>{g.started ? 'Add to the plan' : 'Start the plan'}</Button></Row>}
                </Card>}
                {!offer.length && !g.started && <Card><p>We found no step that still helps in this month. Chances come from your orders, prices, stock and search words.</p><Row><Button to="/chances">See all chances</Button></Row></Card>}
            </Split>
        </Page>
    );
}

const Steps = ({ list, brings }: { list: PlanStep[]; brings: (s: PlanStep) => ReactNode }) => <Table head={['Step', 'Until', 'Brings', '']} keys={list.map((s) => s.key)} rows={list.map((s) => [s.title, day(s.until), brings(s), s.done ? <Pill key="p" tone="ok">Done</Pill> : <Button key="b" to={s.link} label={`Open: ${s.title}`}>Open</Button>])} />;

/* ---------- one price for many places ---------- */
type Place = { id: number; title: string; price: string | null; currency: string | null; store: string; how: 'self' | 'hand' | 'variants' | 'currency' };
const HOW: Record<Place['how'], string> = { self: 'By itself, after your yes', hand: 'You change it there yourself', variants: 'Has variants, so you change it yourself', currency: 'Has another currency' };

/** On the page of a product that is sold in more than one place. */
export function EverywhereCard({ id }: { id: number }) {
    const { can, has } = useMe();
    const on = can('content.write') && has('catalogue') && has('prices');
    const q = useGet<{ product: { title: string; price: string | null; currency: string | null }; places: Place[] }>(on ? `/prices/${id}/places` : null);
    return on && q.data && q.data.places.length > 1 ? <Everywhere key={q.data.places.map((p) => p.price).join()} id={id} d={q.data} /> : null;
}

function Everywhere({ id, d }: { id: number; d: { product: { price: string | null; currency: string | null }; places: Place[] } }) {
    const { send, busy, errors, problem } = useSend<{ asked: number; by_hand: number; left: string[] }>();
    const [price, setPrice] = useState(d.product.price ?? '');
    const [on, setOn] = useState(() => d.places.filter((p) => p.how !== 'currency').map((p) => p.id));
    const [left, setLeft] = useState<string[]>([]);
    return (
        <Card title="One price everywhere">
            <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); send({ path: `/prices/${id}/places`, body: { price, places: on }, then: (r) => { setLeft(r.left); toast([r.asked && `${many(r.asked, 'change')} under Approvals`, r.by_hand && 'a task for the others'].filter(Boolean).join(', and ')); } }); }}>
                <Field label={`New price, ${d.product.currency}`} type="number" min={0.01} step="any" value={price} onValue={setPrice} error={errors.price} required />
                {d.places.filter((p) => p.how !== 'currency').map((p) => <div key={p.id}><Check label={`${p.store}, now ${money(p.price, p.currency)}`} value={on.includes(p.id)} onValue={(v) => setOn(v ? [...on, p.id] : on.filter((x) => x !== p.id))} /><Mut small>{HOW[p.how]}</Mut></div>)}
                {d.places.some((p) => p.how === 'currency') && <Mut small>Left out, because of another currency: {d.places.filter((p) => p.how === 'currency').map((p) => p.store).join(', ')}.</Mut>}
                {left.map((x) => <Note key={x} tone="wait">{x}</Note>)}
                {errors.places && <Note tone="bad">{problem}</Note>}
                <Row><Button submit kind="main" busy={busy} disabled={!on.length}>Ask for approval</Button></Row>
                <Mut small>You say yes once for all places. When one fails, the others stay as they are and you are told.</Mut>
            </form>
        </Card>
    );
}
