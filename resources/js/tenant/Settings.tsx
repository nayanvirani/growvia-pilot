import { useState } from 'react';
import { Link } from 'react-router-dom';
import { download, queries, useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { lines, useForm } from '../lib/form';
import { ChangePassword, TwoStep } from '../lib/front';
import { day, money, number, sentence, when } from '../lib/format';
import { method } from '../lib/payments';
import { Bullets, Area, Bar, Button, Card, Check, Field, Grid, Line, Load, Mut, Note, Page, Pager, Pill, Row, Rows, Select, Split, Steps, Table, Tabs, type Paged } from '../lib/ui';
import { useMe } from './me';
import { Status } from './shared';
import { InviteForm } from './Start';
import { KINDS, LANGUAGES, ROLES, type PlanState, type Usage } from './types';

export function SettingsFrame({ lead, actions, children }: { lead: string; actions?: React.ReactNode; children: React.ReactNode }) {
    const { can, has, workspace } = useMe();
    const tabs: [string, string][] = [['Workspace', '/settings'], ['Team', '/settings/team'], ['Plan and usage', '/settings/plan'], ...(!workspace.client && can('workspace.manage') ? [['Clients', '/settings/clients'] as [string, string]] : []), ['Your account', '/settings/sign-in'], ...(has('phone') ? [['On your phone', '/settings/phone'] as [string, string]] : [])];
    if (can('audit.view')) tabs.push(['Activity', '/settings/activity']);
    return <Page title="Settings" lead={lead} actions={actions}><Tabs items={tabs} />{children}</Page>;
}

type WorkspaceData = { id: number; name: string; timezone: string; kind: string | null; profile: { products?: string; countries?: string[]; language?: string } | null; weekly_report: boolean; monthly_report: boolean; daily_brief: string; daily_brief_mail: boolean; approval_reminder: boolean; kept: Record<string, number> };
export function Workspace() {
    const q = useGet<WorkspaceData>('/workspace');
    return <SettingsFrame lead="Business details used in every draft and report."><Load q={q}>{(w) => <WorkspaceForm key={w.id} w={w} />}</Load></SettingsFrame>;
}

/** What the platform deletes by itself, in one sentence for each kind. */
const kept = (k: Record<string, number>) => {
    const names: [string, string][] = [['leads', 'companies nobody works with'], ['contacts', 'customers'], ['orders', 'orders'], ['activity', 'activity and notices'], ['ai', 'AI records']];
    const list = names.filter(([key]) => k[key] > 0).map(([key, name]) => `${name} after ${k[key]} months`);
    return `${list.length ? `Deleted by itself: ${list.join(', ')}.` : 'Nothing is deleted by itself.'} Your do-not-contact list always stays.`;
};

const ZONES = Intl.supportedValuesOf('timeZone');

function WorkspaceForm({ w }: { w: WorkspaceData }) {
    const { can, has, workspace, user } = useMe();
    const { send, busy, errors } = useSend();
    const f = useForm({ name: w.name, timezone: w.timezone, kind: w.kind ?? '', products: w.profile?.products ?? '', countries: (w.profile?.countries ?? []).join(', '), language: w.profile?.language ?? '', weekly_report: w.weekly_report, monthly_report: w.monthly_report, daily_brief: w.daily_brief, daily_brief_mail: w.daily_brief_mail, approval_reminder: w.approval_reminder }, errors);
    const edit = can('workspace.manage');
    const remove = async () => {
        const name = await ask({ title: `Delete ${w.name} for good?`, text: 'Products, leads, texts, reports and connections are deleted. This cannot be undone.', input: 'Type the workspace name to confirm', action: 'Continue', danger: true });
        if (!name) return;
        const password = await ask({ title: 'Confirm it is you', text: user.email, input: 'Your password', action: 'Delete workspace', danger: true });
        if (password) send({ method: 'DELETE', path: '/workspace', body: { name, password }, then: () => { void queries.resetQueries(); location.assign('/'); } });
    };
    return (
        <>
            <form className="flex flex-col gap-5" onSubmit={f.submit((v) => send({ method: 'PATCH', path: '/workspace', body: { name: v.name, timezone: v.timezone, kind: v.kind || null, weekly_report: v.weekly_report, monthly_report: v.monthly_report, daily_brief: v.daily_brief, daily_brief_mail: v.daily_brief_mail, approval_reminder: v.approval_reminder, profile: { language: v.language || null, products: v.products || null, countries: lines(v.countries) } }, say: 'Saved' }))}>
                <Card title="Business">
                    <fieldset disabled={!edit} className="flex flex-col gap-4">
                        <Grid min={260}>
                            <Field label="Workspace name" {...f.at('name')} required />
                            <Select label="Time zone" {...f.at('timezone')} options={(ZONES.includes(w.timezone) ? ZONES : [w.timezone, ...ZONES]).map((z) => [z, z.replaceAll('_', ' ')])} />
                            <Field label="What you sell" {...f.at('products')} placeholder="Cotton home textiles" />
                            <Field label="Countries you sell to" {...f.at('countries')} hint="Separate with commas" />
                            <Select label="Kind of business" {...f.at('kind')} options={KINDS} hint="It decides what the agent does first" />
                            <Select label="Language of your texts" {...f.at('language')} options={[['', 'The AI decides'], ...[...new Set([...LANGUAGES, ...(w.profile?.language ? [w.profile.language] : [])])].map((l): [string, string] => [l, l])]} hint="For new posts, e-mails and ads" />
                        </Grid>
                        {has('brief') && (
                            <>
                                <Grid min={260}><Select label="Note for the day" {...f.at('daily_brief')} options={[['home', 'Counted figures, no AI credits'], ['ai', 'Written by the AI agent, 1 credit a day'], ['off', 'No note']]} hint="Every morning on your home page: how yesterday went and what needs you" /></Grid>
                                {f.values.daily_brief !== 'off' && <Check label="E-mail the note to owners and admins too" value={f.values.daily_brief_mail} onValue={(v) => f.set('daily_brief_mail', v)} />}
                            </>
                        )}
                        <Check label="E-mail the weekly report to owners and admins" hint="Mondays. Uses 1 AI credit." value={f.values.weekly_report} onValue={(v) => f.set('weekly_report', v)} />
                        <Check label="E-mail the monthly report too" hint="In the first days of a month, for the month that is over. Uses 1 AI credit." value={f.values.monthly_report} onValue={(v) => f.set('monthly_report', v)} />
                        <Check label="Remind owners and admins when approvals wait" hint="By e-mail after one day, at most every three days." value={f.values.approval_reminder} onValue={(v) => f.set('approval_reminder', v)} />
                    </fieldset>
                    {edit && <Button submit kind="main" busy={busy}>Save</Button>}
                </Card>
            </form>
            {(edit || workspace.role === 'owner') && (
                <Card title="Your data">
                    <Mut>{kept(w.kept)}</Mut>
                    <p>Download everything in this workspace{workspace.role === 'owner' ? ', or delete it for good' : ''}.</p>
                    {(errors.password || (errors.name && f.values.name === w.name)) && <Note tone="bad">{errors.password ?? 'The name did not match. Nothing was deleted.'}</Note>}
                    <Row>{edit && <Button href={download('/workspace/export')}>Download all data</Button>}{workspace.role === 'owner' && <Button kind="danger" onClick={() => void remove()}>Delete workspace</Button>}</Row>
                </Card>
            )}
        </>
    );
}

const CAN: [string, string][] = [['content.write', 'Write texts'], ['approvals.review', 'Approve'], ['stores.manage', 'Connect accounts'], ['workflows.manage', 'Make automations'], ['members.manage', 'Manage team'], ['data.export', 'Export'], ['audit.view', 'See the activity'], ['workspace.manage', 'Settings and payments']];
const ABILITIES: Record<string, string[]> = { owner: CAN.map(([k]) => k), admin: CAN.map(([k]) => k), approver: ['approvals.review'], marketer: ['content.write', 'workflows.manage', 'data.export'], analyst: ['data.export'], readonly: [] };

export function Team() {
    const { can, user, workspace } = useMe();
    const edit = can('members.manage');
    const q = useGet<{ members: { id: number; name: string; email: string; role: string; two_factor: boolean; credit_limit: number | null; spend_limit: number | null; spend_currency: string | null; credits: number; own: boolean; abilities: string[] }[]; invitations: { id: number; email: string; role: string; expires_at: string }[] }>(edit ? '/workspace/members' : null);
    const { send, busy } = useSend();
    const people = useGet<{ id: number; name: string; manager: boolean }[]>(edit ? null : '/people');
    const [inviting, setInviting] = useState(false);
    const [limiting, setLimiting] = useState<number | null>(null);
    const [allowing, setAllowing] = useState<number | null>(null);
    const roles = Object.entries(ROLES).filter(([k]) => k !== 'owner' || workspace.role === 'owner');
    const remove = async (id: number, name: string) => { if ((await ask({ title: `Remove ${name}?`, text: `They can no longer open this workspace${workspace.client ? '' : ' or its client workspaces'}. Their work stays.`, action: 'Remove', danger: true })) !== null) send({ method: 'DELETE', path: `/workspace/members/${id}`, say: 'Removed' }); };
    return (
        <SettingsFrame lead="Who can work here and what each person may do." actions={edit && <Button kind="main" onClick={() => setInviting(!inviting)}>Invite someone</Button>}>
            {inviting && <Card title="Invite someone"><InviteForm done={() => setInviting(false)} /></Card>}
            {edit ? (
                <Load q={q}>
                    {(d) => (
                        <>
                            <Card title="People">
                                <Table head={['Name', 'Role', 'May do', 'AI credits this month', 'Two-step sign-in', '']} keys={d.members.map((x) => x.id)} rows={d.members.map((m) => {
                                    const locked = m.role === 'owner' && workspace.role !== 'owner';
                                    return [
                                        <>{m.name}{m.id === user.id && ' (you)'}<span className="text-mut block text-sm font-normal">{m.email}</span></>,
                                        locked ? ROLES[m.role] : <select aria-label={`Role of ${m.name}`} className="field" value={m.role} disabled={busy} onChange={(e) => send({ method: 'PATCH', path: `/workspace/members/${m.id}`, body: { role: e.target.value }, say: 'Role changed' })}>{roles.map(([k, t]) => <option key={k} value={k}>{t}</option>)}</select>,
                                        <span className="inline-flex flex-wrap items-center gap-3">{m.own ? <Pill tone="info">{`Own choice, ${m.abilities.length} of ${CAN.length}`}</Pill> : 'As the role'}{m.role !== 'owner' && m.id !== user.id && <Button onClick={() => { setLimiting(null); setAllowing(allowing === m.id ? null : m.id); }} label={`What ${m.name} may do`}>Choose</Button>}</span>,
                                        <span className="inline-flex flex-wrap items-center gap-3">{number(m.credits)}{m.credit_limit !== null && ` of ${number(m.credit_limit)}`}{!locked && <Button onClick={() => { setAllowing(null); setLimiting(limiting === m.id ? null : m.id); }} label={`Limits of ${m.name}`}>Limits</Button>}{m.spend_limit !== null && <span className="text-mut block w-full text-sm">Costs up to {money(m.spend_limit, m.spend_currency!)}</span>}</span>,
                                        <Pill tone={m.two_factor ? 'ok' : 'wait'}>{m.two_factor ? 'On' : 'Off'}</Pill>, !locked && m.id !== user.id && <Button kind="danger" onClick={() => void remove(m.id, m.name)} label={`Remove ${m.name}`}>Remove</Button>,
                                    ];
                                })} />
                                {d.members.filter((m) => m.id === limiting).map((m) => <CreditLimit key={m.id} m={m} done={() => setLimiting(null)} />)}
                                {d.members.filter((m) => m.id === allowing).map((m) => <May key={m.id} m={m} done={() => setAllowing(null)} />)}
                            </Card>
                            {d.invitations.length > 0 && <Card title="Invited"><Rows>{d.invitations.map((i) => <Line key={i.id} title={i.email} text={`${ROLES[i.role]}, link works until ${day(i.expires_at)}`}><Button disabled={busy} onClick={() => send({ method: 'DELETE', path: `/workspace/invitations/${i.id}`, say: 'Invitation cancelled' })}>Cancel invitation</Button></Line>)}</Rows></Card>}
                        </>
                    )}
                </Load>
            ) : <Card title="Who manages the team"><p>Your role is <b>{ROLES[workspace.role]}</b>. To change it or to add somebody, ask one of these people:</p><Load q={people}>{(d) => <Bullets items={d.filter((p) => p.manager).map((p) => p.name)} />}</Load></Card>}
            <Card title="What each role can do"><Table head={['Role', ...CAN.map(([, t]) => t)]} rows={Object.entries(ABILITIES).map(([r, a]) => [ROLES[r], ...CAN.map(([k]) => (a.includes(k) ? 'Yes' : <span className="text-mut">No</span>))])} /></Card>
        </SettingsFrame>
    );
}

/** One person can have other permissions than the role. Nobody can give what they may not do themselves. */
function May({ m, done }: { m: { id: number; name: string; role: string; own: boolean; abilities: string[] }; done: () => void }) {
    const { can } = useMe();
    const { send, busy, errors } = useSend();
    const [list, setList] = useState(m.abilities);
    const save = (abilities: string[] | null) => send({ method: 'PUT', path: `/workspace/members/${m.id}/abilities`, body: { abilities }, say: 'Saved', then: done });
    return (
        <form className="border-line flex flex-col gap-3.5 rounded-xl border p-4" onSubmit={(e) => { e.preventDefault(); save(list); }}>
            <b>What {m.name} may do</b>
            <Grid min={220}>{CAN.filter(([k]) => can(k) || list.includes(k)).map(([k, t]) => <Check key={k} label={t} value={list.includes(k)} onValue={(v) => setList(v ? [...list, k] : list.filter((x) => x !== k))} />)}</Grid>
            <Mut small>Everybody in the workspace can look at products, companies and figures. This counts only here, not in client workspaces. A new role resets it.</Mut>
            {Object.values(errors)[0] && <Note tone="bad">{Object.values(errors)[0]}</Note>}
            <Row><Button submit kind="main" busy={busy}>Save</Button>{m.own && <Button disabled={busy} onClick={() => save(null)}>Use the role {ROLES[m.role]} again</Button>}<Button onClick={done}>Cancel</Button></Row>
        </form>
    );
}

function CreditLimit({ m, done }: { m: { id: number; name: string; role: string; credit_limit: number | null; spend_limit: number | null; spend_currency: string | null }; done: () => void }) {
    const { user, workspace } = useMe();
    const { send, busy, errors } = useSend();
    const f = useForm({ credit_limit: m.credit_limit === null ? '' : String(m.credit_limit), spend_limit: m.spend_limit === null ? '' : String(m.spend_limit), spend_currency: m.spend_currency ?? 'INR' }, errors);
    const spends = m.role !== 'owner' && (workspace.role === 'owner' || m.id !== user.id);
    return (
        <form className="border-line flex flex-col gap-3.5 rounded-xl border p-4" onSubmit={f.submit((v) => send({ method: 'PUT', path: `/workspace/members/${m.id}/credits`, body: { credit_limit: v.credit_limit === '' ? null : Number(v.credit_limit), ...(spends && { spend_limit: v.spend_limit === '' ? null : Number(v.spend_limit), spend_currency: v.spend_limit === '' ? null : v.spend_currency }) }, say: 'Saved', then: done }))}>
            <b>Limits of {m.name}</b>
            <Field label="Most AI credits a month" inputMode="numeric" {...f.at('credit_limit')} hint="Leave it empty for no limit. Work the agent does by itself, such as the weekly plan, does not count." />
            {spends && <Grid min={220}><Field label="Most money for one approval" inputMode="numeric" {...f.at('spend_limit')} hint="For starting an ad or raising its budget, counted for the whole time or 30 days. Above it an owner decides. Empty: no limit" /><Field label="Currency of your ads" {...f.at('spend_currency')} hint="Three letters, such as INR" /></Grid>}
            <Row><Button submit kind="main" busy={busy}>Save</Button><Button onClick={done}>Cancel</Button></Row>
        </form>
    );
}

type Limits = Record<string, number>;
type Billing = { billing_details: string | null;
    managed_by: string | null; topups: { id: number; credits: number; amount: string; currency: string; method: string; reference: string | null; paid_on: string }[];
    subscription: PlanState & { plan: { id: number; name: string } }; usage: Usage; plans: { id: number; name: string; price_inr: number | null; description: string | null; limits: Limits }[];
    payments: { id: number; amount: string; currency: string; method: string; reference: string | null; paid_on: string; cycle_start: string; cycle_end: string; plan: { name: string } }[]; instructions: string | null; support_email: string | null;
};
export function Plan() {
    const { workspace, can } = useMe();
    const q = useGet<Billing>('/workspace/billing');
    return (
        <SettingsFrame lead="Your plan, what you have used and how to renew.">
            <Load q={q}>
                {(d) => {
                    if (d.managed_by) return <Card title="Managed for you"><p>{d.managed_by} takes care of the plan of this workspace. Ask them when you need more.</p></Card>;
                    const s = d.subscription;
                    const extra = d.usage.find((u) => u.key === 'ai_credits')?.extra ?? 0;
                    return (
                        <>
                            <Split side={
                                <div id="renew" className="flex flex-col gap-3">
                                    <h2 className="text-lg font-bold">How to renew</h2>
                                    <Steps steps={[
                                        { title: 'Pay', state: s.claimed ? 'done' : 'now', body: s.claimed ? null : d.instructions ? <p className="break-words whitespace-pre-wrap">{d.instructions}</p> : <p>Ask your provider for the payment details{d.support_email && <>: <a className="link" href={`mailto:${d.support_email}`}>{d.support_email}</a></>}.</p> },
                                        { title: 'Tell us', state: s.claimed ? 'done' : undefined, body: s.claimed ? <p>You told us that you have paid. We are checking it. <Link className="link" to="/help">See your request</Link></p> : can('workspace.manage') ? <><p>Give us the reference, so that we find your payment.</p><Button kind="main" to="/help/ask?kind=payment">I have paid</Button></> : <p>An owner or admin sends us the reference.</p> },
                                        { title: 'We update your plan', state: s.claimed ? 'now' : undefined, body: <p>You get a notice when it is done.</p> },
                                        { title: 'Only need more AI credits?', body: <><p>Ask for a top-up. Your plan and its dates stay as they are.</p>{can('workspace.manage') && <Button to="/help/ask?kind=credits">Ask for credits</Button>}</> },
                                    ]} />
                                </div>
                            }>
                                <Card title={`${s.plan.name} plan`} action={s.trial && s.status === 'past_due' ? <Pill tone="wait">Trial ended</Pill> : <Status of={s.status} />}>
                                    <p className="text-[17px]">{s.status === 'trialing' ? 'Trial until' : s.status === 'active' ? 'Paid until' : s.trial ? 'Trial ended on' : 'Ended on'} <b>{day(s.period_end, workspace.timezone)}</b></p>
                                    <Mut>{s.status === 'expired' ? 'You can look at everything, but not change it, until we record a payment. Nothing is deleted.' : `Everything keeps working until ${day(s.read_only_at, workspace.timezone)}. After that the workspace is read-only until you renew. Nothing is deleted.`}</Mut>
                                    {d.usage.map((u) => <Bar key={u.key} label={u.label} value={u.used} max={u.limit} />)}
                                    {extra > 0 && <Note tone="ok"><b>{number(extra)} extra AI credits</b> are used when the monthly ones are gone. They do not run out of date.</Note>}
                                </Card>
                            </Split>
                            <Card title="Plans" action={can('workspace.manage') && <Button to="/help/ask?kind=plan">Ask for another plan</Button>}><Table head={['Plan', 'Per month', 'Stores', 'AI credits', 'Leads', 'Automations', 'Team', 'Clients']} rows={d.plans.map((p) => [<>{p.name} {p.id === s.plan.id && <Pill tone="ok">Yours</Pill>}</>, p.price_inr === null ? 'On request' : money(p.price_inr), ...['stores', 'ai_credits', 'leads', 'workflows', 'members', 'workspaces'].map((k) => number(p.limits[k]))])} /></Card>
                            {can('workspace.manage') && d.topups.length > 0 && <Card title="Extra AI credits"><Table head={['Added on', 'Credits', 'Method', 'Amount', '']} rows={d.topups.map((t) => [day(t.paid_on.slice(0, 10)), number(t.credits), [method(t.method), t.reference].filter(Boolean).join(', '), Number(t.amount) ? money(t.amount, t.currency) : 'Free', Number(t.amount) ? <Button to={`/settings/plan/receipt/credits/${t.id}`} label={`Receipt for ${t.credits} credits`}>Receipt</Button> : ''])} /></Card>}
                            {can('workspace.manage') ? <Card title="Payments"><Table head={['Paid on', 'Plan and cycle', 'Method', 'Amount', '']} empty="No payments recorded yet." rows={d.payments.map((p) => [day(p.paid_on.slice(0, 10)), `${p.plan.name}, ${day(p.cycle_start.slice(0, 10))} to ${day(p.cycle_end.slice(0, 10))}`, [method(p.method), p.reference].filter(Boolean).join(', '), Number(p.amount) ? money(p.amount, p.currency) : 'Free', Number(p.amount) ? <Button to={`/settings/plan/receipt/payment/${p.id}`} label={`Receipt for ${day(p.paid_on.slice(0, 10))}`}>Receipt</Button> : ''])} /></Card> : <Mut small>Payments and receipts are shown to owners and admins.</Mut>}
                            <ReceiptDetails key={d.billing_details ?? ''} text={d.billing_details} />
                        </>
                    );
                }}
            </Load>
        </SettingsFrame>
    );
}

function ReceiptDetails({ text }: { text: string | null }) {
    const { can } = useMe();
    const { send, busy, errors } = useSend();
    const f = useForm({ billing_details: text ?? '' }, errors);
    if (!can('workspace.manage')) return null;
    return (
        <Card title="Your details on receipts">
            <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ method: 'PATCH', path: '/workspace', body: { billing_details: v.billing_details || null }, say: 'Saved' }))}>
                <Area label="Company name, address and tax number" rows={4} {...f.at('billing_details')} hint="Shown on all your receipts, also earlier ones. Leave it empty to show the workspace name." />
                <Button submit busy={busy}>Save</Button>
            </form>
        </Card>
    );
}

