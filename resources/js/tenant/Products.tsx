import { useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { download, search, useGet, useSend } from '../lib/api';
import { toast } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day, many, money, number, when } from '../lib/format';
import { Area, Bullets, Button, Card, Check, Field, Grid, How, Line, Load, Mut, Note, Page, Pager, Pill, Row, Rows, Select, Split, Table, Tabs, type Paged } from '../lib/ui';
import { Places } from './Catalogue';
import { Undo } from './Home';
import { useMe } from './me';
import { EverywhereCard } from './Try';
import { PriceCard, type PriceCheck, type Rules } from './Prices';
import { AreaTabs, Score, Status, TagCard, TagList, useGoal } from './shared';
import { LIST_EXAMPLE, LIST_HINT, PROVIDERS, TYPES } from './types';

type Product = { tags: string[] | null; id: number; title: string; sku: string | null; price: string | null; currency: string | null; stock: number | null; score: number; images: string[] | null; store: { id: number; name: string; platform: string; status?: string } };
type Full = Product & { missing_words: string[]; unit_cost: string | null; prices: { ready: boolean; rules: Rules; check: PriceCheck | null }; facts: string[] | null; not_true: string[] | null; description: string | null; meta_title: string | null; meta_description: string | null; url: string | null; specs: { name?: string; value?: string }[] | null; variants: number; variant_prices: boolean; options: { id?: string; title: string; sku: string | null; price: string | number | null; stock: number | null }[] | null; updated_at: string; checks: { label: string; passed: boolean; points: number }[]; drafts: { id: number; type: string; title: string; status: string; meta: { positioning?: string } | null; created_at: string }[]; last_change: { id: number; executed_at: string; can_undo: boolean; reviewer: { name: string } | null } | null };

/** As many as one request to the agent may hold. */
const MOST = 25;

export const Photo = ({ src }: { src?: string | null }) => (src ? <img src={src} alt="" loading="lazy" referrerPolicy="no-referrer" className="bg-ground size-11 flex-none rounded-lg object-cover" /> : <span className="bg-ground size-11 flex-none rounded-lg" aria-hidden />);

/** For sellers without a shop to connect. */
export function New() {
    const go = useNavigate();
    const { send, busy, errors } = useSend<{ saved: number }>();
    const f = useForm({ list: '', currency: 'INR' }, errors);
    return (
        <Page title="Add products" lead="Type them in, or take them over from your shop." back={['Products', '/products']}>
            <Split side={
                <Card title="Already have them somewhere?">
                    <Rows>
                        <Line title="Your online shop" text="Products, prices and stock stay up to date"><Button to="/connect">Connect</Button></Line>
                        <Line title="A file" text="From Excel or another program"><Button to="/connect/csv">Upload</Button></Line>
                    </Rows>
                </Card>
            }>
                <Card title="Type them in">
                        <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ path: '/connect/typed', body: { list: v.list, currency: v.currency.toUpperCase() }, then: (r) => { toast(`${many(r.saved, 'product')} saved`); go('/products'); } }))}>
                            <Area label="Your products, one per line" rows={7} {...f.at('list')} hint={LIST_HINT} placeholder={LIST_EXAMPLE} required />
                            <div className="max-w-40"><Field label="Currency" {...f.at('currency')} required /></div>
                            <div><Button submit kind="main" busy={busy}>Save products</Button></div>
                            <Mut small>Enter a name again to change its price or description. It is not added twice.</Mut>
                        </form>
                </Card>
            </Split>
        </Page>
    );
}

