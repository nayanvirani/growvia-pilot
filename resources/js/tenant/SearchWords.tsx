import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { many, number, when } from '../lib/format';
import { Button, Card, Field, Grid, How, Load, Mut, Out, Page, Pager, Pill, Row, Select, Table, Tile, type Paged } from '../lib/ui';
import { useMe } from './me';
import { AreaTabs } from './shared';

type Found = { id: number; name: string; clicks: number; views: number; position: number; clicks_before: number | null; position_before: number | null; known: boolean };
type Data = { connected: boolean; possible: boolean; site: string | null; read_at: string | null; clicks: number; views: number; clicks_before: number | null; chances: number; page: Paged<Found> };

/** What people typed into Google before they saw the shop. */
export function SearchWords() {
    const { can } = useMe();
    const write = can('content.write');
    const [params, setParams] = useSearchParams();
    const [show, find] = [params.get('show') ?? '', params.get('search') ?? ''];
    const [words, setWords] = useState(find);
    const q = useGet<Data>(`/search-words${search({ show, search: find, page: params.get('page') })}`);
    const { send, busy } = useSend();
    const set = (v: Record<string, string>) => setParams(Object.fromEntries(Object.entries({ show, search: find, ...v }).filter(([, x]) => x)));
    const pages = show === 'pages';
    return (
        <Page title="Google search" lead="What people type into Google before they see your shop.">
            <AreaTabs area="research" open="/research/search" />
            <How steps={['Google Search Console counts how often your shop is shown and opened.', '“Good chances” are words where you are on place 4 to 20. A better text can bring you to the top.', 'The best of these words go to your keyword list by themselves. Your AI uses them in new texts.']} />
            <Load q={q}>
                {(d) => (!d.connected && !d.read_at ? (
                    <Card title={d.possible ? 'Connect Google first' : 'Not available yet'}>
                        <p>{d.possible ? 'Connect Google and choose your website from Search Console. It is free.' : 'Your provider has not switched this on yet.'}</p>
                        {d.possible && <Row><Button kind="main" to="/connect/google">Connect Google</Button><Out to="https://search.google.com/search-console">Open Search Console</Out></Row>}
                        {d.possible && <Mut small>Google is already connected? Connect it again and tick the box for Search Console.</Mut>}
                    </Card>
                ) : !d.read_at ? <Card title="Being read"><Mut>The figures appear here within an hour. A new website in Search Console needs a few days until Google has figures.</Mut></Card> : (
                    <>
                        <Grid min={210}>
                            <Tile name="Visits from Google" value={number(d.clicks)} text={d.clicks_before === null ? 'in 28 days' : `in 28 days, ${number(d.clicks_before)} in the 28 days before`} />
                            <Tile name="Shown in Google" value={number(d.views)} text="times in 28 days" />
                            <Tile name="Good chances" value={number(d.chances)} text="words where you are almost at the top" />
                        </Grid>
                        <Card>
                            <form onSubmit={(e) => { e.preventDefault(); set({ search: words, page: '' }); }}>
                                <Grid min={200}>
                                    <Field label="Find" value={words} onValue={setWords} placeholder="Type, then press Enter" />
                                    <Select label="Show" value={show} onValue={(v) => set({ show: v, page: '' })} options={[['', 'All words'], ['chances', 'Good chances'], ['pages', 'Pages of your shop']]} />
                                </Grid>
                            </form>
                            <Table head={[pages ? 'Page' : 'Word', 'Visits', 'Shown', 'Place', ...(pages ? [] : [''])]} empty="Nothing found." keys={d.page.data.map((r) => r.id)} rows={d.page.data.map((r) => [
                                pages ? <Out to={r.name}>{r.name.replace(/^https?:\/\/[^/]+/, '') || '/'}</Out> : r.name, <>{number(r.clicks)}{r.clicks_before !== null && <span className="text-mut block text-sm">{number(r.clicks_before)} before</span>}</>, number(r.views), <Place r={r} />,
                                ...(pages ? [] : [write && <Row><Button to={`/studio/new${search({ type: 'blog_outline', brief: `Answer what people want to know when they look for “${r.name.slice(0, 120)}”` })}`} label={`Write about it: ${r.name}`}>Write about it</Button>{r.known ? <Pill tone="ok">In your list</Pill> : <Button disabled={busy} label={`Add to keywords: ${r.name}`} onClick={() => send({ path: '/keywords', body: { words: [r.name.slice(0, 120)] }, say: 'Added. Your AI uses it from now on.' })}>Add to keywords</Button>}</Row>]),
                            ])} />
                            <Pager page={d.page} go={(n) => set({ page: String(n) })} />
                            <Mut small>{d.site && `${d.site.replace('sc-domain:', '')}. `}Read {when(d.read_at)}. Google leaves out very rare words, so the list does not add up to all visits. It knows the last days only after about three days.</Mut>
                        </Card>
                        {d.chances > 0 && show !== 'chances' && <Row><Button onClick={() => set({ show: 'chances', page: '' })}>Show {many(d.chances, 'good chance')}</Button></Row>}
                    </>
                ))}
            </Load>
        </Page>
    );
}

function Place({ r }: { r: Found }) {
    const moved = r.position_before === null ? 0 : Math.round((r.position_before - r.position) * 10) / 10;
    return <>{number(r.position)}{Math.abs(moved) >= 0.5 && <span className={`block text-sm ${moved > 0 ? 'text-ok' : 'text-bad'}`}>{moved > 0 ? `${number(moved)} better` : `${number(-moved)} worse`}</span>}</>;
}
