import { useState } from 'react';
import { useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day, money, number } from '../lib/format';
import { Bullets, Button, Card, Field, Grid, How, Line, Load, Mut, Note, Page, Pill, Row, Rows, Split, Tile, type Tone } from '../lib/ui';
import { NewTabs } from './NewProducts';
import { PickProduct } from './shared';

type Side = { left: number; pieces: number };
type Look = { sold: number | null; need: number };
type Looked = { d14?: Look; d30?: Look } | null;
type Status = 'plan' | 'running' | 'done';
type Short = { id: number; name: string; status: Status; currency: string; start_on: string; money: number; goal: { need14: number; need30: number }; looked: Looked };
type Input = { name: string; price: number; cost: number; pieces: number; ads?: number | null; expect?: number | null };
type One = Short & { input: Input; result: { low: Side; likely: Side; high: Side; even: string | null; loses: boolean; risks: string[]; unknown: string[] }; product: { id: number; title: string } | null; sold: number | null; steps: { key: string; title: string; text: string; on: string; link: string | null; done: boolean }[] };
const STATUS: Record<Status, [string, Tone]> = { plan: ['Only a plan', 'off'], running: ['Running', 'info'], done: ['Finished', 'ok'] };

export function Launches() {
    const q = useGet<Short[]>('/launches');
    return (
        <Page title="Launch plans" lead="From an idea to the first 30 days of selling." actions={<Button kind="main" to="/new-products/launches/new">New plan</Button>}>
            <NewTabs />
            <How steps={['Enter the price, the cost and the day you want to start selling.', 'You see the money you need, and each step with its day.', 'Start the plan. Each step becomes a task, and after 14 and 30 days we look whether it works.']} />
            <Load q={q}>
                {(all) => <Card title="Your plans">{all.length ? <Rows>{all.map((l) => <Line key={l.id} title={l.name} text={`Selling from ${day(l.start_on)}, needs ${money(l.money, l.currency)}`}><Pill tone={STATUS[l.status][1]}>{STATUS[l.status][0]}</Pill><Button to={`/new-products/launches/${l.id}`} label={`Open: ${l.name}`}>Open</Button></Line>)}</Rows> : <Mut>No plan yet. Start with one of your ideas, or press “New plan”.</Mut>}</Card>}
            </Load>
        </Page>
    );
}

export function NewLaunch() {
    const [params] = useSearchParams();
    const go = useNavigate();
    return <Page title="New launch plan" lead="Nothing is ordered. You can change everything later." back={['Launch plans', '/new-products/launches']}><Figures given={Object.fromEntries(params)} saved={(id) => go(`/new-products/launches/${id}`)} /></Page>;
}

function Figures({ given, id, saved, close }: { given: Partial<Record<string, string>>; id?: number; saved: (id: number) => void; close?: () => void }) {
    const { send, busy, errors, problem } = useSend<{ id: number }>();
    const v = (k: string) => given[k] ?? '';
    const f = useForm({ name: v('name'), price: v('price'), cost: v('cost'), pieces: v('pieces'), ads: v('ads'), expect: v('expect'), start_on: v('start_on') }, errors);
    return (
        <Card title="Your figures">
            <form className="flex flex-col gap-3.5" onSubmit={f.submit((x) => send({ method: id ? 'PUT' : 'POST', path: id ? `/launches/${id}` : '/launches', body: { ...x, ads: x.ads || null, expect: x.expect || null, idea_id: id ? null : Number(given.idea) || null }, say: 'Counted', then: (r) => saved(r.id) }))}>
                <Field label="Name" {...f.at('name')} maxLength={150} required />
                <Grid min={190}>
                    <Field label="Your price" type="number" min={0.01} step="any" {...f.at('price')} required /><Field label="Cost of one piece" type="number" min={0} step="any" {...f.at('cost')} required /><Field label="Pieces in the first order" type="number" min={1} step="1" {...f.at('pieces')} required />
                    <Field label="Ads in the first month (optional)" type="number" min={0} step="any" {...f.at('ads')} /><Field label="Pieces you expect in a month (optional)" type="number" min={1} step="1" {...f.at('expect')} hint="Empty: counted from your other products" /><Field label="First day of selling" type="date" {...f.at('start_on')} required />
                </Grid>
                {problem && !Object.keys(errors).length && <Note tone="wait">{problem}{problem.includes('fees') && <Row><Button to="/products/prices">Enter your fees</Button></Row>}</Note>}
                <Row><Button submit kind="main" busy={busy}>Count and save</Button>{close && <Button onClick={close}>Cancel</Button>}</Row>
            </form>
        </Card>
    );
}

