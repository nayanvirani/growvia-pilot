import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { download, search, useGet, useSend } from '../lib/api';
import { ask, toast } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day, many, number } from '../lib/format';
import { Bar, Button, Card, Check, Field, Files, Grid, How, Load, Mut, Note, Page, Pager, Pill, Row, Select, Split, Table, type Paged, type Tone } from '../lib/ui';
import { useMe } from './me';
import { AreaTabs } from './shared';
import { PROVIDERS } from './types';

type Contact = { id: number; email: string; name: string | null; country: string | null; status: string; orders: number; sent_at: string | null };
type Data = { page: Paged<Contact>; counts: { total: number; subscribed: number; unsubscribed: number; repeat_buyers: number }; countries: { country: string; n: number }[]; audiences: { account_id: number; id: string; name: string; provider: string }[] };
type Edit = Contact | 'new' | null;
type Result = { saved: number; subscribed: number; skipped: number; has_consent: boolean };
const STATE: Record<string, [string, Tone]> = { subscribed: ['Agreed to e-mails', 'ok'], no_consent: ['Did not agree', 'off'], unsubscribed: ['Said no', 'bad'] };

const ORDERS: [string, string][] = [['none', 'No order yet'], ['once', 'Bought once'], ['repeat', 'Bought more than once']];

export function Customers() {
    const { can } = useMe();
    const edit = can('stores.manage');
    const [form, setForm] = useState<Edit>(null);
    const [params, setParams] = useSearchParams();
    const f = Object.fromEntries(params) as Record<string, string>;
    const [words, setWords] = useState(f.search ?? '');
    const [importing, setImporting] = useState(false);
    const q = useGet<Data>(`/customers${search(f)}`);
    const set = (key: string, v: string) => setParams(Object.fromEntries(Object.entries({ ...f, page: '', [key]: v }).filter(([, x]) => x)), { replace: true });
    return (
        <Page title="Customers" lead="People who bought from you, and who agreed to get your e-mails." actions={edit && <>{can('data.export') && <Button href={download(`/customers/export${search({ ...f, page: '' })}`)}>Export CSV</Button>}<Button onClick={() => setForm(form === 'new' ? null : 'new')}>Add a customer</Button><Button kind="main" onClick={() => setImporting(!importing)}>Import a file</Button></>}>
            <AreaTabs area="customers" open="/customers" />
            <How steps={['In Shopify open **Customers > Export** and choose a CSV file. Other shops work too, with our template.', 'Import the file here. Only people your file marks as having agreed can get e-mails.', 'Choose an audience in Mailchimp or Klaviyo and add them. Then write e-mails in the Marketing Studio.']} />
            {importing && <Import close={() => setImporting(false)} />}
            {form && <One key={form === 'new' ? 'new' : form.id} c={form === 'new' ? null : form} close={() => setForm(null)} />}
            <Load q={q}>
                {(d) => (
                    <Split side={
                        <>
                            <Card title="At a glance">
                                <Bar label="Agreed to e-mails" value={d.counts.subscribed} max={d.counts.total} />
                                <Bar label="Bought more than once" value={d.counts.repeat_buyers} max={d.counts.total} />
                                {d.countries.length > 0 && <><b>Where they live</b>{d.countries.slice(0, 8).map((c) => <Bar key={c.country} label={c.country} value={c.n} max={d.counts.total} text={number(c.n)} />)}</>}
                            </Card>
                            {edit && <SendTo d={d} group={{ country: f.country, orders: f.orders }} />}
                            <Card title="Privacy"><Mut>Customer details are never sent to an AI. Owners and admins can import, send and delete them.</Mut></Card>
                        </>
                    }>
                        <Card>
                            <form onSubmit={(e) => { e.preventDefault(); set('search', words); }}>
                                <Grid min={200}>
                                    <Field label="Search" value={words} onValue={setWords} placeholder="Name or e-mail, then Enter" />
                                    <Select label="E-mails" value={f.status} onValue={(v) => set('status', v)} options={[['', 'All'], ...Object.entries(STATE).map(([k, [t]]): [string, string] => [k, t])]} />
                                    <Select label="Country" value={f.country} onValue={(v) => set('country', v)} options={[['', 'All'], ...d.countries.map((c): [string, string] => [c.country, `${c.country} (${number(c.n)})`])]} />
                                    <Select label="Orders" value={f.orders} onValue={(v) => set('orders', v)} options={[['', 'All'], ...ORDERS]} />
                                </Grid>
                            </form>
                            <Table head={['Customer', 'Country', 'Orders', 'E-mails', '']} empty={d.counts.total ? 'Nobody matches. Change the filters.' : 'No customers yet. Import a file from your store.'} keys={d.page.data.map((x) => x.id)} rows={d.page.data.map((c) => [
                                <>{c.name ?? c.email}{c.name && <span className="text-mut block text-sm font-normal [overflow-wrap:anywhere] md:min-w-52">{c.email}</span>}</>, c.country ?? '', number(c.orders),
                                <><Pill tone={STATE[c.status][1]}>{STATE[c.status][0]}</Pill>{c.sent_at && <span className="text-mut block text-sm">In your audience since {day(c.sent_at)}</span>}</>,
                                edit && <Button onClick={() => { setForm(c); window.scrollTo(0, 0); }} label={`Change ${c.email}`}>Change</Button>,
                            ])} />
                            <Pager page={d.page} go={(n) => setParams({ ...f, page: String(n) })} />
                        </Card>
                    </Split>
                )}
            </Load>
        </Page>
    );
}

