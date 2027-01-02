import { useState } from 'react';
import { useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { useForm } from '../lib/form';
import { when } from '../lib/format';
import { Area, Button, Card, Field, Grid, Mut, Note, Rich, Row, Select, Steps } from '../lib/ui';
import { useMe } from './me';
import { Status } from './shared';

export type Box = { id: number; name: string; status: string; last_error: string | null; synced_at: string | null; selected: Record<string, unknown> | null };
type Known = { name: string; smtp: string; imap: string; port: string; help: string; link?: string };

/** Names of servers that are the same for everybody. Everything can be changed in the form. */
const KNOWN: Record<string, Known> = {
    gmail: { name: 'Gmail or Google Workspace', smtp: 'smtp.gmail.com', imap: 'imap.gmail.com', port: '465', help: 'Turn on **2-Step Verification** in your Google account. Then make an **app password** and copy its 16 letters.', link: 'https://myaccount.google.com/apppasswords' },
    zohoin: { name: 'Zoho Mail, India', smtp: 'smtppro.zoho.in', imap: 'imappro.zoho.in', port: '465', help: 'Turn on **IMAP** in the settings of Zoho Mail under **Mail Accounts**. With two-step sign-in, make an app password in your Zoho account under **Security**. A free address that ends in zohomail.in uses smtp.zoho.in and imap.zoho.in.' },
    zoho: { name: 'Zoho Mail, other countries', smtp: 'smtppro.zoho.com', imap: 'imappro.zoho.com', port: '465', help: 'Turn on **IMAP** in the settings of Zoho Mail under **Mail Accounts**. With two-step sign-in, make an app password in your Zoho account under **Security**.' },
    hostinger: { name: 'Hostinger', smtp: 'smtp.hostinger.com', imap: 'imap.hostinger.com', port: '465', help: 'Use the address and the password of the mailbox, not of your Hostinger account.' },
    yahoo: { name: 'Yahoo', smtp: 'smtp.mail.yahoo.com', imap: 'imap.mail.yahoo.com', port: '465', help: 'Open the security page of your Yahoo account and make an **app password**.' },
    other: { name: 'Another service', smtp: '', imap: '', port: '465', help: 'Look for “IMAP and SMTP” in the help of your e-mail service. You need the names of both servers and a password.' },
};

export function MailboxForm({ box, allowed }: { box?: Box; allowed: boolean }) {
    const { workspace } = useMe();
    const { send, busy, errors } = useSend();
    const old = box?.selected ?? {};
    const [kind, setKind] = useState(old.imap ? Object.keys(KNOWN).find((k) => KNOWN[k].imap === old.imap) ?? 'other' : 'gmail');
    const f = useForm({ address: box?.name ?? '', user: '', password: '', smtp: String(old.smtp ?? KNOWN.gmail.smtp), imap: String(old.imap ?? KNOWN.gmail.imap), port: String(old.port ?? 465), name: String(old.name ?? workspace.name), signature: String(old.signature ?? ''), a_day: String(old.a_day ?? 20) }, errors);
    const done = box?.status === 'connected';
    const choose = (k: string) => { setKind(k); f.set('smtp', KNOWN[k].smtp); f.set('imap', KNOWN[k].imap); f.set('port', KNOWN[k].port); };
    const state = done ? 'done' : 'todo';
    return (
        <Steps steps={[
            { title: 'Choose your e-mail service', state: done ? 'done' : 'now', body: <><div className="max-w-sm"><Select label="Service" value={kind} onValue={choose} options={Object.entries(KNOWN).map(([k, x]): [string, string] => [k, x.name])} /></div><p><Rich>{KNOWN[kind].help}</Rich></p>{KNOWN[kind].link && <Button href={KNOWN[kind].link}>Open the page for app passwords</Button>}<Note tone="wait">Outlook.com and Microsoft 365 usually refuse this kind of sign-in. Use another mailbox, or go on sending by hand.</Note></> },
            {
                title: done ? 'Connect again, or another mailbox' : 'Enter your mailbox', state,
                body: (
                    <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ path: '/mailbox', body: { ...v, user: v.user || v.address, port: Number(v.port), a_day: Number(v.a_day) }, say: 'Your mailbox is connected', then: () => f.set('password', '') }))}>
                        <Grid min={220}>
                            <Field label="E-mail address" type="email" {...f.at('address')} autoComplete="off" required />
                            <Field label="Password or app password" type="password" {...f.at('password')} autoComplete="new-password" hint="Stored encrypted" required />
                            <Field label="User name (only if it is not the address)" {...f.at('user')} autoComplete="off" />
                        </Grid>
                        <Grid min={220}>
                            <Field label="Server for sending (SMTP)" {...f.at('smtp')} required />
                            <Select label="Port for sending" {...f.at('port')} options={[['465', '465, most common'], ['587', '587']]} />
                            <Field label="Server for incoming e-mail (IMAP)" {...f.at('imap')} required />
                        </Grid>
                        <Look f={f} />
                        <Button submit kind={done ? 'plain' : 'main'} busy={busy} disabled={!allowed}>Test and connect</Button>
                        <Mut small>We sign in for sending and for reading. Nothing is sent during the test.</Mut>
                    </form>
                ),
            },
            { title: 'Write to a company', state, body: <><p>Open a company with an e-mail address and let the agent write a message. After your approval it goes out from your mailbox.</p><Button to="/leads">Open the Lead Finder</Button></> },
        ]} />
    );
}

