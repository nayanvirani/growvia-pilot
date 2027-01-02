import { useState } from 'react';
import { search, useGet, useSend } from '../lib/api';
import { useForm } from '../lib/form';
import { many, money, number } from '../lib/format';
import { Area, Button, Card, Field, Grid, How, Load, More, Mut, Note, Page, Pill, Row, Select, Split, Table, Tabs, type Tone } from '../lib/ui';
import { useMe } from './me';

type Counted = { views: number | null; shops: number | null; of_shops: number; names: string[]; low: number | null; high: number | null; price: number | null; left: number | null; left_low: number | null; left_high: number | null; score: number; unknown: string[]; trust: 'high' | 'medium' | 'low' };
type Idea = { id: number; kind: 'product' | 'niche'; name: string; why: string | null; source: 'ai' | 'you'; fits: number | null; cost: number | null; price: number | null; status: 'open' | 'planned'; counted: Counted };
type Data = { items: Idea[]; currency: string; has: { search: boolean; shops: number; fees: boolean }; credits: number };
const TRUST: Record<string, [string, Tone]> = { high: ['High trust', 'ok'], medium: ['Medium trust', 'wait'], low: ['Low trust', 'off'] };
const ASKED = ['People look for it', 'Others sell it', 'What may stay', 'Fits you'];
const FITS = ['', 'Very little', 'Little', 'Partly', 'Well', 'Very well'];
/** Plans, suppliers and countries show costs, so only people who may edit see them. */
export function NewTabs() {
    const { can, has } = useMe();
    const more = ([['Launch plans', '/new-products/launches', 'launch'], ['Suppliers', '/new-products/suppliers', 'suppliers'], ['Countries', '/new-products/countries', 'countries']] as [string, string, string][]).filter(([, , part]) => can('content.write') && has(part));
    return <Tabs items={[...(has('ideas') ? ([['Ideas', '/new-products'], ['Gaps', '/new-products/gaps']] as [string, string][]) : []), ...more.map(([name, to]): [string, string] => [name, to])]} />;
}

export function NewProducts() {
    const { can } = useMe();
    const q = useGet<Data>('/ideas');
    const may = can('content.write');
    return (
        <Page title="New products" lead="What you could sell next. The AI has the ideas. Every figure comes from your own data and public pages.">
            <NewTabs />
            <How steps={['Ask for ideas, or enter one of your own.', 'Enter what one piece would cost you. Then you see what may stay.', 'Press **Plan it**. You get a plan with steps and tasks. Nothing is ordered.']} />
            <Load q={q}>
                {(d) => (
                    <Split side={
                        <>
                            {may && <Look d={d} />}
                            {may && <Scan d={d} />}
                            <Card title="How the score is counted">
                                <Table head={['Part', 'At most']} rows={[['People look for it', '30'], ['What may stay', '30'], ['Few others sell it', '20'], ['Fits you', '20']]} />
                                <Mut small>What is not known counts as weak. A score helps to choose, nothing more. Nobody knows the sales of others.</Mut>
                            </Card>
                        </>
                    }>
                        {(!d.has.search || !d.has.shops || !d.has.fees) && <Note tone="wait">For better scores: {[!d.has.search && 'connect Google Search Console', !d.has.shops && 'watch some similar shops', !d.has.fees && 'enter your fees'].filter(Boolean).join(', ')}. <Row>{!d.has.search && <Button to="/connect/google">Google</Button>}{!d.has.shops && <Button to="/research/shops">Similar shops</Button>}{!d.has.fees && <Button to="/products/prices">Fees</Button>}</Row></Note>}
                        {d.items.map((i) => <One key={i.id} i={i} d={d} may={may} />)}
                        {!d.items.length && <Card><Mut>No ideas yet. Ask for some, or enter one of your own.</Mut></Card>}
                    </Split>
                )}
            </Load>
        </Page>
    );
}

function One({ i, d, may }: { i: Idea; d: Data; may: boolean }) {
    const { send, busy, errors } = useSend();
    const { has } = useMe();
    const [open, setOpen] = useState(false);
    const f = useForm({ cost: i.cost === null ? '' : String(i.cost), price: i.price === null ? '' : String(i.price), fits: String(i.fits ?? '') }, errors);
    const c = i.counted;
    const m = (n: number | null) => money(n, d.currency);
    const put = (body: object, say: string, then?: () => void) => send({ method: 'PUT', path: `/ideas/${i.id}`, body, say, then });
    return (
        <Card title={i.name} action={<Row>{i.status === 'planned' && <Pill tone="info">Planned</Pill>}<Pill tone={c.score >= 65 ? 'ok' : c.score >= 45 ? 'wait' : 'off'}>{c.score} of 100</Pill></Row>}>
            {i.why && <p>{i.why}</p>}
            <Grid min={130}>{[
                c.views === null ? 'Not known' : c.views ? `${number(c.views)} times near your shop` : 'Not near your shop',
                c.shops === null ? 'Not known' : c.shops ? `${c.shops} of ${many(c.of_shops, 'shop')}${c.low !== null ? `, ${c.low === c.high ? m(c.low) : `${m(c.low)} to ${m(c.high)}`}` : ''}` : `None of ${many(c.of_shops, 'shop')}`,
                c.left === null ? (i.cost === null ? 'Enter your cost' : 'Enter a price') : c.left_low !== null && c.left_low !== c.left_high ? `${c.left_low} to ${c.left_high}%` : `${c.left}%`, FITS[i.fits ?? 0] || 'Not known',
            ].map((v, k) => <div key={k}><Mut small>{ASKED[k]}</Mut><b>{v}</b></div>)}</Grid>
            <Row><Mut small>{i.kind === 'niche' ? 'A small market' : 'A product'}, {i.source === 'ai' ? 'idea of the AI' : 'entered by you'}</Mut><Pill tone={TRUST[c.trust][1]}>{TRUST[c.trust][0]}</Pill></Row>
            {open ? (
                <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => put({ cost: v.cost === '' ? null : Number(v.cost), price: v.price === '' ? null : Number(v.price), fits: Number(v.fits) || null }, 'Counted again', () => setOpen(false)))}>
                    <Grid min={170}><Field label={`Cost of one piece, ${d.currency}`} type="number" min={0} step="any" {...f.at('cost')} /><Field label="Your price (optional)" type="number" min={0.01} step="any" {...f.at('price')} hint={c.price !== null && i.price === null ? `The middle of others: ${m(c.price)}` : undefined} /><Select label="Fits you" {...f.at('fits')} options={FITS.map((n, k) => [k || '', n || 'Not known'])} /></Grid>
                    <Row><Button submit kind="main" busy={busy}>Count</Button><Button onClick={() => setOpen(false)}>Cancel</Button></Row>
                </form>
            ) : may && <Row>{has('launch') ? i.status === 'open' && <Button kind="main" label={`Plan it: ${i.name}`} to={`/new-products/launches/new${search({ idea: i.id, name: i.name, cost: i.cost, price: i.price ?? c.price })}`}>Plan it</Button> : i.status === 'open' && <Button kind="main" busy={busy} label={`Plan it: ${i.name}`} onClick={() => put({ status: 'planned' }, 'You have a task for it now')}>Plan it</Button>}<Button label={`Enter figures: ${i.name}`} onClick={() => setOpen(true)}>Enter figures</Button><Button busy={busy} label={`Remove: ${i.name}`} onClick={() => put({ status: 'no' }, 'Removed')}>Not for us</Button></Row>}
        </Card>
    );
}

