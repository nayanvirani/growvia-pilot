import { useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { download, search, useGet, useSend } from '../lib/api';
import { ask, toast } from '../lib/feedback';
import { lines, useForm } from '../lib/form';
import { day, many, number, when } from '../lib/format';
import { Area, Bullets, Button, Card, Check, CopyButton, Field, Files, Grid, How, Line, Load, Mut, Note, Out, Page, Pager, Pill, Row, Rows, Select, Split, Table, Tabs, Tile, type Paged } from '../lib/ui';
import { useMe } from './me';
import { Score, Status, TagCard, TagList, useGoal } from './shared';
import { leadTabs, WHERE } from './stage';

type Source = { id: number; type: string; source_url: string; collected_at: string; evidence: { title?: string; description?: string; excerpt?: string } | null };
type Lead = { tags: string[] | null; id: number; company: string; country: string | null; business_type: string | null; fit_score: number; status: string; follow_up_on: string | null; sources: Source[]; value: number | null; currency: string | null; owner_id: number | null };
type Event = { id: number; type: string; text: string | null; created_at: string; user: { name: string } | null };
type Mail = { id: number; address: string; sender: string; status: string; send_at: string; sent_at: string | null; content_item_id: number | null };
type FullLead = Lead & { sure: { level: 'low' | 'medium' | 'high'; why: string }; mail: Mail | null; mail_from: string | null; mail_to: string | null; mail_ready: boolean; crm: { url: string; at: string } | null; crm_ready: boolean; crm_waits: boolean; website: string | null; contact_channel: string | null; description: string | null; notes: string | null; icp_id: number | null; icp: { name: string } | null; score_reasons: { label: string; points: number; max: number }[] | null; events: Event[]; message: { id: number; title: string; body: string; status: string; warnings: string[] | null } | null };
type Icp = { id: number; name: string; product_category: string; company_size: string | null; min_order: number | null; use_case: string | null; keywords: string[] | null; signals: string[] | null; countries: string[] | null; business_types: string[] | null; exclusions: string[] | null };

const SOURCE: Record<string, string> = { manual: 'Added by hand', import: 'From a file', directory: 'OpenStreetMap', website: 'Its own website', enquiry: 'It wrote to you' };
const useIcps = () => useGet<Icp[]>('/icps').data ?? [];
const icpOptions = (list: Icp[]): [string | number, string][] => [['', 'None'], ...list.map((i): [number, string] => [i.id, i.name])];

/** Today where the person is, as a plain date. */
const today = () => { const d = new Date(); return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10); };

