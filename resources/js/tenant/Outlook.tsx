import { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day, many, money, number } from '../lib/format';
import { Area, Button, Card, Check, Field, Grid, How, Line, Load, More, Mut, Note, Page, Pager, Pill, Row, Rows, Split, Table, Tabs, Tile, type Paged, type Tone } from '../lib/ui';
import { useMe } from './me';
import { PickProduct } from './shared';

/* What may come: forecast, chances, risks and decisions. Everything is counted on the server, without AI. */
const TRUST: Record<string, [string, Tone]> = { high: ['High trust', 'ok'], medium: ['Medium trust', 'wait'], low: ['Low trust', 'off'] };
const Trust = ({ of }: { of: string | null }) => of ? <Pill tone={TRUST[of][1]}>{TRUST[of][0]}</Pill> : null;
const range = (low: number | null, high: number | null, currency?: string | null) => (high === null ? 'Not known' : low === null || low === high ? `Up to ${money(high, currency)}` : `${money(low, currency)} to ${money(high, currency)}`);
/** A minus in front of the currency reads better than one behind it. */
const signed = (n: number, currency?: string | null) => (n < 0 ? `− ${money(-n, currency)}` : money(n, currency));

const ForecastTabs = () => <Tabs items={[['Whole shop', '/forecast'], ['Each product', '/forecast/products'], ['How exact it was', '/forecast/exact']]} />;
/** Problems, chances and risks belong together. */
export function LookTabs() {
    const { has } = useMe();
    return <Tabs items={([['Problems', '/problems', 'problems'], ['Chances', '/chances', 'forecast'], ['Risks', '/risks', 'forecast']] as const).filter(([, , part]) => has(part)).map(([name, to]) => [name, to])} />;
}

/* ---------- forecast ---------- */
type Range = { low: number | null; likely: number | null; high: number | null };
type Shop = Range & { why: string | null; currency: string; left_out: string[]; weeks?: number; orders?: number; trust?: string; missed?: boolean; season?: number | null; channels?: (Range & { name: string; old: number; trust: string | null })[]; past?: number[]; ahead?: { low: number; likely: number; high: number }[]; months?: { month: number; percent: number }[] | null; goal: { amount: number; currency: string } | null };
const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

export function Forecast() {
    const q = useGet<Shop>('/forecast');
    return (
        <Page title="Forecast" lead="What the next 30 days may bring if nothing changes. An estimate from your own orders, never a promise.">
            <ForecastTabs />
            <Load q={q}>
                {(f) => f.why ? <Card><p>{f.why}</p><Row><Button to="/connect" kind="main">Connect your shops</Button></Row></Card> : (
                    <>
                        <Grid min={200}>
                            <Tile name="If it goes badly" value={money(f.low, f.currency)} text="About 1 of 10 months is worse" />
                            <Tile name="Most likely in 30 days" value={money(f.likely, f.currency)} text="The last 4 weeks count most" />
                            <Tile name="If it goes well" value={money(f.high, f.currency)} text="About 1 of 10 months is better" />
                        </Grid>
                        {f.missed && <Note tone="wait">Be careful with these figures. Most of the months we tested did not fit our range. <Link to="/forecast/exact" className="underline">See how exact it was</Link></Note>}
                        <Split side={
                            <>
                                <Goal f={f} />
                                <Card title="What is in it">
                                    <Rows>
                                        <Line title={`The last ${f.weeks} weeks`} text={`${many(f.orders ?? 0, 'order')}. Newer weeks count more.`} />
                                        <Line title="Time of the year" text={f.season === null || f.season === undefined ? 'Not in it. This needs about 15 months of orders.' : f.season === 0 ? 'Last year this month was like the ones before.' : `Counted ${Math.abs(f.season)}% ${f.season > 0 ? 'higher' : 'lower'}. That is half of what happened last year, because one year is no rule.`} />
                                        <Line title="Not in it" text={['Days when something was sold out, new ads and new products', ...f.left_out].join('. ')} />
                                    </Rows>
                                </Card>
                            </>
                        }>
                            <Card title="Sales for each week"><Weeks past={f.past!} ahead={f.ahead!} currency={f.currency} /></Card>
                            <Card title="Each channel, next 30 days">
                                <Table head={['Channel', 'Lowest', 'Likely', 'Highest', 'Trust']} rows={f.channels!.map((c) => [<span key="n">{c.name}{c.old > 7 && <Mut small>Its figures are {c.old} days old</Mut>}</span>, c.low === null ? 'Too few orders' : money(c.low, f.currency), money(c.likely, f.currency), money(c.high, f.currency), <Trust key="t" of={c.trust} />])} />
                                {f.channels!.length > 1 && <Mut small>The whole shop has a narrower range than its channels together, because good and bad weeks even out.</Mut>}
                            </Card>
                            {f.months && (
                                <Card title="Times of the year">
                                    {f.months.length ? <Rows>{f.months.map((m) => <Line key={m.month} title={MONTHS[m.month - 1]} text={`${Math.abs(m.percent)}% ${m.percent > 0 ? 'more' : 'less'} than a usual month`} />)}</Rows> : <Mut>No month was very different from the others.</Mut>}
                                    <Mut small>From 14 months of your orders. Each further year makes it more exact.</Mut>
                                </Card>
                            )}
                        </Split>
                    </>
                )}
            </Load>
        </Page>
    );
}

