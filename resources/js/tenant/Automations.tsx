import { Fragment, useState, type ReactNode } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { useForm } from '../lib/form';
import { many, number, when } from '../lib/format';
import { Area, Bullets, Button, Card, Code, CopyLine, Field, Grid, How, Line, Load, More, Mut, Note, Page, Pager, Pill, Row, Rows, Select, Split, Table, Tabs, type Paged } from '../lib/ui';
import { useMe } from './me';
import { NotForYou } from './NotForYou';
import { PickProduct, Status } from './shared';
import { CREDITS, TYPES } from './types';

type StepOf = { type: 'condition' | 'question' | 'action' | 'delay'; yes?: StepOf[]; no?: StepOf[]; field?: string; operator?: string; value?: string; minutes?: number | string; action?: string; text?: string; content_type?: string; due_in?: number | string | null };
type Tried = { with: string | null; steps: { path: string; outcome: 'done' | 'stopped' | 'failed' | 'yes' | 'no'; message: string }[] };
type Config = { frequency?: string; time?: string; weekday?: number; below?: number; percent?: number };
type Workflow = { id: number; name: string; trigger: string; trigger_config: Config | null; steps: StepOf[]; status: string; daily_limit: number; runs_count?: number; next_run_at: string | null };
/** What it brought in the last 30 days. */
type Month = { ran: number; worked: number; asked: number; no: number; minutes: number; why: string[]; better: boolean };
type Draft = Pick<Workflow, 'name' | 'trigger' | 'trigger_config' | 'steps' | 'daily_limit'>;
type Full = Workflow & { version: number; draft: Draft | null; address: string | null; versions: { number: number; created_at: string; by: string | null; in_use: boolean }[] };
type RunOf = { id: number; status: string; log: { name: string; outcome: string; message: string; at: string }[] | null; error: string | null; created_at: string; workflow: { id: number; name: string } | null };

const TABS: [string, string][] = [['Automations', '/automations'], ['Run history', '/automations/runs']];
const TRIGGERS: [string, string][] = [['product.created', 'A product is added'], ['product.updated', 'A product changes'], ['product.low_stock', 'Stock gets low'], ['order.created', 'An order arrives'], ['sales.dropped', 'Sales drop'], ['lead.replied', 'A lead replies'], ['lead.status_changed', 'A lead changes status'], ['campaign.ended', 'A campaign ends'], ['campaign.status_changed', 'A campaign changes status'], ['schedule', 'At a set time'], ['hook', 'Another system calls'], ['manual', 'When I start it']];
const ACTIONS: Record<string, [string, string]> = { draft_listing: ['Write a better listing', 'Uses 1 AI credit each time'], draft_content: ['Write a text', 'Uses AI credits each time'], ask_approval: ['Ask for approval', 'For the text written before'], create_task: ['Create a task', 'It appears under Tasks'], notify: ['Show a notice', 'In the bell at the top'], pause_posts: ['Pause posts about it', 'Asks you first, every time'], update_crm: ['Send to HubSpot', 'For a company. Asks you first, unless your rules allow it'], create_report: ['Create the weekly report', 'Uses 1 AI credit each time'], start_research: ['Research a question', 'Uses 1 AI credit each time. The answer is in the Research Lab'], add_tag: ['Add a tag', 'To the company or the product, so you find it again'] };
const FIELDS: [string, string][] = [['score', 'Score'], ['stock', 'Stock'], ['price', 'Price'], ['title', 'Title'], ['total', 'Order total'], ['status', 'Status'], ['company', 'Company'], ['country', 'Country'], ['category', 'Product category'], ['tag', 'Tag'], ['group', 'Customer group'], ['consent', 'Agreed to e-mails'], ['weekday', 'Day of the week'], ['hour', 'Hour of the day'], ['sold_30', 'Sold in 30 days'], ['margin', 'Margin in percent'], ['change', 'Drop in percent']];
const OPS: [string, string][] = [['lt', 'is less than'], ['gt', 'is more than'], ['eq', 'is'], ['neq', 'is not'], ['contains', 'contains']];
const DAYS: [number, string][] = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'].map((d, i) => [i, d]);
/** Questions with fixed answers get a list instead of a free field. */
const ANSWERS: Record<string, [string, string][]> = { group: [['new', 'New, first order'], ['best', 'Best, at least 3 orders'], ['back', 'Back after 6 months'], ['other', 'Somebody else']], consent: [['yes', 'Yes'], ['no', 'No']], weekday: DAYS.map(([, d]) => [d, d]) };
const HINTS: Record<string, string> = { tag: 'The tags you put on a company or a product. “Is” fits when it has this tag.', category: 'The category in your shop. “Contains” fits best, because a product can be in several.', group: 'Only for orders, and only when your shop tells us who ordered.', consent: 'Only for orders. Looks at your customer list.', hour: 'From 0 to 23 in your own time zone. For working hours, use two steps: more than 8, and less than 18.', weekday: 'In your own time zone.', country: 'Orders use two letters, such as IN or DE. Companies use the full name.' };
const label = (list: [string, string][], key?: string) => list.find(([k]) => k === key)?.[1] ?? '';

