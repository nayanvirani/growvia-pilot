import { useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { useForm } from '../lib/form';
import { money, number } from '../lib/format';
import { Bullets, Button, Card, Field, Grid, How, Load, Mut, Note, Page, Pager, Pill, Row, Select, Table, type Paged } from '../lib/ui';
import { useMe } from './me';

export type Rules = { currency: string; tax: number; fee_percent: number; fee_fixed: number; shipping: number; margin: number };
export type PriceCheck = { left: number; margin: number; lowest: number | null; wanted: number | null; discounts: { percent: number; price: number; left: number; more: number | null }[] };
type Priced = { id: number; title: string; sku: string | null; price: string | null; currency: string | null; unit_cost: string | null; check: PriceCheck | null };
type Data = { ready: boolean; rules: Rules; count: { n: number; loss: number; low: number; missing: number }; page: Paged<Priced> };

const verdict = (c: PriceCheck, r: Rules) => (c.left < 0 ? <Pill tone="bad">Loses money</Pill> : c.margin < r.margin ? <Pill tone="wait">Below your goal</Pill> : <Pill tone="ok">Good</Pill>);

function RulesForm({ r, done }: { r: Rules; done?: () => void }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ currency: r.currency, tax: String(r.tax), fee_percent: String(r.fee_percent), fee_fixed: String(r.fee_fixed), shipping: String(r.shipping), margin: String(r.margin) }, errors);
    const field = (key: keyof Rules, label: string, hint: string) => <Field type="number" min={0} step="any" label={label} hint={hint} required {...f.at(key)} />;
    return (
        <Card title="Your fees and your goal">
            <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ method: 'PUT', path: '/prices/rules', body: { ...v, currency: v.currency.trim().toUpperCase() }, say: 'Saved', then: done }))}>
                <Grid min={230}>
                    <Field label="Currency" hint="Products in another currency are left out" required {...f.at('currency')} />
                    {field('tax', 'Tax inside your prices, %', '0 if your prices are without tax')}
                    {field('fee_percent', 'Shop and payment fees, %', 'Of the price the customer pays')}
                    {field('fee_fixed', 'Fixed fee for each piece', 'For example a payment fee')}
                    {field('shipping', 'Shipping and packing you pay', 'For each piece')}
                    {field('margin', 'Share that should stay, %', 'Your goal, after all costs and without tax')}
                </Grid>
                <Row><Button submit kind="main" busy={busy}>Save</Button>{done && <Button onClick={done}>Cancel</Button>}</Row>
            </form>
        </Card>
    );
}

function Costs({ list, rules, write }: { list: Priced[]; rules: Rules; write: boolean }) {
    const { send, busy, errors } = useSend();
    const [costs, setCosts] = useState<Record<number, string>>({});
    const changed = list.filter((p) => costs[p.id] !== undefined && costs[p.id] !== (p.unit_cost ?? ''));
    return (
        <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); send({ method: 'PUT', path: '/prices/costs', body: { costs: changed.map((p) => ({ id: p.id, cost: costs[p.id] === '' ? null : costs[p.id] })) }, say: 'Costs saved', then: () => setCosts({}) }); }}>
            <Table head={['Product', 'Your cost', 'Price', 'Stays for you', 'Price for your goal', '']} empty="No product fits."
                keys={list.map((x) => x.id)} rows={list.map((p) => [
                    <Link className="link" to={`/products/${p.id}`}>{p.title}</Link>,
                    write ? <input type="number" min={0} step="any" className="field max-w-32" aria-label={`Cost of ${p.title}`} value={costs[p.id] ?? p.unit_cost ?? ''} onChange={(e) => setCosts({ ...costs, [p.id]: e.target.value })} /> : money(p.unit_cost, p.currency),
                    money(p.price, p.currency), p.check ? `${money(p.check.left, p.currency)} (${number(p.check.margin)}%)` : <span className="text-mut">{p.currency !== rules.currency ? 'Other currency' : Number(p.price) > 0 ? 'Cost missing' : 'No price'}</span>,
                    p.check ? (p.check.wanted === null ? 'Fees are too high' : money(p.check.wanted, p.currency)) : '', p.check && verdict(p.check, rules),
                ])} />
            {Object.values(errors)[0] && <Note tone="bad">{Object.values(errors)[0]}</Note>}
            {write && <Button submit kind="main" busy={busy} disabled={!changed.length}>Save costs</Button>}
        </form>
    );
}

