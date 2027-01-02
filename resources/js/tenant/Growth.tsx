import { useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day, many, money, number, when } from '../lib/format';
import { Area, Bar, Button, Card, Field, Grid, Line, Load, Mut, Note, Page, Pill, Row, Rows, Select, Split, Table, Tabs, Tile, type Tone } from '../lib/ui';
import { useMe } from './me';
import { Columns } from './Sales';
import { canTalk, Listen, Talk } from './voice';

/* ---------- the top of the Command Center ---------- */
type Sum = { currency: string; orders: number; total: number; earlier: number; earlier_orders: number; points: number[] };
type Goal = { key: string; label: string; goal: number; now: number; currency?: string };
type Overview = {
    shops: { id: number; name: string }[]; shop: number | null; days: number; comparable: boolean; dates: string[]; step: number; main: Sum | null; others: Sum[]; visits: number | null; visits_known: boolean; ads_known: boolean; currency: string;
    ads: { currency: string | null; spend: number; clicks: number; conversions: number | null }[] | null; leads: { new: number; good: number };
    briefing: { label: string; text: string; link: [string, string] | null }[]; goals: Goal[];
};
const PERIODS: [number, string][] = [[7, '7 days'], [30, '30 days'], [91, '13 weeks']];

export function GrowthCards() {
    const { has } = useMe();
    const [params] = useSearchParams();
    const days = Number(params.get('days')) || 30;
    const shop = params.get('shop');
    const go = useNavigate();
    const at = (n: number, s: string | null) => `/${search({ days: n === 30 ? null : n, shop: s })}`;
    const q = useGet<Overview>(`/growth${search({ days, shop })}`);
    return (
        <Load q={q}>
            {(d) => {
                const m = d.main;
                const part = m && d.comparable && m.earlier ? Math.round((100 * (m.total - m.earlier)) / m.earlier) : null;
                const time = PERIODS.find(([n]) => n === d.days)?.[1];
                const ads = d.ads?.[0];
                return (
                    <>
                        <Card title={part === null ? 'How your shop is doing' : part === 0 ? `Sales are the same as in the ${time} before` : `Sales are ${part > 0 ? 'up' : 'down'} ${number(Math.abs(part))}% on the ${time} before`} action={has('plan') ? <Button to="/week" kind="main">Plan for this week</Button> : null}>
                            <Tabs label="Period" items={PERIODS.map(([n, label]) => [label, at(n, shop), d.days === n])} />
                            {d.shops.length > 1 && <Select label="Shop" value={d.shop ?? ''} onValue={(v) => go(at(d.days, v || null))} options={[['', 'All shops'], ...d.shops.map((s): [number, string] => [s.id, s.name])]} hint={d.shop ? 'Sales and orders are of this shop. The rest is of the whole workspace.' : undefined} />}
                            <Grid min={170}>
                                <Tile name="Sales" value={m ? money(m.total, m.currency) : 'None yet'} text={m && d.comparable ? `${money(m.earlier, m.currency)} before` : m ? 'Too early to compare' : 'Connect your shop to see them'} />
                                <Tile name="Orders" value={number(m?.orders)} text={m?.orders ? `${money(Math.round(m.total / m.orders), m.currency)} on average` : 'In this time'} />
                                <Tile name="Visits" value={d.visits === null ? 'Not known' : number(d.visits)} text={d.visits === null ? (d.visits_known ? 'Known for 30 days only' : 'Connect Google Analytics') : m?.orders && !d.shop && d.visits >= m.orders ? `${number(Math.round((1000 * m.orders) / d.visits) / 10)} orders for 100 visits` : 'From Google Analytics'} />
                                <Tile name="Ads" value={ads ? money(ads.spend, ads.currency) : 'Not known'} text={ads ? [many(ads.clicks, 'click'), ads.conversions !== null && `${number(ads.conversions)} results`].filter(Boolean).join(', ') : d.ads_known ? 'Known for 30 days only' : 'No ad account connected'} />
                                <Tile name="New leads" value={number(d.leads.new)} text={`${number(d.leads.good)} fit well`} />
                            </Grid>
                            {m && m.orders > 0 && <Columns key={d.days} dates={d.dates} points={m.points} step={d.step} currency={m.currency} />}
                            {d.others.some((o) => o.orders > 0) && <Mut small>Also {d.others.filter((o) => o.orders > 0).map((o) => money(o.total, o.currency)).join(', ')} in other currencies.</Mut>}
                        </Card>
                        <Split side={<Goals key={JSON.stringify(d.goals)} d={d} />}>
                            <Briefing today={d.briefing} plan={has('plan')} />
                        </Split>
                    </>
                );
            }}
        </Load>
    );
}