function Goal({ f }: { f: Shop }) {
    if (!f.goal || f.goal.currency !== f.currency) return <Card title="Your target"><Mut>You have no sales target for a month yet.</Mut><Button to="/">Set one on the first page</Button></Card>;
    const off = f.likely! - f.goal.amount;
    return (
        <Card title="Your target for a month">
            <b className="text-xl">{money(f.goal.amount, f.currency)}</b>
            <p>{off >= 0 ? 'The likely amount reaches it.' : f.high! >= f.goal.amount ? `The likely amount is ${money(-off, f.currency)} below it. It is possible, but needs something extra.` : `Even a good month stays ${money(f.goal.amount - f.high!, f.currency)} below it.`}</p>
            <Row><Button to="/chances" kind={off < 0 ? 'main' : 'plain'}>See chances</Button></Row>
        </Card>
    );
}

/** Weeks that were, then weeks that may come with their range. The line above names the bar under the pointer or in focus. */
function Weeks({ past, ahead, currency }: { past: number[]; ahead: { low: number; likely: number; high: number }[]; currency: string }) {
    const [at, setAt] = useState<number | null>(null);
    const all = [...past.map((v) => ({ low: v, likely: v, high: v })), ...ahead];
    const top = Math.max(...all.map((w) => w.high), 1);
    const name = (i: number) => (i < past.length ? (i === past.length - 1 ? 'Last week' : `${past.length - i} weeks ago`) : i === past.length ? 'Next week' : `In ${i - past.length + 1} weeks`);
    const text = (i: number) => (i < past.length ? money(past[i], currency) : `${money(all[i].likely, currency)}, between ${money(all[i].low, currency)} and ${money(all[i].high, currency)}`);
    const move = (by: number) => setAt(Math.min(all.length - 1, Math.max(0, (at ?? (by > 0 ? -1 : all.length)) + by)));
    const tall = (v: number) => `${(100 * v) / top}%`;
    return (
        <div className="flex flex-col gap-1.5">
            <p className="min-h-6 text-sm" aria-live="polite">{at === null ? <span className="text-mut flex flex-wrap gap-x-4"><span><i className="bg-blue mr-1.5 inline-block size-3 rounded-sm align-[-1px]" />Sold</span><span><i className="bg-sky border-blue mr-1.5 inline-block size-3 rounded-sm border align-[-1px]" />May come, 8 of 10 cases</span></span> : <><b>{text(at)}</b> {name(at)}</>}</p>
            <div role="group" tabIndex={0} aria-label="Sales and forecast for each week. Use the arrow keys to read each bar." className="border-edge flex h-44 border-b"
                onKeyDown={(e) => { if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') { e.preventDefault(); move(e.key === 'ArrowRight' ? 1 : -1); } }} onMouseLeave={() => setAt(null)} onBlur={() => setAt(null)}>
                {all.map((w, i) => (
                    <div key={i} className="relative flex h-full min-w-0 flex-1 justify-center px-px" onMouseEnter={() => setAt(i)} onClick={() => setAt(i)}>
                        {i < past.length ? <div className={`absolute bottom-0 w-[calc(100%-2px)] max-w-8 rounded-t ${at === i ? 'bg-navy' : 'bg-blue'}`} style={{ height: tall(w.likely) }} /> : (
                            <>
                                <div className={`absolute w-[calc(100%-2px)] max-w-8 rounded border ${at === i ? 'border-navy bg-sky' : 'border-blue bg-sky'}`} style={{ bottom: tall(w.low), height: tall(w.high - w.low) }} />
                                <div className={`absolute h-0.5 w-[calc(100%-2px)] max-w-8 ${at === i ? 'bg-navy' : 'bg-blue'}`} style={{ bottom: tall(w.likely) }} />
                            </>
                        )}
                    </div>
                ))}
            </div>
            <div className="text-mut flex justify-between text-sm"><span>{many(past.length, 'week')} ago</span><span>In 4 weeks</span></div>
            <details><summary className="link min-h-7 w-fit">Show as a table</summary><Table head={['Week', 'Sales']} rows={all.map((_, i) => [name(i), text(i)])} /></details>
        </div>
    );
}

type Item = { id: number; title: string; stock: number | null; low: number; likely: number; high: number; soon: number | null; late: number | null; order_by: string | null; order: number | null; stage: 'new' | 'growing' | 'steady' | 'ending' | null };
const STAGE: Record<string, [string, Tone, string]> = { new: ['Just started', 'info', 'Watch it'], growing: ['Growing', 'ok', 'Keep enough in stock'], steady: ['Steady', 'off', 'Protect it'], ending: ['Ending', 'wait', 'Decide: an offer, or stop'] };
const until = (p: Item) => (p.stock === null ? 'Stock not known' : p.stock === 0 ? 'Sold out' : p.soon === null || p.soon > 120 ? 'More than 4 months' : p.late === null || p.late > 120 ? `${p.soon} days or more` : p.soon === p.late ? many(p.soon, 'day') : `${p.soon} to ${p.late} days`);

export function ForecastProducts() {
    const q = useGet<{ items: Item[]; lead: number; more: number; stages: boolean }>('/forecast/products');
    const { can } = useMe();
    const { send, busy, errors } = useSend();
    const [lead, setLead] = useState<string | null>(null);
    return (
        <Page title="Forecast for each product" lead="How many pieces you may sell in 30 days, and whether your stock is enough.">
            <ForecastTabs />
            <Load q={q}>
                {(d) => !d.items.length ? <Card><p>There are too few sales for this yet. A product needs 8 weeks of orders and at least 5 sold pieces.</p></Card> : (
                    <>
                        <Card title="Next 30 days">
                            <Table head={['Product', 'In stock', 'May sell', 'Stock lasts', 'Order by', '']} keys={d.items.map((p) => p.id)} rows={d.items.map((p) => [
                                p.title, p.stock === null ? '' : number(p.stock), `${number(p.low)} to ${number(p.high)}`, until(p), p.order_by && p.stage !== 'ending' ? <Pill key="o" tone={p.stock === 0 ? 'bad' : 'wait'}>{day(p.order_by)}</Pill> : p.stock === null ? '' : 'No need',
                                p.order_by && p.stage !== 'ending' ? <Button key="b" to={`/decisions/new?product=${p.id}&about=stock`} label={`Compare options: ${p.title}`}>Compare options</Button> : '',
                            ])} />
                            {d.more > 0 && <Mut small>{many(d.more, 'more product')} with fewer sales.</Mut>}
                        </Card>
                        <Grid min={320}>
                            <Card title="Where your products stand">
                                {d.stages ? (['new', 'growing', 'steady', 'ending'] as const).map((s) => { const list = d.items.filter((p) => p.stage === s); return list.length ? <div key={s} className="flex flex-col gap-1"><Row><Pill tone={STAGE[s][1]}>{STAGE[s][0]}</Pill><Mut small>{STAGE[s][2]}</Mut></Row><span>{list.slice(0, 8).map((p) => p.title).join(', ')}{list.length > 8 ? ` and ${list.length - 8} more` : ''}</span></div> : null; }) : <Mut>This needs 6 months of orders.</Mut>}
                                <Mut small>The last 13 weeks next to the 13 weeks before. New products show no stage at first.</Mut>
                            </Card>
                            <Card title="How long new pieces need">
                                <p>“Order by” is counted with <b>{many(d.lead, 'day')}</b>, from your order to your shelf.</p>
                                {can('workspace.manage') && <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); send({ method: 'PUT', path: '/outlook', body: { lead_days: Number(lead ?? d.lead) }, say: 'Saved' }); }}><Field label="Days" type="number" min={1} max={365} value={lead ?? d.lead} onValue={setLead} error={errors.lead_days} required /><Row><Button submit busy={busy}>Save</Button></Row></form>}
                                <Mut small>We never order anything. You get a task, and you order yourself.</Mut>
                            </Card>
                        </Grid>
                    </>
                )}
            </Load>
        </Page>
    );
}

