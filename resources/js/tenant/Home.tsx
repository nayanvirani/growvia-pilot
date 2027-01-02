import { useState } from 'react';
import { Link, Navigate, useSearchParams } from 'react-router-dom';
import { download, search, useGet, useSend } from '../lib/api';
import { ask, toast } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day, many, money, number, sentence, when } from '../lib/format';
import { Area, Bar, Bullets, Button, Card, Check, CopyButton, Field, Grid, How, Line, Load, More, Mut, Note, Out, Page, Pager, Pill, Row, Rows, Select, Split, Table, Tabs, type Paged } from '../lib/ui';

import { RISK } from './Agent';
import { GrowthCards } from './Growth';
import { useMe } from './me';
import { ShopHealth } from './Problems';
import { SalesCards, type Change, type SalesData } from './Sales';
import { Score, Status, useGoal, AreaTabs } from './shared';
import { FIGURES, PROVIDERS, type Question, type Run, type Usage } from './types';
import { Listen } from './voice';

/* ---------- Command Center ---------- */
type Overview = {
    brief: { headline: string; todo: { text: string; link: string }[]; ai: boolean } | null;
    unusual: { key: string; good: boolean; text: string; link: string }[]; ask_feedback: boolean;
    products: { total: number; weak: number }; leads: { total: number; qualified: number }; content: { open: number; scheduled: number }; runs: { total: number; failed: number }; tasks: { open: number; due: number }; pending: number;
    approvals: { id: number; title: string; action_type: string }[]; weakest: { id: number; title: string; score: number }[]; connections: { name: string; status: string; kind: string; at: string | null }[]; usage: Usage; agent: Run | null;
};
export const ACTION: Record<string, string> = { publish_product: 'Changes your store listing', publish_channel: 'Goes out through your account', approve_content: 'You use this text yourself', send_outreach: 'Creates a task. You send it yourself', restore_product: 'Puts back the old text', change_price: 'Changes the price in your shop', change_ad: 'Changes your ad account', start_ad: 'Starts a new campaign and spends money in your ad account', update_crm: 'Adds or completes a company in HubSpot', answer_social: 'Sends your answer on Facebook or Instagram', pause_posts: 'Planned posts go back to your drafts' };

const Figure = ({ n, label, text, to }: { n: number; label: string; text: string; to: string }) => (
    <Link to={to} className="border-line hover:border-blue flex flex-col gap-0.5 rounded-xl border bg-white px-4.5 py-4">
        <span>{label}</span><span className="text-[32px] leading-tight font-bold">{number(n)}</span><span className="text-mut text-sm">{text}</span>
    </Link>
);

export function Home() {
    const { user, workspace, can, has } = useMe();
    const q = useGet<Overview>('/home', (d) => (d?.agent && ['queued', 'running'].includes(d.agent.status) ? 5000 : false));
    const { send, now } = useSend();
    if (!workspace.onboarded && can('content.write')) return <Navigate to="/start" replace />;
    const hour = new Date().getHours();
    const hello = `Good ${hour < 12 ? 'morning' : hour < 18 ? 'afternoon' : 'evening'}, ${user.name.split(' ')[0]}`;
    return (
        <Load q={q}>
            {(d) => {
                const busy = d.agent && ['queued', 'running', 'paused'].includes(d.agent.status);
                const link = d.agent?.kind === 'setup' ? `/start/building/${d.agent.id}` : `/agent/plan/${d.agent?.id}`;
                const agent = busy ? { text: `The agent is working on: ${d.agent!.title}.`, action: 'See how far it is', to: link }
                    : d.pending ? { text: `${many(d.pending, 'thing')} prepared for you. You only need to check ${d.pending === 1 ? 'it' : 'them'}.`, action: d.pending === 1 ? 'Check it' : 'Check them', to: '/approvals' }
                    : !d.products.total ? { text: 'Give the agent your shop address and it prepares everything else.', action: 'Build everything for me', to: '/start' }
                    : { text: 'Everything is checked. Tell the agent what you want next, in your own words.', action: 'Tell the agent', to: '/agent' };
                return (
                    <Page title={hello} lead="What needs you today, and how your shop is doing." agent={can('content.write') ? agent : null}>
                        {d.brief && (
                            <Card title="Your day" action={can('workspace.manage') && <Link className="link" to="/settings">Change</Link>}>
                                <p className="text-[17px]">{d.brief.headline}</p>
                                {d.brief.todo.length > 0 && <Rows>{d.brief.todo.map((t) => <Line key={t.text} title={t.text}><Button to={t.link} label={`Open: ${t.text}`}>Open</Button></Line>)}</Rows>}
                                {has('voice') && <Row><Listen text={[d.brief.headline, ...d.brief.todo.map((t) => t.text)].join('. ')} about="your day" /></Row>}
                                <Mut small>{d.brief.ai ? 'Written by the AI agent this morning from counted figures.' : 'Counted this morning. Sales are those of yesterday.'}</Mut>
                            </Card>
                        )}
                        {has('problems') && <ShopHealth />}
                        <GrowthCards />
                        {d.unusual.length > 0 && !has('problems') && (
                            <Card title="Different than usual">
                                <Rows>{d.unusual.map((u) => <Line key={u.key} title={u.text}><Pill tone={u.good ? 'ok' : 'wait'}>{u.good ? 'Good news' : 'Please check'}</Pill><Button to={u.link} label={`Look at it: ${u.text}`}>Look at it</Button></Line>)}</Rows>
                                <Mut small>Compared with your eight weeks before. The app only counts, it does not know the reason.</Mut>
                            </Card>
                        )}
                        {d.ask_feedback && (
                            <Card title="Does the app help you?">
                                <p>Four short questions. Your answer goes to the people who build it.</p>
                                <Row><Button to="/help/feedback" kind="main">Give feedback</Button><Button busy={now === '/feedback/later'} onClick={() => send({ path: '/feedback/later' })}>Not now</Button></Row>
                            </Card>
                        )}
                        <Split side={
                            <>
                                <Card title="Connections" action={<Link className="link" to="/connect">All</Link>}>
                                    <Rows>
                                        {d.connections.map((c, i) => <Line key={i} title={c.name} text={`${PROVIDERS[c.kind] ?? c.kind}${c.at ? `, ${when(c.at)}` : ''}`}>{c.status === 'connected' ? <Pill tone="ok">Working</Pill> : <Button to={`/connect/${c.kind}`}>Fix it</Button>}</Line>)}
                                        {!d.connections.some((c) => ['meta', 'pinterest', 'mailchimp', 'klaviyo', 'google', 'linkedin', 'youtube'].includes(c.kind)) && <Line title="Marketing channel" text="Not connected"><Button to="/connect">Connect</Button></Line>}
                                    </Rows>
                                </Card>
                                <Card title="Your week">
                                    <Rows>
                                        <Line title={`${many(d.tasks.open, 'task')} open`} text={d.tasks.due ? `${number(d.tasks.due)} due today or earlier` : 'Nothing due today'}><Button to="/tasks">Open</Button></Line>
                                        <Line title="Weekly report" text="Your figures in plain words"><Button to="/analytics">Read</Button></Line>
                                    </Rows>
                                </Card>
                            </>
                        }>
                            <Card title="Needs your decision">
                                {d.approvals.length ? <Rows>{d.approvals.map((a) => <Line key={a.id} title={a.title} text={ACTION[a.action_type]}><Button to="/approvals" label={`Review ${a.title}`}>Review</Button></Line>)}</Rows> : <Mut>Nothing is waiting for you.</Mut>}
                            </Card>
                            <Card title="Listings with the most to gain">
                                {d.weakest.length ? <Rows>{d.weakest.map((p) => <Line key={p.id} title={p.title}><Score n={p.score} /><Button to={`/products/${p.id}`} label={`Open ${p.title}`}>Open</Button></Line>)}</Rows> : d.products.total ? <Mut>All listings score 80 or more.</Mut> : <><Mut>No products yet.</Mut><Button to="/connect" kind="main">Add your products</Button></>}
                            </Card>
                        </Split>
                        <Grid min={190}>
                            <Figure n={d.products.total} label="Products" text={`${number(d.products.weak)} need work`} to="/products" />
                            <Figure n={d.leads.total} label="Leads" text={`${number(d.leads.qualified)} approved`} to="/leads" />
                            <Figure n={d.content.open} label="Texts in progress" text={`${number(d.content.scheduled)} scheduled`} to="/studio" />
                            <Figure n={d.runs.total} label="Automation runs, 7 days" text={`${number(d.runs.failed)} failed`} to="/automations/runs" />
                        </Grid>
                        <Card title="Usage this month"><Grid min={190}>{d.usage.map((u) => <Bar key={u.key} label={u.label} value={u.used} max={u.limit} />)}</Grid></Card>
                    </Page>
                );
            }}
        </Load>
    );
}

