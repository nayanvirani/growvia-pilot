import { useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { download, search, useGet, useSend } from '../lib/api';
import { day, money, number, when } from '../lib/format';
import { Button, Card, Field, Grid, How, Line, Load, Mut, Page, Pager, Pill, Row, Rows, Select, Split, Table, type Paged } from '../lib/ui';
import { useMe } from './me';
import { Score, Status, useGoal } from './shared';
import { PROVIDERS, TYPES } from './types';

type Product = { id: number; title: string; sku: string | null; price: string | null; currency: string | null; stock: number | null; score: number; images: string[] | null; store: { id: number; name: string; platform: string; status?: string } };
type Full = Product & { description: string | null; meta_title: string | null; meta_description: string | null; url: string | null; specs: { name?: string; value?: string }[] | null; variants: number; options: { title: string; sku: string | null; price: string | number | null; stock: number | null }[] | null; updated_at: string; checks: { label: string; passed: boolean; points: number }[]; drafts: { id: number; type: string; title: string; status: string; meta: { positioning?: string } | null; created_at: string }[] };

export const Photo = ({ src }: { src?: string | null }) => (src ? <img src={src} alt="" loading="lazy" referrerPolicy="no-referrer" className="bg-ground size-11 flex-none rounded-lg object-cover" /> : <span className="bg-ground size-11 flex-none rounded-lg" aria-hidden />);

export function Products() {
    const { can } = useMe();
    const goal = useGoal();
    const [params, setParams] = useSearchParams();
    const f = Object.fromEntries(params) as Record<string, string>;
    const [words, setWords] = useState(f.search ?? '');
    const q = useGet<{ stores: { id: number; name: string }[]; page: Paged<Product>; low_stock: number }>(`/products${search(f)}`);
    const set = (key: string, value: string) => setParams(Object.fromEntries(Object.entries({ ...f, page: '', [key]: value }).filter(([, v]) => v)), { replace: true });
    return (
        <Page title="Products" lead="One catalogue across your stores. The weakest listings come first."
            actions={<>{can('data.export') && <Button href={download('/products/export')}>Export CSV</Button>}{can('stores.manage') && <Button kind="main" to="/connect">Add products</Button>}</>}
            agent={goal.can && q.data?.page.total ? { text: 'The agent can rewrite the weakest listings for you. You check each one before it goes live.', action: 'Improve my weakest listings', busy: goal.busy, onClick: () => goal.ask('Improve my 5 weakest product listings') } : null}>
            <How steps={['Open a product with a low score. The page shows what is missing.', 'Press **Write a better listing** and check the text.', 'Approve it. Then your store is updated.']} />
            <Card>
                <form onSubmit={(e) => { e.preventDefault(); set('search', words); }}>
                    <Grid min={170}>
                        <Field label="Search" value={words} onValue={setWords} placeholder="Name or code, then Enter" />
                        <Select label="Store" value={f.store} onValue={(v) => set('store', v)} options={[['', 'All stores'], ...(q.data?.stores ?? []).map((s): [number, string] => [s.id, s.name])]} />
                        <Select label="Score" value={f.score} onValue={(v) => set('score', v)} options={[['', 'Any score'], ['weak', 'Below 50'], ['fair', '50 to 79'], ['good', '80 or more']]} />
                        <Select label="Stock" value={f.low_stock} onValue={(v) => set('low_stock', v)} options={[['', 'Any stock'], ['1', 'Low stock']]} />
                    </Grid>
                </form>
                <Load q={q}>
                    {(d) => (
                        <>
                            <Table head={['Product', 'Store', 'Price', 'Stock', 'Score', '']} empty={Object.keys(f).length ? 'No product matches. Change the filters.' : <>No products yet. <Link className="link" to="/connect">Connect your store or upload a file</Link></>}
                                rows={d.page.data.map((p) => [
                                    <span className="flex items-center gap-3"><Photo src={p.images?.[0]} /><span className="min-w-0">{p.title}</span></span>, p.store.name, money(p.price, p.currency),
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

export function Product() {
    const { id } = useParams();
    const go = useNavigate();
    const { can } = useMe();
    const q = useGet<Full>(`/products/${id}`);
    const { send, busy } = useSend<{ id: number }>();
    return (
        <Load q={q}>
            {(p) => {
                const facts = [['Title', p.title], ['Description', p.description], ['Title for Google', p.meta_title], ['Description for Google', p.meta_description], ['Code (SKU)', p.sku], ['Photos', String(p.images?.length ?? 0)], ['Variants', p.variants > 1 ? String(p.variants) : null], ['Details', p.specs?.map((s) => [s.name, s.value].filter(Boolean).join(': ')).join(', ')]];
                const positioning = p.drafts.find((d) => d.meta?.positioning)?.meta?.positioning;
                return (
                    <Page title={p.title} back={['Products', '/products']} lead={[`${p.store.name}, ${PROVIDERS[p.store.platform] ?? p.store.platform}`, money(p.price, p.currency), p.stock !== null && `${number(p.stock)} in stock`].filter(Boolean).join(', ')}
                        actions={<>{p.url && <Button href={p.url}>View in store</Button>}{can('content.write') && <Button kind="main" busy={busy} onClick={() => send({ path: `/products/${id}/improve`, say: 'The new text is ready to check', then: (r) => go(`/studio/${r.id}`) })}>Write a better listing</Button>}</>}>
                        <Split side={
                            <>
                                <Card title={<>Why the score is <Score n={p.score} /></>}>
                                    <Rows>{p.checks.map((c) => <Line key={c.label} title={c.label} text={c.passed ? undefined : `Worth ${c.points} points`}><Pill tone={c.passed ? 'ok' : 'bad'}>{c.passed ? 'Good' : 'Missing'}</Pill></Line>)}</Rows>
                                </Card>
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
                            </Card>
                            {!!p.options?.length && (
                                <Card title={`Variants, ${p.options.length}`}>
                                    <Table head={['Variant', 'Code (SKU)', 'Price', 'Stock']} rows={p.options.map((o) => [o.title, o.sku ?? '', money(o.price, p.currency), o.stock === null ? 'Not counted' : o.stock > 0 ? number(o.stock) : <Pill tone="bad">Sold out</Pill>])} />
                                </Card>
                            )}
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
