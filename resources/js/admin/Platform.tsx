import { useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { useForm } from '../lib/form';
import { ChangePassword, TwoStep } from '../lib/front';
import { day, many, money, number, sentence, when } from '../lib/format';
import { Area, Bullets, Button, Card, Check, Code, Field, Grid, Line, Load, Mut, Note, Page, Pager, Pill, Row, Rows, Select, Split, Steps, Table, Tabs, type Paged } from '../lib/ui';
import { STATUS, useGroup, useMe, useSettings, type SettingsData, type Values } from './shared';

/* ---------- overview ---------- */
type Data = {
    workspaces: Record<string, number>; collected: { currency: string; total: string; payments: number }[]; ai: { requests: number; cost: number }; requests: number; watch: { key: string; title: string; text: string; link: string }[]; quiet: { id: number; name: string; status: string; last_used: string | null }[]; ending: { id: number; name: string; plan: string; status: string; period_end: string }[]; reminders: { id: number; workspace_id: number; name: string; text: string; remind_on: string }[]; resting: { kind: string; name: string; rest_reason: string | null; resting_until: string | null }[];
    system: { main: boolean; agent: boolean; failed_jobs: number; errors: number; last_sync: string | null; backup: { on: boolean; at?: string; failed_at?: string | null; error?: string | null; checked_at?: string; check_error?: string | null } }; checklist: { server: boolean; two_factor: boolean; billing: boolean; mail: number; ai: number; agent: boolean; store: boolean; channel: boolean; workspace: boolean; legal: boolean };
};

const Figure = ({ label, n, text, to }: { label: string; n: string; text: string; to: string }) => <Link to={to} className="border-line hover:border-blue flex flex-col gap-0.5 rounded-xl border bg-white px-4.5 py-4"><span>{label}</span><span className="text-[30px] leading-tight font-bold">{n}</span><span className="text-mut text-sm">{text}</span></Link>;

export function Overview() {
    const q = useGet<Data>('/overview', () => 60_000);
    return (
        <Page title="Overview" lead="What needs you today, and what is still missing before launch." actions={<><Button to="/business">Business figures</Button><Button to="/workspaces" kind="main">Record a payment</Button></>}>
            <Load q={q}>
                {(d) => {
                    const c = d.checklist;
                    const list: [string, string, boolean, string, string][] = [
                        ['Server, HTTPS and background jobs', 'Providers refuse addresses without HTTPS', c.server, '/server', 'How to do it'], ['Your own two-step sign-in', 'Protects every workspace', c.two_factor, '/account', 'Turn on'],
                        ['Trial and how to pay', 'Your UPI or bank details for customers', c.billing, '/settings/billing', 'Set up'], ['E-mail providers', c.mail ? `${many(c.mail, 'provider')}${c.mail > 1 ? ', switching is on' : '. Add a second one as a backup'}` : 'For sign-up, passwords and reports', c.mail > 0, '/providers/mail', 'Set up'],
                        ['AI providers', c.ai ? `${many(c.ai, 'provider')}${c.ai > 1 ? ', switching is on' : '. Add a second one as a backup'}` : 'Until then simple templates are used', c.ai > 0, '/providers/ai', 'Set up'], ['AI agent', 'Needs an AI provider and web search', c.agent, '/providers/agent', 'Set up'],
                        ['First store provider', 'Shopify, Etsy or Alibaba.com. WooCommerce and CSV files work already', c.store, '/providers', 'Set up'], ['First marketing channel', 'Meta, Google, Pinterest or Mailchimp', c.channel, '/providers', 'Set up'], ['Test everything with a sample workspace', 'Sign up as a customer would', c.workspace, '/server', 'How to test'],
                        ['Terms and privacy policy', 'People agree to them when they sign up', c.legal, '/settings/legal', 'Write'],
                    ];
                    const done = list.filter((x) => x[2]).length;
                    const next = list.findIndex((x) => !x[2]);
                    const w = d.workspaces;
                    const needs = d.system.errors + d.ending.length + d.watch.length + d.resting.length + d.requests + d.reminders.length + d.quiet.length;
                    return (
                        <>
                            <Split side={
                                <>
                                    <Card title="Needs you">
                                        {needs ? (
                                            <Rows>
                                                {d.requests > 0 && <Line title={`${many(d.requests, 'request')} from workspaces`} text="Payments to record and questions to answer"><Button kind="main" to="/requests">Open requests</Button></Line>}
                                                {d.system.errors > 0 && <Line title={many(d.system.errors, 'open error')} text="Something in the app did not work"><Button to="/business/errors">See errors</Button></Line>}
                                                {d.reminders.map((n) => <Line key={`note${n.id}`} title={n.name} text={`Your note for ${day(n.remind_on)}: ${n.text}`}><Button to={`/workspaces/${n.workspace_id}`} label={`Open ${n.name}`}>Open</Button></Line>)}
                                                {d.watch.map((w) => <Line key={w.key} title={w.title} text={w.text}><Button to={w.link.replace('/admin', '')} label={`Open: ${w.title}`}>Open</Button></Line>)}
                                                {d.resting.map((r) => <Line key={r.kind + r.name} title={`${r.name} is resting`} text={`${r.rest_reason ?? 'Limit reached'}${r.resting_until ? `, until ${when(r.resting_until)}` : ''}`}><Button to={`/providers/${r.kind}`} label={`View ${r.name}`}>View</Button></Line>)}
                                                {d.quiet.map((w) => <Line key={`quiet${w.id}`} title={w.name} text={`Has gone quiet. ${w.last_used ? `Last used ${day(w.last_used)}` : 'No use recorded'}`}><Pill tone={STATUS[w.status][1]}>{STATUS[w.status][0]}</Pill><Button to={`/workspaces/${w.id}`} label={`Open ${w.name}`}>Open</Button></Line>)}
                                                {d.quiet.length > 0 && <li className="py-3"><Link className="link" to="/workspaces?quiet=7">All quiet customers</Link></li>}
                                                {d.ending.map((e) => <Line key={e.id} title={e.name} text={`${e.plan}, ${e.status === 'expired' ? 'ended' : e.status === 'past_due' ? 'ended, still working,' : 'ends'} ${day(e.period_end)}`}><Pill tone={STATUS[e.status][1]}>{STATUS[e.status][0]}</Pill><Button to={`/workspaces/${e.id}`} label={`Open ${e.name}`}>Open</Button></Line>)}
                                            </Rows>
                                        ) : <Mut>Nothing right now.</Mut>}
                                    </Card>
                                    <Card title="System">
                                        <Rows>
                                            <Line title="Background jobs"><Pill tone={d.system.main ? 'ok' : 'bad'}>{d.system.main ? 'Running' : 'Stopped'}</Pill></Line>
                                            <Line title="AI agent worker"><Pill tone={d.system.agent ? 'ok' : 'bad'}>{d.system.agent ? 'Running' : 'Stopped'}</Pill></Line>
                                            <Line title="Jobs that failed">{d.system.failed_jobs ? <Button to="/business/jobs" label="See failed jobs">{number(d.system.failed_jobs)}</Button> : <b>0</b>}</Line>
                                            <Line title="Last store update"><span>{when(d.system.last_sync) || 'None yet'}</span></Line>
                                            <Line title="Backup" text={d.system.backup.at ? `${when(d.system.backup.at)}${d.system.backup.checked_at && !d.system.backup.check_error ? ', restore tested' : ''}` : undefined}>{d.system.backup.failed_at || d.system.backup.check_error ? <Pill tone="bad">Problem</Pill> : !d.system.backup.on ? <Pill tone="wait">Off</Pill> : <Pill tone={d.system.backup.at ? 'ok' : 'info'}>{d.system.backup.at ? 'Good' : 'Tonight'}</Pill>}</Line>
                                        </Rows>
                                        {(d.system.backup.failed_at || d.system.backup.check_error) && <Note tone="bad">{d.system.backup.failed_at ? `The last backup failed: ${d.system.backup.error}` : `The last backup could not be restored: ${d.system.backup.check_error}`}</Note>}
                                        {(!d.system.main || !d.system.agent) && <Note tone="bad">Run <b>bash deploy/setup-workers.sh</b> once in the project folder. <Link className="font-bold underline" to="/server">Server guide</Link></Note>}
                                    </Card>
                                </>
                            }>
                                <Card title={`Launch checklist, ${done} of ${list.length}`}>
                                    <Rows>{list.map(([t, s, ok, to, label], i) => <Line key={t} title={t} text={s}>{ok ? <><Pill tone="ok">Done</Pill></> : <Button to={to} kind={i === next ? 'main' : 'plain'} label={`${label}: ${t}`}>{label}</Button>}</Line>)}</Rows>
                                </Card>
                            </Split>
                            <Grid min={200}>
                                <Figure label="Paying workspaces" n={number(w.active)} text={`${number(w.trialing)} in trial`} to="/workspaces" />
                                <Figure label="Collected this month" n={d.collected.map((x) => money(x.total, x.currency)).join(', ') || money(0)} text={many(d.collected.reduce((n, x) => n + Number(x.payments), 0), 'payment')} to="/payments" />
                                <Figure label="Need payment" n={number((w.past_due ?? 0) + (w.expired ?? 0))} text={`${number(w.expired)} read-only`} to="/workspaces?status=expired" />
                                <Figure label="AI cost this month" n={`$${d.ai.cost.toFixed(2)}`} text={many(d.ai.requests, 'request')} to="/providers/ai" />
                            </Grid>
                        </>
                    );
                }}
            </Load>
        </Page>
    );
}

/* ---------- plans ---------- */
type PlanRow = { id: number; name: string; slug: string; description: string | null; price_inr: number | null; active: boolean; sort: number; limits: Record<string, number>; workspaces: number };
const LIMITS: [string, string][] = [['stores', 'Stores'], ['ai_credits', 'AI credits a month'], ['ai_daily', 'AI credits a day, 0 for no cap'], ['leads', 'New leads a month'], ['workflows', 'Automations'], ['members', 'Team members'], ['workspaces', 'Client workspaces']];

export function Plans() {
    const q = useGet<PlanRow[]>('/plans');
    const [open, setOpen] = useState<number | 'new' | null>(null);
    return (
        <Page title="Plans" lead="Prices and limits. A change applies at once to every workspace on that plan." actions={<Button kind="main" onClick={() => setOpen('new')}>New plan</Button>}>
            {open === 'new' && <PlanForm close={() => setOpen(null)} />}
            <Load q={q}>
                {(list) => (
                    <>
                        {typeof open === 'number' && <PlanForm key={open} plan={list.find((p) => p.id === open)} close={() => setOpen(null)} />}
                        <Card><Table head={['Plan', 'Per month', 'Stores', 'AI credits', 'A day', 'Leads', 'Automations', 'Team', 'Clients', 'In use', '']} keys={list.map((x) => x.id)} rows={list.map((p) => [<>{p.name} {!p.active && <Pill>Hidden</Pill>}</>, p.price_inr === null ? 'On request' : money(p.price_inr), ...LIMITS.map(([k]) => (k === 'ai_daily' && !p.limits[k] ? 'No cap' : number(p.limits[k] ?? 0))), number(p.workspaces), <Button onClick={() => setOpen(p.id)} label={`Edit ${p.name}`}>Edit</Button>])} /></Card>
                    </>
                )}
            </Load>
        </Page>
    );
}

function PlanForm({ plan, close }: { plan?: PlanRow; close: () => void }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ name: plan?.name ?? '', description: plan?.description ?? '', price_inr: String(plan?.price_inr ?? ''), active: plan?.active ?? true, white_label: !!plan?.limits.white_label, sort: String(plan?.sort ?? 10), ...Object.fromEntries(LIMITS.map(([k]) => [k, String(plan?.limits[k] ?? (k === 'ai_daily' ? 0 : ''))])) } as Values, errors);
    return (
        <Card title={plan ? `Edit ${plan.name}` : 'New plan'}>
            <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ method: plan ? 'PUT' : 'POST', path: plan ? `/plans/${plan.id}` : '/plans', body: { name: v.name, description: v.description || null, price_inr: v.price_inr === '' ? null : Number(v.price_inr), active: v.active, sort: Number(v.sort), limits: { ...Object.fromEntries(LIMITS.map(([k]) => [k, Number(v[k])])), white_label: v.white_label ? 1 : 0 } }, say: 'Saved', then: close }))}>
                <Grid min={210}>
                    <Field label="Name" {...f.at('name')} required />
                    <Field label="Price a month, ₹" type="number" min={0} {...f.at('price_inr')} hint="Empty shows “On request”" />
                    <Field label="Place in the list" type="number" min={0} {...f.at('sort')} required />
                    {LIMITS.map(([k, label]) => <Field key={k} label={label} type="number" min={0} {...f.at(k)} error={errors[`limits.${k}`]} required />)}
                </Grid>
                <Field label="Short description" {...f.at('description')} />
                <Check label="Own brand for agencies" hint="Their name and logo in client workspaces" value={f.values.white_label} onValue={(v) => f.set('white_label', v)} />
                <Check label="Shown to customers" value={f.values.active} onValue={(v) => f.set('active', v)} />
                <Row><Button submit kind="main" busy={busy}>Save</Button><Button onClick={close}>Cancel</Button></Row>
            </form>
        </Card>
    );
}

