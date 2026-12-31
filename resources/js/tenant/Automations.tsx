import { Fragment, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { useForm } from '../lib/form';
import { many, when } from '../lib/format';
import { Area, Button, Card, Field, Grid, How, Line, Load, Mut, Note, Page, Pager, Pill, Row, Rows, Select, Table, Tabs, type Paged } from '../lib/ui';
import { useMe } from './me';
import { NotForYou } from './NotForYou';
import { Status } from './shared';
import { TYPES } from './types';

type StepOf = { type: 'condition' | 'action' | 'delay'; field?: string; operator?: string; value?: string; minutes?: number | string; action?: string; text?: string; content_type?: string; due_in?: number | string | null };
type Tried = { with: string | null; steps: { outcome: 'done' | 'stopped' | 'failed'; message: string }[] };
type Config = { frequency: string; time: string; weekday?: number };
type Workflow = { id: number; name: string; trigger: string; trigger_config: Config | null; steps: StepOf[]; status: string; daily_limit: number; runs_count?: number; next_run_at: string | null };
type Draft = Pick<Workflow, 'name' | 'trigger' | 'trigger_config' | 'steps' | 'daily_limit'>;
type RunOf = { id: number; status: string; log: { name: string; outcome: string; message: string; at: string }[] | null; error: string | null; created_at: string; workflow: { id: number; name: string } | null };

const TABS: [string, string][] = [['Automations', '/automations'], ['Run history', '/automations/runs']];
const TRIGGERS: [string, string][] = [['product.created', 'A product is added'], ['product.updated', 'A product changes'], ['product.low_stock', 'Stock gets low'], ['order.created', 'An order arrives'], ['lead.status_changed', 'A lead changes status'], ['campaign.status_changed', 'A campaign changes status'], ['schedule', 'At a set time'], ['manual', 'When I start it']];
const ACTIONS: Record<string, [string, string]> = { draft_listing: ['Write a better listing', 'Uses 1 AI credit each time'], draft_content: ['Write a text', 'Uses 1 AI credit each time'], ask_approval: ['Ask for approval', 'For the text written before'], create_task: ['Create a task', 'It appears under Tasks'], notify: ['Show a notice', 'In the bell at the top'], create_report: ['Create the weekly report', 'Uses 1 AI credit each time'] };
const FIELDS: [string, string][] = [['score', 'Score'], ['stock', 'Stock'], ['price', 'Price'], ['title', 'Title'], ['total', 'Order total'], ['status', 'Status'], ['company', 'Company'], ['country', 'Country of the company']];
const OPS: [string, string][] = [['lt', 'is less than'], ['gt', 'is more than'], ['eq', 'is'], ['neq', 'is not'], ['contains', 'contains']];
const DAYS: [number, string][] = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'].map((d, i) => [i, d]);
const label = (list: [string, string][], key?: string) => list.find(([k]) => k === key)?.[1] ?? '';

function describe(w: Draft): string {
    const c = w.trigger_config;
    const start = w.trigger === 'schedule' && c ? `${c.frequency === 'weekly' ? `Every ${DAYS[c.weekday ?? 1][1]}` : 'Every day'} at ${c.time}` : label(TRIGGERS, w.trigger);
    const steps = w.steps.map((s) => (s.type === 'condition' ? `if ${label(FIELDS, s.field).toLowerCase()} ${label(OPS, s.operator)} ${s.value}` : s.type === 'delay' ? `wait ${s.minutes} minutes` : (ACTIONS[s.action!]?.[0] ?? '').toLowerCase()));
    return `${start}: ${steps.join(', then ')}`;
}

export function Automations() {
    const { can } = useMe();
    const edit = can('workflows.manage');
    const q = useGet<{ workflows: Workflow[]; templates: { key: string; name: string; about: string }[] }>('/automations');
    const { send, busy } = useSend();
    const [starting, setStarting] = useState<number | null>(null);
    const start = (w: Workflow, product_id?: number) => send({ path: `/automations/${w.id}/run`, body: { product_id }, say: 'Started', then: () => setStarting(null) });
    return (
        <Page title="Automations" lead="Routine work that happens by itself. Publishing still needs your approval." actions={edit && <Button to="/automations/new" kind="main">Build your own</Button>}>
            <How steps={['Turn on a ready-made one, or describe your own in one sentence.', 'It starts by itself when the event happens.', 'Anything it writes waits for you under Approvals.']} />
            <Tabs items={TABS} />
            <Load q={q}>
                {(d) => (
                    <>
                        <Card title="Yours">
                            {d.workflows.length ? (
                                <Rows>{d.workflows.map((w) => (
                                    <Fragment key={w.id}>
                                    <Line title={w.name} text={<>{describe(w)}{w.runs_count ? `. ${many(w.runs_count, 'run')}` : ''}</>}>
                                        <Pill tone={w.status === 'active' ? 'ok' : 'off'}>{w.status === 'active' ? 'On' : 'Paused'}</Pill>
                                        {edit && <>
                                            {w.trigger === 'manual' && w.status === 'active' && <Button disabled={busy} onClick={() => (usesProduct(w.steps) ? setStarting(starting === w.id ? null : w.id) : start(w))} label={`Start ${w.name}`}>Start</Button>}
                                            <Button to={`/automations/${w.id}`} label={`Edit ${w.name}`}>Edit</Button>
                                            <Button disabled={busy} onClick={() => send({ path: `/automations/${w.id}/status`, body: { status: w.status === 'active' ? 'paused' : 'active' }, say: w.status === 'active' ? 'Paused' : 'On' })}>{w.status === 'active' ? 'Pause' : 'Turn on'}</Button>
                                        </>}
                                    </Line>
                                    {starting === w.id && <li className="py-3"><PickProduct busy={busy} pick={(id) => start(w, id)} /></li>}
                                    </Fragment>
                                ))}</Rows>
                            ) : <Mut>None yet. Turn on one below.</Mut>}
                        </Card>
                        {edit && d.templates.length > 0 && <Card title="Ready to use"><Rows>{d.templates.map((t) => <Line key={t.key} title={t.name} text={t.about}><Button disabled={busy} onClick={() => send({ path: `/automations/templates/${t.key}`, say: `${t.name} is on` })} label={`Turn on ${t.name}`}>Turn on</Button></Line>)}</Rows></Card>}
                    </>
                )}
            </Load>
        </Page>
    );
}

const usesProduct = (steps: StepOf[]) => steps.some((s) => s.action === 'draft_listing' || /\{(title|stock|price|score)\}/.test(s.text ?? '') || ['title', 'stock', 'price', 'score'].includes(s.type === 'condition' ? (s.field ?? '') : ''));

/** An automation you start yourself does not know a product until you name one. */
function PickProduct({ pick, busy }: { pick: (id: number) => void; busy: boolean }) {
    const [words, setWords] = useState('');
    const q = useGet<{ page: Paged<{ id: number; title: string }> }>(`/products${search({ search: words.trim() })}`);
    return (
        <div className="border-line bg-ground flex flex-col gap-3 rounded-lg border p-4">
            <Field label="For which product?" value={words} onValue={setWords} placeholder="Search by name or SKU" autoFocus />
            <Load q={q}>{(d) => (d.page.data.length ? <Rows>{d.page.data.slice(0, 6).map((p) => <Line key={p.id} title={p.title}><Button disabled={busy} onClick={() => pick(p.id)} label={`Start with ${p.title}`}>Start</Button></Line>)}</Rows> : <Mut>No product has this name.</Mut>)}</Load>
        </div>
    );
}

const EMPTY: Draft = { name: '', trigger: 'product.created', trigger_config: null, steps: [{ type: 'action', action: 'draft_listing' }, { type: 'action', action: 'ask_approval' }], daily_limit: 50 };

export function Builder() {
    const { can } = useMe();
    const { id } = useParams();
    const q = useGet<Workflow>(id === 'new' ? null : `/automations/${id}`);
    const [draft, setDraft] = useState<{ n: number; d: Draft } | null>(null);
    if (id === 'new' && !can('workflows.manage')) return <NotForYou need="workflows.manage" />;
    if (id !== 'new') return <Load q={q}>{(w) => <BuilderForm key={w.id} start={w} id={w.id} status={w.status} />}</Load>;
    return <BuilderForm key={draft?.n ?? 0} start={draft?.d ?? EMPTY} built={!!draft} build={(d) => setDraft({ n: (draft?.n ?? 0) + 1, d })} />;
}

function BuilderForm({ start, id, status, build, built }: { start: Draft; id?: number; status?: string; build?: (d: Draft) => void; built?: boolean }) {
    const go = useNavigate();
    const { can } = useMe();
    const { send, busy, now, errors } = useSend();
    const f = useForm({ name: start.name, trigger: start.trigger, daily_limit: String(start.daily_limit), frequency: start.trigger_config?.frequency ?? 'weekly', time: start.trigger_config?.time ?? '09:00', weekday: String(start.trigger_config?.weekday ?? 1) }, errors);
    const [steps, setSteps] = useState<StepOf[]>(start.steps);
    const [sentence, setSentence] = useState('');
    const [tried, setTried] = useState<Tried | null>(null);
    const v = f.values;
    const change = (i: number, patch: Partial<StepOf>) => setSteps(steps.map((s, k) => (k === i ? { ...s, ...patch } : s)));
    const move = (i: number, by: number) => { const next = [...steps]; [next[i], next[i + by]] = [next[i + by], next[i]]; setSteps(next); };
    const save = (to: string) => send({ method: id ? 'PUT' : 'POST', path: id ? `/automations/${id}` : '/automations', body: { name: v.name, trigger: v.trigger, daily_limit: Number(v.daily_limit), status: to, steps, trigger_config: v.trigger === 'schedule' ? { frequency: v.frequency, time: v.time, weekday: Number(v.weekday) } : null }, say: to === 'active' ? 'Saved and turned on' : 'Saved as paused', then: () => go('/automations') });
    const remove = async () => { if ((await ask({ title: `Delete “${start.name}”?`, text: 'Its run history is deleted too.', action: 'Delete', danger: true })) !== null) send({ method: 'DELETE', path: `/automations/${id}`, then: () => go('/automations') }); };
    const stepError = Object.entries(errors).find(([k]) => k.startsWith('steps'))?.[1];
    if (!can('workflows.manage')) return <Note tone="wait">Your role can look at automations, but not change them.</Note>;
    return (
        <Page title={id ? start.name : 'Build an automation'} lead="Read it from top to bottom, like a sentence." back={['Automations', '/automations']} actions={id && <Button kind="danger" onClick={() => void remove()}>Delete</Button>}>
            {build && (
                <Card title="Say it in your own words">
                    <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); send({ path: '/automations/draft', body: { sentence }, then: build }); }}>
                        <Area label="What should happen?" rows={2} value={sentence} onValue={setSentence} error={errors.sentence} placeholder="When a new product comes in, improve its text and ask me" required />
                        <Button submit kind="main" busy={now === '/automations/draft'}>Build it for me</Button>
                    </form>
                    {built && <Note tone="ok">Built from your sentence. Check the steps below, then turn it on.</Note>}
                </Card>
            )}
            <form className="flex flex-col gap-5" onSubmit={(e) => { e.preventDefault(); save('active'); }}>
                <Card><Field label="Name" {...f.at('name')} required /></Card>
                <Card title="When this happens">
                    <Select label="Start" {...f.at('trigger')} options={TRIGGERS} />
                    {v.trigger === 'schedule' && <Grid min={160}><Select label="How often" {...f.at('frequency')} options={[['daily', 'Every day'], ['weekly', 'Every week']]} />{v.frequency === 'weekly' && <Select label="Day" {...f.at('weekday')} options={DAYS} />}<Field label="Time" type="time" {...f.at('time')} required /></Grid>}
                </Card>
                {steps.map((s, i) => (
                    <Card key={i} title={s.type === 'condition' ? 'Only if' : s.type === 'delay' ? 'Wait' : 'Do this'} action={<Row>{i > 0 && <Button onClick={() => move(i, -1)} label="Move up">↑</Button>}{i < steps.length - 1 && <Button onClick={() => move(i, 1)} label="Move down">↓</Button>}{steps.length > 1 && <Button kind="danger" onClick={() => setSteps(steps.filter((_, k) => k !== i))}>Remove</Button>}</Row>}>
                        {s.type === 'condition' && <Grid min={170}><Select label="Field" value={s.field} onValue={(x) => change(i, { field: x })} options={FIELDS} /><Select label="Test" value={s.operator} onValue={(x) => change(i, { operator: x })} options={OPS} /><Field label="Value" value={s.value} onValue={(x) => change(i, { value: x })} required /></Grid>}
                        {s.type === 'delay' && <Field label="Minutes" type="number" min={1} max={43200} value={s.minutes} onValue={(x) => change(i, { minutes: x })} hint="1,440 minutes are one day" required />}
                        {s.type === 'action' && (
                            <>
                                <Select label="Action" value={s.action} onValue={(x) => change(i, { action: x })} options={Object.entries(ACTIONS).map(([k, [t]]) => [k, t])} hint={ACTIONS[s.action!]?.[1]} />
                                {s.action === 'draft_content' && <Select label="Kind of text" value={s.content_type ?? 'social_caption'} onValue={(x) => change(i, { content_type: x })} options={Object.entries(TYPES).filter(([k]) => !['listing', 'outreach'].includes(k))} />}
                                {['create_task', 'notify', 'draft_content'].includes(s.action!) && <Field label={s.action === 'draft_content' ? 'What is it about?' : 'Text'} value={s.text} onValue={(x) => change(i, { text: x })} hint="You can use {title}, {stock}, {price}, {total}, {company}, {country} and {status}" />}
                                {s.action === 'create_task' && <Field label="Due after how many days? (optional)" type="number" min={0} max={365} value={s.due_in} onValue={(x) => change(i, { due_in: x === '' ? null : x })} hint="0 is the same day" />}
                            </>
                        )}
                    </Card>
                ))}
                {stepError && <Note tone="bad">{stepError}</Note>}
                {tried && (
                    <Card title="Test result" action={<Button onClick={() => setTried(null)}>Close</Button>}>
                        <Mut>{tried.with ? `Tried with: ${tried.with}. ` : 'There is nothing to try it with yet, so some steps cannot work. '}Nothing was written or sent.</Mut>
                        <Rows>{tried.steps.map((r, i) => <Line key={i} title={`Step ${i + 1}`} text={r.message}><Pill tone={{ done: 'ok', stopped: 'off', failed: 'bad' }[r.outcome] as 'ok' | 'off' | 'bad'}>{{ done: 'Works', stopped: 'Stops here', failed: 'Would fail' }[r.outcome]}</Pill></Line>)}</Rows>
                    </Card>
                )}
                <Row><Button onClick={() => setSteps([...steps, { type: 'action', action: 'create_task', text: '' }])}>Add an action</Button><Button onClick={() => setSteps([...steps, { type: 'condition', field: 'score', operator: 'lt', value: '' }])}>Add a condition</Button><Button onClick={() => setSteps([...steps, { type: 'delay', minutes: 60 }])}>Add a wait</Button></Row>
                <Card title="Safety limit"><Field label="At most this many runs a day" type="number" min={1} max={500} {...f.at('daily_limit')} required /></Card>
                <Row><Button submit kind="main" busy={busy && now !== '/automations/draft' && now !== '/automations/test'}>{status === 'active' ? 'Save' : 'Save and turn on'}</Button>{status !== 'active' && <Button disabled={busy} onClick={() => save('paused')}>Save as paused</Button>}<Button busy={now === '/automations/test'} onClick={() => send({ path: '/automations/test', body: { trigger: v.trigger, steps }, then: setTried })}>Test it</Button></Row>
            </form>
        </Page>
    );
}

