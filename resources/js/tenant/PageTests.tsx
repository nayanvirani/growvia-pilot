import { useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day, many, money, number, when } from '../lib/format';
import { Bar, Bullets, Button, Card, Check, CopyLine, Field, Grid, How, Load, Mut, Note, Out, Page, Pill, Row, Split, Steps, Table, type Tone } from '../lib/ui';
import { useMe } from './me';
import { AreaTabs, PickProduct } from './shared';

type Verdict = 'early' | 'better' | 'worse' | 'same';
type What = 'title' | 'note';
type Side = { visitors: number; orders: number; buyers: number; sales: number; returned: number };
type Figures = { old: Side; new: Side; currency: string | null; verdict: Verdict; chance: number | null; from: number | null; to: number | null };
type Brief = { id: number; what: What; old: string; new: string; status: 'draft' | 'running' | 'done'; started_at: string | null; ended_at: string | null; kept: 'old' | 'new' | null; product: string; verdict: Verdict | null };
type List = { tests: Brief[]; shops: { id: number; name: string; platform: string }[]; script: string; seen_at: string | null };
type Test = Omit<Brief, 'product' | 'verdict'> & { product: { id: number; title: string; url: string }; needed: number | null; ended_by: 'person' | 'worse' | 'time' | null; missed_at: string | null; figures: Figures | null; visitors: number; days_left: number | null; longest: number; installed: boolean; preview: string };

const WHAT: Record<What, string> = { title: 'New title', note: 'Line below the title' };

function state(t: { status: Brief['status']; kept: Brief['kept'] }): [string, Tone] {
    if (t.status === 'draft') return ['Not started', 'off'];
    if (t.status === 'running') return ['Running', 'info'];
    return t.kept === 'new' ? ['New page kept', 'ok'] : t.kept === 'old' ? ['Old page kept', 'off'] : ['Please decide', 'wait'];
}

export function PageTests() {
    const { can } = useMe();
    const q = useGet<List>('/split-tests');
    return (
        <Page title="Page tests" lead="Half of your visitors see the old product page, half see a new one. Their orders decide." actions={can('content.write') && !!q.data?.shops.length && <Button kind="main" to="/campaigns/page-tests/new">New test</Button>}>
            <AreaTabs area="campaigns" open="/campaigns/page-tests" />
            <How steps={['Add a small script to your shop. You do this once.', 'Write a new title for a product, or a short line below it.', 'Start the test. Every visitor always sees the same page.', 'When enough people took part, keep the page that sells more.']} />
            <Load q={q}>
                {(d) => (!d.shops.length ? (
                    <Card title="Connect your shop first"><p>This works with Shopify and WooCommerce. Other shops do not let an app change what visitors see.</p><Row><Button kind="main" to="/connect">Open your connections</Button></Row></Card>
                ) : (
                    <>
                        {!d.seen_at && <Install d={d} again={() => void q.refetch()} />}
                        <Card title="Your tests">
                            <Table head={['Product', 'What is new', 'State', '']} empty="No test yet." keys={d.tests.map((t) => t.id)} rows={d.tests.map((t) => {
                                const [name, tone] = state(t);
                                return [t.product, <><span className="text-mut block text-sm">{WHAT[t.what]}</span>{t.new}</>, <><Pill tone={tone}>{name}</Pill>{t.started_at && <span className="text-mut block text-sm">{day(t.started_at)}{t.ended_at && ` to ${day(t.ended_at)}`}</span>}</>, <Button to={`/campaigns/page-tests/${t.id}`} label={`Open the test of ${t.product}`}>Open</Button>];
                            })} />
                        </Card>
                        {d.seen_at && <Mut small>The script was last seen in your shop {when(d.seen_at)}. To stop all tests at once, remove it from your theme.</Mut>}
                    </>
                ))}
            </Load>
        </Page>
    );
}

function Install({ d, again }: { d: List; again: () => void }) {
    const line = `<script src="${d.script}" defer></script>`;
    const shopify = d.shops.some((s) => s.platform === 'shopify');
    const woo = d.shops.some((s) => s.platform === 'woocommerce');
    return (
        <Card title="One step in your shop">
            <p>Add this line to your theme. Without a running test it does nothing and saves nothing.</p>
            <CopyLine label="Line for your theme" value={line} />
            <Grid min={280}>
                {shopify && <div className="flex flex-col gap-2"><b>Shopify</b><Steps steps={[
                    { title: 'Copy your theme', body: 'Open Online Store > Themes. Press the three dots, then Duplicate. That is your way back.' },
                    { title: 'Open the code', body: 'Press the three dots again, then Edit code. Open layout/theme.liquid.' },
                    { title: 'Paste the line', body: 'Put it just before </head>, then press Save.' },
                ]} /></div>}
                {woo && <div className="flex flex-col gap-2"><b>WooCommerce</b><Steps steps={[
                    { title: 'Open a header plugin', body: 'Use a plugin that adds code to the header, such as WPCode. Do not change theme files: an update removes the line.' },
                    { title: 'Paste the line', body: 'Put it in the Header box, then save.' },
                    { title: 'Empty the cache', body: 'If you use a cache plugin, empty it once.' },
                ]} /></div>}
            </Grid>
            <p>Then open a product page in your shop, come back here and press the button.</p>
            <Row><Button kind="main" onClick={again}>Check the script</Button></Row>
            <Note>The script saves a random number in the browser. In some countries you must ask visitors first. It respects the banners of Shopify and of WordPress plugins with the WP Consent API. Who says no sees the old page and is not counted.</Note>
        </Card>
    );
}