export function Leads() {
    const { can } = useMe();
    const goal = useGoal();
    const [params, setParams] = useSearchParams();
    const f = Object.fromEntries(params) as Record<string, string>;
    const [words, setWords] = useState(f.search ?? '');
    const [importing, setImporting] = useState(false);
    const [picked, setPicked] = useState<number[]>([]);
    const { send, busy } = useSend<{ changed: number }>();
    const edit = can('content.write') && f.status !== 'suppressed';
    const move = async (status: string) => {
        if (status === 'suppressed' && (await ask({ title: `Never contact ${many(picked.length, 'company', 'companies')}?`, text: 'They go on your do-not-contact list and cannot be added again.', action: 'Do not contact', danger: true })) === null) return;
        send({ path: '/leads/many', body: { ids: picked, status }, then: (r) => { setPicked([]); toast(`${many(r.changed, 'company', 'companies')} changed`); } });
    };
    const icps = useIcps();
    const tags = useGet<string[]>('/leads/tags').data ?? [];
    const q = useGet<Paged<Lead>>(`/leads${search(f)}`);
    const set = (key: string, value: string) => { setPicked([]); setParams(Object.fromEntries(Object.entries({ ...f, page: '', [key]: value }).filter(([, v]) => v)), { replace: true }); };
    return (
        <Page title="Lead Finder" lead="Shops and companies that could buy from you, each with its source and a score that explains itself."
            actions={<>{can('data.export') && <Button href={download('/leads/export')}>Export CSV</Button>}{can('content.write') && <><Button onClick={() => setImporting(!importing)}>Import a file</Button><Button kind="main" to="/leads/find">Find companies</Button></>}</>}
            agent={goal.can ? { text: 'The agent can search for companies that fit, read their websites and write a message for each. Nothing goes out before you approve it.', action: 'Find buyers for me', busy: goal.busy, onClick: () => goal.ask('Find shops that could stock my products and write a message for each') } : null}>
            <How steps={['The agent describes your ideal customer. You can change it.', 'Find companies in the directory, import a file or add one by hand.', 'Open a good one, check why it fits and approve the message. With your mailbox connected it then goes out by itself. Without it you send it and tick the task.', 'A reminder is set for one week later. Answers are found by themselves when your mailbox is connected.', 'Open **Stages** to see who is where and what the open orders are worth.', 'Mark who replied, bought or said no. After three answers, similar companies get a better or lower score.']} />
            <Tabs items={leadTabs(useMe().has)} />
            {importing && <Import icps={icps} close={() => setImporting(false)} />}
            <Card>
                <form onSubmit={(e) => { e.preventDefault(); set('search', words); }}>
                    <Grid min={170}>
                        <Field label="Search" value={words} onValue={setWords} placeholder="Company, then Enter" />
                        <Select label="Status" value={f.status} onValue={(v) => set('status', v)} options={[['', 'All'], ...WHERE, ['suppressed', 'Do not contact']]} />
                        <Select label="Ideal customer" value={f.icp} onValue={(v) => set('icp', v)} options={[['', 'All'], ...icpOptions(icps).slice(1)]} />
                        <Select label="Fit" value={f.fit} onValue={(v) => set('fit', v)} options={[['', 'Any fit'], ['good', '80 or more'], ['fair', '50 or more']]} />
                        <Select label="Follow-up" value={f.follow_up} onValue={(v) => set('follow_up', v)} options={[['', 'Any'], ['due', 'Due now'], ['planned', 'Planned']]} />
                        {(tags.length > 0 || f.tag) && <Select label="Tag" value={f.tag} onValue={(v) => set('tag', v)} options={[['', 'Any tag'], ...[...new Set([...tags, ...(f.tag ? [f.tag] : [])])].map((t): [string, string] => [t, t])]} />}
                    </Grid>
                </form>
                <Load q={q}>
                    {(page) => (
                        <>
                            {edit && page.data.length > 0 && (
                                <div className="bg-ground flex flex-wrap items-center gap-3 rounded-lg px-3.5 py-2.5">
                                    <Check label={picked.length ? `${picked.length} chosen` : 'Choose all on this page'} value={picked.length > 0 && picked.length === page.data.length} onValue={(v) => setPicked(v ? page.data.map((l) => l.id) : [])} />
                                    {picked.length > 0 && <Row><Button disabled={busy} onClick={() => void move('qualified')}>Good fit</Button><Button disabled={busy} onClick={() => void move('contacted')}>Contacted</Button><Button disabled={busy} onClick={() => void move('lost')}>Not for us</Button><Button kind="danger" disabled={busy} onClick={() => void move('suppressed')}>Do not contact</Button></Row>}
                                </div>
                            )}
                            <Table head={['Company', 'Country', 'Fit', 'Status', 'Follow up', 'Source', '']} empty={Object.keys(f).length ? 'No company matches. Change the filters.' : 'No companies yet. Press “Find companies”, or let the agent do it.'}
                                keys={page.data.map((x) => x.id)} rows={page.data.map((l) => [edit ? <label className="flex items-center gap-2.5"><input type="checkbox" aria-label={`Choose ${l.company}`} checked={picked.includes(l.id)} onChange={(e) => setPicked(e.target.checked ? [...picked, l.id] : picked.filter((id) => id !== l.id))} className="accent-blue size-5 flex-none" /><span>{l.company}<TagList tags={l.tags} /></span></label> : <>{l.company}<TagList tags={l.tags} /></>, l.country ?? '', <Score n={l.fit_score} />, <Status of={l.status} />, l.follow_up_on ? <span className="whitespace-nowrap">{l.follow_up_on.slice(0, 10) <= today() ? <Pill tone="wait">Now</Pill> : day(l.follow_up_on.slice(0, 10))}</span> : '', SOURCE[l.sources[0]?.type] ?? '', <Button to={`/leads/${l.id}`} label={`Open ${l.company}`}>Open</Button>])} />
                            <Pager page={page} go={(n) => { setPicked([]); setParams({ ...f, page: String(n) }); }} />
                        </>
                    )}
                </Load>
            </Card>
        </Page>
    );
}