/* ---------- settings ---------- */
export const TABS: [string, string][] = [['General', '/settings'], ['Start page', '/settings/site'], ['Terms and privacy', '/settings/legal'], ['Trial and billing', '/settings/billing'], ['Data and privacy', '/settings/privacy'], ['Backups', '/settings/backups']];
const WithSettings = ({ children }: { children: (d: SettingsData) => React.ReactNode }) => <Load q={useSettings()}>{children}</Load>;

export const General = () => <WithSettings>{(d) => <GeneralForm values={d.values.general} />}</WithSettings>;
function GeneralForm({ values }: { values: Values }) {
    const g = useGroup('general', values);
    return (
        <Page title="Settings" lead="Applies to every workspace.">
            <Tabs items={TABS} />
            <form className="flex flex-col gap-5" onSubmit={(e) => { e.preventDefault(); g.save(); }}>
                <Card>
                    <Field label="Product name" {...g.at('app.name')} hint="Shown in the app and in e-mails" required />
                    <Field label="Support e-mail" type="email" {...g.at('support_email')} hint="Shown to workspaces that need help or want to pay" />
                    <Check label="Anyone can create an account" hint="When off, only invited people can join" value={g.value('registration_open')} onValue={(v) => g.set('registration_open', v)} />
                    <Check label="Super admins must use two-step sign-in" value={g.value('admin_2fa')} onValue={(v) => g.set('admin_2fa', v)} error={g.errors['growvia.admin_2fa']} />
                    <Check label="Ask customers for feedback" hint="After two weeks, then at most every three months. The answers are under Business, Feedback" value={g.value('feedback_ask')} onValue={(v) => g.set('feedback_ask', v)} />
                    <Field label="Low stock starts at" type="number" min={0} {...g.at('low_stock_threshold')} required />
                    <Button submit kind="main" busy={g.busy}>Save</Button>
                </Card>
            </form>
            <Card title="Other settings">
                <Rows><Line title="Providers" text="Stores, channels, AI, e-mail and the agent"><Button to="/providers">Open</Button></Line><Line title="Server guide" text="Install, background jobs, HTTPS and updates"><Button to="/server">Open</Button></Line></Rows>
            </Card>
        </Page>
    );
}