export function Products() {
    const { can, has } = useMe();
    const goal = useGoal();
    const [params, setParams] = useSearchParams();
    const f = Object.fromEntries(params) as Record<string, string>;
    const [words, setWords] = useState(f.search ?? '');
    const [picked, setPicked] = useState<number[]>([]);
    const go = useNavigate();
    const { send, busy } = useSend<{ id: number }>();
    const edit = can('content.write');
    const q = useGet<{ stores: { id: number; name: string }[]; collections: string[]; tags: string[]; page: Paged<Product>; low_stock: number }>(`/products${search(f)}`);
    const soon = useGet<Soon>('/products/restock').data;
    const set = (key: string, value: string) => setParams(Object.fromEntries(Object.entries({ ...f, page: '', [key]: value }).filter(([, v]) => v)), { replace: true });
    return (
        <Page title="Products" lead="One catalogue across your stores. The weakest listings come first."
            actions={<>{can('data.export') && <Button href={download('/products/export')}>Export CSV</Button>}{can('stores.manage') && <Button kind="main" to="/products/new">Add products</Button>}</>}
            agent={goal.can && q.data?.page.total ? { text: 'The agent can rewrite the weakest listings for you. You check each one before it goes live.', action: 'Improve my weakest listings', busy: goal.busy, onClick: () => goal.ask('Improve my 5 weakest product listings') } : null}>
            <AreaTabs area="products" open="/products" />
            <How steps={['Open a product with a low score. The page shows what is missing.', 'Press **Write a better listing** and check the text.', 'Approve it. Then your store is updated.', 'To improve several at once, tick them and let the agent write them.']} />
            {!!soon?.products.length && <Note tone="wait">{many(soon.products.length, 'product')} may run out within {soon.soon} days. <Link className="font-bold underline" to="/products/restock">See what to order again</Link></Note>}
            <Row><Link className="link" to="/products/still">See products that are not selling</Link><Link className="link" to="/products/prices">Check your prices</Link>{has('review') && <Link className="link" to="/products/pages">Why do visitors not buy?</Link>}</Row>
            <Card>
                <form onSubmit={(e) => { e.preventDefault(); set('search', words); }}>
                    <Grid min={170}>
                        <Field label="Search" value={words} onValue={setWords} placeholder="Name or code, then Enter" />
                        <Select label="Store" value={f.store} onValue={(v) => set('store', v)} options={[['', 'All stores'], ...(q.data?.stores ?? []).map((s): [number, string] => [s.id, s.name])]} />
                        <Select label="Score" value={f.score} onValue={(v) => set('score', v)} options={[['', 'Any score'], ['weak', 'Below 50'], ['fair', '50 to 79'], ['good', '80 or more']]} />
                        {!!q.data?.collections.length && <Select label="Collection" value={f.collection} onValue={(v) => set('collection', v)} options={[['', 'All collections'], ...q.data.collections.map((c): [string, string] => [c, c])]} />}
                        <Select label="Stock" value={f.low_stock} onValue={(v) => set('low_stock', v)} options={[['', 'Any stock'], ['1', 'Low stock']]} />
                        {(!!q.data?.tags.length || f.tag) && <Select label="Tag" value={f.tag} onValue={(v) => set('tag', v)} options={[['', 'Any tag'], ...[...new Set([...(q.data?.tags ?? []), ...(f.tag ? [f.tag] : [])])].map((t): [string, string] => [t, t])]} />}
                    </Grid>
                </form>
                <Load q={q}>
                    {(d) => (
                        <>
                            {edit && d.page.data.length > 0 && (
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <Check label={picked.length ? `${picked.length} chosen` : 'Choose all on this page'} value={picked.length > 0 && d.page.data.every((p) => picked.includes(p.id))} onValue={(v) => setPicked(v ? [...new Set([...picked, ...d.page.data.map((p) => p.id)])].slice(0, MOST) : [])} />
                                    {picked.length > 0 && <Row><Button kind="main" busy={busy} onClick={() => send({ path: '/products/improve', body: { ids: picked }, say: 'The agent has started', then: (r) => go(`/agent/plan/${r.id}`) })}>{`Write ${many(picked.length, 'better listing')}`}</Button></Row>}
                                </div>
                            )}
                            {picked.length >= MOST && <Mut small>{`The agent takes up to ${MOST} products at a time.`}</Mut>}
                            <Table head={['Product', 'Store', 'Price', 'Stock', 'Score', '']} empty={Object.keys(f).length ? 'No product matches. Change the filters.' : <>No products yet. <Link className="link" to="/connect">Connect your store or upload a file</Link></>}
                                keys={d.page.data.map((x) => x.id)} rows={d.page.data.map((p) => [
                                    <label className="flex items-center gap-3">{edit && <input type="checkbox" aria-label={`Choose ${p.title}`} checked={picked.includes(p.id)} disabled={picked.length >= MOST && !picked.includes(p.id)} onChange={(e) => setPicked(e.target.checked ? [...picked, p.id] : picked.filter((x) => x !== p.id))} className="accent-blue size-5 flex-none" />}<Photo src={p.images?.[0]} /><span className="min-w-0">{p.title}<TagList tags={p.tags} /></span></label>, p.store.name, money(p.price, p.currency),
                                    p.stock === null ? '' : <span className="whitespace-nowrap">{number(p.stock)} {p.stock <= d.low_stock && <Pill tone="wait">Low</Pill>}</span>, <Score n={p.score} />, <Button to={`/products/${p.id}`} label={`Open ${p.title}`}>Open</Button>,
                                ])} />
                            <Pager page={d.page} go={(n) => setParams({ ...f, page: String(n) })} />
                        </>
                    )}
                </Load>
            </Card>
        </Page>
    );
}