function Import({ icps, close }: { icps: Icp[]; close: () => void }) {
    const { send, busy, errors } = useSend<{ saved: number; skipped: string[] }>();
    const [file, setFile] = useState<File | null>(null);
    const [icp, setIcp] = useState('');
    const [result, setResult] = useState<{ saved: number; skipped: string[] } | null>(null);
    const go = () => {
        if (!file) return toast('Choose a file first.', 'bad');
        const body = new FormData();
        body.append('file', file);
        if (icp) body.append('icp_id', icp);
        send({ path: '/leads/import', body, then: setResult });
    };
    return (
        <Card title="Import a file" action={<Button onClick={close}>Close</Button>}>
            {result ? <><Note tone={result.saved ? 'ok' : 'wait'}>{many(result.saved, 'company', 'companies')} added.</Note>{result.skipped.length > 0 && <><b>Left out</b><Bullets items={result.skipped} /></>}</> : (
                <>
                    <Files label="CSV or Excel file" accept=".csv,.xlsx" onFile={setFile} error={errors.file} hint="Needed columns: company, source_url (the page where you found it). Optional: website, country, business_type, contact_channel, description" />
                    <Select label="Score them against" value={icp} onValue={setIcp} options={icpOptions(icps)} />
                    <Button kind="main" busy={busy} onClick={go}>Import</Button>
                </>
            )}
        </Card>
    );
}

export function Lead() {
    const { id } = useParams();
    const q = useGet<FullLead>(`/leads/${id}`);
    return <Load q={q}>{(l) => <LeadPage key={`${l.id}-${l.message?.id}`} l={l} />}</Load>;
}

