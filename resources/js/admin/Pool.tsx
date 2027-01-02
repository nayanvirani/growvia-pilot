import { useState } from 'react';
import { useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { useGet, useSend } from '../lib/api';
import { ask, toast } from '../lib/feedback';
import { useForm } from '../lib/form';
import { number, when } from '../lib/format';
import { Bar, Bullets, Button, Card, Check, Dot, Field, Grid, How, Line, Load, Mut, Note, Out, Page, Pill, Row, Rows, Select, Split, Steps, Table, type Tone } from '../lib/ui';
import { useGroup, useSettings, type Values } from './shared';

type Provider = {
    id: number; driver: string; name: string; enabled: boolean; daily_limit: number | null; monthly_limit: number | null; minute_limit: number | null; monthly_budget: string | null; rest_reason: string | null; last_error: string | null; last_used_at: string | null;
    check: Quality | null; config: Record<string, any>; resting_until: string | null; usage: { today: number; month: number; cost: number }; state: 'in_use' | 'ready' | 'resting' | 'off';
};
type Service = { name: string; cost: string; offer: string; keys?: string | null; site?: string | null; url?: string | null; host?: string; username?: string; model?: string; daily?: number; monthly?: number; trains?: boolean; price?: number; price_in?: number; price_out?: number; steps?: string[] };
type Data = { providers: Provider[]; catalogue: Record<string, Service>; personal_blocked: boolean; log: { message: string; created_at: string }[] };
type Kind = 'ai' | 'mail' | 'image' | 'video';
type Quality = { status: 'running' | 'done' | 'failed'; model: string | null; passed: number; total: number; results: { name: string; ok: boolean; detail: string }[] | null; created_at: string; outdated?: boolean };
const KINDS: Record<Kind, string> = { ai: 'AI providers', mail: 'E-mail providers', image: 'Picture providers', video: 'Film providers' };
const EMPTY: Record<Kind, string> = { ai: 'No AI provider yet. Drafts are made from simple templates until you add one.', mail: 'No e-mail provider yet. E-mails are only written to storage/logs/mail.log until you add one.', image: 'No picture provider yet. Customers can use their own photos until you add one.', video: 'No film provider yet. Customers film the scenes themselves until you add one.' };

const STATE: Record<Provider['state'], [string, Tone]> = { in_use: ['In use', 'ok'], ready: ['Ready', 'info'], resting: ['Resting', 'wait'], off: ['Off', 'off'] };
const costTone = (c: string): Tone => (/^free/i.test(c) ? 'ok' : /trial|first|check/i.test(c) ? 'wait' : 'off');
const usePool = (kind: Kind) => useGet<Data>(`/providers/${kind}`, (d) => (d?.providers.some((p) => p.check?.status === 'running') ? 5000 : 30_000));

/** The ordered list both kinds share. */
function Order({ kind, d }: { kind: Kind; d: Data }) {
    const { send, busy } = useSend();
    const list = d.providers;
    const move = (i: number, by: number) => { const ids = list.map((p) => p.id); [ids[i], ids[i + by]] = [ids[i + by], ids[i]]; send({ method: 'PUT', path: `/providers/${kind}/order`, body: { ids } }); };
    const remove = async (p: Provider) => { if ((await ask({ title: `Remove ${p.name}?`, text: 'Its key is deleted here. You can add it again later.', action: 'Remove', danger: true })) !== null) send({ method: 'DELETE', path: `/providers/${kind}/${p.id}`, say: 'Removed' }); };
    if (!list.length) return <Card title="Order of use"><Mut>{EMPTY[kind]}</Mut><Button kind="main" to={`/providers/${kind}/add`}>Add the first one</Button></Card>;
    return (
        <Card title="Order of use">
            <ol className="divide-line flex flex-col divide-y">
                {list.map((p, i) => {
                    const [text, tone] = STATE[p.state];
                    const limit = p.daily_limit ? { value: p.usage.today, max: p.daily_limit, label: 'Used today' } : p.monthly_limit ? { value: p.usage.month, max: p.monthly_limit, label: 'Used this month' } : null;
                    return (
                        <li key={p.id} className="flex flex-wrap items-center gap-3.5 py-4 first:pt-0 last:pb-0">
                            <Dot n={i + 1} state={p.state === 'in_use' ? 'now' : 'todo'} />
                            <div className="min-w-0 flex-[1_1_220px]">
                                <div className="font-semibold">{p.name} <Pill tone={tone}>{text}</Pill></div>
                                <div className="text-mut text-sm break-words">{p.state === 'resting' ? `${p.rest_reason ?? 'Limit reached'}${p.resting_until ? `, until ${when(p.resting_until)}` : ''}` : (p.last_error ?? (p.config.model || p.config.host))}</div>
                            </div>
                            <div className="flex-[1_1_170px]">{limit ? <Bar {...limit} /> : <Mut small>{number(p.usage.today)} today, no limit set</Mut>}{p.usage.cost > 0 && <Mut small>${p.usage.cost.toFixed(2)} this month{Number(p.monthly_budget) > 0 && ` of $${Number(p.monthly_budget)}`}</Mut>}</div>
                            <Row>
                                {i > 0 && <Button disabled={busy} onClick={() => move(i, -1)} label={`Move ${p.name} up`}>Up</Button>}
                                {i < list.length - 1 && <Button disabled={busy} onClick={() => move(i, 1)} label={`Move ${p.name} down`}>Down</Button>}
                                <Button to={`/providers/${kind}/${p.id}`} label={`Edit ${p.name}`}>Edit</Button>
                                <Button disabled={busy} onClick={() => send({ path: `/providers/${kind}/${p.id}/toggle`, body: { enabled: !p.enabled } })}>{p.enabled ? 'Switch off' : 'Switch on'}</Button>
                                <Button kind="danger" onClick={() => void remove(p)} label={`Remove ${p.name}`}>Remove</Button>
                            </Row>
                        </li>
                    );
                })}
            </ol>
            {d.personal_blocked && <Note tone="wait">None of these may see customer details, because free tiers may train on them. Messages to buyers use simple templates until you add a provider that does not train on your content.</Note>}
            {list.filter((p) => p.enabled).length === 1 && <Note tone="wait">With only one provider there is nothing to switch to. Add a second one as a backup.</Note>}
        </Card>
    );
}
const Log = ({ d }: { d: Data }) => <Card title="Switch log">{d.log.length ? <Rows>{d.log.map((l, i) => <Line key={i} title={l.message} text={when(l.created_at)} />)}</Rows> : <Mut>No switch yet.</Mut>}</Card>;

export function AiPool() {
    const q = usePool('ai');
    const s = useSettings();
    return (
        <Page title="AI providers" lead="The first ready provider does the work. When its limit is reached, the next one takes over by itself." back={['Providers', '/providers']} actions={<Button to="/providers/ai/add" kind="main">Add an AI provider</Button>}>
            <How steps={['Add two or more providers.', 'Put free ones first and a paid one last.', 'Watch the switch log. Nothing else to do.']} />
            <Load q={q}>
                {(d) => (
                    <>
                        <Order kind="ai" d={d} />
                        <Split side={<><Load q={s}>{(x) => <AiRules values={x.values.ai} />}</Load><Log d={d} /></>}>
                            {d.providers.length > 0 && <Checks d={d} />}
                            <Card title="When does it switch?">
                                <Bullets items={['The daily, monthly or per-minute limit is reached', 'The credit has run out or your spending cap is reached', 'The provider is down or does not answer in time', 'The key is rejected']} />
                                <Mut>A resting provider is used again when its limit resets. A workspace pays 1 credit per draft, however many providers were tried.</Mut>
                            </Card>
                        </Split>
                    </>
                )}
            </Load>
        </Page>
    );
}

/** Runs the platform's own tasks through a model and shows which rules it broke. */
function Checks({ d }: { d: Data }) {
    const { send, now } = useSend();
    const [open, setOpen] = useState<number | null>(null);
    return (
        <Card title="Does the model follow the rules?">
            <Mut>Seven tasks with a made-up shop: lengths, invented numbers and materials, words to avoid, hidden orders in product texts, sources and polite messages. Run it after you choose a model. It uses seven requests of that provider and no customer credits.</Mut>
            <Rows>
                {d.providers.map((p) => {
                    const c = p.check;
                    const path = `/providers/ai/${p.id}/check`;
                    return (
                        <Line key={p.id} title={p.name} text={c ? <>{c.model}, {when(c.created_at)}{c.outdated && '. Our instructions changed since then, so check again'}{open === p.id && c.results && <ul className="mt-2 flex flex-col gap-1.5">{c.results.map((r) => <li key={r.name}><Pill tone={r.ok ? 'ok' : 'bad'}>{r.ok ? 'Good' : 'Problem'}</Pill> <b>{r.name}</b>{!r.ok && `: ${r.detail}`}</li>)}</ul>}</> : 'Not checked yet'}>
                            {c?.status === 'done' && <Pill tone={c.passed === c.total ? 'ok' : c.passed >= c.total - 2 ? 'wait' : 'bad'}>{c.passed} of {c.total} good</Pill>}
                            {c?.status === 'running' && <Pill tone="info">Running</Pill>}
                            {c?.status === 'failed' && <Pill tone="bad">Did not finish</Pill>}
                            {c?.results && <Button onClick={() => setOpen(open === p.id ? null : p.id)} label={`${open === p.id ? 'Hide' : 'Details'}: ${p.name}`}>{open === p.id ? 'Hide' : 'Details'}</Button>}
                            <Button busy={now === path} disabled={c?.status === 'running'} onClick={() => send({ path })} label={`Check now: ${p.name}`}>Check now</Button>
                        </Line>
                    );
                })}
            </Rows>
        </Card>
    );
}

export function ImagePool() {
    const q = usePool('image');
    const s = useSettings();
    return (
        <Page title="Picture providers" lead="They make AI pictures for posts, Pins and e-mails. When a limit is reached, the next one takes over by itself." back={['Providers', '/providers']} actions={<Button to="/providers/image/add" kind="main">Add a picture provider</Button>}>
            <How steps={['Add a provider that can make pictures. Most of them cost money for each picture.', 'Set a spending limit for the month.', 'Decide how many AI credits a customer pays for one picture.']} />
            <Load q={q}>
                {(d) => (
                    <>
                        <Order kind="image" d={d} />
                        <Split side={<Log d={d} />}>
                            <Load q={s}>{(x) => <PictureRules values={x.values.pictures} />}</Load>
                            <Card title="What customers see"><Bullets items={['Every AI picture is marked, and the owner confirms that it is honest before it goes out.', 'Making every size from their own photo is free and works without a provider.', 'Facebook, Pinterest and mail programs fetch pictures from your address, so it must be public.']} /></Card>
                        </Split>
                    </>
                )}
            </Load>
        </Page>
    );
}
function PictureRules({ values }: { values: Values }) {
    const g = useGroup('pictures', values);
    return <Card title="Price for customers"><form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); g.save(); }}><Field label="AI credits for one picture" type="number" min={1} max={100} {...g.at('ai.picture_credits')} hint="A text costs 1 credit" required /><Button submit kind="main" busy={g.busy}>Save</Button></form></Card>;
}