/* ---------- Approvals ---------- */
type Approval = {
    bundle?: string | null;
    asked_text?: string | null;
    proof: { name: string; text: string; source: string; link: string | null }[] | null; asked: string | null; asked_at: string | null;
    until?: string | null; risk: number; reason: string | null; later_until: string | null; limit?: { inside: boolean; text: string } | null;
    id: number; title: string; action_type: string; status: string; can_undo: boolean; undone_at: string | null; needs: string | null; error: string | null; note: string | null; created_at: string; reviewed_at: string | null; payload: Record<string, any>;
    content_item: { id: number; type: string; warnings: string[] | null; questions: Question[] | null; agent_run_id: number | null; comments_count: number } | null; requester: { name: string } | null; reviewer: { name: string } | null;
};
type Counts = { crm: number; all: number; listings: number; posts: number; messages: number; prices: number; ads: number; later: number; high: number };
const FIELDS: Record<string, string> = { title: 'Title', description: 'Description', meta_title: 'Title for Google', meta_description: 'Description for Google', points: 'Short points', search_words: 'Hidden search words' };

export function Approvals() {
    const { can } = useMe();
    const [params, setParams] = useSearchParams();
    const show = params.get('show') ?? 'all';
    const page = Number(params.get('page')) || 1;
    const q = useGet<{ counts: Counts; page: Paged<Approval> }>(`/approvals${search({ show, page })}`);
    const { send, now } = useSend<{ done: number; left: number }>();
    const all = async (approve: boolean) => {
        const sure = await ask({ title: approve ? 'Approve all without high risk?' : 'Reject everything?', text: approve ? 'Posts go out at their planned time, or as soon as the matching account is connected.' : 'Nothing of this will be published. The drafts stay in the studio.', action: approve ? 'Approve all' : 'Reject all', danger: !approve });
        if (sure !== null) send({ path: '/approvals/all', body: { approve }, then: (r) => toast(r.left ? `${r.done} done. ${r.left} still need your answer.` : `${r.done} done`) });
    };
    const tab = (label: string, key: string, n?: number): [string, string, boolean] => [n === undefined ? label : `${label} (${n})`, `/approvals${key === 'all' ? '' : `?show=${key}`}`, show === key];
    return (
        <Page title="Approvals" lead="Work the AI prepared waits here for you. The things with the highest risk come first.">
            <How steps={['Read what will change, why, and where it goes.', 'Tick the facts marked in yellow if they are true.', 'Approve it, reject it with a note, or press **Later** to see it again tomorrow. Not sure? Press **Ask for more proof**. Approved items run at once or at the time shown.']} />
            <Load q={q}>
                {({ counts, page: list }) => (
                    <>
                        {counts.all > 1 && !['history', 'later'].includes(show) && can('approvals.review') && (
                            <Card title={`${many(counts.all, 'thing')} ready`}>
                                <p>{[counts.listings && many(counts.listings, 'listing'), counts.posts && many(counts.posts, 'post or text', 'posts and texts'), counts.messages && many(counts.messages, 'message to a buyer', 'messages to buyers'), counts.prices && many(counts.prices, 'new price'), counts.ads && many(counts.ads, 'change of an ad', 'changes of ads'), counts.crm && many(counts.crm, 'company for HubSpot', 'companies for HubSpot')].filter(Boolean).join(', ')}. {counts.high > 0 ? `${many(counts.high, 'thing')} with a high risk ${counts.high === 1 ? 'is' : 'are'} left for you to read, and so is everything with an open question.` : 'Items with an open question are left for you to read.'}</p>
                                <Row>{counts.high < counts.all && <Button kind="main" busy={now === '/approvals/all'} onClick={() => void all(true)}>Approve all without high risk</Button>}<Button kind="danger" onClick={() => void all(false)}>Reject all</Button></Row>
                            </Card>
                        )}
                        {counts.all > 1 && show !== 'history' && can('approvals.review') && <Row><Button to="/approvals/one">Go through them one by one</Button></Row>}
                        <Tabs items={[tab('All', 'all', counts.all), tab('Listings', 'listings', counts.listings), tab('Posts and texts', 'posts', counts.posts), tab('Messages', 'messages', counts.messages), tab('Prices', 'prices', counts.prices), ...(counts.ads || show === 'ads' ? [tab('Ads', 'ads', counts.ads)] : []), ...(counts.crm || show === 'crm' ? [tab('HubSpot', 'crm', counts.crm)] : []), ...(counts.later || show === 'later' ? [tab('Later', 'later', counts.later)] : []), tab('History', 'history')]} />
                        {!!list.data.length && show !== 'history' && <Levels />}
                        {show !== 'history' && can('approvals.review') && [...new Set(list.data.map((a) => a.bundle))].map((b) => b && <Bundle key={b} id={b} items={list.data.filter((a) => a.bundle === b)} />)}
                        {list.data.map((a) => (show === 'history' ? <Past key={a.id} a={a} /> : <Decision key={a.id} a={a} />))}
                        {!list.data.length && <Card><Mut>{show === 'history' ? 'Nothing was decided yet.' : 'Nothing is waiting for you.'}</Mut></Card>}
                        <Pager page={list} go={(n) => setParams({ show, page: String(n) })} />
                    </>
                )}
            </Load>
        </Page>
    );
}

