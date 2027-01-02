import { useState } from 'react';
import { useGet, useSend } from '../lib/api';
import { useForm } from '../lib/form';
import { day, many, money } from '../lib/format';
import { Button, Card, Check, Field, Grid, How, Line, Load, Mut, Note, Page, Pill, Row, Rows, Select, Split, Table, Tile } from '../lib/ui';

type Entry = { id: number; name: string; amount: number; day: string; every: 'once' | 'week' | 'month' };
type LineOf = { id: number | null; name: string; each: number | null; low: number; likely: number; days: string[] | null; from: 'you' | 'invoice' | 'forecast' | 'ads'; link?: string };
type Plan = {
    currency: string; balance: number | null; balance_on: string | null; least: number; count_sales: boolean; no_sales: string | null; from: string; to: string; lines: LineOf[]; entries: Entry[];
    lowest: { day: string; low: number; likely: number } | null; end: { low: number; likely: number } | null; fees: { shop: string; orders: number; usual: number; now: number; more: number; currency: string; examples: string[] }[];
};
const EVERY: [string, string][] = [['once', 'Once'], ['week', 'Every week'], ['month', 'Every month']];

export function Cash() {
    const q = useGet<Plan>('/money');
    const [edit, setEdit] = useState<Entry | 'new' | null>(null);
    return (
        <Page title="Money in the bank" lead="Whether it is enough for the next 30 days. Only owners and admins see this page, and no AI does." actions={<Button kind="main" onClick={() => setEdit('new')}>Add money in or out</Button>}>
            <How steps={['Enter what is in your bank account today.', 'Add rent, wages, tax and other fixed amounts once. They repeat by themselves.', 'Look at the lowest point. Unpaid invoices and expected sales are already in it.']} />
            <Load q={q}>
                {(d) => {
                    const m = (n: number) => (n < 0 ? `− ${money(-n, d.currency)}` : money(n, d.currency));
                    const old = d.balance_on && (new Date(d.from).getTime() - new Date(d.balance_on).getTime()) / 864e5 > 7;
                    return (
                        <>
                            {d.lowest ? (
                                <>
                                    <Grid min={200}>
                                        <Tile name="In the bank" value={m(d.balance!)} text={`You entered it on ${day(d.balance_on)}`} />
                                        <Tile name="Lowest point" value={m(d.lowest.low)} text={`On ${day(d.lowest.day)}, if sales go badly`} />
                                        <Tile name={`On ${day(d.to)}`} value={m(d.end!.likely)} text={d.end!.low !== d.end!.likely ? `${m(d.end!.low)} if sales go badly` : 'If nothing else happens'} />
                                    </Grid>
                                    <Note tone={d.lowest.low < 0 ? 'bad' : d.lowest.low < d.least ? 'wait' : 'ok'}>{d.lowest.low < 0 ? 'It may not be enough. Talk to your bank or a supplier early, or move a payment.' : d.lowest.low < d.least ? `It may fall below your limit of ${money(d.least, d.currency)}.` : 'It looks like enough, also if sales go badly.'}</Note>
                                    {old && <Note tone="wait">The amount in the bank is more than a week old. Enter today’s amount, or this page is wrong.</Note>}
                                </>
                            ) : <Note>Enter what is in your bank account today. Then you see the lowest point of the next 30 days.</Note>}
                            <Split side={<><Balance key={`${d.balance}`} d={d} /><Fees list={d.fees} /></>}>
                                {edit && <EntryForm key={edit === 'new' ? 'new' : edit.id} entry={edit === 'new' ? null : edit} today={d.from} close={() => setEdit(null)} />}
                                <Card title="What comes in and goes out">
                                    <Table head={['What', 'When', 'In 30 days', '']} keys={d.lines.map((l, i) => l.id ?? `x${i}`)} rows={d.lines.map((l) => [
                                        l.name, l.days === null ? 'Each day a part' : l.days.length > 2 ? `${many(l.days.length, 'time')} from ${day(l.days[0])}` : l.days.map((x) => day(x)).join(' and '),
                                        l.low !== l.likely ? <span key="a">{m(l.likely)}<Mut small>{m(l.low)} if it goes badly</Mut></span> : m(l.likely),
                                        l.from === 'you' ? <Button key="b" label={`Change: ${l.name}`} onClick={() => setEdit(d.entries.find((e) => e.id === l.id)!)}>Change</Button> : l.link ? <Button key="b" to={l.link} label={`Open: ${l.name}`}>Open</Button> : '',
                                    ])} empty="Nothing entered yet. Start with rent and wages." />
                                    {d.no_sales && <Mut small>Expected sales are not in it. {d.no_sales}</Mut>}
                                    {d.entries.some((e) => !d.lines.some((l) => l.id === e.id)) && <><b>Not in these 30 days</b><Rows>{d.entries.filter((e) => !d.lines.some((l) => l.id === e.id)).map((e) => <Line key={e.id} title={e.name} text={`${m(e.amount)}, ${day(e.day)}`}><Button label={`Change: ${e.name}`} onClick={() => setEdit(e)}>Change</Button></Line>)}</Rows></>}
                                </Card>
                                <Mut small>This helps you to plan. It does not replace your accounts or your tax adviser. Delivery and new stock are only in it if you add them or upload the invoice.</Mut>
                            </Split>
                        </>
                    );
                }}
            </Load>
        </Page>
    );
}

