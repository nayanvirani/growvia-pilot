import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { day, number, when } from '../lib/format';
import { Area, Button, Card, Grid, How, Load, Mut, Note, Out, Page, Pager, Pill, Row, Table, Tabs, Tile, type Paged } from '../lib/ui';
import { useMe } from './me';
import { AreaTabs } from './shared';

type Message = { id: number; network: string; kind: 'comment' | 'message'; text: string; post: string | null; url: string | null; status: 'open' | 'asked' | 'answered' | 'hidden'; answer: string | null; received_at: string; until: string | null; place: string | null };
type Inbox = { ready: boolean; connected: boolean; allowed: boolean; read_at: string | null; counts: Record<string, number>; page: Paged<Message> };
type Post = { id: number; title: string; published_at: string; external_url: string | null; place: string | null; results: { likes: number; comments: number; shares: number; reach: number | null } };
type Posts = { times: Time[]; total: { posts: number; likes: number; comments: number; reach: number | null }; page: Paged<Post> };

const SHOW = [['open', 'To answer'], ['asked', 'Waiting for approval'], ['answered', 'Answered'], ['hidden', 'Not needed']] as const;

export function SocialInbox() {
    const { can } = useMe();
    const [params, setParams] = useSearchParams();
    const show = params.get('show') ?? 'open';
    const q = useGet<Inbox>(`/social${search({ show, page: params.get('page') })}`);
    return (
        <Page title="Comments and messages" lead="What people write to you on Facebook and Instagram.">
            <AreaTabs area="campaigns" open="/campaigns/inbox" />
            <How steps={['New comments and messages arrive here a few times a day.', 'Let the agent write an answer, or write it yourself.', 'Nothing is sent before somebody who may approve has read it.']} />
            <Load q={q}>
                {(d) => (
                    <>
                        {!d.ready ? <Note>Your provider has not switched this on yet. Until then, answer in the inbox of Facebook or Instagram.</Note>
                            : !d.connected ? <Card title="Connect Facebook"><p>Then the comments and messages of your Page and your Instagram account arrive here.</p>{can('stores.manage') && <Button kind="main" to="/connect/meta">Connect Facebook</Button>}</Card>
                                : !d.allowed && <Note tone="wait">Facebook has not allowed this yet. Connect it again and leave every box ticked. {can('stores.manage') && <Button to="/connect/meta">Connect again</Button>}</Note>}
                        <Tabs items={SHOW.map(([key, name]) => [`${name}${d.counts[key] ? ` (${number(d.counts[key])})` : ''}`, `/campaigns/inbox?show=${key}`, show === key])} />
                        {d.page.data.map((m) => <One key={`${m.id}${m.status}${m.answer ?? ''}`} m={m} />)}
                        {!d.page.data.length && <Card><Mut>{show === 'open' ? 'Nobody is waiting for an answer.' : 'Nothing here.'}</Mut></Card>}
                        <Pager page={d.page} go={(n) => setParams({ show, page: String(n) })} />
                        <Mut small>{d.read_at && <>Read {when(d.read_at)}. </>}Names are not saved. Everything here is deleted after 90 days.</Mut>
                    </>
                )}
            </Load>
        </Page>
    );
}

