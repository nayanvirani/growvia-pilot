import { useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { download, search, useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day, money, number, when } from '../lib/format';
import { Area, Bar, Button, Card, Check, Field, Grid, Line, Load, Mut, Note, Page, Pager, Pill, Row, Rows, Select, Split, Steps, Table, type Paged } from '../lib/ui';
import { method, METHODS } from '../lib/payments';
import { ReceiptPage } from '../lib/Receipt';
import { RequestCard, type Asked } from './Requests';
import { STATUS } from './shared';

const Status = ({ of }: { of: string }) => <Pill tone={STATUS[of]?.[1]}>{STATUS[of]?.[0] ?? of}</Pill>;

export function Receipt() {
    const { id, kind, entry } = useParams();
    return <ReceiptPage path={`/workspaces/${id}/receipts/${kind}/${entry}`} back={`/workspaces/${id}`} />;
}

type Note_ = { id: number; text: string; remind_on: string | null; created_at: string; admin: { name: string } | null };
type WorkspaceRow = { id: number; name: string; timezone: string; users_count: number; plan: string; agency: string | null; status: string; period_end: string; last_used: string | null };
export function Workspaces() {
    const [params, setParams] = useSearchParams();
    const f = Object.fromEntries(params) as Record<string, string>;
    const [words, setWords] = useState(f.search ?? '');
    const q = useGet<Paged<WorkspaceRow>>(`/workspaces${search(f)}`);
    const plans = useGet<{ id: number; name: string }[]>('/plans').data;
    const set = (key: string, v: string) => setParams(Object.fromEntries(Object.entries({ ...f, page: '', [key]: v }).filter(([, x]) => x)), { replace: true });
    return (
        <Page title="Workspaces" lead="Every customer. Open one to record a payment or change its cycle." actions={<Button href={download(`/workspaces/export${search({ ...f, page: '' })}`)}>Export CSV</Button>}>
            <Card>
                <form onSubmit={(e) => { e.preventDefault(); set('search', words); }}>
                    <Grid min={240}>
                        <Field label="Search" value={words} onValue={setWords} placeholder="Workspace or member e-mail, then Enter" />
                        <Select label="Status" value={f.status} onValue={(v) => set('status', v)} options={[['', 'All'], ...Object.entries(STATUS).map(([k, [t]]): [string, string] => [k, t])]} />
                        <Select label="Plan" value={f.plan} onValue={(v) => set('plan', v)} options={[['', 'All'], ...(Array.isArray(plans) ? plans : []).map((p): [number, string] => [p.id, p.name])]} />
                        <Select label="Cycle ends" value={f.ending} onValue={(v) => set('ending', v)} options={[['', 'Any time'], ['7', 'Within 7 days'], ['14', 'Within 14 days'], ['30', 'Within 30 days']]} />
                        <Select label="Last used" value={f.quiet} onValue={(v) => set('quiet', v)} options={[['', 'Any time'], ['7', 'Not for 7 days'], ['14', 'Not for 14 days'], ['30', 'Not for 30 days']]} />
                    </Grid>
                </form>
                <Load q={q}>
                    {(d) => (
                        <>
                            <Table head={['Workspace', 'Plan', 'Status', 'Cycle ends', 'Last used', 'People', '']} empty="No workspace found." rows={d.data.map((w) => [<>{w.name}{w.agency && <span className="text-mut block text-sm font-normal">Client of {w.agency}</span>}</>, w.plan, <Status of={w.status} />, day(w.period_end, w.timezone), day(w.last_used) || 'Not known', number(w.users_count), <Button to={`/workspaces/${w.id}`} label={`Open ${w.name}`}>Open</Button>])} />
                            <Pager page={d} go={(n) => setParams({ ...f, page: String(n) })} />
                        </>
                    )}
                </Load>
            </Card>
        </Page>
    );
}

type Payment = { id: number; tenant_id: number; workspace?: string; plan_id: number; plan: { name: string }; amount: string; currency: string; method: string; reference: string | null; paid_on: string; cycle_start: string; cycle_end: string; note: string | null; voided_at: string | null; void_reason: string | null; recorder: { name: string } | null };
type Topup = { id: number; tenant_id: number; workspace?: string; credits: number; amount: string; currency: string; method: string; reference: string | null; paid_on: string; voided_at: string | null; void_reason: string | null };
type Full = {
    requests: Asked[]; notes: Note_[];
    agency: { id: number; name: string } | null; clients: { id: number; name: string; status: string }[]; topups: Topup[];
    workspace: { id: number; name: string; status: string; timezone: string; shop_url: string | null; created_at: string }; owners: { name: string; email: string }[]; subscription: { status: string; period_end: string; trial_ends_at: string | null; trial_plan_id: number | null; plan: { id: number; name: string } };
    usage: { key: string; label: string; used: number; limit: number; extra?: number }[]; payments: Payment[]; plans: { id: number; name: string; price_inr: number | null; active: boolean }[]; today: string; last_used: string | null; steps: Record<string, boolean>;
};
const STEPS: [string, string][] = [['store', 'Shop connected'], ['agent', 'AI agent used'], ['text', 'First text written'], ['published', 'Something published'], ['automation', 'Automation switched on']];

const d10 = (v: string) => v.slice(0, 10);

export function Workspace() {
    const { id } = useParams();
    const q = useGet<Full>(`/workspaces/${id}`);
    const { send, busy } = useSend();
    const [trial, setTrial] = useState(false);
    const path = `/workspaces/${id}`;
    const remove = async (p: Payment) => { const reason = await ask({ title: 'Void this payment?', text: 'The entry stays visible as voided, and its cycle no longer counts.', input: 'Reason', action: 'Void payment', danger: true }); if (reason) send({ path: `${path}/payments/${p.id}/void`, body: { reason }, say: 'Payment voided' }); };
    const removeTopup = async (t: Topup) => { const reason = await ask({ title: `Void ${number(t.credits)} credits?`, text: 'Credits that are already used stay used.', input: 'Reason', action: 'Void', danger: true }); if (reason) send({ path: `${path}/topups/${t.id}/void`, body: { reason }, say: 'Voided' }); };
    return (
        <Load q={q}>
            {(d) => {
                const extra = d.usage.find((u) => u.key === 'ai_credits')?.extra ?? 0;
                const w = d.workspace;
                const s = d.subscription;
                const off = w.status === 'suspended';
                const suspend = async () => { if (off || (await ask({ title: `Suspend ${w.name}?`, text: 'Nobody can open it, and its background work stops. Nothing is deleted.', action: 'Suspend', danger: true })) !== null) send({ path: `${path}/status`, body: { status: off ? 'active' : 'suspended' }, say: off ? 'Active again' : 'Suspended' }); };
                return (
                    <Page title={w.name} back={['Workspaces', '/workspaces']} lead={<>Owner: {d.owners.map((o) => `${o.name}, ${o.email}`).join('; ')}{w.shop_url && <>. Shop: {w.shop_url}</>}</>} actions={<><Button kind={off ? 'plain' : 'danger'} disabled={busy} onClick={() => void suspend()}>{off ? 'Make active again' : 'Suspend'}</Button>{!d.agency && <><Button to={`${path}/credits`}>Add AI credits</Button><Button kind="main" to={`${path}/payment`}>Record a payment</Button></>}</>}>
                        {d.agency && <Note>This is a client of <Link className="font-bold underline" to={`/workspaces/${d.agency.id}`}>{d.agency.name}</Link>. It uses that plan, so payments are recorded there.</Note>}
                        {off && <Note tone="bad">This workspace is suspended. Nobody can open it.</Note>}
                        <Split side={
                            <>
                                <Card title={`${s.plan.name} plan`} action={<Status of={s.status} />}>
                                    <p className="text-[17px]">{s.status === 'trialing' ? 'Trial until' : s.status === 'active' ? 'Active until' : 'Ended on'} <b>{day(s.period_end, w.timezone)}</b></p>
                                    {d.usage.map((u) => <Bar key={u.key} label={u.label} value={u.used} max={u.limit} />)}
                                    {extra > 0 && <Note tone="ok"><b>{number(extra)} extra AI credits</b> left</Note>}
                                    {!d.agency && <Button onClick={() => setTrial(!trial)}>Change trial</Button>}
                                    {trial && <Trial d={d} close={() => setTrial(false)} />}
                                </Card>
                                {d.clients.length > 0 && <Card title={`Clients (${d.clients.length})`}><ul className="flex flex-col gap-2">{d.clients.map((c) => <li key={c.id} className="flex flex-wrap items-center gap-2"><Link className="link" to={`/workspaces/${c.id}`}>{c.name}</Link>{c.status !== 'active' && <Pill tone="bad">Suspended</Pill>}</li>)}</ul></Card>}
                                <Card title="How far they got">
                                    <Rows>{STEPS.map(([k, name]) => <Line key={k} title={name}><Pill tone={d.steps[k] ? 'ok' : 'off'}>{d.steps[k] ? 'Yes' : 'Not yet'}</Pill></Line>)}</Rows>
                                    <Mut small>{d.last_used ? `Last used ${when(d.last_used)}.` : 'No use recorded.'} Only what a person did counts, not opening a page.</Mut>
                                </Card>
                                <Card title="What happens next"><p>The owner gets a reminder before the end. If no payment is recorded, everything keeps working for the days you set under Settings. After that the workspace is read-only until you record one.</p></Card>
                            </>
                        }>
                            {d.requests.map((r) => <RequestCard key={r.id} r={r} />)}
                            <Notes path={path} notes={d.notes} today={d.today} />
                            <Card title="Payments and cycles">
                                <Table head={['Cycle', 'Plan', 'Amount', 'Paid', '']} empty="No payments yet. Collect the money, then press “Record a payment”." keys={d.payments.map((x) => x.id)} rows={d.payments.map((p) => [
                                    <span className={p.voided_at ? 'line-through opacity-70' : ''}>{day(d10(p.cycle_start))} to {day(d10(p.cycle_end))}</span>, p.plan.name, Number(p.amount) ? money(p.amount, p.currency) : 'Free', <>{day(d10(p.paid_on))}, {method(p.method)}{p.reference && <span className="text-mut block text-sm">{p.reference}</span>}{Number(p.amount) > 0 && <Link className="link block text-sm" to={`${path}/receipt/payment/${p.id}`} aria-label={`Receipt for ${day(d10(p.paid_on))}`}>Receipt</Link>}</>,
                                    p.voided_at ? <span className="text-mut text-sm">Voided: {p.void_reason}</span> : <Row><Button to={`${path}/payment?edit=${p.id}`} label="Edit payment">Edit</Button><Button kind="danger" onClick={() => void remove(p)}>Void</Button></Row>,
                                ])} />
                            </Card>
                            {d.topups.length > 0 && <Card title="Extra AI credits"><Table head={['Paid on', 'Credits', 'Amount', '']} keys={d.topups.map((x) => x.id)} rows={d.topups.map((t) => [<span className={t.voided_at ? 'line-through opacity-70' : ''}>{day(d10(t.paid_on))}</span>, number(t.credits), <>{Number(t.amount) ? money(t.amount, t.currency) : 'Free'}, {method(t.method)}{t.reference && <span className="text-mut block text-sm">{t.reference}</span>}</>, t.voided_at ? <span className="text-mut text-sm">Voided: {t.void_reason}</span> : <Row>{Number(t.amount) > 0 && <Button to={`${path}/receipt/credits/${t.id}`} label={`Receipt for ${t.credits} credits`}>Receipt</Button>}<Button kind="danger" onClick={() => void removeTopup(t)} label={`Void ${t.credits} credits`}>Void</Button></Row>])} /></Card>}
                        </Split>
                    </Page>
                );
            }}
        </Load>
    );
}

/** Only super admins see these. */
function Notes({ path, notes, today }: { path: string; notes: Note_[]; today: string }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ text: '', remind_on: '' }, errors);
    const remove = async (n: Note_) => { if ((await ask({ title: 'Delete this note?', text: n.text.slice(0, 200), action: 'Delete', danger: true })) !== null) send({ method: 'DELETE', path: `${path}/notes/${n.id}`, say: 'Deleted' }); };
    return (
        <Card title="Private notes">
            <Mut small>Only super admins see these. The customer never does.</Mut>
            {notes.length > 0 && <ul className="divide-line flex flex-col divide-y">{notes.map((n) => (
                <li key={n.id} className="flex flex-col gap-1.5 py-3 first:pt-0">
                    <p className="break-words whitespace-pre-wrap">{n.text}</p>
                    <Row between>
                        <span className="text-mut flex flex-wrap items-center gap-2 text-sm">{[n.admin?.name, when(n.created_at)].filter(Boolean).join(', ')}{n.remind_on && <Pill tone={n.remind_on <= today ? 'wait' : 'info'}>{`Reminder ${day(n.remind_on)}`}</Pill>}</span>
                        <Row>{n.remind_on && <Button disabled={busy} onClick={() => send({ method: 'PUT', path: `${path}/notes/${n.id}`, body: { remind_on: null }, say: 'Reminder done' })}>Reminder done</Button>}<Button kind="danger" disabled={busy} onClick={() => void remove(n)} label={`Delete note: ${n.text.slice(0, 40)}`}>Delete</Button></Row>
                    </Row>
                </li>
            ))}</ul>}
            <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ path: `${path}/notes`, body: { text: v.text, remind_on: v.remind_on || null }, say: 'Note saved', then: () => f.setValues({ text: '', remind_on: '' }) }))}>
                <Area label="New note" {...f.at('text')} required placeholder="Pays by bank transfer at the start of each month" />
                <Field label="Remind me on (optional)" type="date" {...f.at('remind_on')} hint="It then appears on the Overview" />
                <Button submit busy={busy}>Save note</Button>
            </form>
        </Card>
    );
}

