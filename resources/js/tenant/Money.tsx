import { useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { download, search, useGet, useSend } from '../lib/api';
import { useForm } from '../lib/form';
import { day, many, money, number, when } from '../lib/format';
import { Bar, Bullets, Button, Card, CopyButton, Field, Grid, How, Line, Load, Mut, Note, Out, Page, Pager, Pill, Row, Rows, Select, Split, Table, Tile, type Paged, type Tone } from '../lib/ui';
import { useMe } from './me';
import { AreaTabs } from './shared';

/* ---------- profit ---------- */
type Check = { key: string; name: string; text: string; ok: boolean; link: string };
type ProfitData = {
    currency: string; days: number; from: string; pieces: number; sales: number; ready: boolean; checks: Check[]; lines: { key: string; name: string; amount: number }[]; profit: number | null;
    missing: { id: number; title: string; units: number }[]; missing_count: number; gone: string[]; weak: { id: number; title: string; units: number; margin: number; left: number }[]; other_orders: number; margin_goal: number;
};
/** A minus in front of the currency reads better than one behind it. */
const signed = (n: number, currency: string) => (n < 0 ? `− ${money(-n, currency)}` : money(n, currency));

export function Profit() {
    const { can } = useMe();
    const q = useGet<ProfitData>('/profit');
    return (
        <Page title="What stays in your pocket" lead={`From sales to profit, for the last ${q.data?.days ?? 30} days.`} actions={can('data.export') && q.data?.ready && <Button href={download('/profit/export')}>Export CSV</Button>}>
            <AreaTabs area="analytics" open="/analytics/profit" />
            <Load q={q}>
                {(d) => (
                    <>
                        {d.profit !== null && <Card><span>Profit after products, delivery, fees and ads</span><span className={`text-[36px] leading-tight font-bold ${d.profit < 0 ? 'text-bad' : ''}`}>{signed(d.profit, d.currency)}</span><Mut>{d.profit < 0 ? 'You spent more than you earned.' : `${number(Math.round((100 * d.profit) / d.sales))} of every 100 in sales stay with you.`}</Mut></Card>}
                        {!d.sales && <Card title="No sales yet"><Mut>No order in {d.currency} came in during the last {d.days} days. Connect your shop to see your profit here.</Mut><Row><Button to="/connect">Open your connections</Button></Row></Card>}
                        {d.sales > 0 && !d.ready && <Note tone="wait">You sold for <b>{money(d.sales, d.currency)}</b>. The profit is not shown yet, because something is missing. A figure without all costs would look too good.</Note>}
                        <Split side={
                            <>
                                <Card title="How complete is this?"><Rows>{d.checks.map((c) => <Line key={c.key} title={c.name} text={c.text}>{c.ok ? <Pill tone="ok">Complete</Pill> : <Button to={c.link} label={`Add: ${c.name}`}>Add</Button>}</Line>)}</Rows></Card>
                                {d.weak.length > 0 && <Card title="Least profit for each piece"><Rows>{d.weak.map((p) => <Line key={p.id} title={<Link className="link" to={`/products/${p.id}`}>{p.title}</Link>} text={`${number(p.margin)}% stays, ${many(p.units, 'piece')} sold`}><Button to={`/what-if?product=${p.id}`} label={`What if for ${p.title}`}>What if</Button></Line>)}</Rows><Mut small>Without ads. Your goal is {number(d.margin_goal)}%.</Mut></Card>}
                            </>
                        }>
                            {d.ready && (
                                <Card title="From sales to profit">
                                    <Table head={['', 'Amount', 'Of sales']} rows={[...d.lines, { key: 'profit', name: 'Profit', amount: d.profit! }].map((l) => { const strong = ['sales', 'profit'].includes(l.key); return [l.name, strong ? <b>{signed(l.amount, d.currency)}</b> : signed(l.amount, d.currency), `${number(Math.round((100 * Math.abs(l.amount)) / d.sales))}%`]; })} />
                                </Card>
                            )}
                            {d.missing_count > 0 && (
                                <Card title={`Cost missing for ${many(d.missing_count, 'sold product')}`} action={<Button kind="main" to="/products/prices?show=unknown">Enter costs</Button>}>
                                    <Rows>{d.missing.map((m) => <Line key={m.id} title={<Link className="link" to={`/products/${m.id}`}>{m.title}</Link>} text={`${many(m.units, 'piece')} sold`} />)}</Rows>
                                    {d.missing_count > d.missing.length && <Mut small>And {number(d.missing_count - d.missing.length)} more.</Mut>}
                                </Card>
                            )}
                            <Card title="How it is counted">
                                <Bullets items={['Cancelled and refunded orders are already left out of the sales.', 'The cost of products is what you enter today, also for older orders.', 'Delivery and fees use the rates you entered under “Check your prices”.', 'Rent, salaries and your own time are not included.', ...(d.gone.length ? [`Sales of products that are no longer in your list are left out, because their cost is not known: ${d.gone.join(', ')}.`] : []), ...(d.other_orders ? [`${many(d.other_orders, 'order')} in another currency than ${d.currency} ${d.other_orders === 1 ? 'is' : 'are'} not included.`] : [])]} />
                                <Mut small>These figures stay in your workspace. They are never sent to an AI.</Mut>
                            </Card>
                        </Split>
                    </>
                )}
            </Load>
        </Page>
    );
}

/* ---------- by channel ---------- */
type ChannelRow = { id: number; name: string; file: boolean; as_of: string | null; orders: number; real_fees: boolean; missing: number; empty: number; sales: number; lost: number; returned: number; tax: number; goods: number; delivery: number; fees: number; profit: number | null; share: number | null };
const COSTS: [keyof ChannelRow, string][] = [['lost', 'Products no longer in your list'], ['returned', 'Money given back'], ['tax', 'Tax inside the prices'], ['goods', 'Cost of products'], ['delivery', 'Delivery'], ['fees', 'Fees']];

export function ByChannel() {
    const q = useGet<{ currency: string; days: number; ready: boolean; channels: ChannelRow[] }>('/profit/channels');
    return (
        <Page title="Which channel earns the most?" lead={`The last ${q.data?.days ?? 30} days, before ads.`}>
            <AreaTabs area="analytics" open="/analytics/channels" />
            <Load q={q}>
                {(d) => {
                    const known = d.channels.filter((c) => c.profit !== null);
                    const most = [...d.channels].sort((a, b) => b.sales - a.sales)[0];
                    const signedCost = (n: number) => (n ? signed(-n, d.currency) : '');
                    if (!d.channels.length) return <Card title="No sales yet"><Mut>No order in {d.currency} came in during the last {d.days} days. Connect a shop or upload an order report.</Mut><Row><Button to="/connect" kind="main">Open your connections</Button></Row></Card>;
                    return (
                        <>
                            {!d.ready && <Note tone="wait">Enter your fees and delivery costs first. Then you see what stays. <Link className="font-bold underline" to="/products/prices">Enter them</Link></Note>}
                            {known.length > 1 && known.length === d.channels.length && <Card title={`${known[0].name} brings the most profit`}><Mut>{most.id === known[0].id ? 'It also has the most sales.' : `${most.name} has the most sales, but less of them stays with you.`}</Mut></Card>}
                            <Card title="From sales to profit">
                                <Table head={['Channel', 'Orders', 'Sales', ...COSTS.filter(([k]) => d.channels.some((c) => c[k])).map(([, n]) => n), 'Profit before ads']} keys={d.channels.map((c) => c.id)} rows={d.channels.map((c) => [
                                    <>{c.name}<span className="text-mut block text-sm font-normal">{c.file ? 'Report of ' : 'Read '}{when(c.as_of)}</span></>, number(c.orders), money(c.sales, d.currency), ...COSTS.filter(([k]) => d.channels.some((x) => x[k])).map(([k]) => signedCost(c[k] as number)),
                                    c.profit !== null ? <b className={c.profit < 0 ? 'text-bad' : ''}>{signed(c.profit, d.currency)}</b> : c.missing ? <Link className="link" to="/products/prices?show=unknown">{many(c.missing, 'cost')} missing</Link> : c.empty ? 'Orders without products' : 'Fees missing',
                                ])} />
                            </Card>
                            <Grid>
                                {known.some((c) => c.share !== null) && <Card title="Of every 100 in sales you keep">{known.filter((c) => c.share !== null).map((c) => <Bar key={c.id} label={c.name} value={Math.max(0, c.share!)} max={100} text={number(c.share!)} />)}</Card>}
                                <Card title="How it is counted"><Bullets items={['Cancelled and returned orders are left out of the sales.', d.channels.some((c) => c.real_fees) ? 'Fees come from the report of the marketplace where it names them. Elsewhere the rates you entered count.' : 'Fees and delivery use the rates you entered under “Check your prices”.', 'The cost of a returned product still counts, because it is often not sold again.', `Only orders in ${d.currency} are counted.`]} /></Card>
                            </Grid>
                        </>
                    );
                }}
            </Load>
        </Page>
    );
}

/* ---------- what if ---------- */
type Case = { price: number; cost: number | null; units: number };
type Month = { sales: number; tax: number; goods: number; fees: number; ads: number; profit: number };
type Plan = { product: { id: number; title: string; currency: string }; ready: boolean; same_currency: boolean; can_change: boolean; now: Case; new: Case & { full: number; discount: number; ads: number; stock: number | null }; result: { now: Month; new: Month; need: number | null; loses: boolean; stock: { days: number | null; missing: number; left: number; tied: number } | null } | null };
type Forecast = { why: string | null; currency?: string; weeks?: number; orders?: number; low: number | null; likely: number | null; high: number | null };

export function OwnFigures() {
    const [params, setParams] = useSearchParams();
    const f = Object.fromEntries(params) as Record<string, string>;
    const [words, setWords] = useState('');
    const [find, setFind] = useState('');
    const list = useGet<{ page: Paged<{ id: number; title: string }> }>(`/products${search({ search: find })}`).data?.page.data ?? [];
    const q = useGet<{ plan: Plan | null; forecast: Forecast }>(`/what-if${search(f)}`);
    const plan = q.data?.plan;
    const options: [string | number, string][] = [['', 'Choose a product'], ...(plan && !list.some((p) => p.id === plan.product.id) ? [[plan.product.id, plan.product.title] as [number, string]] : []), ...list.map((p): [number, string] => [p.id, p.title])];
    return (
        <Page title="Your own figures" lead="Enter a price, a discount, ads and pieces yourself, and see what is left." back={['What if?', '/what-if']}>
            <Card title="Choose a product">
                <Grid min={240}>
                    <form onSubmit={(e) => { e.preventDefault(); setFind(words); }}><Field label="Search" value={words} onValue={setWords} placeholder="Name, then Enter" /></form>
                    <Select label="Product" value={f.product ?? ''} onValue={(v) => setParams(v ? { product: v } : {})} options={options} />
                </Grid>
            </Card>
            <Load q={q}>
                {(d) => (
                    <>
                        {d.plan && <Try key={`${d.plan.product.id}`} p={d.plan} go={(v) => setParams({ product: String(d.plan!.product.id), ...v }, { replace: true })} />}
                        <Next f={d.forecast} />
                    </>
                )}
            </Load>
        </Page>
    );
}

function Try({ p, go }: { p: Plan; go: (v: Record<string, string>) => void }) {
    const { can, has } = useMe();
    const { send, busy, errors } = useSend();
    const f = useForm({ price: String(p.new.full || ''), discount: p.new.discount ? String(p.new.discount) : '', ads: p.new.ads ? String(p.new.ads) : '', stock: p.new.stock === null ? '' : String(p.new.stock), cost: p.new.cost === null ? '' : String(p.new.cost), units: String(p.new.units) });
    const c = p.product.currency;
    if (!p.ready) return <Card title={p.product.title}><Mut>Enter your fees once. Then you can calculate with every product.</Mut><Button kind="main" to="/products/prices">Enter your fees</Button></Card>;
    if (!p.same_currency) return <Card title={p.product.title}><Mut>Your fees are in another currency than this product, so it cannot be calculated.</Mut></Card>;
    const r = p.result;
    const more = r && r.need !== null ? r.need - p.now.units : 0;
    return (
        <Split side={
            <Card title={p.product.title}>
                <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => go({ price: v.price, cost: v.cost, units: v.units, ...(v.discount ? { discount: v.discount } : {}), ...(v.ads ? { ads: v.ads } : {}), ...(v.stock ? { stock: v.stock } : {}) }))}>
                    <Field label={`Price, ${c}`} type="number" min={0.01} step="any" hint={`Now ${money(p.now.price, c)}`} {...f.at('price')} required />
                    <Field label="Discount, % (optional)" type="number" min={0} max={95} step="any" hint={p.new.discount ? `Buyers pay ${money(p.new.price, c)}` : 'A coupon or an offer'} {...f.at('discount')} />
                    <Field label={`Your cost of one piece, ${c}`} type="number" min={0} step="any" {...f.at('cost')} required />
                    <Field label="Pieces sold in a month" type="number" min={0} step="1" hint={`${many(p.now.units, 'piece')} in the last 30 days`} {...f.at('units')} required />
                    <Field label={`Extra money for ads in a month, ${c} (optional)`} type="number" min={0} step="any" hint="On top of what you spend today" {...f.at('ads')} />
                    <Field label="Pieces in stock (optional)" type="number" min={0} step="1" {...f.at('stock')} />
                    <Button submit kind="main">Calculate</Button>
                </form>
            </Card>
        }>
            <Card title="What it means in a month">
                {r ? (
                    <>
                        <Table head={['', 'Now', 'With your change']} rows={([['Sales', 'sales'], ['Tax', 'tax'], ['Cost of products', 'goods'], ['Delivery and fees', 'fees'], ['Extra ads', 'ads'], ['Profit', 'profit']] as [string, keyof Month][]).filter(([, k]) => (k !== 'tax' && k !== 'ads') || r.now[k] || r.new[k]).map(([name, k]) => [name, signed(r.now[k], c), k === 'profit' ? <b>{signed(r.new[k], c)}</b> : signed(r.new[k], c)])} />
                        {r.loses ? <Note tone="bad">You would lose money with every piece.</Note> : r.need !== null && (p.new.price !== p.now.price || p.new.ads > 0) && (more < 0 ? <Note tone="ok">You could sell up to <b>{many(-more, 'piece')} fewer</b> and still earn as much as today.</Note> : more > 0 ? <Note tone="wait">You must sell <b>{many(more, 'piece')} more</b> to earn as much as today.</Note> : <Note>About the same number of pieces brings what you earn today.</Note>)}
                        {r.stock && (r.stock.missing ? <Note tone="wait">Your stock lasts about <b>{many(r.stock.days ?? 0, 'day')}</b>. For this plan you need <b>{many(r.stock.missing, 'piece')} more</b>, or you sell less than shown here.</Note> : <p>Your stock is enough{r.stock.days !== null && ` for about ${many(r.stock.days, 'day')}`}. After a month {many(r.stock.left, 'piece')} are left, which cost you {money(r.stock.tied, c)}.</p>)}
                        {!p.now.units && <Mut>Nothing was sold in the last 30 days. Enter how many pieces you expect.</Mut>}
                        {can('content.write') && has('prices') && p.can_change && !p.new.discount && p.new.price !== p.now.price && !r.loses && <Row><Button kind="main" busy={busy} onClick={() => send({ path: `/prices/${p.product.id}`, body: { price: p.new.price }, say: 'Sent. It waits under Approvals.' })}>Ask for approval of {money(p.new.price, c)}</Button>{errors.price && <span className="text-bad text-sm">{errors.price}</span>}</Row>}
                        <Mut small>This is arithmetic. Nobody knows how buyers react to a new price or an ad. What you spend on ads today is not included.</Mut>
                    </>
                ) : <Mut>Enter what one piece costs you and press Calculate.</Mut>}
            </Card>
        </Split>
    );
}