function One({ m }: { m: Message }) {
    const { can } = useMe();
    const edit = can('content.write');
    const { send, busy, now, errors } = useSend();
    const [text, setText] = useState(m.answer ?? '');
    const path = `/social/${m.id}`;
    const late = !!m.until && new Date(m.until) < new Date();
    const mark = (status: string, say: string) => send({ method: 'PATCH', path, body: { status }, say });
    return (
        <Card title={m.kind === 'message' ? 'Private message' : 'Comment'} action={<Row><Pill>{m.network === 'instagram' ? 'Instagram' : 'Facebook'}</Pill>{m.status === 'open' && m.until && <Pill tone={late ? 'bad' : 'wait'}>{late ? 'Too late to answer here' : `Answer until ${when(m.until)}`}</Pill>}</Row>}>
            {m.post && <Mut small>Below your post: “{m.post}”</Mut>}
            <p className="[overflow-wrap:anywhere] whitespace-pre-wrap">{m.text}</p>
            <Mut small>{[m.place, when(m.received_at)].filter(Boolean).join(', ')}. {m.url && <Out to={m.url}>See it there</Out>}</Mut>
            {m.status === 'asked' && <Note tone="wait"><span className="whitespace-pre-wrap">{m.answer}</span><br />This answer waits under Approvals. {can('approvals.review') && <Button to="/approvals?show=messages">Open approvals</Button>}</Note>}
            {m.status === 'answered' && m.answer && <Note tone="ok"><span className="whitespace-pre-wrap">{m.answer}</span></Note>}
            {m.status === 'open' && edit && (
                <>
                    {late ? <Mut>More than 24 hours have passed. Answer in the inbox there, then mark it as answered.</Mut> : (
                        <>
                            <Area label="Your answer" rows={4} value={text} onValue={setText} error={errors.text} />
                            {m.kind === 'comment' && <Mut small>Everybody can read it. Do not ask for an address, a phone number or an order number here.</Mut>}
                        </>
                    )}
                    <Row>
                        {!late && <Button kind="main" busy={now === `${path}/send`} disabled={busy || !text.trim()} onClick={() => send({ path: `${path}/send`, body: { text }, say: can('approvals.review') ? 'Your answer is on its way' : 'Sent for approval' })}>{can('approvals.review') ? 'Approve and send' : 'Ask for approval'}</Button>}
                        {!late && <Button busy={now === `${path}/answer`} disabled={busy} onClick={() => send({ path: `${path}/answer`, say: 'The answer is ready' })}>{text ? 'Write again (1 credit)' : 'Write an answer (1 credit)'}</Button>}
                        <Button disabled={busy} onClick={() => mark('answered', 'Marked as answered')}>I answered already</Button>
                        <Button disabled={busy} onClick={() => mark('hidden', 'Moved to “Not needed”')}>No answer needed</Button>
                    </Row>
                </>
            )}
            {['answered', 'hidden'].includes(m.status) && edit && <Row><Button disabled={busy} onClick={() => mark('open', 'Back in the list')}>Put back in the list</Button></Row>}
        </Card>
    );
}

export function SocialPosts() {
    const { can } = useMe();
    const [page, setPage] = useState(1);
    const q = useGet<Posts>(`/social/posts${search({ page })}`);
    return (
        <Page title="How your posts did" lead="Likes, comments and views of the posts you published from here.">
            <AreaTabs area="campaigns" open="/campaigns/posts" />
            <Load q={q}>
                {(d) => !d.page.data.length ? <Card><Mut>There are no figures yet. They appear some hours after a post went out on Facebook, Instagram, YouTube, Pinterest or LinkedIn.</Mut>{can('content.write') && <Button kind="main" to="/studio/new?type=social_caption">Write a post</Button>}</Card> : (
                    <>
                        <Grid min={180}><Tile name="Posts in 30 days" value={number(d.total.posts)} text="Published from here" /><Tile name="Likes" value={number(d.total.likes)} text="On these posts" /><Tile name="Comments" value={number(d.total.comments)} text="On these posts" /><Tile name="Seen by" value={d.total.reach === null ? 'Not known' : number(d.total.reach)} text="Added up. One person can count for several posts" /></Grid>
                        <BestTimes times={d.times} />
                        <Card title="Your posts"><Table head={['Post', 'Where', 'Day', 'Seen by', 'Likes', 'Comments', 'Shared', '']} keys={d.page.data.map((p) => p.id)} rows={d.page.data.map((p) => [p.title, p.place, day(p.published_at), p.results.reach === null ? 'Not known' : number(p.results.reach), number(p.results.likes), number(p.results.comments), number(p.results.shares), p.external_url && <Out to={p.external_url}>See it</Out>])} /></Card>
                        <Pager page={d.page} go={setPage} />
                        <Mut small>Counted by each network in its own way: YouTube and Pinterest count how often a post was seen, the others count people. Instagram and YouTube do not say how often it was shared, so they show 0. On Pinterest, “Shared” means saved. All figures are read for the first 30 days.</Mut>
                    </>
                )}
            </Load>
        </Page>
    );
}

const DAYS = ['', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
type Time = { network: string; posts: number; day: number | null; from: number | null; until: number | null; times: number | null; few: boolean };
function BestTimes({ times }: { times: Time[] }) {
    return times.length > 0 && (
        <Card title="When your posts do best">
            <Table head={['Network', 'Best time', 'Compared with usual', 'From']} keys={times.map((t) => t.network)} rows={times.map((t) => [t.network, t.day ? `${DAYS[t.day]}, ${t.from}:00 to ${t.until}:00` : t.posts < 8 ? 'Not known yet' : 'No time stands out', t.times ? `${number(t.times)} times as much` : '', `${number(t.posts)} ${t.posts === 1 ? 'post' : 'posts'}${t.few ? ', few' : ''}`])} />
            <Mut small>From your own posts of the last year, in the time zone of your shop. It needs 8 posts in a network and 2 at the same time. With few posts it can be chance.</Mut>
        </Card>
    );
}