function LeadPage({ l }: { l: FullLead }) {
    const { can } = useMe();
    const icps = useIcps();
    const { send, now, busy } = useSend();
    const [offer, setOffer] = useState('');
    const [notes, setNotes] = useState(l.notes ?? '');
    const path = `/leads/${l.id}`;
    const edit = can('content.write') && l.status !== 'suppressed';
    const write = () => send({ path: `${path}/message`, body: { offer: offer || null }, say: 'Message written' });
    const never = async () => { if ((await ask({ title: `Never contact ${l.company}?`, text: 'It goes on your do-not-contact list. It is not shown in searches again and cannot be added again.', action: 'Do not contact', danger: true })) !== null) send({ path: `${path}/suppress`, body: {}, say: 'On your do-not-contact list' }); };
    const site = l.website ? (/^https?:/.test(l.website) ? l.website : `https://${l.website}`) : null;
    return (
        <Page title={l.company} back={['Lead Finder', '/leads']} lead={<>{[l.business_type, l.country].filter(Boolean).join(' in ') || 'Company'}{site && <>, <Out to={site}>{l.website!.replace(/^https?:\/\/(www\.)?|\/$/g, '')}</Out></>}</>} actions={edit && <Button kind="danger" onClick={() => void never()}>Do not contact</Button>}>
            {l.status === 'suppressed' && <Note tone="bad">This company is on your do-not-contact list. No message can be written.</Note>}
            <Split side={
                <>
                    <Card title={<>Why the fit is <Score n={l.fit_score} /></>}>
                        <Rows>{(l.score_reasons ?? []).map((r) => <Line key={r.label} title={r.label}><span className="text-mut">{r.max ? `${r.points} of ${r.max}` : r.points > 0 ? `+${r.points}` : r.points}</span></Line>)}</Rows>
                        <Link className="link" to="/leads/score">How the score is counted</Link>
                        {edit && <Select label="Scored against" value={l.icp_id ?? ''} onValue={(v) => send({ method: 'PATCH', path, body: { icp_id: v ? Number(v) : null } })} options={icpOptions(icps)} />}
                    </Card>
                    <Card title="Where this comes from" action={<Pill tone={{ low: 'bad', medium: 'wait', high: 'ok' }[l.sure.level] as 'bad' | 'wait' | 'ok'}>{{ low: 'Not checked', medium: 'Partly checked', high: 'Checked' }[l.sure.level]}</Pill>}>
                        <Mut small>{l.sure.why}</Mut>
                        <Rows>{l.sources.map((s) => <Line key={s.id} title={<Out to={s.source_url}>{SOURCE[s.type] ?? 'Source'}</Out>} text={<>{s.evidence?.description || s.evidence?.title}{(s.evidence?.description || s.evidence?.title) && <br />}Collected {day(s.collected_at)}</>} />)}</Rows>
                        {edit && l.website && <Button busy={now === `${path}/check`} onClick={() => send({ path: `${path}/check`, say: 'Website read' })}>Read its website again</Button>}
                    </Card>
                    {edit && <Card title="Next step">
                        <Select label="Where are you with this company?" value={l.status} onValue={(status) => send({ method: 'PATCH', path, body: { status }, say: 'Saved' })} options={WHERE} />
                        <Reach key={l.contact_channel ?? ''} l={l} />
                        <FollowUp key={l.follow_up_on ?? ''} l={l} />
                    </Card>}
                    {(edit || l.tags) && <TagCard tags={l.tags} path={`${path}/tags`} edit={edit} />}
                    {edit && <Worth l={l} />}
                    {(l.crm_ready || l.crm) && <Crm l={l} edit={edit} />}
                </>
            }>
                <Card title="Message" action={l.message && <Status of={l.message.status} />}>
                    {l.message ? (
                        <>
                            <Mut small>Written from the public information on this page. {l.mail_from && l.mail_to ? `After approval it goes out from ${l.mail_from} to ${l.mail_to}.` : 'You send it yourself after approval.'}</Mut>
                            <b>{l.message.title}</b>
                            <div className="bg-ground rounded-lg p-4 break-words whitespace-pre-wrap">{l.message.body}</div>
                            {(l.message.warnings ?? []).map((w) => <Note key={w} tone="wait">{w}</Note>)}
                            <Row>
                                {edit && ['draft', 'rejected'].includes(l.message.status) && <Button kind="main" busy={now?.endsWith('/send')} onClick={() => send({ path: `/content/${l.message!.id}/send`, say: 'Sent for approval' })}>Send for approval</Button>}
                                {l.message.status === 'review' && <Button kind="main" to="/approvals?show=messages">Decide now</Button>}
                                {l.message.status === 'approved' && <CopyButton value={`${l.message.title}\n\n${l.message.body}`}>Copy message</CopyButton>}
                                {edit && <Button to={`/studio/${l.message.id}`}>Edit</Button>}
                            </Row>
                            {l.mail?.content_item_id === l.message.id && l.mail.status !== 'failed' ? <MailState l={l} m={l.mail} edit={edit} /> : l.message.status === 'approved' && l.contact_channel && <Mut>Send it to: {l.contact_channel}</Mut>}
                            {edit && l.mail_ready && !l.mail_from && can('stores.manage') && <Mut small>Want the app to send it? <Link className="link" to="/connect/mailbox">Connect your mailbox</Link></Mut>}
                            {edit && l.mail_from && !l.mail_to && <Mut small>Enter an e-mail address under “How to reach them”, then the app can send it after approval.</Mut>}
                        </>
                    ) : <Mut>No message yet.</Mut>}
                    {edit && (
                        <form className="border-line flex flex-col gap-3.5 border-t pt-4" onSubmit={(e) => { e.preventDefault(); write(); }}>
                            <Area label="What do you offer them? (optional)" rows={2} value={offer} onValue={setOffer} placeholder="For example: two free samples and 30% trade discount" />
                            <Row><Button submit kind={l.message ? 'plain' : 'main'} busy={busy && now === `${path}/message`}>{l.message ? 'Write a new message' : 'Write a message'}</Button>{l.message?.status === 'approved' && l.status === 'contacted' && <Button kind="main" busy={busy && now === `${path}/message`} onClick={() => send({ path: `${path}/message`, body: { offer: offer || null, follow_up: true }, say: 'Reminder written' })}>Write a short reminder</Button>}</Row>
                        </form>
                    )}
                </Card>
                <History l={l} edit={can('content.write')} />
                {l.description && <Card title="About"><p>{l.description}</p></Card>}
                {can('content.write') && <Card title="Your notes"><Area label="Only your team sees this" value={notes} onValue={setNotes} /><Button disabled={!edit} onClick={() => send({ method: 'PATCH', path, body: { notes }, say: 'Saved' })}>Save note</Button></Card>}
            </Split>
        </Page>
    );
}

/** The same company in HubSpot. Only missing things are added there. */
function Crm({ l, edit }: { l: FullLead; edit: boolean }) {
    const { send, busy } = useSend<{ new: boolean }>();
    return (
        <Card title="HubSpot">
            {l.crm ? <Mut>Sent {when(l.crm.at)}. <Out to={l.crm.url}>Open in HubSpot</Out></Mut> : <Mut>Not sent yet.</Mut>}
            {l.crm_waits ? <Button to="/approvals?show=crm">Waits for approval</Button> : edit && l.crm_ready && <Button busy={busy} onClick={() => send({ path: `/leads/${l.id}/crm`, then: (r) => toast(r.new ? 'Ready for approval' : 'HubSpot already knows everything') })}>{l.crm ? 'Send what is new' : 'Send to HubSpot'}</Button>}
            <Mut small>Adds the company or fills empty fields. What your team wrote there stays.</Mut>
        </Card>
    );
}