export function SignInSettings() {
    const { user } = useMe();
    return <SettingsFrame lead="Your name, address and sign-in. The same in every workspace."><Profile key={user.email + user.pending_email} /><TwoStep on={user.two_factor} /><ChangePassword hint="At least 8 characters with letters and numbers" /><Devices /><Leaving /></SettingsFrame>;
}

function Devices() {
    const q = useGet<{ name: string; address: string | null; last_at: string; this: boolean }[]>('/devices');
    const { send, busy } = useSend<{ ended: number }>();
    return (
        <Card title="Where you are signed in">
            <Load q={q}>
                {(list) => (
                    <>
                        <Rows>{list.map((d, i) => <Line key={i} title={d.name} text={`${d.address ?? 'Unknown address'}, ${d.this ? 'now' : when(d.last_at)}`}>{d.this && <Pill tone="ok">This device</Pill>}</Line>)}</Rows>
                        <Mut small>Something you do not know? Sign out the other devices and change your password.</Mut>
                        <Button busy={busy} onClick={() => send({ path: '/devices/sign-out-others', say: 'All other devices are signed out' })}>Sign out all other devices</Button>
                    </>
                )}
            </Load>
        </Card>
    );
}

function Leaving() {
    const { user, workspace } = useMe();
    const { send, busy, errors } = useSend();
    const gone = () => { void queries.resetQueries(); location.assign('/'); };
    const leave = async () => { if ((await ask({ title: `Leave ${workspace.name}?`, text: 'You lose access to it right away. An owner or admin can invite you again.', action: 'Leave', danger: true })) !== null) send({ path: `/leave/${workspace.id}`, then: gone }); };
    const remove = async () => {
        const password = await ask({ title: 'Delete your account for good?', text: `${user.email} can no longer sign in, and you leave every workspace. What you made there stays, without your name. This cannot be undone.`, input: 'Your password', action: 'Delete my account', danger: true });
        if (password) send({ method: 'DELETE', path: '/account', body: { password }, then: gone });
    };
    return (
        <Card title="Leave">
            <p>Leave only this workspace, or delete your account. The only owner of a workspace has to make somebody else an owner first, or delete the workspace.</p>
            {errors.password && <Note tone="bad">{errors.password}</Note>}
            <Row><Button disabled={busy} onClick={() => void leave()}>Leave this workspace</Button><Button kind="danger" disabled={busy} onClick={() => void remove()}>Delete my account</Button></Row>
        </Card>
    );
}