type Soon = { soon: number; enough: number; products: { id: number; title: string; stock: number; units: number; days: number; left: number; order: number }[] };

const LISTS = (soon: boolean): [string, string, boolean][] => [['Order again soon', '/products/restock', soon], ['Not selling', '/products/still', !soon]];

/** What to order again soon, counted from the shop's own orders. */
export function Restock() {
    const { can } = useMe();
    const q = useGet<Soon>('/products/restock');
    const { send, busy } = useSend();
    const [made, setMade] = useState<number[]>([]);
    return (
        <Page title="Order again soon" lead="Products that sell fast and have little stock left." back={['Products', '/products']}>
            <Tabs items={LISTS(true)} />
            <Load q={q}>
                {(d) => (
                    <Card>
                        <Table head={['Product', 'In stock', 'Sold', 'Lasts about', 'Order', '']} empty="Nothing runs out soon. Products appear here when a connected shop reports stock and at least two weeks of orders."
                            keys={d.products.map((x) => x.id)} rows={d.products.map((p) => [
                                <Link className="link" to={`/products/${p.id}`}>{p.title}</Link>, number(p.stock), `${number(p.units)} in ${p.days} days`, p.stock === 0 ? <Pill tone="bad">Sold out</Pill> : p.left === 0 ? 'Less than a day' : many(p.left, 'day'), many(p.order, 'piece'),
                                can('content.write') && (made.includes(p.id) ? <Pill tone="ok">Task made</Pill> : <Button disabled={busy} label={`Make a task to order ${p.title}`} onClick={() => send({ path: '/tasks', body: { title: `Order again: ${p.title}`.slice(0, 250), details: `About ${p.order} pieces are enough for ${d.enough} days. In stock now: ${p.stock}.` }, say: 'Task created', then: () => setMade([...made, p.id]) })}>Make a task</Button>),
                            ])} />
                        <Mut small>{`Counted from your orders of the last 4 weeks. “Order” is what you need for ${d.enough} days at the same speed. Seasons and offers can change it.`}</Mut>
                    </Card>
                )}
            </Load>
        </Page>
    );
}

type StillData = { days: number; page: Paged<{ id: number; title: string; stock: number; price: string | null; currency: string | null; score: number; last_sold: string | null }> };