/** What the order is or could be worth, and who takes care of it. */
function Worth({ l }: { l: FullLead }) {
    const people = useGet<{ id: number; name: string }[]>('/people').data ?? [];
    const { send, busy, errors } = useSend();
    const f = useForm({ value: l.value === null ? '' : String(l.value), currency: l.currency ?? 'INR', owner_id: String(l.owner_id ?? '') }, errors);
    return (
        <Card title="Value and person">
            <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ method: 'PATCH', path: `/leads/${l.id}`, body: { value: v.value === '' ? null : Number(v.value), currency: v.value === '' ? null : v.currency, owner_id: v.owner_id ? Number(v.owner_id) : null }, say: 'Saved' }))}>
                <Grid min={120}>
                    <Field label="Worth about" type="number" min={0} step="any" {...f.at('value')} />
                    <Field label="Currency" {...f.at('currency')} placeholder="INR" />
                </Grid>
                <Select label="Who takes care of it?" {...f.at('owner_id')} options={[['', 'Nobody yet'], ...people.map((p): [number, string] => [p.id, p.name])]} />
                <Mut small>Your own estimate. It is added up under Stages.</Mut>
                <Button submit busy={busy}>Save</Button>
            </form>
        </Card>
    );
}

/** Where an approved message is on its way. */
function MailState({ l, m, edit }: { l: FullLead; m: Mail; edit: boolean }) {
    const { send, busy } = useSend();
    if (m.status === 'waiting') return <Note tone="wait">Time: {when(m.send_at)}. To: {m.address}. It has not gone out yet. {edit && <Button busy={busy} onClick={() => send({ method: 'DELETE', path: `/leads/${l.id}/mail`, say: 'Stopped. The message is a draft again' })}>Do not send it</Button>}</Note>;
    const [tone, text] = ({
        sending: ['wait', `It is going out to ${m.address} now.`], sent: ['ok', `Sent ${when(m.sent_at)} to ${m.address}.`], answered: ['ok', 'They answered. You find the answer in the history below.'],
        came_back: ['bad', `It came back. The address ${m.address} does not work. Look for another one.`], unsure: ['bad', 'It is not clear whether it went out. Look into the sent e-mails of your mailbox.'], cancelled: ['wait', 'It was not sent.'],
    } as Record<string, ['ok' | 'wait' | 'bad', string]>)[m.status] ?? ['wait', m.status];
    return <Note tone={tone}>{text}</Note>;
}

function Reach({ l }: { l: FullLead }) {
    const { send, busy, errors } = useSend();
    const [text, setText] = useState(l.contact_channel ?? '');
    return (
        <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); send({ method: 'PATCH', path: `/leads/${l.id}`, body: { contact_channel: text || null }, say: 'Saved' }); }}>
            <Field label="How to reach them" value={text} onValue={setText} error={errors.contact_channel} maxLength={250} hint="A general e-mail address of the company, such as info@, or a phone number. Not a private one" />
            {text !== (l.contact_channel ?? '') && <Row><Button submit busy={busy}>Save</Button></Row>}
        </form>
    );
}

function FollowUp({ l }: { l: FullLead }) {
    const { send, busy } = useSend();
    const [date, setDate] = useState(l.follow_up_on ?? '');
    const save = (due_on: string | null) => send({ method: 'PUT', path: `/leads/${l.id}/follow-up`, body: { due_on }, say: due_on ? `The reminder is under Tasks on ${day(due_on)}` : 'Reminder removed' });
    return (
        <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); if (date) save(date); }}>
            {l.follow_up_on && l.follow_up_on <= today() && <Note tone="wait">Time to follow up with {l.company}.</Note>}
            <Field label="Remind me to follow up on" type="date" min={today()} value={date} onValue={setDate} hint={l.follow_up_on ? undefined : 'When a message is sent, this is set to one week later.'} />
            <Row>{date && date !== l.follow_up_on && <Button submit busy={busy}>Set the reminder</Button>}{l.follow_up_on && <Button busy={busy} onClick={() => save(null)}>Remove the reminder</Button>}</Row>
        </form>
    );
}