export const Billing = () => { const plans = useGet<PlanRow[]>('/plans'); return <WithSettings>{(d) => <BillingForm values={d.values.billing} plans={plans.data ?? []} />}</WithSettings>; };
function BillingForm({ values, plans }: { values: Values; plans: PlanRow[] }) {
    const g = useGroup('billing', values);
    return (
        <Page title="Settings" lead="How trials work and how customers pay you.">
            <Tabs items={TABS} />
            <form className="flex flex-col gap-5" onSubmit={(e) => { e.preventDefault(); g.save(); }}>
                <Grid min={340}>
                    <Card title="Trial">
                        <Field label="Days" type="number" min={0} {...g.at('billing.trial_days')} required />
                        <Select label="Plan during the trial" {...g.at('billing.trial_plan')} options={plans.filter((p) => p.active).map((p) => [p.slug, p.name])} />
                    </Card>
                    <Card title="When a cycle ends">
                        <Field label="Remind owners this many days before" type="number" min={0} {...g.at('billing.reminder_days')} required />
                        <Field label="Keep working after the end, in days" type="number" min={0} {...g.at('billing.grace_days')} hint="After this the workspace is read-only" required />
                        <Field label="Rupees for one US dollar" type="number" min={0} step="any" {...g.at('billing.usd_rate')} hint="AI providers bill in dollars. Used under Business, Costs. 0 means not entered" required />
                    </Card>
                </Grid>
                <Card title="How to pay"><Area label="Shown to every workspace on its plan page" rows={5} {...g.at('billing.instructions')} placeholder={'UPI: your UPI ID\nBank: account number, IFSC\nSend the reference to your support e-mail'} hint="You collect the money yourself and then record it under Workspaces." /></Card>
                <Card title="Your details on receipts"><Area label="Business name, address and tax number" rows={4} {...g.at('billing.receipt_from')} hint="Customers can print a receipt for every payment you record. Left empty, it shows only the name of the platform." /></Card>
                <Button submit kind="main" busy={g.busy}>Save</Button>
            </form>
        </Page>
    );
}

