import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { download, search, useGet, useSend } from '../lib/api';
import { ask, toast } from '../lib/feedback';
import { day, many, number } from '../lib/format';
import { Bar, Button, Card, Check, Field, Files, Grid, How, Load, Mut, Note, Page, Pager, Pill, Row, Select, Split, Table, type Paged, type Tone } from '../lib/ui';
import { useMe } from './me';

type Contact = { id: number; email: string; name: string | null; country: string | null; status: string; orders: number; sent_at: string | null };
type Data = { page: Paged<Contact>; counts: { total: number; subscribed: number; unsubscribed: number; repeat_buyers: number }; countries: { country: string; n: number }[]; audiences: { account_id: number; id: string; name: string }[] };
type Result = { saved: number; subscribed: number; skipped: number; has_consent: boolean };
const STATE: Record<string, [string, Tone]> = { subscribed: ['Agreed to e-mails', 'ok'], no_consent: ['Did not agree', 'off'], unsubscribed: ['Said no', 'bad'] };

export function Customers() {
    const { can } = useMe();
    const edit = can('stores.manage');
    const [params, setParams] = useSearchParams();
    const f = Object.fromEntries(params) as Record<string, string>;
    const [words, setWords] = useState(f.search ?? '');
    const [importing, setImporting] = useState(false);
    const { send, busy } = useSend();
    const q = useGet<Data>(`/customers${search(f)}`);
    const set = (key: string, v: string) => setParams(Object.fromEntries(Object.entries({ ...f, page: '', [key]: v }).filter(([, x]) => x)), { replace: true });
    const no = async (c: Contact) => { if ((await ask({ title: `${c.email} does not want e-mails?`, text: 'We never send this person to Mailchimp again, also when a new file says otherwise. If they are already in Mailchimp, unsubscribe them there too.', action: 'Mark as no', danger: true })) !== null) send({ path: `/customers/${c.id}/unsubscribe`, say: 'Saved' }); };
    const remove = async (c: Contact) => { if ((await ask({ title: `Delete ${c.email}?`, text: 'Use this when someone asks you to delete their details. Delete them in your store and in Mailchimp too.', action: 'Delete', danger: true })) !== null) send({ method: 'DELETE', path: `/customers/${c.id}`, say: 'Deleted' }); };
    return (
        <Page title="Customers" lead="People who bought from you, and who agreed to get your e-mails." actions={edit && <Button kind="main" onClick={() => setImporting(!importing)}>Import a file</Button>}>
            <How steps={['In Shopify open **Customers > Export** and choose a CSV file. Other shops work too, with our template.', 'Import the file here. Only people your file marks as having agreed can get e-mails.', 'Choose a Mailchimp audience and add them. Then write e-mails in the Marketing Studio.']} />
            {importing && <Import close={() => setImporting(false)} />}
            <Load q={q}>
                {(d) => (
                    <Split side={
                        <>
                            <Card title="At a glance">
                                <Bar label="Agreed to e-mails" value={d.counts.subscribed} max={d.counts.total} />
                                <Bar label="Bought more than once" value={d.counts.repeat_buyers} max={d.counts.total} />
                                {d.countries.length > 0 && <><b>Where they live</b>{d.countries.map((c) => <Bar key={c.country} label={c.country} value={c.n} max={d.counts.total} text={number(c.n)} />)}</>}
                            </Card>
                            {edit && <SendTo d={d} />}
                            <Card title="Privacy"><Mut>Customer details are never sent to an AI. Owners and admins can import, send and delete them.</Mut></Card>
                        </>
                    }>
                        <Card>
                            <form onSubmit={(e) => { e.preventDefault(); set('search', words); }}>
                                <Grid min={200}>
                                    <Field label="Search" value={words} onValue={setWords} placeholder="Name or e-mail, then Enter" />
                                    <Select label="E-mails" value={f.status} onValue={(v) => set('status', v)} options={[['', 'All'], ...Object.entries(STATE).map(([k, [t]]): [string, string] => [k, t])]} />
                                </Grid>
                            </form>
                            <Table head={['Customer', 'Country', 'Orders', 'E-mails', '']} empty={d.counts.total ? 'Nobody matches. Change the filters.' : 'No customers yet. Import a file from your store.'} rows={d.page.data.map((c) => [
                                <>{c.name ?? c.email}{c.name && <span className="text-mut block text-sm font-normal [overflow-wrap:anywhere] md:min-w-52">{c.email}</span>}</>, c.country ?? '', number(c.orders),
                                <><Pill tone={STATE[c.status][1]}>{STATE[c.status][0]}</Pill>{c.sent_at && <span className="text-mut block text-sm">In Mailchimp since {day(c.sent_at)}</span>}</>,
                                edit && <Row>{c.status !== 'unsubscribed' && <Button disabled={busy} onClick={() => void no(c)} label={`${c.email} said no`}>Said no</Button>}<Button kind="danger" disabled={busy} onClick={() => void remove(c)} label={`Delete ${c.email}`}>Delete</Button></Row>,
                            ])} />
                            <Pager page={d.page} go={(n) => setParams({ ...f, page: String(n) })} />
                        </Card>
                    </Split>
                )}
            </Load>
        </Page>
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
                    <Files label="CSV file" onFile={setFile} error={errors.file} hint="A customer export from Shopify works as it is. Needed column: email. Optional: name, country, consent (yes or no), orders. Up to 20,000 rows." />
                    <Button href={download('/customers/template')}>Download the template</Button>
                    <Check label="I may store these details" hint="They are my own customers, and the consent column is true." value={allowed} onValue={setAllowed} error={errors.allowed} />
                    <Button kind="main" busy={busy} onClick={go}>Import</Button>
                </>
            )}
        </Card>
    );
}

function SendTo({ d }: { d: Data }) {
    const { send, busy } = useSend<{ message: string }>();
    const [picked, setPicked] = useState('');
    const list = d.audiences.find((a) => a.id === picked) ?? d.audiences[0];
    if (!list) return <Card title="Send to Mailchimp"><p>Connect Mailchimp to send e-mails to customers who agreed.</p><Button to="/connect/mailchimp">Connect Mailchimp</Button></Card>;
    const go = async () => {
        const ok = await ask({ title: `Add customers to ${list.name}?`, text: 'Everyone who agreed and is not in it yet is added. People who unsubscribed in Mailchimp stay unsubscribed. No e-mail is sent now.', action: 'Add them' });
        if (ok !== null) send({ path: '/customers/send', body: { account_id: list.account_id, audience: list.id, confirmed: true }, then: (r) => toast(r.message) });
    };
    return (
        <Card title="Send to Mailchimp">
            <Select label="Audience" value={list.id} onValue={setPicked} options={d.audiences.map((a) => [a.id, a.name])} />
            <Button kind="main" busy={busy} disabled={!d.counts.subscribed} onClick={() => void go()}>Add customers who agreed</Button>
        </Card>
    );
}