const WHAT: Record<string, string> = { status: 'Status', message: 'Message sent', follow_up: 'Followed up', call: 'Call', note: 'Note', reply: 'They wrote', auto_reply: 'An automatic answer came', came_back: 'Your message came back from' };
function History({ l, edit }: { l: FullLead; edit: boolean }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ type: 'call', text: '' }, errors);
    return (
        <Card title="History">
            {edit && (
                <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ path: `/leads/${l.id}/events`, body: v, say: 'Added', then: () => f.set('text', '') }))}>
                    <Grid min={200}><Select label="What happened?" {...f.at('type')} options={[['call', 'We talked'], ['note', 'Something to remember']]} /></Grid>
                    <Area label="In a few words" rows={2} {...f.at('text')} placeholder="They want samples in March" required />
                    <Button submit busy={busy}>Add to the history</Button>
                </form>
            )}
            {l.events.length ? <Rows>{l.events.map((e) => <Line key={e.id} title={e.type === 'status' ? `Marked as ${(WHERE.find(([k]) => k === e.text)?.[1] ?? 'do not contact').toLowerCase()}` : WHAT[e.type]} text={<>{e.type !== 'status' && e.text && <span className="text-ink block break-words whitespace-pre-wrap">{e.text}</span>}{when(e.created_at)}{e.user && `, ${e.user.name}`}</>} />)}</Rows> : <Mut>Nothing yet. Status changes and messages you send are added by themselves.</Mut>}
        </Card>
    );
}

const COUNTRIES = 'IN DE FR GB US CA AU NL BE AT CH IT ES PT SE NO DK FI IE PL CZ GR AE SA QA SG MY TH ID JP KR NZ ZA BR MX TR'.split(' ');
const named = new Intl.DisplayNames(['en'], { type: 'region' });
const countryOptions = COUNTRIES.map((c): [string, string] => [c, named.of(c)!]).sort((a, b) => a[1].localeCompare(b[1]));
type Found = { id: string; company: string; website: string | null; city: string | null; business_type: string; source_url: string; known: boolean };

export function Find() {
    const go = useNavigate();
    const icps = useIcps();
    const dir = useGet<{ ready: boolean; categories: Record<string, string> }>('/leads/directory');
    const { send, now, errors } = useSend();
    const f = useForm({ category: 'gift', country_code: 'IN', city: '' }, errors);
    const [found, setFound] = useState<{ search: string; results: Found[] } | null>(null);
    const [picked, setPicked] = useState<string[]>([]);
    const [icp, setIcp] = useState('');
    const m = useForm({ company: '', source_url: '', website: '', country: '', business_type: '', contact_channel: '', icp_id: '' }, errors);
    const free = found?.results.filter((r) => !r.known) ?? [];
    return (
        <Page title="Find companies" lead="Search the business directory, then keep only the companies that fit." back={['Lead Finder', '/leads']}>
            <Load q={dir}>
                {(d) => d.ready ? (
                    <Card title="Search the directory">
                        <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ path: '/leads/search', body: { ...v, city: v.city || null, country: named.of(v.country_code) }, then: (r) => { setFound(r); setPicked([]); } }))}>
                            <Grid min={200}>
                                <Select label="Kind of business" {...f.at('category')} options={Object.entries(d.categories)} />
                                <Select label="Country" {...f.at('country_code')} options={countryOptions} />
                                <Field label="City (optional)" {...f.at('city')} hint="In the local language, for example München" />
                            </Grid>
                            <Button submit kind="main" busy={now === '/leads/search'}>Search</Button>
                            {now === '/leads/search' && <Mut>Searching. A whole country can take up to half a minute.</Mut>}
                        </form>
                    </Card>
                ) : <Note tone="wait">The business directory is not switched on by your provider yet. You can add companies by hand below, or import a file.</Note>}
            </Load>
            {found && (
                <Card title={`${many(found.results.length, 'company', 'companies')} found`} action={free.length > 1 && <Button onClick={() => setPicked(picked.length === free.length ? [] : free.map((r) => r.id))}>{picked.length === free.length ? 'Choose none' : 'Choose all'}</Button>}>
                    <div className="flex max-h-[520px] flex-col gap-3 overflow-y-auto">
                        {found.results.map((r) => r.known ? <div key={r.id} className="flex items-center gap-2.5"><Pill>Already added</Pill>{r.company}</div> : <Check key={r.id} label={<b>{r.company}</b>} hint={[r.city, r.website ?? 'No website listed'].filter(Boolean).join(', ')} value={picked.includes(r.id)} onValue={(on) => setPicked(on ? [...picked, r.id] : picked.filter((x) => x !== r.id))} />)}
                        {!found.results.length && <Mut>Nothing found. Try another city, or leave the city empty.</Mut>}
                    </div>
                    {free.length > 0 && (
                        <>
                            <Select label="Score them against" value={icp} onValue={setIcp} options={icpOptions(icps)} />
                            <Button kind="main" disabled={!picked.length} busy={now === '/leads/save'} onClick={() => send({ path: '/leads/save', body: { search: found.search, ids: picked, icp_id: icp || null }, then: (r) => { toast(`${many(r.saved, 'company', 'companies')} added${r.skipped?.length ? `. Left out: ${r.skipped.length}` : ''}`); go('/leads'); } })}>Add {picked.length || ''} to my list</Button>
                        </>
                    )}
                    <Mut small>Data © OpenStreetMap contributors, ODbL. Companies marked “Do not contact” are never shown.</Mut>
                </Card>
            )}
            <Card title="Add one by hand">
                <form className="flex flex-col gap-4" onSubmit={m.submit((v) => send({ path: '/leads', body: Object.fromEntries(Object.entries(v).map(([k, x]) => [k, x || null])), say: 'Company added', then: (r) => go(`/leads/${r.id}`) }))}>
                    <Grid min={240}>
                        <Field label="Company" {...m.at('company')} required />
                        <Field label="Where did you find it?" type="url" {...m.at('source_url')} placeholder="https://" hint="A public page. It is kept as the source." required />
                        <Field label="Website" {...m.at('website')} />
                        <Field label="Country" {...m.at('country')} />
                        <Field label="Kind of business" {...m.at('business_type')} />
                        <Field label="How to reach them" {...m.at('contact_channel')} hint="A general address or phone number, not a private one" />
                        <Select label="Score against" {...m.at('icp_id')} options={icpOptions(icps)} />
                    </Grid>
                    <Button submit busy={now === '/leads'}>Add company</Button>
                </form>
            </Card>
        </Page>
    );
}

