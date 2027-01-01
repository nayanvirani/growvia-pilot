import { useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { download, search, useGet, useSend } from '../lib/api';
import { ask, toast } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day, many, money, number } from '../lib/format';
import { Area, Button, Card, Field, Grid, How, Line, Load, Mut, Note, Page, Pager, Pill, Row, Rows, Select, Split, Table, Tile, type Paged, type Tone } from '../lib/ui';
import { useMe } from './me';
import { AreaTabs, PickProduct } from './shared';

type Shop = { id: number; name: string; platform: string };
const named = (id: number | null, title: string) => (id ? <Link className="link" to={`/products/${id}`}>{title}</Link> : title);
const figure = (n: number | null) => (n === null ? 'Not given' : number(n));
const of100 = (part: number | null | undefined, whole: number | null | undefined) => (part != null && whole ? `${number(Math.round((1000 * part) / whole) / 10)} of 100` : 'Not given in the report');

/* ---------- are products seen? ---------- */

type Seen = { id: number | null; title: string; shown: number | null; opened: number | null; bought: number | null; click: number | null; buy: number | null; state: 'click' | 'buy' | 'less' | 'few' | 'good'; less: number };
type Visibility = { stores: Shop[]; open: number | null; from: string | null; to: string | null; total: { shown: number | null; opened: number | null; bought: number | null } | null; products: Seen[]; products_count: number; words: { name: string; shown: number | null; opened: number | null; bought: number | null }[]; words_days: { from: string; to: string } | null };
const SEEN: Record<Seen['state'], [string, Tone]> = { click: ['Seen, but not opened', 'bad'], buy: ['Opened, but not bought', 'wait'], less: ['Shown less', 'wait'], few: ['Too few figures', 'off'], good: ['Doing well', 'ok'] };
const why = (p: Seen) => ({ click: 'The first picture or the title is weak.', buy: 'Look at the price, the text and the reviews.', less: `Shown ${p.less}% less than in the report before.`, few: 'Wait for the next report.', good: '' })[p.state];

export function Visible() {
    const { can } = useMe();
    const [store, setStore] = useState('');
    const q = useGet<Visibility>(`/visibility${search({ store })}`);
    return (
        <Page title="Are your products seen?" lead="Only figures a marketplace really gives. Where there is none, it says so." actions={can('stores.manage') && <Button to="/connect/allowed">Upload a report</Button>}>
            <AreaTabs area="research" open="/research/visible" />
            <How steps={['Download the traffic report of your marketplace and upload it here.', 'See which products are shown but not opened, or opened but not bought.', 'Open the product and improve what is weak.']} />
            <Load q={q}>
                {(d) => !d.open ? <Card><Mut>There are no figures yet. Upload a traffic or search report of Amazon or another marketplace.</Mut>{can('stores.manage') && <Button to="/connect/allowed" kind="main">See which reports work</Button>}</Card> : (
                    <>
                        {d.stores.length > 1 && <Select label="Shop" value={d.open} onValue={setStore} options={d.stores.map((s) => [s.id, s.name])} />}
                        {d.total && <>
                            <Grid min={200}><Tile name="Shown" value={figure(d.total.shown)} text={`${day(d.from)} to ${day(d.to)}`} /><Tile name="Opened" value={figure(d.total.opened)} text={of100(d.total.opened, d.total.shown)} /><Tile name="Bought" value={figure(d.total.bought)} text={`${of100(d.total.bought, d.total.opened)} who opened`} /></Grid>
                            <Card title="Your products">
                                <Table head={['Product', 'Shown', 'Opened', 'Bought', 'What it means']} rows={d.products.map((p) => [named(p.id, p.title), figure(p.shown), p.click === null ? figure(p.opened) : `${p.click}%`, p.buy === null ? figure(p.bought) : `${p.buy}%`, <span className="flex flex-col items-end gap-1 md:items-start"><Pill tone={SEEN[p.state][1]}>{SEEN[p.state][0]}</Pill><span className="text-mut text-sm">{why(p)}</span></span>])} />
                                <Mut small>{d.products_count > d.products.length ? `The first ${d.products.length} of ${number(d.products_count)} products. ` : ''}Compared with what is usual in this shop.</Mut>
                            </Card>
                        </>}
                        {!!d.words.length && <Card title="What buyers searched for"><Table head={['Search words', 'Shown', 'Opened', 'Bought']} rows={d.words.map((w) => [w.name, figure(w.shown), figure(w.opened), figure(w.bought)])} />{d.words_days && <Mut small>{day(d.words_days.from)} to {day(d.words_days.to)}</Mut>}</Card>}
                        <Note><b>No exact place in the search is shown.</b> It differs for each buyer, so one number would mislead you.</Note>
                    </>
                )}
            </Load>
        </Page>
    );
}

