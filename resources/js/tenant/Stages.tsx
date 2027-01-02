import { useState } from 'react';
import { Link } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { useForm } from '../lib/form';
import { day, money, number } from '../lib/format';
import { Button, Card, Field, Grid, How, Line, Load, Mut, Note, Page, Pill, Row, Rows, Select, Tabs, Tile } from '../lib/ui';
import { useMe } from './me';
import { Score, Status } from './shared';
import { leadTabs, WHERE } from './stage';

type Worth = { currency: string; value: number }[];
type Small = { id: number; company: string; country: string | null; business_type: string | null; fit_score: number; status: string; value: number | null; currency: string | null; owner: { name: string } | null };
type Board = { stages: { key: string; count: number; worth: Worth; leads: Small[] }[]; open: Worth; replies: { answered: number; contacted: number }; won: { count: number; worth: Worth }; next: { id: number; company: string; kind: 'answer' | 'remind'; at: string | null }[] };

/** Amounts in different currencies are never added together. */
const sum = (w: Worth) => w.map((x) => money(x.value, x.currency)).join(' + ');
const ABOUT: Record<string, string> = { new: 'Check if they fit', qualified: 'Ready for a message', contacted: 'Waiting for an answer', replied: 'Answer them', opportunity: 'Talking about an order', won: 'They bought' };

export function Stages() {
    const { can } = useMe();
    const edit = can('content.write');
    const [owner, setOwner] = useState('');
    const people = useGet<{ id: number; name: string }[]>('/people').data ?? [];
    const q = useGet<Board>(`/leads/board${search({ owner })}`);
    const { send, busy } = useSend();
    return (
        <Page title="Stages" lead="Every company from found to won, and what the open orders are worth." back={['Lead Finder', '/leads']}>
            <How steps={['Each card is one stage. The most valuable companies come first.', 'Change the stage below a company when something happens. With your mailbox connected, a company that answers moves by itself.', 'Open a company to enter what the order could be worth and who takes care of it.']} />
            <Tabs items={leadTabs(useMe().has)} />
            {people.length > 1 && <div className="max-w-60"><Select label="Whose companies?" value={owner} onValue={setOwner} options={[['', 'Everyone'], ...people.map((p): [number, string] => [p.id, p.name])]} /></div>}
            <Load q={q}>
                {(d) => (
                    <>
                        <Grid min={220}>
                            <Tile name="Open orders could be worth" value={sum(d.open) || 'Not known yet'} text={d.open.length ? 'Your own estimates for the stage Opportunity' : 'Enter a value on the page of a company'} />
                            <Tile name="Companies that answer" value={d.replies.contacted >= 5 ? `${Math.round((100 * d.replies.answered) / d.replies.contacted)}%` : number(d.replies.answered)} text={`${number(d.replies.answered)} of ${number(d.replies.contacted)} contacted in 90 days, whole team`} />
                            <Tile name="Won this quarter" value={number(d.won.count)} text={sum(d.won.worth) ? `Worth ${sum(d.won.worth)}` : 'No value entered'} />
                        </Grid>
                        {d.next.length > 0 && <Card title="Do this next"><Rows>{d.next.map((n) => <Line key={`${n.kind}${n.id}`} title={n.kind === 'answer' ? `Answer ${n.company}` : `Remind ${n.company}`} text={n.kind === 'answer' ? `Replied on ${day(n.at)}` : `Planned for ${day(n.at)}`}><Button to={`/leads/${n.id}`} label={`Open ${n.company}`}>Open</Button></Line>)}</Rows></Card>}
                        <Grid min={320}>
                            {d.stages.map((s) => (
                                <Card key={s.key} title={<><Status of={s.key} /> {number(s.count)}</>} action={sum(s.worth) && <b>{sum(s.worth)}</b>}>
                                    <Mut small>{ABOUT[s.key]}</Mut>
                                    {s.leads.length ? (
                                        <Rows>
                                            {s.leads.map((l) => (
                                                <li key={l.id} className="flex flex-col gap-2 py-3 first:pt-0 last:pb-0">
                                                    <div className="flex items-start justify-between gap-2.5"><Link className="link min-w-0 font-semibold break-words" to={`/leads/${l.id}`}>{l.company}</Link><Score n={l.fit_score} /></div>
                                                    <span className="text-mut text-sm">{[l.value !== null && money(l.value, l.currency), l.business_type, l.country, l.owner?.name].filter(Boolean).join(', ') || 'No details yet'}</span>
                                                    {edit && <select aria-label={`Stage of ${l.company}`} className="field" value={l.status} disabled={busy} onChange={(e) => send({ method: 'PATCH', path: `/leads/${l.id}`, body: { status: e.target.value }, say: `${l.company} moved` })}>{WHERE.map(([v, t]) => <option key={v} value={v}>{t}</option>)}</select>}
                                                </li>
                                            ))}
                                        </Rows>
                                    ) : <Mut>Nobody here.</Mut>}
                                    {s.count > s.leads.length && <Link className="link" to={`/leads?status=${s.key}`}>See all {number(s.count)}</Link>}
                                </Card>
                            ))}
                        </Grid>
                        <Mut small>Lost companies and your do-not-contact list are not shown here. <Link className="link" to="/leads?status=lost">See the lost ones</Link></Mut>
                    </>
                )}
            </Load>
        </Page>
    );
}

