import { useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { ask, toast } from '../lib/feedback';
import { useForm } from '../lib/form';
import { many, number, when } from '../lib/format';
import { Area, Bar, Button, Card, Code, CopyButton, Field, Grid, How, Line, Load, Mut, Note, Page, Pager, Pill, Rich, Row, Rows, Split, Steps, Tabs, Tile, type Paged, type Tone } from '../lib/ui';
import { useMe } from './me';
import { Score } from './shared';
import { leadTabs } from './stage';

type Small = { id: number; source: 'indiamart' | 'website' | 'hand'; kind: string | null; company: string | null; name: string | null; city: string | null; country: string | null; product: string | null; text: string; score: number; status: string; received_at: string; label: 'large' | 'good' | 'unclear' };
type Full = Small & { email: string | null; phone: string | null; reasons: { label: string; points: number; max: number }[] | null; answer: string | null; to_check: string[] | null; answered_at: string | null; lead_id: number | null; earlier: number | null; too_few: number | null };
type State = { page: Paged<Small>; counts: Record<string, number>; indiamart: { ready: boolean; status: string | null; synced_at: string | null }; form: boolean; speed: { answered: number; minutes: number | null; within_day: number; late: number } };

const SOURCE = { indiamart: 'IndiaMART', website: 'Contact form', hand: 'Added by hand' };
const KIND: Record<string, string> = { asked: 'wrote to you', called: 'called you', bought: 'from the leads you bought', looked: 'looked at your page', whatsapp: 'wrote on WhatsApp' };
const LABEL: Record<Small['label'], [string, Tone]> = { large: ['Large order', 'ok'], good: ['Good fit', 'info'], unclear: ['Unclear', 'wait'] };
const SHOW: [string, string][] = [['new', 'New'], ['answered', 'Answered'], ['lead', 'In the Lead Finder'], ['closed', 'Closed']];
const long = (m: number) => (m < 60 ? many(m, 'minute') : m < 2880 ? many(Math.round(m / 60), 'hour') : many(Math.round(m / 1440), 'day'));
const who = (e: Small) => e.company || e.name || 'Somebody';
const where = (e: Small) => [e.city, e.country].filter(Boolean).join(', ');

export function Enquiries() {
    const { can, has } = useMe();
    const [params, setParams] = useSearchParams();
    const [page, setPage] = useState(1);
    const show = params.get('show') ?? 'new';
    const q = useGet<State>(`/enquiries${search({ show, page })}`);
    const { send, busy } = useSend();
    return (
        <Page title="Enquiries from buyers" lead="IndiaMART and your contact form in one list. The best ones come first." back={['Lead Finder', '/leads']}
            actions={<>{can('content.write') && <Button to="/leads/enquiries/new">Add one by hand</Button>}{can('stores.manage') && <Button to="/leads/enquiries/sources" kind="main">Connect a source</Button>}</>}>
            <How steps={['New enquiries arrive by themselves. Each one gets points, so you see what to answer first.', 'Open one and let the agent write an answer. Check it and send it yourself.', 'Move good companies to the Lead Finder, so nobody is forgotten.']} />
            <Tabs items={leadTabs(has)} />
            <Load q={q}>
                {(d) => (
                    <>
                        {d.indiamart.status === 'needs_reconnect' && <Note tone="bad">IndiaMART needs a new key. <Link className="font-bold underline" to="/connect/indiamart">Enter it here</Link></Note>}
                        {(d.speed.minutes !== null || d.speed.late > 0) && (
                            <Grid min={220}>
                                <Tile name="Usual time until you answer" value={d.speed.minutes === null ? 'Not known yet' : long(d.speed.minutes)} text="Last 30 days. Half were faster, half slower" />
                                <Tile name="Answered within a day" value={`${number(d.speed.within_day)} of ${number(d.speed.answered)}`} text="Counted when you press “Copy and mark as answered”" />
                                <Tile name="Waiting longer than a day" value={number(d.speed.late)} text={d.speed.late ? 'Answer these first. Buyers often take the first good answer' : 'Nobody is waiting long'} />
                            </Grid>
                        )}
                        <Row>{SHOW.map(([key, name]) => <Button key={key} kind={key === show ? 'main' : 'plain'} onClick={() => { setPage(1); setParams(key === 'new' ? {} : { show: key }); }}>{`${name} (${number(d.counts[key] ?? 0)})`}</Button>)}</Row>
                        <Card>
                            {d.page.data.length ? (
                                <Rows>
                                    {d.page.data.map((e) => (
                                        <Line key={e.id} title={<>{who(e)}{where(e) && <span className="text-mut font-normal">, {where(e)}</span>}</>} text={<><span className="line-clamp-2 [overflow-wrap:anywhere]">{e.text}</span>{SOURCE[e.source]}{e.kind && e.source === 'indiamart' && `, ${KIND[e.kind]}`}, {when(e.received_at)}</>}>
                                            <Pill tone={LABEL[e.label][1]}>{LABEL[e.label][0]}</Pill><Score n={e.score} /><Button to={`/leads/enquiries/${e.id}`} kind={show === 'new' ? 'main' : 'plain'} label={`Open the enquiry of ${who(e)}`}>{show === 'new' ? 'Answer' : 'Open'}</Button>
                                        </Line>
                                    ))}
                                </Rows>
                            ) : <Mut>{show !== 'new' ? 'Nothing here.' : d.indiamart.status || d.form ? 'No new enquiry. They appear here as soon as they arrive.' : 'No source is connected yet. Connect IndiaMART or your contact form, or add an enquiry by hand.'}</Mut>}
                            <Pager page={d.page} go={setPage} />
                        </Card>
                        {can('stores.manage') && d.indiamart.status === 'connected' && <Row><Mut small>IndiaMART was read {when(d.indiamart.synced_at)}. This happens every 15 minutes.</Mut><Button busy={busy} onClick={() => send({ path: '/enquiries/indiamart/read', say: 'Reading now. New ones appear in a moment.' })}>Read now</Button></Row>}
                    </>
                )}
            </Load>
        </Page>
    );
}

export function Enquiry() {
    const { id } = useParams();
    const q = useGet<Full>(`/enquiries/${id}`);
    return <Load q={q}>{(e) => <One key={`${e.id}${e.answer ?? ''}`} e={e} />}</Load>;
}

function One({ e }: { e: Full }) {
    const { can } = useMe();
    const go = useNavigate();
    const edit = can('content.write');
    const { send, busy, now } = useSend<{ lead_id: number }>();
    const [text, setText] = useState(e.answer ?? '');
    const path = `/enquiries/${e.id}`;
    const contact = [e.email && <a className="link" href={`mailto:${e.email}`}>{e.email}</a>, e.phone && <a className="link" href={`tel:${e.phone.replace(/[^\d+]/g, '')}`}>{e.phone}</a>].filter(Boolean);
    const done = async () => {
        try { await navigator.clipboard.writeText(text); } catch { toast('Copying is not possible here. Mark the text and copy it.', 'bad'); return; }
        send({ method: 'PATCH', path, body: { answer: text, status: 'answered' }, say: 'Copied and marked as answered' });
    };
    const remove = async () => { if ((await ask({ title: 'Delete this enquiry?', text: 'The name and the contact details are deleted too. This cannot be undone.', action: 'Delete', danger: true })) !== null) send({ method: 'DELETE', path, say: 'Deleted', then: () => go('/leads/enquiries') }); };
    return (
        <Page title={who(e)} lead={[where(e), SOURCE[e.source], when(e.received_at)].filter(Boolean).join(', ')} back={['Enquiries', '/leads/enquiries']}>
            <Split side={
                <>
                    <Card title="Who asks">
                        <Rows>
                            {e.company && e.name && <Line title="Name" text={e.name} />}
                            <Line title="Contact" text={contact.length ? <span className="flex flex-col gap-1 [overflow-wrap:anywhere]">{contact.map((c, i) => <span key={i}>{c}</span>)}</span> : 'Not given'} />
                            {e.too_few !== null && <Line title="Asks for less than your smallest order" text={`Your smallest order is ${number(e.too_few)} pieces. The draft says so.`} />}
                            {e.earlier !== null && <Line title={e.earlier ? many(e.earlier, 'earlier enquiry', 'earlier enquiries') : 'First enquiry'} />}
                        </Rows>
                        {e.lead_id ? <Button to={`/leads/${e.lead_id}`}>Open in the Lead Finder</Button> : edit && <Button busy={now === `${path}/lead`} onClick={() => send({ path: `${path}/lead`, then: (r) => { toast('Moved to the Lead Finder'); go(`/leads/${r.lead_id}`); } })}>Move to the Lead Finder</Button>}
                    </Card>
                    <Card title="Why these points" action={<Score n={e.score} />}>{(e.reasons ?? []).map((r) => <Bar key={r.label} label={r.label} value={r.points} max={r.max} text={`${r.points} of ${r.max}`} />)}<Mut small>Plain counting, no AI.</Mut></Card>
                </>
            }>
                <Card title={e.product ? `About ${e.product}` : 'The enquiry'} action={<Pill tone={LABEL[e.label][1]}>{LABEL[e.label][0]}</Pill>}><p className="[overflow-wrap:anywhere] whitespace-pre-wrap">{e.text || 'No text. Call or write to ask what is needed.'}</p></Card>
                <Card title="Your answer" action={e.answered_at && <Pill tone="ok">Answered {when(e.answered_at)}</Pill>}>
                    {!!e.to_check?.length && <Note tone="wait"><b>Check before you send:</b> {e.to_check.join('. ')}.</Note>}
                    {text || e.answer ? (
                        <>
                            <Area label="Text" rows={10} value={text} onValue={setText} />
                            {edit && <Row>
                                <Button kind="main" busy={now === path} disabled={!text.trim()} onClick={() => void done()}>Copy and mark as answered</Button>
                                <Button busy={now === `${path}/answer`} disabled={busy} onClick={() => send({ path: `${path}/answer`, say: 'A new answer is ready' })}>Write again (1 credit)</Button>
                            </Row>}
                        </>
                    ) : edit ? <Row><Button kind="main" busy={now === `${path}/answer`} onClick={() => send({ path: `${path}/answer`, say: 'The answer is ready' })}>Let the agent write an answer (1 credit)</Button><Button onClick={() => setText(`Hello ${e.name ?? ''},\n\n`)}>Write it myself</Button></Row> : <Mut>Nobody has written an answer yet.</Mut>}
                    <Mut small>The app sends nothing. You answer on IndiaMART, by e-mail or by phone. The AI never sees the name, e-mail or phone number.</Mut>
                </Card>
                {edit && <Row>
                    {e.status === 'new' && <Button onClick={() => send({ method: 'PATCH', path, body: { status: 'closed' }, say: 'Closed', then: () => go('/leads/enquiries') })}>Close without an answer</Button>}
                    {['closed', 'answered'].includes(e.status) && <Button onClick={() => send({ method: 'PATCH', path, body: { status: 'new' }, say: 'Open again' })}>Open again</Button>}
                    <Button kind="danger" disabled={busy} onClick={() => void remove()}>Delete</Button>
                </Row>}
            </Split>
        </Page>
    );
}

export function NewEnquiry() {
    const go = useNavigate();
    const { send, busy, errors } = useSend<{ id: number }>();
    const f = useForm({ company: '', name: '', email: '', phone: '', city: '', country: 'India', text: '' }, errors);
    return (
        <Page title="Add an enquiry" lead="For somebody who called, or wrote on WhatsApp or by e-mail." back={['Enquiries', '/leads/enquiries']}>
            <Card>
                <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ path: '/enquiries', body: Object.fromEntries(Object.entries(v).map(([k, x]) => [k, x || null])), then: (r) => go(`/leads/enquiries/${r.id}`) }))}>
                    <Area label="What do they want?" rows={5} {...f.at('text')} required />
                    <Grid min={230}><Field label="Company" {...f.at('company')} hint="Or a name" /><Field label="Name" {...f.at('name')} /><Field label="E-mail" type="email" {...f.at('email')} /><Field label="Phone" {...f.at('phone')} /><Field label="City" {...f.at('city')} /><Field label="Country" {...f.at('country')} /></Grid>
                    <Button submit kind="main" busy={busy}>Add</Button>
                </form>
            </Card>
        </Page>
    );
}

