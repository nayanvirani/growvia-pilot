import { Sparkles } from 'lucide-react';
import { useState } from 'react';
import { Navigate, useNavigate, useParams } from 'react-router-dom';
import { api, queries, useGet, useSend } from '../lib/api';
import { ask, toast } from '../lib/feedback';
import { useForm } from '../lib/form';
import { many, when } from '../lib/format';
import { Front } from '../lib/front';
import { Area, Bar, Button, Card, Check, Dot, Field, Files, Line, Load, Mut, Note, Pill, Row, Rows, Select } from '../lib/ui';
import { useMe } from './me';
import { KINDS, LIST_EXAMPLE, LIST_HINT, SELLS } from './types';
import type { Run } from './types';

type AgentState = { runs: Run[]; waiting: { status: string; action_type: string; needs: string | null; n: number }[] };

/** One question. Everything after it is done by the agent. */
export function Shop() {
    const { can } = useMe();
    const go = useNavigate();
    const agent = useGet<AgentState>('/agent');
    const { send, busy, errors } = useSend<Run>();
    const [file, setFile] = useState<File | null>(null);
    const [reading, setReading] = useState(false);
    const [sells, setSells] = useState<string[]>([]);
    const f = useForm({ kind: '', url: '', about: '', list: '' }, errors);
    const active = agent.data?.runs.find((r) => r.kind === 'setup' && ['queued', 'running', 'paused'].includes(r.status));
    if (active) return <Navigate to={`/start/building/${active.id}`} replace />;
    if (!can('content.write')) return <Navigate to="/" replace />;
    const start = async () => {
        const { kind, url, about, list } = f.values;
        if (!url && !about && !list.trim() && !file) return toast('Enter your shop address, or open "No shop online yet?" below.', 'bad');
        if (kind || sells.length) {
            try {
                await api('PATCH', '/workspace/kind', { ...(kind && { kind }), ...(sells.length && { sells }) });
            } catch (e) {
                return toast((e as Error).message, 'bad');
            }
        }
        if (file || list.trim()) {
            setReading(true);
            try {
                if (list.trim()) await api('POST', '/connect/typed', { list });
                if (file) {
                    const body = new FormData();
                    body.append('file', file);
                    body.append('name', 'My products');
                    await api('POST', '/connect/csv', body);
                }
            } catch (e) {
                return toast((e as Error).message, 'bad');
            } finally {
                setReading(false);
            }
        }
        send({ path: '/agent/setup', body: { url, about }, then: (run) => go(`/start/building/${run.id}`) });
    };
    return (
        <Front title="Where is your shop?" lead="That is all we need. The AI agent reads it and prepares everything else." wide={600}>
            <form className="flex flex-col gap-4.5" onSubmit={(e) => (e.preventDefault(), void start())}>
                <Field label="Shop address" {...f.at('url')} placeholder="my-shop.com" hint="Your website, or your Shopify, Etsy or Alibaba.com page" autoFocus />
                <Select label="What kind of business is it?" {...f.at('kind')} options={KINDS} hint="It decides what the agent does first. You can change it later in Settings." />
                <fieldset>
                    <legend className="font-semibold">Where do you sell today?</legend>
                    <Mut small>Tick all of them. We help you connect them at the end. You can skip this.</Mut>
                    <div className="grid gap-2 pt-2 sm:grid-cols-2">{SELLS.map(([key, name, how]) => <Check key={key} label={name} hint={how} value={sells.includes(key)} onValue={(on: boolean) => setSells(on ? [...sells, key] : sells.filter((x) => x !== key))} />)}</div>
                </fieldset>
                <Button submit kind="main" big full busy={busy || reading}><Sparkles size={22} aria-hidden />Build everything for me</Button>
                <Note>Nothing is published and nobody is contacted until you approve it.</Note>
                <details>
                    <summary className="min-h-8 font-semibold">No shop online yet?</summary>
                    <div className="flex flex-col gap-4 pt-3">
                        <Field label="Tell us in one sentence what you sell" {...f.at('about')} placeholder="Hand printed cotton table linen" />
                        {can('stores.manage') && <Area label="Your products, one per line" rows={4} {...f.at('list')} hint={LIST_HINT} placeholder={LIST_EXAMPLE} />}
                        <Files label="Or upload a product list" accept=".csv,.xlsx" onFile={setFile} hint="A CSV or Excel file with a column named title. Other columns: sku, description, price, stock, image, url" />
                    </div>
                </details>
            </form>
            <button className="link self-start" onClick={() => send({ method: 'PATCH', path: '/workspace', body: { onboarded: true }, then: () => (void queries.invalidateQueries(), go('/')) })}>Skip, I want to look around first</button>
        </Front>
    );
}