export function Ideal() {
    const { can } = useMe();
    const q = useGet<Icp[]>('/icps');
    const [adding, setAdding] = useState(false);
    return (
        <Page title="Ideal customers" lead="Who you want to sell to. Every company is scored against this." actions={can('content.write') && <Button onClick={() => setAdding(true)}>Add another</Button>}>
            <Tabs items={leadTabs(useMe().has)} />
            {adding && <IcpForm close={() => setAdding(false)} />}
            <Load q={q}>{(list) => <>{list.map((i) => <IcpForm key={i.id} icp={i} />)}{!list.length && !adding && <Card><Mut>None yet. The AI agent describes your ideal customers during setup, or add one yourself.</Mut><Row>{can('content.write') && <Button kind="main" onClick={() => setAdding(true)}>Describe one</Button>}<Link className="link" to="/start">Run the setup</Link></Row></Card>}</>}</Load>
        </Page>
    );
}

function IcpForm({ icp, close }: { icp?: Icp; close?: () => void }) {
    const { can } = useMe();
    const { send, now, errors } = useSend();
    const list = (v?: string[] | null) => (v ?? []).join(', ');
    const f = useForm({ name: icp?.name ?? '', product_category: icp?.product_category ?? '', company_size: icp?.company_size ?? '', min_order: String(icp?.min_order ?? ''), use_case: icp?.use_case ?? '', keywords: list(icp?.keywords), signals: list(icp?.signals), countries: list(icp?.countries), business_types: list(icp?.business_types), exclusions: list(icp?.exclusions) }, errors);
    const path = icp ? `/icps/${icp.id}` : '/icps';
    const remove = async () => { if ((await ask({ title: `Delete “${icp!.name}”?`, text: 'Companies scored against it stay in your list.', action: 'Delete', danger: true })) !== null) send({ method: 'DELETE', path, say: 'Deleted' }); };
    return (
        <Card title={icp?.name ?? 'New ideal customer'}>
            <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ method: icp ? 'PUT' : 'POST', path, body: { ...v, min_order: v.min_order === '' ? null : Number(v.min_order), keywords: lines(v.keywords), signals: lines(v.signals), countries: lines(v.countries), business_types: lines(v.business_types), exclusions: lines(v.exclusions) }, say: 'Saved. The scores were worked out again.', then: close }))}>
                <fieldset className="flex flex-col gap-4" disabled={!can('content.write')}>
                    <Grid min={240}>
                        <Field label="Name" {...f.at('name')} placeholder="German home stores" required />
                        <Field label="What they would buy" {...f.at('product_category')} placeholder="Home textiles" required />
                        <Field label="Countries" {...f.at('countries')} hint="Separate with commas" />
                        <Field label="Kinds of business" {...f.at('business_types')} hint="For example: Gift shops, Interior decoration" />
                        <Field label="Company size" {...f.at('company_size')} />
                        <Field label="Your smallest order, in pieces" type="number" min={1} {...f.at('min_order')} hint="The agent says it in messages, so that small buyers know" />
                        <Field label="How will they use it?" {...f.at('use_case')} />
                    </Grid>
                    <Field label="Words that show a fit" {...f.at('keywords')} hint="The app looks for these on the company’s own website" />
                    <Field label="Buying signs" {...f.at('signals')} placeholder="new store opening, suppliers wanted" hint="Words a company uses when it is buying or growing now. They add 10 points" />
                    <Field label="Leave out" {...f.at('exclusions')} hint="A company that uses one of these words scores 0" />
                </fieldset>
                {can('content.write') && <Row><Button submit kind="main" busy={now === path}>Save</Button>{icp ? <Button kind="danger" onClick={() => void remove()}>Delete</Button> : <Button onClick={close}>Cancel</Button>}</Row>}
            </form>
        </Card>
    );
}

