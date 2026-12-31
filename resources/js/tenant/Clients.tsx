import { useState } from 'react';
import { chooseWorkspace, queries, useGet, useSend } from '../lib/api';
import { useForm } from '../lib/form';
import { number } from '../lib/format';
import { Bar, Button, Card, Field, Grid, How, Load, Mut, Note, Pill, Row, Table } from '../lib/ui';
import { useMe } from './me';
import { SettingsFrame } from './Settings';

type Client = { id: number; name: string; status: string; users_count: number; mine: boolean; onboarded: boolean; products: number; pending: number; credits: number; credit_limit: number | null };
type Data = { clients: Client[]; limit: number; white_label: boolean; branding: { name: string | null; logo_url: string | null; support_email: string | null } };

const open = (id: number, path = '/') => { chooseWorkspace(id); void queries.resetQueries(); location.assign(path); };

export function Clients() {
    const { workspace } = useMe();
    const owner = workspace.role === 'owner';
    const q = useGet<Data>('/clients');
    const { send, busy, errors } = useSend();
    const [adding, setAdding] = useState(false);
    const [limiting, setLimiting] = useState<Client | null>(null);
    const f = useForm({ name: '' }, errors);
    return (
        <SettingsFrame lead="One workspace for each client. They share your plan and are kept apart from each other." actions={owner && !!q.data?.limit && <Button kind="main" onClick={() => setAdding(!adding)}>Add a client</Button>}>
            <How steps={['Add a workspace for a client. Every owner of your agency can open it.', 'The AI agent sets it up, just as it did yours.', 'Invite people of the client under **Settings > Team** in that workspace. They see only that workspace.']} />
            <Load q={q}>
                {(d) => (
                    <>
                        {!d.limit && !d.clients.length && <Note>Your plan has no client workspaces. An agency plan includes them. <a className="font-bold underline" href="/settings/plan">See the plans</a></Note>}
                        {adding && (
                            <Card title="Add a client">
                                <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ path: '/clients', body: { name: v.name }, then: (r) => open(r.id, '/start') }))}>
                                    <Field label="Name of the client" {...f.at('name')} required autoFocus />
                                    <Row><Button submit kind="main" busy={busy}>Add and set it up</Button><Button onClick={() => setAdding(false)}>Cancel</Button></Row>
                                </form>
                            </Card>
                        )}
                        {(d.limit > 0 || d.clients.length > 0) && (
                            <Card title="Clients">
                                <Bar label="Client workspaces" value={d.clients.length} max={d.limit} />
                                <Table head={['Client', 'Products', 'Waiting for approval', 'AI credits this month', 'People', '']} empty="No clients yet." keys={d.clients.map((x) => x.id)} rows={d.clients.map((c) => [
                                    <>{c.name} {c.status !== 'active' ? <Pill tone="bad">Suspended</Pill> : !c.onboarded && <Pill>Not set up yet</Pill>}</>, number(c.products), number(c.pending), c.credit_limit === null ? number(c.credits) : `${number(c.credits)} of ${number(c.credit_limit)}`, number(c.users_count),
                                    <Row>{owner && <Button onClick={() => setLimiting(c)} label={`Set limit for ${c.name}`}>Set limit</Button>}{c.mine ? <Button onClick={() => open(c.id)} label={`Open ${c.name}`}>Open</Button> : owner ? <Button disabled={busy} onClick={() => send({ path: `/clients/${c.id}/join`, then: () => open(c.id) })} label={`Join ${c.name}`}>Join and open</Button> : <Mut small>Ask an owner to invite you</Mut>}</Row>,
                                ])} />
                                {limiting && <LimitForm key={limiting.id} c={limiting} done={() => setLimiting(null)} />}
                                <Mut small>To remove a client, open its workspace and delete it under Settings.</Mut>
                            </Card>
                        )}
                        {d.white_label && <Brand key={JSON.stringify(d.branding)} b={d.branding} edit={owner} />}
                    </>
                )}
            </Load>
        </SettingsFrame>
    );
}

function LimitForm({ c, done }: { c: Client; done: () => void }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ credit_limit: c.credit_limit === null ? '' : String(c.credit_limit) }, errors);
    return (
        <form className="border-line flex flex-col gap-3.5 rounded-xl border p-4" onSubmit={f.submit((v) => send({ method: 'PUT', path: `/clients/${c.id}/limit`, body: { credit_limit: v.credit_limit.trim() || null }, say: 'Saved', then: done }))}>
            <Field label={`Most AI credits a month for ${c.name}`} inputMode="numeric" {...f.at('credit_limit')} hint="All clients share your credits. Leave it empty for no limit." autoFocus />
            <Row><Button submit kind="main" busy={busy}>Save</Button><Button onClick={done}>Cancel</Button></Row>
        </form>
    );
}

function Brand({ b, edit }: { b: Data['branding']; edit: boolean }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ name: b.name ?? '', logo_url: b.logo_url ?? '', support_email: b.support_email ?? '' }, errors);
    return (
        <Card title="Your own brand">
            <Mut>Your clients see this name and logo in their workspace, in invitations and in our e-mails to them. The sign-in page and password e-mails keep the platform’s name.</Mut>
            <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ method: 'PUT', path: '/clients/brand', body: { name: v.name || null, logo_url: v.logo_url || null, support_email: v.support_email || null }, say: 'Saved' }))}>
                <fieldset disabled={!edit} className="contents">
                    <Grid min={240}>
                        <Field label="Name" {...f.at('name')} hint="Empty turns your brand off" />
                        <Field label="Address of your logo" type="url" {...f.at('logo_url')} placeholder="https://" hint="A wide picture works best" />
                        <Field label="Support e-mail" type="email" {...f.at('support_email')} hint="Replies to our e-mails go here" />
                    </Grid>
                </fieldset>
                {edit && <Button submit kind="main" busy={busy}>Save</Button>}
            </form>
        </Card>
    );
}
