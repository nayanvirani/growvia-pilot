import { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { download, search, useGet, useSend } from '../lib/api';
import { toast } from '../lib/feedback';
import { many, money, number } from '../lib/format';
import { Button, Card, Check, Field, Grid, How, Line, Load, Mut, Note, Page, Pager, Pill, Row, Rows, Select, Split, Table, type Paged } from '../lib/ui';
import { useMe } from './me';
import { Photo } from './Products';
import { AreaTabs, PickProduct, Score, Status } from './shared';

type Place = { id: number; store: string; score: number; stock: number | null };
type Item = { id: number; title: string; sku: string | null; stock: number | null; image: string | null; margin: number | null; places: Place[] };
type List = { stores: { id: number; name: string }[]; markets: Record<string, string>; unmatched: number; page: Paged<Item> };
const MOST = 25;

export function Catalogue() {
    const { can } = useMe();
    const go = useNavigate();
    const [params, setParams] = useSearchParams();
    const f = Object.fromEntries(params) as Record<string, string>;
    const [words, setWords] = useState(f.search ?? '');
    const [picked, setPicked] = useState<number[]>([]);
    const [market, setMarket] = useState('');
    const q = useGet<List>(`/catalogue${search(f)}`);
    const { send, busy } = useSend<{ id: number }>();
    const edit = can('content.write');
    const set = (key: string, value: string) => setParams(Object.fromEntries(Object.entries({ ...f, page: '', [key]: value }).filter(([, v]) => v)), { replace: true });
    const markets: [string, string][] = [['', 'Choose a marketplace'], ...Object.entries(q.data?.markets ?? {})];
    return (
        <Page title="One catalogue" lead="Each product once. Below it you see every place where it is for sale.">
            <AreaTabs area="products" open="/products/catalogue" />
            <How steps={['Match products that are the same on several channels.', 'Tick products, choose a marketplace and let the agent write their texts.', 'Approve the texts. Then download them as a file for the seller page.']} />
            {!!q.data?.unmatched && <Note tone="wait">{many(q.data.unmatched, 'listing')} may be the same product as another one. <Link className="font-bold underline" to="/products/match">Match them</Link>, so that stock and profit are right.</Note>}
            <Card>
                <form onSubmit={(e) => { e.preventDefault(); set('search', words); }}>
                    <Grid min={170}>
                        <Field label="Search" value={words} onValue={setWords} placeholder="Name or code, then Enter" />
                        <Select label="Channel" value={f.store} onValue={(v) => set('store', v)} options={[['', 'All channels'], ...(q.data?.stores ?? []).map((s): [number, string] => [s.id, s.name])]} />
                        <Select label="Show" value={f.show} onValue={(v) => set('show', v)} options={[['', 'All products'], ['weak', 'With a weak listing'], ['low', 'Low stock'], ['one', 'On one channel only']]} />
                    </Grid>
                </form>
                {edit && picked.length > 0 && (
                    <div className="bg-sky flex flex-wrap items-end gap-3 rounded-xl p-3.5">
                        <div className="min-w-52"><Select label={`Write texts for ${many(picked.length, 'product')}`} value={market} onValue={setMarket} options={markets} /></div>
                        <div><Button kind="main" busy={busy} disabled={!market} onClick={() => send({ path: '/catalogue/texts', body: { ids: picked, market }, say: 'The agent has started', then: (r) => go(`/agent/plan/${r.id}`) })}>{`Write, ${many(picked.length, 'AI credit')}`}</Button></div>
                    </div>
                )}
                <Load q={q}>
                    {(d) => (
                        <>
                            <Table head={['Product', 'Code', 'Stock', 'For sale on', 'Margin', '']} keys={d.page.data.map((p) => p.id)} empty={Object.keys(f).length ? 'No product matches. Change the filters.' : <>No products yet. <Link className="link" to="/connect">Connect your store or upload a file</Link></>} rows={d.page.data.map((p) => [
                                <label className="flex items-center gap-3">{edit && <input type="checkbox" aria-label={`Choose ${p.title}`} className="accent-blue size-5 flex-none" checked={picked.includes(p.id)} disabled={picked.length >= MOST && !picked.includes(p.id)} onChange={(e) => setPicked(e.target.checked ? [...picked, p.id] : picked.filter((x) => x !== p.id))} />}<Photo src={p.image} /><span className="min-w-0">{p.title}</span></label>,
                                p.sku ?? '', p.stock === null ? '' : number(p.stock),
                                <span className="flex flex-wrap gap-1.5">{p.places.map((x) => <Link key={x.id} to={`/products/${x.id}`} className="hover:underline"><Pill tone={x.score >= 80 ? 'ok' : x.score >= 50 ? 'info' : 'wait'}>{x.store} {x.score}</Pill></Link>)}</span>,
                                p.margin === null ? '' : <span className={p.margin < 0 ? 'text-bad' : ''}>{number(p.margin)}%</span>, <Button to={`/products/${p.id}`} label={`Open ${p.title}`}>Open</Button>,
                            ])} />
                            <Mut small>The number behind each channel is the quality of the listing, from 0 to 100.</Mut>
                            <Pager page={d.page} go={(n) => setParams({ ...f, page: String(n) })} />
                        </>
                    )}
                </Load>
            </Card>
            {can('data.export') && <Card title="Download approved texts"><Row><div className="min-w-52"><Select label="Marketplace" value={market} onValue={setMarket} options={markets} /></div>{market && <div className="self-end"><Button href={download(`/catalogue/export?market=${market}`)}>Download as CSV</Button></div>}</Row></Card>}
        </Page>
    );
}

type Side = { id: number; title: string; sku: string | null; store: string; image: string | null };
type Pair = { a: Side; b: Side; why: string; sure: boolean };
const Name = ({ s }: { s: Side }) => <span className="flex items-center gap-3"><Photo src={s.image} /><span className="min-w-0"><Link className="link" to={`/products/${s.id}`}>{s.title}</Link><span className="text-mut block text-sm font-normal">{s.store}{s.sku ? `, ${s.sku}` : ''}</span></span></span>;

export function Match() {
    const { can } = useMe();
    const q = useGet<{ pairs: Pair[] }>('/catalogue/match');
    const { send, busy } = useSend<{ matched: number }>();
    const [no, setNo] = useState<string[]>([]);
    const [one, setOne] = useState<{ id: number; title: string } | null>(null);
    const key = (p: Pair) => `${p.a.id}-${p.b.id}`;
    const match = (pairs: [number, number][]) => send({ path: '/catalogue/match', body: { pairs }, then: (r) => { toast(`${many(r.matched, 'product')} matched`); setOne(null); } });
    const edit = can('content.write');
    return (
        <Page title="Match your products" lead="The same product has another code on each marketplace. Match them once.">
            <AreaTabs area="products" open="/products/match" />
            <Load q={q}>
                {(d) => {
                    const pairs = d.pairs.filter((p) => !no.includes(key(p)));
                    const sure = pairs.filter((p) => p.sure);
                    return (
                        <Split side={<><Card title="Why it matters"><Rows><Line title="Stock is counted once" text="Not once for each channel" /><Line title="Profit uses the right cost" text="Enter it once" /><Line title="You see every place" text="And which listing is weak" /></Rows></Card><Card title="Sets"><Mut>A set takes its stock and cost from the products inside. Open the product and press “Build a set”.</Mut></Card></>}>
                            <Card title={pairs.length ? 'Probably the same' : 'Nothing to match'} action={edit && sure.length > 1 && <Button kind="main" busy={busy} onClick={() => match(sure.map((p) => [p.a.id, p.b.id]))}>Accept the {sure.length} sure ones</Button>}>
                                {pairs.length ? <Table head={['Listing', 'Same as', 'Why', '']} keys={pairs.map(key)} rows={pairs.map((p) => [<Name s={p.b} />, <Name s={p.a} />, <Pill tone={p.sure ? 'ok' : 'wait'}>{p.why}</Pill>, edit && <Row><Button disabled={busy} label={`Yes, ${p.b.title} is the same`} onClick={() => match([[p.a.id, p.b.id]])}>Yes, the same</Button><Button disabled={busy} label={`No, ${p.b.title} is different`} onClick={() => setNo([...no, key(p)])}>No</Button></Row>])} /> : <Mut>No more listings look alike. You can still match two yourself below.</Mut>}
                            </Card>
                            {edit && <Card title="Match two yourself">
                                {one ? <><Row between><span>First: <b>{one.title}</b></span><Button onClick={() => setOne(null)}>Choose another</Button></Row><PickProduct key="two" busy={busy} action="Match with" pick={(p) => match([[one.id, p.id]])} /></> : <PickProduct key="one" busy={busy} action="Choose" pick={setOne} />}
                            </Card>}
                        </Split>
                    );
                }}
            </Load>
        </Page>
    );
}

type Bulk = { rows: { id: number; store: string; direct: boolean; now: string; after: string | null; problem: string | null }[]; most: number };
const WHAT: [string, string][] = [['size', 'Add the size to the title'], ['replace', 'Replace words in the title'], ['end', 'Add words to the end of the title']];

export function ChangeMany() {
    const { can } = useMe();
    const stores = useGet<{ stores: { id: number; name: string }[] }>('/catalogue').data?.stores ?? [];
    const { send, now, errors } = useSend<any>();
    const [v, setV] = useState({ what: 'size', find: '', text: '', products: 'weak', store: '' });
    const [list, setList] = useState<Bulk | null>(null);
    const [off, setOff] = useState<number[]>([]);
    const [done, setDone] = useState<{ sent: number; files: number } | null>(null);
    const set = (x: Partial<typeof v>) => { setV({ ...v, ...x }); setList(null); setDone(null); };
    const body = { what: v.what, find: v.find || null, text: v.text || null, products: v.products, stores: v.store ? [Number(v.store)] : [] };
    const good = (list?.rows ?? []).filter((r) => r.after !== null && !off.includes(r.id));
    return (
        <Page title="Change many products" lead="Change one thing on many listings. You see every change before it goes out.">
            <AreaTabs area="products" open="/products/change" />
            <Card>
                <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); setDone(null); send({ path: '/catalogue/change/preview', body, then: (r: Bulk) => { setList(r); setOff([]); } }); }}>
                    <Grid min={220}>
                        <Select label="Which products?" value={v.products} onValue={(x) => set({ products: x })} options={[['weak', 'With a weak listing'], ['all', 'All products']]} />
                        <Select label="Which channel?" value={v.store} onValue={(x) => set({ store: x })} options={[['', 'All channels'], ...stores.map((s): [number, string] => [s.id, s.name])]} />
                        <Select label="What changes?" value={v.what} onValue={(x) => set({ what: x })} options={WHAT} />
                        {v.what === 'replace' && <Field label="Find" value={v.find} onValue={(x) => set({ find: x })} error={errors.find} required />}
                        {v.what !== 'size' && <Field label={v.what === 'replace' ? 'Replace with' : 'Words to add'} value={v.text} onValue={(x) => set({ text: x })} error={errors.text} required={v.what === 'end'} hint={v.what === 'replace' ? 'Leave empty to take it out' : undefined} />}
                    </Grid>
                    <div><Button submit kind={list ? 'plain' : 'main'} busy={now === '/catalogue/change/preview'}>Show the changes</Button></div>
                    <Mut small>No AI credits are used. A size is only added when your shop or your facts name it.</Mut>
                </form>
            </Card>
            {done ? <Card title={`${many(done.sent, 'change')} sent for approval`}><Mut>{done.files > 0 ? `${many(done.files, 'change')} belong to channels without a direct connection. After approval, download them as a file and upload it there.` : 'After approval they go to your shop.'}</Mut><Row><Button kind="main" to="/approvals">Open approvals</Button>{done.files > 0 && can('data.export') && <Button href={download('/catalogue/changes/export')}>Download approved changes</Button>}</Row></Card> : list && (
                <Card title={list.rows.length ? many(list.rows.length, 'listing') : 'Nothing to change'}>
                    {list.rows.length >= list.most && <Note>The first {list.most} are shown. Do the others afterwards.</Note>}
                    {list.rows.length ? <Table head={['Listing', 'Now', 'After', '']} keys={list.rows.map((r) => r.id)} rows={list.rows.map((r) => [
                        r.store, r.now, r.after ?? <span className="text-wait">{r.problem}</span>,
                        r.after ? <Check label="Include" value={!off.includes(r.id)} onValue={(x) => setOff(x ? off.filter((y) => y !== r.id) : [...off, r.id])} /> : r.problem === 'The size is not known' && <Button to={`/products/${r.id}`} label={`Enter the size of ${r.now}`}>Enter it</Button>,
                    ])} /> : <Mut>No listing needs this change.</Mut>}
                    {good.length > 0 && <div><Button kind="main" busy={now === '/catalogue/change'} onClick={() => send({ path: '/catalogue/change', body: { ...body, include: good.map((r) => r.id) }, then: setDone })}>Ask for approval of {number(good.length)}</Button></div>}
                </Card>
            )}
        </Page>
    );
}