/** In stock, but nobody bought it for a while. */
export function Still() {
    const { can } = useMe();
    const [params, setParams] = useSearchParams();
    const q = useGet<StillData>(`/products/still${search({ page: params.get('page') })}`);
    const { send, busy } = useSend();
    const [made, setMade] = useState<number[]>([]);
    return (
        <Page title="Not selling" lead="Products in stock that nobody bought for about two months." back={['Products', '/products']}>
            <Tabs items={LISTS(false)} />
            <Load q={q}>
                {(d) => (
                    <Card>
                        <Table head={['Product', 'In stock', 'Worth', 'Last sold', 'Listing score', '']} empty={`Nothing to show. Products appear here when a connected shop reports stock and more than ${d.days} days of orders.`}
                            keys={d.page.data.map((x) => x.id)} rows={d.page.data.map((p) => [
                                <Link className="link" to={`/products/${p.id}`}>{p.title}</Link>, number(p.stock), p.price === null ? '' : money(Number(p.price) * p.stock, p.currency), p.last_sold ? day(p.last_sold.slice(0, 10)) : 'No sale known', <Score n={p.score} />,
                                can('content.write') && <Row><Button to={`/studio/new?product=${p.id}`} label={`Write a post about ${p.title}`}>Write a post</Button>{made.includes(p.id) ? <Pill tone="ok">Task made</Pill> : <Button disabled={busy} label={`Make a task for ${p.title}`} onClick={() => send({ path: '/tasks', body: { title: `Not selling: ${p.title}`.slice(0, 250), details: `No sale in ${d.days} days. In stock: ${p.stock}. Check the text, the photos and the price.` }, say: 'Task created', then: () => setMade([...made, p.id]) })}>Make a task</Button>}</Row>,
                            ])} />
                        <Pager page={d.page} go={(n) => setParams({ page: String(n) })} />
                        {d.page.data.length > 0 && <><b>What you can try</b><Bullets items={['Low listing score: open the product and let the AI write a better text.', 'Good score: show it in a post or an e-mail, or take new photos.', 'Still no sale: compare your price with other shops, or offer it in a set. The price check on the product page shows which discount you can afford.']} /></>}
                        <Mut small>Worth is your price times the pieces in stock. Seasonal products can be on this list for good reason.</Mut>
                    </Card>
                )}
            </Load>
        </Page>
    );
}

/** What people confirmed about a product. The AI uses it and does not ask again. */
function Facts({ p }: { p: Full }) {
    const { can } = useMe();
    const { send, busy, errors } = useSend();
    const [open, setOpen] = useState(false);
    const f = useForm({ facts: (p.facts ?? []).join('\n'), not_true: (p.not_true ?? []).join('\n') });
    const list = (v: string) => v.split('\n').map((x) => x.trim()).filter(Boolean);
    const problem = (key: string) => Object.entries(errors).find(([k]) => k.split('.')[0] === key)?.[1];
    return (
        <Card title="Facts for the AI" action={can('content.write') && !open && <Button onClick={() => setOpen(true)} label="Change the facts for the AI">Change</Button>}>
            <Mut>What you confirm here is used in every text about this product, and the AI does not ask it again.</Mut>
            {open ? (
                <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ method: 'PUT', path: `/products/${p.id}/facts`, body: { facts: list(v.facts), not_true: list(v.not_true) }, say: 'Saved. New texts use it.', then: () => setOpen(false) }))}>
                    <Area label="True, one per line" rows={5} {...f.at('facts')} error={problem('facts')} placeholder={'Hand washed at 30 degrees\nWoven in Jaipur'} />
                    <Area label="Never say this, one per line" {...f.at('not_true')} error={problem('not_true')} placeholder="Organic cotton" />
                    <Row><Button submit kind="main" busy={busy}>Save</Button><Button onClick={() => setOpen(false)}>Cancel</Button></Row>
                </form>
            ) : (
                <>
                    {p.facts?.length ? <Bullets items={p.facts} /> : <Mut small>Nothing confirmed yet. When you answer “Is this true?” on a text, it appears here.</Mut>}
                    {!!p.not_true?.length && <><b>Never say</b><Bullets items={p.not_true} /></>}
                </>
            )}
        </Card>
    );
}