type Said = { label: string; text: string; link: [string, string] | null }[];
function Briefing({ today, plan }: { today: Said; plan: boolean }) {
    const [days, setDays] = useState(1);
    const q = useGet<Said>(days === 1 ? null : `/growth/briefing?days=${days}`);
    const rows = (list: Said) => <Rows>{list.map((b) => <Line key={b.label} title={b.label} text={b.text}>{b.link && (b.link[1] !== '/week' || plan) && <Button to={b.link[1]} label={`${b.link[0]}: ${b.label}`}>{b.link[0]}</Button>}</Line>)}</Rows>;
    return (
        <Card title="What stands out">
            <Row>{([[1, 'Today'], [7, 'Last 7 days'], [30, 'Last 30 days']] as [number, string][]).map(([n, name]) => <Button key={n} kind={n === days ? 'main' : 'plain'} onClick={() => setDays(n)}>{name}</Button>)}</Row>
            {days === 1 ? rows(today) : <Load q={q}>{rows}</Load>}
            <Mut small>Counted from your figures. No AI credits are used for it.</Mut>
        </Card>
    );
}

function Goals({ d }: { d: Overview }) {
    const { can } = useMe();
    const [open, setOpen] = useState(false);
    const { send, busy, errors } = useSend();
    const of = (key: string) => d.goals.find((g) => g.key === key);
    const f = useForm({ sales: String(of('sales')?.goal ?? ''), currency: of('sales')?.currency ?? d.currency, leads: String(of('leads')?.goal ?? ''), listings: String(of('listings')?.goal ?? '') }, errors);
    const show = (g: Goal, n: number) => (g.currency ? money(n, g.currency) : number(n));
    return (
        <Card title="Goals for this month" action={can('content.write') && !open && <button className="link" onClick={() => setOpen(true)}>{d.goals.length ? 'Change' : 'Set goals'}</button>}>
            {open ? (
                <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ method: 'PUT', path: '/growth/goals', body: { sales: v.sales || null, currency: v.currency || null, leads: v.leads || null, listings: v.listings || null }, say: 'Saved', then: () => setOpen(false) }))}>
                    <Field label="Sales" type="number" min={1} {...f.at('sales')} /><Field label="Currency" {...f.at('currency')} />
                    <Field label="New companies that fit well" type="number" min={1} {...f.at('leads')} /><Field label="Listings with 80 or more" type="number" min={1} {...f.at('listings')} hint="Leave a field empty if you do not need it." />
                    <Row><Button submit kind="main" busy={busy}>Save</Button><Button onClick={() => setOpen(false)}>Cancel</Button></Row>
                </form>
            ) : d.goals.length ? d.goals.map((g) => <Bar key={g.key} label={g.label} value={g.now} max={g.goal} text={`${show(g, g.now)} of ${show(g, g.goal)}`} color={g.now >= g.goal ? 'bg-ok' : 'bg-blue'} />) : <Mut>No goals yet. A goal shows each day how far you are.</Mut>}
        </Card>
    );
}

/* ---------- plan for a week ---------- */
type Task = { key: string; title: string; why: string; expected: string; sure: 'low' | 'medium' | 'high'; minutes: number; kind: 'agent' | 'manual'; link: [string, string] | null; status: 'open' | 'started' | 'done' | 'failed'; note?: string | null; task_id: number | null; run_id: number | null };
type WeekData = { plan: { id: number; headline: string; first: boolean; approved_at: string | null; starts_on: string; source: { until: string; missing: { what: string; connect: string }[] }; tasks: Task[] } | null; last: { starts_on: string; rows: { title: string; expected: string; happened: string }[] } | null };
const STATE: Record<string, [string, Tone]> = { started: ['Agent is working', 'info'], done: ['Done', 'ok'], failed: ['Did not work', 'bad'] };
const SURE = { low: 'low', medium: 'medium', high: 'high' };

const upper = (v: string) => v.charAt(0).toUpperCase() + v.slice(1);

