import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { toast } from '../lib/feedback';
import { lines } from '../lib/form';
import { many, number } from '../lib/format';
import { Area, Button, Card, Field, Grid, How, Load, More, Mut, Page, Pager, Pill, Row, Select, Table, type Paged } from '../lib/ui';
import { useMe } from './me';
import { AreaTabs } from './shared';

type Data = { page: Paged<{ id: number; word: string; theme: string | null; hidden: boolean; products: number; google: { views: number; position: number } | null }>; products: number; hidden: number };

const seen = (d: Data) => d.page.data.some((k) => k.google);

/** The words buyers use, and whether the products use them too. */
export function Keywords() {
    const { can } = useMe();
    const write = can('content.write');
    const [params, setParams] = useSearchParams();
    const [show, find] = [params.get('show') ?? '', params.get('search') ?? ''];
    const [words, setWords] = useState(find);
    const [mine, setMine] = useState('');
    const q = useGet<Data>(`/keywords${search({ show, search: find, page: params.get('page') })}`);
    const { send, busy, errors } = useSend<{ added: number }>();
    const set = (v: Record<string, string>) => setParams(Object.fromEntries(Object.entries({ show, search: find, ...v }).filter(([, x]) => x)));
    return (
        <Page title="Keywords" lead="The words buyers use, and how many of your products use them too.">
            <How steps={['The words come from your research. You can add your own.', 'A word that no product uses is a gap. Write about it, or improve a product that fits.', 'Hide words that do not fit your shop. The AI then leaves them out.']} />
            <AreaTabs area="research" open="/research/keywords" />
            {write && (
                <More title="Add your own words">
                    <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); send({ path: '/keywords', body: { words: lines(mine) }, then: (r) => { setMine(''); toast(r.added ? `${many(r.added, 'word')} added` : 'You already have these words'); } }); }}>
                        <Area label="One word or phrase per line" value={mine} onValue={setMine} error={Object.values(errors)[0]} placeholder={'cotton table runner\ngift for housewarming'} />
                        <Button submit busy={busy} disabled={!mine.trim()}>Add</Button>
                    </form>
                </More>
            )}
            <Load q={q}>
                {(d) => (
                    <Card>
                        <form onSubmit={(e) => { e.preventDefault(); set({ search: words }); }}>
                            <Grid min={200}>
                                <Field label="Find a word" value={words} onValue={setWords} placeholder="Type, then press Enter" />
                                <Select label="Show" value={show} onValue={(v) => set({ show: v })} options={[['', 'Words the AI may use'], ['hidden', `Hidden words (${number(d.hidden)})`]]} />
                            </Grid>
                        </form>
                        <Table head={['Word', 'Group', 'Your products', ...(seen(d) ? ['In Google, 28 days'] : []), '']} empty={show || find ? 'No word fits.' : 'No words yet. Ask a question in the Research Lab, or add your own.'}
                            keys={d.page.data.map((x) => x.id)} rows={d.page.data.map((k) => [
                                k.word, k.theme ?? '', k.products ? `Used by ${number(k.products)} of ${number(d.products)}` : <Pill tone="wait">Not used yet</Pill>,
                                ...(seen(d) ? [k.google ? `Seen ${number(k.google.views)} times, place ${number(k.google.position)}` : ''] : []),
                                write && <Row>{!k.hidden && <Button to={`/studio/new${search({ type: 'blog_outline', brief: `Answer what people want to know when they look for “${k.word}”` })}`} label={`Write about it: ${k.word}`}>Write about it</Button>}<Button disabled={busy} label={`${k.hidden ? 'Use again' : 'Do not use'}: ${k.word}`} onClick={() => send({ method: 'PATCH', path: `/keywords/${k.id}`, body: { hidden: !k.hidden }, say: k.hidden ? 'The AI may use it again' : 'Hidden. The AI leaves it out.' })}>{k.hidden ? 'Use again' : 'Do not use'}</Button></Row>,
                            ])} />
                        <Pager page={d.page} go={(n) => set({ page: String(n) })} />
                        <Mut small>A product counts when its texts contain every part of the word. {seen(d) ? 'The Google figures are about your own shop: how often it was shown for this word.' : 'Nobody measured how often people search for these words.'}</Mut>
                    </Card>
                )}
            </Load>
        </Page>
    );
}