function Next({ f }: { f: Forecast }) {
    if (f.why) return <Card title="Sales in the next 30 days"><Mut>{f.why}</Mut></Card>;
    const m = (v: number | null) => money(v, f.currency);
    return (
        <Card title="Sales in the next 30 days, if nothing changes">
            <Grid min={200}>
                <Tile name="If it goes badly" value={m(f.low)} text="About 1 of 10 months is worse" />
                <Tile name="Most likely" value={m(f.likely)} text="The last 4 weeks count most" />
                <Tile name="If it goes well" value={m(f.high)} text="About 1 of 10 months is better" />
            </Grid>
            <Mut small>An estimate from {many(f.orders ?? 0, 'order')} in {many(f.weeks ?? 0, 'week')}. It does not know about new products, or ads that start or end. The Forecast page shows whether the time of the year is in it.</Mut>
        </Card>
    );
}

/* ---------- ads ---------- */
type Total = { currency: string | null; spend: number; week_spend: number; sales: number | null; results: number | null; return: number | null; week_return: number | null; planned: number | null };
type Campaign = { id: number; from_name: string; from?: string; to?: string; ref?: string; on?: boolean; budget?: number | null; name: string; source: string; currency: string; spend: number; sales?: number; clicks?: number; return: number | null; state: 'good' | 'fair' | 'bad' | 'unknown' };
type Fix = { source: string; campaign: string; what: 'off' | 'on' | 'budget'; budget?: number };
type Started = { id: number; source: string; campaign: string; name: string; currency: string; budget: number; until: string; on: boolean };
type Spot = { from: string; name: string; share: number; spend: number; results: number; return: number | null; say: 'weak' | 'strong' | null; currency: string | null };
type Bid = { word: string; campaign: string; bid: number; better: number; return: number; currency: string | null };
type AdsData = { can_start: string[]; started: Started[]; found: { from: string; word: string; campaign: string; clicks: number; spend: number; results: number; currency: string | null }[]; places: Spot[]; bids: Bid[]; new_customers: { new: number | null; why: string | null; cost?: number | null; few?: boolean; currency: string | null } | null; wasted: { from: string; word: string; campaign: string; clicks: number; spend: number; currency: string | null }[]; connected: boolean; read_at: string | null; totals: Total[]; plan: { amount: number; currency: string } | null; warnings: { key: string; level: 'bad' | 'wait' | 'ok'; title: string; text: string; steps: string[]; fix: Fix | null }[]; campaigns: Campaign[]; can_change: string[]; ads_up: number };
const LEVEL: Record<string, [string, Tone]> = { bad: ['Losing money', 'bad'], wait: ['Look at this', 'wait'], ok: ['Chance', 'ok'] };
const STATE: Record<Campaign['state'], [string, Tone]> = { good: ['Good', 'ok'], fair: ['Thin', 'wait'], bad: ['Bad', 'bad'], unknown: ['Not counted', 'off'] };