const MARK = { done: 'done', now: 'now', todo: 'todo', skipped: 'todo', failed: 'bad' } as const;

export function Building() {
    const { id } = useParams();
    const q = useGet<Run>(`/agent/runs/${id}`, (r) => (!r || ['queued', 'running', 'paused'].includes(r.status) ? 2500 : false));
    const { send, now } = useSend();
    const control = (action: string) => send({ path: `/agent/runs/${id}/${action}` });
    return (
        <Load q={q}>
            {(run) => {
                const over = ['done', 'stopped'].includes(run.status);
                const done = run.steps.filter((s) => s.status === 'done').length;
                const left = run.steps.filter((s) => ['skipped', 'failed'].includes(s.status)).length;
                return (
                    <Front wide={720} title={run.status === 'done' ? 'Your workspace is ready' : run.status === 'stopped' ? 'The agent was stopped' : 'Your AI agent is building your workspace'}
                        lead={run.status === 'done' ? 'Look at what it made. Nothing goes out before you approve it.' : run.status === 'stopped' ? 'What it made so far is kept.' : 'It usually takes a few minutes. You can close this page. We e-mail you when it is ready.'}>
                        <Bar label="Progress" value={done + left} max={run.steps.length} text={`${done} of ${run.steps.length} done${left ? `, ${left} left out` : ''}`} />
                        {run.status === 'queued' && <Note>Waiting for a free place. It starts by itself.</Note>}
                        {run.resume_at && !over && <Note tone="wait">The AI takes a short break. It goes on by itself, {when(run.resume_at)}.</Note>}
                        <ol className="divide-line flex flex-col divide-y" aria-live="polite">
                            {run.steps.map((s, i) => (
                                <li key={s.key} className="flex flex-wrap items-center gap-3 py-3">
                                    <Dot n={i + 1} state={MARK[s.status]} />
                                    <div className="min-w-0 flex-[1_1_180px]"><div className="font-semibold">{s.title}</div><div className="text-mut text-sm">{s.about}</div></div>
                                    <div className={`w-full pl-11 text-sm md:w-auto md:max-w-[45%] md:pl-0 md:text-right ${s.status === 'now' ? 'text-blue font-bold' : s.status === 'done' ? 'text-ok' : s.status === 'failed' ? 'text-bad' : 'text-mut'}`}>
                                        {s.status === 'now' ? 'Working on it…' : s.note ?? (over ? 'Not done' : 'Waiting')}
                                        {over && ['failed', 'skipped'].includes(s.status) && <button className="link block md:ml-auto" disabled={!!now} onClick={() => send({ path: `/agent/runs/${id}/steps/${i}/retry` })}>Try again</button>}
                                    </div>
                                </li>
                            ))}
                        </ol>
                        <Row between>
                            {over ? <Button to="/start">Start again</Button> : run.status === 'paused' ? <Button onClick={() => control('resume')} busy={!!now}>Go on</Button> : <Row><Button onClick={() => control('pause')} busy={!!now}>Pause</Button><Button kind="danger" onClick={() => control('stop')}>Stop</Button></Row>}
                            <Button kind="main" to={over ? `/start/result/${id}` : '/'}>{over ? 'See the result' : 'Go to my workspace'}</Button>
                        </Row>
                    </Front>
                );
            }}
        </Load>
    );
}