export const Privacy = () => <WithSettings>{(d) => <PrivacyForm values={d.values.privacy} />}</WithSettings>;
function PrivacyForm({ values }: { values: Values }) {
    const g = useGroup('privacy', values);
    const months = (key: string, label: string, hint: string) => <Field label={label} type="number" min={0} max={120} {...g.at(`retention.${key}`)} hint={hint} required />;
    return (
        <Page title="Settings" lead="How long customer data is kept. Every workspace sees these rules.">
            <Tabs items={TABS} />
            <form className="flex flex-col gap-5" onSubmit={(e) => { e.preventDefault(); g.save(); }}>
                <Card title="Delete old data after this many months">
                    <Note tone="wait">0 keeps it for good. Deleted data cannot be brought back. It runs every night at 03:20.</Note>
                    <Grid min={260}>
                        {months('leads', 'Companies nobody works with', 'Only new and lost ones without a change since then')}
                        {months('contacts', 'Customers', 'Of people who said no, only the address stays')}
                        {months('orders', 'Orders', 'Used for revenue figures')}
                        {months('activity', 'Activity and notices', 'Who did what in a workspace')}
                        {months('ai', 'AI records', 'Use for each request, and finished agent runs')}
                    </Grid>
                </Card>
                <Card title="Approvals nobody decided on">
                    <Field label="Days to wait for a decision" type="number" min={0} max={365} {...g.at('approval_days')} hint="Afterwards the request is taken off the list, because its prices and texts are old. The draft stays. 0 keeps it for good." required />
                    <Button submit kind="main" busy={g.busy}>Save</Button>
                </Card>
            </form>
        </Page>
    );
}