const Look = ({ f }: { f: { at: (key: any) => any } }) => (
    <>
        <Grid min={220}>
            <Field label="Your name in the e-mail" {...f.at('name')} hint="For example: Asha from Jaipur Linen" required />
            <Field label="Messages a day, at most" type="number" min={1} max={50} {...f.at('a_day')} hint="A new mailbox should start with 20 or fewer" required />
        </Grid>
        <Area label="Signature" rows={4} {...f.at('signature')} placeholder={'Asha Mehta\nJaipur Linen, 12 Market Road, Jaipur 302001, India\n+91 98765 43210'} hint="It stands below every message. Many countries want your name, your company and its postal address there." required />
    </>
);

/** The connected mailbox, on its settings page. */
export function MailboxCard({ c, edit }: { c: Box; edit: boolean }) {
    const { send, busy, errors } = useSend();
    const old = c.selected ?? {};
    const f = useForm({ name: String(old.name ?? ''), signature: String(old.signature ?? ''), a_day: String(old.a_day ?? 20) }, errors);
    const remove = async () => { if ((await ask({ title: `Disconnect ${c.name}?`, text: 'No more messages go out from it and answers are not found any more. Messages that wait become tasks for you.', action: 'Disconnect', danger: true })) !== null) send({ method: 'DELETE', path: `/connect/channels/${c.id}`, say: 'Disconnected' }); };
    return (
        <Card title={c.name} action={<Status of={c.status} />}>
            {c.last_error && <Note tone="bad">{c.last_error}</Note>}
            {edit && (
                <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ method: 'PUT', path: '/mailbox', body: { ...v, a_day: Number(v.a_day) }, say: 'Saved' }))}>
                    <Look f={f} />
                    <Row>
                        <Button submit kind="main" busy={busy}>Save</Button>
                        {c.status === 'connected' && <Button busy={busy} onClick={() => send({ path: '/mailbox/read', say: 'Looking for answers now' })}>Look for answers now</Button>}
                        <Button kind="danger" disabled={busy} onClick={() => void remove()}>Disconnect</Button>
                    </Row>
                </form>
            )}
            <Mut small>Looked for answers {when(c.synced_at) || 'never yet'}. This happens every 15 minutes, after the first message went out.</Mut>
        </Card>
    );
}
