import { useState } from 'react';
import { Link } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { ask, toast } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day } from '../lib/format';
import { Area, Button, Card, Field, Grid, How, Load, Mut, Page, Pill, Row, Rows, Select, Tabs } from '../lib/ui';
import { useMe } from './me';

type Result = 'better' | 'same' | 'worse';
type Test = { id: number; idea: string; how: string | null; watch: string | null; status: 'idea' | 'running' | 'done'; ends_on: string | null; result: Result | null; learned: string | null; campaign: { id: number; name: string } | null };
type Data = { running: Test[]; ideas: Test[]; done: Test[] };

const RESULT: Record<Result, [string, 'ok' | 'off' | 'bad']> = { better: ['Better', 'ok'], same: ['No difference', 'off'], worse: ['Worse', 'bad'] };
export const CAMPAIGN_TABS = (open: number): [string, string, boolean][] => [['Campaigns', '/campaigns', open === 0], ['Try and learn', '/campaigns/tests', open === 1]];

function Suggest({ campaign }: { campaign?: number }) {
    const { send, busy } = useSend<{ added: number }>();
    return <Button busy={busy} onClick={() => send({ path: '/experiments/suggest', body: { campaign_id: campaign ?? null }, then: (r) => toast(r.added ? 'New ideas added' : 'No new ideas right now. Try one you already have.') })}>Suggest ideas</Button>;
}

function Outcome({ t, close }: { t: Test; close: () => void }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ result: t.result ?? 'better', learned: t.learned ?? '' }, errors);
    return (
        <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ path: `/experiments/${t.id}/finish`, body: { result: v.result, learned: v.learned || null }, say: 'Saved. The AI takes it into account.', then: close }))}>
            <div className="max-w-60"><Select label="How did it go?" options={(Object.keys(RESULT) as Result[]).map((k) => [k, RESULT[k][0]])} {...f.at('result')} /></div>
            <Area label="What did you see?" hint="For example: 40 clicks instead of 25" rows={2} {...f.at('learned')} />
            <Row><Button submit kind="main" busy={busy}>Save</Button><Button onClick={close}>Cancel</Button></Row>
        </form>
    );
}

function Item({ t, inCampaign }: { t: Test; inCampaign?: boolean }) {
    const { can } = useMe();
    const { send, busy } = useSend();
    const [open, setOpen] = useState<'start' | 'result' | null>(null);
    const path = `/experiments/${t.id}`;
    const remove = async () => { if ((await ask({ title: 'Delete this test?', text: t.status === 'done' ? 'The AI no longer knows what you learned from it.' : 'Its reminder is deleted too.', action: 'Delete', danger: true })) !== null) send({ method: 'DELETE', path }); };
    return (
        <li className="flex flex-col gap-2 py-3.5">
            <Row between><b className="min-w-0 break-words">{t.idea}</b>{t.result ? <Pill tone={RESULT[t.result][1]}>{RESULT[t.result][0]}</Pill> : t.status === 'running' && <Pill tone="info">{`Until ${day(t.ends_on)}`}</Pill>}</Row>
            {t.learned ? <p className="break-words">{t.learned}</p> : t.how && <p className="break-words">{t.how}</p>}
            {(t.watch || (t.campaign && !inCampaign)) && <Mut small>{t.watch && `Look at: ${t.watch}`}{t.watch && t.campaign && !inCampaign && '. '}{t.campaign && !inCampaign && <Link className="link" to={`/campaigns/${t.campaign.id}`}>{t.campaign.name}</Link>}</Mut>}
            {can('content.write') && (open === 'result' ? <Outcome t={t} close={() => setOpen(null)} /> : open === 'start' ? (
                <Row>{[7, 14, 28].map((d) => <Button key={d} disabled={busy} onClick={() => send({ path: `${path}/start`, body: { days: d }, say: 'Started. A task reminds you at the end.', then: () => setOpen(null) })}>{`${d / 7} ${d === 7 ? 'week' : 'weeks'}`}</Button>)}<Button onClick={() => setOpen(null)}>Cancel</Button></Row>
            ) : (
                <Row>
                    {t.status === 'idea' ? <Button onClick={() => setOpen('start')} label={`Try it: ${t.idea}`}>Try it</Button> : <Button onClick={() => setOpen('result')} label={`${t.status === 'done' ? 'Change' : 'Add'} the result: ${t.idea}`}>{t.status === 'done' ? 'Change the result' : 'Add the result'}</Button>}
                    <Button disabled={busy} onClick={() => void remove()} label={`Delete: ${t.idea}`}>Delete</Button>
                </Row>
            ))}
        </li>
    );
}