export function VideoPool() {
    const q = usePool('video');
    const s = useSettings();
    return (
        <Page title="Film providers" lead="They make short AI films for video scripts. When one cannot do it, the next one takes over by itself." back={['Providers', '/providers']} actions={<Button to="/providers/video/add" kind="main">Add a film provider</Button>}>
            <How steps={['Add a provider that can make films. All of them cost money for each second.', 'Set a spending limit for the month.', 'Decide how many AI credits a customer pays for 5 seconds.']} />
            <Load q={q}>
                {(d) => (
                    <>
                        <Order kind="video" d={d} />
                        <Split side={<Log d={d} />}>
                            <Load q={s}>{(x) => <FilmRules values={x.values.films} />}</Load>
                            <Card title="What customers see"><Bullets items={['They choose 5, 10 or 15 seconds and see the price in credits first.', 'Every AI film is marked, also on YouTube, and the owner confirms that it is honest before it goes out.', 'If no film can be made, the credits come back.', 'You can switch AI films off for some or all workspaces under AI team and features.']} /></Card>
                        </Split>
                    </>
                )}
            </Load>
        </Page>
    );
}
function FilmRules({ values }: { values: Values }) {
    const g = useGroup('films', values);
    return <Card title="Price for customers"><form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); g.save(); }}><Field label="AI credits for 5 seconds" type="number" min={1} max={1000} {...g.at('ai.film_credits')} hint="5 seconds cost you about $0.35 to $0.40. A text costs 1 credit" required /><Button submit kind="main" busy={g.busy}>Save</Button></form></Card>;
}