export function Result() {
    const { id } = useParams();
    const { can } = useMe();
    const go = useNavigate();
    const q = useGet<Run>(`/agent/runs/${id}`);
    const { send, busy } = useSend<{ done: number; left: number }>();
    const [sure, setSure] = useState<Record<string, boolean>>({});
    const [working, setWorking] = useState(false);
    return (
        <Load q={q}>
            {(run) => {
                const doubts = run.doubts ?? [];
                const approve = async () => {
                    if ((await ask({ title: 'Approve everything?', text: 'Changes in your shop and messages to buyers have a high risk, so you read and approve each of them under Approvals. Listings and posts go out once the matching account is connected, at their planned time. Messages to buyers become tasks: you send those yourself.', action: 'Approve everything' })) === null) return;
                    setWorking(true);
                    try {
                        for (const d of doubts) if (d.questions.every((_, i) => sure[`${d.approval_id}-${i}`])) await api('POST', `/approvals/${d.approval_id}`, { approve: true, confirmed: true });
                    } catch (e) {
                        toast((e as Error).message, 'bad');
                    }
                    setWorking(false);
                    send({ path: '/approvals/all', body: { approve: true }, then: (r) => { toast(r.left ? `Approved. ${r.left} still need your answer under Approvals.` : 'Everything is approved'); go('/start/accounts'); } });
                };
                return (
                    <Front title={run.pending ? 'Everything is ready for you to check' : 'What the agent made'} lead="Open anything to change it, or approve it all at once." wide={760}>
                        {run.products === 0 && can('stores.manage') && <Note><p><b>Add your products next.</b> Then the agent can write their texts, and your posts can show them.</p><Row><Button kind="main" to="/products/new">Add products</Button></Row></Note>}
                        <Rows>
                            {run.steps.map((s) => (
                                <Line key={s.key} title={s.title} text={s.note ?? s.about}>
                                    {s.status !== 'done' && <Pill tone={s.status === 'failed' ? 'bad' : 'off'}>{s.status === 'failed' ? 'Did not work' : 'Left out'}</Pill>}
                                    {s.status === 'done' && s.link && <Button to={s.link} label={`Look at ${s.title}`}>Look</Button>}
                                </Line>
                            ))}
                        </Rows>
                        {doubts.length > 0 && (
                            <Card title={doubts.length === 1 ? 'One text needs your answer' : `${doubts.length} texts need your answer`} soft>
                                <Mut>Tick what is true. Anything you leave open stays under Approvals and is not published.</Mut>
                                {doubts.flatMap((d) => d.questions.map((x, i) => <Check key={`${d.approval_id}-${i}`} label={x.text} hint={d.title} value={sure[`${d.approval_id}-${i}`]} onValue={(v) => setSure({ ...sure, [`${d.approval_id}-${i}`]: v })} />))}
                            </Card>
                        )}
                        {!!run.pending && can('approvals.review') ? (
                            <><Button kind="main" big full busy={busy || working} onClick={() => void approve()}>Approve everything</Button><Mut>Listings and posts go out after you connect the matching account. Messages to buyers become tasks. You send those yourself.</Mut></>
                        ) : <Button kind="main" big full to="/start/accounts">Next: connect your accounts</Button>}
                        <Row>{!!run.pending && <Button to="/approvals">Decide one by one</Button>}<Button to="/start">Start again</Button></Row>
                    </Front>
                );
            }}
        </Load>
    );
}

type Connections = { sells: { key: string; name: string; done: boolean; live: boolean; link: string | null }[]; providers: Record<string, boolean>; stores: { platform: string; status: string }[]; channels: { provider: string; status: string }[]; waiting: Record<string, number> };