/** Add or correct one customer. */
function One({ c, close }: { c: Contact | null; close: () => void }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ email: c?.email ?? '', name: c?.name ?? '', country: c?.country ?? '', orders: String(c?.orders ?? 0), agreed: c?.status === 'subscribed' }, errors);
    const no = async (c: Contact) => { if ((await ask({ title: `${c.email} does not want e-mails?`, text: 'We never send this person to your e-mail service again, also when a new file says otherwise. If they are already there, unsubscribe them there too.', action: 'Mark as no', danger: true })) !== null) send({ path: `/customers/${c.id}/unsubscribe`, say: 'Saved', then: close }); };
    const remove = async (c: Contact) => { if ((await ask({ title: `Delete ${c.email}?`, text: 'Use this when someone asks you to delete their details. Delete them in your store and in your e-mail service too.', action: 'Delete', danger: true })) !== null) send({ method: 'DELETE', path: `/customers/${c.id}`, say: 'Deleted', then: close }); };
    return (
        <Card title={c ? `Change ${c.name ?? c.email}` : 'Add a customer'}>
            <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ method: c ? 'PUT' : 'POST', path: c ? `/customers/${c.id}` : '/customers', body: { ...v, name: v.name || null, country: v.country || null, orders: Number(v.orders) }, say: 'Saved', then: close }))}>
                <Grid min={220}>
                    <Field label="E-mail" type="email" {...f.at('email')} required autoFocus />
                    <Field label="Name" {...f.at('name')} />
                    <Field label="Country" {...f.at('country')} hint="Write it like in your list, for example DE or Germany" />
                    <Field label="Orders" type="number" min={0} {...f.at('orders')} />
                </Grid>
                {c?.status === 'unsubscribed' ? <Note tone="bad">This person said no to e-mails, so they get none.</Note>
                    : <Check label="They agreed to get e-mails" hint={c?.status === 'subscribed' ? 'Without the tick they count as having said no. That cannot be changed back here.' : 'Only tick this when you can prove it, for example from a form they filled in.'} {...f.at('agreed')} />}
                <Row between>
                    <Row><Button submit kind="main" busy={busy}>Save</Button><Button onClick={close}>Cancel</Button></Row>
                    {c && <Row>{c.status !== 'unsubscribed' && <Button disabled={busy} onClick={() => void no(c)}>They said no to e-mails</Button>}<Button kind="danger" disabled={busy} onClick={() => void remove(c)}>Delete</Button></Row>}
                </Row>
            </form>
        </Card>
    );
}

function Import({ close }: { close: () => void }) {
    const { send, busy, errors } = useSend<Result>();
    const [file, setFile] = useState<File | null>(null);
    const [allowed, setAllowed] = useState(false);
    const [r, setResult] = useState<Result | null>(null);
    const go = () => {
        if (!file) return toast('Choose a file first.', 'bad');
        const body = new FormData();
        body.append('file', file);
        if (allowed) body.append('allowed', '1');
        send({ path: '/customers/import', body, then: setResult });
    };
    return (
        <Card title="Import a file" action={<Button onClick={close}>Close</Button>}>
            {r ? (
                <>
                    <Note tone={r.saved ? 'ok' : 'wait'}>{many(r.saved, 'customer')} saved. {number(r.subscribed)} agreed to e-mails.{r.skipped > 0 && ` ${many(r.skipped, 'row')} left out, because the e-mail address was not valid.`}</Note>
                    {!r.has_consent && <Note tone="wait">The file has no column that says who agreed to e-mails, so nobody new can get them. Add a column named <b>consent</b> with yes or no and import it again.</Note>}
                </>
            ) : (
                <>
                    <Files label="CSV or Excel file" accept=".csv,.xlsx" onFile={setFile} error={errors.file} hint="A customer export from Shopify works as it is. Needed column: email. Optional: name, country, consent (yes or no), orders. Up to 20,000 rows." />
                    <Button href={download('/customers/template')}>Download the template</Button>
                    <Check label="I may store these details" hint="They are my own customers, and the consent column is true." value={allowed} onValue={setAllowed} error={errors.allowed} />
                    <Button kind="main" busy={busy} onClick={go}>Import</Button>
                </>
            )}
        </Card>
    );
}

function SendTo({ d, group }: { d: Data; group: { country?: string; orders?: string } }) {
    const { send, busy } = useSend<{ message: string }>();
    const [picked, setPicked] = useState('');
    const list = d.audiences.find((a) => a.id === picked) ?? d.audiences[0];
    if (!list) return <Card title="Add to your e-mail audience"><p>Connect Mailchimp or Klaviyo to send e-mails to customers who agreed.</p><Button to="/connect">Open your connections</Button></Card>;
    const who = [group.country && `country ${group.country}`, group.orders && ORDERS.find(([k]) => k === group.orders)?.[1].toLowerCase()].filter(Boolean).join(', ');
    const go = async () => {
        const ok = await ask({ title: `Add customers to ${list.name}?`, text: `${who ? `Only this group: ${who}. ` : ''}Everyone${who ? ' in it' : ''} who agreed and is not in the audience yet is added. People who unsubscribed there stay unsubscribed. No e-mail is sent now.`, action: 'Add them' });
        if (ok !== null) send({ path: '/customers/send', body: { account_id: list.account_id, audience: list.id, confirmed: true, country: group.country || null, orders: group.orders || null }, then: (r) => toast(r.message) });
    };
    return (
        <Card title="Add to your e-mail audience">
            <Select label="Audience" value={list.id} onValue={setPicked} options={d.audiences.map((a) => [a.id, `${PROVIDERS[a.provider]}: ${a.name}`])} />
            <Mut small>{who ? `Only the group you chose in the list: ${who}. Use a separate audience for it.` : 'Choose a country or orders in the list to send only one group.'}</Mut>
            <Button kind="main" busy={busy} disabled={!d.counts.subscribed} onClick={() => void go()}>Add customers who agreed</Button>
        </Card>
    );
}