type Places = {
    places: { id: number; title: string; sku: string | null; price: string | null; currency: string | null; stock: number | null; score: number; store: string }[];
    set: { parts: { id: number; title: string; quantity: number; stock: number | null }[]; enough_for: number | null } | null;
    markets: { key: string; name: string; used: boolean; text: { id: number; status: string; score: number } | null }[];
};

/** On the page of a product: where it is sold, its set and its texts for marketplaces. */
export function Places({ id }: { id: number }) {
    const { can } = useMe();
    const go = useNavigate();
    const q = useGet<Places>(`/catalogue/${id}`);
    const { send, now, busy } = useSend<any>();
    const [market, setMarket] = useState('');
    const edit = can('content.write');
    if (!q.data) return null;
    const d = q.data;
    const shown = d.markets.filter((m) => m.text || m.used);
    const write = (key: string) => send({ path: `/catalogue/${id}/text`, body: { market: key }, say: 'The text is ready to check', then: (r) => go(`/studio/${r.id}`) });
    return (
        <>
            <Card title="Texts for marketplaces">
                {shown.length > 0 && <Rows>{shown.map((m) => <Line key={m.key} title={m.name} text={m.text ? undefined : 'No text yet'}>{m.text ? <><Score n={m.text.score} /><Status of={m.text.status} /><Button to={`/studio/${m.text.id}`} label={`Open the text for ${m.name}`}>Open</Button></> : edit && <Button busy={now === `/catalogue/${id}/text`} onClick={() => write(m.key)} label={`Write for ${m.name}`}>Write, 1 credit</Button>}</Line>)}</Rows>}
                {edit && <div className="flex flex-wrap items-end gap-3"><div className="min-w-52 flex-1"><Select label="Write for another marketplace" value={market} onValue={setMarket} options={[['', 'Choose'], ...d.markets.filter((m) => !shown.includes(m)).map((m): [string, string] => [m.key, m.name])]} /></div><div><Button disabled={!market || busy} busy={busy && !!market} onClick={() => write(market)}>Write, 1 credit</Button></div></div>}
            </Card>
            <Card title="Where it is for sale" action={<Link className="link" to="/products/match">Match products</Link>}>
                <Table head={['Channel', 'Price', 'Stock', 'Listing', '']} keys={d.places.map((p) => p.id)} rows={d.places.map((p) => [<>{p.store}{p.sku && <span className="text-mut block text-sm font-normal">{p.sku}</span>}</>, money(p.price, p.currency), p.stock === null ? '' : number(p.stock), <Score n={p.score} />, d.places.length > 1 && <Row>{p.id !== id && <Button to={`/products/${p.id}`} label={`Open it on ${p.store}`}>Open</Button>}{edit && <Button disabled={busy} label={`${p.store} is another product`} onClick={() => send({ method: 'DELETE', path: `/catalogue/${p.id}/match`, say: 'Separated' })}>Not the same</Button>}</Row>])} />
            </Card>
            <SetCard key={JSON.stringify(d.set)} id={id} set={d.set} edit={edit} />
        </>
    );
}

