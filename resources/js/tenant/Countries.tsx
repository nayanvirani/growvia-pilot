import { useState } from 'react';
import { search, useGet, useSend } from '../lib/api';
import { useForm } from '../lib/form';
import { day, many, money } from '../lib/format';
import { Area, Button, Card, Field, Grid, How, Load, More, Mut, Note, Out, Page, Pill, Row, Select, Split, Table } from '../lib/ui';
import { NewTabs } from './NewProducts';

type Key = 'orders' | 'stays' | 'delivery' | 'papers';
type Facts = { delivery: number | null; days: number | null; duty: number | null; dearer: number | null; papers: string | null; note: string | null; source: string | null; looked_on: string | null };
type Item = { code: string; name: string; orders: number; points: Record<Key, number>; unknown: Key[]; score: number; note: Facts | null; old: boolean; known: boolean; products: { id: number; title: string; price: number; left: number; stays: number; there: number; all: number }[] };
type Data = { currency: string; home: string | null; items: Item[]; points: Record<Key, number>; months: number; all: Record<string, string>; fees: boolean };
const PARTS: Record<Key, string> = { orders: 'You already sell there', stays: 'What stays', delivery: 'Delivery is quick', papers: 'Rules and papers are clear' };
const PAPERS: [string, string][] = [['', 'I have not looked'], ['clear', 'Clear, and I have them'], ['open', 'Something is open'], ['hard', 'Hard to get']];

export function Countries() {
    const q = useGet<Data>('/countries');
    const [add, setAdd] = useState('');
    return (
        <Page title="Countries" lead="Where you could sell next, and which product fits there.">
            <NewTabs />
            <How steps={['Countries with orders are in the list. Add others you think about.', 'Enter what a parcel costs, how long it takes, the duty and the papers.', 'You see what stays of each product there. Then start small, with one or two products.']} />
            <Load q={q}>
                {(d) => {
                    const free = Object.entries(d.all).filter(([c, n]) => n !== d.home && !d.items.some((i) => i.code === c));
                    return (
                        <Split side={
                            <>
                                <Card title="Add a country"><Select label="Which one?" value={add} onValue={setAdd} options={[['', 'Choose'], ...free]} />{add && <Form key={add} code={add} d={d} facts={null} close={() => setAdd('')} />}</Card>
                                <Card title="How the score is counted"><Table head={['Part', 'At most']} rows={(Object.keys(PARTS) as Key[]).map((k) => [PARTS[k], String(d.points[k])])} /><Mut small>What nobody has looked up counts as weak. A score helps to choose, nothing more.</Mut></Card>
                            </>
                        }>
                            {!d.fees && <Note tone="wait">Enter your fees once. Without them nobody can say what stays. <Row><Button to="/products/prices">Enter your fees</Button></Row></Note>}
                            {d.items.map((i) => <One key={i.code} i={i} d={d} />)}
                            {!d.items.length && <Card><Mut>No orders from another country in {d.months} months. Add a country to look at it.</Mut></Card>}
                            <More title="What we do not know"><p>Duty, tax and import rules change, and they differ for each product. We do not give legal advice. Ask the customs office or your delivery company, and write down where you read it.</p></More>
                        </Split>
                    );
                }}
            </Load>
        </Page>
    );
}