function Trial({ d, close }: { d: Full; close: () => void }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ ends_on: d.subscription.trial_ends_at ? new Date(d.subscription.trial_ends_at).toLocaleDateString('en-CA', { timeZone: d.workspace.timezone }) : d.today, plan_id: String(d.subscription.trial_plan_id ?? d.subscription.plan.id) }, errors);
    return (
        <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ method: 'PUT', path: `/workspaces/${d.workspace.id}/trial`, body: { ends_on: v.ends_on, plan_id: Number(v.plan_id) }, say: 'Trial changed', then: close }))}>
            <Field label="Last day of the trial" type="date" {...f.at('ends_on')} required />
            <Select label="Plan during the trial" {...f.at('plan_id')} options={d.plans.map((p) => [p.id, p.name])} />
            <Button submit busy={busy}>Save trial</Button>
        </form>
    );
}

/* ---------- recording a payment ---------- */
const utc = (v: string) => new Date(`${v}T00:00:00Z`);
const iso = (d: Date) => d.toISOString().slice(0, 10);
const plusDays = (v: string, n: number) => { const d = utc(v); d.setUTCDate(d.getUTCDate() + n); return iso(d); };
/** The last day of a cycle: 31 January plus one month ends on 27 or 28 February, never in March. */
function lastDay(start: string, months: number): string {
    const d = utc(start);
    const date = d.getUTCDate();
    d.setUTCDate(1);
    d.setUTCMonth(d.getUTCMonth() + months);
    d.setUTCDate(Math.min(date, new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + 1, 0)).getUTCDate()));
    return plusDays(iso(d), -1);
}

