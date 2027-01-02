import { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day, many, money } from '../lib/format';
import { Button, Card, Field, Grid, How, Line, Load, More, Mut, Note, Page, Pill, Row, Rows, Select, Split, Table, Tabs, Tile, type Tone } from '../lib/ui';
import { Who, type Person } from './Home';
import { useMe } from './me';
import { LookTabs } from './Outlook';

/* ---------- what is different than usual ---------- */
type Problem = { id: number; size: 'high' | 'watch'; text: string; link: string | null; status: string; note: string | null; times: number; created_at: string; seen_at: string; closed_at: string | null; check_on: string | null; task: { due_on: string | null; user: { name: string } | null } | null };
type Data = { counts: { open: number; high: number; given: number; done: number; ignored: number }; items: Problem[]; level: string; checked: string | null };
const LEVELS: [string, string][] = [['less', 'Only big changes'], ['normal', 'Normal'], ['more', 'Small changes too']];

export function Problems() {
    const { can } = useMe();
    const [params] = useSearchParams();
    const show = params.get('show') ?? 'open';
    const q = useGet<Data>(`/problems${search({ show })}`);
    const people = useGet<Person[]>('/people').data ?? [];
    const { send, busy } = useSend();
    const tab = (name: string, key: string, n: number): [string, string, boolean] => [`${name} (${n})`, `/problems${key === 'open' ? '' : `?show=${key}`}`, show === key];
    return (
        <Page title="Problems" lead="What is different than usual in your shop. Counted every morning, without AI." actions={<Button to="/problems/why">Why did sales change?</Button>}>
            <LookTabs />
            <How steps={['Look at the figures behind a problem.', 'Give it to somebody in your team, or solve it yourself.', 'Press **Solved**. After 7 days the app checks whether that is true.']} />
            <Load q={q}>
                {(d) => (
                    <>
                        <Grid min={190}>
                            <Tile name="Open" value={String(d.counts.open)} text={d.counts.high ? `${d.counts.high} important` : 'None is important'} />
                            <Tile name="Given to a person" value={String(d.counts.given)} text="Somebody works on it" />
                            <Tile name="Closed in 30 days" value={String(d.counts.done)} text="Solved, or over by itself" />
                            <Tile name="Not a problem" value={String(d.counts.ignored)} text="You hear nothing about it for 60 days" />
                        </Grid>
                        <Tabs label="Which problems" items={[tab('Open', 'open', d.counts.open), tab('Given to a person', 'given', d.counts.given), ['Closed', '/problems?show=done', show === 'done'], tab('Not a problem', 'ignored', d.counts.ignored)]} />
                        {d.items.map((p) => <One key={p.id} p={p} people={people} />)}
                        {!d.items.length && <Card><Mut>{show !== 'open' ? 'Nothing here yet.' : d.checked ? 'Everything looks as usual.' : 'The first check comes tomorrow morning. It needs orders, ads or reports of your shop.'}</Mut></Card>}
                        {can('workspace.manage') && can('content.write') && (
                            <Card title="When should we tell you?">
                                <Select label="How much do you want to hear?" value={d.level} options={LEVELS} onValue={(level) => !busy && send({ method: 'PUT', path: '/problems/level', body: { level }, say: 'Saved. It counts from the next check on.' })} />
                            </Card>
                        )}
                    </>
                )}
            </Load>
        </Page>
    );
}