export function Ads() {
    const { can } = useMe();
    const q = useGet<AdsData>('/ads');
    const { send, busy } = useSend();
    const go = useNavigate();
    const [open, setOpen] = useState<Campaign | null>(null);
    const change = (fix: Fix) => send({ path: '/ads/change', body: fix, say: 'Ready. Approve it, then your ad account is changed.', then: () => { setOpen(null); if (can('approvals.review')) go('/approvals?show=ads'); } });
    return (
        <Page title="Ads" lead="Meta, Google and your marketplaces in one place. You get a notice when something is wrong." actions={can('content.write') && !!q.data?.can_start.length && <Button kind="main" to="/campaigns/ads/new">Start an ad</Button>}>
            <AreaTabs area="campaigns" open="/campaigns/ads" />
            <Row><Button to="/campaigns/ads/tired">Ads that get tired</Button><Button to="/campaigns/ads/which">Which ad sold?</Button></Row>
            <Load q={q}>
                {(d) => !d.connected && !d.campaigns.length ? (
                    <Card title="Connect an ad account"><p>Then you see here what your ads cost and bring.</p><Row><Button kind="main" to="/connect/meta">Connect Meta</Button><Button to="/connect/google">Connect Google</Button><Button to="/connect/amazonads">Connect Amazon ads</Button></Row><Mut>Do you advertise on Flipkart, Meesho or another marketplace? <Link className="link" to="/connect">Upload its ads report</Link>.</Mut><Mut small>Nothing is changed in your ad account without your approval.</Mut></Card>
                ) : (
                    <>
                        {d.totals.map((t) => (
                            <Grid key={t.currency} min={220}>
                                <Tile name="Spent in 30 days" value={money(t.spend, t.currency)} text={t.planned ? `of ${money(t.planned, t.currency)} planned` : `${money(t.week_spend, t.currency)} in the last 7 days`} />
                                <Tile name="Sales from ads" value={t.sales === null ? 'Not counted' : money(t.sales, t.currency)} text="As counted by each ad account" />
                                <Tile name="For each 1 spent" value={t.return === null ? 'Not known' : money(t.return, t.currency)} text={t.week_return === null ? 'No sales are reported' : `${money(t.week_return, t.currency)} in the last 7 days`} />
                                <Tile name="Cost for one sale" value={t.results ? money(Math.round(t.spend / t.results), t.currency) : 'Not known'} text={t.results === null ? 'No sales are reported' : many(Math.round(t.results), 'sale')} />
                            </Grid>
                        ))}
                        {!d.totals.length && <Card><Mut>No ad ran in the last 30 days.</Mut></Card>}
                        {d.new_customers && <Card title="What one new customer costs">
                            {d.new_customers.new === null ? <Mut>{d.new_customers.why}.</Mut> : <p><span className="text-[28px] leading-tight font-bold">{d.new_customers.cost == null ? 'Not known' : money(d.new_customers.cost, d.new_customers.currency)}</span><br />{many(d.new_customers.new, 'person', 'people')} bought for the first time in 30 days.{d.new_customers.few && ' That is too few to work out a cost.'}</p>}
                            {d.new_customers.new !== null && <Mut small>All ad spending divided by all new customers. Some of them came without an ad, and some ads reached old customers, so compare it from month to month.</Mut>}
                        </Card>}
                        {d.warnings.length > 0 && (
                            <Card title="Needs attention">
                                <Rows>{d.warnings.map((w) => <li key={w.key} className="flex flex-col gap-2 py-3.5 first:pt-0 last:pb-0"><Row between><b className="min-w-0 flex-[1_1_240px] break-words">{w.title}</b><Pill tone={LEVEL[w.level][1]}>{LEVEL[w.level][0]}</Pill></Row><Mut>{w.text}</Mut><details><summary className="link min-h-7 w-fit">Show me what to do</summary><ol className="flex list-decimal flex-col gap-1 pt-2 pl-5">{w.steps.map((s) => <li key={s}>{s}</li>)}</ol></details>{w.fix && can('content.write') && d.can_change.includes(w.fix.source) && <Row><Button disabled={busy} onClick={() => change(w.fix!)} label={`${fixName(w.fix)}: ${w.title}`}>{fixName(w.fix)}</Button></Row>}</li>)}</Rows>
                            </Card>
                        )}
                        {d.wasted.length > 0 && (
                            <Card title="Searches that cost money and brought nothing" action={<CopyButton value={d.wasted.map((w) => `"${w.word}"`).join('\n')}>Copy all</CopyButton>}>
                                <Table head={['People searched for', 'Campaign', 'From', 'Clicks', 'Spent']} rows={d.wasted.map((w) => [w.word, w.campaign, w.from, number(w.clicks), money(w.spend, w.currency)])} />
                                <Mut small>30 days, at least 10 clicks and no result. Leave out words that fit your shop. For the others open your ad account, go to the campaign, then to its negative keywords, and paste them there. The app changes nothing.</Mut>
                            </Card>
                        )}
                        {d.found.length > 0 && (
                            <Card title="Searches that bring sales" action={<CopyButton value={d.found.map((w) => `"${w.word}"`).join('\n')}>Copy all</CopyButton>}>
                                <Table head={['People searched for', 'Campaign', 'From', 'Clicks', 'Spent', 'Sales']} rows={d.found.map((w) => [w.word, w.campaign, w.from, number(w.clicks), money(w.spend, w.currency), number(w.results)])} />
                                <Mut small>30 days, at least 2 sales. Add them as keywords of their own, so that you can give them their own bid. Open your ad account, go to the campaign, then to its keywords, and paste them there. Leave out words that are already there.</Mut>
                            </Card>
                        )}
                        {d.places.length > 0 && (
                            <Card title="Where your ads were shown">
                                <Table head={['Place', 'From', 'Spent', 'Share', 'For each 1', '']} rows={d.places.map((p) => [p.name, p.from, money(p.spend, p.currency), `${number(p.share)}%`, p.return === null ? '' : money(p.return, p.currency), p.say && <Pill tone={p.say === 'weak' ? 'wait' : 'ok'}>{p.say === 'weak' ? 'Brings little' : 'Works well'}</Pill>])} />
                                <Mut small>30 days, compared inside each ad account. If a place brings little: at Google open the settings of the campaign and its networks, at Meta open the ad set and its placements, and take it out. Look again after two weeks. With few sales this can be chance.</Mut>
                            </Card>
                        )}
                        {d.bids.length > 0 && (
                            <Card title="Bids to look at">
                                <Table head={['Keyword', 'Campaign', 'Bid now', 'Try', 'For each 1', 'Why']} rows={d.bids.map((b) => [b.word, b.campaign, money(b.bid, b.currency), <b>{money(b.better, b.currency)}</b>, money(b.return, b.currency), b.better < b.bid ? 'Costs more than it brings' : 'Sells well, but others bid more'])} />
                                <Mut small>Only Google campaigns where you set the bids yourself. Everywhere else Google and Meta set them. Change one keyword at a time in Google Ads and look again after a week. The app changes nothing.</Mut>
                            </Card>
                        )}
                        {d.totals.length > 0 && !d.warnings.length && <Note tone="ok">Nothing needs your attention.</Note>}
                        {open && <ChangeAd key={open.id} c={open} up={d.ads_up} busy={busy} change={change} close={() => setOpen(null)} />}
                        {d.started.length > 0 && <Card title="Started from here"><Rows>{d.started.map((s) => <Line key={s.id} title={s.name} text={`${s.source === 'meta_ads' ? 'Meta' : 'Google'}, ${money(s.budget, s.currency)} a day until ${day(s.until)}${s.on ? '' : '. Switched off'}`}>{can('content.write') && d.can_change.includes(s.source) && <Button disabled={busy} onClick={() => change({ source: s.source, campaign: s.campaign, what: s.on ? 'off' : 'on' })} label={`Switch ${s.on ? 'off' : 'on'} ${s.name}`}>{s.on ? 'Switch it off' : 'Switch it on'}</Button>}</Line>)}</Rows><Mut small>A new campaign shows figures after its first visitors. Google and Meta check it first.</Mut></Card>}
                        {d.campaigns.length > 0 && <Card title="All campaigns"><Table head={['Campaign', 'From', 'Spent', 'Sales', 'For each 1', 'State', ...(edits(d) ? [''] : [])]} keys={d.campaigns.map((c) => c.id)} rows={d.campaigns.map((c) => [c.name, <>{c.from_name}{c.from && <span className="text-mut block text-sm">{c.from} to {c.to}</span>}</>, money(c.spend, c.currency), c.state === 'unknown' ? '' : money(c.sales ?? 0, c.currency), c.return === null ? '' : money(c.return, c.currency), c.on === false ? <Pill>Switched off</Pill> : <Pill tone={STATE[c.state][1]}>{STATE[c.state][0]}</Pill>, ...(edits(d) ? [can('content.write') && c.ref && d.can_change.includes(c.source) && <Button onClick={() => { setOpen(c); window.scrollTo({ top: 0, behavior: 'smooth' }); }} label={`Change ${c.name}`}>Change</Button>] : [])])} /></Card>}
                        {can('content.write') && <Budget key={d.plan?.amount ?? ''} d={d} />}
                        <Mut small>{d.read_at && <>Read {when(d.read_at)}. </>}Several accounts can count the same order, so the real total may be lower. “Good” means at least 2 in sales for each 1 spent. Whether you earn with it depends on your costs: see <Link className="link" to="/analytics/profit">Profit</Link>.</Mut>
                    </>
                )}
            </Load>
        </Page>
    );
}