function Balance({ d }: { d: Plan }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ balance: d.balance === null ? '' : String(d.balance), cash_min: String(d.least || ''), count_sales: d.count_sales }, errors);
    return (
        <Card title="Your bank account">
            <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ method: 'PUT', path: '/outlook', body: { balance: v.balance === '' ? null : Number(v.balance), cash_min: v.cash_min === '' ? null : Number(v.cash_min), count_sales: v.count_sales }, say: 'Saved' }))}>
                <Field label={`In the bank today, ${d.currency}`} type="number" step="any" {...f.at('balance')} />
                <Field label="Warn me below (optional)" type="number" min={0} step="any" {...f.at('cash_min')} />
                <Check label="Count expected sales" hint="From your forecast, after the fees you entered" {...f.at('count_sales')} />
                <Row><Button submit busy={busy}>Save</Button></Row>
            </form>
        </Card>
    );
}

function EntryForm({ entry, today, close }: { entry: Entry | null; today: string; close: () => void }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ name: entry?.name ?? '', way: entry && entry.amount > 0 ? 'in' : 'out', amount: entry ? String(Math.abs(entry.amount)) : '', day: entry?.day ?? today, every: entry?.every ?? 'month' }, errors);
    return (
        <Card title={entry ? 'Change it' : 'Money in or out'}>
            <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ method: entry ? 'PUT' : 'POST', path: `/money/entries${entry ? `/${entry.id}` : ''}`, body: { name: v.name, amount: (v.way === 'in' ? 1 : -1) * Number(v.amount), day: v.day, every: v.every }, say: 'Saved', then: close }))}>
                <Grid min={180}>
                    <Field label="What is it?" {...f.at('name')} placeholder="Rent" maxLength={120} required />
                    <Select label="Direction" {...f.at('way')} options={[['out', 'Goes out'], ['in', 'Comes in']]} />
                    <Field label="Amount" type="number" min={0.01} step="any" {...f.at('amount')} required />
                    <Field label="First day" type="date" {...f.at('day')} required />
                    <Select label="How often" {...f.at('every')} options={EVERY} />
                </Grid>
                <Row><Button submit kind="main" busy={busy}>Save</Button><Button onClick={close}>Cancel</Button>{entry && <Button kind="danger" busy={busy} onClick={() => send({ method: 'DELETE', path: `/money/entries/${entry.id}`, say: 'Deleted', then: close })}>Delete</Button>}</Row>
            </form>
        </Card>
    );
}

const Fees = ({ list }: { list: Plan['fees'] }) => (
    <Card title="Fees that look too high" action={list.length ? <Pill tone="wait">Look at it</Pill> : null}>
        {list.length ? <Rows>{list.map((f) => <Line key={f.shop} title={`${money(f.more, f.currency)} at ${f.shop}`} text={`About ${f.now}% instead of ${f.usual}% for ${many(f.orders, 'order')}, such as ${f.examples.join(', ')}`} />)}</Rows> : <Mut>None found in 60 days.</Mut>}
        <Mut small>We compare each fee with the usual one of the same shop. A higher fee can be right, for example in another category. You ask the marketplace yourself.</Mut>
    </Card>
);