export const Backups = () => <WithSettings>{(d) => <BackupForm values={d.values.backup} />}</WithSettings>;
function BackupForm({ values }: { values: Values }) {
    const g = useGroup('backup', values);
    return (
        <Page title="Settings" lead="Copies of the database and pictures, made on the server.">
            <Tabs items={TABS} />
            <form className="flex flex-col gap-5" onSubmit={(e) => { e.preventDefault(); g.save(); }}>
                <Card title="Nightly backup">
                    <Check label="Make a backup every night at 02:30" value={g.value('backup.enabled')} onValue={(v) => g.set('backup.enabled', v)} />
                    <Field label="Backups to keep" type="number" min={1} max={90} {...g.at('backup.keep')} hint="The oldest one is deleted when there are more" required />
                    <Button submit kind="main" busy={g.busy}>Save</Button>
                </Card>
            </form>
            <Card title="Keep them safe">
                <Bullets items={['They are saved in storage/app/backups. Copy that folder to another computer or cloud storage: a backup on the same server is lost with the server.', 'Every Sunday the newest one is loaded into a temporary database and compared. The result is shown on the Overview.', 'APP_KEY from the .env file is not in the backup. Keep it somewhere else. Without it, saved provider keys cannot be read.', 'The files contain customer data. Give access only to people who need it.']} />
                <Mut>To make or test one now, run these on the server:</Mut>
                <Code>{'php artisan growvia:backup\nphp artisan growvia:backup --check'}</Code>
            </Card>
        </Page>
    );
}

/* ---------- people ---------- */
const PEOPLE: [string, string][] = [['Workspace users', '/people'], ['Super admins', '/people/admins'], ['Activity', '/people/activity']];
type User = { id: number; name: string; email: string; created_at: string; verified: boolean; two_factor: boolean; workspaces: { id: number; name: string; role: string }[] };