const edits = (d: AdsData) => d.can_change.length > 0;
const fixName = (f: Fix) => (f.what === 'off' ? 'Switch it off' : f.what === 'on' ? 'Switch it on' : `Ask for ${number(f.budget ?? 0)} a day`);

function ChangeAd({ c, up, busy, change, close }: { c: Campaign; up: number; busy: boolean; change: (f: Fix) => void; close: () => void }) {
    const [amount, setAmount] = useState(c.budget ? String(c.budget) : '');
    const base = { source: c.source, campaign: c.ref! };
    return (
        <Card title={`Change “${c.name}”`} action={<Button onClick={close}>Close</Button>}>
            <p>It is {c.on ? 'on' : 'off'} now{c.budget ? <>, with a daily budget of <b>{money(c.budget, c.currency)}</b></> : ''}.</p>
            {c.budget ? (
                <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); change({ ...base, what: 'budget', budget: Number(amount) }); }}>
                    <div className="max-w-xs"><Field label="New daily budget" type="number" min={0.01} step="any" value={amount} onValue={setAmount} hint={`At most ${number(up)}% more at one time. That is your limit.`} required /></div>
                    <Row><Button submit kind="main" disabled={busy || Number(amount) === c.budget}>Ask for this budget</Button><Button disabled={busy} onClick={() => change({ ...base, what: c.on ? 'off' : 'on' })}>{c.on ? 'Switch the campaign off' : 'Switch the campaign on'}</Button></Row>
                </form>
            ) : (
                <><Mut>Its budget is set somewhere else, for example in each ad set. Change it in your ad account.</Mut><Row><Button kind="main" disabled={busy} onClick={() => change({ ...base, what: c.on ? 'off' : 'on' })}>{c.on ? 'Switch the campaign off' : 'Switch the campaign on'}</Button></Row></>
            )}
            <Mut small>Nothing happens before it is approved. You can undo it later under Approvals.</Mut>
        </Card>
    );
}