function One({ p, people }: { p: Problem; people: Person[] }) {
    const { can } = useMe();
    const { send, busy, errors } = useSend();
    const [giving, setGiving] = useState(false);
    const f = useForm({ user_id: '', due_on: '' }, errors);
    const open = ['open', 'given'].includes(p.status);
    const ignore = async () => {
        const note = await ask({ title: 'Not a problem?', text: 'It goes away, and you hear nothing about it for 60 days. You can say why.', input: 'Why? (optional)', action: 'Not a problem' });
        if (note !== null) send({ path: `/problems/${p.id}/ignore`, body: { note: note || null }, say: 'Noted' });
    };
    const state = p.status === 'given' ? `${p.task?.user?.name ?? 'Anyone'}${p.task?.due_on ? `, until ${day(p.task.due_on)}` : ''}` : p.status === 'solved' ? `Solved ${day(p.closed_at)}${p.check_on ? `. We check it on ${day(p.check_on)}` : ''}` : p.status === 'gone' ? `Over by itself since ${day(p.closed_at)}` : `Since ${day(p.created_at)}`;
    return (
        <Card title={p.text} action={open ? <Pill tone={p.size === 'high' ? 'bad' : 'wait'}>{p.size === 'high' ? 'Important' : 'Watch it'}</Pill> : null}>
            <Mut small>{state}.{p.times > 1 ? ` It came back ${p.times === 2 ? 'once' : `${p.times - 1} times`}.` : ''}</Mut>
            {p.note && <p>{p.note}</p>}
            {open && (
                <Row>
                    {p.link && <Button to={p.link} kind="main" label={`Look at it: ${p.text}`}>Look at it</Button>}
                    {can('content.write') && (
                        <>
                            <Button onClick={() => setGiving(!giving)}>{p.status === 'given' ? 'Give to somebody else' : 'Give to somebody'}</Button>
                            <Button busy={busy} onClick={() => send({ path: `/problems/${p.id}/solved`, say: 'Good. We check it again in 7 days.' })}>Solved</Button>
                            <Button busy={busy} onClick={() => void ignore()}>Not a problem</Button>
                        </>
                    )}
                </Row>
            )}
            {giving && (
                <form className="border-line flex flex-col gap-3.5 rounded-xl border p-4" onSubmit={f.submit((v) => send({ path: `/problems/${p.id}/give`, body: { user_id: Number(v.user_id) || null, due_on: v.due_on || null }, say: 'It is a task now', then: () => setGiving(false) }))}>
                    <Grid min={220}><Who people={people} {...f.at('user_id')} /><Field label="Until (optional)" type="date" {...f.at('due_on')} /></Grid>
                    <Row><Button submit kind="main" busy={busy}>Make it a task</Button><Button onClick={() => setGiving(false)}>Cancel</Button></Row>
                </form>
            )}
        </Card>
    );
}

/* ---------- why sales changed ---------- */
type Reason = { title: string; text: string; trust: 'high' | 'medium' | 'low'; amount: number | null; link: string | null; action: string | null };
type Why = { days: number; currency: string; total: number; before: number; change: number; channels: { name: string; before: number; now: number }[]; reasons: Reason[]; unknown: { what: string; text: string; link: string | null }[]; explained: number | null };
const TRUST: Record<string, [string, Tone]> = { high: ['High trust', 'ok'], medium: ['Medium trust', 'wait'], low: ['Low trust', 'off'] };
const less = (change: number, currency: string) => (Math.round(change) === 0 ? 'the same' : `${money(Math.abs(change), currency)} ${change < 0 ? 'less' : 'more'}`);