export function Week() {
    const { can } = useMe();
    const q = useGet<WeekData>('/week', (d) => (d?.plan?.tasks.some((t) => t.status === 'started') ? 5000 : false));
    const { send, now } = useSend();
    const may = can('content.write');
    const again = async () => {
        if ((await ask({ title: 'Plan again?', text: 'Tasks that are open get replaced. What was started or done stays. It uses 1 AI credit.', action: 'Plan again' })) !== null) send({ path: '/week', say: 'The new plan is ready' });
    };
    return (
        <Load q={q}>
            {({ plan, last }) => {
                const open = plan?.tasks.filter((t) => t.status === 'open') ?? [];
                const mine = open.filter((t) => t.kind === 'agent').length;
                return (
                    <Page title={plan?.first ? 'Your first 7 days' : 'Your plan for this week'} lead={plan?.headline ?? 'The tasks that help your shop most, each with the reason.'}
                        actions={may && plan ? <>{open.length > 0 && !plan.approved_at && <Button kind="main" busy={now === `/week/${plan.id}/start`} onClick={() => send({ path: `/week/${plan.id}/start`, say: mine ? 'The agent starts now' : 'Your tasks are in the list' })}>Approve the plan</Button>}<Button busy={now === '/week'} onClick={() => void again()}>Plan again</Button></> : null}>
                        <Tabs items={WEEKS.map(([n, to]) => [n, to, to === '/week'])} />
                        {!plan && (
                            <Card title="No plan for this week yet">
                                <p>The agent looks at your orders, products, companies and connections, and picks the 3 to 7 tasks that help most. This uses 1 AI credit.</p>
                                {may && <Button kind="main" busy={now === '/week'} onClick={() => send({ path: '/week' })}>Plan this week</Button>}
                            </Card>
                        )}
                        {plan && (
                            <>
                                {open.length > 0 && !plan.approved_at && may && <Note>{mine ? `When you approve, the agent starts with ${many(mine, 'task')}. ` : ''}The rest goes to your task list. Nothing is published before you check it.</Note>}
                                <Card title={plan.tasks.length ? `${many(plan.tasks.length, 'task')}, the most useful first` : 'Nothing to do'}>
                                    {plan.tasks.length ? (
                                        <ol className="divide-line flex flex-col divide-y">
                                            {plan.tasks.map((t, i) => (
                                                <li key={i} className="flex flex-wrap items-start gap-3.5 py-4 first:pt-0 last:pb-0">
                                                    <span className="bg-sky text-blue inline-flex size-8 flex-none items-center justify-center rounded-full font-bold">{i + 1}</span>
                                                    <div className="flex min-w-0 flex-[1_1_240px] flex-col gap-1">
                                                        <b className="break-words">{plan.first && <span className="text-mut font-semibold">Day {i + 1}: </span>}{t.title}</b>
                                                        <span>{t.why}</span>
                                                        <span><b>Expected:</b> {upper(t.expected)}</span>
                                                        <Mut small>Sure: {SURE[t.sure]}. You need about {many(t.minutes, 'minute')}</Mut>
                                                        {t.note && <Mut small>{t.note}</Mut>}
                                                    </div>
                                                    <div className="flex flex-wrap items-center gap-2.5">
                                                        {t.status !== 'open' && <Pill tone={STATE[t.status][1]}>{STATE[t.status][0]}</Pill>}
                                                        {t.status === 'open' && may && t.kind === 'agent' && <Button kind="main" busy={now === `/week/${plan.id}/start/${i}`} label={`Let the agent do it: ${t.title}`} onClick={() => send({ path: `/week/${plan.id}/start/${i}`, say: 'The agent starts now' })}>Let the agent do it</Button>}
                                                        {t.link && <Button to={t.link[1]} label={`${t.link[0]}: ${t.title}`}>{t.link[0]}</Button>}
                                                        {t.status === 'open' && may && t.kind === 'manual' && <Button busy={now === `/week/${plan.id}/done/${i}`} label={`Mark as done: ${t.title}`} onClick={() => send({ path: `/week/${plan.id}/done/${i}` })}>Mark as done</Button>}
                                                    </div>
                                                </li>
                                            ))}
                                        </ol>
                                    ) : <Mut>No task stands out right now.</Mut>}
                                    <Mut small>From your figures until {when(plan.source.until)}. “Expected” is an estimate, not a promise.</Mut>
                                </Card>
                                {plan.source.missing.length > 0 && <Card title="What I can’t see yet"><Rows>{plan.source.missing.map((m) => <Line key={m.what} title={m.what}><Button to={m.connect} label={`Connect for ${m.what}`}>Connect</Button></Line>)}</Rows></Card>}
                            </>
                        )}
                        {last && (
                            <Card title={`What the plan from ${day(last.starts_on)} brought`}>
                                <Table head={['Task', 'Expected', 'What happened']} rows={last.rows.map((r) => [r.title, upper(r.expected), upper(r.happened)])} />
                                <Mut small>These figures are counted. Seasons, prices and ads change them too.</Mut>
                            </Card>
                        )}
                    </Page>
                );
            }}
        </Load>
    );
}