export function CampaignTests({ id }: { id: number }) {
    const { can } = useMe();
    const q = useGet<Data>(`/experiments${search({ campaign: id })}`);
    return (
        <Card title="Ideas to test" action={<Link className="link" to="/campaigns/tests">All tests</Link>}>
            <Load q={q}>{(d) => { const all = [...d.running, ...d.ideas, ...d.done]; return all.length ? <Rows>{all.map((t) => <Item key={t.id} t={t} inCampaign />)}</Rows> : <Mut>Try one small change at a time and see what works for your shop.</Mut>; }}</Load>
            {can('content.write') && <><div><Suggest campaign={id} /></div><Mut small>Uses 1 AI credit.</Mut></>}
        </Card>
    );
}

export function Tests() {
    const { can } = useMe();
    const q = useGet<Data>('/experiments');
    const [adding, setAdding] = useState(false);
    const { send, busy, errors } = useSend<{ added: number }>();
    const f = useForm({ idea: '', how: '', watch: '' }, errors);
    const edit = can('content.write');
    return (
        <Page title="Try and learn" lead={`Small tests that show what works for your shop.${edit ? ' Suggesting ideas uses 1 AI credit.' : ''}`} actions={edit && <><Suggest /><Button kind="main" onClick={() => setAdding(!adding)}>Add my own idea</Button></>}>
            <Tabs items={CAMPAIGN_TABS(1)} />
            <How steps={['Pick one idea and press **Try it**. Change only this one thing.', 'A task reminds you at the end. Compare the figure and add the result.', 'The AI reads your results before it writes texts and plans campaigns.']} />
            {adding && (
                <Card title="My idea">
                    <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ path: '/experiments', body: { idea: v.idea, how: v.how || null, watch: v.watch || null }, then: (r) => { toast(r.added ? 'Added' : 'This idea is already on your list'); setAdding(false); f.setValues({ idea: '', how: '', watch: '' }); } }))}>
                        <Field label="What do you want to change?" {...f.at('idea')} placeholder="Show the price in the first line" required autoFocus />
                        <Area label="How will you do it?" rows={2} {...f.at('how')} />
                        <Field label="Which figure will you look at?" {...f.at('watch')} placeholder="Clicks" />
                        <Row><Button submit kind="main" busy={busy}>Add</Button><Button onClick={() => setAdding(false)}>Cancel</Button></Row>
                    </form>
                </Card>
            )}
            <Load q={q}>
                {(d) => (
                    <>
                        {d.running.length > 0 && <Card title="Running now"><Rows>{d.running.map((t) => <Item key={t.id} t={t} />)}</Rows></Card>}
                        <Grid min={340}>
                            <Card title="Ideas">{d.ideas.length ? <Rows>{d.ideas.map((t) => <Item key={t.id} t={t} />)}</Rows> : <Mut>No ideas yet.{edit && ' Press “Suggest ideas” or add your own.'}</Mut>}</Card>
                            <Card title="What you learned">{d.done.length ? <Rows>{d.done.map((t) => <Item key={t.id} t={t} />)}</Rows> : <Mut>Your results appear here. With few clicks or orders the difference can be chance, so try it a second time before you rely on it.</Mut>}</Card>
                        </Grid>
                    </>
                )}
            </Load>
        </Page>
    );
}