export function LaunchPage() {
    const { id } = useParams();
    const q = useGet<One>(`/launches/${id}`);
    return <Load q={q}>{(d) => <Plan key={d.id} d={d} />}</Load>;
}

function Plan({ d }: { d: One }) {
    const go = useNavigate();
    const { send, busy } = useSend();
    const [edit, setEdit] = useState(false);
    const [pick, setPick] = useState(false);
    const r = d.result;
    const path = `/launches/${d.id}`;
    const start = async () => (await ask({ title: 'Start this plan?', text: 'Each step becomes a task with a day. Nothing is ordered, sent or paid.', action: 'Start it' })) !== null && send({ path: `${path}/start`, say: 'Each step is a task now' });
    const drop = async () => (await ask({ title: 'Delete this plan?', text: 'Its open tasks go too.', action: 'Delete', danger: true })) !== null && send({ method: 'DELETE', path, say: 'Deleted', then: () => go('/new-products/launches') });
    const look = (title: string, need: number, l?: Look) => <Line title={title} text={`At least ${number(need)} ${need === 1 ? 'piece' : 'pieces'}`}>{l && <Pill tone={l.sold === null ? 'off' : l.sold >= l.need ? 'ok' : 'wait'}>{l.sold === null ? 'Not measured' : `${number(l.sold)} sold`}</Pill>}</Line>;
    return (
        <Page title={d.name} lead={`Selling from ${day(d.start_on)}.`} back={['Launch plans', '/new-products/launches']} actions={<><Pill tone={STATUS[d.status][1]}>{STATUS[d.status][0]}</Pill><Button kind="danger" onClick={() => void drop()}>Delete</Button></>}>
            {edit ? <Figures id={d.id} given={Object.fromEntries(Object.entries({ ...d.input, start_on: d.start_on }).map(([k, v]) => [k, v === null ? '' : String(v)]))} saved={() => setEdit(false)} close={() => setEdit(false)} /> : <>
                <Grid min={200}>
                    <Tile name="Money needed" value={money(d.money, d.currency)} text={`${number(d.input.pieces)} pieces${d.input.ads ? ' and ads' : ''}`} />
                    <Tile name="Sold in a month" value={`${number(r.low.pieces)} to ${number(r.high.pieces)}`} text={`Likely ${number(r.likely.pieces)} pieces`} />
                    <Tile name="Stays in the first month" value={money(r.likely.left, d.currency)} text="Likely, after ads and without the stock left over" />
                </Grid>
                {r.loses && <Note tone="bad">In a bad month you would lose money.</Note>}
                {r.even && <Note>{r.even}</Note>}
                <Split side={
                    <>
                        <Card title="Does it work?"><Rows>{look('After 14 days', d.goal.need14, d.looked?.d14)}{look('After 30 days', d.goal.need30, d.looked?.d30)}<Line title="If not" text="New pictures, another price, or stop" /></Rows>
                            {d.product ? <Mut small>We count {d.product.title}{d.sold !== null && d.status !== 'plan' ? `: ${number(d.sold)} sold until now` : ''}.</Mut> : d.status !== 'plan' && <Note tone="wait">Choose the product once it is in your shop. Without it nothing can be counted.</Note>}
                            {d.status !== 'plan' && !pick && <Row><Button onClick={() => setPick(true)}>{d.product ? 'Choose another product' : 'Choose the product'}</Button></Row>}
                            {pick && <PickProduct busy={busy} action="Choose" pick={(p) => send({ method: 'PUT', path: `${path}/product`, body: { product_id: p.id }, say: 'Saved', then: () => setPick(false) })} />}
                        </Card>
                        <Card title="What could go wrong"><Bullets items={[...r.risks, ...r.unknown, 'It may take buyers from a product you already sell.']} /></Card>
                    </>
                }>
                    <Card title="The steps">
                        <Rows>{d.steps.map((s, i) => <Line key={s.key} title={`${i + 1}. ${s.title}`} text={s.text}>{s.done ? <Pill tone="ok">Done</Pill> : <Pill>{day(s.on)}</Pill>}{s.link && <Button to={s.link} label={`Open: ${s.title}`}>Open</Button>}</Line>)}</Rows>
                        {d.status === 'plan' ? <Row><Button kind="main" busy={busy} onClick={() => void start()}>Start this plan</Button><Button onClick={() => setEdit(true)}>Try other figures</Button></Row> : <Row><Button to="/tasks">See the tasks</Button></Row>}
                    </Card>
                </Split>
            </>}
        </Page>
    );
}