/* ---------- the next 30 days ---------- */
type MonthData = { weeks: { from: string; to: string; minutes: number; tasks: Pick<Task, 'key' | 'title' | 'why' | 'expected' | 'sure' | 'minutes' | 'kind' | 'link'>[] }[]; goals: (Goal & { end: number | null; state: 'reached' | 'early' | 'well' | 'behind' })[] };
const PACE: Record<string, [string, Tone]> = { reached: ['Reached', 'ok'], well: ['On the way', 'ok'], behind: ['Too slow', 'wait'], early: ['Too early to say', 'off'] };
const WEEKS: [string, string][] = [['This week', '/week'], ['Next 30 days', '/week/month']];

export function Month() {
    const q = useGet<MonthData>('/week/month');
    return (
        <Page title="Your next 30 days" lead="What helps your shop most, spread over four weeks.">
            <Tabs items={WEEKS.map(([n, to]) => [n, to, to === '/week/month'])} />
            <Load q={q}>
                {(d) => (
                    <>
                        <Card title="Will you reach your goals?">
                            {d.goals.length ? <Rows>{d.goals.map((g) => { const show = (n: number) => (g.currency ? money(n, g.currency) : number(n)); return <Line key={g.key} title={g.label} text={`${show(g.now)} of ${show(g.goal)} this month${g.end === null ? '' : `. At this speed about ${show(g.end)} at the end`}`}><Pill tone={PACE[g.state][1]}>{PACE[g.state][0]}</Pill></Line>; })}</Rows> : <><Mut>You have no goals for this month yet.</Mut><Button to="/">Set goals</Button></>}
                        </Card>
                        {d.weeks.map((w, i) => (
                            <Card key={w.from} title={`Week ${i + 1}: ${day(w.from)} to ${day(w.to)}`} action={w.minutes > 0 && <Mut small>About {many(w.minutes, 'minute')} for you</Mut>}>
                                {w.tasks.length ? <Rows>{w.tasks.map((t, k) => <Line key={k} title={t.title} text={<>{t.why} <b>Expected:</b> {upper(t.expected)}. Sure: {SURE[t.sure]}.</>}>{t.kind === 'agent' && <Pill tone="info">Agent can do it</Pill>}{t.link && <Button to={t.link[1]} label={`${t.link[0]}: ${t.title}`}>{t.link[0]}</Button>}</Line>)}</Rows> : <Mut>Free so far. New tasks come from fresh figures.</Mut>}
                            </Card>
                        ))}
                        <Mut small>A preview from today’s figures, without AI credits. You start the work under “This week”. “Expected” is an estimate, not a promise.</Mut>
                    </>
                )}
            </Load>
        </Page>
    );
}

/* ---------- questions ---------- */
type Answer = { id: number; question: string; created_at: string; user: { name: string } | null; answer: { short: string; text: string; rows: { label: string; value: string }[]; known: string; estimate: string; missing: string[]; source: string; unsure: string[]; connect: { what: string; connect: string }[]; read_at: string } };
const IDEAS = ['What changed in the last 30 days?', 'What should I restock?', 'Which products sell worse than before?', 'Which ads bring nothing?'];