type Tried = { from: string; to: string; low: number; likely: number; high: number; true: number; percent: number; inside: boolean };
export function Exact() {
    const q = useGet<{ currency: string; tried: Tried[]; off: number | null; inside: number; why: string | null }>('/forecast/exact');
    return (
        <Page title="How exact are our forecasts?" lead="We hide the last months from the computer, let it guess them, and compare. You see the good and the bad ones.">
            <ForecastTabs />
            <Load q={q}>
                {(d) => d.why ? <Card><p>{d.why}</p></Card> : (
                    <>
                        <Grid min={200}>
                            <Tile name="Usually wrong by" value={`${d.off}%`} text={`Average of ${many(d.tried.length, 'month')}`} />
                            <Tile name="Inside the range" value={`${d.inside} of ${d.tried.length}`} text="It should be about 8 of 10" />
                            <Tile name="Tendency" value={d.tried.every((t) => t.percent > 5) ? 'Too high' : d.tried.every((t) => t.percent < -5) ? 'Too low' : 'None'} text={`${d.tried.filter((t) => t.percent < 0).length} too low, ${d.tried.filter((t) => t.percent > 0).length} too high`} />
                        </Grid>
                        <Card title="Guess and truth">
                            <Table head={['30 days', 'Range', 'Likely', 'What happened', 'Difference']} rows={d.tried.map((t) => [`${day(t.from)} to ${day(t.to)}`, range(t.low, t.high, d.currency), money(t.likely, d.currency), <b key="t">{money(t.true, d.currency)}</b>, <Pill key="p" tone={t.inside ? 'ok' : 'wait'}>{t.percent === 0 ? 'Exact' : `${Math.abs(t.percent)}% too ${t.percent > 0 ? 'high' : 'low'}`}</Pill>])} />
                        </Card>
                        <Card title="When we show no forecast"><p>With less than 8 weeks of orders, or with too few of them. Then the page says what is missing instead of guessing.</p></Card>
                    </>
                )}
            </Load>
        </Page>
    );
}