const html = (url: string) => `<form method="post" action="${url}">
  <p><label>Name<br><input name="name" required maxlength="120"></label></p>
  <p><label>E-mail<br><input name="email" type="email" required></label></p>
  <p><label>Phone<br><input name="phone" maxlength="40"></label></p>
  <p><label>Company<br><input name="company"></label></p>
  <p><label>What do you need?<br><textarea name="message" rows="5" required></textarea></label></p>
  <input name="homepage" tabindex="-1" autocomplete="off" aria-hidden="true" style="display:none">
  <p><button>Send</button></p>
</form>`;

export function Sources() {
    const q = useGet<{ url: string | null }>('/enquiries/form');
    const { send, busy } = useSend();
    const fresh = async () => { if ((await ask({ title: 'Make a new address?', text: 'The form on your website stops working until you put the new code there.', action: 'Make a new one', danger: true })) !== null) send({ path: '/enquiries/form', say: 'The new code is ready' }); };
    const off = async () => { if ((await ask({ title: 'Switch the form off?', text: 'Messages from the form on your website no longer arrive.', action: 'Switch off', danger: true })) !== null) send({ method: 'DELETE', path: '/enquiries/form', say: 'Switched off' }); };
    return (
        <Page title="Where enquiries come from" back={['Enquiries', '/leads/enquiries']}>
            <Card title="IndiaMART"><Mut>Your buyer enquiries arrive here every 15 minutes. You need a paid IndiaMART package and a key.</Mut><Button to="/connect/indiamart" kind="main">Connect IndiaMART</Button></Card>
            <Load q={q}>
                {(d) => (
                    <Card title="The contact form on your website" action={d.url && <Pill tone="ok">On</Pill>}>
                        {d.url ? (
                            <Steps steps={[
                                { title: 'Copy this code', state: 'now', body: <><Code>{html(d.url)}</Code><CopyButton value={html(d.url)}>Copy the code</CopyButton></> },
                                { title: 'Put it on your contact page', body: <p><Rich>In WordPress add a block **Custom HTML**. In Shopify add a section **Custom liquid**. Paste the code and save.</Rich></p> },
                                { title: 'Say what you do with the data', body: <p>Add one sentence to your privacy page: messages from the form are kept to answer them.</p> },
                                { title: 'Test it', body: <p>Send a message from your website. It appears under Enquiries at once.</p> },
                            ]} />
                        ) : <Mut>You get a small form as code. Messages from it arrive here directly. It works on every website.</Mut>}
                        <Row>{d.url ? <><Button disabled={busy} onClick={() => void fresh()}>Make a new address</Button><Button kind="danger" disabled={busy} onClick={() => void off()}>Switch off</Button></> : <Button kind="main" busy={busy} onClick={() => send({ path: '/enquiries/form', say: 'Your form is ready' })}>Make my form</Button>}</Row>
                    </Card>
                )}
            </Load>
        </Page>
    );
}

