import { useState } from 'react';
import { useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day } from '../lib/format';
import { Area, Button, Card, Check, Field, Files, How, Load, Mut, Page, Pill, Row, Rows, Select, Split, type Tone } from '../lib/ui';
import { AgentTabs } from './Team';

type Found = { kind: 'decision' | 'task' | 'question'; text: string; quote: string; who: string | null; due: string | null; state: 'open' | 'yes' | 'no' };
type Meeting = { id: number; name: string; held_on: string; found: Found[] };
type Data = { meetings: Meeting[]; team: { id: number; name: string }[]; today: string };
const KIND: Record<string, [string, Tone]> = { decision: ['Decision', 'info'], task: ['Task', 'ok'], question: ['Open question', 'wait'] };

export function Meetings() {
    const q = useGet<Data>('/meetings');
    return (
        <Page title="Meetings" lead="Paste your notes. The agent finds decisions and tasks, you check them.">
            <AgentTabs open={4} />
            <How steps={['Paste or upload the notes of a meeting.', 'Each line shows the words it comes from. Say **Right** or **No**.', 'Decisions go to what the agent knows, tasks go to your task list.']} />
            <Load q={q}>{(d) => <Split side={<Notes key={d.meetings[0]?.id ?? 0} d={d} />}>{d.meetings.map((m) => <One key={m.id} m={m} d={d} />)}{!d.meetings.length && <Card title="No notes yet"><p>Read your first notes with the form on this page.</p></Card>}</Split>}</Load>
        </Page>
    );
}

function Notes({ d }: { d: Data }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ name: 'Team meeting', held_on: d.today, text: '', agreed: false }, errors);
    const [file, setFile] = useState<File | null>(null);
    const save = (v: typeof f.values) => {
        const body = new FormData();
        body.set('name', v.name); body.set('held_on', v.held_on); body.set('agreed', v.agreed ? '1' : '0');
        if (file) body.set('file', file); else body.set('text', v.text);
        send({ path: '/meetings', body, say: 'Check what was found' });
    };
    return (
        <Card title="New notes">
            <form className="flex flex-col gap-3.5" onSubmit={f.submit(save)}>
                <Field label="Name" {...f.at('name')} />
                <Field label="Day" type="date" {...f.at('held_on')} />
                {!file && <Area label="Paste your notes" rows={8} {...f.at('text')} hint="Leave out private matters and what you pay suppliers" />}
                <Files label="Or choose a file" accept=".txt,.md,.docx" onFile={setFile} error={errors.file} hint="Word or text" />
                <Check label="Everybody in the meeting agreed to share these notes" {...f.at('agreed')} />
                <Button submit kind="main" busy={busy}>Read them, 1 credit</Button>
                <Mut small>Only the lines that were found are kept, not your notes.</Mut>
            </form>
        </Card>
    );
}

function One({ m, d }: { m: Meeting; d: Data }) {
    const { send } = useSend();
    const open = m.found.filter((f) => f.state === 'open').length;
    const drop = async () => (await ask({ title: 'Delete this meeting?', text: 'Decisions and tasks you said yes to stay.', action: 'Delete', danger: true })) !== null && send({ method: 'DELETE', path: `/meetings/${m.id}`, say: 'Deleted' });
    return (
        <Card title={`${m.name}, ${day(m.held_on)}`} action={m.found.length ? <Pill tone={open ? 'wait' : 'ok'}>{open ? `${open} to check` : 'All checked'}</Pill> : null}>
            {m.found.length ? <Rows>{m.found.map((f, i) => <Item key={i} f={f} path={`/meetings/${m.id}/${i}`} d={d} />)}</Rows> : <p>No decision, task or open question was found in these notes.</p>}
            <Row end><Button kind="danger" label={`Delete ${m.name}, ${day(m.held_on)}`} onClick={() => void drop()}>Delete</Button></Row>
        </Card>
    );
}

function Item({ f, path, d }: { f: Found; path: string; d: Data }) {
    const { send, busy, errors } = useSend();
    const [name, tone] = KIND[f.kind];
    // Only somebody whose name fits exactly is suggested.
    const fits = d.team.filter((p) => f.who && p.name.toLowerCase().split(' ').includes(f.who.toLowerCase()));
    const v = useForm({ text: f.text, due: f.due ?? '', user_id: fits.length === 1 ? String(fits[0].id) : '' }, errors);
    const [edit, setEdit] = useState(false);
    const answer = (answer: string, say: string) => send({ path, body: { answer, text: v.values.text, due: f.kind === 'decision' ? null : v.values.due || null, user_id: f.kind === 'decision' ? null : Number(v.values.user_id) || null }, say });
    const task = f.kind !== 'decision';
    return (
        <li className="flex flex-col gap-2.5 py-3.5 first:pt-0">
            <Row><Pill tone={tone}>{name}</Pill><b className="[overflow-wrap:anywhere]">{f.text}</b></Row>
            <Mut small>“{f.quote}”</Mut>
            {f.state === 'open' ? (
                <>
                    {task && !edit && <Mut small>{[f.who ? (fits.length === 1 ? `For ${fits[0].name}` : `For “${f.who}”, who is not in your team here`) : 'Nobody was named', f.due ? `until ${day(f.due)}` : 'no date was said'].join(', ')}</Mut>}
                    {edit && <div className="flex flex-col gap-3"><Field label={name} {...v.at('text')} />{task && <><Field label="Until" type="date" {...v.at('due')} /><Select label="Who" {...v.at('user_id')} options={[['', 'Anyone in the team'], ...d.team.map((p): [string, string] => [String(p.id), p.name])]} /></>}</div>}
                    <Row>
                        {f.kind === 'question' ? <Button kind="main" busy={busy} label={`Make a task: ${f.text}`} onClick={() => answer('task', 'It is in your tasks')}>Make a task</Button> : <Button kind="main" busy={busy} label={`Right: ${f.text}`} onClick={() => answer('yes', task ? 'It is in your tasks' : 'The agent knows it now')}>Right</Button>}
                        <Button disabled={busy} label={`Change: ${f.text}`} onClick={() => setEdit(!edit)}>{edit ? 'Close' : 'Change'}</Button>
                        <Button disabled={busy} label={`No: ${f.text}`} onClick={() => answer('no', 'Left out')}>No</Button>
                    </Row>
                </>
            ) : <Row><Pill tone={f.state === 'yes' ? 'ok' : 'off'}>{f.state === 'yes' ? (f.kind === 'decision' ? 'The agent knows it' : 'In your tasks') : 'Left out'}</Pill></Row>}
        </li>
    );
}