/* ---------- chances ---------- */
type Chance = { key: string; title: string; text: string; how: string; link: string; action: string; low: number | null; high: number | null; currency: string; once: boolean; work: 'small' | 'medium' | 'large'; trust: string; score: number; parts: Record<string, number>; product: number | null };
type Earlier = { id: number; title: string; low: number | null; high: number | null; currency: string | null; before: number | null; after: number | null; result: string | null; status: string; note: string | null; check_on: string | null };
const RESULT: Record<string, [string, Tone]> = { better: ['It helped', 'ok'], same: ['No difference', 'off'], worse: ['It got worse', 'bad'] };
const PART: Record<string, string> = { value: 'What it could bring', trust: 'How sure the figures are', work: 'How little work it is', undo: 'How easily you can undo it' };

export function Chances() {
    const q = useGet<{ items: Chance[]; points: Record<string, number>; before: Earlier[] }>('/chances');
    return (
        <Page title="Chances" lead="Where more is possible, best first. Counted from your own figures, without AI.">
            <LookTabs />
            <How steps={['Look at a chance and how it was counted.', 'Press **I will do it**. You get a task, and after 30 days we look what came of it.', 'Or press **Not for us**. Then it stays away for 90 days.']} />
            <Load q={q}>
                {(d) => (
                    <>
                        {d.items.map((c) => <One key={c.key} c={c} />)}
                        {!d.items.length && <Card><Mut>Nothing stands out right now. This page needs orders, stock, buyers who agreed to e-mails or Google search words.</Mut></Card>}
                        <Grid min={320}>
                            <Card title="How the score is counted">
                                <Table head={['Part', 'At most']} rows={Object.entries(d.points).map(([k, n]) => [PART[k], many(n, 'point')])} />
                                <Mut small>An amount that nobody knows counts as weak, never as good.</Mut>
                            </Card>
                            <Card title="What came of earlier chances">
                                {d.before.length ? <Rows>{d.before.map((b) => <Line key={b.id} title={b.title} text={b.note ?? (b.check_on ? `We look on ${day(b.check_on)}` : '')}>{b.result && <Pill tone={RESULT[b.result][1]}>{RESULT[b.result][0]}</Pill>}</Line>)}</Rows> : <Mut>Nothing yet.</Mut>}
                                <Button to="/decisions">All decisions</Button>
                            </Card>
                        </Grid>
                    </>
                )}
            </Load>
        </Page>
    );
}