/* ---------- reviews ---------- */

type ReviewRow = { id: number; title: string | null; stars: number | null; text: string | null; topics: string[] | null; answer: string | null; answered_at: string | null; written_on: string | null; store: { name: string } | null };
type Topic = { key: string; name: string; count: number; bad: number; good: number; mood: 'good' | 'bad' | 'mixed'; do: string };
type ReviewState = { stores: Shop[]; count: number; average: number | null; new: number; new_bad: number; unanswered: number; topics: Topic[]; unsorted: number; page: Paged<ReviewRow> };
const MOOD: Record<Topic['mood'], [string, Tone]> = { good: ['Good', 'ok'], bad: ['Bad', 'bad'], mixed: ['Mixed', 'wait'] };

export function Reviews() {
    const { can } = useMe();
    const [params, setParams] = useSearchParams();
    const [page, setPage] = useState(1);
    const [show, topic, store] = [params.get('show') ?? 'open', params.get('topic') ?? '', params.get('store') ?? ''];
    const q = useGet<ReviewState>(`/reviews${search({ show, topic, store, page })}`);
    const { send, busy } = useSend<{ sorted: number }>();
    const open = (v: { show?: string; topic?: string; store?: string }) => { setPage(1); setParams(Object.fromEntries(Object.entries({ show, topic, store, ...v }).filter(([k, x]) => x && !(k === 'show' && x === 'open')))); };
    return (
        <Page title="What buyers say" lead="Your reviews, sorted by topic, so you see what to repair.">
            <AreaTabs area="campaigns" open="/campaigns/reviews" />
            <How steps={['Reviews of WooCommerce and Etsy arrive by themselves. For other shops you upload a file.', 'See which topics make buyers unhappy and what to do.', 'Let the agent write an answer. You check it and post it yourself.']} />
            <Load q={q}>
                {(d) => !d.count && !store ? <Card><Mut>There are no reviews yet. Connect WooCommerce or Etsy, or upload a file with reviews.</Mut>{can('stores.manage') && <Button to="/connect/allowed" kind="main">See what works</Button>}</Card> : (
                    <>
                        {d.stores.length > 1 && <Select label="Shop" value={store} onValue={(v) => open({ store: v })} options={[['', 'All that allow it'], ...d.stores.map((s): [number, string] => [s.id, s.name])]} />}
                        <Grid min={200}><Tile name="Average" value={d.average === null ? 'Unknown' : `${d.average} of 5`} text={many(d.count, 'review')} /><Tile name="New in 30 days" value={number(d.new)} text={d.new_bad === 1 ? '1 is unhappy' : `${number(d.new_bad)} are unhappy`} /><Tile name="Without an answer" value={number(d.unanswered)} text="3 stars or less, with a text" /></Grid>
                        <Card title="Topics">
                            <Table head={['Topic', 'Reviews', 'Mood', 'What to do', '']} keys={d.topics.map((t) => t.key)} rows={d.topics.map((t) => [t.name, number(t.count), <Pill tone={MOOD[t.mood][1]}>{MOOD[t.mood][0]}</Pill>, t.do, <Button onClick={() => open({ topic: t.key })} label={`Read the reviews about ${t.name}`}>Read</Button>])} empty="No topic found yet." />
                            {d.unsorted > 0 && can('content.write') && <Row><Button busy={busy} onClick={() => send({ path: '/reviews/sort', then: (r) => toast(`${many(r.sorted, 'review')} sorted`) })}>Let the agent sort {number(Math.min(40, d.unsorted))} (1 credit)</Button><Mut small>{many(d.unsorted, 'review')} in other words or languages.</Mut></Row>}
                        </Card>
                        <Row><Button kind={show === 'open' && !topic ? 'main' : 'plain'} onClick={() => open({ show: 'open', topic: '' })}>Without an answer</Button><Button kind={show === 'all' && !topic ? 'main' : 'plain'} onClick={() => open({ show: 'all', topic: '' })}>All reviews</Button>{topic && <Button kind="main" onClick={() => open({ topic: '' })}>{`Topic: ${d.topics.find((t) => t.key === topic)?.name ?? topic} ×`}</Button>}</Row>
                        {d.page.data.length ? d.page.data.map((r) => <One key={`${r.id}${r.answer ?? ''}`} r={r} />) : <Card><Mut>{show === 'open' && !topic ? 'Every unhappy buyer has an answer.' : 'Nothing here.'}</Mut></Card>}
                        <Pager page={d.page} go={setPage} />
                        <Mut small>Reviews are never invented, bought or hidden. The name of the buyer is not saved.</Mut>
                    </>
                )}
            </Load>
        </Page>
    );
}

