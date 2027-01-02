import { useState } from 'react';
import { useGet, useSend } from '../lib/api';
import { useForm } from '../lib/form';
import { many, money, number } from '../lib/format';
import { Bar, Bullets, Button, Card, Field, Grid, Line, Load, Mut, Page, Pill, Rows, Select, Split, Table, Tabs, Tile } from '../lib/ui';
import { TABS } from './Errors';

type Sums = Record<string, number> | [];
type Month = { month: string; running: boolean; paying: number; mrr: Sums; new: number; returned: number; lost: number; churn: number | null; collected: Sums; ai_cost: number };
type Data = { months: Month[]; mrr: Sums; paying: number; lost: number; churn: number | null; per_workspace: Sums; costs: { month: string; currency: string; amount: number }[]; winning: { currency: string; spent: number; months: number; customers: number; each: number | null; payback: number | null }[]; trials: { ended: number; paid: number; rate: number | null } };

const label = (m: string, long = false) => new Date(`${m}-01T00:00`).toLocaleDateString('en-GB', { month: 'short', ...(long ? { year: 'numeric' } : {}) });
const sums = (s: Sums) => Object.entries(s).map(([c, v]) => money(v, c)).join(' and ') || money(0);
const dollars = (n: number) => `$${n.toFixed(2)}`;


export function Business() {
    const q = useGet<Data>('/business');
    return (
        <Page title="Business figures" lead="Worked out from the payments you recorded. Nothing here is an estimate of future income." back={['Overview', '/']}>
            <Tabs items={TABS} />
            <Load q={q}>
                {(d) => {
                    const currencies = [...new Set(d.months.flatMap((m) => Object.keys(m.mrr)))];
                    return (
                        <>
                            <Grid min={210}>
                                <Tile name="Monthly recurring revenue" value={sums(d.mrr)} text="From cycles that run today" />
                                <Tile name="Paying workspaces" value={number(d.paying)} text={`${sums(d.per_workspace)} a month on average`} />
                                <Tile name="Lost this month" value={number(d.lost)} text={d.churn === null ? 'Nobody paid the month before' : `${d.churn}% of last month’s customers`} />
                                <Tile name="Trials that became paid" value={d.trials.rate === null ? 'None ended' : `${d.trials.rate}%`} text={`${number(d.trials.paid)} of ${many(d.trials.ended, 'trial')} that ended in 90 days`} />
                            </Grid>
                            <Grid min={420}>
                                {currencies.map((c) => <Bars key={c} title={`Recurring revenue, ${c}`} rows={d.months.map((m) => [m.month, (m.mrr as Record<string, number>)[c] ?? 0])} show={(v) => money(Math.round(v), c)} />)}
                                <Bars title="AI and picture cost, USD" rows={d.months.map((m) => [m.month, m.ai_cost])} show={dollars} />
                            </Grid>
                            <Card title="Month by month">
                                <Table head={['Month', 'Recurring revenue', 'Paying', 'New', 'Came back', 'Lost', 'Collected', 'AI cost']} rows={[...d.months].reverse().map((m) => [`${label(m.month, true)}${m.running ? ', so far' : ''}`, sums(m.mrr), number(m.paying), number(m.new), number(m.returned), `${number(m.lost)}${m.churn ? ` (${m.churn}%)` : ''}`, sums(m.collected), dollars(m.ai_cost)])} />
                            </Card>
                            <Winning d={d} />
                            <Card title="How it is counted">
                                <Bullets items={['A payment for several months counts with its monthly share. Free cycles do not count.', 'A workspace is lost when it had a paid cycle at the end of last month and has none now. Days you still allow after a cycle do not count as paid.', 'Client workspaces are part of their agency and are not counted on their own.', 'Collected also includes AI credit top-ups. Currencies are never added together.', 'AI cost uses the prices you entered for each provider. Without prices it shows $0.']} />
                                <Mut small>Correcting or voiding a payment changes past months too.</Mut>
                            </Card>
                        </>
                    );
                }}
            </Load>
        </Page>
    );
}

