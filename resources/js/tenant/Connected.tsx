import { useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { useGet } from '../lib/api';
import { day, many, money, number } from '../lib/format';
import { Button, Card, Grid, Line, Load, Mut, Page, Pill, Rows, Split, Table } from '../lib/ui';
import { PickProduct } from './shared';

type Data = {
    id: number; title: string; currency: string; cost: string | null; posts: number;
    suppliers: { name: string; price: number; currency: string; on: string | null; days: number | null }[];
    places: { store: string; pieces: number; stock: number | null }[]; ads: { from: string; name: string }[]; buyers: { people: number; again: number } | null;
    late: { supplier: string; days: number; due: number; ordered: boolean; products: number; items: { id: number; title: string; days: number; lost: number | null; currency: string }[]; lost: Record<string, number>; ads: number } | null;
};
const Missing = ({ children }: { children: string }) => <Line title={children}><Pill>Missing</Pill></Line>;

export function Connected() {
    const { id } = useParams();
    const go = useNavigate();
    const q = useGet<Data>(`/products/${id}/connected`);
    const [other, setOther] = useState(false);
    return (
        <Load q={q}>
            {(d) => (
                <Page title={d.title} lead="Everything about this product on one page, and what a late delivery would touch." back={['Product', `/products/${id}`]} actions={<Button onClick={() => setOther(!other)}>Look at another product</Button>}>
                    {other && <Card title="Another product"><PickProduct busy={false} action="Show" pick={(p) => { setOther(false); go(`/products/${p.id}/connected`); }} /></Card>}
                    <Split side={
                        <Card title="Where the lines come from">
                            <Rows><Line title="Orders, stock and ads"><Pill tone="ok">Measured</Pill></Line><Line title="Supplier and costs"><Pill tone="info">You or your invoices</Pill></Line><Line title="A late delivery"><Pill tone="wait">Estimated</Pill></Line></Rows>
                            <Mut small>Nothing is guessed. A line without facts says “Missing”.</Mut>
                        </Card>
                    }>
                        <Grid min={260}>
                            <Card title="Comes from">
                                <Rows>
                                    {d.suppliers.map((s) => <Line key={s.name} title={s.name} text={[`${money(s.price, s.currency)} each${s.on ? ` on ${day(s.on)}` : ''}`, s.days !== null && `takes about ${many(s.days, 'day')}`].filter(Boolean).join(', ')} />)}
                                    {!d.suppliers.length && <Missing>Supplier</Missing>}
                                    {d.cost !== null ? <Line title={`Costs ${money(d.cost, d.currency)}`} text="The cost you saved for this product" /> : <Missing>Cost of one piece</Missing>}
                                </Rows>
                                {!d.suppliers.length && <Button to="/documents">Upload an invoice</Button>}
                            </Card>
                            <Card title="Sold on"><Rows>{d.places.map((p) => <Line key={p.store} title={p.store} text={p.stock === null ? 'Stock is not counted' : `${number(p.stock)} in stock`}><b>{many(p.pieces, 'piece')}</b></Line>)}</Rows><Mut small>In the last 30 days.</Mut></Card>
                            <Card title="Advertised in">
                                {(d.ads.length > 0 || d.posts > 0) && <Rows>{d.ads.map((a) => <Line key={a.name} title={a.from} text={a.name} />)}{d.posts > 0 && <Line title={`${many(d.posts, 'post')} planned`} />}</Rows>}
                                {!d.ads.length && !d.posts && <Mut>No ad that was started here, and no planned post.</Mut>}
                                <Mut small>Ads you made at the platform itself do not say which product they are for.</Mut>
                            </Card>
                            <Card title="Bought by">
                                {d.buyers ? <Rows><Line title={many(d.buyers.people, 'person', 'people')} text="In the last 12 months" /><Line title={`${d.buyers.again}% bought again`} text="Anything in your shop" /></Rows> : <Mut>Fewer than 5 known buyers. Marketplaces do not say who bought.</Mut>}
                            </Card>
                        </Grid>
                        {d.late ? <Late l={d.late} /> : <Card title="If the supplier is late"><p>Upload an invoice with this product. Then you see what a late delivery would touch.</p></Card>}
                    </Split>
                </Page>
            )}
        </Load>
    );
}

function Late({ l }: { l: NonNullable<Data['late']> }) {
    const sums = Object.entries(l.lost).filter(([, v]) => v > 0);
    return (
        <Card title={`If ${l.supplier} is late by 2 weeks`}>
            <Mut>{l.ordered ? l.due > 0 ? `Your open order should come in ${many(l.due, 'day')}.` : 'Your open order should be here already. This counts from today.' : `You have no open order there. This counts as if you ordered today and it took ${many(l.due, 'day')}.`}</Mut>
            {l.items.length ? (
                <>
                    <Rows>
                        <Line title={`${many(l.items.length, 'product')} would be sold out`} text={`Of ${many(l.products, 'listing')} that come from there`} />
                        {sums.length > 0 && <Line title={`About ${sums.map(([c, v]) => money(v, c)).join(' and ')} of sales may be lost`} text="From the forecast for these days" />}
                        {l.ads > 0 && <Line title={`${many(l.ads, 'ad')} would pay for nothing`} text="Pause them in time under Campaigns, Ads" />}
                    </Rows>
                    <Table head={['Product', 'Days without stock', 'Sales that may be lost']} keys={l.items.map((i) => i.id)} rows={l.items.map((i) => [i.title, number(i.days), i.lost === null ? 'Price is missing' : money(i.lost, i.currency)])} />
                    <Button kind="main" to="/products/restock">See what to order</Button>
                </>
            ) : <p>Your stock would last. No product with a known forecast would be sold out.</p>}
        </Card>
    );
}
