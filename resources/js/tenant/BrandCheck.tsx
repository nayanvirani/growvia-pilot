import { useGet } from '../lib/api';
import { many, money, number } from '../lib/format';
import { Button, Card, Grid, Line, Load, Mut, Note, Out, Page, Pill, Row, Rows, Split, Table, Tile } from '../lib/ui';
import { useMe } from './me';

type Shop = { name: string; url: string | null; currency: string | null; middle: number | null; delivery: string | null; says: string | null; offer: string | null };
type Data = { texts: number; score: number | null; rules: { never: number; tone: boolean }; found: { key: string; say: string; count: number; places: { group: string; title: string; link: string }[] }[]; buyers: { stars: number; reviews: number; topics: { name: string; all: number; bad: number }[] } | null; shops: Shop[] };

export function BrandCheck() {
    const q = useGet<Data>('/brand/check');
    const { can } = useMe();
    return (
        <Page title="The same everywhere?" lead="Do your texts follow your own rules, in every shop and post?" back={['Your brand', '/studio/brand']}>
            <Load q={q}>
                {(d) => (
                    <>
                        <Grid min={220}>
                            <Tile name="Texts that fit" value={d.score === null ? 'Not known' : `${d.score} of 100`} text={`${many(d.texts, 'text')} looked at`} />
                            <Tile name="Things to repair" value={number(d.found.length)} text={d.found.length ? 'The most frequent first' : 'Nothing found'} />
                            <Tile name="What buyers say" value={d.buyers ? `${d.buyers.stars} of 5` : 'Not known'} text={d.buyers ? many(d.buyers.reviews, 'review') : 'No reviews yet'} />
                        </Grid>
                        {!d.rules.never && <Note tone="wait">You have no list of words to avoid yet, so only loud texts are found. <Row><Button to="/studio/brand">Write your rules</Button></Row></Note>}
                        <Split side={
                            <>
                                {d.buyers && d.buyers.topics.length > 0 && <Card title="What buyers write about"><Rows>{d.buyers.topics.map((t) => <Line key={t.name} title={t.name} text={`${many(t.all, 'review')}${t.bad ? `, ${t.bad} unhappy` : ''}`} />)}</Rows></Card>}
                                <Card title="What this cannot see"><Mut>Pictures and logos on other pages. Look at your marketplace and social pages yourself when your logo changes.</Mut></Card>
                            </>
                        }>
                            {d.found.map((f) => (
                                <Card key={f.key} title={f.say} action={<Pill tone="wait">{many(f.count, 'text')}</Pill>}>
                                    <Rows>{f.places.map((p) => <Line key={p.link} title={p.title} text={p.group}><Button to={p.link} label={`Open: ${p.title}`}>{can('content.write') ? 'Repair it' : 'Open'}</Button></Line>)}</Rows>
                                    {f.count > f.places.length && <Mut small>And {f.count - f.places.length} more.</Mut>}
                                </Card>
                            ))}
                            {!d.found.length && <Card><p>{d.texts ? 'Every text follows your rules.' : 'There are no products or texts yet.'}</p></Card>}
                            <Card title="You and similar shops">
                                {d.shops.length ? <Table head={['', ...d.shops.map((s) => s.name)]} rows={[
                                    ['Says about itself', ...d.shops.map((s) => s.says ?? (s.url ? 'Not read yet' : 'Your brand page'))], ['Middle price', ...d.shops.map((s) => (s.middle === null ? 'Not known' : money(s.middle, s.currency)))],
                                    ['Delivery', ...d.shops.map((s) => s.delivery ?? 'Not found')], ['Offer now', ...d.shops.map((s) => s.offer ?? (s.url ? 'None seen' : 'See your offers'))], ['', ...d.shops.map((s) => (s.url ? <Out key="u" to={s.url}>Open the shop</Out> : ''))],
                                ]} /> : <Row><Mut>Watch some similar shops. Then you see here how you differ.</Mut><Button to="/research/shops">Choose shops</Button></Row>}
                                {d.shops.length > 0 && <Mut small>From their public pages, read once a week.</Mut>}
                            </Card>
                        </Split>
                    </>
                )}
            </Load>
        </Page>
    );
}
