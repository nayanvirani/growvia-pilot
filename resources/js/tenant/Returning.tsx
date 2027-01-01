import { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { useGet, useSend } from '../lib/api';
import { many, money, number, when } from '../lib/format';
import { Bullets, Button, Card, Field, How, Load, Mut, Note, Out, Page, Pill, Row, Split, Table, Tile, Grid } from '../lib/ui';
import { useMe } from './me';
import { AreaTabs, Status } from './shared';

type Mail = { id: number; kind: string; automatic: boolean; title: string; url: string | null; sent_at: string; got: number; none: number; orders: number; got_share: number | null; none_share: number | null };
type Group = { key: string; name: string; about: string; customers: number; agreed: number };
type Month = { month: string; customers: number; d30: number | null; d60: number | null; d90: number | null };
type Shop = { id: number; name: string; platform: string; knows: 'yes' | 'allow' | 'provider' | 'never' };
type Data = { buyers: number; needed: number; unknown: number; again: number | null; worth: { amount: number; currency: string; customers: number } | null; months: Month[]; contacts: { all: number; agreed: number }; groups: Group[]; mails: Mail[]; shops: Shop[]; reading: boolean };

const percent = (n: number | null) => (n === null ? '' : `${number(n)}%`);
const month = (v: string) => new Intl.DateTimeFormat('en-GB', { month: 'long', year: 'numeric' }).format(new Date(`${v}-15`));

export function Returning() {
    const { can } = useMe();
    const go = useNavigate();
    const q = useGet<Data>('/returning', (d) => (d?.reading ? 5000 : false));
    const { send, busy, now } = useSend<{ id: number }>();
    const [picked, setPicked] = useState('');
    return (
        <Page title="Who comes back?" lead="Groups of customers, from your own orders. You never write to somebody who did not agree.">
            <AreaTabs area="customers" open="/customers/returning" />
            <Load q={q}>
                {(d) => (
                    <>
                        {d.reading && <Note>Your orders are being read. The figures grow while you wait.</Note>}
                        {!d.buyers ? <Nobody d={d} /> : (
                            <>
                                <Grid min={210}>
                                    <Tile name="Buy again" value={d.again === null ? 'Not yet known' : percent(d.again)} text={d.again === null ? `Needs ${d.needed} customers whose first order is 90 days old` : 'of customers within 90 days'} />
                                    <Tile name="A customer is worth" value={d.worth ? money(Math.round(d.worth.amount), d.worth.currency) : 'Not yet known'} text={d.worth ? `in 12 months, estimated from ${many(d.worth.customers, 'customer')}` : `Needs ${d.needed} customers with a full year of orders`} />
                                    <Tile name="May get e-mails" value={`${number(d.contacts.agreed)} of ${number(d.contacts.all)}`} text="in your customer list agreed" />
                                </Grid>
                                <Split side={
                                    <>
                                        <Card title="Who gets the e-mail"><Bullets items={['Only people in your customer list who agreed.', 'Nobody gets more e-mails in a week than you allow.', 'Nobody gets the same e-mail twice.', 'Names and addresses never go to an AI.']} /><Link className="link" to="/customers">Open your customer list</Link></Card>
                                        <Shops d={d} />
                                    </>
                                }>
                                    <Card title="Your groups">
                                        <Table head={['Group', 'Customers', 'Agreed to e-mail', '']} keys={d.groups.map((g) => g.key)} rows={d.groups.map((g) => [
                                            <>{g.name}<span className="text-mut block text-sm font-normal md:min-w-52">{g.about}</span></>, number(g.customers), number(g.agreed),
                                            <Button kind={g.agreed ? 'main' : 'plain'} disabled={!g.agreed || busy} busy={now === '/returning/prepare' && picked === g.key} onClick={() => { setPicked(g.key); send({ path: '/returning/prepare', body: { group: g.key }, then: (r) => go(`/studio/${r.id}`) }); }} label={`Prepare an e-mail for: ${g.name}`}>Prepare</Button>,
                                        ])} />
                                        <Mut small>“Prepare” writes an e-mail for the group and uses 1 AI credit. It goes out after approval. Somebody can be in two groups.</Mut>
                                    </Card>
                                    <Helps mails={d.mails} />
                                    <Card title="Month of the first order">
                                        <Table head={['First order', 'Customers', 'Back in 30 days', 'In 60 days', 'In 90 days']} keys={d.months.map((m) => m.month)} rows={d.months.map((m) => [month(m.month), number(m.customers), percent(m.d30), percent(m.d60), percent(m.d90)])} />
                                        <Mut small>Empty means that the time is not over yet, or that fewer than 5 customers started in that month. Somebody who ordered before your oldest loaded order counts as new here.</Mut>
                                    </Card>
                                </Split>
                            </>
                        )}
                        {!d.buyers && can('stores.manage') && d.shops.some((s) => s.knows === 'yes') && <Again d={d} />}
                    </>
                )}
            </Load>
        </Page>
    );
}

function Helps({ mails }: { mails: Mail[] }) {
    return (
        <Card title="Does it help?">
            <p>In larger groups, one in ten gets no e-mail. So you see whether the others really buy more.</p>
            <Table head={['E-mail', 'Got it', 'Ordered since', 'Without e-mail']} empty="No e-mail was sent to a group yet." keys={mails.map((m) => m.id)} rows={mails.map((m) => [
                <>{m.url ? <Out to={m.url}>{m.title}</Out> : m.title}<span className="text-mut block text-sm font-normal">{m.automatic ? 'Automatic, last' : 'Sent'} {when(m.sent_at)}</span></>,
                number(m.got), m.got_share === null ? many(m.orders, 'person', 'people') : <b>{percent(m.got_share)}</b>, m.none_share === null ? <span className="text-mut">{m.none ? 'Too few to compare' : 'Nobody was left out'}</span> : percent(m.none_share),
            ])} />
            {mails.some((m) => m.got_share !== null) && <Mut small>A small difference can be chance. Look at it again after the next e-mail.</Mut>}
        </Card>
    );
}

const KNOWS: Record<Shop['knows'], [string, 'ok' | 'wait' | 'off']> = { yes: ['Works', 'ok'], allow: ['Connect again', 'wait'], provider: ['Not available yet', 'off'], never: ['Not possible', 'off'] };

function Shops({ d }: { d: Data }) {
    const { can } = useMe();
    return (
        <Card title="What your shops tell">
            {d.shops.length ? <ul className="flex flex-col gap-2">{d.shops.map((s) => <li key={s.id} className="flex flex-wrap items-center justify-between gap-2"><span>{s.name}</span><Pill tone={KNOWS[s.knows][1]}>{KNOWS[s.knows][0]}</Pill></li>)}</ul> : <Mut>No shop is connected.</Mut>}
            {d.shops.some((s) => s.knows === 'allow') && <Mut small>Connect Shopify again and allow access to customers. Mention it in your privacy page.</Mut>}
            {d.unknown > 0 && <Mut small>{many(d.unknown, 'order')} without a known buyer {d.unknown === 1 ? 'is' : 'are'} left out.</Mut>}
            {d.unknown > 0 && can('stores.manage') && d.shops.some((s) => s.knows === 'yes') && <ReadAgain reading={d.reading} />}
        </Card>
    );
}

function ReadAgain({ reading }: { reading: boolean }) {
    const { send, busy } = useSend();
    return <div><Button busy={busy} disabled={reading} onClick={() => send({ path: '/returning/orders', say: 'Your orders are being read' })}>Read older orders again</Button></div>;
}

function Again({ d }: { d: Data }) {
    return d.unknown ? <Card title="You have older orders"><p>{many(d.unknown, 'order')} came in before the app could recognise buyers. Read them once more, and the groups appear.</p><ReadAgain reading={d.reading} /></Card> : null;
}

function Nobody({ d }: { d: Data }) {
    return (
        <Card title="Nothing to show yet">
            <p>This page needs orders that say who bought. Only a fingerprint of the e-mail address is kept on the order, never the address.</p>
            <Table head={['Shop', 'What is needed']} rows={[
                ['WooCommerce', 'Nothing more. It works as soon as your shop is connected.'],
                ['Shopify', d.shops.some((s) => s.knows === 'provider') || !d.shops.some((s) => s.platform === 'shopify') ? 'Shopify must approve the app for customer data. Your provider asks for it. Then connect your shop again.' : 'Connect your shop again and allow access to customers.'],
                ['Etsy, Alibaba.com and files', 'They do not tell who bought, so this is not possible.'],
            ]} />
            <Row><Button to="/connect" kind="main">Open your connections</Button></Row>
        </Card>
    );
}

/* ---------- automatic e-mails ---------- */
type Auto = { kind: string; name: string; when: string; min: number; max: number; days: number; active: boolean; problem: string | null; text: { id: number; title: string; status: string } | null };
type AutoData = { sender: boolean; kinds: Auto[] };

export function AutoMails() {
    const q = useGet<AutoData>('/auto-mails');
    return (
        <Page title="Automatic e-mails" lead="Five e-mails that go out by themselves at the right moment.">
            <AreaTabs area="customers" open="/customers/automatic" />
            <How steps={['Press **Write it**. The agent writes the e-mail for your shop.', 'Read and approve the text.', 'Switch it on here. From then on it goes out by itself, once an hour.']} />
            <Load q={q}>
                {(d) => (
                    <Split side={
                        <>
                            <Card title="Always"><Bullets items={['Only people who agreed get them.', 'Each person gets each e-mail once in half a year. The basket reminder can come once a month.', 'Your limit of e-mails a week and your quiet hours count here too.', 'One in ten gets none, to see whether it helps.', 'No discount is promised.']} /></Card>
                            <Card title="What it cannot know"><Bullets items={['**Forgotten basket** needs Shopify with access to customers. WooCommerce does not report baskets.', 'People from an imported file get no welcome, because they are not new.'].map((x) => <span key={x}>{x.replaceAll('**', '')}</span>)} /></Card>
                        </>
                    }>
                        {!d.sender && <Note tone="wait">Connect Mailchimp or Klaviyo and choose an audience. You can already prepare the texts. <Link className="font-bold underline" to="/connect">Open your connections</Link></Note>}
                        {d.kinds.map((k) => <One key={`${k.kind}-${k.active}-${k.days}`} k={k} sender={d.sender} />)}
                    </Split>
                )}
            </Load>
        </Page>
    );
}

function One({ k, sender }: { k: Auto; sender: boolean }) {
    const { can } = useMe();
    const go = useNavigate();
    const { send, busy, errors } = useSend<{ id: number }>();
    const [days, setDays] = useState(String(k.days));
    const timed = k.max > 0;
    const save = (active: boolean) => send({ method: 'PUT', path: `/auto-mails/${k.kind}`, body: { active, days: Number(days) || 0 }, say: active ? (k.active ? 'Saved' : 'Switched on') : 'Switched off' });
    const ready = k.text?.status === 'approved';
    return (
        <Card title={k.name} action={k.active ? <Pill tone="ok">On</Pill> : <Pill>Off</Pill>}>
            <Mut>{k.when}</Mut>
            {k.problem && <Note tone="bad">{k.problem}</Note>}
            {k.text && <Row><Link className="link" to={`/studio/${k.text.id}`}>{k.text.title}</Link><Status of={k.text.status} /></Row>}
            {timed && can('approvals.review') && ready && <div className="max-w-60"><Field label="After how many days?" type="number" min={k.min} max={k.max} value={days} onValue={setDays} error={errors.days} hint={`${k.min} to ${k.max}`} /></div>}
            <Row>
                {!k.text && <Button kind="main" busy={busy} onClick={() => send({ path: `/auto-mails/${k.kind}/write`, then: (r) => go(`/studio/${r.id}`) })} label={`Write it: ${k.name}`}>Write it</Button>}
                {k.text && !ready && <Button kind="main" to={`/studio/${k.text.id}`} label={`Read and approve: ${k.name}`}>Read and approve</Button>}
                {ready && can('approvals.review') && (k.active
                    ? <>{timed && Number(days) !== k.days && <Button kind="main" busy={busy} onClick={() => save(true)}>Save</Button>}<Button busy={busy} onClick={() => save(false)} label={`Switch off: ${k.name}`}>Switch off</Button></>
                    : <Button kind="main" busy={busy} disabled={!sender} onClick={() => save(true)} label={`Switch on: ${k.name}`}>Switch on</Button>)}
                {ready && !can('approvals.review') && !k.active && <Mut small>An owner, admin or approver can switch it on.</Mut>}
            </Row>
            {!k.text && <Mut small>Uses 1 AI credit.</Mut>}
        </Card>
    );
}