export function Product() {
    const { id } = useParams();
    const go = useNavigate();
    const { can, has } = useMe();
    const q = useGet<Full>(`/products/${id}`);
    const { send, busy } = useSend<{ id: number }>();
    return (
        <Load q={q}>
            {(p) => {
                const facts = [['Title', p.title], ['Description', p.description], ['Title for Google', p.meta_title], ['Description for Google', p.meta_description], ['Code (SKU)', p.sku], ['Photos', String(p.images?.length ?? 0)], ['Variants', p.variants > 1 ? String(p.variants) : null], ['Details', p.specs?.map((s) => [s.name, s.value].filter(Boolean).join(': ')).join(', ')]];
                const positioning = p.drafts.find((d) => d.meta?.positioning)?.meta?.positioning;
                return (
                    <Page title={p.title} back={['Products', '/products']} lead={[`${p.store.name}, ${PROVIDERS[p.store.platform] ?? p.store.platform}`, money(p.price, p.currency), p.stock !== null && `${number(p.stock)} in stock`].filter(Boolean).join(', ')}
                        actions={<>{p.url && <Button href={p.url}>View in store</Button>}{has('connected') && can('content.write') && <Button to={`/products/${id}/connected`}>How things connect</Button>}{can('content.write') && <Button kind="main" busy={busy} onClick={() => send({ path: `/products/${id}/improve`, say: 'The new text is ready to check', then: (r) => go(`/studio/${r.id}`) })}>Write a better listing</Button>}</>}>
                        <Split side={
                            <>
                                <Card title={<>Why the score is <Score n={p.score} /></>}>
                                    <Rows>{p.checks.map((c) => <Line key={c.label} title={c.label} text={c.passed ? undefined : `Worth ${c.points} points`}><Pill tone={c.passed ? 'ok' : 'bad'}>{c.passed ? 'Good' : 'Missing'}</Pill></Line>)}</Rows>
                                </Card>
                                {p.missing_words.length > 0 && <Card title="Words buyers use"><Mut>These fit the product but are not in its listing yet. “Write a better listing” uses them where they are true.</Mut><Bullets items={p.missing_words} /><Link className="link" to="/research/keywords">All keywords</Link></Card>}
                                <PriceCard p={p} />
                                <EverywhereCard id={p.id} />
                                {(can('content.write') || p.tags) && <TagCard tags={p.tags} path={`/products/${p.id}/tags`} edit={can('content.write')} />}
                                <Card title="Texts for this product">
                                    {p.drafts.length ? <Rows>{p.drafts.map((d) => <Line key={d.id} title={<Link className="link" to={`/studio/${d.id}`}>{d.title}</Link>} text={`${TYPES[d.type]}, ${when(d.created_at)}`}><Status of={d.status} /></Line>)}</Rows> : <Mut>None yet.</Mut>}
                                    {can('content.write') && <Button to={`/studio/new?product=${p.id}`}>Make a post about it</Button>}
                                </Card>
                            </>
                        }>
                            <Card title="Current listing">
                                {!!p.images?.length && <div className="flex gap-2.5 overflow-x-auto">{p.images.slice(0, 6).map((src) => <img key={src} src={src} alt="" loading="lazy" referrerPolicy="no-referrer" className="bg-ground size-24 flex-none rounded-lg object-cover" />)}</div>}
                                <Table head={['Field', 'What your store shows']} rows={facts.map(([k, v]) => [k, v ? <span className="whitespace-pre-wrap">{v}</span> : <span className="text-mut">Empty</span>])} />
                                <Mut small>Read from {p.store.name} on {day(p.updated_at)}</Mut>
                                {p.last_change && <Row><Mut small>Changed from here on {when(p.last_change.executed_at)}{p.last_change.reviewer ? `, approved by ${p.last_change.reviewer.name}` : ''}</Mut>{p.last_change.can_undo && can('approvals.review') && <Undo id={p.last_change.id} label="Put back the old text" />}</Row>}
                            </Card>
                            {!!p.options?.length && (
                                <Card title={`Variants, ${p.options.length}`}>
                                    <Table head={['Variant', 'Code (SKU)', 'Price', 'Stock']} rows={p.options.map((o) => [o.title, o.sku ?? '', money(o.price, p.currency), o.stock === null ? 'Not counted' : o.stock > 0 ? number(o.stock) : <Pill tone="bad">Sold out</Pill>])} />
                                </Card>
                            )}
                            {has('catalogue') && p.store.platform !== 'web' && <Places id={p.id} />}
                            <Facts key={p.updated_at} p={p} />
                            {positioning && <Card title="Who it is for"><p>{positioning}</p><Mut small>The AI wrote this from your product data. Check it before you use it.</Mut></Card>}
                            {p.store.platform === 'csv' && <Card title="This product comes from a file"><Mut>An approved text cannot be sent to your shop by itself. Export your products and import the file there.</Mut><Row><Button href={download('/products/export')}>Export CSV</Button></Row></Card>}
                            {p.store.platform === 'web' && <Card title="This product was read from your website"><Mut>An approved text waits until you connect your store. Then it goes live by itself.</Mut><Button to="/connect" kind="main">Connect your store</Button></Card>}
                        </Split>
                    </Page>
                );
            }}
        </Load>
    );
}