const asks = (s: StepOf) => `${label(FIELDS, s.field)} ${label(OPS, s.operator)} ${label(ANSWERS[s.field ?? ''] ?? [], s.value) || s.value || '…'}`;
const wait = (m: number) => (m >= 1440 && m % 1440 === 0 ? many(m / 1440, 'day') : m >= 60 && m % 60 === 0 ? many(m / 60, 'hour') : many(m, 'minute'));
function starts(trigger: string, c: Config | null): string {
    if (trigger === 'schedule' && c) return `${c.frequency === 'weekly' ? `Every ${DAYS[c.weekday ?? 1][1]}` : 'Every day'} at ${c.time}`;
    if (trigger === 'product.low_stock' && c?.below) return `Stock falls below ${number(c.below)}`;
    if (trigger === 'sales.dropped') return `Sales drop by ${c?.percent ?? 20}% or more`;
    return label(TRIGGERS, trigger);
}
function says(s: StepOf): string {
    if (s.type === 'condition' || s.type === 'question') return asks(s);
    if (s.type === 'delay') return `Wait ${wait(Number(s.minutes) || 0)}`;
    const text = s.action === 'draft_content' ? `Write: ${TYPES[s.content_type ?? 'social_caption']}` : (ACTIONS[s.action!]?.[0] ?? '');
    return s.text ? `${text}: ${s.text}` : text;
}
const describe = (w: Draft) => `${starts(w.trigger, w.trigger_config)}: ${w.steps.map((s) => (s.type === 'condition' ? `only if ${says(s).toLowerCase()}` : s.type === 'question' ? `ask “${asks(s)}?”` : says(s).toLowerCase())).join(', then ')}`;