function One({ c }: { c: Chance }) {
    const { can } = useMe();
    const { send, busy } = useSend();
    const decide = (choice: string | null, say: string) => send({ path: '/decisions', body: { title: c.title, choice, key: c.key, product_id: c.product, low: c.low, high: c.high, currency: c.currency, task: choice !== null, link: c.link }, say });
    return (
        <Card title={c.title} action={<Pill tone={c.score >= 65 ? 'ok' : c.score >= 45 ? 'wait' : 'off'}>{c.score} of 100</Pill>}>
            <p>{c.text}</p>
            <Row><b>{c.high === null ? 'Amount not known' : `${range(c.low, c.high, c.currency)} ${c.once ? 'once' : 'in 30 days'}`}</b><Mut small>{c.work === 'small' ? 'Little work' : c.work === 'medium' ? 'Some work' : 'Much work'}</Mut><Trust of={c.trust} /></Row>
            <More title="How was this counted?"><p>{c.how}</p><p>{Object.entries(c.parts).map(([k, n]) => `${PART[k]}: ${n}`).join('. ')}.</p></More>
            <Row>
                <Button to={c.link} kind="main" label={`${c.action}: ${c.title}`}>{c.action}</Button>
                {can('content.write') && <><Button busy={busy} onClick={() => decide('We do it', 'It is a task now. We look what came of it in 30 days.')}>I will do it</Button><Button busy={busy} onClick={() => decide(null, 'Noted. It stays away for 90 days.')}>Not for us</Button></>}
            </Row>
        </Card>
    );
}

/* ---------- risks ---------- */
type Risk = { title: string; text: string; when: string; size: 'high' | 'medium' | 'low'; link: string; action: string };
const SIZE: Record<string, [string, Tone]> = { high: ['High', 'bad'], medium: ['Medium', 'wait'], low: ['Low', 'off'] };

export function Risks() {
    const { can } = useMe();
    const q = useGet<{ items: Risk[]; share: number; lead_days: number }>('/risks');
    const { send, busy, errors } = useSend();
    const [share, setShare] = useState<string | null>(null);
    return (
        <Page title="Risks" lead="What may go wrong later, early enough to do something.">
            <LookTabs />
            <Load q={q}>
                {(d) => (
                    <Split side={
                        <>
                            <Card title="What counts as a risk">
                                <Rows>
                                    <Line title="Stock" text={`Sold out before new pieces can arrive, counted with ${many(d.lead_days, 'day')}`} />
                                    <Line title="Margin" text="Less stays than your own limit" />
                                    <Line title="One of everything" text={`One channel, product or supplier above ${d.share}%`} />
                                    <Line title="Money" text="The bank account falls below your limit" />
                                    <Line title="Access" text="A sign-in that ends" />
                                </Rows>
                            </Card>
                            {can('workspace.manage') && (
                                <Card title="Your limit">
                                    <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); send({ method: 'PUT', path: '/outlook', body: { share: Number(share ?? d.share) }, say: 'Saved' }); }}>
                                        <Field label="Tell me when one has more than, %" type="number" min={10} max={100} value={share ?? d.share} onValue={setShare} error={errors.share} required />
                                        <Row><Button submit busy={busy}>Save</Button><Button to="/products/prices">Change the margin limit</Button></Row>
                                    </form>
                                </Card>
                            )}
                        </>
                    }>
                        <Card title={d.items.length ? many(d.items.length, 'risk') : 'No risk found'}>
                            {d.items.length ? <Rows>{d.items.map((r) => <Line key={r.title} title={r.title} text={`${r.text} ${r.when}.`}><Pill tone={SIZE[r.size][1]}>{SIZE[r.size][0]}</Pill><Button to={r.link} label={`${r.action}: ${r.title}`}>{r.action}</Button></Line>)}</Rows> : <Mut>Nothing is above your limits. What we do not know cannot show here, such as a rule that a marketplace changes tomorrow.</Mut>}
                        </Card>
                    </Split>
                )}
            </Load>
        </Page>
    );
}