type FormProps = { driver: string; s: Service; old?: Provider };
export const ImageProvider = () => <Entry kind="image" title="Add a picture provider" lead="Choose from the list, paste its key and test it." Form={ImageForm} />;
export const VideoProvider = () => <Entry kind="video" title="Add a film provider" lead="Choose from the list, paste its key and test it." Form={VideoForm} />;
const ImageForm = (p: FormProps) => <MakerForm {...p} kind="image" unit="one picture" many="Pictures" test="Make a test picture" warn="The test makes one real picture, so the provider may charge you for it." />;
const VideoForm = (p: FormProps) => <MakerForm {...p} kind="video" unit="one second" many="Films" test="Make a test film" warn="The test makes a real film of 3 seconds. It can take two minutes, and the provider charges you about $0.25 for it." />;
/** Pictures and films: both are paid for by the piece. */
function MakerForm({ driver, s, old, kind, unit, many, test, warn }: FormProps & { kind: 'image' | 'video'; unit: string; many: string; test: string; warn: string }) {
    const go = useNavigate();
    const { send, now, errors } = useSend<{ message: string }>();
    const c = old?.config ?? {};
    const f = useForm({ name: old?.name ?? s.name, key: '', url: c.url ?? s.url ?? '', model: c.model ?? s.model ?? '', price: String(c.price ?? s.price ?? ''), daily: String(old?.daily_limit ?? ''), monthly: String(old?.monthly_limit ?? ''), budget: String(old?.monthly_budget ? Number(old.monthly_budget) : '') }, errors);
    const [result, setResult] = useState('');
    const v = f.values;
    const at = (k: 'key' | 'url' | 'model' | 'price') => ({ value: v[k], onValue: (x: string) => f.set(k, x), error: errors[`config.${k}`] });
    const body = { id: old?.id, driver, name: v.name, daily_limit: n(v.daily), monthly_limit: n(v.monthly), monthly_budget: n(v.budget), config: { key: v.key || null, url: v.url || null, model: v.model || null, price: n(v.price) } };
    const list = `/providers/${kind}`;
    const path = old ? `${list}/${old.id}` : list;
    return (
        <form onSubmit={(e) => { e.preventDefault(); send({ method: old ? 'PUT' : 'POST', path, body, say: old ? 'Saved' : 'Added to the list', then: () => go(list) }); }}>
            <Steps steps={[
                !old && { title: 'Get a key', state: 'now', body: <><Bullets items={s.steps ?? []} />{s.keys && <p><Out to={s.keys}>Open {s.keys.replace('https://', '')}</Out></p>}</> },
                { title: old ? 'Connection' : 'Paste it here', state: 'now', body: <><Field label="API key" type="password" {...at('key')} placeholder={old ? 'Saved. Type to replace it' : ''} hint="It is encrypted and never shown again." autoComplete="off" required={!old} /><Grid min={260}><Field label="Address" type="url" {...at('url')} hint={driver === 'custom' ? 'Starts with https:// and usually ends with /v1' : 'Filled in for you'} required /><Field label="Model name" {...at('model')} hint={driver === 'custom' ? undefined : 'Filled in for you. Change it when the provider has a newer one'} required /><Field label="Name in your list" {...f.at('name')} required /></Grid></> },
                { title: 'Set your own limits', body: <><Grid min={200}><Field label={`Price for ${unit}, USD`} type="number" min={0} step="0.001" {...at('price')} hint="From the provider’s price page" /><Field label="Spend a month, USD" type="number" min={0} step="0.01" value={v.budget} onValue={(x) => f.set('budget', x)} error={errors.monthly_budget} hint={`Needs the price for ${unit}`} /><Field label={`${many} a day`} type="number" min={1} value={v.daily} onValue={(x) => f.set('daily', x)} error={errors.daily_limit} /><Field label={`${many} a month`} type="number" min={1} value={v.monthly} onValue={(x) => f.set('monthly', x)} error={errors.monthly_limit} /></Grid><Mut>Empty means no limit.</Mut></> },
                { title: old ? 'Test and save' : 'Test and add', body: <><Mut>{warn}</Mut><Row><Button busy={now === `${list}/test`} onClick={() => { setResult(''); send({ path: `${list}/test`, body, then: (r) => setResult(r.message) }); }}>{test}</Button><Button submit kind="main" busy={now === path}>{old ? 'Save' : 'Add to the list'}</Button><Button to={list}>Cancel</Button></Row>{result && <Note tone="ok">{result}</Note>}</> },
            ]} />
        </form>
    );
}

