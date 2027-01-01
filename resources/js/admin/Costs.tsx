import { useState } from 'react';
import { Link } from 'react-router-dom';
import { download, search, useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { many, money, number } from '../lib/format';
import { Bar, Button, Card, Check, Field, Grid, How, Line, Load, Mut, Note, Page, Pill, Row, Rows, Select, Table, Tabs, Tile } from '../lib/ui';
import { TABS } from './Errors';
import { useGroup, useSettings, type Values } from './shared';

const dollars = (n: number) => `$${n.toFixed(2)}`;

/* ---------- What each customer costs ---------- */
type Customer = { id: number; name: string; plan: string | null; currency: string; income: number; usd: number; cost: number | null; left: number | null };
type Costs = { month: string; rate: number; rows: Customer[]; income: number; paying: number; other_currencies: number; usd: number; cost: number | null; left: number | null; work: { name: string; usd: number }[] };
const MONTHS = Array.from({ length: 12 }, (_, i) => { const d = new Date(new Date().getFullYear(), new Date().getMonth() - i, 1); return [`${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`, d.toLocaleDateString('en-GB', { month: 'long', year: 'numeric' })] as [string, string]; });

export function Costs() {
    const [month, setMonth] = useState(MONTHS[0][0]);
    const q = useGet<Costs>(`/costs${search({ month })}`);
    const cost = (d: Costs, usd: number) => (d.rate > 0 ? money(Math.round(usd * d.rate)) : dollars(usd));
    return (
        <Page title="What each customer costs" lead="Income, AI cost and what is left." back={['Overview', '/']} actions={<Button href={download(`/costs/export${search({ month })}`)}>Export CSV</Button>}>
            <Tabs items={TABS} />
            <How steps={['Enter the exchange rate once under **Settings > Trial and billing**. AI providers bill in dollars.', 'Customers that cost more than they pay come first.', 'Give such a customer a bigger plan, or a cheaper AI under **AI team and features**.']} />
            <Load q={q}>
                {(d) => (
                    <>
                        <div className="max-w-60"><Select label="Month" value={month} onValue={setMonth} options={MONTHS} /></div>
                        {!d.rate && <Note tone="wait"><b>No exchange rate yet.</b> AI cost is shown in dollars, and “left” cannot be worked out. <Link className="font-bold underline" to="/settings/billing">Enter the rate</Link></Note>}
                        <Grid min={210}>
                            <Tile name="Income" value={money(d.income)} text={many(d.paying, 'paying customer')} />
                            <Tile name="AI and pictures" value={cost(d, d.usd)} text={d.cost !== null && d.income > 0 ? `${Math.round((100 * d.cost) / d.income)}% of income` : 'For all customers'} />
                            <Tile name="Left" value={d.left === null ? 'Not known' : money(d.left)} text={d.left === null ? 'Needs the exchange rate' : 'Before server and your time'} />
                        </Grid>
                        <Card title="Customers">
                            <Table head={['Workspace', 'Plan', 'Income', 'AI cost', 'Left', '']} keys={d.rows.map((r) => r.id)} empty="No customer paid or used the AI in this month."
                                rows={d.rows.map((r) => [<Link className="link" to={`/workspaces/${r.id}`}>{r.name}</Link>, r.plan, money(r.income, r.currency), r.cost === null ? dollars(r.usd) : money(r.cost), r.left === null ? <span className="text-mut">Not known</span> : money(r.left), r.left !== null && (r.left < 0 ? <Pill tone="bad">Costs more than it pays</Pill> : <Pill tone="ok">Good</Pill>)])} />
                            {d.other_currencies > 0 && <Mut small>{many(d.other_currencies, 'customer pays', 'customers pay')} in another currency and are not part of the sums.</Mut>}
                        </Card>
                        {d.work.length > 0 && <Card title="What costs the most">{d.work.map((w) => <Bar key={w.name} label={w.name} value={w.usd} max={d.work[0].usd} text={cost(d, w.usd)} />)}</Card>}
                        <Mut small>Income is the monthly part of payments that you recorded yourself. Client workspaces count for their agency. AI cost uses the prices you entered for each provider; web searches are not included.</Mut>
                    </>
                )}
            </Load>
        </Page>
    );
}

/* ---------- Which AI for which work, and who has which part ---------- */
type Feature = { key: string; name: string; about: string; who: string };
type Switches = { features: Feature[]; plans: { slug: string; name: string }[]; chosen: { id: number; name: string; features: Record<string, boolean> }[]; customers: { id: number; name: string }[]; stopped: boolean };

export const Features = () => <Load q={useSettings()}>{(d) => <FeaturesForm routing={d.values.routing} agent={d.values.agent} />}</Load>;

function FeaturesForm({ routing, agent }: { routing: Values; agent: Values }) {
    const q = useGet<Switches>('/features');
    const r = useGroup('routing', routing);
    const a = useGroup('agent', agent);
    const { send, busy } = useSend();
    const order: [string, string][] = [['order', 'The order under Providers'], ['cheap', 'Free and cheap ones first'], ['paid', 'Paid ones first'], ['strong', 'The strongest first']];
    const stop = async (on: boolean) => {
        if ((await ask(on ? { title: 'Stop the AI work of all customers?', text: 'Agents and automations stop, and nothing is published for anybody. The shops keep working. Every customer sees a note.', action: 'Stop all AI work', danger: true } : { title: 'Start the AI work again?', text: 'Posts whose time has passed are not sent late. The customers get a notice and choose a new time.', action: 'Start again' })) !== null) send({ path: '/stop', body: { stop: on }, say: on ? 'All AI work is stopped' : 'All AI work runs again' });
    };
    return (
        <Page title="AI team and features" lead="Decide which AI does which work, and which parts customers see." back={['Overview', '/']}>
            <Grid min={360}>
                <form onSubmit={(e) => { e.preventDefault(); r.save(); }}>
                    <Card title="Which AI for which work">
                        <Select label="Simple work: sort, shorten, tag" {...r.at('ai.route.simple')} options={order} />
                        <Select label="Texts for customers" {...r.at('ai.route.texts')} options={order} />
                        <Select label="Plans and hard questions" {...r.at('ai.route.plans')} options={order} />
                        <Mut small>When one reaches its limit, the next takes over by itself. “Cheap” and “strong” go by the prices you entered for each provider.</Mut>
                        <Row><Button submit kind="main" busy={r.busy} disabled={!r.changed}>Save</Button><Button to="/providers/ai">Open AI providers</Button></Row>
                    </Card>
                </form>
                <form onSubmit={(e) => { e.preventDefault(); a.save(); }}>
                    <Card title="Limits for one job">
                        <Field label="Steps" type="number" min={2} max={10} {...a.at('agent.max_steps')} required />
                        <Field label="Minutes of work" type="number" min={2} max={240} {...a.at('agent.max_minutes')} required />
                        <Field label="Cost in US dollars" type="number" min={0} step="0.01" {...a.at('agent.max_cost')} required />
                        <Mut small>A job that reaches a limit stops. What it made so far is kept.</Mut>
                        <Row><Button submit kind="main" busy={a.busy} disabled={!a.changed}>Save</Button></Row>
                    </Card>
                </form>
            </Grid>
            <Load q={q}>
                {(d) => (
                    <>
                        <Card title="Features"><Rows>{d.features.map((f) => <One key={`${f.key}-${f.who}`} f={f} d={d} />)}</Rows></Card>
                        <Card title="Emergency">
                            <p>{d.stopped ? <><Pill tone="bad">Stopped</Pill> The AI work of all customers is stopped.</> : 'Stops the AI work of all customers at once. Shops keep working.'}</p>
                            <Button kind={d.stopped ? 'main' : 'danger'} busy={busy} onClick={() => void stop(!d.stopped)}>{d.stopped ? 'Start again' : 'Stop all AI work'}</Button>
                        </Card>
                    </>
                )}
            </Load>
        </Page>
    );
}

function One({ f, d }: { f: Feature; d: Switches }) {
    const { send, busy } = useSend();
    const [open, setOpen] = useState(false);
    const kind = f.who.startsWith('plans:') ? 'plans' : f.who;
    const [how, setHow] = useState(kind);
    const [plans, setPlans] = useState<string[]>(kind === 'plans' ? f.who.slice(6).split(',') : d.plans.map((p) => p.slug));
    const [customer, setCustomer] = useState('');
    const own = d.chosen.filter((c) => f.key in c.features);
    const text = { all: 'All plans', off: 'Nobody', chosen: 'Only chosen customers', plans: d.plans.filter((p) => plans.includes(p.slug)).map((p) => p.name).join(', ') }[kind];
    const value = how === 'plans' ? `plans:${plans.join(',')}` : how;
    const one = (id: number, on: boolean | null) => send({ method: 'PUT', path: `/features/${id}`, body: { feature: f.key, on }, say: 'Saved' });
    return (
        <Line title={f.name} text={<>{f.about}. <span className="text-ink">{text}{own.length > 0 && `, ${many(own.length, 'customer')} with an own choice`}</span></>}>
            <Pill tone={f.who === 'off' ? 'off' : 'ok'}>{f.who === 'off' ? 'Off' : 'On'}</Pill>
            <Button onClick={() => setOpen(!open)} label={`Change who has: ${f.name}`}>{open ? 'Close' : 'Change'}</Button>
            {open && (
                <div className="bg-ground flex w-full min-w-0 flex-col gap-3.5 rounded-lg p-4">
                    <Select label="Who has it" value={how} onValue={setHow} options={[['all', 'All customers'], ['plans', 'Only some plans'], ['chosen', 'Only chosen customers'], ['off', 'Nobody']]} />
                    {how === 'plans' && <Grid min={150}>{d.plans.map((p) => <Check key={p.slug} label={p.name} value={plans.includes(p.slug)} onValue={(v) => setPlans(v ? [...plans, p.slug] : plans.filter((x) => x !== p.slug))} />)}</Grid>}
                    <Row><Button kind="main" busy={busy} disabled={value === f.who || (how === 'plans' && !plans.length)} onClick={() => send({ method: 'PUT', path: '/settings/features', body: { values: { [`growvia.features.${f.key}`]: value } }, say: 'Saved' })}>Save</Button></Row>
                    <b>Customers with their own choice</b>
                    {own.map((c) => <Row key={c.id} between><span>{c.name}: {c.features[f.key] ? 'has it' : 'does not have it'}</span><Button disabled={busy} onClick={() => one(c.id, null)} label={`Same as everyone: ${c.name}`}>Same as everyone</Button></Row>)}
                    <Select label="Customer" value={customer} onValue={setCustomer} options={[['', 'Choose'], ...d.customers.map((c): [string, string] => [String(c.id), c.name])]} />
                    <Row><Button disabled={busy || !customer} onClick={() => one(Number(customer), true)}>Give it</Button><Button disabled={busy || !customer} onClick={() => one(Number(customer), false)}>Take it away</Button></Row>
                    {f.who === 'off' && <Mut small>“Nobody” also counts for customers with their own choice. Number of customers: {number(d.customers.length)}.</Mut>}
                </div>
            )}
        </Line>
    );
}
