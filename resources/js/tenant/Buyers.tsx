import { Link } from 'react-router-dom';
import { useGet } from '../lib/api';
import { day, many, money, number } from '../lib/format';
import { Bar, Button, Card, Grid, Load, Mut, Page, Split, Table } from '../lib/ui';
import { useMe } from './me';
import { AreaTabs } from './shared';

type Item = { id: number; title: string };
type Full = {
    since: string; weekdays: number[]; parts: number[]; best_day: number | null; best_part: number | null;
    countries: { known: number; list: { code: string; orders: number }[]; other: number }; value: { currency: string; middle: number };
    with_lines: number; several: number; pairs: { a: Item; b: Item; orders: number }[];
};
type Data = { days: number; orders: number; needed: number } & Partial<Full>;

const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
const PARTS = ['Night, 0 to 6', 'Morning, 6 to 12', 'Afternoon, 12 to 18', 'Evening, 18 to 24'];
const PART = ['at night', 'in the morning', 'in the afternoon', 'in the evening'];
const names = new Intl.DisplayNames(['en'], { type: 'region' });
const country = (code: string) => { try { return names.of(code) ?? code; } catch { return code; } };
const percent = (n: number, of: number) => `${Math.round((100 * n) / of)}%`;

function busiest(d: Full) {
    if (d.best_day === null && d.best_part === null) return 'Your orders are spread evenly. No day or time stands out.';
    return `Most people buy ${[d.best_day !== null && `on ${DAYS[d.best_day]}s`, d.best_part !== null && PART[d.best_part]].filter(Boolean).join(' and ')}. Plan your posts shortly before.`;
}

export function Buyers() {
    const { can } = useMe();
    const q = useGet<Data>('/analytics/buyers');
    return (
        <Page title="Your buyers" lead="When, where and how people buy from you. All orders together, never a single buyer.">
            <AreaTabs area="analytics" open="/analytics/buyers" />
            <Load q={q}>
                {(d) => {
                    if (d.since === undefined) return <Card title="Not enough orders yet"><Mut>{d.orders ? `${many(d.orders, 'order')} in the last ${d.days} days.` : 'No orders yet.'} From {d.needed} orders on, this page can show habits. Fewer would mislead you.</Mut><Button to="/connect">Look at your connections</Button></Card>;
                    const f = d as Data & Full;
                    const { known, list, other } = f.countries;
                    const chart = (labels: string[], counts: number[]) => labels.map((l, i) => <Bar key={l} label={l} value={counts[i]} max={Math.max(...counts)} text={`${many(counts[i], 'order')}, ${percent(counts[i], d.orders)}`} />);
                    return (
                        <>
                            <Mut>{many(d.orders, 'order')} since {day(f.since)}, without cancelled and refunded ones.</Mut>
                            <Card title="When people buy">
                                <p className="text-[17px]">{busiest(f)}</p>
                                <Grid min={260}>
                                    <div className="flex flex-col gap-3"><b>Day</b>{chart(DAYS, f.weekdays)}</div>
                                    <div className="flex flex-col gap-3"><b>Time of day</b>{chart(PARTS, f.parts)}</div>
                                </Grid>
                                {can('content.write') && <Button to="/studio/new">Write a post</Button>}
                            </Card>
                            <Split side={
                                <Card title="A usual order">
                                    <div><span className="text-[32px] leading-tight font-bold">{money(f.value.middle, f.value.currency)}</span><p>Half of your orders are smaller, half are larger.</p></div>
                                    {f.with_lines > 0 && <p><b>{percent(f.several, f.with_lines)}</b> of your orders have more than one piece.</p>}
                                </Card>
                            }>
                                <Card title="Where your buyers live">
                                    {list.map((c) => <Bar key={c.code} label={country(c.code)} value={c.orders} max={list[0].orders} text={`${many(c.orders, 'order')}, ${percent(c.orders, known)}`} />)}
                                    {!list.length ? <Mut>Not known yet. WooCommerce and Etsy send the country with each new or changed order. Shopify does not.</Mut>
                                        : <Mut small>{other > 0 && `${many(other, 'order')} from other countries. `}{known < d.orders && `The country is known for ${number(known)} of ${many(d.orders, 'order')}.`}</Mut>}
                                </Card>
                            </Split>
                            <Card title="Bought together">
                                <Table head={['Products', 'In the same order', '']} empty="No two products were bought together at least 3 times." keys={f.pairs.map((p) => `${p.a.id}-${p.b.id}`)} rows={f.pairs.map((p) => [
                                    <><Link className="link" to={`/products/${p.a.id}`}>{p.a.title}</Link> and <Link className="link" to={`/products/${p.b.id}`}>{p.b.title}</Link></>, many(p.orders, 'time'),
                                    can('content.write') && <Button to={`/studio/new?product=${p.a.id}&brief=${encodeURIComponent(`Show ${p.a.title.slice(0, 200)} together with ${p.b.title.slice(0, 200)}. Say how they fit together.`)}`} label={`Write a post about ${p.a.title} and ${p.b.title}`}>Write a post</Button>,
                                ])} />
                                {f.pairs.length > 0 && <Mut small>You can also offer them as a set in your shop, or name one in the text of the other.</Mut>}
                            </Card>
                        </>
                    );
                }}
            </Load>
        </Page>
    );
}