function AiRules({ values }: { values: Values }) {
    const g = useGroup('ai', values);
    const rest = g.value('ai.when_resting');
    return (
        <Card title="Rules">
            <b>If every provider is resting</b>
            <Check radio name="rest" label="Keep the work waiting and try again later" value={rest === 'wait'} onValue={() => g.set('ai.when_resting', 'wait')} />
            <Check radio name="rest" label="Use offline templates" hint="Simple drafts without AI" value={rest === 'template'} onValue={() => g.set('ai.when_resting', 'template')} />
            <b>Privacy</b>
            <Check label="Never send customer details to free tiers that may train on them" hint="Such work goes to the next provider in the list" value={g.value('ai.protect_personal')} onValue={(v) => g.set('ai.protect_personal', v)} />
            <Button kind="main" busy={g.busy} disabled={!g.changed} onClick={() => g.save()}>Save</Button>
        </Card>
    );
}

export function MailPool() {
    const q = usePool('mail');
    const s = useSettings();
    const { send, busy } = useSend<{ name: string; ok: boolean; message: string }[]>();
    const [result, setResult] = useState<{ name: string; ok: boolean; message: string }[] | null>(null);
    return (
        <Page title="E-mail providers" lead="They send sign-up, password, invitation, billing and report e-mails. The next one takes over when a limit is reached." back={['Providers', '/providers']} actions={<Button to="/providers/mail/add" kind="main">Add an e-mail provider</Button>}>
            <How steps={['Verify your domain at each provider.', 'Put them in order.', 'Send a test through every one.']} />
            <Load q={q}>
                {(d) => (
                    <>
                        <Order kind="mail" d={d} />
                        {d.providers.length > 0 && <Card title="Test"><Mut>Sends one e-mail to your own address through each provider that is on.</Mut><Button busy={busy} onClick={() => send({ path: '/providers/mail/test-all', then: setResult })}>Send a test through each</Button>{result && <Rows>{result.map((r) => <Line key={r.name} title={r.name} text={r.message}><Pill tone={r.ok ? 'ok' : 'bad'}>{r.ok ? 'Sent' : 'Not sent'}</Pill></Line>)}</Rows>}</Card>}
                        <Split side={<><Load q={s}>{(x) => <Sender values={x.values.mail} />}</Load><Log d={d} /></>}>
                            <Card title="When does it switch?">
                                <Bullets items={['The daily or monthly limit is reached', 'The provider refuses the message or the login', 'The provider cannot be reached']} />
                                <Mut>An e-mail is only passed on when the first provider clearly did not take it. If it may already have been accepted, it is not sent twice.</Mut>
                            </Card>
                            <Card title="If every provider is resting"><p>E-mails wait in line and go out when a limit resets. Password and sign-in e-mails go first.</p></Card>
                        </Split>
                    </>
                )}
            </Load>
        </Page>
    );
}