function Budget({ d }: { d: AdsData }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ amount: d.plan ? String(d.plan.amount) : '', currency: d.plan?.currency ?? d.totals[0]?.currency ?? 'INR' }, errors);
    return (
        <Card title="What do you want to spend in 30 days?">
            <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ method: 'PUT', path: '/ads/plan', body: { amount: v.amount === '' ? null : v.amount, currency: v.currency.trim().toUpperCase() }, say: 'Saved' }))}>
                <Grid min={200}><Field label="Amount" type="number" min={1} step="any" {...f.at('amount')} hint="Leave empty for no plan" /><Field label="Currency" {...f.at('currency')} required /></Grid>
                <Row><Button submit busy={busy}>Save</Button><Mut small>You get a notice when the ads spend faster. It does not change or stop them.</Mut></Row>
            </form>
        </Card>
    );
}

/* ---------- product pages ---------- */
type Listed = { id: number; title: string; visits: number | null; sold: number; checked: boolean; count: number; reason: string | null; level: string | null };
type Finding = { key: string; level: 'high' | 'medium'; name: string; why: string; todo: string; text: boolean };
type Reviewed = { id: number; title: string; url: string | null; visits: number | null; sold: number; checked_at: string | null; findings: Finding[]; good: string[] };

export function ProductPages() {
    const { can } = useMe();
    const [params, setParams] = useSearchParams();
    const [words, setWords] = useState(params.get('search') ?? '');
    const [waiting, setWaiting] = useState<number | null>(null);
    // While pages are being read, look again until fewer are left or a minute is over.
    const q = useGet<{ page: Paged<Listed>; due: number; visits: boolean }>(`/product-pages${search({ search: params.get('search'), page: params.get('page') })}`, () => (waiting && Date.now() < waiting ? 4000 : false));
    const { send, busy } = useSend();
    return (
        <Page title="Why do visitors not buy?" lead="Your product pages, read the way a customer does." back={['Products', '/products']}
            actions={can('content.write') && !!q.data?.due && <Button kind="main" busy={busy} onClick={() => send({ path: '/product-pages', say: 'Reading the pages. The results appear here.', then: () => setWaiting(Date.now() + 60_000) })}>Check {many(q.data.due, 'page')}</Button>}>
            <How steps={['Press the button. The app reads the pages with the most visits first, up to 10 at a time.', 'Open a page to see what is missing and what to do.', 'Let the agent write a better text, or make a task for the rest.']} />
            <Load q={q}>
                {(d) => (
                    <>
                        {!d.visits && <Note>Connect Google Analytics to see how many people open each page. <Link className="font-bold underline" to="/connect/google">Connect</Link></Note>}
                        <Card>
                            <form className="max-w-sm" onSubmit={(e) => { e.preventDefault(); setParams(words ? { search: words } : {}); }}><Field label="Search" value={words} onValue={setWords} placeholder="Name, then Enter" /></form>
                            <Table head={['Product', 'Views, 30 days', 'Pieces sold', 'Main reason', '']} empty="No product with a public page. Connect your shop first." keys={d.page.data.map((p) => p.id)}
                                rows={d.page.data.map((p) => [p.title, p.visits === null ? 'Not known' : number(p.visits), number(p.sold), !p.checked ? <span className="text-mut">Not checked yet</span> : p.reason ? <><Pill tone={p.level === 'high' ? 'bad' : 'wait'}>{many(p.count, 'point')}</Pill> {p.reason}</> : <Pill tone="ok">Nothing important</Pill>, <Button to={`/products/pages/${p.id}`} label={`Open the check of ${p.title}`}>Open</Button>])} />
                            <Pager page={d.page} go={(n) => setParams({ ...Object.fromEntries(params), page: String(n) })} />
                        </Card>
                    </>
                )}
            </Load>
        </Page>
    );
}