/** One thing at a time, for the phone. The one with the highest risk comes first. */
export function OneByOne() {
    const q = useGet<{ counts: Counts; page: Paged<Approval> }>('/approvals');
    const [left, setLeft] = useState<number[]>([]);
    return (
        <Load q={q}>
            {({ counts, page }) => {
                const a = page.data.find((x) => !left.includes(x.id));
                return (
                    <Page title={a ? `${many(counts.all, 'thing')} to decide` : 'Nothing waits for you'} back={['All approvals', '/approvals']} lead={a ? 'Read it, then say yes, no or later.' : left.length ? 'You left some open. They stay under Approvals.' : 'You decided everything.'}>
                        {a ? <><Decision key={a.id} a={a} /><Row end><Button onClick={() => setLeft([...left, a.id])}>Leave it open and show the next</Button></Row></> : <Row>{left.length > 0 && <Button onClick={() => setLeft([])}>Show them again</Button>}<Button kind="main" to="/">Go to the start</Button></Row>}
                    </Page>
                );
            }}
        </Load>
    );
}

const LEVELS: [string, string, string][] = [
    ['R0, only reads', 'Reports, questions, counting', 'The agent does it'], ['R1, low risk', 'Texts, pictures, plans', 'The agent does it. You check it before it goes out'],
    ['R2, medium risk', 'A post, a company for HubSpot', 'You approve it, or a rule you made allows it'], ['R3, high risk', 'Prices, ads, e-mails, listings, messages', 'You approve each one, or a rule with your limits allows it'],
    ['R4, never by itself', 'Refunds, payments, cancelled orders, contracts', 'Only a person does it, outside this app'],
];
const Levels = () => <More title="What do R1, R2 and R3 mean?"><Table head={['Level', 'Examples', 'What happens']} rows={LEVELS} /></More>;

const CRM: Record<string, string> = { name: 'Name', domain: 'Website', country: 'Country', description: 'About', lifecyclestage: 'Stage' };
const STAGE: Record<string, string> = { subscriber: 'Subscriber', lead: 'Lead', marketingqualifiedlead: 'Marketing qualified', salesqualifiedlead: 'Sales qualified', opportunity: 'Opportunity', customer: 'Customer', evangelist: 'Evangelist' };
const SEEN: Record<string, string> = { public: 'everyone can see it', unlisted: 'only people with the link', private: 'only you' };

/** A long text scrolls in its box, so the keyboard must reach it too. */
const Text = ({ children, label = 'Text', tone = 'bg-ground' }: { children: string; label?: string; tone?: string }) => <div tabIndex={0} role="group" aria-label={label} className={`${tone} max-h-72 overflow-y-auto rounded-lg p-3.5 break-words whitespace-pre-wrap`}>{children}</div>;