function Profile() {
    const { user } = useMe();
    const { send, busy, errors } = useSend();
    const f = useForm({ name: user.name, email: user.email, current: '' }, errors);
    const moved = f.values.email.trim().toLowerCase() !== user.email.toLowerCase();
    return (
        <Card title="About you">
            {user.pending_email && <Note tone="wait">Open the link we sent to <b className="break-all">{user.pending_email}</b>. Until then you sign in with {user.email}. <button className="font-bold underline" onClick={() => send({ method: 'PUT', path: '/profile', body: { name: user.name, email: user.email }, say: 'The address stays as it is' })}>Keep the old address</button></Note>}
            <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ method: 'PUT', path: '/profile', body: { name: v.name, email: v.email, ...(moved ? { current: v.current } : {}) }, say: 'Saved', then: () => f.set('current', '') }))}>
                <Grid min={240}><Field label="Your name" {...f.at('name')} autoComplete="name" required /><Field label="E-mail address" type="email" {...f.at('email')} autoComplete="email" required /></Grid>
                {moved && <Field label="Your password" type="password" {...f.at('current')} hint="Needed to change the address" autoComplete="current-password" required />}
                <Button submit kind="main" busy={busy}>Save</Button>
            </form>
        </Card>
    );
}

export function Activity() {
    const [page, setPage] = useState(1);
    const q = useGet<Paged<{ id: number; action: string; target: string | null; created_at: string; actor: { name: string } | null; actor_name: string | null }>>(`/workspace/activity?page=${page}`);
    return <SettingsFrame lead="Who did what. Owners and admins can see this."><Card><Load q={q}>{(d) => <><Table head={['Time', 'Person', 'What happened']} rows={d.data.map((a) => [when(a.created_at), a.actor?.name ?? a.actor_name ?? 'The app', [sentence(a.action), a.target].filter(Boolean).join(': ')])} /><Pager page={d} go={setPage} /></>}</Load></Card></SettingsFrame>;
}