/* ---------- decisions ---------- */
type Decision = { id: number; title: string; choice: string | null; why: string | null; status: 'waiting' | 'done' | 'no'; result: string | null; note: string | null; before: number | null; after: number | null; currency: string | null; check_on: string | null; created_at: string; product: { id: number; title: string } | null; user: { name: string } | null };

export function Decisions() {
    const { can } = useMe();
    const [page, setPage] = useState(1);
    const q = useGet<Paged<Decision>>(`/decisions${search({ page })}`);
    return (
        <Page title="Your decisions" lead="What you decided, why, and what came of it." actions={can('content.write') && <Button to="/decisions/new" kind="main">Help me decide</Button>}>
            <Load q={q}>
                {(d) => (
                    <>
                        {d.data.map((x) => <Made key={x.id} d={x} />)}
                        {!d.data.length && <Card><Mut>Nothing yet. Write down a decision, and read in some months why you made it.</Mut></Card>}
                        <Pager page={d} go={setPage} />
                    </>
                )}
            </Load>
        </Page>
    );
}

function Made({ d }: { d: Decision }) {
    const { can } = useMe();
    const { send, busy } = useSend();
    const judge = (result: string) => send({ path: `/decisions/${d.id}/result`, body: { result }, say: 'Thank you' });
    const remove = async () => { if ((await ask({ title: 'Delete this decision?', text: d.title, action: 'Delete', danger: true })) !== null) send({ method: 'DELETE', path: `/decisions/${d.id}` }); };
    return (
        <Card title={d.title} action={d.result ? <Pill tone={RESULT[d.result][1]}>{RESULT[d.result][0]}</Pill> : <Pill>{d.status === 'no' ? 'You said no' : `We look on ${day(d.check_on)}`}</Pill>}>
            {d.choice && <p><b>{d.choice}</b></p>}
            {d.why && <p>{d.why}</p>}
            <Mut small>{[day(d.created_at), d.user?.name, d.product && `About ${d.product.title}`].filter(Boolean).join(', ')}</Mut>
            {d.note && <p>{d.note}</p>}
            {can('content.write') && <Row>{d.status === 'waiting' && <><span>How did it go?</span>{Object.entries(RESULT).map(([k, [name]]) => <Button key={k} busy={busy} onClick={() => judge(k)}>{name}</Button>)}</>}<Button kind="danger" label={`Delete: ${d.title}`} onClick={() => void remove()}>Delete</Button></Row>}
        </Card>
    );
}

type Option = { name: string; likely: number; bad: number; money: number; ready: string; undo: 'yes' | 'no'; left?: number; price?: number };
type Help = { product: { id: number; title: string; currency: string }; about: string; options: Option[]; suggestion: string | null; notes: string[]; missing: string | null };

export function Decide() {
    const [params, setParams] = useSearchParams();
    const product = params.get('product');
    const about = params.get('about') === 'price' ? 'price' : 'stock';
    return (
        <Page title="Help with a decision" lead="Your options side by side. The app counts, you decide." back={['Your decisions', '/decisions']}>
            {product ? <Options key={product + about} product={product} about={about} other={() => setParams({})} /> : (
                <Split side={<Own />}>
                    <Card title="About a product"><PickProduct busy={false} action="Choose" pick={(p) => setParams({ product: String(p.id), about })} /></Card>
                </Split>
            )}
        </Page>
    );
}