function What({ a, after = 'After approval' }: { a: Approval; after?: string }) {
    const p = a.payload;
    if (a.action_type === 'publish_product') {
        const changed = Object.keys(FIELDS).filter((k) => p.changes[k] && p.changes[k] !== p.before[k]);
        return changed.length ? changed.map((k) => (
            <div key={k} className="flex flex-col gap-2">
                <b>{FIELDS[k]}</b>
                <Grid min={260}>
                    <div><Mut small>{after === 'After approval' ? 'Now' : 'In your store now'}</Mut><Text label={`${FIELDS[k]} now`}>{p.before[k] || (k in p.before ? 'Empty' : 'Not read yet')}</Text></div>
                    <div><Mut small>{after}</Mut><Text label={`${FIELDS[k]}: ${after}`} tone="bg-ok-soft">{p.changes[k]}</Text></div>
                </Grid>
            </div>
        )) : <Mut>Nothing would change.</Mut>;
    }
    if (a.action_type === 'change_price') {
        const left = (v: number | null) => (v === null ? '' : `, which leaves a margin of ${number(v)}%`);
        return <Grid min={220}><div><Mut small>Now</Mut><div className="bg-ground rounded-lg p-3.5"><b>{money(p.before, p.currency)}</b>{left(p.margin_before)}</div></div><div><Mut small>{after}</Mut><div className="bg-ok-soft rounded-lg p-3.5"><b>{money(p.after, p.currency)}</b>{left(p.margin_after)}</div></div></Grid>;
    }
    if (a.action_type === 'change_ad') {
        const side = (s: { on: boolean; budget: number | null }) => <><b>{s.on ? 'On' : 'Off'}</b>{s.budget !== null && `, ${money(s.budget, p.currency)} a day`}</>;
        return <><Mut small>{p.source === 'meta_ads' ? 'Meta' : 'Google Ads'}, {p.account}</Mut><Grid min={220}><div><Mut small>Now</Mut><div className="bg-ground rounded-lg p-3.5">{side(p.before)}</div></div><div><Mut small>{after}</Mut><div className="bg-ok-soft rounded-lg p-3.5">{side(p.after)}</div></div></Grid></>;
    }
    if (a.action_type === 'start_ad') {
        const google = p.source === 'google_ads';
        return (
            <>
                <Mut small>{google ? 'Google search' : 'Facebook and Instagram'}, {p.account}{p.page_name && `, in the name of ${p.page_name}`}</Mut>
                <div className="bg-ok-soft rounded-lg p-3.5"><b>{money(p.budget, p.currency)} a day until {day(p.until)}</b><br />At most about {money(p.most, p.currency)} in total. {p.country_name} only.</div>
                {google ? <><div><Mut small>Headlines</Mut><Text label="Headlines">{p.headlines.join('\n')}</Text></div><div><Mut small>Descriptions</Mut><Text label="Descriptions">{p.descriptions.join('\n')}</Text></div><div><Mut small>Shown when people search for</Mut><Text label="Search words">{p.words.join('\n')}</Text></div></> : <div><Mut small>Text and headline</Mut><Text label="Text and headline">{`${p.text}\n\n${p.title}`}</Text></div>}
                <Mut small><Out to={p.link}>Page it opens</Out>{p.image_url && <>, <Out to={p.image_url}>photo</Out></>}{p.payer && `. Paid for by ${p.payer}`}</Mut>
            </>
        );
    }
    if (a.action_type === 'update_crm') {
        return <><Mut small>{p.id ? `This company is already in ${p.account}. Only what is missing is added.` : `New company in ${p.account}`}</Mut><Rows>{Object.keys(CRM).filter((k) => p.after[k]).map((k) => <Line key={k} title={CRM[k]} text={k === 'lifecyclestage' ? `${p.before[k] ? `${STAGE[p.before[k]] ?? p.before[k]}, then ` : ''}${STAGE[p.after[k]] ?? p.after[k]}` : p.after[k]} />)}</Rows></>;
    }
    if (a.action_type === 'answer_social') {
        return <><Mut small>{p.kind === 'message' ? 'Private message to' : 'Public answer on'} {p.target_name}</Mut>{a.asked_text && <div><Mut small>They wrote</Mut><Text label="They wrote">{a.asked_text}</Text></div>}<div><Mut small>Your answer</Mut><Text label="Your answer" tone="bg-ok-soft">{p.body}</Text></div></>;
    }
    return (
        <>
            {(p.subject || p.title) && <b>{p.subject || p.title}</b>}
            <Text>{(a.action_type === 'send_outreach' && p.mail?.text) || p.body || 'No text'}</Text>
            {a.action_type === 'send_outreach' && p.mail && <Mut small>From {p.mail.name}, {p.mail.from}. To {p.mail.to}. It goes out after approval, outside your quiet hours and inside your limit for a day.</Mut>}
            {p.video && <Mut small>Video: {p.video.name}, {SEEN[p.video.privacy]}. {p.video.kids ? 'Made for children' : 'Not made for children'}.</Mut>}
            {a.action_type === 'publish_channel' && (
                <Mut small>
                    {p.target_name ? `Goes to ${p.target_name}. ` : `Goes out after you connect ${PROVIDERS[p.provider] ?? p.provider}. `}
                    {p.publish_at ? `Planned for ${when(p.publish_at)}. ` : 'As soon as you approve it. '}
                    {p.link && <Out to={p.link}>Link</Out>}{p.link && p.image_url && ', '}{p.image_url && <Out to={p.image_url}>photo</Out>}
                    {p.ai_picture && ' (made by AI)'}
                </Mut>
            )}
        </>
    );
}

/** Changes that belong together get one answer. */
function Bundle({ id, items }: { id: string; items: Approval[] }) {
    const { send, busy } = useSend<{ done: number; left: string[] }>();
    const [left, setLeft] = useState<string[]>([]);
    const answer = (approve: boolean) => send({ path: `/approvals/together/${id}`, body: { approve }, then: (r) => { setLeft(r.left); toast(`${many(r.done, 'change')} ${approve ? 'approved' : 'rejected'}`); } });
    if (items.length < 2) return null;
    return (
        <Card title={`${items.length} changes that belong together`} action={<Pill tone={RISK[Math.max(...items.map((a) => a.risk))]?.[1]}>{RISK[Math.max(...items.map((a) => a.risk))]?.[0]}</Pill>}>
            <Rows>{items.map((a) => <Line key={a.id} title={a.title} text={a.action_type === 'change_price' ? `${money(a.payload.before, a.payload.currency)} to ${money(a.payload.after, a.payload.currency)}` : a.action_type === 'change_ad' ? `${money(a.payload.before.budget, a.payload.currency)} to ${money(a.payload.after.budget, a.payload.currency)} a day` : undefined} />)}</Rows>
            {left.map((x) => <Note key={x} tone="wait">{x}</Note>)}
            <Row><Button kind="main" busy={busy} onClick={() => answer(true)}>Approve all {items.length}</Button><Button kind="danger" busy={busy} onClick={() => answer(false)}>Reject all {items.length}</Button></Row>
            <Mut small>When one of them fails, the others still count and you are told. You can also decide each one below.</Mut>
        </Card>
    );
}

