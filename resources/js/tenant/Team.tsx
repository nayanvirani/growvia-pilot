import { useState } from 'react';
import { useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { lines, useForm } from '../lib/form';
import { day, many, sentence, when } from '../lib/format';
import { Area, Button, Card, Field, Files, Grid, How, Line, Load, Mut, Note, Page, Pill, Row, Rows, Select, Split, Table, Tabs, type Tone } from '../lib/ui';
import { useMe } from './me';

/** The pages about the agent, with the open one marked. */
export function AgentTabs({ open }: { open: number }) {
    const { can, has } = useMe();
    return <Tabs items={[['Agent', '/agent', open === 0], ['AI team', '/agent/team', open === 1], ['What it may do', '/agent/rules', open === 2], ['What it knows', '/agent/knowledge', open === 3], ...(has('meetings') && can('content.write') ? [['Meetings', '/agent/meetings', open === 4] as [string, string, boolean]] : [])]} />;
}

/* ---------- team ---------- */
type TeamData = { members: { key: string; name: string; about: string; state: string; now: string; credits: number; link: string }[]; today: { id: number; action: string; target: string | null; created_at: string }[] };
const STATE: Record<string, [string, Tone]> = { off: ['Off', 'off'], stopped: ['Stopped', 'bad'], working: ['Working', 'info'], needs: ['Needs you', 'wait'], waiting: ['Waiting', 'off'], ready: ['Ready', 'ok'] };

export function Team() {
    const { has } = useMe();
    const q = useGet<TeamData>('/team', (d) => (d?.members.some((m) => m.state === 'working') ? 5000 : 30_000));
    return (
        <Page title="Your AI team" lead="Each specialist has one job. All of them follow your rules." actions={<Button to="/agent" kind="main">Give a goal</Button>}>
            <AgentTabs open={1} />
            <Load q={q}>
                {(d) => (
                    <>
                        <Grid min={280}>
                            {d.members.map((m) => (
                                <Card key={m.key} title={m.name} action={<Pill tone={STATE[m.state][1]}>{STATE[m.state][0]}</Pill>}>
                                    <p>{m.about}</p>
                                    <div><Mut small>Now</Mut><b className="break-words">{m.now}</b></div>
                                    <Row between><Mut small>{many(m.credits, 'credit')} this month</Mut>{m.state !== 'off' && (m.link !== '/week' || has('plan')) && <Button to={m.link} label={`Open: ${m.name}`}>{m.state === 'needs' ? 'Check' : 'Open'}</Button>}</Row>
                                </Card>
                            ))}
                        </Grid>
                        <Card title="What they did today">
                            <Table head={['Work', 'About', 'Time']} keys={d.today.map((t) => t.id)} rows={d.today.map((t) => [sentence(t.action), t.target ?? '', when(t.created_at)])} empty="Nothing yet today." />
                        </Card>
                    </>
                )}
            </Load>
        </Page>
    );
}

/* ---------- knowledge ---------- */
type Fact = { id: number; kind: 'fact' | 'goal' | 'decision'; good_until: string | null; topic: string; question: string | null; text: string | null; status: 'asked' | 'check' | 'confirmed'; source: string | null; confirmed_by: string | null; confirmed_at: string | null; product: { id: number; title: string } | null };
type Known = { topics: { key: string; name: string; question: string }[]; facts: Fact[]; never: string[]; old: number[] };

export function Knowledge() {
    const { can } = useMe();
    const q = useGet<Known>('/knowledge');
    const may = can('content.write');
    const [form, setForm] = useState<'fact' | 'read' | null>(null);
    return (
        <Page title="What your AI knows" lead="The AI uses only what you confirmed. What is not here, it asks. It should never invent it." actions={may ? <><Button kind="main" onClick={() => setForm(form === 'fact' ? null : 'fact')}>Add something</Button><Button onClick={() => setForm(form === 'read' ? null : 'read')}>Read a document</Button></> : null}>
            <AgentTabs open={3} />
            <How steps={['Answer the questions, and check what was read on your shop page.', 'Press **Correct** when a fact is true, or change it.', 'From then on every new text can use it. Older texts stay as they are.']} />
            <Load q={q}>
                {(d) => {
                    const asked = d.facts.filter((f) => f.status === 'asked');
                    const old = d.facts.filter((f) => d.old.includes(f.id));
                    const aims = d.facts.filter((f) => f.kind !== 'fact' && !d.old.includes(f.id));
                    return (
                        <>
                            {form === 'fact' && <FactForm d={d} topic="shipping" close={() => setForm(null)} />}
                            {form === 'read' && <ReadForm close={() => setForm(null)} />}
                            <Split side={<Never key={d.never.join()} words={d.never} may={may} />}>
                                {asked.length > 0 && (
                                    <Card title={`${many(asked.length, 'question')} from your AI`}>
                                        <Rows>{asked.map((f) => <Open key={f.id} f={f} d={d} may={may} />)}</Rows>
                                    </Card>
                                )}
                                {old.length > 0 && (
                                    <Card title="Is this still true?">
                                        <Mut small>Its time is over, or you confirmed it long ago. What is over is not used any more.</Mut>
                                        <Rows>{old.map((f) => <Open key={f.id} f={f} d={d} may={may} old />)}</Rows>
                                    </Card>
                                )}
                                <Card title="Goals and decisions" action={aims.length ? <Pill tone="ok">Used for plans</Pill> : null}>
                                    {aims.length ? <Rows>{aims.map((f) => <Open key={f.id} f={f} d={d} may={may} />)}</Rows> : <Mut>None yet. For example: “We do not sell to France before summer”. Plans and answers then follow it.</Mut>}
                                    <Mut small>Buyers never read these. They do not go into texts.</Mut>
                                </Card>
                                {d.topics.map((t) => {
                                    const facts = d.facts.filter((f) => f.topic === t.key && f.kind === 'fact' && f.status !== 'asked' && !d.old.includes(f.id));
                                    if (t.key === 'other' && !facts.length) return null;
                                    return (
                                        <Card key={t.key} title={t.name} action={facts.some((f) => f.status === 'check') ? <Pill tone="wait">Check this</Pill> : facts.length ? <Pill tone="ok">Confirmed</Pill> : <Pill>Missing</Pill>}>
                                            {facts.length ? <Rows>{facts.map((f) => <Open key={f.id} f={f} d={d} may={may} />)}</Rows> : <Missing t={t} d={d} may={may} />}
                                        </Card>
                                    );
                                })}
                            </Split>
                        </>
                    );
                }}
            </Load>
        </Page>
    );
}

function Missing({ t, d, may }: { t: Known['topics'][number]; d: Known; may: boolean }) {
    const [open, setOpen] = useState(false);
    if (open) return <FactForm d={d} topic={t.key} label={t.question} close={() => setOpen(false)} plain />;
    return <><Mut>{t.question} Until you answer, texts should not mention it.</Mut>{may && <Button label={`Answer: ${t.name}`} onClick={() => setOpen(true)}>Answer</Button>}</>;
}

const KIND = { fact: '', goal: 'Goal', decision: 'Decision' };

function Open({ f, d, may, old }: { f: Fact; d: Known; may: boolean; old?: boolean }) {
    const [edit, setEdit] = useState(false);
    const { send, busy } = useSend();
    if (edit) return <li className="py-3"><FactForm d={d} fact={f} topic={f.topic} label={f.question ?? undefined} close={() => setEdit(false)} plain /></li>;
    const remove = async () => { if ((await ask({ title: 'Delete this?', text: f.text ?? f.question ?? '', action: 'Delete', danger: true })) !== null) send({ method: 'DELETE', path: `/knowledge/${f.id}` }); };
    return (
        <Line title={f.question ?? f.text} text={[KIND[f.kind], f.question && f.text, f.good_until && `Until ${day(f.good_until)}`, f.product && `About ${f.product.title}`, f.status === 'confirmed' ? `Confirmed${f.confirmed_by ? ` by ${f.confirmed_by}` : ''}, ${when(f.confirmed_at)}` : f.source].filter(Boolean).join('. ')}>
            {may && old && <Button kind="main" busy={busy} label={`Still true: ${f.text}`} onClick={() => send({ method: 'PUT', path: `/knowledge/${f.id}`, body: { topic: f.topic, text: f.text, good_until: null }, say: 'Good. It is used again.' })}>Still true</Button>}
            {may && f.status === 'check' && <Button kind="main" busy={busy} label={`Correct: ${f.text}`} onClick={() => send({ method: 'PUT', path: `/knowledge/${f.id}`, body: { topic: f.topic, text: f.text }, say: 'Confirmed' })}>Correct</Button>}
            {may && <Button label={`${f.status === 'asked' ? 'Answer' : 'Change'}: ${f.question ?? f.text}`} onClick={() => setEdit(true)}>{f.status === 'asked' ? 'Answer' : 'Change'}</Button>}
            {may && <Button kind="danger" label={`Delete: ${f.question ?? f.text}`} onClick={() => void remove()}>Delete</Button>}
        </Line>
    );
}

function FactForm({ d, topic, fact, label, close, plain }: { d: Known; topic: string; fact?: Fact; label?: string; close: () => void; plain?: boolean }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ topic, text: fact?.text ?? '', kind: fact?.kind ?? 'fact', good_until: fact?.good_until ?? '' }, errors);
    const form = (
        <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ method: fact ? 'PUT' : 'POST', path: fact ? `/knowledge/${fact.id}` : '/knowledge', body: { ...v, good_until: v.good_until || null }, say: 'Saved', then: close }))}>
            {!plain && <Grid min={200}><Select label="What is it?" {...f.at('kind')} options={[['fact', 'A fact, for texts'], ['goal', 'A goal, for plans'], ['decision', 'A decision, for plans']]} />{f.values.kind === 'fact' && <Select label="Topic" {...f.at('topic')} options={d.topics.map((t) => [t.key, t.name])} />}</Grid>}
            <Area label={label ?? 'What is true?'} rows={3} {...f.at('text')} placeholder="India: 3 to 5 days. Germany: 8 to 12 days." required />
            {(!plain || fact?.good_until) && <Field label="True until (optional)" type="date" {...f.at('good_until')} hint="After this day it is not used any more, and you are asked." />}
            <Row><Button submit kind="main" busy={busy}>Save</Button><Button onClick={close}>Cancel</Button></Row>
        </form>
    );
    return plain ? form : <Card title="Add something">{form}</Card>;
}