export function NewPageTest() {
    const [params] = useSearchParams();
    const [product, setProduct] = useState<number | null>(Number(params.get('product')) || null);
    return (
        <Page title="New page test" lead="Change one thing only. Then you know what helped." back={['Page tests', '/campaigns/page-tests']}>
            {product ? <Write id={product} other={() => setProduct(null)} /> : <Card title="Choose a product"><PickProduct pick={(p) => setProduct(p.id)} busy={false} action="Choose" /><Mut small>Choose one with many visitors. Otherwise the test takes very long.</Mut></Card>}
        </Page>
    );
}

function Write({ id, other }: { id: number; other: () => void }) {
    const q = useGet<{ id: number; title: string; idea: string | null }>(`/split-tests/product/${id}`);
    return <Load q={q}>{(p) => <Form p={p} other={other} />}</Load>;
}

function Form({ p, other }: { p: { id: number; title: string; idea: string | null }; other: () => void }) {
    const go = useNavigate();
    const { send, busy, errors } = useSend<{ id: number }>();
    const f = useForm({ what: 'title', new: p.idea ?? p.title }, errors);
    const title = f.values.what === 'title';
    return (
        <Split side={<Card title="Ideas that often help"><Bullets items={['Size or amount in the title', 'The material', 'Delivery time in the line below', 'How to send it back']} /><Mut small>Write only what is true. Customers will rely on it.</Mut></Card>}>
            <Card title={p.title} action={<Button onClick={other}>Other product</Button>}>
                <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ path: '/split-tests', body: { product_id: p.id, ...v }, then: (r) => go(`/campaigns/page-tests/${r.id}`) }))}>
                    <fieldset className="flex flex-col gap-2"><legend className="mb-1 font-semibold">What is new?</legend>
                        <Check radio name="what" label="The title" value={title} onValue={() => f.setValues({ what: 'title', new: p.idea ?? p.title })} />
                        <Check radio name="what" label="A short line below the title" value={!title} onValue={() => f.setValues({ what: 'note', new: '' })} />
                    </fieldset>
                    <Field label={title ? 'New title' : 'The line'} {...f.at('new')} required hint={title ? (p.idea ? 'This is the newest title the agent wrote. You can change it.' : 'For example with the size') : 'For example: Delivered in 3 to 5 days'} />
                    <Row><Button submit kind="main" busy={busy}>Save and look at it</Button><Mut small>Nothing changes in your shop yet.</Mut></Row>
                </form>
            </Card>
        </Split>
    );
}

const SAYS: Record<Verdict, [string, string]> = {
    early: ['Too early to decide', 'A difference can still be chance. Please wait, even if it looks good.'],
    better: ['The new page sells more', 'Enough people took part, and the difference is unlikely to be chance.'],
    worse: ['The old page sells more', 'Enough people took part, and the difference is unlikely to be chance.'],
    same: ['No clear difference', 'Enough people took part. If there is a difference, it is small. Keep the page you like better.'],
};