function Decision({ a }: { a: Approval }) {
    const { can } = useMe();
    const { send, busy } = useSend();
    const [note, setNote] = useState('');
    const [asking, setAsking] = useState(false);
    const [question, setQuestion] = useState('');
    const item = a.content_item;
    const open = (item?.questions ?? []).filter((x) => x.answer !== 'yes');
    const [sure, setSure] = useState<Record<number, boolean>>({});
    const ready = open.every((_, i) => sure[i]);
    const decide = (approve: boolean) => send({ path: `/approvals/${a.id}`, body: { approve, note: note || null, confirmed: approve && open.length > 0 }, say: approve ? (a.action_type === 'send_outreach' ? (a.payload.mail ? 'Approved. It goes out from your mailbox.' : 'Approved. The message is under Tasks.') : 'Approved') : 'Rejected' });
    return (
        <Card title={a.title} action={<Pill tone={RISK[a.risk]?.[1]}>{RISK[a.risk]?.[0]}</Pill>}>
            <Mut small>{item?.agent_run_id || (['change_price', 'change_ad', 'update_crm'].includes(a.action_type) && !a.requester) ? 'Prepared by your AI agent' : a.requester ? `Asked by ${a.requester.name}` : 'Prepared by an automation'}, {when(a.created_at)}. {a.payload.mail ? 'Goes out by e-mail from your mailbox' : ACTION[a.action_type]}.</Mut>
            <What a={a} />
            {a.reason && <p><b>Why:</b> {a.reason}</p>}
            {a.asked_at && <Proof a={a} />}
            {a.until && new Date(a.until).getTime() - Date.now() < 7 * 864e5 && <Note tone="wait">Decide until {day(a.until)}. Afterwards it is taken off the list, because it is out of date. The draft stays.</Note>}
            <Mut small>{item ? 'Approving costs nothing more. The AI credits for writing it are already used.' : 'This costs no AI credits.'}</Mut>
            {a.limit && <Note tone={a.limit.inside ? 'ok' : 'bad'}><b>{a.limit.inside ? 'This is inside your limit.' : 'This is outside your limit.'}</b> {a.limit.text} {can('workspace.manage') && <Link className="font-bold underline" to="/agent/rules">Change limits</Link>}</Note>}
            {a.later_until && new Date(a.later_until) > new Date() && <Mut small>You put this off until {when(a.later_until)}.</Mut>}
            {!!item?.comments_count && <Link className="link" to={`/studio/${item.id}`}>Read {many(item.comments_count, 'comment')} from your team</Link>}
            {(item?.warnings ?? []).map((w) => <Note key={w} tone="wait">{w}</Note>)}
            {open.length > 0 && (
                <div className="bg-wait-soft flex flex-col gap-3 rounded-xl p-4">
                    <b>Is this true?</b>
                    {open.map((x, i) => <Check key={i} label={x.text} value={sure[i]} onValue={(v) => setSure({ ...sure, [i]: v })} />)}
                    <p className="text-sm">Something is wrong? <Link className="link" to={`/studio/${item!.id}`}>Correct the text</Link></p>
                </div>
            )}
            {can('approvals.review') ? (
                <>
                    <Field label="Note (optional)" value={note} onValue={setNote} hint={item ? 'If you reject it, the writer sees this next to the text.' : undefined} />
                    <Row>
                        <Button kind="main" busy={busy} disabled={!ready} onClick={() => decide(true)}>{a.action_type === 'publish_product' ? 'Approve and update store' : 'Approve'}</Button>
                        {item && a.action_type !== 'send_outreach' && <Button to={`/studio/${item.id}`}>Edit or write again</Button>}
                        {!a.later_until && <Button busy={busy} onClick={() => send({ path: `/approvals/${a.id}/later`, say: 'You see it again tomorrow morning' })}>Later</Button>}
                        {!asking && <Button onClick={() => setAsking(true)}>Ask for more proof</Button>}
                        <Button kind="danger" busy={busy} onClick={() => decide(false)}>Reject</Button>
                    </Row>
                    {asking && (
                        <form className="border-line flex flex-col gap-3.5 rounded-xl border p-4" onSubmit={(e) => { e.preventDefault(); send({ path: `/approvals/${a.id}/proof`, body: { question: question || null }, say: question ? 'Your question is under Tasks' : 'Here is what your figures say', then: () => { setAsking(false); setQuestion(''); } }); }}>
                            <Area label="What do you want to know? (optional)" rows={2} value={question} onValue={setQuestion} hint="Without a question you see what your own figures say. With one, your team also gets a task to answer it. Uses no AI credits." />
                            <Row><Button submit kind="main" busy={busy}>Show me more</Button><Button onClick={() => setAsking(false)}>Cancel</Button></Row>
                        </form>
                    )}
                </>
            ) : <Mut>An owner or admin decides this.</Mut>}
        </Card>
    );
}

function Proof({ a }: { a: Approval }) {
    return (
        <section className="border-line flex flex-col gap-2 rounded-xl border p-4">
            <b>What your figures say</b>
            {a.proof?.length ? <Rows>{a.proof.map((f, i) => <Line key={i} title={f.name} text={<><span className="text-ink block text-base">{f.text}</span>{f.source}</>}>{f.link && (f.link.startsWith('/') ? <Link className="link" to={f.link} aria-label={`Look at it: ${f.name}`}>Look at it</Link> : <Out to={f.link}>See the page</Out>)}</Line>)}</Rows> : <Mut>There are no figures about this yet.</Mut>}
            {a.asked && <p><b>Your question:</b> {a.asked} <Link className="link" to="/tasks">Open the task</Link></p>}
            <Mut small>Collected {when(a.asked_at)}</Mut>
        </section>
    );
}

