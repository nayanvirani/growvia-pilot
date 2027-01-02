import { useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { day, many, money, number, when } from '../lib/format';
import { Button, Card, Field, Grid, Mut, Row, Select, Table } from '../lib/ui';
import { Score } from './shared';

type Line = { currency: string; orders: number; pieces: number | null; average: number | null; total: number; earlier: number; earlier_orders: number; points: number[] };
type Together = { currency: string; choices: string[]; day: string; orders: number; total: number; earlier: number; points: number[]; left_out: string[] };
export type SalesData = { together?: Together | null; comparable: boolean; days: number; step: number; dates: string[]; currencies: Line[]; from: string; to: string; refunds: { currency: string; total: number; cases: number }[] | null; discounts: { currency: string; total: number; orders: number; part: number; unknown: number }[] | null; best: { id: number | null; title: string; score: number | null; units: number; total: number; currency: string }[] };
export type Change = { id: number; title: string; changed_at: string; days: number; before: number | null; after: number };

const today = () => new Date().toLocaleDateString('en-CA');
const PERIODS: [number, string][] = [[7, '7 days'], [30, '30 days'], [91, '13 weeks']];

function compare(now: number, before: number) {
    if (!before) return 'Nothing was sold in the same time before';
    const part = Math.round((100 * (now - before)) / before);
    return part ? `${number(Math.abs(part))}% ${part > 0 ? 'more' : 'less'} than in the same time before` : 'The same as in the time before';
}

/** One bar for each day or week. The line above names the bar under the pointer or in focus. */
export function Columns({ dates, points, step, currency }: { dates: string[]; points: number[]; step: number; currency: string }) {
    const [at, setAt] = useState<number | null>(null);
    const top = Math.max(...points);
    const name = (i: number) => (step > 7 ? `4 weeks from ${day(dates[i])}` : step > 1 ? `Week from ${day(dates[i])}` : day(dates[i]));
    const move = (by: number) => setAt(Math.min(points.length - 1, Math.max(0, (at ?? (by > 0 ? -1 : points.length)) + by)));
    return (
        <div className="flex flex-col gap-1.5">
            <p className="min-h-6 text-sm" aria-live="polite">{at === null ? <span className="text-mut">Highest: {money(top, currency)}</span> : <><b>{money(points[at], currency)}</b> {name(at)}</>}</p>
            <div role="group" tabIndex={0} aria-label="Sales chart. Use the arrow keys to read each bar." className="border-edge flex h-40 border-b"
                onKeyDown={(e) => { if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') { e.preventDefault(); move(e.key === 'ArrowRight' ? 1 : -1); } }} onMouseLeave={() => setAt(null)} onBlur={() => setAt(null)}>
                {points.map((p, i) => (
                    <div key={dates[i]} className="flex h-full min-w-0 flex-1 items-end justify-center px-px" onMouseEnter={() => setAt(i)} onClick={() => setAt(i)}>
                        <div className={`w-full max-w-6 rounded-t ${at === i ? 'bg-navy' : 'bg-blue'}`} style={{ height: top && p ? `max(2px, ${(100 * p) / top}%)` : 0 }} />
                    </div>
                ))}
            </div>
            <div className="text-mut flex justify-between text-sm"><span>{day(dates[0])}</span><span>{step > 1 ? name(dates.length - 1) : dates.at(-1) === today() ? 'Today' : day(dates.at(-1)!)}</span></div>
            <details><summary className="link min-h-7 w-fit">Show as a table</summary><Table head={[step > 7 ? '4 weeks from' : step > 1 ? 'Week from' : 'Day', 'Sales']} rows={dates.map((d, i) => [day(d), money(points[i], currency)])} /></details>
        </div>
    );
}

type Choice = { brands: string[]; stores: { id: number; name: string }[]; products: { id: number; title: string }[] };

/** Everything stands in the address, so a view can be kept as a bookmark. */
function Filters({ sales, brands, stores, products }: { sales: SalesData } & Choice) {
    const [params, setParams] = useSearchParams();
    const own = params.has('from');
    const [open, setOpen] = useState(own);
    const [from, setFrom] = useState(sales.from);
    const [to, setTo] = useState(sales.to);
    const at = (change: Record<string, string>) => { const p = new URLSearchParams(params); for (const [k, v] of Object.entries(change)) { if (v) p.set(k, v); else p.delete(k); } return p; };
    const pick = (d: string) => { setOpen(false); setParams(at({ days: d, from: '', to: '' })); };
    return (
        <div className="flex flex-col gap-3">
            <Row>{PERIODS.map(([d, label]) => <Button key={d} kind={!own && !open && sales.days === d ? 'main' : 'plain'} onClick={() => pick(String(d))}>{label}</Button>)}<Button kind={own || open ? 'main' : 'plain'} onClick={() => setOpen(true)}>Choose dates</Button></Row>
            {open && (
                <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); setParams(at({ days: '', from, to })); }}>
                    <Field label="First day" type="date" value={from} onValue={setFrom} max={today()} required /><Field label="Last day" type="date" value={to} onValue={setTo} min={from} max={today()} required /><Button submit>Show</Button>
                </form>
            )}
            {(brands.length > 1 || stores.length > 1 || products.length > 0) && (
                <Grid min={200}>
                    {stores.length > 1 && <Select label="Shop" value={params.get('store') ?? ''} onValue={(v) => setParams(at({ store: v }))} options={[['', 'All shops'], ...stores.map((s): [string, string] => [String(s.id), s.name])]} />}
                    {brands.length > 1 && <Select label="Brand" value={params.get('brand') ?? ''} onValue={(v) => setParams(at({ brand: v, product: '' }))} options={[['', 'All brands'], ...brands.map((b): [string, string] => [b, b])]} />}
                    {products.length > 0 && <Select label="Product" value={params.get('product') ?? ''} onValue={(v) => setParams(at({ product: v, brand: '' }))} options={[['', 'All products'], ...products.map((p): [string, string] => [String(p.id), p.title])]} hint="What sold most in half a year" />}
                </Grid>
            )}
        </div>
    );
}