export function Pay() {
    const { id } = useParams();
    const [params] = useSearchParams();
    const q = useGet<Full>(`/workspaces/${id}`);
    return <Load q={q}>{(d) => <PayForm key={params.get('edit') ?? 'new'} d={d} old={d.payments.find((p) => p.id === Number(params.get('edit')))} asked={d.requests.find((r) => r.id === Number(params.get('request')))} />}</Load>;
}

function PayForm({ d, old, asked }: { d: Full; old?: Payment; asked?: Asked }) {
    const go = useNavigate();
    const { send, busy, errors } = useSend();
    const latest = d.payments.filter((p) => !p.voided_at).map((p) => d10(p.cycle_end)).sort().at(-1);
    const next = latest && latest >= d.today ? plusDays(latest, 1) : d.today;
    const price = (plan: string) => d.plans.find((p) => String(p.id) === plan)?.price_inr ?? null;
    const plan = String(old?.plan_id ?? asked?.plan_id ?? d.subscription.plan.id);
    const months = asked?.months ?? 1;
    const f = useForm({ plan_id: plan, months: old ? '0' : [1, 3, 6, 12].includes(months) ? String(months) : '0', cycle_start: old ? d10(old.cycle_start) : next, cycle_end: old ? d10(old.cycle_end) : lastDay(next, months), method: old?.method ?? asked?.method ?? 'upi', amount: String(old ? Number(old.amount) : asked?.amount ? Number(asked.amount) : (price(plan) ?? '')), currency: old?.currency ?? asked?.currency ?? 'INR', paid_on: old ? d10(old.paid_on) : asked?.paid_on ? d10(asked.paid_on) : d.today, reference: old?.reference ?? asked?.reference ?? '', note: old?.note ?? '', again: false }, errors);
    const v = f.values;
    /** Plan, length and start fill in the end and the amount. Both can still be changed. */
    const change = (patch: Partial<typeof v>) => f.setValues((old) => {
        const n = { ...old, ...patch };
        const months = Number(n.months);
        if (months && n.cycle_start) {
            n.cycle_end = lastDay(n.cycle_start, months);
            const p = price(n.plan_id);
            if (p !== null && ('plan_id' in patch || 'months' in patch)) n.amount = String(p * months);
        }
        return n;
    });
    const back = `/workspaces/${d.workspace.id}`;
    const free = v.method === 'complimentary';
    const problem = v.cycle_end && v.cycle_start && v.cycle_end < v.cycle_start;
    return (
        <Page title={old ? 'Correct a payment' : 'Record a payment'} lead={`For ${d.workspace.name}. ${old ? 'The cycle is worked out again when you save.' : 'Collect the money first, then enter it here.'}`} back={[d.workspace.name, back]}>
            <form onSubmit={f.submit((x) => send({ method: old ? 'PUT' : 'POST', path: `/workspaces/${d.workspace.id}/payments${old ? `/${old.id}` : ''}`, body: { plan_id: Number(x.plan_id), method: x.method, amount: free ? 0 : Number(x.amount), currency: x.currency.toUpperCase(), reference: x.reference || null, paid_on: x.paid_on, cycle_start: x.cycle_start, cycle_end: x.cycle_end, note: x.note || null, request_id: asked?.id, again: x.again }, say: old ? 'Payment corrected' : 'Payment recorded', then: () => go(back) }))} className="flex flex-col gap-5">
                {asked && <Note><b>Filled in from the request.</b> Check that the money arrived and that the amount is right. Saving also answers the request.</Note>}
                <Steps steps={[
                    { title: 'What did they pay for?', state: 'now', body: <Grid min={240}><Select label="Plan" value={v.plan_id} onValue={(x) => change({ plan_id: x })} error={errors.plan_id} options={d.plans.map((p) => [p.id, `${p.name}${p.price_inr === null ? '' : `, ${money(p.price_inr)} a month`}`])} /><Select label="Cycle length" value={v.months} onValue={(x) => change({ months: x })} options={[['1', '1 month'], ['3', '3 months'], ['6', '6 months'], ['12', '1 year'], ['0', 'Custom dates']]} /></Grid> },
                    { title: 'Which dates does it cover?', state: 'now', body: <><Grid min={240}><Field label="Starts" type="date" value={v.cycle_start} onValue={(x) => change({ cycle_start: x })} error={errors.cycle_start} required /><Field label="Last day" type="date" value={v.cycle_end} onValue={(x) => f.setValues((o) => ({ ...o, cycle_end: x, months: '0' }))} error={problem ? 'The last day is before the start.' : errors.cycle_end} required /></Grid>{!old && <Mut>{latest && latest >= d.today ? 'Filled in for you: it continues right after the current cycle.' : 'Filled in for you: it starts today.'} Change it if you agreed on something else.</Mut>}</> },
                    { title: 'How was it paid?', state: 'now', body: <><Grid min={200}><Select label="Method" {...f.at('method')} options={METHODS} />{!free && <><Field label="Amount" type="number" min={0} step="0.01" {...f.at('amount')} required /><Field label="Currency" {...f.at('currency')} required /></>}<Field label={free ? 'Given on' : 'Paid on'} type="date" {...f.at('paid_on')} required />{!free && <Field label="Reference" {...f.at('reference')} hint="Transaction or cheque number" />}</Grid><Field label="Private note (optional)" {...f.at('note')} hint="Only super admins see this" /></> },
                    { title: 'Check and save', state: 'now', body: <>{!problem && v.cycle_start && v.cycle_end && <Note>{d.workspace.name} is on <b>{d.plans.find((p) => String(p.id) === v.plan_id)?.name}</b> from {day(v.cycle_start)} until <b>{day(v.cycle_end)}</b>. {v.cycle_start > d.today && 'The new cycle starts by itself on that day.'}</Note>}<Again error={errors.again} value={f.values.again} onValue={(x) => f.set('again', x)} /><Row><Button to={back}>Cancel</Button><Button submit kind="main" busy={busy} disabled={!!problem}>{old ? 'Save correction' : 'Record payment'}</Button></Row></> },
                ]} />
            </form>
        </Page>
    );
}