function One({ r }: { r: ReviewRow }) {
    const edit = useMe().can('content.write');
    const { send, busy, now } = useSend();
    const [text, setText] = useState(r.answer ?? '');
    const path = `/reviews/${r.id}`;
    const done = async () => {
        try { await navigator.clipboard.writeText(text); } catch { toast('Copying is not possible here. Mark the text and copy it.', 'bad'); return; }
        send({ method: 'PATCH', path, body: { answer: text, answered: true }, say: 'Copied and marked as answered' });
    };
    return (
        <Card title={r.title ?? 'A product'} action={<Row>{r.stars !== null && <Pill tone={r.stars <= 2 ? 'bad' : r.stars === 3 ? 'wait' : 'ok'}>{r.stars} of 5</Pill>}{r.answered_at && <Pill tone="ok">Answered</Pill>}</Row>}>
            <p className="[overflow-wrap:anywhere] whitespace-pre-wrap">{r.text ?? 'Only stars, no text.'}</p>
            <Mut small>{[r.store?.name, day(r.written_on)].filter(Boolean).join(', ')}</Mut>
            {r.text && edit && (text || r.answer ? (
                <>
                    <Area label="Your answer" rows={5} value={text} onValue={setText} />
                    <Row><Button kind="main" busy={now === path} disabled={!text.trim()} onClick={() => void done()}>Copy and mark as answered</Button><Button busy={now === `${path}/answer`} disabled={busy} onClick={() => send({ path: `${path}/answer`, say: 'A new answer is ready' })}>Write again (1 credit)</Button></Row>
                </>
            ) : <Row><Button busy={now === `${path}/answer`} onClick={() => send({ path: `${path}/answer`, say: 'The answer is ready' })}>Write an answer (1 credit)</Button>{r.answered_at ? <Button disabled={busy} onClick={() => send({ method: 'PATCH', path, body: { answered: false } })}>Not answered yet</Button> : <Button disabled={busy} onClick={() => send({ method: 'PATCH', path, body: { answered: true }, say: 'Marked as answered' })}>I answered already</Button>}</Row>)}
        </Card>
    );
}

/* ---------- stock and returns ---------- */

type Share = { back: number; sold: number; rate: number | null };
type Coming = { id: number | null; title: string; store: string; back: number; sold: number; rate: number | null };
type ReturnState = { soon: { id: number; title: string; stock: number; units: number; days: number; left: number; order: number }[]; soon_count: number; still_count: number; still_days: number; enough: number; returns: { now: Share; before: Share; last: string | null } | null; reasons: { name: string; count: number; mostly: string | null; do: string | null }[]; products: Coming[]; days: number };