/** Asks first, then puts the shop's old text back. */
export function Undo({ id, label = 'Undo', price, ad }: { id: number; label?: string; price?: boolean; ad?: boolean }) {
    const { send, busy } = useSend();
    const undo = async () => {
        const sure = await ask(ad ? { title: 'Undo this change?', text: 'The campaign gets back what it had before. Switched off ads can start to cost money again. If somebody changed the campaign since then, nothing is touched.', action: 'Undo it' } : price ? { title: 'Put back the old price?', text: 'Your shop gets back the price from before this change. If somebody changed it since then, nothing is touched.', action: 'Put it back' } : { title: 'Put back the old text?', text: 'Your store gets back the title and texts it had before this change. If somebody changed the listing in your store since then, nothing is touched.', action: 'Put it back' });
        if (sure !== null) send({ path: `/approvals/${id}/undo`, say: 'Putting it back. This takes a moment.' });
    };
    return <Button busy={busy} onClick={() => void undo()}>{label}</Button>;
}

function Past({ a }: { a: Approval }) {
    const { can } = useMe();
    const { send, busy } = useSend();
    const conflict = a.status === 'failed' && !!a.payload.conflict;
    return (
        <Card title={a.title} action={<Status of={a.status} />}>
            <Mut small>{a.reviewed_at ? `${a.reviewer ? a.reviewer.name : 'Your agent’s rule'}, ${when(a.reviewed_at)}` : when(a.created_at)}{a.note ? `. Note: ${a.note}` : ''}</Mut>
            {a.error && <Note tone="bad">{a.error}</Note>}
            {conflict && <What a={a} after="This text" />}
            {a.status === 'waiting' && <Note tone="wait">Approved. It goes out after you connect {a.needs === 'store' ? 'your store' : PROVIDERS[a.needs ?? '']}. <Link className="font-bold underline" to={a.needs === 'store' ? '/connect' : `/connect/${a.needs}`}>Connect now</Link></Note>}
            {a.status === 'approved' && a.payload.moved && <Note tone="wait">{a.payload.moved} New time: {when(a.payload.publish_at)}.</Note>}
            {a.undone_at && <Mut small>Undo started on {when(a.undone_at)}. How it went is shown in its own entry.</Mut>}
            {a.can_undo && can('approvals.review') && <Row><Undo id={a.id} price={a.action_type === 'change_price'} ad={a.action_type === 'change_ad'} /></Row>}
            {a.status === 'failed' && a.action_type !== 'restore_product' && !a.payload.missed && !a.payload.undoes && can('approvals.review') && <Row><Button busy={busy} onClick={() => send({ path: `/approvals/${a.id}/retry`, say: conflict ? 'Replacing the text' : 'Trying again' })}>{conflict ? 'Replace it anyway' : 'Try again'}</Button>{a.content_item && <Button to={`/studio/${a.content_item.id}`}>Open the text</Button>}</Row>}
            {a.status === 'failed' && a.payload.missed && a.content_item && can('approvals.review') && <Row><Button kind="main" to={`/studio/${a.content_item.id}`}>Choose a new time</Button></Row>}
        </Card>
    );
}

/* ---------- Tasks ---------- */
type Task = { id: number; title: string; details: string | null; due_on: string | null; status: string; link: string | null; user_id: number | null; user: Person | null };
export type Person = { id: number; name: string };
const today = () => { const d = new Date(); return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10); };

export function Tasks() {
    const { can } = useMe();
    const [params, setParams] = useSearchParams();
    const done = params.get('show') === 'done';
    const mine = params.get('mine') ? '1' : '';
    const q = useGet<Paged<Task>>(`/tasks${search({ status: done ? 'done' : 'open', mine, page: params.get('page') })}`);
    const people = useGet<Person[]>('/people').data ?? [];
    const at = (show: string, own: string) => `/tasks${search({ show, mine: own })}`;
    const [adding, setAdding] = useState(false);
    const { send, busy, errors } = useSend();
    const f = useForm({ title: '', details: '', due_on: '', user_id: '' }, errors);
    const group = (title: string, list: Task[]) => list.length > 0 && <Card title={title} key={title}><div className="divide-line flex flex-col divide-y">{list.map((t) => <OneTask key={t.id} t={t} people={people} />)}</div></Card>;
    return (
        <Page title="Tasks" lead="Work for people: messages to send, texts to post by hand and follow-ups." actions={can('content.write') && <Button kind="main" onClick={() => setAdding(!adding)}>Add task</Button>}>
            {adding && (
                <Card title="New task">
                    <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ path: '/tasks', body: { ...v, due_on: v.due_on || null, user_id: Number(v.user_id) || null }, say: 'Task added', then: () => { setAdding(false); f.setValues({ title: '', details: '', due_on: '', user_id: '' }); } }))}>
                        <Field label="What needs to be done?" {...f.at('title')} required autoFocus />
                        <Area label="Details (optional)" {...f.at('details')} />
                        <Grid min={220}><Field label="Due (optional)" type="date" {...f.at('due_on')} /><Who people={people} {...f.at('user_id')} /></Grid>
                        <Row><Button submit kind="main" busy={busy}>Add task</Button><Button onClick={() => setAdding(false)}>Cancel</Button></Row>
                    </form>
                </Card>
            )}
            <Tabs items={[['Open', at('', mine), !done], ['Done', at('done', mine), done]]} />
            {people.length > 1 && <Check label="Only my tasks" value={mine} onValue={(v) => setParams({ ...(done ? { show: 'done' } : {}), ...(v ? { mine: '1' } : {}) })} />}
            <Load q={q}>
                {(list) => (
                    <>
                        {done ? group('Done', list.data) : [group('Due now', list.data.filter((t) => t.due_on && t.due_on.slice(0, 10) <= today())), group('Later', list.data.filter((t) => !t.due_on || t.due_on.slice(0, 10) > today()))]}
                        {!list.data.length && <Card><Mut>{mine ? 'No tasks for you here.' : done ? 'No finished tasks yet.' : 'No open tasks. When you approve a message to a buyer, it appears here.'}</Mut></Card>}
                        <Pager page={list} go={(n) => setParams({ ...(done ? { show: 'done' } : {}), ...(mine ? { mine } : {}), page: String(n) })} />
                    </>
                )}
            </Load>
        </Page>
    );
}