/** Extra AI credits the customer paid for by hand. */
/** Shown when the same money seems to be recorded already. */
function Again({ error, value, onValue }: { error?: string; value: boolean; onValue: (v: boolean) => void }) {
    return error || value ? <Note tone="wait"><p>{error ?? 'You said that this is another payment.'}</p><Check label="This is another payment. Record it too." value={value} onValue={onValue} /></Note> : null;
}

export function Credits() {
    const { id } = useParams();
    const [params] = useSearchParams();
    const q = useGet<Full>(`/workspaces/${id}`);
    return <Load q={q}>{(d) => <CreditForm d={d} asked={d.requests.find((r) => r.id === Number(params.get('request')))} />}</Load>;
}
function CreditForm({ d, asked }: { d: Full; asked?: Asked }) {
    const go = useNavigate();
    const { send, busy, errors } = useSend();
    const back = `/workspaces/${d.workspace.id}`;
    const f = useForm({ credits: asked?.credits ? String(asked.credits) : '', method: 'upi', amount: '', currency: 'INR', paid_on: d.today, reference: '', note: '', again: false }, errors);
    const free = f.values.method === 'complimentary';
    return (
        <Page title="Add AI credits" lead={`For ${d.workspace.name}. Collect the money first, then enter it here.`} back={[d.workspace.name, back]}>
            <Card>
                <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ path: `${back}/topups`, body: { ...v, credits: Number(v.credits), amount: free ? 0 : Number(v.amount), currency: v.currency.toUpperCase(), reference: v.reference || null, note: v.note || null, request_id: asked?.id }, say: 'Credits added', then: () => go(back) }))}>
                    <Note>These are used when the credits of the month are gone. They do not run out of date, and the plan and its cycle stay as they are.</Note>
                    <Grid min={200}>
                        <Field label="Credits" type="number" min={1} {...f.at('credits')} required autoFocus />
                        <Select label="Method" {...f.at('method')} options={METHODS} />
                        {!free && <><Field label="Amount" type="number" min={0} step="0.01" {...f.at('amount')} required /><Field label="Currency" {...f.at('currency')} required /></>}
                        <Field label={free ? 'Given on' : 'Paid on'} type="date" {...f.at('paid_on')} required />
                        {!free && <Field label="Reference" {...f.at('reference')} hint="Transaction or cheque number" />}
                    </Grid>
                    <Field label="Private note (optional)" {...f.at('note')} />
                    <Again error={errors.again} value={f.values.again} onValue={(x) => f.set('again', x)} />
                    <Row><Button to={back}>Cancel</Button><Button submit kind="main" busy={busy}>Add credits</Button></Row>
                </form>
            </Card>
        </Page>
    );
}