export function Automations() {
    const { can } = useMe();
    const edit = can('workflows.manage');
    const q = useGet<{ days: number; workflows: (Workflow & { month: Month | null; draft: Draft | null })[]; templates: { key: string; name: string; about: string }[] }>('/automations');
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
                                    <Line title={w.name} text={<>{describe(w)}{w.runs_count ? `. ${many(w.runs_count, 'run')}` : ''}{w.month && <span className="block">{month(w.month)}</span>}</>}>
                                        <Pill tone={w.status === 'active' ? 'ok' : 'off'}>{w.status === 'active' ? 'On' : 'Paused'}</Pill>
                                        {edit && <>
                                            {w.trigger === 'manual' && w.status === 'active' && <Button disabled={busy} onClick={() => (usesProduct(w.steps) ? setStarting(starting === w.id ? null : w.id) : start(w))} label={`Start ${w.name}`}>Start</Button>}
                                            <Button to={`/automations/${w.id}`} label={`Edit ${w.name}`}>Edit</Button>
                                            <Button disabled={busy} onClick={() => send({ path: `/automations/${w.id}/status`, body: { status: w.status === 'active' ? 'paused' : 'active' }, say: w.status === 'active' ? 'Paused' : 'On' })}>{w.status === 'active' ? 'Pause' : 'Turn on'}</Button>
                                        </>}
                                    </Line>
                                    {((w.month?.better) || w.draft) && <Learned w={w} m={w.month} edit={edit} />}
                                    {starting === w.id && <li className="py-3"><PickProduct busy={busy} pick={(p) => start(w, p.id)} /></li>}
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

const month = (m: Month) => [`In 30 days: ran ${many(m.ran, 'time')}`, `${number(m.worked)} worked`, m.asked > 0 && `you said no ${m.no} of ${many(m.asked, 'time')}`, m.minutes > 0 && `saved you about ${m.minutes >= 90 ? many(Math.round(m.minutes / 60), 'hour') : many(m.minutes, 'minute')}`].filter(Boolean).join(', ');

function Learned({ w, m, edit }: { w: Workflow & { draft: Draft | null }; m: Month | null; edit: boolean }) {
    const { send, busy } = useSend();
    return (
        <li className="flex flex-col gap-2.5 py-3.5">
            {m?.better && (
                <Note tone="wait">
                    <div className="flex flex-col gap-2.5">
                        <b>An idea for “{w.name}”</b>
                        <span>You said no {m.no} of {many(m.asked, 'time')}. Your reasons:</span>
                        <Bullets items={m.why.slice(0, 3)} />
                        {edit && <Row><Button kind="main" busy={busy} label={`Make a better version of ${w.name}`} onClick={() => send({ path: `/automations/${w.id}/better`, say: 'The new version waits as a draft' })}>Make a better version, 1 credit</Button></Row>}
                        <span className="text-sm">Only the words for the writer change. What it may do, its limits and who approves stay the same.</span>
                    </div>
                </Note>
            )}
            {w.draft && <Row><Pill tone="wait">A new version waits</Pill>{edit && <Link className="link" to={`/automations/${w.id}`}>Look at it</Link>}</Row>}
        </li>
    );
}

const usesProduct = (steps: StepOf[]): boolean => steps.some((s) => ['draft_listing', 'pause_posts', 'add_tag'].includes(s.action ?? '') || /\{(title|stock|price|score)\}/.test(s.text ?? '') || (['condition', 'question'].includes(s.type) && ['title', 'stock', 'price', 'score', 'sold_30', 'margin', 'category'].includes(s.field ?? '')) || usesProduct([...(s.yes ?? []), ...(s.no ?? [])]));

const EMPTY: Draft = { name: '', trigger: 'product.created', trigger_config: null, steps: [{ type: 'action', action: 'draft_listing' }, { type: 'action', action: 'ask_approval' }], daily_limit: 50 };

export function Builder() {
    const { can } = useMe();
    const { id } = useParams();
    const q = useGet<Full>(id === 'new' ? null : `/automations/${id}`);
    const [draft, setDraft] = useState<{ n: number; d: Draft } | null>(null);
    if (id === 'new' && !can('workflows.manage')) return <NotForYou need="workflows.manage" />;
    if (id !== 'new') return <Load q={q}>{(w) => <BuilderForm key={`${w.id}-${w.version}-${JSON.stringify(w.draft)}`} start={w.draft ?? w} live={w} />}</Load>;
    return <BuilderForm key={draft?.n ?? 0} start={draft?.d ?? EMPTY} built={!!draft} build={(d) => setDraft({ n: (draft?.n ?? 0) + 1, d })} />;
}

/* A step is named by its place: "0", or "0.yes.1" for the second step behind the answer yes. The server names them the same way. */
type Change = (list: StepOf[], i: number) => StepOf[];
function edit(list: StepOf[], path: string, change: Change): StepOf[] {
    const [i, side, ...rest] = path.split('.');
    return side ? list.map((s, k) => (k === Number(i) ? { ...s, [side]: edit(s[side as 'yes' | 'no'] ?? [], rest.join('.'), change) } : s)) : change(list, Number(i));
}
const NEW: [string, string, StepOf][] = [['Action', 'Something is done', { type: 'action', action: 'create_task', text: '' }], ['Question', 'Two ways to go on', { type: 'question', field: 'stock', operator: 'lt', value: '', yes: [], no: [] }], ['Wait', 'Minutes, hours or days', { type: 'delay', minutes: 1440 }], ['Only if', 'Otherwise it ends here', { type: 'condition', field: 'score', operator: 'lt', value: '' }]];
const DEEPEST = 3;
const KIND: Record<string, string> = { question: 'Question', condition: 'Only if', delay: 'Wait', action: 'Do' };

type Flow = { open: string | null; setOpen: (p: string | null) => void; change: (path: string, c: Change) => void; tried: Record<string, Tried['steps'][number]> | null; locked: boolean };

function Box({ kind, text, path, flow, children }: { kind: string; text: string; path: string; flow: Flow; children: ReactNode }) {
    const open = flow.open === path;
    const t = flow.tried?.[path];
    const edge = t ? (t.outcome === 'failed' ? 'border-bad' : t.outcome === 'stopped' ? 'border-wait' : 'border-ok') : open ? 'border-blue' : 'border-line';
    return (
        <div className={`rounded-xl border-2 bg-white ${edge} ${flow.tried && !t && path !== 'start' ? 'opacity-60' : ''}`}>
            <button type="button" aria-expanded={open} onClick={() => flow.setOpen(open ? null : path)} className="flex min-h-14 w-full items-center justify-between gap-3 px-4 py-3 text-left">
                <span className="min-w-0"><span className="text-mut block text-sm">{kind}</span><span className="font-semibold break-words">{text}</span></span>
                <span className="text-blue flex-none text-sm font-semibold">{open ? 'Close' : flow.locked ? 'Look' : 'Change'}</span>
            </button>
            {t && <p className={`px-4 pb-3 text-sm ${t.outcome === 'failed' ? 'text-bad' : t.outcome === 'stopped' ? 'text-wait' : 'text-ok'}`}>{t.message}</p>}
            {open && <fieldset disabled={flow.locked} className="border-line flex flex-col gap-3.5 border-t p-4">{children}</fieldset>}
        </div>
    );
}

const Down = () => <div aria-hidden className="bg-edge mx-auto h-5 w-0.5" />;

function Steps({ list, before, depth, flow }: { list: StepOf[]; before: string; depth: number; flow: Flow }) {
    const [adding, setAdding] = useState(false);
    const add = (s: StepOf) => {
        const at = `${before}${list.length}`;
        flow.change(at, (l) => [...l, structuredClone(s)]);
        flow.setOpen(at);
        setAdding(false);
    };
    return (
        <div className="flex flex-col">
            {list.map((s, i) => (
                <div key={i} className="flex flex-col"><Down /><StepBox s={s} i={i} last={i === list.length - 1} path={`${before}${i}`} depth={depth} flow={flow} /></div>
            ))}
            {!flow.locked && (
                <>
                    <Down />
                    {adding ? (
                        <div className="border-line flex flex-col gap-2 rounded-xl border bg-white p-4">
                            <Row between><b>What comes next?</b><Button onClick={() => setAdding(false)}>Cancel</Button></Row>
                            {NEW.filter(([, , s]) => s.type !== 'question' || depth < DEEPEST).map(([name, about, s]) => <button key={name} type="button" onClick={() => add(s)} className="border-line hover:bg-ground rounded-lg border px-3.5 py-2.5 text-left"><b>{name}</b><span className="text-mut block text-sm">{about}</span></button>)}
                        </div>
                    ) : <div className="flex justify-center"><Button onClick={() => setAdding(true)}>{list.at(-1)?.type === 'question' ? 'Add a step after both answers' : 'Add a step'}</Button></div>}
                </>
            )}
            {flow.locked && !list.length && <><Down /><p className="text-mut text-center text-sm">Nothing happens here</p></>}
        </div>
    );
}

function StepBox({ s, i, last, path, depth, flow }: { s: StepOf; i: number; last: boolean; path: string; depth: number; flow: Flow }) {
    const { has } = useMe();
    const set = (patch: Partial<StepOf>) => flow.change(path, (l, k) => l.map((x, n) => (n === k ? { ...x, ...patch } : x)));
    const move = (by: number) => { flow.change(path, (l, k) => { const next = [...l]; [next[k], next[k + by]] = [next[k + by], next[k]]; return next; }); flow.setOpen(path.replace(/\d+$/, String(i + by))); };
    const inner = (s.yes?.length ?? 0) + (s.no?.length ?? 0);
    const remove = async () => {
        if (inner && (await ask({ title: 'Remove this question?', text: `The ${many(inner, 'step')} behind its answers are removed too.`, action: 'Remove', danger: true })) === null) return;
        flow.change(path, (l, k) => l.filter((_, n) => n !== k));
        flow.setOpen(null);
    };
    const asksMe = s.action === 'ask_approval' || s.action === 'pause_posts';
    return (
        <>
            <Box kind={asksMe ? 'Asks you' : KIND[s.type]} text={says(s) + (s.type === 'question' ? '?' : '')} path={path} flow={flow}>
                {(s.type === 'condition' || s.type === 'question') && <Grid min={150}><Select label="Look at" value={s.field} onValue={(x) => set({ field: x, ...(ANSWERS[x] ? { operator: 'eq', value: ANSWERS[x][0][0] } : ANSWERS[s.field ?? ''] ? { value: '' } : {}), ...(x === 'category' ? { operator: 'contains' } : {}) })} options={FIELDS} /><Select label="Is it" value={s.operator} onValue={(x) => set({ operator: x })} options={ANSWERS[s.field ?? ''] ? OPS.filter(([k]) => k === 'eq' || k === 'neq') : OPS} />{ANSWERS[s.field ?? ''] ? <Select label="Value" value={s.value} onValue={(x) => set({ value: x })} options={ANSWERS[s.field!]} /> : <Field label="Value" value={s.value} onValue={(x) => set({ value: x })} />}</Grid>}
                {HINTS[s.field ?? ''] && s.type !== 'action' && <Mut small>{HINTS[s.field!]}</Mut>}
                {s.field === 'margin' && <Mut small>Needs your costs under Products, Check your prices. The margin is never sent to an AI.</Mut>}
                {s.type === 'delay' && <Field label="Minutes" type="number" min={1} max={43200} value={s.minutes} onValue={(x) => set({ minutes: x })} hint="60 minutes are one hour, 1,440 are one day" />}
                {s.type === 'action' && (
                    <>
                        <Select label="Action" value={s.action} onValue={(x) => set({ action: x })} options={Object.entries(ACTIONS).map(([k, [t]]) => [k, t])} hint={ACTIONS[s.action!]?.[1]} />
                        {s.action === 'draft_content' && <Select label="Kind of text" value={s.content_type ?? 'social_caption'} onValue={(x) => set({ content_type: x })} options={Object.entries(TYPES).filter(([k]) => !['listing', 'translated_listing', 'market_listing', 'outreach'].includes(k) && (has('long') || !CREDITS[k] || s.content_type === k)).map(([k, t]) => [k, `${t}, ${many(CREDITS[k] ?? 1, 'credit')}`])} />}
                        {['create_task', 'notify', 'draft_listing', 'draft_content', 'start_research', 'add_tag'].includes(s.action!) && <Field label={({ draft_listing: 'What should the writer look out for? (optional)', draft_content: 'What is it about?', start_research: 'What should be found out?', add_tag: 'Tag' } as Record<string, string>)[s.action!] ?? 'Text'} value={s.text} onValue={(x) => set({ text: x })} hint="You can use {title}, {stock}, {price}, {total}, {company}, {country}, {change} and {status}" />}
                        {s.action === 'create_task' && <Field label="Due after how many days? (optional)" type="number" min={0} max={365} value={s.due_in} onValue={(x) => set({ due_in: x === '' ? null : x })} hint="0 is the same day" />}
                    </>
                )}
                {!flow.locked && <Row>{i > 0 && <Button onClick={() => move(-1)}>Move up</Button>}{!last && <Button onClick={() => move(1)}>Move down</Button>}<Button kind="danger" onClick={() => void remove()}>Remove</Button></Row>}
            </Box>
            {s.type === 'question' && (
                <div className={`mt-3 grid gap-4 ${depth === 0 ? 'md:grid-cols-2' : ''}`}>
                    {(['yes', 'no'] as const).map((side) => (
                        <div key={side} role="group" aria-label={`When the answer is ${side}`} className={`border-l-4 pl-3 ${side === 'yes' ? 'border-ok' : 'border-edge'}`}>
                            <Pill tone={side === 'yes' ? 'ok' : 'off'}>{side === 'yes' ? 'Yes' : 'No'}</Pill>
                            <Steps list={s[side] ?? []} before={`${path}.${side}.`} depth={depth + 1} flow={flow} />
                        </div>
                    ))}
                </div>
            )}
        </>
    );
}

function BuilderForm({ start, live, build, built }: { start: Draft; live?: Full; build?: (d: Draft) => void; built?: boolean }) {
    const go = useNavigate();
    const { can, has } = useMe();
    const { send, busy, now, errors } = useSend();
    const c = start.trigger_config;
    const f = useForm({ name: start.name, trigger: start.trigger, daily_limit: String(start.daily_limit), frequency: c?.frequency ?? 'weekly', time: c?.time ?? '09:00', weekday: String(c?.weekday ?? 1), below: c?.below ? String(c.below) : '', percent: String(c?.percent ?? 20) }, errors);
    const [steps, setStepsOnly] = useState<StepOf[]>(start.steps);
    const [sentence, setSentence] = useState('');
    const [tried, setTried] = useState<Tried | null>(null);
    const [open, setOpen] = useState<string | null>(null);
    const v = f.values;
    const locked = !can('workflows.manage');
    const config: Config | null = v.trigger === 'schedule' ? { frequency: v.frequency, time: v.time, weekday: Number(v.weekday) } : v.trigger === 'product.low_stock' && v.below ? { below: Number(v.below) } : v.trigger === 'sales.dropped' ? { percent: Number(v.percent) } : null;
    const path = live ? `/automations/${live.id}` : '/automations';
    const body = (status: string) => ({ name: v.name, trigger: v.trigger, daily_limit: Number(v.daily_limit), status, steps, trigger_config: config });
    const save = (status: string, say: string) => send({ method: live ? 'PUT' : 'POST', path, body: body(status), say, then: (w) => go(v.trigger === 'hook' ? `/automations/${w.id}` : '/automations') });
    const remove = async () => { if ((await ask({ title: `Delete “${start.name}”?`, text: 'Its run history is deleted too.', action: 'Delete', danger: true })) !== null) send({ method: 'DELETE', path, then: () => go('/automations') }); };
    const stepError = Object.entries(errors).find(([k]) => k.startsWith('steps'))?.[1];
    const on = live?.status === 'active';
    const flow: Flow = { open, setOpen, locked, tried: tried && Object.fromEntries(tried.steps.map((s) => [s.path, s])), change: (p, change) => { setTried(null); setStepsOnly((l) => edit(l, p, change)); } };
    return (
        <Page title={live ? start.name : 'Build an automation'} lead={locked ? 'Your role can look at automations, but not change them.' : 'Press a box to change it. Test it first: nothing is written or sent.'} back={['Automations', '/automations']}
            actions={!locked && <><Button busy={now === '/automations/test'} onClick={() => send({ path: '/automations/test', body: { trigger: v.trigger, steps }, then: (t) => { setTried(t); setOpen(null); } })}>Test it</Button>{live && <Button kind="danger" onClick={() => void remove()}>Delete</Button>}</>}>
            {live?.draft && <Note tone="wait">This is a draft. {on ? `Version ${live.version} goes on working until you use the draft.` : 'It is not used yet.'}</Note>}
            {build && (
                <Card title="Say it in your own words">
                    <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); send({ path: '/automations/draft', body: { sentence }, then: build }); }}>
                        <Area label="What should happen?" rows={2} value={sentence} onValue={setSentence} error={errors.sentence} placeholder="When a new product comes in, improve its text and ask me" required />
                        <Button submit kind="main" busy={now === '/automations/draft'}>Build it for me</Button>
                    </form>
                    {built && <Note tone="ok">Built from your sentence. Check the steps below, then turn it on.</Note>}
                </Card>
            )}
            {tried && <Note tone={tried.steps.some((s) => s.outcome === 'failed') ? 'bad' : 'ok'}><Row between><span>{tried.with ? `Tried with: ${tried.with}. ` : 'There is nothing to try it with yet, so some steps cannot work. '}The coloured boxes show what would happen. Nothing was written or sent.</span><Button onClick={() => setTried(null)}>Close the test</Button></Row></Note>}
            {stepError && <Note tone="bad">{stepError}</Note>}
            <form onSubmit={(e) => { e.preventDefault(); save('active', 'Saved and turned on'); }}>
                <Split side={
                    <>
                        <Card title="Name and limit">
                            <fieldset disabled={locked} className="flex flex-col gap-3.5">
                                <Field label="Name" {...f.at('name')} required />
                                <Field label="At most this many runs a day" type="number" min={1} max={500} {...f.at('daily_limit')} required />
                            </fieldset>
                            {!locked && (
                                <Row>
                                    <Button submit kind="main" busy={busy && now === path}>{on ? (live?.draft ? 'Use this draft' : 'Save and use') : 'Save and turn on'}</Button>
                                    {on ? <Button disabled={busy} onClick={() => send({ method: 'PUT', path, body: { ...body('active'), as_draft: true }, say: 'Saved as a draft' })}>Save as draft</Button> : <Button disabled={busy} onClick={() => save('paused', 'Saved as paused')}>Save as paused</Button>}
                                    {live?.draft && <Button disabled={busy} onClick={() => send({ method: 'DELETE', path: `${path}/draft`, say: 'Draft thrown away' })}>Throw the draft away</Button>}
                                </Row>
                            )}
                            <Mut small>If a step breaks down, it is tried again 3 times. Then you get a notice.</Mut>
                        </Card>
                        {v.trigger === 'hook' && <Address live={live} busy={busy} renew={() => send({ path: `${path}/address`, say: 'New address made' })} />}
                        {live && live.versions.length > 0 && (
                            <Card title="Versions">
                                <Rows>{live.versions.map((x) => <Line key={x.number} title={`Version ${x.number}`} text={`${when(x.created_at)}${x.by ? `, ${x.by}` : ''}`}>{x.in_use ? <Pill tone={on ? 'ok' : 'off'}>{on ? 'In use' : 'Newest'}</Pill> : !locked && <Button disabled={busy} onClick={() => send({ path: `${path}/versions/${x.number}/restore`, say: `Version ${x.number} is open as a draft` })} label={`Open version ${x.number} as a draft`}>Restore</Button>}</Line>)}</Rows>
                            </Card>
                        )}
                    </>
                }>
                    <div className="bg-ground flex flex-col">
                        <Box kind="Starts when" text={starts(v.trigger, config)} path="start" flow={flow}>
                            <Select label="Start" {...f.at('trigger')} onValue={(x) => { f.set('trigger', x); setTried(null); }} options={TRIGGERS.filter(([k]) => k !== 'hook' || has('hooks') || v.trigger === 'hook')} />
                            {v.trigger === 'schedule' && <Grid min={150}><Select label="How often" {...f.at('frequency')} options={[['daily', 'Every day'], ['weekly', 'Every week']]} />{v.frequency === 'weekly' && <Select label="Day" {...f.at('weekday')} options={DAYS} />}<Field label="Time" type="time" {...f.at('time')} /></Grid>}
                            {v.trigger === 'product.low_stock' && <Field label="Stock is below (optional)" type="number" min={1} max={100000} {...f.at('below')} error={errors['trigger_config.below']} hint="Leave empty for the usual limit" />}
                            {v.trigger === 'sales.dropped' && <Field label="Drop in percent" type="number" min={5} max={90} {...f.at('percent')} error={errors['trigger_config.percent']} hint="The last 7 days against the 7 days before, looked at every morning. It starts at most once a week and needs at least 5 orders." />}
                        </Box>
                        <Steps list={steps} before="" depth={0} flow={flow} />
                    </div>
                </Split>
            </form>
        </Page>
    );
}

