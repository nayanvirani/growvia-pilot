import { useState } from 'react';
import { useGet } from '../lib/api';
import { many, money, number } from '../lib/format';
import { Bar, Bullets, Card, Grid, Line, Load, Mut, Page, Pill, Rows, Select, Split, Table, Tabs } from '../lib/ui';

type Sums = Record<string, number> | [];
type Month = { month: string; running: boolean; paying: number; mrr: Sums; new: number; returned: number; lost: number; churn: number | null; collected: Sums; ai_cost: number };
type Data = { months: Month[]; mrr: Sums; paying: number; lost: number; churn: number | null; per_workspace: Sums; trials: { ended: number; paid: number; rate: number | null } };

const label = (m: string, long = false) => new Date(`${m}-01T00:00`).toLocaleDateString('en-GB', { month: 'short', ...(long ? { year: 'numeric' } : {}) });
const sums = (s: Sums) => Object.entries(s).map(([c, v]) => money(v, c)).join(' and ') || money(0);
const dollars = (n: number) => `$${n.toFixed(2)}`;
const Tile = ({ name, value, text }: { name: string; value: string; text: string }) => <div className="border-line flex flex-col gap-0.5 rounded-xl border bg-white px-4.5 py-4"><span>{name}</span><span className="text-[28px] leading-tight font-bold break-words">{value}</span><span className="text-mut text-sm">{text}</span></div>;

const TABS: [string, string][] = [['Money', '/business'], ['Use and health', '/business/health']];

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

type Rate = { good: number; bad: number };
type HealthData = {
    work: Record<'sync' | 'automations' | 'agent' | 'publishing', Rate>; webhooks: { handled: number; delay: number | null; waiting: number }; switches: number;
    errors: { platform: string; error_type: string | null; n: number }[]; use: { workspaces: number; active: number; features: Record<string, number> };
};
const WORK: [keyof HealthData['work'], string][] = [['sync', 'Store updates'], ['publishing', 'Publishing'], ['automations', 'Automations'], ['agent', 'AI agent']];
const FEATURES: [string, string][] = [['store', 'Connected a store'], ['agent', 'Used the AI agent'], ['published', 'Published something'], ['leads', 'Have leads'], ['automations', 'Have an automation switched on']];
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
