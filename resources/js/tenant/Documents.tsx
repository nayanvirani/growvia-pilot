import { useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day, many, money, number } from '../lib/format';
import { Button, Card, Check, Field, Files, Grid, How, Line, Load, Mut, Note, Page, Pager, Pill, Row, Rows, Select, Split, Table, type Paged } from '../lib/ui';

/* Invoices and offers of suppliers. Read on this server by fixed rules, never by an AI. */
type Entry = { id: number; kind: 'invoice' | 'offer'; name: string; status: 'check' | 'used'; supplier: string | null; total: string | null; currency: string; due_on: string | null; paid_on: string | null; created_at: string };
type Item = { name: string; quantity: number; price: number; total: number; product_id: number | null };
type Doc = Entry & { number: string | null; tax: string | null; dated_on: string | null; lines: Item[]; doubts: string[] | null };
type Effect = { line: number; product: { id: number; title: string }; cost: number | null; new: number; left: number | null; left_new: number | null; currency: string; same: boolean };
type One = { document: Doc; effect: Effect[]; products: { id: number; title: string }[]; today: string };
const KIND = { invoice: 'Invoice', offer: 'Offer' };
const DOUBT: Record<string, string> = { supplier: 'Who sent it', dated_on: 'The date', due_on: 'The day to pay', total: 'The total does not fit the lines', lines: 'The lines do not add up' };

const Paid = ({ d, today }: { d: Entry; today?: string }) => d.kind === 'offer' ? <Pill>Offer</Pill> : d.paid_on ? <Pill tone="ok">Paid</Pill> : d.due_on && today && d.due_on.slice(0, 10) < today ? <Pill tone="bad">Late</Pill> : <Pill tone="wait">{d.due_on ? `Pay by ${day(d.due_on)}` : 'Not paid'}</Pill>;

export function Documents() {
    const go = useNavigate();
    const [page, setPage] = useState(1);
    const q = useGet<{ page: Paged<Entry>; today: string }>(`/documents${search({ page })}`);
    const { send, busy, errors } = useSend<{ id: number }>();
    const [file, setFile] = useState<File | null>(null);
    const [kind, setKind] = useState('invoice');
    const upload = () => {
        const body = new FormData();
        if (file) body.append('file', file);
        body.append('kind', kind);
        send({ path: '/documents', body, then: (r) => go(`/documents/${r.id}`) });
    };
    return (
        <Page title="Invoices and offers" lead="Upload what a supplier sent you. You see which costs change and what stays for you.">
            <How steps={['Upload an invoice or an offer.', 'Check what was read, and choose your product for each line.', 'Press **Use it**. The new costs then count for your profit and your lowest prices.']} />
            <Card title="Upload">
                <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); upload(); }}>
                    <Grid min={240}>
                        <Files label="PDF, Word or text file" accept=".pdf,.docx,.txt" onFile={setFile} error={errors.file} hint="Up to 8 MB. A scan or a photo cannot be read." />
                        <Select label="What is it?" value={kind} onValue={setKind} options={[['invoice', 'An invoice'], ['offer', 'An offer']]} />
                    </Grid>
                    <Mut small>It is read on this server with fixed rules. No AI sees it, it costs no credits, and the file itself is not kept.</Mut>
                    <Row><Button submit kind="main" busy={busy} disabled={!file}>Read it</Button></Row>
                </form>
            </Card>
            <Load q={q}>
                {(d) => (
                    <Card title="What you uploaded">
                        {d.page.data.length ? <Rows>{d.page.data.map((x) => (
                            <Line key={x.id} title={x.supplier ?? x.name} text={[KIND[x.kind], x.total !== null && money(x.total, x.currency), `uploaded ${day(x.created_at)}`].filter(Boolean).join(', ')}>
                                {x.status === 'check' && <Pill tone="wait">Check it</Pill>}<Paid d={x} today={d.today} /><Button to={`/documents/${x.id}`} label={`Open: ${x.supplier ?? x.name}`}>Open</Button>
                            </Line>
                        ))}</Rows> : <Mut>Nothing yet.</Mut>}
                        <Pager page={d.page} go={setPage} />
                    </Card>
                )}
            </Load>
        </Page>
    );
}