export function Payments() {
    const [params, setParams] = useSearchParams();
    const f = Object.fromEntries(params) as Record<string, string>;
    const q = useGet<Paged<Payment>>(`/payments${search(f)}`);
    const extra = useGet<Paged<Topup>>(`/topups${search({ from: f.from, to: f.to })}`).data;
    const set = (key: string, v: string) => setParams(Object.fromEntries(Object.entries({ ...f, page: '', [key]: v }).filter(([, x]) => x)), { replace: true });
    return (
        <Page title="Payments" lead="All payments you recorded. Wrong entries are voided, never erased." actions={<Button href={download(`/payments/export${search({ from: f.from, to: f.to })}`)}>Export CSV</Button>}>
            <Card>
                <Grid min={200}><Field label="Paid from" type="date" value={f.from} onValue={(v) => set('from', v)} /><Field label="Paid to" type="date" value={f.to} onValue={(v) => set('to', v)} /></Grid>
                <Load q={q}>
                    {(d) => (
                        <>
                            <Table head={['Paid on', 'Workspace', 'Plan and cycle', 'Method', 'Amount']} empty="No payments in this period." rows={d.data.map((p) => [day(d10(p.paid_on)), <Link className="link" to={`/workspaces/${p.tenant_id}`}>{p.workspace ?? 'Deleted workspace'}</Link>, `${p.plan.name}, to ${day(d10(p.cycle_end))}`, [method(p.method), p.reference].filter(Boolean).join(', '), <>{Number(p.amount) ? money(p.amount, p.currency) : 'Free'} {p.voided_at && <Pill>Voided</Pill>}</>])} />
                            <Pager page={d} go={(n) => setParams({ ...f, page: String(n) })} />
                        </>
                    )}
                </Load>
            </Card>
            {!!extra?.data.length && <Card title="AI credit top-ups"><Table head={['Paid on', 'Workspace', 'Credits', 'Method', 'Amount']} rows={extra.data.map((t) => [day(d10(t.paid_on)), <Link className="link" to={`/workspaces/${t.tenant_id}`}>{t.workspace}</Link>, number(t.credits), [method(t.method), t.reference].filter(Boolean).join(', '), <>{Number(t.amount) ? money(t.amount, t.currency) : 'Free'} {t.voided_at && <Pill>Voided</Pill>}</>])} />{extra.next_page_url && <Mut small>The latest 30 are shown. The export has all of them.</Mut>}</Card>}
        </Page>
    );
}