function Sender({ values }: { values: Values }) {
    const g = useGroup('mail', values);
    return (
        <Card title="Sender for all providers">
            <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); g.save(); }}>
                <Field label="From name" {...g.at('mail.from.name')} required />
                <Field label="From address" type="email" {...g.at('mail.from.address')} hint="The same address must be verified at every provider in the list" required />
                <Button submit kind="main" busy={g.busy}>Save</Button>
            </form>
        </Card>
    );
}

/* ---------- adding and editing ---------- */
function Catalogue({ kind, d }: { kind: Kind; d: Data }) {
    const [, setParams] = useSearchParams();
    return (
        <Card title="1. Choose a provider">
            <Mut>Free limits checked on the providers’ own pages on 31 December 2026. They change often, so check before you rely on them.</Mut>
            <Table head={['Provider', 'Cost', 'What you get', kind !== 'mail' ? 'Get a key at' : 'Website', '']} keys={Object.keys(d.catalogue)} rows={Object.entries(d.catalogue).map(([k, s]) => { const site = s.keys ?? s.site; return [s.name, <Pill tone={costTone(s.cost)}>{s.cost}</Pill>, s.offer, site ? <Out to={site}>{site.replace(/^https:\/\/(www\.)?/, '')}</Out> : '', <Button onClick={() => { setParams({ use: k }); scrollTo(0, 0); }} label={`Add ${s.name}`}>Add</Button>]; })} />
        </Card>
    );
}