export function StockReturns() {
    const { can } = useMe();
    const q = useGet<ReturnState>('/returns');
    return (
        <Page title="Stock and returns" lead="What runs out, what stands still and what comes back." actions={can('data.export') && <Button href={download('/returns/export')}>Export CSV</Button>}>
            <AreaTabs area="analytics" open="/analytics/stock" />
            <Load q={q}>
                {(d) => {
                    const { now, before } = d.returns ?? {};
                    const change = now?.rate == null || before?.rate == null ? 'Nothing to compare yet' : now.rate > before.rate ? `Up from ${before.rate}` : now.rate < before.rate ? `Down from ${before.rate}` : 'Same as before';
                    return (
                        <>
                            <Grid min={200}><Tile name="Runs out soon" value={number(d.soon_count)} text="In the next 14 days" /><Tile name="Stands still" value={number(d.still_count)} text={`No order for ${d.still_days} days`} /><Tile name="Returns" value={!now ? 'Unknown' : now.rate === null ? number(now.back) : `${now.rate} of 100`} text={!now ? 'Upload a returns report' : now.rate === null ? 'Too few sales to compare' : change} /></Grid>
                            <Card title="Order now" action={d.soon_count > d.soon.length && <Button to="/products/restock">See all</Button>}>
                                <Table head={['Product', 'In stock', 'Sold', 'Lasts about', 'Order about']} keys={d.soon.map((p) => p.id)} rows={d.soon.map((p) => [named(p.id, p.title), number(p.stock), `${number(p.units)} in ${p.days} days`, p.stock === 0 ? <Pill tone="bad">Sold out</Pill> : p.left === 0 ? 'Less than a day' : many(p.left, 'day'), number(p.order)])} empty="Nothing runs out soon, as far as the stock is known." />
                                {!!d.soon.length && <Mut small>Enough for the next {d.enough} days. If a festival comes, order more. The app never orders from suppliers.</Mut>}
                            </Card>
                            {d.still_count > 0 && <Note>{many(d.still_count, 'product')} did not sell for {d.still_days} days. <Link className="font-bold underline" to="/products/still">See them</Link></Note>}
                            {d.returns ? (
                                <Grid min={380}>
                                    <Card title="Why products come back"><Rows>{d.reasons.map((r) => <Line key={r.name} title={r.name} text={[r.mostly && `Mostly on ${r.mostly}`, r.do].filter(Boolean).join('. ')}><b>{number(r.count)}</b></Line>)}</Rows>{!d.reasons.length && <Mut>The reports of the last 90 days name no reason.</Mut>}</Card>
                                    <Card title="What comes back most"><Rows>{d.products.map((p, i) => <Line key={i} title={named(p.id, p.title)} text={`${p.store}, ${number(p.back)} of ${number(p.sold)} sold in 90 days`}>{p.rate !== null && <Pill tone={p.rate >= 10 ? 'bad' : 'off'}>{p.rate}%</Pill>}</Line>)}</Rows>{!d.products.length && <Mut>Nothing came back in 90 days.</Mut>}</Card>
                                </Grid>
                            ) : <Card title="Returns"><Mut>Your shops have not told about returns yet. Upload the returns report of a marketplace.</Mut>{can('stores.manage') && <Button to="/connect/allowed">See which reports work</Button>}</Card>}
                        </>
                    );
                }}
            </Load>
        </Page>
    );
}

/* ---------- offers ---------- */

type Small = { id: number; name: string; percent: number; starts_on: string; ends_on: string; status: string; products: number };
type OfferRow = { id: number; title: string; store: string; currency: string; price: number; offer: number; keep: number | null; left: number | null; more: number | null; stock: number | null; need: number; goes: boolean; now: number };
type OfferFull = { id: number; name: string; products: number[]; percent: number; starts_on: string; ends_on: string; ads: number | null; status: string; today: string; look: { days: number; rows: OfferRow[]; checks: { key: string; ok: boolean; bad: boolean; text: string; link: string | null }[] } };
type Picked = { id: number; title: string };
const OFFER: Record<string, [string, Tone]> = { draft: ['Draft', 'off'], planned: ['Planned', 'info'], running: ['Running', 'ok'], ended: ['Ended', 'off'] };
const CHECK: Record<string, string> = { money: 'Money', limit: 'Your limit', stock: 'Stock', posts: 'Posts' };

export function Offers() {
    const { can } = useMe();
    const q = useGet<Small[]>('/offers');
    return (
        <Page title="Offers" lead="Plan an offer once. See what it costs before you say yes." actions={can('content.write') && <Button to="/campaigns/offers/new" kind="main">Plan an offer</Button>}>
            <AreaTabs area="campaigns" open="/campaigns/offers" />
            <How steps={['Choose products, a discount and the days.', 'See what stays for you and how much more you must sell.', 'On the first day ask for the offer prices. After the last day ask for the old prices.']} />
            <Load q={q}>{(d) => <Card>{d.length ? <Rows>{d.map((p) => <Line key={p.id} title={p.name} text={`${p.percent}% off ${many(p.products, 'product')}, ${day(p.starts_on)} to ${day(p.ends_on)}`}><Pill tone={OFFER[p.status][1]}>{OFFER[p.status][0]}</Pill><Button to={`/campaigns/offers/${p.id}`} label={`Open ${p.name}`}>Open</Button></Line>)}</Rows> : <Mut>No offer yet.</Mut>}</Card>}</Load>
        </Page>
    );
}