export function Users() {
    const [params, setParams] = useSearchParams();
    const f = Object.fromEntries(params) as Record<string, string>;
    const [words, setWords] = useState(f.search ?? '');
    const q = useGet<Paged<User>>(`/users${search(f)}`);
    const { send } = useSend();
    const reset = async (u: User) => { if ((await ask({ title: `Reset two-step sign-in for ${u.name}?`, text: 'They can then sign in with only their password. Check first that it is really them who asks.', action: 'Reset', danger: true })) !== null) send({ path: `/users/${u.id}/reset-two-factor`, say: 'Reset' }); };
    return (
        <Page title="People" lead="Everyone who signs in to a workspace.">
            <Tabs items={PEOPLE} />
            <Card>
                <form onSubmit={(e) => { e.preventDefault(); setParams(words ? { search: words } : {}); }}><Field label="Search" value={words} onValue={setWords} placeholder="Name or e-mail, then Enter" /></form>
                <Load q={q}>
                    {(d) => (
                        <>
                            <Table head={['Person', 'Workspaces', 'Joined', 'Two-step sign-in']} keys={d.data.map((x) => x.id)} rows={d.data.map((u) => [<>{u.name} {!u.verified && <Pill tone="wait">E-mail not confirmed</Pill>}<span className="text-mut block text-sm font-normal">{u.email}</span></>, u.workspaces.map((w, i) => <span key={w.id}>{i > 0 && ', '}<Link className="link" to={`/workspaces/${w.id}`}>{w.name}</Link> ({w.role})</span>), day(u.created_at), u.two_factor ? <Button onClick={() => void reset(u)} label={`Reset two-step sign-in for ${u.name}`}>Reset</Button> : 'Off'])} empty="Nobody found." />
                            <Pager page={d} go={(n) => setParams({ ...f, page: String(n) })} />
                        </>
                    )}
                </Load>
                <Note tone="wait">Reset two-step sign-in only after you have checked who is asking.</Note>
            </Card>
        </Page>
    );
}

type AdminRow = { id: number; name: string; email: string; active: boolean; last_login_at: string | null; two_factor: boolean };
export function Admins() {
    const me = useMe();
    const q = useGet<AdminRow[]>('/admins');
    const [open, setOpen] = useState<number | 'new' | null>(null);
    return (
        <Page title="People" lead="They control all settings and billing. They cannot open workspaces with these accounts." actions={<Button kind="main" onClick={() => setOpen('new')}>Add a super admin</Button>}>
            <Tabs items={PEOPLE} />
            {open === 'new' && <AdminForm close={() => setOpen(null)} />}
            <Load q={q}>
                {(list) => (
                    <>
                        {typeof open === 'number' && <AdminForm key={open} admin={list.find((a) => a.id === open)} close={() => setOpen(null)} />}
                        <Card><Table head={['Name', 'Status', 'Two-step sign-in', 'Last sign-in', '']} keys={list.map((x) => x.id)} rows={list.map((a) => [<>{a.name}{a.id === me.id && ' (you)'}<span className="text-mut block text-sm font-normal">{a.email}</span></>, <Pill tone={a.active ? 'ok' : 'off'}>{a.active ? 'Active' : 'Switched off'}</Pill>, a.two_factor ? 'On' : 'Off', when(a.last_login_at) || 'Never', <Button onClick={() => setOpen(a.id)} label={`Edit ${a.name}`}>Edit</Button>])} /></Card>
                    </>
                )}
            </Load>
        </Page>
    );
}

function AdminForm({ admin, close }: { admin?: AdminRow; close: () => void }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ name: admin?.name ?? '', email: admin?.email ?? '', password: '', active: admin?.active ?? true, your_password: '' }, errors);
    return (
        <Card title={admin ? `Edit ${admin.name}` : 'Add a super admin'}>
            <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ method: admin ? 'PUT' : 'POST', path: admin ? `/admins/${admin.id}` : '/admins', body: { ...v, password: v.password || null }, say: 'Saved', then: close }))}>
                <Grid min={240}>
                    <Field label="Name" {...f.at('name')} required />
                    <Field label="E-mail" type="email" {...f.at('email')} autoComplete="off" required />
                    <Field label={admin ? 'New password (optional)' : 'Password'} type="password" {...f.at('password')} hint="At least 10 characters with letters and numbers" autoComplete="new-password" required={!admin} />
                </Grid>
                {admin && <Check label="May sign in" value={f.values.active} onValue={(v) => f.set('active', v)} />}
                <Field label="Your own password, to confirm" type="password" {...f.at('your_password')} autoComplete="current-password" required />
                <Row><Button submit kind="main" busy={busy}>Save</Button><Button onClick={close}>Cancel</Button></Row>
            </form>
        </Card>
    );
}