function Options({ product, about, other }: { product: string; about: string; other: () => void }) {
    const q = useGet<Help>(`/decisions/help?product=${product}&about=${about}`);
    return (
        <>
            <Tabs items={[['How many to order', `/decisions/new?product=${product}&about=stock`, about === 'stock'], ['Which price', `/decisions/new?product=${product}&about=price`, about === 'price']]} />
            <Load q={q}>
                {(h) => {
                    const m = (n: number) => signed(n, h.product.currency);
                    const title = `${h.product.title}: ${about === 'stock' ? 'how many to order?' : 'which price?'}`;
                    return (
                        <Split side={<Own title={title} product={h.product.id} options={h.options} pick={h.suggestion} link={about === 'price' ? `/products/${h.product.id}` : '/products/restock'} />}>
                            <Card title={h.product.title} action={<Button onClick={other}>Another product</Button>}>
                                {h.missing ? <><p>{h.missing}</p><Row><Button kind="main" to="/products/prices">Enter costs and fees</Button></Row></> : (
                                    <>
                                        <Table head={['Your options', 'Brings, likely', 'If it goes badly', 'Money needed', 'When', 'Can you undo it?']} rows={h.options.map((o) => [
                                            <b key="n">{o.name}{h.suggestion === o.name && <> <Pill tone="ok">Suggested</Pill></>}</b>, m(o.likely), <span key="b">{m(o.bad)}{!!o.left && <Mut small>{many(o.left, 'piece')} left over</Mut>}</span>, o.money ? m(o.money) : 'None', o.ready, o.undo === 'yes' ? 'Yes' : 'No',
                                        ])} />
                                        {h.notes.map((n) => <Mut key={n} small>{n}</Mut>)}
                                        <Note>The suggestion is counted: the likely result counts 60%, the bad one 40%. What the app cannot know, such as a talk with your supplier, only you can weigh.</Note>
                                    </>
                                )}
                            </Card>
                        </Split>
                    );
                }}
            </Load>
        </>
    );
}

function Own({ title, product, options, pick, link }: { title?: string; product?: number; options?: Option[]; pick?: string | null; link?: string }) {
    const { can } = useMe();
    const go = useNavigate();
    const { send, busy, errors } = useSend();
    const f = useForm({ title: title ?? '', choice: pick ?? options?.[0]?.name ?? '', own: '', why: '', task: true }, errors);
    if (!can('content.write')) return null;
    const v = f.values;
    const listed = !!options?.length;
    return (
        <Card title={title ? 'Your decision' : 'Something else'}>
            <form className="flex flex-col gap-3.5" onSubmit={f.submit(() => send({ path: '/decisions', body: { title: v.title, choice: listed && v.choice !== 'other' ? v.choice : v.own, why: v.why || null, task: v.task, product_id: product ?? null, options: options?.map((o) => ({ name: o.name, likely: o.likely, bad: o.bad, money: o.money })) ?? null, link: link ?? null }, say: 'Saved. We look at it again in 30 days.', then: () => go('/decisions') }))}>
                {!title && <Field label="What is it about?" {...f.at('title')} placeholder="Do we sell to companies?" maxLength={300} required />}
                {listed && <fieldset className="flex flex-col gap-2.5"><legend className="mb-2 font-semibold">What do you do?</legend>{[...options!.map((o) => o.name), 'other'].map((n) => <Check key={n} radio name="choice" label={n === 'other' ? 'Something else' : n} value={v.choice === n} onValue={() => f.set('choice', n)} />)}</fieldset>}
                {(!listed || v.choice === 'other') && <Field label={listed ? 'What?' : 'What do you decide?'} value={v.own} onValue={(x) => f.set('own', x)} error={errors.choice} maxLength={200} required />}
                <Area label="Why? (optional)" {...f.at('why')} hint="You will be glad to read it in three months." maxLength={500} />
                <Check label="Make a task from it" {...f.at('task')} />
                <Row><Button submit kind="main" busy={busy}>Save my decision</Button></Row>
                <Mut small>The agent never orders at a supplier and never changes a price by this. You do it, or ask for it on the next page.</Mut>
            </form>
        </Card>
    );
}