function Form({ start, products, id, done }: { start: { name: string; percent: string; starts_on: string; ends_on: string; ads: string }; products: Picked[]; id?: number; done: (id: number) => void }) {
    const { send, busy, errors, problem } = useSend<{ id: number }>();
    const f = useForm(start, errors);
    const [picked, setPicked] = useState(products);
    return (
        <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ method: id ? 'PUT' : 'POST', path: id ? `/offers/${id}` : '/offers', body: { ...v, ads: v.ads || null, products: picked.map((p) => p.id) }, then: (r) => done(r.id) }))}>
            <Field label="Name" {...f.at('name')} placeholder="Festive offer for Holi" required />
            <Grid min={180}><Field label="Discount (%)" type="number" min={1} max={90} step="any" {...f.at('percent')} required /><Field label="First day" type="date" {...f.at('starts_on')} required /><Field label="Last day" type="date" {...f.at('ends_on')} min={f.values.starts_on} required /><Field label="Money for ads" type="number" min={0} step="any" {...f.at('ads')} hint="Optional. Only a note, no ad is started." /></Grid>
            <div className="flex flex-col gap-3">
                <b>Products ({picked.length} of 30)</b>
                {!!picked.length && <Rows>{picked.map((p) => <Line key={p.id} title={p.title}><Button onClick={() => setPicked(picked.filter((x) => x.id !== p.id))} label={`Remove ${p.title}`}>Remove</Button></Line>)}</Rows>}
                {picked.length < 30 && <PickProduct action="Add" busy={busy} pick={(p) => setPicked((all) => (all.some((x) => x.id === p.id) ? all : [...all, p]))} />}
            </div>
            {problem && !!Object.keys(errors).length && <Note tone="bad">{problem}</Note>}
            <Button submit kind="main" busy={busy} disabled={!picked.length}>Save and see what it costs</Button>
        </form>
    );
}

export function NewOffer() {
    const go = useNavigate();
    return <Page title="Plan an offer" lead="Nothing changes in your shop yet." back={['Offers', '/campaigns/offers']}><Card><Form start={{ name: '', percent: '10', starts_on: '', ends_on: '', ads: '' }} products={[]} done={(id) => go(`/campaigns/offers/${id}`)} /></Card></Page>;
}