/** Where another system calls. Whoever knows the address can start the automation, so it can be changed. */
function Address({ live, busy, renew }: { live?: Full; busy: boolean; renew: () => void }) {
    if (live?.trigger !== 'hook' || !live.address) return <Card title="Secret address"><Mut>{live?.trigger === 'hook' ? 'Owners and admins see the address here.' : 'Save the automation first. Then its secret address appears here.'}</Mut></Card>;
    const again = async () => { if ((await ask({ title: 'Make a new address?', text: 'The old one stops working at once. Enter the new one in your other system.', action: 'Make a new one', danger: true })) !== null) renew(); };
    return (
        <Card title="Secret address">
            <CopyLine label="Your other system calls this address" value={live.address} />
            <More title="What can it send?">
                <Mut small>A POST with JSON. All fields are optional: sku finds your product, and id makes sure the same event starts only once.</Mut>
                <Code>{'{\n  "id": "1001",\n  "sku": "TR-01",\n  "title": "Table runner",\n  "total": "2400",\n  "currency": "INR",\n  "status": "paid",\n  "company": "Gift House",\n  "country": "Germany"\n}'}</Code>
            </More>
            <Mut small>Keep it secret, like a password.</Mut>
            <span><Button disabled={busy} onClick={() => void again()}>Make a new address</Button></span>
        </Card>
    );
}

export function Runs() {
    const { can } = useMe();
    const [page, setPage] = useState(1);
    const q = useGet<Paged<RunOf>>(`/automations/runs?page=${page}`);
    const { send, busy } = useSend();
    const words: Record<string, string> = { condition: 'Checked', question: 'Asked', delay: 'Waited' };
    return (
        <Page title="Run history" lead="Every run, step by step. A failed run goes on from the step that failed.">
            <Tabs items={TABS} />
            <Load q={q}>
                {(d) => (
                    <>
                        {d.data.filter((r) => r.status === 'failed').map((r) => (
                            <Card key={r.id} title={`${r.workflow?.name}, ${when(r.created_at)}`} action={<Pill tone="bad">Stopped</Pill>}>
                                <Rows>{(r.log ?? []).map((l, i) => <Line key={i} title={ACTIONS[l.name]?.[0] ?? words[l.name] ?? l.name} text={l.message}><Pill tone={l.outcome === 'failed' ? 'bad' : l.outcome === 'retrying' ? 'wait' : 'ok'}>{l.outcome === 'failed' ? 'Failed' : l.outcome === 'retrying' ? 'Tried again' : 'Done'}</Pill></Line>)}</Rows>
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