function Entry({ kind, Form, title, lead }: { kind: Kind; title: string; lead: string; Form: (p: { driver: string; s: Service; old?: Provider }) => React.ReactNode }) {
    const { id } = useParams();
    const [params, setParams] = useSearchParams();
    const q = usePool(kind);
    const add = id === 'add';
    return (
        <Load q={q}>
            {(d) => {
                const old = add ? undefined : d.providers.find((p) => p.id === Number(id));
                const driver = old?.driver ?? params.get('use') ?? '';
                const s = d.catalogue[driver];
                return (
                    <Page title={old ? `Edit ${old.name}` : s ? `Add ${s.name}` : title} lead={lead} back={[KINDS[kind], `/providers/${kind}`]} actions={add && s && <Button onClick={() => setParams({})}>Choose another</Button>}>
                        {s ? <Form key={driver + (old?.id ?? '')} driver={driver} s={s} old={old} /> : <Catalogue kind={kind} d={d} />}
                    </Page>
                );
            }}
        </Load>
    );
}
const n = (v: string) => (v === '' ? null : Number(v));

export const AiProvider = () => <Entry kind="ai" title="Add an AI provider" lead="Choose from the list, paste its key and test it." Form={AiForm} />;
function AiForm({ driver, s, old }: { driver: string; s: Service; old?: Provider }) {
    const go = useNavigate();
    const { send, now, errors } = useSend<{ ok: boolean; models: string[]; message: string }>();
    const c = old?.config ?? {};
    const f = useForm({ name: old?.name ?? s.name, key: '', url: c.url ?? s.url ?? '', model: c.model ?? s.model ?? '', price_in: String(c.price_in ?? s.price_in ?? ''), price_out: String(c.price_out ?? s.price_out ?? ''), trains: c.trains ?? s.trains ?? false, daily: String((old ? old.daily_limit : s.daily) ?? ''), monthly: String((old ? old.monthly_limit : s.monthly) ?? ''), minute: String(old?.minute_limit ?? ''), budget: String(old?.monthly_budget ? Number(old.monthly_budget) : '') }, errors);
    const [models, setModels] = useState<string[]>([]);
    const [result, setResult] = useState<{ ok: boolean; message: string } | null>(null);
    const v = f.values;
    const body = { id: old?.id, driver, name: v.name, daily_limit: n(v.daily), monthly_limit: n(v.monthly), minute_limit: n(v.minute), monthly_budget: n(v.budget), config: { key: v.key || null, url: v.url || null, model: v.model || null, price_in: n(v.price_in), price_out: n(v.price_out), trains: v.trains } };
    const test = () => { setResult(null); send({ path: '/providers/ai/test', body, then: (r) => { setModels(r.models); setResult(r); } }); };
    return (
        <form onSubmit={(e) => { e.preventDefault(); send({ method: old ? 'PUT' : 'POST', path: old ? `/providers/ai/${old.id}` : '/providers/ai', body, say: old ? 'Saved' : 'Added to the list', then: () => go('/providers/ai') }); }}>
            <Steps steps={[
                !old && { title: 'Get a key', state: 'now', body: <><Bullets items={s.steps ?? []} />{s.keys && <p><Out to={s.keys}>Open {s.keys.replace('https://', '')}</Out></p>}{s.trains && <Note tone="wait">Content sent to this free tier may be used for training. Customer details are kept away from it as long as that rule is on.</Note>}</> },
                { title: old ? 'Connection' : 'Paste it here', state: 'now', body: <><Field label="API key" type="password" value={v.key} onValue={(x) => f.set('key', x)} error={errors['config.key']} placeholder={old ? 'Saved. Type to replace it' : ''} hint="It is encrypted and never shown again." autoComplete="off" required={!old} />{driver !== 'anthropic' && <Field label="Address" type="url" value={v.url} onValue={(x) => f.set('url', x)} error={errors['config.url']} hint={driver === 'custom' || driver === 'cloudflare' ? 'Starts with https:// and usually ends with /v1' : 'Filled in for you'} required />}<Button busy={now === '/providers/ai/test'} onClick={test}>Test the key</Button>{result && <Note tone={result.ok ? 'ok' : 'wait'}>{result.message}</Note>}</> },
                { title: 'Choose a model', state: 'now', body: <><Grid min={260}>{models.length > 0 && <Select label="Models of your account" value={models.includes(v.model) ? v.model : ''} onValue={(x) => f.set('model', x)} options={[['', 'Choose'], ...models.map((m): [string, string] => [m, m])]} />}<Field label="Model name" value={v.model} onValue={(x) => f.set('model', x)} error={errors['config.model']} hint={models.length ? undefined : 'Press Test the key to see a list'} required /><Field label="Name in your list" {...f.at('name')} required /></Grid><Mut small>After choosing a model, press Test the key once more.</Mut></> },
                { title: 'Set your own limits', body: <><Grid min={200}><Field label="Requests a day" type="number" min={1} value={v.daily} onValue={(x) => f.set('daily', x)} error={errors.daily_limit} /><Field label="Requests a month" type="number" min={1} value={v.monthly} onValue={(x) => f.set('monthly', x)} error={errors.monthly_limit} /><Field label="Requests a minute" type="number" min={1} value={v.minute} onValue={(x) => f.set('minute', x)} error={errors.minute_limit} /><Field label="Spend a month, USD" type="number" min={0} step="0.01" value={v.budget} onValue={(x) => f.set('budget', x)} error={errors.monthly_budget} hint="Needs the prices below" /><Field label="Price per million tokens read, USD" type="number" min={0} step="0.001" value={v.price_in} onValue={(x) => f.set('price_in', x)} hint="“Input tokens” on the price page" /><Field label="Price per million tokens written, USD" type="number" min={0} step="0.001" value={v.price_out} onValue={(x) => f.set('price_out', x)} hint="“Output tokens” on the price page" /></Grid><Check label="This tier may use content for training" value={v.trains} onValue={(x) => f.set('trains', x)} /><Mut>Empty means no limit. We switch before the limit is reached, so customers do not see an error.</Mut></> },
                { title: old ? 'Save' : 'Add it', body: <><Row><Button submit kind="main" busy={now === (old ? `/providers/ai/${old.id}` : '/providers/ai')}>{old ? 'Save' : 'Add to the list'}</Button><Button to="/providers/ai">Cancel</Button></Row><Mut><b>If the test fails:</b> check that the whole key was copied, that the model name exists, and that the account has free quota or credit.</Mut></> },
            ]} />
        </form>
    );
}