export function AskShop() {
    const { can, has } = useMe();
    const q = useGet<{ items: Answer[]; missing: { what: string; connect: string }[] }>('/questions');
    const { send, now, errors } = useSend();
    const [text, setText] = useState('');
    const order = useSend<{ rest: string; approval: number | null; say: string | null }>();
    const [done, setDone] = useState<{ say: string; approval: number | null } | null>(null);
    const voice = has('voice');
    const answer = (question: string) => send({ path: '/questions', body: { question }, then: () => setText('') });
    // An order such as “pause the festive ad” is prepared first. What is left is the question.
    const go = (question: string) => {
        setDone(null);
        if (!voice || !/\b(pause|stop|start|resume|switch|turn)\b/i.test(question)) return answer(question);
        order.send({ path: '/questions/command', body: { question }, then: (r) => { if (r.say) setDone({ say: r.say, approval: r.approval }); if (r.rest.length >= 5) answer(r.rest); else setText(''); } });
    };
    const may = can('content.write');
    return (
        <Page title="Ask about your shop" lead="Ask in your own words. The answer uses only your own figures and says where they come from.">
            <Load q={q}>
                {({ items, missing }) => (
                    <Split side={
                        <Card title="Missing something?">
                            <p>If a figure is not known, the answer says so. It never guesses a number.</p>
                            {missing.length > 0 && <Rows>{missing.map((m) => <Line key={m.what} title={m.what} text="Not known yet"><Button to={m.connect} label={`Connect for ${m.what}`}>Connect</Button></Line>)}</Rows>}
                            <Mut small>Names of buyers and what you pay for products never go to an AI.</Mut>
                        </Card>
                    }>
                        {may && (
                            <Card title="Your question">
                                <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); go(text); }}>
                                    <Area label="In your own words" rows={2} value={text} onValue={setText} error={errors.question} placeholder="Why did I sell more this month?" required />
                                    <Row><Button submit kind="main" busy={now === '/questions' || order.busy} disabled={text.trim().length < 5}>Ask, 1 credit</Button>{voice && <Talk heard={setText} disabled={!!now || order.busy} />}</Row>
                                    {voice && canTalk() && <Mut small>Your browser turns your voice into text. Some browsers send it to their maker for that. We keep only the words.</Mut>}
                                </form>
                                <Row>{IDEAS.map((i) => <Button key={i} disabled={!!now} onClick={() => setText(i)}>{i}</Button>)}</Row>
                            </Card>
                        )}
                        {done && <Card title={done.approval ? 'Waits for your yes' : 'This needs you'}><p>{done.say}</p>{done.approval ? <Row><Button kind="main" to="/approvals/one">Look at it and decide</Button></Row> : <Row><Button to="/campaigns/ads">Open your ads</Button></Row>}</Card>}
                        {items.map((i) => <Reply key={i.id} i={i} may={may} />)}
                        {!items.length && <Card><Mut>Nobody asked anything yet.</Mut></Card>}
                    </Split>
                )}
            </Load>
        </Page>
    );
}

function Reply({ i, may }: { i: Answer; may: boolean }) {
    const { send, now } = useSend();
    const { has } = useMe();
    const a = i.answer;
    return (
        <Card title={i.question}>
            <p className="text-xl leading-snug font-bold break-words">{a.short}</p>
            <p className="break-words">{a.text}</p>
            {a.rows.length > 0 && <Rows>{a.rows.map((r, n) => <Line key={n} title={r.label}><b className="break-words">{r.value}</b></Line>)}</Rows>}
            {a.unsure.length > 0 && <Note tone="wait">I did not find {a.unsure.length === 1 ? 'this number' : 'these numbers'} in your figures: {a.unsure.join(', ')}. Please check before you use {a.unsure.length === 1 ? 'it' : 'them'}.</Note>}
            {(a.known || a.estimate) && <Grid min={220}>{a.known && <div><b>Known from your data</b><p>{a.known}</p></div>}{a.estimate && <div><b>My estimate</b><p>{a.estimate}</p></div>}</Grid>}
            {a.missing.length > 0 && <div><b>What I would need to know</b><ul className="list-disc pl-5">{a.missing.map((m, n) => <li key={n}>{m}</li>)}</ul></div>}
            <Mut small>Source: {a.source || 'your figures'}. Read {when(a.read_at)}{i.user ? `, asked by ${i.user.name}` : ''}.</Mut>
            {has('voice') && <Row><Listen text={`${a.short} ${a.text}`} about={`the answer to ${i.question}`} /></Row>}
            {may && <Row><Button busy={now === '/tasks'} onClick={() => send({ path: '/tasks', body: { title: i.question.slice(0, 250), details: `${a.short} ${a.text}`.slice(0, 5000) }, say: 'It is in your task list' })}>Make a task from this</Button><Button kind="danger" label={`Delete the answer to ${i.question}`} onClick={() => send({ method: 'DELETE', path: `/questions/${i.id}` })}>Delete</Button></Row>}
        </Card>
    );
}

