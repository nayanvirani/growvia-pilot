import { useState } from 'react';
import { Link } from 'react-router-dom';
import { search, useGet } from '../lib/api';
import { many, number, when } from '../lib/format';
import { Bar, Card, Grid, Load, Mut, Page, Pager, Pill, Row, Rows, Select, Split, Tabs, Tile, type Paged } from '../lib/ui';
import { TABS } from './Errors';

type Answer = { id: number; score: number; hours_saved: number | null; would_pay: Pay | null; missing: string | null; created_at: string; tenant: { id: number; name: string }; user: { name: string; email: string } | null };
type Pay = 'yes' | 'unsure' | 'no';
type Data = { answers: number; average: number | null; scores: number[]; hours: number | null; hours_known: number; pay: Record<Pay, number>; page: Paged<Answer> };

const SCORES = ['Very much', 'Quite a lot', 'A little', 'Hardly', 'Not at all'];
const PAY: Record<Pay, string> = { yes: 'Worth the price', unsure: 'Not sure about the price', no: 'Not worth the price' };

export function Feedback() {
    const [days, setDays] = useState('90');
    const [page, setPage] = useState(1);
    const q = useGet<Data>(`/feedback${search({ days, page })}`);
    return (
        <Page title="Feedback" lead="What customers say about the app, in their own words." back={['Overview', '/']}>
            <Tabs items={TABS} />
            <div className="max-w-60"><Select label="Period" value={days} onValue={(v) => { setDays(v); setPage(1); }} options={[['90', 'Last 90 days'], ['365', 'Last 12 months']]} /></div>
            <Load q={q}>
                {(d) => {
                    const priced = d.pay.yes + d.pay.unsure + d.pay.no;
                    return (
                        <>
                            <Grid min={210}>
                                <Tile name="How much it helps" value={d.average === null ? 'No answers' : `${d.average} of 5`} text={`${many(d.answers, 'person', 'people')} answered`} />
                                <Tile name="Time saved in a week" value={d.hours === null ? 'Not known' : many(d.hours, 'hour')} text={`In the middle of ${many(d.hours_known, 'guess', 'guesses')}`} />
                                <Tile name="Say it is worth the price" value={priced ? `${Math.round((100 * d.pay.yes) / priced)}%` : 'Not known'} text={`${number(d.pay.yes)} of ${number(priced)}. ${number(d.pay.unsure)} not sure, ${number(d.pay.no)} no`} />
                            </Grid>
                            <Split side={
                                <Card title="Does it help?">
                                    {SCORES.map((s, i) => <Bar key={s} label={s} value={d.scores[i]} max={d.answers} text={number(d.scores[i])} />)}
                                    <Mut small>The newest answer of each person counts.</Mut>
                                </Card>
                            }>
                                <Card title="Answers">
                                    {d.page.data.length ? (
                                        <Rows>
                                            {d.page.data.map((a) => (
                                                <li key={a.id} className="flex flex-col gap-1.5 py-3">
                                                    <Row between><Link className="link" to={`/workspaces/${a.tenant.id}`}>{a.tenant.name}</Link><Pill tone={a.score > 3 ? 'ok' : a.score === 3 ? 'wait' : 'bad'}>{SCORES[5 - a.score]}</Pill></Row>
                                                    {a.missing && <p className="break-words whitespace-pre-wrap">{a.missing}</p>}
                                                    <Mut small>{[a.user ? `${a.user.name} (${a.user.email})` : 'Deleted account', a.hours_saved !== null && `saves ${many(a.hours_saved, 'hour')} a week`, a.would_pay && PAY[a.would_pay], when(a.created_at)].filter(Boolean).join(', ')}</Mut>
                                                </li>
                                            ))}
                                        </Rows>
                                    ) : <Mut>No answers yet. Customers are asked two weeks after they set up their workspace. You can switch this off under Settings.</Mut>}
                                    <Pager page={d.page} go={setPage} />
                                </Card>
                            </Split>
                        </>
                    );
                }}
            </Load>
        </Page>
    );
}