function Look({ d }: { d: Data }) {
    const { send, busy } = useSend<{ found: number }>();
    const [wish, setWish] = useState('');
    const [found, setFound] = useState<number | null>(null);
    return (
        <Card title="Look for ideas">
            <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); send({ path: '/ideas/find', body: { wish: wish || null }, then: (r) => setFound(r.found) }); }}>
                <Area label="What do you wish for? (optional)" rows={2} value={wish} onValue={setWish} placeholder="Small gifts under 500 rupees" maxLength={300} />
                <Row><Button submit kind="main" busy={busy}>Find ideas</Button><Mut small>Uses {many(d.credits, 'AI credit')}</Mut></Row>
            </form>
            {found !== null && <Note tone="ok">{found ? `${many(found, 'new idea')} found.` : 'Nothing new this time. Try another wish.'}</Note>}
            <Mut small>The AI sees the names of your products and of products in shops you watch. It never sees your costs.</Mut>
        </Card>
    );
}

function Scan({ d }: { d: Data }) {
    const { send, busy, errors } = useSend();
    const empty = { name: '', kind: 'product', cost: '', price: '' };
    const f = useForm(empty, errors);
    return (
        <Card title="Check your own idea">
            <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ path: '/ideas', body: { name: v.name, kind: v.kind, cost: v.cost === '' ? null : Number(v.cost), price: v.price === '' ? null : Number(v.price) }, say: 'It is in the list, with its score', then: () => f.setValues(empty) }))}>
                <Field label="Name, as a buyer would search for it" {...f.at('name')} placeholder="Linen table runner 180 cm" maxLength={150} required />
                <Select label="What is it?" {...f.at('kind')} options={[['product', 'A product'], ['niche', 'A small market']]} />
                <Field label={`Cost of one piece, ${d.currency} (optional)`} type="number" min={0} step="any" {...f.at('cost')} />
                <Field label="Your price (optional)" type="number" min={0.01} step="any" {...f.at('price')} />
                <Row><Button submit busy={busy}>Check it</Button><Mut small>No AI credit</Mut></Row>
            </form>
        </Card>
    );
}

type Gap = { word: string; views: number; near: { id: number; title: string; sold_out: boolean } | null };
export function Gaps() {
    const { can } = useMe();
    const q = useGet<{ items: Gap[]; has_search: boolean }>('/ideas/gaps');
    const { send, now } = useSend();
    return (
        <Page title="Gaps" lead="What people look for near your shop, and you do not have it.">
            <NewTabs />
            <Load q={q}>
                {(d) => !d.has_search ? <Card><p>This page needs the search words of Google Search Console.</p><Row><Button to="/connect/google" kind="main">Connect Google</Button></Row></Card> : (
                    <>
                        <Card title="Searched, and not in your shop">
                            <Table head={['They look for', 'How often', 'You have', '']} keys={d.items.map((g) => g.word)} rows={d.items.map((g) => [
                                g.word, `${number(g.views)} times`, g.near ? `${g.near.title}${g.near.sold_out ? ', sold out' : ''}` : 'Nothing like it',
                                <Row key="b">{g.near?.sold_out && <Button to={`/products/${g.near.id}`} label={`See ${g.near.title}`}>See it</Button>}{can('content.write') && <Button busy={now === '/ideas' ? true : undefined} label={`Make an idea: ${g.word}`} onClick={() => send({ path: '/ideas', body: { name: g.word.slice(0, 150) }, say: 'It is in your ideas now' })}>Make it an idea</Button>}</Row>,
                            ])} empty="No gaps found. For each word with at least 20 views you have something that fits." />
                            <Mut small>“How often” is how many times Google showed your shop for it in about 4 weeks. Many more people may have searched.</Mut>
                        </Card>
                        <More title="What we never do"><p>We do not invent sales of others: no platform tells them. We only read public pages that allow it. And we do not promise that something will sell.</p></More>
                    </>
                )}
            </Load>
        </Page>
    );
}