export function DocumentPage() {
    const { id } = useParams();
    const q = useGet<One>(`/documents/${id}`);
    return <Load q={q}>{(d) => <Open key={d.document.id} d={d} />}</Load>;
}

function Open({ d: { document: d, effect, products, today } }: { d: One }) {
    const go = useNavigate();
    const { send, busy } = useSend<{ changed: number }>();
    const doubts = d.doubts ?? [];
    const checking = d.status === 'check';
    const [edit, setEdit] = useState(checking && doubts.length > 0);
    const [costs, setCosts] = useState(true);
    const m = (v: number | string | null) => money(v, d.currency);
    const different = effect.filter((e) => e.same && e.cost !== e.new);
    const remove = async () => { if ((await ask({ title: 'Delete this?', text: 'Costs that you took over from it stay as they are.', action: 'Delete', danger: true })) !== null) send({ method: 'DELETE', path: `/documents/${d.id}`, say: 'Deleted', then: () => go('/documents') }); };
    return (
        <Page title={d.supplier ?? d.name} lead={`${KIND[d.kind]}${d.number ? ` ${d.number}` : ''}${d.dated_on ? ` of ${day(d.dated_on)}` : ''}`} back={['Invoices and offers', '/documents']} actions={<Button kind="danger" busy={busy} onClick={() => void remove()}>Delete</Button>}>
            {checking && doubts.length > 0 && <Note tone="wait"><b>Please look at this first:</b> {doubts.map((x) => DOUBT[x] ?? x).join('. ')}.</Note>}
            {edit ? <Correct d={d} products={products} close={() => setEdit(false)} /> : (
                <Split side={
                    <>
                        <Card title="Payment" action={<Paid d={d} today={today} />}>
                            <Rows>
                                <Line title="Total" text={d.total === null ? 'Not found' : m(d.total)} />
                                {d.tax !== null && <Line title="Tax in it" text={m(d.tax)} />}
                                {d.kind === 'invoice' && <Line title="To pay until" text={d.due_on ? day(d.due_on) : 'Not on the invoice'} />}
                            </Rows>
                            {d.kind === 'invoice' && <Button busy={busy} onClick={() => send({ path: `/documents/${d.id}/paid`, body: { paid: !d.paid_on }, say: 'Saved' })}>{d.paid_on ? 'It is not paid yet' : 'I paid it'}</Button>}
                            <Mut small>This is only your note. The app never pays anything.</Mut>
                        </Card>
                        {checking && (
                            <Card title="Is this right?">
                                {d.kind === 'invoice' ? <Check label={different.length ? `Take over ${many(different.length, 'new cost')}` : 'No cost is different'} value={costs && different.length > 0} onValue={setCosts} /> : <Mut>An offer is only kept to compare. It changes no cost.</Mut>}
                                <Row><Button kind="main" busy={busy} disabled={doubts.length > 0} onClick={() => send({ path: `/documents/${d.id}/use`, body: { costs: costs && different.length > 0 }, say: 'Saved' })}>{d.kind === 'invoice' ? 'Use it' : 'Keep it'}</Button><Button onClick={() => setEdit(true)}>Correct it</Button></Row>
                            </Card>
                        )}
                    </>
                }>
                    <Card title="What it says">
                        <Table head={['On the paper', 'Pieces', 'Price each', 'Together', 'Your product']} rows={d.lines.map((l) => [l.name, number(l.quantity), m(l.price), m(l.total), products.find((p) => p.id === l.product_id)?.title ?? <Mut key="n" small>Not chosen</Mut>])} empty="No lines were found. Press “Correct it” to add them." />
                    </Card>
                    <Card title={checking ? 'What it changes' : 'Compared with your products today'}>
                        <Table head={['Product', 'Cost today', d.kind === 'offer' ? 'In the offer' : 'New cost', 'Stays today', 'Then stays']} rows={effect.map((e) => [e.product.title, e.cost === null ? 'Not known' : m(e.cost), m(e.new), e.left === null ? 'Not known' : m(e.left), e.left_new === null ? (e.same ? 'Not known' : 'Other currency') : <b key="l" className={e.left_new < 0 ? 'text-bad' : ''}>{m(e.left_new)}</b>])} empty="Choose your product for at least one line, then you see it here." />
                        {effect.some((e) => e.same && e.left_new === null) && <Note>To count what stays, the app needs your fees and delivery costs. <Button to="/products/prices">Enter them</Button></Note>}
                        <Mut small>“Stays” is for one piece, after cost and the fees and delivery from your price rules. The price on the paper is used as it stands, usually without tax.</Mut>
                    </Card>
                </Split>
            )}
        </Page>
    );
}