/** Spending on new customers, typed by hand, next to what they bring. */
function Winning({ d }: { d: Data }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ month: d.months.at(-1)!.month, currency: 'INR', amount: '' }, errors);
    const save = (body: { month: string; currency: string; amount: number }, say: string) => send({ method: 'PUT', path: '/business/costs', body, say });
    return (
        <Card title="Cost of a new customer">
            <Mut>Add what you spent on ads, fairs or sales people in a month. The app then shows what one new customer costs you.</Mut>
            {d.winning.length > 0 && (
                <Grid min={210}>
                    {d.winning.flatMap((w) => [
                        <Tile key={`${w.currency}-a`} name={`One new customer, ${w.currency}`} value={w.each === null ? 'Not known' : money(w.each, w.currency)} text={`${money(w.spent, w.currency)} in ${many(w.months, 'month')} for ${many(w.customers, 'new customer')}`} />,
                        <Tile key={`${w.currency}-b`} name="Earned back after" value={w.payback === null ? 'Not known' : many(w.payback, 'month')} text={w.payback === null ? 'Needs new and paying customers in this currency' : 'Of average payments, before AI and other costs'} />,
                    ])}
                </Grid>
            )}
            <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => save({ month: v.month, currency: v.currency.trim().toUpperCase(), amount: Number(v.amount) }, 'Saved'))}>
                <Grid min={180}>
                    <Select label="Month" options={[...d.months].reverse().map((m) => [m.month, label(m.month, true)])} {...f.at('month')} />
                    <Field label="Amount spent" type="number" min={0} step="any" required {...f.at('amount')} />
                    <Field label="Currency" hint="Three letters, such as INR" required {...f.at('currency')} />
                </Grid>
                <div><Button submit kind="main" busy={busy}>Save</Button></div>
            </form>
            {d.costs.length > 0 && <Table head={['Month', 'Spent', '']} keys={d.costs.map((c) => `${c.month}-${c.currency}`)} rows={d.costs.map((c) => [label(c.month, true), money(c.amount, c.currency), <Button disabled={busy} label={`Remove ${label(c.month, true)}, ${c.currency}`} onClick={() => save({ month: c.month, currency: c.currency, amount: 0 }, 'Removed')}>Remove</Button>])} />}
            <Mut small>Counts the last six months that have an amount. A new amount for the same month and currency replaces the old one.</Mut>
        </Card>
    );
}

type Rate = { good: number; bad: number };
type HealthData = {
    work: Record<'sync' | 'automations' | 'agent' | 'publishing', Rate>; webhooks: { handled: number; delay: number | null; waiting: number }; switches: number;
    errors: { platform: string; error_type: string | null; n: number }[]; use: { workspaces: number; active: number; features: Record<string, number> };
    start: { new: number; shop: Reached; text: Reached }; decisions: { yes: number; no: number; overdue: number; hours: number | null };
};
type Reached = { reached: number; hours: number | null };
const WORK: [keyof HealthData['work'], string][] = [['sync', 'Store updates'], ['publishing', 'Publishing'], ['automations', 'Automations'], ['agent', 'AI agent']];
const FEATURES: [string, string][] = [['store', 'Connected a store'], ['agent', 'Used the AI agent'], ['published', 'Published something'], ['leads', 'Have leads'], ['automations', 'Have an automation switched on']];
const wait = (h: number | null) => (h === null ? 'Not known yet' : h < 1 ? 'Under an hour' : h < 48 ? many(Math.round(h), 'hour') : many(Math.round(h / 24), 'day'));
const share = ({ good, bad }: Rate) => (good + bad ? Math.floor((1000 * good) / (good + bad)) / 10 : null);
const spell = (s: number) => (s < 90 ? `${s} seconds` : `${Math.round(s / 60)} minutes`);

