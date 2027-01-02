import { useState } from 'react';
import { useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { day, many, money, number, when } from '../lib/format';
import { Bar, Button, Card, Field, Grid, How, Line, Load, More, Mut, Note, Out, Page, Pill, Row, Rows, Table, Tile, type Tone } from '../lib/ui';
import { useMe } from './me';
import { AreaTabs } from './shared';

type Shop = { id: number; name: string; host: string; url: string; status: 'new' | 'ok' | 'failed'; error: string | null; delivery: string | null; offer: string | null; products: number | null; checked_at: string | null; next_at: string | null; currency: string | null; band: { low: number; middle: number; high: number; prices: number; own: number | null } | null };
type Change = { id: number; kind: string; title: string; compare: string | null; url: string | null; created_at: string; competitor: { name: string } };
type Shops = { shops: Shop[]; most: number; changes: Change[]; found: { host: string; title: string }[]; own: number };
const KIND: Record<string, [string, Tone]> = { price: ['Price', 'wait'], new: ['New product', 'info'], gone: ['Gone', 'off'], delivery: ['Delivery', 'info'], offer: ['Offer', 'wait'], article: ['Article', 'info'] };

export function Competitors() {
    const { can } = useMe();
    const edit = can('content.write');
    // The first look takes a moment. Ask again until every shop has been read.
    const q = useGet<Shops>('/competitors', (d) => (d?.shops.some((s) => s.status === 'new') ? 4000 : false));
    const { send, now, busy, errors } = useSend<Shops>();
    const [address, setAddress] = useState('');
    const [made, setMade] = useState<number[]>([]);
    const add = (a: string) => send({ path: '/competitors', body: { address: a }, say: 'Added. The first look starts now.', then: () => setAddress('') });
    const remove = async (s: Shop) => { if ((await ask({ title: `Stop watching ${s.name}?`, text: 'Its changes are removed from this page.', action: 'Stop watching', danger: true })) !== null) send({ method: 'DELETE', path: `/competitors/${s.id}`, say: 'Removed' }); };
    const task = (c: Change) => send({ path: '/tasks', body: { title: `${c.competitor.name}: ${c.title}`.slice(0, 200) }, say: 'Task made', then: () => setMade((m) => [...m, c.id]) });
    return (
        <Page title="Competitors" lead="See what similar shops change, without visiting them yourself.">
            <How steps={['Add up to 10 shops that sell things like yours.', 'Every Monday the app looks at their public pages and compares them with the week before.', 'You see changed prices, new products, delivery offers and articles. You decide what to do.']} />
            <AreaTabs area="research" open="/research/shops" />
            <Load q={q}>
                {(d) => (
                    <>
                        <Card title="What changed" action={edit && d.shops.length > 0 && <Button busy={now === '/competitors/look'} onClick={() => send({ path: '/competitors/look', say: 'Looking. New changes appear here.' })}>Look now</Button>}>
                            {d.changes.length ? (
                                <Rows>
                                    {d.changes.map((c) => (
                                        <Line key={c.id} title={<><Pill tone={KIND[c.kind]?.[1]}>{KIND[c.kind]?.[0] ?? c.kind}</Pill> {c.competitor.name}</>} text={<><span className="text-ink block text-base">{c.title}</span>{c.compare && <span className="text-ink block">{c.compare}</span>}{day(c.created_at)}</>}>
                                            {c.url && <Out to={c.url}>See the page</Out>}
                                            {edit && (made.includes(c.id) ? <Pill tone="ok">Task made</Pill> : <Button disabled={busy} onClick={() => task(c)} label={`Make a task: ${c.title}`}>Make a task</Button>)}
                                            {edit && c.kind === 'article' && <Button to={`/studio/new?type=blog_outline&brief=${encodeURIComponent(c.title.replace(/^Wrote about: /, ''))}`}>Write my own</Button>}
                                        </Line>
                                    ))}
                                </Rows>
                            ) : <Mut>{d.shops.length ? 'No changes yet. The first look only remembers how things are. From the second look on you see what changed.' : 'Add a shop below to start.'}</Mut>}
                        </Card>
                        <Card title={`Shops you watch: ${d.shops.length} of ${d.most}`}>
                            {d.shops.length > 0 && (
                                <Table head={['Shop', 'Products', 'Prices', 'Delivery', 'Last look', '']} keys={d.shops.map((s) => s.id)} rows={d.shops.map((s) => [
                                    <><Out to={s.url}>{s.name}</Out>{s.error && <span className="text-bad block text-sm font-normal">{s.error}</span>}</>,
                                    s.products === null ? 'Not read yet' : s.products ? `${number(s.products)}${s.products >= 100 ? ' or more' : ''}` : 'Not readable', s.band && s.currency ? <>{money(s.band.low, s.currency)} to {money(s.band.high, s.currency)}<span className="text-mut block text-sm">Middle {money(s.band.middle, s.currency)}{s.band.own !== null && `, yours ${money(s.band.own, s.currency)}`}</span></> : 'Too few read', <>{s.delivery ?? 'Nothing found'}{s.offer && <span className="text-mut block text-sm">Offer: {s.offer}</span>}</>, s.status === 'new' ? <Pill tone="info">Looking…</Pill> : when(s.checked_at),
                                    edit ? <Button onClick={() => void remove(s)} label={`Stop watching ${s.name}`}>Remove</Button> : '',
                                ])} />
                            )}
                            {d.shops.length > 0 && <Mut small>Your own shop: {many(d.own, 'active product')}. The middle price is the one with as many cheaper as dearer products. A different middle can also mean different products.</Mut>}
                            {edit && d.shops.length < d.most && (
                                <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); add(address); }}>
                                    <Field label="Address of a shop" value={address} onValue={setAddress} placeholder="shop.com" error={errors.address} required />
                                    <Button submit kind="main" busy={now === '/competitors'}>Watch this shop</Button>
                                </form>
                            )}
                        </Card>
                        {edit && d.found.length > 0 && d.shops.length < d.most && <Card title="Found in your research"><Rows>{d.found.map((f) => <Line key={f.host} title={f.title} text={f.host}><Button disabled={busy} onClick={() => add(f.host)} label={`Watch ${f.host}`}>Watch</Button></Line>)}</Rows></Card>}
                        <Mut small>Only public pages are read, slowly, and only where the shop allows it. Uses no AI credits. Do not copy texts or pictures of other shops.</Mut>
                    </>
                )}
            </Load>
        </Page>
    );
}

