import { useState } from 'react';
import { useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day, many, money, number } from '../lib/format';
import { Area, Button, Card, CopyButton, Field, Grid, How, Line, Load, Mut, Note, Page, Pill, Row, Rows, Select, Split, Table } from '../lib/ui';
import { NewTabs } from './NewProducts';

type Offer = { document: number; supplier: string; name: string; price: number; currency: string; on: string; pieces: number | null; days: number | null; proof: string | null; start: number | null };
type Group = { name: string; product: number | null; offers: Offer[]; say: string | null };
type Known = { name: string; share: number | null; invoices: number; on_time: number; judged: number; days: number | null; much: boolean };
type Order = { id: number; supplier: string; what: string; ordered_on: string; promised_on: string | null; came_on: string | null };
type Data = { currency: string; groups: Group[]; suppliers: Known[]; open: Order[]; today: string };
const PROOF: Record<string, string> = { seen: 'You have seen it', paper: 'A certificate', missing: 'Missing' };

export function Suppliers() {
    const q = useGet<Data>('/suppliers');
    const [write, setWrite] = useState<{ to: string; about: string } | null>(null);
    return (
        <Page title="Suppliers" lead="Your own offers side by side, and who delivers on time.">
            <NewTabs />
            <How steps={['Upload the offers you got. They are read on this server, without AI.', 'Add the fewest pieces, the days and whether you saw the quality.', 'Write down what you order and when it comes. Then you see who is reliable.']} />
            <Load q={q}>
                {(d) => (
                    <Split side={
                        <>
                            <NewOrder key={d.open.length} d={d} />
                            <Card title="What the app may do"><Rows><Line title="Read and compare offers"><Pill tone="ok">Yes</Pill></Line><Line title="Prepare a question to a supplier"><Pill tone="ok">Yes, you send it</Pill></Line><Line title="Order, pay or agree to anything"><Pill tone="bad">Never</Pill></Line></Rows></Card>
                        </>
                    }>
                        {write && <Question key={write.to + write.about} {...write} close={() => setWrite(null)} />}
                        {d.groups.map((g) => <Compare key={`${g.product}${g.name}`} g={g} known={d.suppliers} write={(to) => { setWrite({ to, about: g.name }); scrollTo({ top: 0, behavior: 'smooth' }); }} />)}
                        {!d.groups.length && <Card title="No offers yet"><p>Upload the offers of two or three suppliers for the same thing. Then you see them side by side.</p></Card>}
                        <Row><Button kind={d.groups.length ? undefined : 'main'} to="/documents">Upload an offer</Button></Row>
                        <Card title="Your suppliers">
                            <Table head={['Supplier', 'Share of what you buy', 'On time', 'Days it took']} keys={d.suppliers.map((s) => s.name)} rows={d.suppliers.map((s) => [s.name, s.share === null ? 'No invoice yet' : <Row key="s">{s.share}%{s.much && <Pill tone="wait">A lot from one</Pill>}</Row>, s.judged ? `${s.on_time} of ${s.judged}` : 'Not known', s.days === null ? 'Not known' : many(s.days, 'day')])} empty="Upload invoices or write down your orders. Then your suppliers are listed here." />
                            <Mut small>The share comes from your invoices in {d.currency} of the last 12 months, the days from the orders you wrote down.</Mut>
                        </Card>
                        {d.open.length > 0 && <Orders d={d} />}
                    </Split>
                )}
            </Load>
        </Page>
    );
}

function Compare({ g, known, write }: { g: Group; known: Known[]; write: (to: string) => void }) {
    const [edit, setEdit] = useState<Offer | null>(null);
    const late = (s: string) => { const k = known.find((x) => x.name.toLowerCase() === s.toLowerCase()); return !k ? 'Never ordered' : k.judged ? `${k.judged - k.on_time} of ${k.judged} times` : 'Not known'; };
    return (
        <Card title={`Offers for ${g.name}`}>
            <Table head={['', ...g.offers.map((o) => o.supplier)]} rows={[
                ['Price each', ...g.offers.map((o) => <b key="p">{money(o.price, o.currency)}</b>)],
                ['Fewest pieces', ...g.offers.map((o) => (o.pieces === null ? 'Not known' : number(o.pieces)))],
                ['Time to deliver', ...g.offers.map((o) => (o.days === null ? 'Not known' : many(o.days, 'day')))],
                ['Money to start', ...g.offers.map((o) => (o.start === null ? 'Not known' : money(o.start, o.currency)))],
                ['Late until now', ...g.offers.map((o) => late(o.supplier))],
                ['Proof of quality', ...g.offers.map((o) => (o.proof ? PROOF[o.proof] : 'Not known'))],
                ['From', ...g.offers.map((o) => <span key="f">{o.name}<Mut small>{day(o.on)}</Mut></span>)],
                ['', ...g.offers.map((o) => <Row key="b"><Button label={`Add details: ${o.supplier}`} onClick={() => setEdit(edit === o ? null : o)}>Details</Button><Button label={`Write to ${o.supplier}`} onClick={() => write(o.supplier)}>Ask</Button></Row>)],
            ]} />
            {edit && <Terms key={edit.document} o={edit} close={() => setEdit(null)} />}
            {g.say && <Note>{g.say}</Note>}
        </Card>
    );
}