export function Runs() {
    const { can } = useMe();
    const [page, setPage] = useState(1);
    const q = useGet<Paged<RunOf>>(`/automations/runs?page=${page}`);
    const { send, busy } = useSend();
    const words: Record<string, string> = { condition: 'Checked', delay: 'Waited' };
    return (
        <Page title="Run history" lead="Every run, step by step. A failed run goes on from the step that failed.">
            <Tabs items={TABS} />
            <Load q={q}>
                {(d) => (
                    <>
                        {d.data.filter((r) => r.status === 'failed').map((r) => (
                            <Card key={r.id} title={`${r.workflow?.name}, ${when(r.created_at)}`} action={<Pill tone="bad">Stopped</Pill>}>
                                <Rows>{(r.log ?? []).map((l, i) => <Line key={i} title={ACTIONS[l.name]?.[0] ?? words[l.name] ?? l.name} text={l.message}><Pill tone={l.outcome === 'failed' ? 'bad' : 'ok'}>{l.outcome === 'failed' ? 'Failed' : 'Done'}</Pill></Line>)}</Rows>
                                {can('workflows.manage') && <Button kind="main" busy={busy} onClick={() => send({ path: `/automations/runs/${r.id}/retry`, say: 'Trying again' })}>Try again</Button>}
                            </Card>
                        ))}
                        <Card title="All runs">
                            <Table head={['Started', 'Automation', 'What happened', 'Result']} empty="No runs yet. They appear when an automation starts." rows={d.data.map((r) => [when(r.created_at), r.workflow?.name, r.error ?? r.log?.at(-1)?.message ?? 'Not started yet', r.log?.some((l) => l.outcome === 'stopped') ? <Pill>Nothing to do</Pill> : <Status of={r.status === 'waiting' ? 'queued' : r.status} />])} />
                            <Pager page={d} go={setPage} />
                        </Card>
                    </>
                )}
            </Load>
        </Page>
    );
}
