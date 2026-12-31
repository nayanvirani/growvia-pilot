import { useState } from 'react';
import { useGet } from '../lib/api';
import { many, number } from '../lib/format';
import { Bar, Bullets, Card, Grid, Load, Mut, Page, Select, Split, Table, Tabs, Tile } from '../lib/ui';
import { REASONS, TYPES } from '../tenant/types';
import { TABS } from './Errors';

type Counts = { written: number; used: number; unchanged: number; rejected: number; good: number; bad: number };
type Data = { total: Counts; types: (Counts & { type: string })[]; reasons: { reason: string; n: number }[] };

const part = (n: number, of: number) => (of ? `${Math.round((100 * n) / of)}%` : 'None yet');

export function Texts() {
    const [days, setDays] = useState('30');
    const q = useGet<Data>(`/text-quality?days=${days}`);
    return (
        <Page title="Text quality" lead="Do customers use what the AI writes? Only counts are shown, never their texts." back={['Overview', '/']}>
            <Tabs items={TABS} />
            <div className="max-w-60"><Select label="Written in" value={days} onValue={setDays} options={[['30', 'The last 30 days'], ['90', 'The last 90 days']]} /></div>
            <Load q={q}>
                {({ total: t, types, reasons }) => (
                    <>
                        <Grid min={210}>
                            <Tile name="Used" value={part(t.used, t.written)} text={`${number(t.used)} of ${many(t.written, 'text')} approved or published`} />
                            <Tile name="Used without a change" value={part(t.unchanged, t.used)} text={`${number(t.unchanged)} of ${many(t.used, 'used text')}`} />
                            <Tile name="Rejected" value={part(t.rejected, t.written)} text={many(t.rejected, 'text')} />
                            <Tile name="Rated good" value={part(t.good, t.good + t.bad)} text={many(t.good + t.bad, 'rating')} />
                        </Grid>
                        <Split side={
                            <Card title="Why people were not happy">
                                {t.bad ? reasons.map((r) => <Bar key={r.reason} label={REASONS[r.reason]} value={r.n} max={t.bad} text={number(r.n)} />) : <Mut>No bad rating in this time.</Mut>}
                                <Mut small>One rating can have several reasons, or none.</Mut>
                            </Card>
                        }>
                            <Card title="By kind of text">
                                <Table head={['Kind', 'Written', 'Used', 'Unchanged', 'Rejected', 'Good', 'Not good']} empty="The AI has not written a text in this time." rows={types.map((x) => [TYPES[x.type] ?? x.type, number(x.written), number(x.used), number(x.unchanged), number(x.rejected), number(x.good), number(x.bad)])} />
                            </Card>
                        </Split>
                        <Card title="What to do with it">
                            <Bullets items={['Many texts rejected: run the quality check of your AI provider, or put a better model first.', 'Often “not true”: ask the customer to fill in the facts of their products.', 'Few texts used but none rejected: they wait. Remind the customer to look at the approvals.']} />
                            <Mut small>Drafts and texts that wait for approval count as written, not as used. Deleted texts are not counted.</Mut>
                        </Card>
                    </>
                )}
            </Load>
        </Page>
    );
}