type Keys = 'products' | 'country' | 'kind' | 'proof' | 'recent';
type WeightData = { weights: Record<Keys, number>; usual: Record<Keys, number>; example: { id: number; company: string; fit_score: number; score_reasons: { label: string; points: number; max: number }[] | null } | null };
const PARTS: [Keys, string, string][] = [
    ['products', 'Sells or uses things like yours', 'Your words are found on its pages'],
    ['country', 'Is in a country you sell to', 'From your ideal customer'],
    ['kind', 'Is the right kind of business', 'From your ideal customer'],
    ['proof', 'Its own website was read', 'A directory entry alone gives a third'],
    ['recent', 'Was checked lately', 'Full within 90 days, half within 180'],
];

export function Weights() {
    const q = useGet<WeightData>('/leads/weights');
    return (
        <Page title="How the score is counted" lead="Every company gets 0 to 100 points. You decide what counts most." back={['Lead Finder', '/leads']}>
            <Tabs items={leadTabs(useMe().has)} />
            <Load q={q}>{(d) => <WeightForm key={Object.values(d.weights).join()} d={d} />}</Load>
        </Page>
    );
}

function WeightForm({ d }: { d: WeightData }) {
    const { can } = useMe();
    const edit = can('content.write');
    const { send, busy, errors } = useSend();
    const text = (w: Record<Keys, number>) => Object.fromEntries(PARTS.map(([k]) => [k, String(w[k])])) as Record<Keys, string>;
    const f = useForm(text(d.weights), errors);
    const total = PARTS.reduce((n, [k]) => n + (Number(f.values[k]) || 0), 0);
    const usual = PARTS.every(([k]) => Number(f.values[k]) === d.usual[k]);
    return (
        <>
            <Card title="What counts">
                <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ method: 'PUT', path: '/leads/weights', body: Object.fromEntries(PARTS.map(([k]) => [k, Number(v[k])])), say: 'Saved. Every score was counted again.' }))}>
                    <fieldset disabled={!edit}><Grid min={260}>{PARTS.map(([k, label, hint]) => <Field key={k} label={label} type="number" min={0} max={90} hint={hint} {...f.at(k)} required />)}</Grid></fieldset>
                    <p>A known way to contact the company always gives <b>10 points</b>.</p>
                    <Note tone={total === 90 ? 'ok' : 'wait'}>{total === 90 ? 'Together 90, plus 10 for the contact: 100 points.' : `The five numbers are ${total} together. They must be 90.`}</Note>
                    {edit && <Row><Button submit kind="main" busy={busy} disabled={total !== 90}>Save and count again</Button>{!usual && <Button onClick={() => f.setValues(text(d.usual))}>Use the usual numbers</Button>}</Row>}
                </form>
            </Card>
            {d.example?.score_reasons && (
                <Card title={<>Example: {d.example.company} <Score n={d.example.fit_score} /></>} action={<Button to={`/leads/${d.example.id}`}>Open</Button>}>
                    <Rows>{d.example.score_reasons.map((r) => <Line key={r.label} title={r.label}><Pill>{r.max ? `${r.points} of ${r.max}` : r.points > 0 ? `+${r.points}` : r.points}</Pill></Line>)}</Rows>
                </Card>
            )}
            <Mut small>After three answers from one kind of business, similar companies get up to 15 points more or less. A company with one of your “Leave out” words always gets 0. The score is a help for sorting, not a promise that somebody buys.</Mut>
        </>
    );
}