export function ProductPage() {
    const { id } = useParams();
    const { can, has } = useMe();
    const edit = can('content.write');
    const q = useGet<Reviewed>(`/product-pages/${id}`);
    const { send, now, busy } = useSend();
    const [made, setMade] = useState<string[]>([]);
    const check = `/product-pages/${id}`;
    return (
        <Load q={q}>
            {(p) => (
                <Page title={p.title} back={['Product pages', '/products/pages']} lead={p.url ? <Out to={p.url}>See the page</Out> : 'This product has no public page'} actions={edit && p.url && <Button kind="main" busy={now === check} onClick={() => send({ path: check, say: 'Page read' })}>{p.checked_at ? 'Check again' : 'Check this page'}</Button>}>
                    <Grid min={220}>
                        <Tile name="Views" value={p.visits === null ? 'Not known' : number(p.visits)} text={p.visits === null ? 'Needs Google Analytics' : 'In the last 30 days'} />
                        <Tile name="Pieces sold" value={number(p.sold)} text="In the last 30 days" />
                        <Tile name="Points to improve" value={p.checked_at ? number(p.findings.length) : 'Not checked'} text={p.checked_at ? `Checked ${when(p.checked_at)}` : 'Press the button above'} />
                    </Grid>
                    {p.checked_at && (
                        <Split side={p.good.length > 0 && <Card title="This is good"><Bullets items={p.good} /></Card>}>
                            <Card title={p.findings.length ? 'What may stop people' : 'Nothing important was found'}>
                                <Rows>{p.findings.map((f) => (
                                    <Line key={f.key} title={<>{f.name} <Pill tone={f.level === 'high' ? 'bad' : 'wait'}>{f.level === 'high' ? 'High effect' : 'Medium effect'}</Pill></>} text={<>{f.why} <span className="text-ink block">{f.todo}</span></>}>
                                        {edit && !f.text && (made.includes(f.key) ? <Pill tone="ok">Task made</Pill> : <Button disabled={busy} label={`Make a task: ${f.name}`} onClick={() => send({ path: '/tasks', body: { title: `${p.title}: ${f.name}`.slice(0, 250), details: f.todo }, say: 'Task made', then: () => setMade((m) => [...m, f.key]) })}>Make a task</Button>)}
                                    </Line>
                                ))}</Rows>
                                {edit && p.findings.some((f) => f.text) && <Row><Button kind="main" busy={now === `/products/${p.id}/improve`} onClick={() => send({ path: `/products/${p.id}/improve`, say: 'Written. Check it under Approvals.' })}>Let the agent write a better text</Button><Mut small>1 AI credit. It asks you for facts it does not know.</Mut></Row>}
                                {edit && p.findings.length > 0 && <Row><Button to={has('splits') ? `/campaigns/page-tests/new?product=${p.id}` : '/campaigns/tests'}>Test a change first</Button></Row>}
                                <Mut small>These are likely reasons, not proven ones. The app reads the words of the page. It does not see how it looks, and it can miss parts that load later.</Mut>
                            </Card>
                        </Split>
                    )}
                </Page>
            )}
        </Load>
    );
}