type Result = { pages: number; ok: number; now: number; improve: number; at: string };
type Problem = { key: string; level: 'now' | 'improve'; name: string; todo: string; count: number; pages: { url: string; title: string | null; product_id: number | null; n: number }[]; products: number[] };
type Check = { address: string | null; status: 'running' | 'done' | 'failed' | null; done: number; total: number | null; result: Result | null; before: Result | null; most: number; problems: Problem[]; articles: Change[] };

export function GoogleCheck() {
    const { can } = useMe();
    const edit = can('content.write');
    const q = useGet<Check>('/page-check', (d) => (d?.status === 'running' ? 3000 : false));
    const { send, now } = useSend();
    const list = (d: Check, level: Problem['level']) => d.problems.filter((p) => p.level === level);
    const start = <Button kind="main" busy={now === '/page-check'} disabled={q.data?.status === 'running' || !q.data?.address} onClick={() => send({ path: '/page-check', say: 'The check started' })}>{q.data?.result ? 'Check again' : 'Check my shop'}</Button>;
    return (
        <Page title="Google check" lead="Can Google find and understand the pages of your shop?" actions={edit && start}>
            <How steps={['Press the button. The app reads up to 80 pages of your shop, like a search engine does.', 'Repair the red ones first. Google may not show these pages.', 'Let the agent write missing titles and descriptions. You approve them.', 'Check again to see what got better.']} />
            <AreaTabs area="research" open="/research/google" />
            <Load q={q}>
                {(d) => (
                    <>
                        {!d.address && <Note tone="wait">The address of your shop is not known yet. Connect your shop, or enter it when you start the AI agent.</Note>}
                        {d.status === 'running' && <Card title="Reading your pages"><Bar label={d.address ?? 'Your shop'} value={d.done} max={d.total ?? 1} text={d.total ? undefined : 'Looking for your pages'} /><Mut>You can leave this page. You get a notice when it is done.</Mut></Card>}
                        {d.status === 'failed' && <Note tone="bad">The check stopped before the end. Please start it again.</Note>}
                        {!d.result && d.status !== 'running' && d.address && <Card><p>{d.address} was not checked yet. It takes a few minutes and uses no AI credits.</p></Card>}
                        {d.result && d.status !== 'running' && (
                            <>
                                <Grid min={210}>
                                    <Tile name="Without problems" value={number(d.result.ok)} text={`of ${many(d.result.pages, 'page')}${d.before ? `, ${number(d.before.ok)} of ${number(d.before.pages)} before` : ''}`} />
                                    <Tile name="Repair now" value={number(d.result.now)} text={d.before ? `${number(d.before.now)} before` : 'Google may not show them'} />
                                    <Tile name="Could be better" value={number(d.result.improve)} text={d.before ? `${number(d.before.improve)} before` : 'They work, but lose visitors'} />
                                </Grid>
                                <Mut small>{d.address}, checked {when(d.result.at)}</Mut>
                                {(['now', 'improve'] as const).map((level) => list(d, level).length > 0 && (
                                    <section key={level} className="flex flex-col gap-3.5">
                                        <h2 className="text-lg font-bold">{level === 'now' ? 'Repair now' : 'Could be better'}</h2>
                                        {list(d, level).map((p) => <Trouble key={p.key} p={p} edit={edit} />)}
                                    </section>
                                ))}
                                {!d.problems.length && <Note tone="ok">No problems were found on these pages.</Note>}
                            </>
                        )}
                        {d.articles.length > 0 && <Card title="Pages you may not have yet"><Mut small>Other shops you watch wrote about these things.</Mut><Rows>{d.articles.map((a) => <Line key={a.id} title={a.title.replace(/^Wrote about: /, '')} text={a.competitor.name}>{edit && <Button to={`/studio/new?type=blog_outline&brief=${encodeURIComponent(a.title.replace(/^Wrote about: /, ''))}`}>Write my own</Button>}</Line>)}</Rows></Card>}
                        <Mut small>This check finds technical problems. Nobody can promise a place in Google. After a repair it can take days or weeks until Google reads a page again.</Mut>
                    </>
                )}
            </Load>
        </Page>
    );
}