/** On the connection page of IndiaMART. */
export function IndiaMartKey({ done, allowed }: { done: boolean; allowed: boolean }) {
    const [key, setKey] = useState('');
    const { send, busy, errors } = useSend<{ found: number }>();
    return (
        <Steps steps={[
            { title: 'Open the key page', state: done ? 'done' : 'now', body: <><p><Rich>Sign in at **seller.indiamart.com**. Open **Lead Manager**, then the menu **Import/Export Leads** and **Pull API**. If the menu looks different, use this button.</Rich></p><Button href="https://seller.indiamart.com/leadmanager/crmapi">Open IndiaMART</Button></> },
            { title: 'Make a key', state: done ? 'done' : 'todo', body: <p><Rich>Press **Generate Key**. IndiaMART may ask for a code from your phone. Copy the key.</Rich></p> },
            {
                title: done ? 'Enter a new key' : 'Paste it here', state: done ? 'done' : 'todo',
                body: <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); send({ path: '/enquiries/indiamart', body: { key }, then: (r) => { setKey(''); toast(r.found ? `Connected. ${many(r.found, 'enquiry', 'enquiries')} from the last 7 days.` : 'Connected. No enquiry in the last 7 days.'); } }); }}>
                    <Field label="Key" type="password" value={key} onValue={setKey} error={errors.key} autoComplete="off" hint="Stored encrypted" required />
                    <Button submit kind={done ? 'plain' : 'main'} busy={busy} disabled={!allowed}>Test and connect</Button>
                </form>,
            },
            { title: 'Your enquiries arrive', state: done ? 'done' : 'todo', body: <Button to="/leads/enquiries">Open the enquiries</Button> },
        ]} />
    );
}