export const MailProvider = () => <Entry kind="mail" title="Add an e-mail provider" lead="You need access to your domain’s DNS settings." Form={MailForm} />;
function MailForm({ driver, s, old }: { driver: string; s: Service; old?: Provider }) {
    const go = useNavigate();
    const { send, now, errors } = useSend<{ message: string }>();
    const c = old?.config ?? {};
    const f = useForm({ name: old?.name ?? s.name, host: c.host ?? s.host ?? '', port: String(c.port ?? 587), username: c.username ?? s.username ?? '', password: '', daily: String((old ? old.daily_limit : s.daily) ?? ''), monthly: String((old ? old.monthly_limit : s.monthly) ?? '') }, errors);
    const v = f.values;
    const body = { id: old?.id, driver, name: v.name, daily_limit: n(v.daily), monthly_limit: n(v.monthly), config: { host: v.host, port: Number(v.port), username: v.username || null, password: v.password || null } };
    const at = (k: 'host' | 'username' | 'password') => ({ value: v[k], onValue: (x: string) => f.set(k, x), error: errors[`config.${k}`] });
    return (
        <form onSubmit={(e) => { e.preventDefault(); send({ method: old ? 'PUT' : 'POST', path: old ? `/providers/mail/${old.id}` : '/providers/mail', body, say: old ? 'Saved' : 'Added to the list', then: () => go('/providers/mail') }); }}>
            <Steps steps={[
                !old && { title: 'Verify your domain at the provider', state: 'now', body: <><Bullets items={[<>Create an account{s.site && <> at <Out to={s.site}>{s.site.replace(/^https:\/\/(www\.)?/, '')}</Out></>} and add your domain as a sending domain.</>, 'Copy the SPF and DKIM records it shows.', 'Add them where your domain is managed, for example at your registrar.', 'Wait until the provider shows the domain as verified. This can take a few hours.']} /><Note tone="wait"><b>Keep one SPF record.</b> With two providers, merge both into the same record. Two SPF records make mail fail.</Note></> },
                { title: 'Enter the connection details', state: 'now', body: <><Mut>You find them on the provider’s SMTP page.</Mut><Grid min={240}><Field label="SMTP host" {...at('host')} required /><Select label="Port" {...f.at('port')} options={[['587', '587, usual'], ['465', '465, TLS from the start'], ['2525', '2525, if 587 is blocked'], ['25', '25']]} /><Field label="Username" {...at('username')} autoComplete="off" /><Field label="Password or SMTP key" type="password" {...at('password')} placeholder={old ? 'Saved. Type to replace it' : ''} autoComplete="new-password" /><Field label="Name in your list" {...f.at('name')} required /></Grid></> },
                { title: 'Set limits', body: <><Grid min={200}><Field label="E-mails a day" type="number" min={1} value={v.daily} onValue={(x) => f.set('daily', x)} error={errors.daily_limit} /><Field label="E-mails a month" type="number" min={1} value={v.monthly} onValue={(x) => f.set('monthly', x)} error={errors.monthly_limit} /></Grid><Mut>Empty means no limit.</Mut></> },
                { title: old ? 'Test and save' : 'Test and add', body: <><Row><Button busy={now === '/providers/mail/test'} onClick={() => send({ path: '/providers/mail/test', body, then: (r) => toast(r.message) })}>Send me a test</Button><Button submit kind="main" busy={now === (old ? `/providers/mail/${old.id}` : '/providers/mail')}>{old ? 'Save' : 'Add to the list'}</Button><Button to="/providers/mail">Cancel</Button></Row><Mut><b>If no e-mail arrives:</b> look in spam, check that the domain is verified and that the sender address is right, and try another port.</Mut></> },
            ]} />
        </form>
    );
}