export const Who = ({ people, ...at }: { people: Person[]; value: any; onValue: (v: any) => void; error?: string; name: string }) => (people.length > 1 ? <Select label="Who does it?" {...at} options={[['', 'Anyone'], ...people.map((x): [number, string] => [x.id, x.name])]} hint="They get an e-mail" /> : null);

function EditTask({ t, people, close }: { t: Task; people: Person[]; close: () => void }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ title: t.title, details: t.details ?? '', due_on: t.due_on?.slice(0, 10) ?? '', user_id: String(t.user_id ?? '') }, errors);
    const remove = async () => { if ((await ask({ title: 'Delete this task?', text: 'Only the task is deleted, nothing it belongs to.', action: 'Delete', danger: true })) !== null) send({ method: 'DELETE', path: `/tasks/${t.id}`, say: 'Deleted' }); };
    return (
        <form className="flex flex-col gap-4 py-4" onSubmit={f.submit((v) => send({ method: 'PATCH', path: `/tasks/${t.id}`, body: { title: v.title, details: v.details || null, due_on: v.due_on || null, user_id: Number(v.user_id) || null }, say: 'Saved', then: close }))}>
            <Field label="What needs to be done?" {...f.at('title')} required autoFocus />
            <Area label="Details" {...f.at('details')} />
            <Grid min={220}><Field label="Due" type="date" {...f.at('due_on')} /><Who people={people} {...f.at('user_id')} /></Grid>
            <Row between><Row><Button submit kind="main" busy={busy}>Save</Button><Button onClick={close}>Cancel</Button></Row><Button kind="danger" disabled={busy} onClick={() => void remove()}>Delete</Button></Row>
        </form>
    );
}

function OneTask({ t, people }: { t: Task; people: Person[] }) {
    const { can } = useMe();
    const { send, busy } = useSend();
    const [editing, setEditing] = useState(false);
    if (editing) return <EditTask t={t} people={people} close={() => setEditing(false)} />;
    return (
        <div className="flex flex-col gap-2 py-3 first:pt-0 last:pb-0">
            <div className="flex flex-wrap items-center justify-between gap-2.5">
                {can('content.write') ? <Check label={<b>{t.title}</b>} hint={[t.due_on ? `Due ${day(t.due_on.slice(0, 10))}` : 'No date', t.user?.name].filter(Boolean).join(', ')} value={t.status === 'done'} onValue={() => !busy && send({ method: 'PATCH', path: `/tasks/${t.id}`, body: { status: t.status === 'done' ? 'open' : 'done' }, say: t.status === 'done' ? 'Open again' : 'Done' })} /> : <b>{t.title}</b>}
                <Row>{can('content.write') && <Button onClick={() => setEditing(true)} label={`Change ${t.title}`}>Change</Button>}{t.link && <Button to={t.link} label={`Open ${t.title}`}>Open</Button>}</Row>
            </div>
            {t.details && <details className="pl-7.5"><summary className="link min-h-7 w-fit">Show the text</summary><div className="flex flex-col gap-2.5 pt-2"><Text>{t.details}</Text><CopyButton value={t.details}>Copy</CopyButton></div></details>}
        </div>
    );
}

/* ---------- Analytics ---------- */
type Metric = { id: number; source: string; campaign_name: string; figures: Record<string, number | string | null>; created_at: string };
type Report = { id: number; kind: 'week' | 'month'; period_start: string; period_end: string; metrics: { compare: Record<string, [number, number]>; revenue: (Money & { pieces?: number | null; average?: number | null })[]; best?: { title: string; units: number }[]; pending: number }; summary: { headline: string; next_actions: string[] } | null };
type Money = { currency: string; total: number; orders: number };

const INSIDE = ['from', 'to', 'currency', 'results', 'week_spend', 'week_sales', 'budget_lost', 'ref', 'on', 'budget'];
export const figures = (f: Metric['figures']) => Object.entries(f).filter(([k, v]) => !INSIDE.includes(k) && v !== null).map(([k, v]) => `${sentence(k)} ${k === 'spend' || k === 'revenue' || k === 'sales' ? money(v, f.currency as string) : number(v)}`).join(', ');

type FunnelData = { steps: { key: string; name: string; people: number | null; share: number | null; share_before: number | null }[]; fell: string | null; tips: Record<string, string[]>; read_at: string };

function Funnel({ f }: { f: FunnelData | null }) {
    const { has } = useMe();
    if (!f || !f.steps.some((s) => s.people)) return <Card title="Where visitors leave"><Mut>Connect Google Analytics and choose your shop there. Then you see how many people look, use the basket and buy.</Mut><Button to="/connect/google">Connect Google</Button></Card>;
    const top = Math.max(...f.steps.map((s) => s.people ?? 0));
    const fell = f.steps.find((s) => s.key === f.fell);
    return (
        <Card title="Where visitors leave">
            {f.steps.map((s) => s.people === null
                ? <p key={s.key}><b>{s.name}:</b> <span className="text-mut">Google does not get this from your shop</span></p>
                : <div key={s.key} className="flex flex-col gap-1"><Bar label={s.name} value={s.people} max={top} text={many(s.people, 'person', 'people')} />{s.share !== null && <Mut small>{number(s.share)} of 100 went on to this step{s.share_before !== null && `, ${number(s.share_before)} in the 30 days before`}</Mut>}</div>)}
            {fell && <Note tone="wait"><b>Fewer people get to “{fell.name}” than a month ago.</b> Look here first:<Bullets items={f.tips[fell.key] ?? []} /></Note>}
            {!fell && <details><summary className="link min-h-7 w-fit">What can I do at each step?</summary><div className="flex flex-col gap-2 pt-2">{f.steps.filter((s) => f.tips[s.key]).map((s) => <div key={s.key}><b>{s.name}</b><Bullets items={f.tips[s.key]} /></div>)}</div></details>}
            <Mut small>Google Analytics, 30 days until yesterday. Read {when(f.read_at)}. Visitors who refuse cookies are not counted.{has('review') && <> <Link className="link" to="/products/pages">Check my product pages</Link></>}</Mut>
        </Card>
    );
}

