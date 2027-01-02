import { useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { useForm } from '../lib/form';
import { many, number, when } from '../lib/format';
import { Area, Bar, Bullets, Button, Card, Check, Dot, Field, Grid, Line, Load, Mut, Note, Page, Pill, Row, Rows, Select, Split, type Tone } from '../lib/ui';
import { useMe } from './me';
import { Status, useGoal } from './shared';
import { AgentTabs } from './Team';
import { PROVIDERS, type Run } from './types';

type State = {
    enabled: boolean; may_work_alone: boolean; rules: { work: Record<string, string>; limits: { price_change: number; margin: number; ads_up: number; posts_day: number; emails_week: number; stock_min: number; quiet_from: string | null; quiet_to: string | null }; mode: string; schedule: string; max_credits: number; sources: { shop: boolean; web: boolean; directory: boolean } }; next_at: string | null; credits: { used: number; left: number; plan: number };
    runs: Run[]; waiting: { status: string; action_type: string; needs: string | null; n: number }[];
};
const GOALS = ['More orders this month', 'Sell in a new country', 'Prepare a sale', 'Find shops that could stock my products'];
const link = (r: Run) => (r.kind === 'setup' ? (['done', 'stopped'].includes(r.status) ? `/start/result/${r.id}` : `/start/building/${r.id}`) : `/agent/plan/${r.id}`);

export function Agent() {
    const { can, workspace } = useMe();
    const q = useGet<State>('/agent', (d) => (d?.runs.some((r) => ['queued', 'running'].includes(r.status)) ? 4000 : false));
    const goal = useGoal();
    const [text, setText] = useState('');
    return (
        <Page title="AI Agent" lead="Your agent plans the work, runs a specialist for each step and asks you only when it matters." actions={<Button to="/agent/rules">What it may do</Button>}
            agent={!workspace.onboarded && goal.can ? { text: 'Start with one question: where is your shop? The agent prepares the rest.', action: 'Build everything for me', to: '/start' } : null}>
            <AgentTabs open={0} />
            <Load q={q}>
                {(d) => {
                    const sum = (f: (w: State['waiting'][number]) => boolean) => d.waiting.filter(f).reduce((n, w) => n + Number(w.n), 0);
                    const pending = sum((w) => w.status === 'pending');
                    const active = d.runs.filter((r) => ['queued', 'running', 'paused'].includes(r.status));
                    const past = d.runs.filter((r) => !active.includes(r));
                    const needs = [...new Set(d.waiting.filter((w) => w.status === 'waiting' && w.needs).map((w) => w.needs!))];
                    return (
                        <>
                            {!d.enabled && <Note tone="wait">The AI agent is switched off by your provider right now. You can still write texts one by one in the Marketing Studio.</Note>}
                            {goal.can && d.enabled && (
                                <Card title="Tell it what you want">
                                    <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); goal.ask(text); }}>
                                        <Area label="In your own words" rows={2} value={text} onValue={setText} placeholder="For example: get more gift shops in Germany to order" required />
                                        <Row><Button submit kind="main" busy={goal.busy} disabled={text.trim().length < 5}>Make a plan</Button>{GOALS.map((g) => <Button key={g} disabled={goal.busy} onClick={() => goal.ask(g)}>{g}</Button>)}</Row>
                                    </form>
                                    <Mut small>You see the plan before anything starts.</Mut>
                                </Card>
                            )}
                            <Split side={
                                <>
                                    <Card title="AI credits this month">
                                        <Bar label="Used by the agent" value={d.credits.used} max={d.rules.max_credits || d.credits.plan} />
                                        <Mut small>{number(d.credits.left)} of {number(d.credits.plan)} credits of your plan are left.</Mut>
                                    </Card>
                                    <Card title="How it works for you">
                                        <Bullets items={[
                                            { prepare: 'Prepares everything and asks before anything goes out', autopost: 'Works alone within your limits', suggest: 'Only suggests, until you ask for more' }[d.rules.mode],
                                            d.next_at ? `Looks for new work ${when(d.next_at)}` : 'Works only when you ask',
                                        ]} />
                                        <Button to="/agent/rules">Change this</Button>
                                    </Card>
                                </>
                            }>
                                {(pending > 0 || needs.length > 0) && (
                                    <Card title="It needs you for this">
                                        <Rows>
                                            {pending > 0 && <Line title={`${many(pending, 'thing')} to check`} text="Listings, posts and messages it prepared"><Button kind="main" to="/approvals">Check</Button></Line>}
                                            {needs.map((n) => <Line key={n} title={n === 'store' ? 'Connect your store' : `Connect ${PROVIDERS[n]}`} text={`${many(sum((w) => w.needs === n && w.status === 'waiting'), 'approved item')} waiting for it`}><Button to={n === 'store' ? '/connect' : `/connect/${n}`}>Connect</Button></Line>)}
                                        </Rows>
                                    </Card>
                                )}
                                {active.length > 0 && <Card title="Working on it now"><Rows>{active.map((r) => <Line key={r.id} title={r.title} text={r.steps.find((s) => s.status === 'now')?.title ?? 'Starts soon'}><Status of={r.status} /><Button to={link(r)}>See how far</Button></Line>)}</Rows></Card>}
                                <Card title="What it did">
                                    {past.length ? <Rows>{past.map((r) => <Line key={r.id} title={r.title} text={`${when(r.finished_at ?? r.created_at)}, ${r.steps.filter((s) => s.status === 'done').length} of ${r.steps.length} steps done`}><Status of={r.status} /><Button to={link(r)} label={`Open ${r.title}`}>Open</Button></Line>)}</Rows> : <Mut>Nothing yet.</Mut>}
                                    {workspace.onboarded && can('content.write') && <Button to="/start">Run the full setup again</Button>}
                                </Card>
                            </Split>
                        </>
                    );
                }}
            </Load>
        </Page>
    );
}