function ReadForm({ close }: { close: () => void }) {
    const { send, busy, errors } = useSend<{ added: number }>();
    const [file, setFile] = useState<File | null>(null);
    const [text, setText] = useState('');
    const [added, setAdded] = useState<number | null>(null);
    const go = () => {
        const body = new FormData();
        if (file) body.append('file', file);
        else body.append('text', text);
        send({ path: '/knowledge/read', body, then: (r) => setAdded(r.added) });
    };
    return (
        <Card title="Read a document">
            {added !== null ? <><Note tone="ok">{added ? `${many(added, 'fact')} found. Check ${added === 1 ? 'it' : 'them'} below.` : 'I found nothing new in it.'}</Note><Button onClick={close}>Close</Button></> : (
                <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); go(); }}>
                    <Files label="PDF, Word or text file" accept=".pdf,.docx,.txt,.md" onFile={setFile} error={errors.file} hint="Up to 2 MB. A scan or a photo cannot be read." />
                    <Area label="Or paste the text" rows={4} value={text} onValue={setText} error={errors.text} />
                    <Mut small>It uses 1 AI credit. The file itself is not kept. You check each fact before it is used.</Mut>
                    <Row><Button submit kind="main" busy={busy} disabled={!file && text.trim().length < 20}>Read it</Button><Button onClick={close}>Cancel</Button></Row>
                </form>
            )}
        </Card>
    );
}

function Never({ words, may }: { words: string[]; may: boolean }) {
    const { send, busy, errors } = useSend();
    const [text, setText] = useState(words.join('\n'));
    return (
        <Card title="Never say" action={<Pill tone="info">Rule</Pill>}>
            {may ? (
                <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); send({ method: 'PUT', path: '/brand', body: { banned_phrases: lines(text) }, say: 'Saved' }); }}>
                    <Area label="Words and claims, one per line" rows={5} value={text} onValue={setText} error={errors.banned_phrases} placeholder={'100% organic\ncheapest price'} />
                    <Button submit busy={busy}>Save</Button>
                </form>
            ) : words.length ? <p>{words.join(', ')}</p> : <Mut>Nothing yet.</Mut>}
            <Mut small>A text that uses one of them gets a warning before you approve it.</Mut>
        </Card>
    );
}