const reportName = (r: Report) => (r.kind === 'month' ? new Date(`${r.period_start.slice(0, 10)}T12:00`).toLocaleDateString('en-GB', { month: 'long', year: 'numeric' }) : `Week to ${day(r.period_end.slice(0, 10))}`);

export function Analytics() {
    const { can } = useMe();
    const [params] = useSearchParams();
    const q = useGet<{ scores: { good: number; fair: number; weak: number }; channels: Metric[]; sales: SalesData; brands: string[]; stores: { id: number; name: string }[]; products: { id: number; title: string }[]; funnel: FunnelData | null; listings: Change[]; has_orders: boolean; reports: Report[] }>(`/analytics${search({ days: params.get('days'), from: params.get('from'), to: params.get('to'), brand: params.get('brand'), store: params.get('store'), product: params.get('product'), in: params.get('in') })}`);
    const { send, busy } = useSend();
    const goal = useGoal();
    const [open, setOpen] = useState<number | null>(null);
    return (
        <Page title="Analytics" lead="Only figures your connected accounts report. Nothing is estimated."
            agent={goal.can ? { text: 'The agent can read these figures and plan what to do next.', action: 'Plan my next steps', busy: goal.busy, onClick: () => goal.ask('Look at my weakest listings and plan what to improve in the next two weeks') } : null}
            actions={<>{can('data.export') && <Button href={download('/analytics/export')}>Export CSV</Button>}{can('content.write') && <Button kind="main" busy={busy} onClick={() => send({ path: '/analytics/report', say: 'Report created' })}>Create report now</Button>}</>}>
            <AreaTabs area="analytics" open="/analytics" />
            <Load q={q}>
                {(d) => {
                    const total = d.scores.good + d.scores.fair + d.scores.weak;
                    const shown = d.reports.find((r) => r.id === open) ?? d.reports.find((r) => r.kind === 'week') ?? d.reports[0];
                    const month = shown?.kind === 'month';
                    return (
                        <>
                            <Card title={shown && (month || open === shown.id) ? reportName(shown) : 'This week in words'}>
                                {shown ? (
                                    <>
                                        <p className="text-[17px]">{shown.summary?.headline}</p>
                                        {!!shown.summary?.next_actions.length && <><b>What to do next</b><Bullets items={shown.summary.next_actions} /></>}
                                        <Table head={month ? ['Figure', 'This month', 'Month before'] : ['Figure', 'This week', 'Week before']} rows={Object.entries(shown.metrics.compare).map(([k, [a, b]]) => [k, number(a), number(b)])} />
                                        {month && shown.metrics.revenue.map((m) => <p key={m.currency}><b>Sales:</b> {money(m.total, m.currency)} from {many(m.orders, 'order')}{m.average ? `, ${money(m.average, m.currency)} for an average order` : ''}</p>)}
                                        {month && !!shown.metrics.best?.length && <p><b>Sold most often:</b> {shown.metrics.best.map((b) => `${b.title} (${number(b.units)})`).join(', ')}</p>}
                                        <Mut small>{month ? 'The whole calendar month.' : `Report of ${day(shown.period_end.slice(0, 10))}`}</Mut>
                                    </>
                                ) : <Mut>Your first report comes next Monday. You can also create one now. It uses 1 AI credit.</Mut>}
                            </Card>
                            {d.has_orders || d.sales.currencies.length ? <SalesCards sales={d.sales} changes={d.listings} brands={d.brands} stores={d.stores} products={d.products} /> : <Card title="Sales"><Mut>Connect Shopify, WooCommerce or Etsy to see your sales here.</Mut><Button to="/connect">Connect a store</Button></Card>}
                            <Funnel f={d.funnel} />
                            <Split side={
                                <>
                                    <Card title="Listing scores">
                                        <Bar label="Good, 80 or more" value={d.scores.good} max={total} text={many(d.scores.good, 'product')} color="bg-ok" />
                                        <Bar label="Fair, 50 to 79" value={d.scores.fair} max={total} text={many(d.scores.fair, 'product')} color="bg-[#C77F00]" />
                                        <Bar label="Weak, below 50" value={d.scores.weak} max={total} text={many(d.scores.weak, 'product')} color="bg-bad" />
                                    </Card>
                                    {d.reports.length > 1 && <Card title="Past reports"><Rows>{d.reports.map((r) => <Line key={r.id} title={reportName(r)}><Button onClick={() => { setOpen(r.id); scrollTo({ top: 0, behavior: 'smooth' }); }} label={`Open: ${reportName(r)}`}>Open</Button></Line>)}</Rows></Card>}
                                </>
                            }>
                                <Card title="Channel results, last 30 days">
                                    <Table head={['Campaign', 'Source', 'What it reports']} rows={d.channels.map((m) => [m.campaign_name, FIGURES[m.source] ?? m.source, figures(m.figures)])} empty={<>No connected account reports results yet. <Link className="link" to="/connect">Connect one</Link></>} />
                                </Card>
                            </Split>
                        </>
                    );
                }}
            </Load>
        </Page>
    );
}