function Trouble({ p, edit }: { p: Problem; edit: boolean }) {
    const { send, busy } = useSend();
    return (
        <Card title={p.name} action={<Pill tone={p.level === 'now' ? 'bad' : 'wait'}>{many(p.count, 'page')}</Pill>}>
            <p>{p.todo}</p>
            {edit && p.products.length > 0 && <Row><Button kind="main" busy={busy} onClick={() => send({ path: '/products/improve', body: { ids: p.products }, say: 'The agent writes new texts. You find them under Approvals.' })}>Let the agent write {many(p.products.length, 'text')}</Button><Mut small>1 AI credit each</Mut></Row>}
            <More title="Which pages?">
                <Rows>{p.pages.map((x) => <Line key={x.url} title={<Out to={x.url}>{x.title ?? x.url}</Out>} text={<span className="[overflow-wrap:anywhere]">{x.url}{p.key === 'no_alt' && `, ${many(x.n, 'picture')}`}{p.key === 'heavy' && `, ${many(x.n, 'file')}`}</span>}>{x.product_id && <Button to={`/products/${x.product_id}`} label={`Open the product ${x.title ?? ''}`}>Product</Button>}</Line>)}</Rows>
                {p.count > p.pages.length && <Mut small>And {number(p.count - p.pages.length)} more.</Mut>}
            </More>
        </Card>
    );
}
