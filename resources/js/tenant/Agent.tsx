import { useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { useForm } from '../lib/form';
import { many, number, when } from '../lib/format';
import { Area, Bar, Bullets, Button, Card, Check, Dot, Field, Grid, Line, Load, Mut, Note, Page, Pill, Row, Rows, Select, Split } from '../lib/ui';
import { useMe } from './me';
import { Status, useGoal } from './shared';
import { PROVIDERS, type Run } from './types';

type State = {
    enabled: boolean; rules: { mode: string; schedule: string; max_credits: number; sources: { shop: boolean; web: boolean; directory: boolean } }; next_at: string | null; credits: { used: number; left: number; plan: number };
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
                                            { prepare: 'Prepares everything and asks before anything goes out', autopost: 'Also publishes posts by itself, at most one a day', suggest: 'Only suggests, until you ask for more' }[d.rules.mode],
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

function RulesForm({ d, locked }: { d: State; locked: boolean }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ ...d.rules, max_credits: String(d.rules.max_credits), ...d.rules.sources }, errors);
    const v = f.values;
    const mode = (key: string, label: string, hint: string) => <Check radio name="mode" label={<b>{label}</b>} hint={hint} value={v.mode === key} onValue={() => f.set('mode', key)} />;
    return (
        <Page title="What the agent may do" lead="Set this once. You can change it at any time." back={['AI Agent', '/agent']}>
            <form className="flex flex-col gap-5" onSubmit={f.submit((x) => send({ method: 'PUT', path: '/agent/rules', body: { mode: x.mode, schedule: x.schedule, max_credits: Number(x.max_credits), sources: { shop: x.shop, web: x.web, directory: x.directory } }, say: 'Saved' }))}>
                <fieldset disabled={locked} className="contents">
                    <Card title="How much should it do alone?">
                        {mode('prepare', 'Prepare everything, ask before anything goes out', 'Recommended')}
                        {mode('autopost', 'Also publish posts by itself', 'Only to the Page and board you chose, in your brand voice, at most one a day')}
                        {mode('suggest', 'Only suggest', 'It makes no drafts until you ask')}
                    </Card>
                    <Card title="Always needs you">
                        <Bullets items={['Changing a product in your store', 'Sending e-mail to your audience or a message to a buyer', 'Prices, discounts, refunds and order promises', 'Anything that spends ad money']} />
                        <Mut>These rules cannot be switched off.</Mut>
                    </Card>
                    <Grid min={340}>
                        <Card title="How often it works">
                            <Select label="Look for new work" {...f.at('schedule')} options={[['weekly', 'Every Monday'], ['daily', 'Every day'], ['manual', 'Only when I ask']]} />
                            <Field label="Use at most this many AI credits a month" type="number" min={0} {...f.at('max_credits')} hint={`Your plan has ${number(d.credits.plan)}.`} required />
                        </Card>
                        <Card title="Where it may look">
                            <Check label="My shop and connected accounts" value={v.shop} onValue={(x) => f.set('shop', x)} />
                            <Check label="Public web pages" value={v.web} onValue={(x) => f.set('web', x)} />
                            <Check label="The business directory" hint="Shops that could sell your products" value={v.directory} onValue={(x) => f.set('directory', x)} />
                        </Card>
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
                        <ol className="border-line divide-line divide-y rounded-xl border bg-white px-4 md:px-5">
                            {run.steps.map((s, i) => (
                                <li key={i} className="flex gap-3 py-4.5 md:gap-4">
                                    <Dot n={i + 1} state={s.status === 'done' ? 'done' : s.status === 'failed' ? 'bad' : s.status === 'now' ? 'now' : 'todo'} />
                                    <div className="flex min-w-0 flex-1 flex-col gap-1.5">
                                        <h2 className="text-lg leading-snug font-bold">{s.title}</h2>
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