export function Health() {
    const [days, setDays] = useState('7');
    const q = useGet<HealthData>(`/reliability?days=${days}`);
    return (
        <Page title="Use and health" lead="Counted from the platform’s own records, over all workspaces." back={['Overview', '/']}>
            <Tabs items={TABS} />
            <div className="max-w-60"><Select label="Period" value={days} onValue={setDays} options={[['7', 'Last 7 days'], ['30', 'Last 30 days']]} /></div>
            <Load q={q}>
                {(d) => (
                    <>
                        <Grid min={210}>
                            {WORK.map(([k, name]) => { const s = share(d.work[k]); return <Tile key={k} name={name} value={s === null ? 'None yet' : `${s}%`} text={s === null ? 'Nothing ran in this period' : `worked. ${number(d.work[k].bad)} of ${number(d.work[k].good + d.work[k].bad)} failed`} />; })}
                        </Grid>
                        <Split side={
                            <Card title="Speed and limits">
                                <Rows>
                                    <Line title="Messages from stores" text={d.webhooks.delay === null ? 'None in this period' : `${number(d.webhooks.handled)} handled, usually within ${spell(d.webhooks.delay)}`}><Pill tone={d.webhooks.waiting ? 'bad' : 'ok'}>{d.webhooks.waiting ? `${number(d.webhooks.waiting)} waiting` : 'None waiting'}</Pill></Line>
                                    <Line title="Provider switches and rests" text="AI, pictures and e-mail"><b>{number(d.switches)}</b></Line>
                                </Rows>
                            </Card>
                        }>
                            <Card title="How workspaces use it">
                                <Bar label={`Active in the last ${days} days`} value={d.use.active} max={d.use.workspaces} text={`${number(d.use.active)} of ${number(d.use.workspaces)}`} />
                                {FEATURES.map(([k, name]) => <Bar key={k} label={name} value={d.use.features[k]} max={d.use.workspaces} text={`${number(d.use.features[k])} of ${number(d.use.workspaces)}`} />)}
                                <Mut small>Active means that a person did something. Work that ran by itself does not count.</Mut>
                            </Card>
                        </Split>
                        <Grid min={210}>
                            <Tile name="Until the first shop" value={wait(d.start.shop.hours)} text={`${number(d.start.shop.reached)} of ${many(d.start.new, 'new workspace')} in 90 days added one`} />
                            <Tile name="Until the first approval" value={wait(d.start.text.hours)} text={`${number(d.start.text.reached)} of ${number(d.start.new)} approved something`} />
                            <Tile name="Said yes" value={d.decisions.yes + d.decisions.no ? `${Math.round((100 * d.decisions.yes) / (d.decisions.yes + d.decisions.no))}%` : 'None yet'} text={`${number(d.decisions.yes)} approved, ${number(d.decisions.no)} rejected, ${number(d.decisions.overdue)} nobody decided`} />
                            <Tile name="Usual wait for a decision" value={wait(d.decisions.hours)} text="Half are faster, half slower" />
                        </Grid>
                        <Card title="Why store updates failed">
                            <Table head={['Store type', 'Reason', 'Times']} empty="No failed store updates in this period." rows={d.errors.map((e) => [PLATFORM[e.platform] ?? e.platform, REASON[e.error_type ?? ''] ?? 'Unknown', number(e.n)])} />
                        </Card>
                    </>
                )}
            </Load>
        </Page>
    );
}
const PLATFORM: Record<string, string> = { shopify: 'Shopify', woocommerce: 'WooCommerce', etsy: 'Etsy', alibaba: 'Alibaba.com' };
const REASON: Record<string, string> = { retryable: 'The store did not answer', rate_limit: 'Too many requests', permission: 'A permission is missing', revoked: 'The connection was removed', validation: 'The store refused the request' };

/** One figure over twelve months. The table below the charts has every value. */
function Bars({ title, rows, show }: { title: string; rows: [string, number][]; show: (v: number) => string }) {
    const [on, setOn] = useState<number | null>(null);
    const max = Math.max(...rows.map(([, v]) => v));
    const at = on ?? rows.length - 1;
    return (
        <Card title={title} action={<span aria-live="polite" className="text-sm"><b>{show(rows[at][1])}</b> <span className="text-mut">{label(rows[at][0], true)}</span></span>}>
            {max === 0 ? <Mut>Nothing in the last twelve months.</Mut> : (
                <div className="flex flex-col gap-1.5" onPointerLeave={() => setOn(null)}>
                    <div className="border-edge flex h-40 items-stretch gap-0.5 border-b">
                        {rows.map(([m, v], i) => (
                            <button key={m} type="button" aria-label={`${label(m, true)}: ${show(v)}`} className="group flex flex-1 items-end justify-center" onPointerEnter={() => setOn(i)} onFocus={() => setOn(i)} onBlur={() => setOn(null)}>
                                <span className={`w-full max-w-6 rounded-t ${at === i ? 'bg-blue' : 'bg-[#7FA6E8]'}`} style={{ height: v ? `max(2px, ${(100 * v) / max}%)` : 0 }} />
                            </button>
                        ))}
                    </div>
                    <div aria-hidden className="text-mut flex gap-0.5 text-[12px]">{rows.map(([m], i) => <span key={m} className="flex-1 text-center">{i % 2 === (rows.length - 1) % 2 ? label(m) : ''}</span>)}</div>
                </div>
            )}
        </Card>
    );
}