export function Rules() {
    const { can } = useMe();
    const q = useGet<State>('/agent');
    return <Load q={q}>{(d) => <RulesForm d={d} locked={!can('workspace.manage')} />}</Load>;
}

const WORK: [string, string, string, 1 | 2 | 3][] = [['research', 'Research, reports and tasks', 'Looks for words, shops and results', 1], ['drafts', 'Write drafts', 'Nobody outside sees them', 1], ['posts', 'Publish posts and Pins', 'On your Pages and boards', 2], ['emails', 'Send e-mails', 'To your e-mail audience', 3], ['listings', 'Change a listing in the shop', 'Title and texts', 3], ['prices', 'Change a price', 'In Shopify and WooCommerce', 3], ['ads', 'Switch off ads or change their budget', 'Spending more always waits for you', 3], ['crm', 'Send companies to HubSpot', 'Adds them or fills empty fields', 2], ['messages', 'Messages to companies', 'Only after your approval, or you send them yourself', 3]];
export const RISK: Record<number, [string, Tone]> = { 1: ['R1, low risk', 'ok'], 2: ['R2, medium risk', 'wait'], 3: ['R3, high risk', 'bad'] };

function RulesForm({ d, locked }: { d: State; locked: boolean }) {
    const { send, busy, errors } = useSend();
    const l = d.rules.limits;
    const f = useForm({ ...d.rules, max_credits: String(d.rules.max_credits), ...d.rules.sources, price_change: String(l.price_change), margin: String(l.margin), ads_up: String(l.ads_up), posts_day: String(l.posts_day), emails_week: String(l.emails_week), stock_min: String(l.stock_min), quiet_from: l.quiet_from ?? '', quiet_to: l.quiet_to ?? '' }, Object.fromEntries(Object.entries(errors).map(([k, v]) => [k.replace('limits.', ''), v])));
    const v = f.values;
    const mode = (key: string, label: string, hint: string) => <Check radio name="mode" label={<b>{label}</b>} hint={hint} value={v.mode === key} onValue={() => f.set('mode', key)} />;
    const alone = v.mode === 'autopost' && d.may_work_alone;
    return (
        <Page title="Rules and limits" lead="You decide what the AI may do. These rules count for the agent and for every automation." back={['AI Agent', '/agent']} actions={<Button to="/agent/stopped">What “Stop everything” does</Button>}>
            <AgentTabs open={2} />
            <form className="flex flex-col gap-5" onSubmit={f.submit((x) => send({ method: 'PUT', path: '/agent/rules', body: { mode: x.mode, schedule: x.schedule, max_credits: Number(x.max_credits), sources: { shop: x.shop, web: x.web, directory: x.directory }, work: x.work, limits: { price_change: Number(x.price_change), margin: Number(x.margin), ads_up: Number(x.ads_up), posts_day: Number(x.posts_day), emails_week: Number(x.emails_week), stock_min: Number(x.stock_min), quiet_from: x.quiet_from || null, quiet_to: x.quiet_to || null } }, say: 'Saved' }))}>
                <fieldset disabled={locked} className="contents">
                    <Card title="How much may the AI do?">
                        {mode('suggest', 'Help only', 'It writes when you ask. You do the rest.')}
                        {mode('prepare', 'Work together (recommended)', 'Safe work runs by itself. Everything customers see waits for you.')}
                        {(d.may_work_alone || v.mode === 'autopost') && mode('autopost', 'Work alone within limits', 'It also publishes and changes things, but only what is set to “Do it” and only inside the limits below.')}
                        {v.mode === 'autopost' && !d.may_work_alone && <Note tone="wait">Working alone is not part of your plan right now, so everything customers see still waits for you.</Note>}
                    </Card>
                    <Card title="Rules for each kind of work">
                        <Rows>
                            {WORK.map(([key, name, about, risk]) => (
                                <Line key={key} title={<>{name} <Pill tone={RISK[risk][1]}>{RISK[risk][0]}</Pill></>} text={about}>
                                    <div role="radiogroup" aria-label={name} className="border-line flex overflow-hidden rounded-lg border">
                                        {([['do', 'Do it'], ['ask', 'Ask me'], ['never', 'Never']] as const).filter(([k]) => k !== 'do' || risk === 1 || alone || v.work[key] === 'do').map(([k, label]) => (
                                            <label key={k} className={`has-focus-visible:ring-blue flex min-h-11 cursor-pointer items-center px-3.5 font-semibold has-focus-visible:ring-2 has-focus-visible:ring-inset ${v.work[key] === k ? 'bg-blue text-white' : 'bg-white'}`}>
                                                <input type="radio" className="sr-only" name={`work-${key}`} checked={v.work[key] === k} onChange={() => f.set('work', { ...v.work, [key]: k })} />{label}
                                            </label>
                                        ))}
                                    </div>
                                </Line>
                            ))}
                        </Rows>
                        {!alone && <Mut small>“Do it” for posts, e-mails, listings, prices and ads only counts when the AI may work alone.</Mut>}
                        <Note>Refunds, cancellations and deleting are never done by the AI. It never raises an ad budget or starts ads alone. This can’t be switched off.</Note>
                    </Card>
                    <Grid min={340}>
                        <Card title="Limits">
                            <Field label="Price change, at most (%)" type="number" min={0} max={100} step="any" {...f.at('price_change')} required />
                            <Field label="Lowest margin (%)" type="number" min={-100} max={90} step="any" {...f.at('margin')} hint="Only for products whose cost you entered" required />
                            <Field label="Raise of a daily ad budget, at most (%)" type="number" min={0} max={100} step="any" {...f.at('ads_up')} hint="At one time. Lowering is always possible" required />
                            <Field label="Posts a day" type="number" min={1} max={50} {...f.at('posts_day')} hint="More wait for the next day" required />
                            <Field label="E-mails a week to the same audience" type="number" min={1} max={14} {...f.at('emails_week')} required />
                            <Field label="No ads below this many pieces in stock" type="number" min={0} {...f.at('stock_min')} hint="0 means: only when it is sold out. Posts about such a product always ask you first" required />
                            <Field label="AI credits a month for the agent" type="number" min={0} {...f.at('max_credits')} hint={`Your plan has ${number(d.credits.plan)}.`} required />
                        </Card>
                        <div className="flex flex-col gap-5">
                            <Card title="Quiet hours">
                                <Grid min={120}><Field label="From" type="time" {...f.at('quiet_from')} /><Field label="To" type="time" {...f.at('quiet_to')} /></Grid>
                                <Mut small>Nothing is published or sent in this time. Leave both empty for no quiet hours.</Mut>
                            </Card>
                            <Card title="How often it works"><Select label="Look for new work" {...f.at('schedule')} options={[['weekly', 'Every Monday'], ['daily', 'Every day'], ['manual', 'Only when I ask']]} /></Card>
                            <Card title="Where it may look">
                                <Check label="My shop and connected accounts" value={v.shop} onValue={(x) => f.set('shop', x)} />
                                <Check label="Public web pages" value={v.web} onValue={(x) => f.set('web', x)} />
                                <Check label="The business directory" hint="Shops that could sell your products" value={v.directory} onValue={(x) => f.set('directory', x)} />
                            </Card>
                        </div>
                    </Grid>
                </fieldset>
                {locked ? <Mut>An owner or admin can change this.</Mut> : <Button submit kind="main" busy={busy}>Save</Button>}
            </form>
        </Page>
    );
}