export function Activity() {
    const [page, setPage] = useState(1);
    const q = useGet<Paged<{ id: number; action: string; target: string | null; metadata: Record<string, unknown> | null; created_at: string; admin: { name: string } | null }>>(`/activity?page=${page}`);
    return (
        <Page title="Activity" lead="What super admins changed. Keys and passwords are never recorded.">
            <Tabs items={PEOPLE} />
            <Card><Load q={q}>{(d) => <><Table head={['Time', 'Who', 'Action', 'Details']} rows={d.data.map((a) => [when(a.created_at), a.admin?.name ?? 'The app', [sentence(a.action), a.target].filter(Boolean).join(': '), Object.entries(a.metadata ?? {}).filter(([k]) => k !== 'workspace_id').map(([k, v]) => `${sentence(k)}: ${v}`).join(', ')])} /><Pager page={d} go={setPage} /></>}</Load></Card>
        </Page>
    );
}

export function Account() {
    const me = useMe();
    return <Page title="Your account" lead={me.email}><Split side={<ChangePassword hint="At least 10 characters with letters and numbers" />}><TwoStep on={me.two_factor} required={me.two_factor_required} /></Split></Page>;
}

export function Server() {
    const q = useGet<{ checks: { title: string; ok: boolean; text: string }[] }>('/server');
    return (
        <Page title="Prepare the server" lead="Do this once, in this order. Steps 1 to 4 are already done on a local machine that runs this page." back={['Overview', '/']}>
            <Load q={q}>
                {(d) => (
                    <Card title="Ready for customers?" action={<Button onClick={() => void q.refetch()} disabled={q.isFetching}>Check again</Button>}>
                        <Rows>{d.checks.map((c) => <Line key={c.title} title={c.title} text={c.text}><Pill tone={c.ok ? 'ok' : 'wait'}>{c.ok ? 'Good' : 'To do'}</Pill></Line>)}</Rows>
                        <Mut small>On your own computer some of these stay open. On the live server all of them should be good.</Mut>
                    </Card>
                )}
            </Load>
            <Steps steps={[
                { title: 'Install the app', body: <><p>You need PHP 8.4 or newer, Node.js 22 or newer and MySQL 8. Get the project with git clone, so that later updates work, then run these in its folder.</p><Code>{'composer install --no-dev\nnpm install && npm run build\ncp .env.example .env\nphp artisan key:generate'}</Code><Note tone="wait">Put the database login and your address in <b>.env</b>. Back up <b>APP_KEY</b>: without it, saved provider keys cannot be read.</Note></> },
                { title: 'Create the tables', body: <Code>php artisan migrate --force</Code> },
                { title: 'Start background jobs', body: <><p>Run once, without sudo. They start by themselves after a restart.</p><Code>bash deploy/setup-workers.sh</Code></> },
                { title: 'Create your super admin account', body: <><Code>php artisan growvia:admin you@your-domain.com</Code><p>Then sign in at <b>/admin/login</b>.</p></> },
                { title: 'Turn on HTTPS', body: <p>Point your domain to the server and install a certificate. Providers refuse addresses without HTTPS, so real connections do not work from a .test address.</p> },
                { title: 'Test with a sample workspace', body: <><Bullets items={['Create an account at /register as a customer would.', 'Give a shop address, press “Build everything for me” and approve the result.', 'Send a test through every e-mail provider and test every AI key.', 'Connect one real test store and one real channel.']} /><Button href="/login">Open the workspace sign-in</Button></> },
                { title: 'Get a new version', body: <><p>One command makes a backup, prepares the new version and switches to it. Visitors see a maintenance page only during the switch.</p><Code>bash deploy/update.sh</Code></> },
            ]} />
        </Page>
    );
}