export function PageTest() {
    const { id } = useParams();
    const go = useNavigate();
    const { can } = useMe();
    const q = useGet<Test>(`/split-tests/${id}`);
    const { send, busy } = useSend();
    const decide = can('approvals.review');
    const end = async (t: Test, keep: 'old' | 'new') => {
        const early = t.status === 'running' && t.figures?.verdict === 'early' ? ' It is still too early to know which page is better.' : '';
        const text = keep === 'old' ? 'Everybody sees the old page again.' : t.what === 'title' ? 'The new title is written into your shop. You can undo it under Approvals.' : 'You get a task to add the line to your product page yourself.';
        if ((await ask({ title: keep === 'new' ? 'Keep the new page?' : 'Keep the old page?', text: text + early, action: keep === 'new' ? 'Keep the new page' : 'Keep the old page' })) !== null) send({ path: `/split-tests/${t.id}/end`, body: { keep }, say: 'Saved. The AI learns from the result.' });
    };
    return (
        <Load q={q}>
            {(t) => {
                const f = t.figures;
                const open = t.status === 'running' || (t.status === 'done' && !t.kept);
                const [name, tone] = state(t);
                return (
                    <Page title={t.product.title} lead={`${WHAT[t.what]}: ${t.new}`} back={['Page tests', '/campaigns/page-tests']} actions={<Pill tone={tone}>{name}</Pill>}>
                        {t.missed_at && t.status === 'running' && <Note tone="wait">On some visits the title “{t.old}” was not found on the page. Those visits are not counted. Did somebody change the title in the shop, or does the theme show it in another way? <Out to={t.preview}>Look at the preview</Out></Note>}
                        {t.status === 'draft' && (
                            <Card title="Look at it, then start">
                                <Pages t={t} />
                                <Row><Button href={t.preview}>See the new page in your shop</Button>
                                    {decide && <Button kind="main" busy={busy} disabled={!t.installed} onClick={() => send({ path: `/split-tests/${t.id}/start`, say: 'Started. Half of your visitors see the new page from now on.' })}>Start the test</Button>}
                                    {can('content.write') && <Button disabled={busy} onClick={() => send({ method: 'DELETE', path: `/split-tests/${t.id}`, then: () => go('/campaigns/page-tests') })}>Delete</Button>}
                                </Row>
                                {!t.installed && <Note tone="wait">The script was not seen in your shop yet. <Link className="font-bold underline" to="/campaigns/page-tests">See how to add it</Link></Note>}
                                {!decide && <Mut small>An owner or admin starts the test.</Mut>}
                            </Card>
                        )}
                        {f && (
                            <>
                                <Note tone={f.verdict === 'better' ? 'ok' : f.verdict === 'early' ? 'wait' : 'info'}><b>{SAYS[f.verdict][0]}.</b> {SAYS[f.verdict][1]}{t.days_left !== null && ` About ${many(t.days_left, 'more day')} at this pace.`}{t.ended_by === 'worse' && ' The test was ended early to protect your sales.'}{t.ended_by === 'time' && ` It ended after ${t.longest} days.`}</Note>
                                <Pages t={t} />
                                <Split side={open && decide && (
                                    <Card title={t.status === 'running' ? 'End the test' : 'Which page do you keep?'}>
                                        <Button full kind={f.verdict === 'better' ? 'main' : 'plain'} disabled={busy} onClick={() => void end(t, 'new')}>Keep the new page</Button>
                                        <Button full kind={f.verdict === 'worse' ? 'main' : 'plain'} disabled={busy} onClick={() => void end(t, 'old')}>Go back to the old one</Button>
                                        <Mut small>The result is kept, and your AI learns from it.</Mut>
                                    </Card>
                                )}>
                                    <Card title="How sure are we?">
                                        <Bar label="Visitors so far" value={t.visitors} max={Math.max(t.needed ?? 1, 1)} text={`${number(t.visitors)} of ${number(t.needed ?? 0)}`} />
                                        {f.from !== null && f.to !== null && f.chance !== null && t.visitors >= 100 ? <p>{f.chance >= 50 ? `The new page is ahead. The chance that it is really better is about ${number(Math.min(99, Math.round(f.chance)))}%.` : `The old page is ahead. The chance that the new one is better is about ${number(Math.max(1, Math.round(f.chance)))}%.`} The true difference is most likely between {signed(f.from)} and {signed(f.to)} buyers per 100 visitors.</p> : <p>Nothing can be said before 100 people took part.</p>}
                                        <Table head={['', 'Old page', 'New page']} rows={[
                                            ['Orders with this product', number(f.old.orders), number(f.new.orders)],
                                            ['Sales per visitor', each(f.old, f.currency), each(f.new, f.currency)],
                                            ['Paid back in full', number(f.old.returned), number(f.new.returned)],
                                        ]} />
                                        <Mut small>An order appears after your shop was read again, at the latest after about an hour. Not counted: visitors who block scripts, and in Shopify orders through “Buy it now”, because that button skips the basket. This is the same for both pages.</Mut>
                                    </Card>
                                </Split>
                            </>
                        )}
                    </Page>
                );
            }}
        </Load>
    );
}

const signed = (n: number) => `${n > 0 ? '+' : n < 0 ? '−' : ''}${number(Math.abs(n))}`;
const each = (s: Side, currency: string | null) => (s.visitors ? (currency ? money(s.sales / s.visitors, currency) : number(s.sales / s.visitors)) : '');

function Pages({ t }: { t: Test }) {
    const one = (name: string, side: Side | undefined, isNew: boolean) => (
        <Card title={name}>
            <p className="text-lg font-bold break-words">{isNew && t.what === 'title' ? t.new : t.old}</p>
            {t.what === 'note' && isNew && <p className="break-words">{t.new}</p>}
            {side && <><span className="text-[28px] leading-tight font-bold">{side.visitors ? `${number(Math.round((1000 * side.buyers) / side.visitors) / 10)}%` : 'Nobody yet'}</span><Mut>{many(side.buyers, 'buyer')} from {many(side.visitors, 'visitor')}</Mut></>}
        </Card>
    );
    return <Grid min={260}>{one('Old page', t.figures?.old, false)}{one('New page', t.figures?.new, true)}</Grid>;
}