/** The plan for a goal: first to read and start, then to follow. */
export function Plan() {
    const { id } = useParams();
    const go = useNavigate();
    const { can } = useMe();
    const q = useGet<Run>(`/agent/runs/${id}`, (r) => (r && ['queued', 'running', 'paused'].includes(r.status) ? 2500 : false));
    const { send, now, busy } = useSend();
    const [answer, setAnswer] = useState('');
    const control = (path: string) => send({ path: `/agent/runs/${id}/${path}` });
    return (
        <Load q={q}>
            {(run) => {
                const draft = run.status === 'draft';
                const over = ['done', 'stopped'].includes(run.status);
                return (
                    <Page title={run.title} back={['AI Agent', '/agent']} lead={draft ? `This is the plan the agent made${run.goal ? ` from “${run.goal}”` : ''}. Nothing has started yet.` : run.status === 'done' ? 'Finished. Look at what it made.' : run.status === 'stopped' ? 'Stopped. What it made so far is kept.' : 'You can leave this page. The work goes on.'}
                        actions={can('content.write') && !draft && !over && <>{run.status === 'paused' ? <Button busy={busy} onClick={() => control('resume')}>Go on</Button> : <Button busy={busy} onClick={() => control('pause')}>Pause</Button>}<Button kind="danger" onClick={() => void ask({ title: 'Stop this work?', text: 'What it made so far is kept.', action: 'Stop', danger: true }).then((a) => a !== null && control('stop'))}>Stop</Button></>}>
                        {run.resume_at && !over && <Note tone="wait">The AI takes a short break. It goes on by itself, {when(run.resume_at)}.</Note>}
                        {run.result && (
                            <Card title="The answer">
                                <p>{run.result.text}</p>
                                {run.result.measured.length > 0 && <><b>Measured</b><Bullets items={run.result.measured} /></>}
                                {run.result.possible.length > 0 && <><b>Happened at the same time, no proof</b><Bullets items={run.result.possible} /></>}
                                {run.result.not_known.length > 0 && <Mut small>Not known: {run.result.not_known.join(', ')}.</Mut>}
                                <Row><Button to="/problems/why">See all figures</Button></Row>
                            </Card>
                        )}
                        <ol className="border-line divide-line divide-y rounded-xl border bg-white px-4 md:px-5">
                            {run.steps.map((s, i) => (
                                <li key={i} className="flex gap-3 py-4.5 md:gap-4">
                                    <Dot n={i + 1} state={s.status === 'done' ? 'done' : s.status === 'failed' ? 'bad' : s.status === 'now' ? 'now' : 'todo'} />
                                    <div className="flex min-w-0 flex-1 flex-col gap-1.5">
                                        <h2 className="text-lg leading-snug font-bold">{s.title}</h2>
                                        {s.agent && <Mut small>{s.agent}</Mut>}
                                        <p>{s.about}</p>
                                        {s.status === 'now' && <span className="text-blue font-bold">Working on it…</span>}
                                        {s.note && <span className={s.status === 'failed' ? 'text-bad' : s.status === 'done' ? 'text-ok' : 'text-mut'}>{s.note}</span>}
                                        <Row>
                                            {s.status === 'done' && s.link && <Button to={s.link} label={`Look at ${s.title}`}>Look</Button>}
                                            {over && ['failed', 'skipped'].includes(s.status) && can('content.write') && <Button busy={now === `/agent/runs/${id}/steps/${i}/retry`} onClick={() => control(`steps/${i}/retry`)}>Try again</Button>}
                                            {s.status === 'skipped' && <Pill>Left out</Pill>}
                                        </Row>
                                    </div>
                                </li>
                            ))}
                        </ol>
                        {draft && can('content.write') && (
                            <Card>
                                {run.question && <Field label={run.question} value={answer} onValue={setAnswer} hint="You can leave this empty. The agent then does without it." />}
                                <Mut>Uses about {many(run.steps.length * 3, 'AI credit')}. Everything it makes comes to you for approval.</Mut>
                                <Row><Button kind="main" busy={busy} onClick={() => send({ path: `/agent/runs/${id}/begin`, body: { answer: answer || null } })}>Start</Button><Button onClick={() => go('/agent')}>Not now</Button></Row>
                            </Card>
                        )}
                        {!draft && !!run.pending && <Card title={`${many(run.pending, 'thing')} ready to check`}><Button kind="main" to="/approvals">Check now</Button></Card>}
                    </Page>
                );
            }}
        </Load>
    );
}