export function Offer() {
    const { id } = useParams();
    const { can } = useMe();
    const go = useNavigate();
    const [change, setChange] = useState(false);
    const [left, setLeft] = useState<{ title: string; why: string; price: number; currency: string }[]>([]);
    const q = useGet<OfferFull>(`/offers/${id}`);
    const { send, busy, now } = useSend<{ asked: number; left: typeof left }>();
    const edit = can('content.write');
    const prices = (start: boolean) => send({ path: `/offers/${id}/prices`, body: { start }, then: (r) => { setLeft(r.left); toast(r.asked ? `${many(r.asked, 'price')} sent to Approvals` : 'No price could be sent. See the list.', r.asked ? 'ok' : 'bad'); } });
    const remove = async () => { if ((await ask({ title: 'Delete this offer?', text: 'The plan is deleted. Prices in your shop stay as they are.', action: 'Delete', danger: true })) !== null) send({ method: 'DELETE', path: `/offers/${id}`, say: 'Deleted', then: () => go('/campaigns/offers') }); };
    return (
        <Load q={q}>
            {(o) => {
                const open = o.today >= o.starts_on && o.today <= o.ends_on;
                const byHand = o.look.rows.filter((r) => !r.goes);
                return (
                    <Page title={o.name} lead={`${o.percent}% off, ${day(o.starts_on)} to ${day(o.ends_on)} (${many(o.look.days, 'day')})`} back={['Offers', '/campaigns/offers']} actions={<Pill tone={OFFER[o.status][1]}>{OFFER[o.status][0]}</Pill>}>
                        {change && o.status === 'draft' ? <Card title="Change the offer" action={<Button onClick={() => setChange(false)}>Cancel</Button>}><Form id={o.id} start={{ name: o.name, percent: String(o.percent), starts_on: o.starts_on, ends_on: o.ends_on, ads: o.ads === null ? '' : String(o.ads) }} products={o.look.rows.map((r) => ({ id: r.id, title: r.title }))} done={() => setChange(false)} /></Card> : (
                            <Split side={
                                <>
                                    <Card title="What has to be ready"><Rows>{o.look.checks.map((c) => <Line key={c.key} title={CHECK[c.key]} text={c.text}><Pill tone={c.ok ? 'ok' : c.bad ? 'bad' : 'wait'}>{c.ok ? 'Fits' : 'Check'}</Pill>{c.link && <Button to={c.link} label={`Open: ${CHECK[c.key]}`}>Open</Button>}</Line>)}</Rows>{edit && o.status !== 'ended' && !!o.products.length && <Button to={`/studio/new${search({ product: o.look.rows[0]?.id, brief: `Our offer “${o.name}”: ${o.percent}% off from ${day(o.starts_on)} to ${day(o.ends_on)}.` })}`}>Write a post</Button>}{o.ads !== null && <Mut small>Planned for ads: {money(o.ads, o.look.rows[0]?.currency)}</Mut>}</Card>
                                    {edit && <Card title="Next step">
                                        {o.status === 'draft' && <><Mut>Planning puts the first and the last day on your task list. No price changes yet.</Mut><Button kind="main" busy={now === `/offers/${id}/plan`} onClick={() => send({ path: `/offers/${id}/plan`, say: 'Planned. Both days are on your task list.' })}>Plan this offer</Button><Button disabled={busy} onClick={() => setChange(true)}>Change it</Button></>}
                                        {o.status === 'planned' && <><Mut>{open ? 'The offer can start. Each price waits for a yes under Approvals.' : o.today < o.starts_on ? `On ${day(o.starts_on)} you can ask for the offer prices here.` : 'The days of this offer are over.'}</Mut>{open && <Button kind="main" busy={busy} onClick={() => prices(true)}>Ask for the offer prices</Button>}</>}
                                        {o.status === 'running' && <><Mut>{o.today > o.ends_on ? 'The offer is over. Ask for the old prices now.' : `Runs until ${day(o.ends_on)}. You can end it earlier.`}</Mut><Button kind={o.today > o.ends_on ? 'main' : 'plain'} busy={busy} onClick={() => prices(false)}>Ask for the old prices</Button></>}
                                        {o.status === 'ended' && <Mut>This offer has ended. Check under Approvals that every old price got a yes.</Mut>}
                                        {['running', 'ended'].includes(o.status) && <Button to="/approvals">Open Approvals</Button>}
                                        {o.status !== 'running' && <Button kind="danger" disabled={busy} onClick={() => void remove()}>Delete</Button>}
                                    </Card>}
                                </>
                            }>
                                {!!left.length && <Note tone="wait"><b>Change these by hand:</b><ul className="list-disc pl-5">{left.map((x) => <li key={x.title}>{x.title}: {money(x.price, x.currency)}. {x.why}</li>)}</ul></Note>}
                                <Card title="What it means for one piece">
                                    <Table head={['Product', 'Price', 'With the offer', 'You keep now', 'You keep then', 'Must sell']} keys={o.look.rows.map((r) => r.id)} rows={o.look.rows.map((r) => [<>{named(r.id, r.title)}<span className="text-mut block text-sm font-normal">{r.store}</span></>, money(r.price, r.currency), money(r.offer, r.currency), r.keep === null ? 'Cost missing' : money(r.keep, r.currency), r.left === null ? 'Cost missing' : <span className={r.left <= 0 ? 'text-bad font-bold' : ''}>{money(r.left, r.currency)}</span>, r.left !== null && r.left <= 0 ? <Pill tone="bad">Loses money</Pill> : r.more === null ? 'Unknown' : `${number(r.more)}% more`])} />
                                    <Mut small>“Must sell” is what you need to earn the same as without the offer. Money for ads is not counted.</Mut>
                                </Card>
                                <Card title="Stock"><Rows>{o.look.rows.map((r) => <Line key={r.id} title={r.title} text={r.need ? `Needs about ${number(r.need)} for these days` : 'No sales in the last 30 days, so no guess'}>{r.stock === null ? <Pill>Not known</Pill> : <Pill tone={r.stock < r.need ? 'wait' : 'ok'}>{number(r.stock)} in stock</Pill>}</Line>)}</Rows></Card>
                                {!!byHand.length && o.status !== 'ended' && <Note>{many(byHand.length, 'product')} cannot get a new price from here. Change {byHand.length === 1 ? 'it' : 'them'} in the shop yourself: {byHand.slice(0, 5).map((r) => r.title).join(', ')}{byHand.length > 5 ? ' and more' : ''}.</Note>}
                            </Split>
                        )}
                    </Page>
                );
            }}
        </Load>
    );
}