export function WhySales() {
    const [params] = useSearchParams();
    const days = params.get('days') === '7' ? 7 : 30;
    const q = useGet<{ why: Why | null }>(`/why${search({ days })}`);
    const { can } = useMe();
    const go = useNavigate();
    const { send, busy } = useSend<{ id: number }>();
    return (
        <Page title="Why did sales change?" lead={`The last ${days} days next to the ${days} days before. Counted from your orders, without AI.`} back={['Problems', '/problems']}>
            <Tabs label="How long" items={[['7 days', '/problems/why?days=7', days === 7], ['30 days', '/problems/why', days === 30]]} />
            <Load q={q}>
                {({ why: w }) => !w ? <Card><p>There are not enough orders to compare these two times yet.</p><Row><Button to="/connect" kind="main">Connect your shops</Button></Row></Card> : (
                    <>
                        <Note tone={w.change < 0 ? 'wait' : 'ok'}>
                            <b>The short answer:</b> {Math.round(w.change) === 0 ? 'sales stayed the same.' : `sales ${w.change < 0 ? 'fell' : 'rose'} by ${money(Math.abs(w.change), w.currency)}.`}
                            {w.change < 0 && (w.explained ? `${w.explained >= 0.995 ? ' All of that' : ` About ${Math.round(100 * w.explained)} of 100 of that`} is measured: see the reasons with high trust.` : ' Nothing measured explains it alone. The reasons below may fit.')}
                        </Note>
                        {w.change < 0 && days === 30 && can('content.write') && (
                            <Card title="Let your agents look closer">
                                <p>They also read the shops you watch and the page of the product that lost most, check each other, and write one clear answer.</p>
                                <Row><Button kind="main" busy={busy} onClick={() => send({ path: '/agent/why', then: (r) => go(`/agent/plan/${r.id}`) })}>Find the reason</Button><Mut small>Uses 1 AI credit.</Mut></Row>
                            </Card>
                        )}
                        <Split side={
                            <Card title="What we do not know">
                                {w.unknown.length ? <Rows>{w.unknown.map((u) => <Line key={u.what} title={u.what} text={u.text}>{u.link && <Button to={u.link} label={`Open: ${u.what}`}>Open</Button>}</Line>)}</Rows> : <Mut>All sources are connected and up to date.</Mut>}
                            </Card>
                        }>
                            <Card title={w.change < 0 ? 'Where the money is missing' : 'Where the money comes from'}>
                                <Table head={['Channel', 'Before', 'Now', 'Change']} rows={[...w.channels.map((c) => [c.name, money(c.before, w.currency), money(c.now, w.currency), less(c.now - c.before, w.currency)]), ...(w.channels.length > 1 ? [[<b key="a">All</b>, money(w.before, w.currency), money(w.total, w.currency), less(w.change, w.currency)]] : [])]} />
                            </Card>
                            <Card title={w.change < 0 ? 'Most likely reasons' : 'What sells more'}>
                                {w.reasons.length ? (
                                    <Rows>{w.reasons.map((r) => (
                                        <Line key={r.title} title={<>{r.title}{r.amount ? `: ${less(w.change < 0 ? -r.amount : r.amount, w.currency)}` : ''}</>} text={r.text}>
                                            {w.change < 0 && <Pill tone={TRUST[r.trust][1]}>{TRUST[r.trust][0]}</Pill>}
                                            {r.link && <Button to={r.link} label={`${r.action}: ${r.title}`}>{r.action}</Button>}
                                        </Line>
                                    ))}</Rows>
                                ) : <Mut>No product stands out. The difference is spread over many products.</Mut>}
                                {w.change < 0 && <More title="What does trust mean?"><p><b>High:</b> your figures show it, such as a stock of 0. <b>Medium:</b> something changed at the same time and it fits. <b>Low:</b> it is only possible. A reason with low or medium trust is no proof.</p></More>}
                            </Card>
                        </Split>
                    </>
                )}
            </Load>
        </Page>
    );
}

/* ---------- the state of the shop, for the first page ---------- */
type Health = {
    why: { percent: number; currency: string; total: number; change: number; reason: string | null; link: string | null; action: string | null } | null; problems: number;
    parts: { name: string; good: boolean | null; text: string; link: string }[]; sources: { name: string; text: string; state: 'fresh' | 'old' | 'broken'; link: string }[];
};
const STATE: Record<string, [string, Tone]> = { fresh: ['Fresh', 'ok'], old: ['Old', 'wait'], broken: ['Broken', 'bad'] };

export function ShopHealth() {
    const q = useGet<Health>('/health');
    return (
        <Load q={q}>
            {(h) => (
                <>
                    {h.why && Math.abs(h.why.percent) >= 5 && (
                        <Note tone={h.why.percent < 0 ? 'wait' : 'ok'}>
                            <b>Sales are {Math.abs(h.why.percent)}% {h.why.percent < 0 ? 'lower' : 'higher'} than in the 30 days before.</b> {h.why.reason && <>The biggest part: {h.why.reason}. </>}<Link to="/problems/why" className="font-bold underline">Why?</Link>
                        </Note>
                    )}
                    <Split side={
                        <Card title="How sure is this page?">
                            {h.sources.length ? <Rows>{h.sources.map((s) => <Line key={s.name + s.link} title={s.name} text={s.text}>{s.state === 'fresh' ? <Pill tone="ok">Fresh</Pill> : <Button to={s.link} label={`${STATE[s.state][0]}: ${s.name}`}>{s.state === 'broken' ? 'Fix it' : 'Update'}</Button>}</Line>)}</Rows> : <><Mut>No shop is connected yet, so there are no figures.</Mut><Row><Button to="/connect">Connect</Button></Row></>}
                        </Card>
                    }>
                        <Card title="How your shop is" action={h.problems > 0 && <Link className="link" to="/problems">{many(h.problems, 'open problem')}</Link>}>
                            <Rows>{h.parts.map((p) => <Line key={p.name} title={p.name} text={p.text}>{p.good !== null && <Pill tone={p.good ? 'ok' : 'wait'}>{p.good ? 'Good' : 'Look at it'}</Pill>}<Button to={p.link} label={`Open: ${p.name}`}>Open</Button></Line>)}</Rows>
                        </Card>
                    </Split>
                </>
            )}
        </Load>
    );
}