export function Accounts() {
    const { can } = useMe();
    const q = useGet<Connections>('/connect');
    return (
        <Front title="Last step: sign in to your accounts" lead={can('stores.manage') ? 'For your safety only you can do this. It takes about 2 minutes each, and you can skip any of them.' : 'An owner or admin does this step. You can go on without it.'} wide={640}>
            <Load q={q}>
                {(d) => {
                    const store = d.stores.some((s) => !['web', 'csv'].includes(s.platform) && s.status === 'connected');
                    const line = (title: string, to: string, on: boolean, idle: string, provider: string, what: string) => (
                        <Line key={title} title={title} text={d.waiting[provider] ? `${many(d.waiting[provider], what)} waiting` : idle}>
                            {on ? <Pill tone="ok">Connected</Pill> : provider !== 'store' && !d.providers[provider] ? <Pill>Not available yet</Pill> : !can('stores.manage') ? <Pill>An owner or admin connects it</Pill> : <Button to={to} kind={provider === 'store' ? 'main' : 'plain'}>Connect</Button>}
                        </Line>
                    );
                    const has = (p: string) => d.channels.some((c) => c.provider === p && c.status === 'connected');
                    return (
                        <Rows>
                            {d.sells.length ? d.sells.map((s) => <Line key={s.key} title={s.name} text={s.key === 'indiamart' && s.link ? 'So enquiries from buyers arrive by themselves' : s.live ? 'So your products and orders arrive by themselves' : s.link ? 'You upload a report' : 'Not available yet'}>{s.done ? <Pill tone="ok">Connected</Pill> : !s.link ? <Pill>Not available yet</Pill> : !can('stores.manage') ? <Pill>An owner or admin connects it</Pill> : <Button to={s.link} kind="main" label={`${s.live ? 'Connect' : 'Upload a report for'} ${s.name}`}>{s.live ? 'Connect' : 'Upload'}</Button>}</Line>) : line('Your store', '/connect', store, 'So approved listings can go live', 'store', 'listing')}
                            {line('Facebook Page', '/connect/meta', has('meta'), 'To publish approved posts', 'meta', 'post')}
                            {line('Pinterest', '/connect/pinterest', has('pinterest'), 'To publish approved Pins', 'pinterest', 'Pin')}
                            {line('Mailchimp', '/connect/mailchimp', has('mailchimp'), 'To send approved e-mails', 'mailchimp', 'e-mail')}
                            {line('Google', '/connect/google', has('google'), 'To see what works', 'google', '')}
                            {can('members.manage') && <Line title="Your team" text="Optional"><Button to="/start/team">Invite</Button></Line>}
                        </Rows>
                    );
                }}
            </Load>
            <Button kind="main" big full to="/">Go to my workspace</Button>
        </Front>
    );
}

export const ROLE_OPTIONS: [string, string][] = [['marketer', 'Marketer: writes content and runs automations'], ['admin', 'Admin: manages everything except deleting the workspace'], ['approver', 'Approver: reads and approves, changes nothing else'], ['analyst', 'Analyst: sees and exports results'], ['readonly', 'Read-only: can only look']];

export function InviteForm({ done }: { done?: () => void }) {
    const { send, busy, errors } = useSend<{ url: string }>();
    const f = useForm({ email: '', role: 'marketer' }, errors);
    const [link, setLink] = useState<{ url: string; email: string } | null>(null);
    if (link) return <><Note tone="ok">Invitation sent to {link.email}. You can also share this link yourself. It works for 7 days:<br /><span className="font-mono text-sm break-all">{link.url}</span></Note><Row><Button onClick={() => { setLink(null); f.setValues({ email: '', role: 'marketer' }); }}>Invite another</Button>{done && <Button kind="main" onClick={done}>Done</Button>}</Row></>;
    return (
        <form className="flex flex-col gap-4" onSubmit={f.submit((body) => send({ path: '/workspace/invitations', body, then: (r) => setLink({ url: r.url, email: body.email }) }))}>
            <Field label="E-mail" type="email" {...f.at('email')} required />
            <Select label="Role" {...f.at('role')} options={ROLE_OPTIONS} />
            <Row>{done && <Button onClick={done}>Back</Button>}<Button submit kind="main" busy={busy}>Send invitation</Button></Row>
        </form>
    );
}

export function Team() {
    const go = useNavigate();
    const { can } = useMe();
    if (!can('members.manage')) return <Navigate to="/" replace />;
    return <Front title="Who else works on this?" lead="Each person gets an e-mail with a link to join." wide={600}><InviteForm done={() => go('/start/accounts')} /></Front>;
}