/* ---------- results ---------- */
type Group = { name: string | null; contacted: number; answered: number; won: number };
type ResultsData = { new: { added: number; good: number }; contacted: number; answered: number; won: number; lost: number; days_to_answer: number | null; follow_ups: { done: number; late: number }; credits: number; by: Record<'business_type' | 'country' | 'source', Group[]> };
const GROUPS: [keyof ResultsData['by'], string, string][] = [['business_type', 'Which kind of business answers', 'Kind of business'], ['country', 'Which country answers', 'Country'], ['source', 'Where good companies come from', 'Source']];
/** A rate from a handful of companies would look more certain than it is. */
const rate = (part: number, all: number) => (all >= 5 ? ` (${Math.round((100 * part) / all)}%)` : '');

export function Results() {
    const [days, setDays] = useState('90');
    const q = useGet<ResultsData>(`/leads/results?days=${days}`);
    return (
        <Page title="Buyer results" lead="What came out of writing to companies." back={['Lead Finder', '/leads']}>
            <Tabs items={leadTabs(useMe().has)} />
            <div className="max-w-60"><Select label="Period" value={days} onValue={setDays} options={[['30', 'Last 30 days'], ['90', 'Last 90 days'], ['365', 'Last 12 months']]} /></div>
            <Load q={q}>
                {(d) => (
                    <>
                        <Grid min={210}>
                            <Tile name="New companies" value={number(d.new.added)} text={`${number(d.new.good)} fit well, 80 or more`} />
                            <Tile name="Contacted" value={number(d.contacted)} text={d.lost ? `${number(d.lost)} marked as not for us` : 'Got a first message'} />
                            <Tile name="Answered" value={number(d.answered)} text={d.contacted ? `of ${many(d.contacted, 'company', 'companies')}${rate(d.answered, d.contacted)}` : 'Nobody was contacted yet'} />
                            <Tile name="Became customers" value={number(d.won)} text={d.contacted ? `of ${many(d.contacted, 'company', 'companies')}${rate(d.won, d.contacted)}` : 'Nobody was contacted yet'} />
                            <Tile name="Usual time to an answer" value={d.days_to_answer === null ? 'Not known yet' : d.days_to_answer < 1 ? 'Under a day' : many(Math.round(d.days_to_answer), 'day')} text="Half answer sooner, half later" />
                            <Tile name="Follow-ups done" value={number(d.follow_ups.done)} text={d.follow_ups.late ? `${number(d.follow_ups.late)} late now` : 'None is late'} />
                            <Tile name="AI credits for messages" value={number(d.credits)} text={d.answered && d.credits ? `About ${number(Math.max(1, Math.round(d.credits / d.answered)))} for each answer` : d.credits ? 'No answer to compare with yet' : 'None used in this period'} />
                        </Grid>
                        {d.follow_ups.late > 0 && <Note tone="wait">{many(d.follow_ups.late, 'follow-up is', 'follow-ups are')} late. <Link className="font-bold underline" to="/leads?follow_up=due">See who to write to</Link></Note>}
                        {GROUPS.map(([key, title, head]) => (
                            <Card key={key} title={title}>
                                <Table head={[head, 'Contacted', 'Answered', 'Customers']} empty="Nobody was contacted in this period." rows={d.by[key].map((g) => [key === 'source' ? (SOURCE[g.name ?? ''] ?? 'Not known') : (g.name ?? 'Not known'), number(g.contacted), `${number(g.answered)}${rate(g.answered, g.contacted)}`, number(g.won)])} />
                            </Card>
                        ))}
                        <Card title="How it is counted">
                            <Bullets items={['A company counts when it got its first message in this period, with everything that happened until today.', 'Answers are found by themselves only when your mailbox is connected. Otherwise change the status of a company when it answers, and always when it buys, or these numbers stay too low.', 'Percentages appear from 5 companies on. Fewer say little.']} />
                        </Card>
                    </>
                )}
            </Load>
        </Page>
    );
}