export function SalesCards({ sales, changes, ...choice }: { sales: SalesData; changes: Change[] } & Choice) {
    const branded = sales.refunds === null;
    const [params, setParams] = useSearchParams();
    const all = sales.together;
    return (
        <>
            <Card title="Sales">
                <Filters key={`${sales.from}${sales.to}`} sales={sales} {...choice} />
                {all && (
                    <div className="border-line flex flex-col gap-3 rounded-xl border p-4">
                        <div><b>All currencies together</b><p><span className="text-[32px] leading-tight font-bold">About {money(all.total, all.currency)}</span></p><p>{many(all.orders, 'order')}. {sales.comparable ? compare(all.total, all.earlier) : 'Your orders do not go back far enough to compare yet'}.</p></div>
                        {all.orders > 0 && <Columns key={`${sales.from}${sales.to}${all.currency}`} dates={sales.dates} points={all.points} step={sales.step} currency={all.currency} />}
                        <Grid min={200}><Select label="Add up in" value={all.currency} onValue={(v) => { const p = new URLSearchParams(params); p.set('in', v); setParams(p); }} options={all.choices.map((c): [string, string] => [c, c])} /></Grid>
                        <Mut small>Worked out with the rates of the European Central Bank from {day(all.day)}, also for older orders. Your bank uses other rates.{all.left_out.length > 0 && ` Without ${all.left_out.join(', ')}, because there is no rate for it.`}</Mut>
                    </div>
                )}
                {sales.currencies.filter((c) => c.orders || c.earlier_orders).map((c) => (
                    <div key={c.currency} className="flex flex-col gap-3">
                        <div><span className="text-[32px] leading-tight font-bold">{money(c.total, c.currency)}</span><p>{many(c.orders, 'order')}. {sales.comparable ? compare(c.total, c.earlier) : 'Your orders do not go back far enough to compare yet'}.</p>{c.orders > 0 && (c.pieces !== null || c.average !== null) && <p>{[c.pieces !== null && `${many(c.pieces, 'piece')} sold`, c.average !== null && `${money(c.average, c.currency)} for an average order`].filter(Boolean).join(', ')}.</p>}</div>
                        {c.orders > 0 && <Columns key={`${sales.from}${sales.to}`} dates={sales.dates} points={c.points} step={sales.step} currency={c.currency} />}
                    </div>
                ))}
                {!sales.currencies.some((c) => c.orders || c.earlier_orders) && <Mut>No orders in this time.</Mut>}
                {branded ? <Mut small>Only the chosen products are counted, not the delivery or what was given back.</Mut> : sales.refunds!.map((r) => <p key={r.currency}><b>Given back:</b> {money(r.total, r.currency)} in {many(r.cases, 'case')}</p>)}
                {sales.discounts?.map((x) => <div key={x.currency}><p><b>Discounts given:</b> {money(x.total, x.currency)} in {many(x.orders, 'order')}{x.orders > 0 && `, ${number(x.part)}% of the full price`}</p><Mut small>Coupons and discounts only, not prices you lowered.{x.unknown > 0 && ` For ${many(x.unknown, 'order')} the shop did not tell us.`}</Mut></div>)}
            </Card>
            {sales.best.length > 0 && (
                <Card title="Sold most often">
                    <Table head={['Product', 'Pieces', 'Sales', 'Listing score']} rows={sales.best.map((p) => [p.id ? <Link className="link" to={`/products/${p.id}`}>{p.title}</Link> : p.title, number(p.units), money(p.total, p.currency), p.score === null ? '' : <Score n={p.score} />])} />
                </Card>
            )}
            {changes.length > 0 && (
                <Card title="Did the new listings help?">
                    <Table head={['Product', 'New text since', 'Time compared', 'Pieces before', 'Pieces after']} rows={changes.map((c) => [<Link className="link" to={`/products/${c.id}`}>{c.title}</Link>, when(c.changed_at), many(c.days, 'day'), c.before === null ? 'Not known' : number(c.before), number(c.after)])} />
                    <Mut small>Counts pieces sold in the same number of days before and after. Seasons, prices and ads change sales too, so read small differences with care.</Mut>
                </Card>
            )}
        </>
    );
}