function One({ i, d }: { i: Item; d: Data }) {
    const [edit, setEdit] = useState(false);
    const { send, busy } = useSend();
    const n = i.note;
    const known = (v: unknown, text: string) => (v === null || v === undefined ? 'Not known' : text);
    return (
        <Card title={i.name} action={<Pill tone={i.score >= 65 ? 'ok' : i.score >= 45 ? 'wait' : 'off'}>{i.score} of 100</Pill>}>
            <Grid min={130}>
                <div><Mut small>Orders in {d.months} months</Mut><b>{i.orders}</b></div><div><Mut small>A parcel costs</Mut><b>{known(n?.delivery, money(n?.delivery, d.currency))}</b></div><div><Mut small>On the way</Mut><b>{known(n?.days, many(n?.days ?? 0, 'day'))}</b></div>
                <div><Mut small>Duty and the like</Mut><b>{known(n?.duty, `${n?.duty}%`)}</b></div><div><Mut small>Papers</Mut><b>{PAPERS.find(([k]) => k === (n?.papers ?? ''))?.[1]}</b></div>
            </Grid>
            {i.old && <Note tone="wait">You looked on {day(n?.looked_on)}. Rules and prices change, so please look again.</Note>}
            {i.products.length > 0 ? <>
                <Table head={['Product', 'Price there', 'Stays of one', 'Bought there', '']} keys={i.products.map((p) => p.id)} rows={i.products.map((p) => [p.title, money(p.price, d.currency), <b key="l" className={p.left < 0 ? 'text-bad' : ''}>{money(p.left, d.currency)}, {p.stays}%</b>, `${p.there} of ${p.all}`, <Button key="b" label={`Try ${p.title} in ${i.name}`} to={`/what-if${search({ kind: 'country', product: p.id, country: i.code, price: p.price, delivery: n?.delivery ?? 0, duty: n?.duty })}`}>Try it</Button>])} />
                <Mut small>After cost, your fees, the parcel and the duty. Tax of that country is not in it.</Mut>
            </> : d.fees && <Mut>{n?.delivery == null ? 'Enter what a parcel costs. Then you see what stays of each product.' : 'None of your sold products has a known cost.'}</Mut>}
            {n?.note && <p className="whitespace-pre-line">{n.note}</p>}
            {n?.source && <Mut small>Where you read it: <Out to={n.source}>{new URL(n.source).hostname}</Out></Mut>}
            {edit ? <Form code={i.code} d={d} facts={n} close={() => setEdit(false)} /> : i.known && <Row><Button kind={n ? undefined : 'main'} label={`Enter facts: ${i.name}`} onClick={() => setEdit(true)}>{n ? 'Change the facts' : 'Enter facts'}</Button>{n && <Button busy={busy} label={`Forget the facts: ${i.name}`} onClick={() => send({ method: 'DELETE', path: `/countries/${i.code}`, say: 'Removed' })}>Forget them</Button>}</Row>}
        </Card>
    );
}

function Form({ code, d, facts, close }: { code: string; d: Data; facts: Facts | null; close: () => void }) {
    const { send, busy, errors } = useSend();
    const s = (k: keyof Facts) => String(facts?.[k] ?? '');
    const f = useForm({ delivery: s('delivery'), days: s('days'), duty: s('duty'), dearer: s('dearer'), papers: s('papers'), note: s('note'), source: s('source') }, errors);
    return (
        <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ method: 'PUT', path: `/countries/${code}`, body: Object.fromEntries(Object.entries(v).map(([k, x]) => [k, x === '' ? null : x])), say: 'Saved', then: close }))}>
            <Grid min={190}>
                <Field label={`One parcel costs, ${d.currency}`} type="number" min={0} step="any" {...f.at('delivery')} /><Field label="Days on the way" type="number" min={0} step="1" {...f.at('days')} /><Field label="Duty and the like, % of the price" type="number" min={0} step="any" {...f.at('duty')} />
                <Field label="Your price there, % higher" type="number" min={-90} step="1" {...f.at('dearer')} hint="Empty: the same as at home" /><Select label="Papers and rules" {...f.at('papers')} options={PAPERS} />
            </Grid>
            <Area label="Notes (optional)" rows={2} {...f.at('note')} maxLength={500} placeholder="Label with the material is needed" />
            <Field label="Where did you read it? (optional)" {...f.at('source')} placeholder="https://" maxLength={300} />
            <Row><Button submit kind="main" busy={busy}>Save</Button><Button onClick={close}>Cancel</Button></Row>
        </form>
    );
}