/** What stays of each price. The app advises; the owner changes prices in the shop. */
export function Prices() {
    const { can } = useMe();
    const [params, setParams] = useSearchParams();
    const show = params.get('show') ?? '';
    const [words, setWords] = useState(params.get('search') ?? '');
    const q = useGet<Data>(`/prices${search({ show, search: params.get('search'), page: params.get('page') })}`);
    const [edit, setEdit] = useState(false);
    const write = can('content.write');
    const set = (v: Record<string, string>) => setParams(Object.fromEntries(Object.entries({ show, search: params.get('search') ?? '', ...v }).filter(([, x]) => x)));
    return (
        <Page title="Price check" lead="See what stays for you after cost, fees, shipping and tax. A new price only reaches your shop after approval." back={['Products', '/products']}
            actions={write && q.data?.ready && !edit && <Button onClick={() => setEdit(true)}>Change fees and goal</Button>}>
            <Load q={q}>
                {(d) => !d.ready && !write ? <Card><Mut>Nobody has entered your fees yet.</Mut></Card> : !d.ready ? (
                    <><How steps={['Enter your fees and the share that should stay for you.', 'Enter what each product costs you.', 'Products that lose money come first. Change their price in your shop if you agree.']} /><RulesForm r={d.rules} /></>
                ) : (
                    <>
                        {edit && <RulesForm r={d.rules} done={() => setEdit(false)} />}
                        {d.count.loss > 0 && <Note tone="bad">{number(d.count.loss)} {d.count.loss === 1 ? 'product loses' : 'products lose'} money with every sale.</Note>}
                        <Card>
                            <form onSubmit={(e) => { e.preventDefault(); set({ search: words }); }}>
                                <Grid min={200}>
                                    <Field label="Search" value={words} onValue={setWords} placeholder="Name or code, then Enter" />
                                    <Select label="Show" value={show} onValue={(v) => set({ show: v })} options={[['', `All products (${number(d.count.n)})`], ['low', `Below your goal of ${number(d.rules.margin)}% (${number(d.count.low)})`], ['unknown', `Not checked yet (${number(d.count.missing)})`]]} />
                                </Grid>
                            </form>
                            <Costs key={`${show}-${params.get('page')}-${params.get('search')}`} list={d.page.data} rules={d.rules} write={write} />
                            <Pager page={d.page} go={(n) => set({ page: String(n) })} />
                            <Mut small>Variants with their own price are checked with the main price of the product. Open a product to change the price of one variant. Rent, wages and advertising are not included. Your costs are never sent to an AI.</Mut>
                        </Card>
                    </>
                )}
            </Load>
        </Page>
    );
}

/** A new price for one product. It goes to approval, and the limits of the owner count. */
type Variant = { id?: string; title: string; price: string | number | null };
function NewPrice({ id, start, currency, variants }: { id: number; start: string; currency: string | null; variants?: Variant[] | null }) {
    const { send, busy, errors } = useSend();
    const [variant, setVariant] = useState(variants?.[0]?.id ?? '');
    const [price, setPrice] = useState(variants ? String(variants[0]?.price ?? '') : start);
    const pick = (v: string) => { setVariant(v); setPrice(String(variants?.find((x) => x.id === v)?.price ?? '')); };
    return (
        <form className="flex flex-col gap-3" onSubmit={(e) => { e.preventDefault(); send({ path: `/prices/${id}`, body: { price, ...(variants && { variant }) }, say: 'Sent. It waits under Approvals.' }); }}>
            {variants && <Select label="Variant" value={variant} onValue={pick} hint="Counted with the cost you entered for the product" options={variants.map((v) => [v.id ?? '', `${v.title}, ${money(v.price, currency)}`])} />}
            <Field label={`New price${currency ? `, ${currency}` : ''}`} type="number" min={0.01} step="any" value={price} onValue={setPrice} error={errors.price} hint="Goes to your shop after approval" required />
            <Button submit busy={busy}>Ask for approval</Button>
        </form>
    );
}

/** On the page of one product. */
export function PriceCard({ p }: { p: { id: number; variants?: number | null; options?: Variant[] | null; variant_prices?: boolean; price_goes?: boolean; price: string | null; currency: string | null; unit_cost: string | null; prices: { ready: boolean; rules: Rules; check: PriceCheck | null } } }) {
    const { ready, rules, check: c } = p.prices;
    const { can, has } = useMe();
    const many = Number(p.variants) > 1 || !!p.options?.length;
    const change = can('content.write') && has('prices') && p.price_goes && (!many || p.variant_prices) && Number(p.price) > 0;
    const variants = many ? p.options : null;
    const m = (v: number | null) => (v === null ? 'Not possible' : money(v, p.currency));
    if (!ready || !c) {
        const why = !ready ? 'Enter your fees and what this product costs you to see what stays for you.' : p.currency !== rules.currency ? `Your fees are in ${rules.currency}, so this product cannot be checked.` : Number(p.price) > 0 ? 'Enter what this product costs you.' : 'This product has no price.';
        return <Card title="Price check"><Mut>{why}</Mut><Button to="/products/prices">Open the price check</Button>{change && <NewPrice key={p.price} id={p.id} start={p.price ?? ''} currency={p.currency} variants={variants} />}</Card>;
    }
    return (
        <Card title="Price check" action={verdict(c, rules)}>
            <p>{c.left < 0 ? <>You lose <b>{m(-c.left)}</b> with every piece.</> : <><b>{m(c.left)}</b> of {money(p.price, p.currency)} stays for you, {number(c.margin)}% without tax.</>}</p>
            <Table head={['Limit', 'Price']} rows={[['Lowest price without a loss', m(c.lowest)], [`Price for your goal of ${number(rules.margin)}%`, m(c.wanted)]]} />
            <b>If you give a discount</b>
            <Bullets items={c.discounts.map((d) => `${d.percent}% off, ${money(d.price, p.currency)}: ${d.left < 0 ? `you lose ${m(-d.left)} a piece.` : d.more === null ? 'nothing stays.' : `${m(d.left)} stays. You must sell ${number(d.more)}% more pieces to earn the same.`}`)} />
            <Mut small>This is arithmetic, not a forecast.</Mut>
            {change ? <NewPrice key={p.price} id={p.id} start={String(c.wanted !== null && c.margin < rules.margin ? c.wanted : p.price)} currency={p.currency} variants={variants} /> : <Mut small>Change the price in your shop if you agree.</Mut>}
            <Row><Button to="/products/prices">Costs and fees</Button>{has('profit') && <Button to={`/analytics/what-if?product=${p.id}`}>What if?</Button>}</Row>
        </Card>
    );
}