function Terms({ o, close }: { o: Offer; close: () => void }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ pieces: String(o.pieces ?? ''), days: String(o.days ?? ''), proof: o.proof ?? '' }, errors);
    return (
        <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ method: 'PUT', path: `/suppliers/offers/${o.document}`, body: { pieces: v.pieces || null, days: v.days || null, proof: v.proof || null }, say: 'Saved', then: close }))}>
            <b>What {o.supplier} says</b>
            <Grid min={170}><Field label="Fewest pieces" type="number" min={1} step="1" {...f.at('pieces')} /><Field label="Days to deliver" type="number" min={0} step="1" {...f.at('days')} /><Select label="Proof of quality" {...f.at('proof')} options={[['', 'Not known'], ...Object.entries(PROOF)]} /></Grid>
            <Row><Button submit kind="main" busy={busy}>Save</Button><Button onClick={close}>Cancel</Button></Row>
        </form>
    );
}

/** A ready text to copy. The app does not write to suppliers by itself. */
function Question({ to, about, close }: { to: string; about: string; close: () => void }) {
    const [text, setText] = useState(`Hello ${to},\n\nwe are interested in: ${about}.\n\nPlease tell us:\n- the price for 50, 100 and 500 pieces\n- the fewest pieces for a first order\n- how many days you need until delivery\n- whether you can send a sample, and what it costs\n- which certificate you have for the quality\n\nThank you.`);
    return <Card title={`Question to ${to}`} action={<Button onClick={close}>Close</Button>}><Area label="Text" rows={12} value={text} onValue={setText} /><Row><CopyButton value={text}>Copy the text</CopyButton></Row><Mut small>Send it from your own e-mail or chat. Nothing is sent from here.</Mut></Card>;
}

function NewOrder({ d }: { d: Data }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ supplier: '', what: '', ordered_on: d.today, promised_on: '' }, errors);
    return (
        <Card title="Write down an order">
            <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ path: '/suppliers/purchases', body: { ...v, promised_on: v.promised_on || null }, say: 'It is in the list' }))}>
                <Field label="Supplier" {...f.at('supplier')} maxLength={150} required />
                <Field label="What did you order?" {...f.at('what')} placeholder="100 table runners" maxLength={200} required />
                <Grid min={140}><Field label="Ordered on" type="date" {...f.at('ordered_on')} required /><Field label="Promised for" type="date" {...f.at('promised_on')} /></Grid>
                <Row><Button submit kind="main" busy={busy}>Save</Button></Row>
                <Mut small>This is only your note. You order it yourself.</Mut>
            </form>
        </Card>
    );
}

function Orders({ d }: { d: Data }) {
    const { send, busy } = useSend();
    const drop = async (o: Order) => (await ask({ title: 'Delete this note?', text: `${o.what}, ${o.supplier}`, action: 'Delete', danger: true })) !== null && send({ method: 'DELETE', path: `/suppliers/purchases/${o.id}`, say: 'Deleted' });
    return (
        <Card title="What you ordered">
            <Rows>{d.open.map((o) => (
                <Line key={o.id} title={o.what} text={`${o.supplier}, ordered ${day(o.ordered_on)}${o.promised_on ? `, promised for ${day(o.promised_on)}` : ''}`}>
                    {o.came_on ? <Pill tone={o.promised_on && o.came_on > o.promised_on ? 'wait' : 'ok'}>{o.promised_on && o.came_on > o.promised_on ? 'Came late' : 'Came'} {day(o.came_on)}</Pill> : <>{o.promised_on && o.promised_on < d.today && <Pill tone="bad">Late</Pill>}<Button busy={busy} label={`It came: ${o.what}`} onClick={() => send({ method: 'PUT', path: `/suppliers/purchases/${o.id}`, body: { came_on: d.today }, say: 'Saved' })}>It came today</Button></>}
                    <Button kind="danger" label={`Delete: ${o.what}`} onClick={() => void drop(o)}>Delete</Button>
                </Line>
            ))}</Rows>
        </Card>
    );
}