function Correct({ d, products, close }: { d: Doc; products: One['products']; close: () => void }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ supplier: d.supplier ?? '', number: d.number ?? '', currency: d.currency, tax: d.tax ?? '', total: d.total ?? '', dated_on: d.dated_on ?? '', due_on: d.due_on ?? '' }, errors);
    const [rows, setRows] = useState(() => d.lines.map((l, key) => ({ key, name: l.name, quantity: String(l.quantity), price: String(l.price), product_id: l.product_id ? String(l.product_id) : '' })));
    const [next, setNext] = useState(rows.length);
    const put = (i: number, v: Partial<(typeof rows)[number]>) => setRows(rows.map((r, n) => (n === i ? { ...r, ...v } : r)));
    const choose: [string, string][] = [['', 'Not one of mine'], ...products.map((p): [string, string] => [String(p.id), p.title])];
    return (
        <form className="flex flex-col gap-5" onSubmit={f.submit((v) => send({ method: 'PUT', path: `/documents/${d.id}`, body: { ...v, tax: v.tax || null, total: v.total || null, dated_on: v.dated_on || null, due_on: v.due_on || null, lines: rows.map((r) => ({ name: r.name, quantity: r.quantity, price: r.price, product_id: Number(r.product_id) || null })) }, say: 'Saved', then: close }))}>
            <Card title="The paper">
                <Grid min={200}>
                    <Field label="Who sent it" {...f.at('supplier')} required /><Field label="Number" {...f.at('number')} /><Field label="Currency" maxLength={3} {...f.at('currency')} required />
                    <Field label="Date" type="date" {...f.at('dated_on')} /><Field label="To pay until" type="date" {...f.at('due_on')} /><Field label="Tax" type="number" min={0} step="any" {...f.at('tax')} /><Field label="Total" type="number" min={0} step="any" {...f.at('total')} />
                </Grid>
            </Card>
            <Card title="The lines" action={<Button onClick={() => { setRows([...rows, { key: next, name: '', quantity: '1', price: '', product_id: '' }]); setNext(next + 1); }}>Add a line</Button>}>
                <Rows>
                    {rows.map((r, i) => (
                        <li key={r.key} className="flex flex-col gap-3 py-4">
                            <Grid min={160}>
                                <Field label="On the paper" value={r.name} onValue={(name) => put(i, { name })} error={errors[`lines.${i}.name`]} required />
                                <Field label="Pieces" type="number" min={0.001} step="any" value={r.quantity} onValue={(quantity) => put(i, { quantity })} error={errors[`lines.${i}.quantity`]} required />
                                <Field label="Price each, without tax" type="number" min={0} step="any" value={r.price} onValue={(price) => put(i, { price })} error={errors[`lines.${i}.price`]} required />
                                <Select label="Your product" value={r.product_id} onValue={(product_id) => put(i, { product_id })} options={choose} error={errors[`lines.${i}.product_id`]} />
                            </Grid>
                            <Row><Button kind="danger" label={`Remove line ${i + 1}`} onClick={() => setRows(rows.filter((_, n) => n !== i))}>Remove</Button></Row>
                        </li>
                    ))}
                </Rows>
                {!rows.length && <Mut>No lines yet.</Mut>}
            </Card>
            <Row><Button submit kind="main" busy={busy}>Save</Button><Button onClick={close}>Cancel</Button></Row>
        </form>
    );
}