function SetCard({ id, set, edit }: { id: number; set: Places['set']; edit: boolean }) {
    const { send, busy } = useSend();
    const [open, setOpen] = useState(false);
    const [parts, setParts] = useState(set?.parts ?? []);
    if (!set && !open) return edit ? <Card title="Is it a set?"><Mut>A set takes its stock and cost from the products inside.</Mut><div><Button onClick={() => setOpen(true)}>Build a set</Button></div></Card> : null;
    const save = (list: typeof parts) => send({ method: 'PUT', path: `/catalogue/${id}/set`, body: { parts: list.map((p) => ({ id: p.id, quantity: p.quantity })) }, say: 'Saved', then: () => setOpen(false) });
    return (
        <Card title="This set holds" action={set && edit && !open && <Button onClick={() => setOpen(true)}>Change</Button>}>
            {!open ? <><Rows>{set!.parts.map((p) => <Line key={p.id} title={<Link className="link" to={`/products/${p.id}`}>{p.title}</Link>} text={p.stock === null ? 'Stock not known' : `${number(p.stock)} in stock`}><b>{p.quantity} ×</b></Line>)}</Rows>{set!.enough_for !== null && <Mut>Enough for {many(set!.enough_for, 'set')}.</Mut>}</> : (
                <>
                    {parts.map((p) => <div key={p.id} className="flex flex-wrap items-end gap-3"><span className="min-w-40 flex-1 pb-2.5">{p.title}</span><div className="w-24"><Field label="Pieces" type="number" min={1} max={999} value={p.quantity} onValue={(v) => setParts(parts.map((x) => (x.id === p.id ? { ...x, quantity: Number(v) } : x)))} /></div><div><Button onClick={() => setParts(parts.filter((x) => x.id !== p.id))} label={`Take out ${p.title}`}>Take out</Button></div></div>)}
                    <PickProduct busy={busy} action="Add" pick={(p) => p.id !== id && !parts.some((x) => x.id === p.id) && setParts([...parts, { ...p, quantity: 1, stock: null }])} />
                    <Row><Button kind="main" busy={busy} disabled={!parts.length || parts.some((p) => !(p.quantity >= 1))} onClick={() => save(parts)}>Save the set</Button><Button onClick={() => { setParts(set?.parts ?? []); setOpen(false); }}>Cancel</Button>{set && <Button kind="danger" disabled={busy} onClick={() => save([])}>It is not a set</Button>}</Row>
                </>
            )}
        </Card>
    );
}
