import { useEffect, useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { useQueryClient } from '@tanstack/react-query';
import { api, download, useGet, useSend } from '../lib/api';
import { ask, toast } from '../lib/feedback';
import { lines, useForm } from '../lib/form';
import { day, forInput, fromInput, many, money, number, when } from '../lib/format';
import { Area, Bar, Bullets, Button, Card, Check, CopyButton, CopyLine, Field, Files, Grid, How, Line, Load, More, Mut, Note, Out, Page, Pill, Row, Rows, Select, Split, Table, Tabs, type Tone } from '../lib/ui';
import { figures } from './Home';
import { PickFile } from './Files';
import { useMe } from './me';
import { CampaignTests } from './Tests';
import { AreaTabs, PickProduct, Score, Status, useGoal } from './shared';
import { CREDITS, FIGURES, LANGUAGES, PROVIDERS, REASONS, STATUS, TYPES, type Item, type Scene, type Version } from './types';

type Small = { id: number; type: string; channel: string | null; title: string; status: string; scheduled_at: string | null; published_at: string | null; campaign_id: number | null; product_id: number | null };
const TABS: [string, string][] = [['Texts', '/studio'], ['Calendar', '/studio/calendar'], ['Brand voice', '/studio/brand'], ['Files', '/studio/files'], ['Word list', '/studio/words']];
const BG: Record<Tone, string> = { ok: 'bg-ok-soft text-ok', wait: 'bg-wait-soft text-wait', bad: 'bg-bad-soft text-bad', info: 'bg-sky text-info', off: 'bg-off-soft text-off' };

export function Studio() {
    const { can } = useMe();
    const goal = useGoal();
    const q = useGet<Small[]>('/content');
    const groups: [string, string[]][] = [['Draft', ['draft', 'rejected', 'failed']], ['Needs approval', ['review']], ['Approved', ['approved']], ['Scheduled', ['scheduled']], ['Published', ['published']]];
    return (
        <Page title="Marketing Studio" lead="Posts, e-mails and product texts in your brand voice." actions={can('content.write') && <Button kind="main" to="/studio/new">Make something</Button>}
            agent={goal.can ? { text: 'The agent can write two weeks of posts and e-mails from your products and research.', action: 'Write my next two weeks', busy: goal.busy, onClick: () => goal.ask('Write posts and e-mails for the next two weeks') } : null}>
            <How steps={['Press an idea, or say what you need.', 'Read the draft. Change it, or have it written again.', 'Send it for approval. It goes out at the time you choose.']} />
            <Tabs items={TABS} />
            <Load q={q}>
                {(list) => list.length ? (
                    <Grid min={210}>
                        {groups.map(([name, states]) => {
                            const items = list.filter((i) => states.includes(i.status));
                            return items.length > 0 && (
                                <Card key={name} title={`${name} (${items.length})`}>
                                    {items.map((i) => (
                                        <Link key={i.id} to={`/studio/${i.id}`} className="border-line hover:border-blue flex flex-col gap-1 rounded-lg border p-3">
                                            <span className="font-semibold break-words">{i.title}</span>
                                            <span className="text-mut text-sm">{TYPES[i.type]}{i.scheduled_at && i.status !== 'published' ? `, ${when(i.scheduled_at)}` : ''}</span>
                                            {['rejected', 'failed'].includes(i.status) && <span><Status of={i.status} /></span>}
                                        </Link>
                                    ))}
                                </Card>
                            );
                        })}
                    </Grid>
                ) : <Card><Mut>Nothing written yet.</Mut>{can('content.write') && <Button kind="main" to="/studio/new">See ideas for your shop</Button>}</Card>}
            </Load>
        </Page>
    );
}

export function Calendar() {
    const { can } = useMe();
    const [params, setParams] = useSearchParams();
    const now = new Date();
    const month = /^\d{4}-\d{2}$/.test(params.get('month') ?? '') ? params.get('month')! : `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
    const [y, m] = month.split('-').map(Number);
    const move = (by: number) => { const d = new Date(y, m - 1 + by, 1); setParams({ month: `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}` }, { replace: true }); };
    const q = useGet<Small[]>(`/content/calendar?month=${month}`);
    const { send, busy } = useSend();
    const [over, setOver] = useState<number | null>(null);
    const movable = (i: Small) => !busy && i.status !== 'published' && (can('approvals.review') || (can('content.write') && !['approved', 'scheduled'].includes(i.status)));
    /** Same time of day, another day. */
    const drop = (id: number, d: number) => {
        setOver(null);
        const item = (q.data ?? []).find((i) => i.id === id);
        if (!item) return;
        const at = new Date(item.scheduled_at!);
        if (at.getDate() === d) return;
        at.setDate(d);
        send({ path: `/content/${id}/move`, body: { scheduled_at: at.toISOString() }, say: `Moved to ${when(at.toISOString())}` });
    };
    const lead = (new Date(y, m - 1, 1).getDay() + 6) % 7;
    const days = new Date(y, m, 0).getDate();
    const on = (d: number) => (q.data ?? []).filter((i) => { const x = new Date(i.scheduled_at!); return x.getMonth() === m - 1 && x.getDate() === d; });
    return (
        <Page title="Content calendar" lead="What goes out and when." actions={can('content.write') && <Button kind="main" to="/studio/new">Make something</Button>}>
            <Tabs items={TABS} />
            <Card title={new Date(y, m - 1, 1).toLocaleDateString('en-GB', { month: 'long', year: 'numeric' })} action={<Row><Button onClick={() => move(-1)}>Previous</Button><Button onClick={() => move(1)}>Next</Button></Row>}>
                <div className="hidden overflow-x-auto md:block">
                    <div className="border-line grid min-w-[640px] grid-cols-7 border-t border-l">
                        {['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].map((d) => <div key={d} className="text-mut border-line border-r border-b p-2 text-sm font-semibold">{d}</div>)}
                        {Array.from({ length: Math.ceil((lead + days) / 7) * 7 }, (_, k) => {
                            const d = k - lead + 1;
                            const inside = d >= 1 && d <= days;
                            return (
                                <div key={k} className={`border-line flex min-h-24 min-w-0 flex-col gap-1.5 border-r border-b p-2 text-sm ${!inside ? 'bg-ground' : over === d ? 'bg-sky' : ''}`}
                                    onDragOver={(e) => { if (inside) { e.preventDefault(); if (over !== d) setOver(d); } }} onDrop={(e) => { e.preventDefault(); if (inside) drop(Number(e.dataTransfer.getData('text/plain')), d); }}>
                                    {inside && <span className={d === now.getDate() && m === now.getMonth() + 1 && y === now.getFullYear() ? 'text-blue font-bold' : ''}>{d}</span>}
                                    {inside && on(d).map((i) => <Link key={i.id} to={`/studio/${i.id}`} draggable={movable(i)} onDragStart={(e) => e.dataTransfer.setData('text/plain', String(i.id))} onDragEnd={() => setOver(null)} className={`rounded-md px-2 py-1 text-[13px] leading-tight font-semibold break-words ${BG[STATUS[i.status]?.[1] ?? 'off']}`}>{i.title}</Link>)}
                                </div>
                            );
                        })}
                    </div>
                </div>
                <div className="md:hidden"><Rows>{(q.data ?? []).map((i) => <Line key={i.id} title={<Link className="link" to={`/studio/${i.id}`}>{i.title}</Link>} text={when(i.scheduled_at)}><Status of={i.status} /></Line>)}</Rows></div>
                {q.data && !q.data.length && <Mut>Nothing is planned in this month.</Mut>}
                <Row><Pill tone="wait">Needs approval</Pill><Pill tone="ok">Scheduled or published</Pill><Pill>Draft</Pill></Row>
                {can('content.write') && !!q.data?.length && <Mut small><span className="max-md:hidden">Drag a text to another day to move it. </span>To change the time as well, open the text. Moving needs no new approval.</Mut>}
            </Card>
        </Page>
    );
}

export function Brand() {
    const q = useGet<Record<string, any>>('/brand');
    return <Load q={q}>{(b) => <BrandForm b={b} />}</Load>;
}

function Colors({ value, onValue }: { value: string[]; onValue: (v: string[]) => void }) {
    return (
        <div role="group" aria-label="Colours of your brand" className="flex flex-col gap-2">
            <b>Colours of your brand</b>
            <Row>
                {value.map((c, i) => (
                    <span key={i} className="border-line flex items-center gap-2 rounded-lg border p-1.5">
                        <input type="color" aria-label={`Colour ${i + 1}`} value={c} onChange={(e) => onValue(value.map((x, n) => (n === i ? e.target.value : x)))} className="h-10 w-12 cursor-pointer" />
                        <span className="text-sm">{c}</span>
                        <Button onClick={() => onValue(value.filter((_, n) => n !== i))} label={`Remove colour ${i + 1}`}>Remove</Button>
                    </span>
                ))}
                {value.length < 5 && <Button onClick={() => onValue([...value, '#1f4e8c'])}>Add a colour</Button>}
            </Row>
            <Mut small>AI pictures and banners use them around your product. Your product keeps its real colours.</Mut>
        </div>
    );
}

function BrandForm({ b }: { b: Record<string, any> }) {
    const { can } = useMe();
    const { send, busy, errors } = useSend();
    const f = useForm({ tone: b.tone ?? '', audience: b.audience ?? '', visual_guidelines: b.visual_guidelines ?? '', logo_url: b.logo_url ?? '', colors: (b.colors ?? []) as string[], approved_claims: (b.approved_claims ?? []).join('\n'), banned_phrases: (b.banned_phrases ?? []).join(', ') }, errors);
    return (
        <Page title="Brand voice" lead="Every draft follows these rules. The agent filled them in from your shop. Change what is not right." actions={<Button to="/studio/brand/check">Do my texts fit?</Button>}>
            <Tabs items={TABS} />
            <form className="flex flex-col gap-5" onSubmit={f.submit((v) => send({ method: 'PUT', path: '/brand', body: { ...v, logo_url: v.logo_url || null, approved_claims: v.approved_claims.split('\n').map((x: string) => x.trim()).filter(Boolean), banned_phrases: lines(v.banned_phrases) }, say: 'Saved' }))}>
                <fieldset disabled={!can('content.write')} className="contents">
                    <Grid min={340}>
                        <Card title="How you sound">
                            <Field label="Tone" {...f.at('tone')} placeholder="Warm and plain" />
                            <Area label="Who you talk to" rows={2} {...f.at('audience')} />
                            <Field label="Words to avoid" {...f.at('banned_phrases')} hint="Separate with commas. Drafts are marked when they use one." />
                        </Card>
                        <Card title="What you may say">
                            <Area label="Facts you can prove" {...f.at('approved_claims')} hint="One per line, for example: Hand block printed. The AI asks you about any other fact." />
                            <Area label="How your pictures look" rows={2} {...f.at('visual_guidelines')} />
                            <Field label="Address of your logo (optional)" type="url" {...f.at('logo_url')} placeholder="https://" />
                            <Colors value={f.values.colors} onValue={(c) => f.set('colors', c)} />
                        </Card>
                    </Grid>
                </fieldset>
                {can('content.write') && <Button submit kind="main" busy={busy}>Save</Button>}
            </form>
            <Card title="What the AI learned from your team">
                <Mut>These remarks come from texts you rejected or rated as not good. New texts avoid the same problems.</Mut>
                {b.remarks.length ? <Rows>{b.remarks.map((r: { id: number; text: string; created_at: string }) => <Line key={r.id} title={<span className="font-normal break-words">{r.text}</span>} text={when(r.created_at)}>{can('content.write') && <Button disabled={busy} label={`Do not use this remark: ${r.text.slice(0, 40)}`} onClick={() => send({ method: 'DELETE', path: `/brand/remarks/${r.id}`, say: 'The AI no longer uses it' })}>Do not use</Button>}</Line>)}</Rows> : <Mut small>Nothing yet. Open a text and press “Not good” to say what should be better.</Mut>}
            </Card>
        </Page>
    );
}

const GOALS: [string, string][] = [['', 'Not chosen'], ...['Visit the product page', 'Buy now', 'Ask for a price list', 'Write to us', 'Follow us', 'Sign up for our e-mails'].map((g): [string, string] => [g, g])];
const ABOUT: Record<string, string> = { blog_post: 'With sources and questions', landing_page: 'One page with one goal', video_script: 'With scenes and subtitles', social_caption: 'For Facebook or Instagram', pin: 'For Pinterest', email: 'For people who agreed', blog_outline: 'Headings and key points', ad_copy: 'Three short texts', creative_brief: 'For your photographer' };
const ORDER = ['social_caption', 'pin', 'email', 'ad_copy', 'blog_post', 'landing_page', 'video_script', 'blog_outline', 'creative_brief'];

export function Create() {
    const go = useNavigate();
    const { has } = useMe();
    const [params] = useSearchParams();
    const id = (key: string) => Number(params.get(key)) || null;
    const wanted = useGet<{ id: number; title: string }>(id('product') ? `/products/${id('product')}` : null);
    const campaigns = useGet<{ id: number; name: string }[]>('/campaigns');
    const ideas = useGet<{ type: string; brief: string; product_id: number | null }[]>('/content/ideas');
    const { send, busy, errors } = useSend<{ id: number }>();
    const [picked, setPicked] = useState<string | null>(null);
    const [chosen, setChosen] = useState<{ id: number; title: string } | null | undefined>();
    const product = chosen === undefined ? (wanted.data ?? null) : chosen;
    const [types, setTypes] = useState<string[]>([params.get('type') ?? 'social_caption']);
    const f = useForm({ brief: params.get('brief') ?? '', campaign_id: params.get('campaign') ?? '', language: '', goal: '' }, errors);
    const v = f.values;
    const list = ORDER.filter((t) => has('long') || !CREDITS[t]);
    const credits = types.reduce((n, t) => n + (CREDITS[t] ?? 1), 0);
    const write = (types: string[], idea: string, product_id: number | null, goal = '') => {
        setPicked(idea);
        const body = { brief: goal ? `${idea}\nWhat readers should do: ${goal}` : idea, product_id, campaign_id: v.campaign_id || null, language: v.language || null };
        // One short text is ready in a moment. Everything else is written in the background.
        if (types.length === 1 && !CREDITS[types[0]]) send({ path: '/content', body: { ...body, type: types[0] }, then: (r) => go(`/studio/${r.id}`) });
        else send({ path: '/content/several', body: { ...body, types }, then: (r) => go(`/agent/plan/${r.id}`) });
    };
    return (
        <Page title="What should we make?" lead="Describe one idea. It becomes a text for each place you choose." back={['Marketing Studio', '/studio']}>
            <form className="grid items-start gap-5 lg:grid-cols-2" onSubmit={f.submit(() => write(types, v.brief, product?.id ?? null, v.goal))}>
                <Card title="Your idea">
                    <Area label="What is it about?" rows={3} {...f.at('brief')} placeholder="Set a festive table in ten minutes with our block print runner" required />
                    {product ? <div><b>Product</b><Row between><span>{product.title}</span><Button onClick={() => setChosen(null)}>Without a product</Button></Row></div> : <More title="Choose a product (optional)"><PickProduct busy={busy} action="Choose" pick={setChosen} /></More>}
                    <Grid min={200}>
                        <Select label="What should people do?" {...f.at('goal')} options={GOALS} />
                        <Select label="Language" {...f.at('language')} options={[['', 'The usual one of your shop'], ...LANGUAGES.map((l): [string, string] => [l, l])]} />
                        <Select label="Campaign (optional)" {...f.at('campaign_id')} options={[['', 'None'], ...(campaigns.data ?? []).map((c): [number, string] => [c.id, c.name])]} />
                    </Grid>
                </Card>
                <Card title="What do you need?">
                    <ul className="divide-line flex flex-col divide-y">
                        {list.map((t) => <li key={t} className="flex items-start justify-between gap-3 py-2.5 first:pt-0"><Check label={TYPES[t]} hint={ABOUT[t]} value={types.includes(t)} onValue={(on) => setTypes(on ? [...types, t] : types.filter((x) => x !== t))} /><span className="text-mut text-sm whitespace-nowrap">{many(CREDITS[t] ?? 1, 'credit')}</span></li>)}
                    </ul>
                    {errors.types && <Note tone="bad">{errors.types}</Note>}
                    <Button submit kind="main" disabled={!types.length} busy={busy && picked === v.brief}>{types.length ? `Write ${many(types.length, 'text')}, ${many(credits, 'credit')}` : 'Choose at least one'}</Button>
                    <Mut small>Nothing is published. {(types.length > 1 || credits > 1) && 'Your agent writes in the background, so you can leave the page.'}</Mut>
                </Card>
            </form>
            {!id('product') && (
                <Load q={ideas}>
                    {(list) => <><h2 className="text-lg font-bold">Or start with an idea for your shop</h2><Grid min={280}>{list.map((i) => <Card key={i.brief + i.type} title={i.brief} action={<Pill tone="info">{TYPES[i.type]}</Pill>}><Button disabled={busy} busy={busy && picked === i.brief} onClick={() => write([i.type], i.brief, i.product_id)} label={`Write it: ${i.brief}`}>Write it, 1 credit</Button></Card>)}</Grid></>}
                </Load>
            )}
        </Page>
    );
}

type Word = { word: string; in: Record<string, string> };
/** How the shop's own words are called in other languages. */
export function Words() {
    const q = useGet<Word[]>('/brand/words');
    return <Load q={q}>{(w) => <WordList key={JSON.stringify(w)} start={w} />}</Load>;
}

function WordList({ start }: { start: Word[] }) {
    const { can } = useMe();
    const edit = can('content.write');
    const { send, busy, errors } = useSend();
    const [list, setList] = useState<Word[]>(start.length ? start : [{ word: '', in: {} }]);
    const [langs, setLangs] = useState(() => { const used = LANGUAGES.filter((l) => start.some((w) => w.in[l])); return used.length ? used : ['Hindi', 'German']; });
    const change = (k: number, w: Word) => setList(list.map((x, i) => (i === k ? w : x)));
    return (
        <Page title="Word list" lead="Your own words in other languages. Every translation uses them.">
            <Tabs items={TABS} />
            <How steps={['Add a word your shop uses often, such as “Block print”.', 'Write how it should be called in each language.', 'New texts and translations use exactly this word. If one is missing, the text shows a warning.']} />
            <form className="flex flex-col gap-5" onSubmit={(e) => { e.preventDefault(); send({ method: 'PUT', path: '/brand/words', body: { words: list.filter((w) => w.word.trim() || Object.values(w.in).some(Boolean)) }, say: 'Saved' }); }}>
                <fieldset disabled={!edit} className="contents">
                    <Card title={many(list.filter((w) => w.word.trim()).length, 'word')} action={edit && langs.length < 6 && <div className="w-52"><Select label="Add a language" value="" onValue={(l) => l && setLangs([...langs, l])} options={[['', 'Choose'], ...LANGUAGES.filter((l) => !langs.includes(l)).map((l): [string, string] => [l, l])]} /></div>}>
                        <ul className="divide-line flex flex-col divide-y">
                            {list.map((w, k) => (
                                <li key={k} className="flex flex-col gap-2.5 py-4 first:pt-0">
                                    <Grid min={170}>
                                        <Field label="Your word" value={w.word} onValue={(word) => change(k, { ...w, word })} error={errors[`words.${k}.word`]} />
                                        {langs.map((l) => <Field key={l} label={l} value={w.in[l] ?? ''} onValue={(t) => change(k, { ...w, in: { ...w.in, [l]: t } })} />)}
                                    </Grid>
                                    {edit && <span><Button onClick={() => setList(list.filter((_, i) => i !== k))} label={`Remove ${w.word || `line ${k + 1}`}`}>Remove</Button></span>}
                                </li>
                            ))}
                        </ul>
                        {edit && list.length < 100 && <span><Button onClick={() => setList([...list, { word: '', in: {} }])}>Add a word</Button></span>}
                    </Card>
                </fieldset>
                {edit && <span><Button submit kind="main" busy={busy}>Save</Button></span>}
            </form>
        </Page>
    );
}

export function Editor() {
    const { id } = useParams();
    const q = useGet<Item>(`/content/${id}`, (i) => (i?.open_approval?.status === 'approved' ? 4000 : i?.film?.state?.status === 'making' ? 8000 : false));
    return <Load q={q}>{(i) => <EditorForm key={`${i.id}-${i.versions[0]?.id}-${i.title}-${i.status}-${i.meta?.image_url ?? ''}`} i={i} />}</Load>;
}

function EditorForm({ i }: { i: Item }) {
    const go = useNavigate();
    const { can } = useMe();
    const { send, now, busy, errors } = useSend();
    const path = `/content/${i.id}`;
    const m = i.meta ?? {};
    const listing = i.type === 'listing';
    const translated = i.type === 'translated_listing';
    const market = i.type === 'market_listing';
    const product = listing || translated;
    const outreach = i.type === 'outreach';
    const webPage = i.type === 'blog_post' || i.type === 'landing_page';
    const video = i.type === 'video_script';
    const locked = i.status === 'published' || !can('content.write');
    const start = i.destination?.manual ? 'manual' : i.destination?.account_id ? `${i.destination.account_id}|${i.destination.target}` : '';
    const f = useForm({ title: i.title, body: i.body ?? '', link: m.link ?? '', image_url: m.image_url ?? '', scheduled_at: forInput(i.scheduled_at), meta_title: m.meta_title ?? '', meta_description: m.meta_description ?? '', hashtags: (m.hashtags ?? []).join(' '), place: start, privacy: m.video?.privacy ?? 'public', kids: m.video?.kids === true ? 'yes' : m.video?.kids === false ? 'no' : '', synthetic: !!m.video?.synthetic }, errors);
    const startFaqs: Faq[] = m.faqs ?? [];
    const [faqs, setFaqs] = useState(startFaqs);
    const startScenes: Scene[] = m.scenes ?? [];
    const [scenes, setScenes] = useState(startScenes);
    const startPoints: string[] = m.bullets ?? [];
    const [points, setPoints] = useState(startPoints.join('\n'));
    const [hidden, setHidden] = useState<string>(m.search_words ?? '');
    const [faqsOn, setFaqsOn] = useState(!m.faqs_off);
    const [answers, setAnswers] = useState<Record<number, 'yes' | 'no'>>({});
    const [wish, setWish] = useState('');
    const v = f.values;
    const film = !!m.video?.file;
    const filmed = film && (v.privacy !== m.video.privacy || v.synthetic !== !!m.video.synthetic || v.kids !== (m.video.kids === true ? 'yes' : m.video.kids === false ? 'no' : ''));
    // An AI film can arrive, or be replaced, while this page is open.
    useEffect(() => f.set('synthetic', !!m.video?.synthetic), [m.video?.file]);
    const moved = v.scheduled_at !== forInput(i.scheduled_at);
    const edited = filmed || points !== startPoints.join('\n') || hidden !== (m.search_words ?? '') || v.title !== i.title || v.body !== (i.body ?? '') || v.place !== start || v.link !== (m.link ?? '') || v.image_url !== (m.image_url ?? '') || v.meta_title !== (m.meta_title ?? '') || v.meta_description !== (m.meta_description ?? '') || v.hashtags !== (m.hashtags ?? []).join(' ') || Object.keys(answers).length > 0 || JSON.stringify(faqs) !== JSON.stringify(startFaqs) || JSON.stringify(scenes) !== JSON.stringify(startScenes) || faqsOn === !!m.faqs_off;
    const changed = edited || moved;
    const canMove = moved && !edited && !!v.scheduled_at && (i.status === 'review' || (['approved', 'scheduled'].includes(i.status) && can('approvals.review')));
    const body = () => {
        const [account, target] = v.place.split('|');
        return {
            title: v.title, body: v.body, link: v.link || null, image_url: v.image_url || null, scheduled_at: fromInput(v.scheduled_at), campaign_id: i.campaign_id, meta_title: v.meta_title || null, meta_description: v.meta_description || null, hashtags: v.hashtags.split(/\s+/).filter(Boolean),
            destination: v.place === 'manual' ? { manual: true } : target ? { account_id: Number(account), target } : null, ...(Object.keys(answers).length ? { answers } : {}), ...(product || webPage ? { faqs: faqs.filter((x) => x.question || x.answer), faqs_off: !faqsOn } : {}), ...(video ? { scenes } : {}), ...(market ? { bullets: points.split('\n').map((x) => x.trim()).filter(Boolean), search_words: hidden || null } : {}), ...(film ? { video: { privacy: v.privacy, kids: v.kids === '' ? null : v.kids === 'yes', synthetic: v.synthetic } } : {}),
        };
    };
    const save = (then?: () => void) => send({ method: 'PUT', path, body: body(), say: then ? undefined : 'Saved', then });
    const submit = () => { const go2 = () => send({ path: `${path}/send`, say: can('approvals.review') ? 'Ready for your approval' : 'Sent for approval' }); if (changed) save(go2); else go2(); };
    const remove = async () => { if ((await ask({ title: 'Delete this text?', text: 'It cannot be brought back.', action: 'Delete', danger: true })) !== null) send({ method: 'DELETE', path, then: () => go('/studio') }); };
    const open = i.open_approval;
    return (
        <Page title={i.title} back={outreach ? ['Lead Finder', '/leads'] : ['Marketing Studio', '/studio']} lead={<Row>{TYPES[i.type]}{m.language && <Pill tone="info">{m.language}</Pill>}<Status of={open?.status === 'waiting' ? 'waiting' : i.status} />{i.product && <Link className="link" to={`/products/${i.product.id}`}>{i.product.title}</Link>}{i.campaign && <Link className="link" to={`/campaigns/${i.campaign.id}`}>{i.campaign.name}</Link>}{m.language && i.parent_id && <Link className="link" to={`/studio/${i.parent_id}`}>Open the original</Link>}</Row>}
            actions={<><CopyButton value={`${v.title}\n\n${v.body}${v.hashtags ? `\n\n${v.hashtags}` : ''}${scenes.map((s, k) => `\n\n${k + 1}. ${s.seconds} seconds: ${s.picture}\n${s.words}`).join('')}`}>Copy text</CopyButton>{webPage && <CopyButton value={html(v.body, faqs)}>Copy for your website</CopyButton>}{!locked && !['review', 'approved', 'scheduled'].includes(i.status) && <Button kind="main" busy={now === `${path}/send`} onClick={submit}>Send for approval</Button>}{i.status === 'review' && <Button kind="main" to="/approvals">Decide now</Button>}</>}>
            {open?.status === 'waiting' && <Note tone="wait">Approved. It goes out after you connect {open.needs === 'store' ? 'your store' : PROVIDERS[open.needs ?? '']}. <Link className="font-bold underline" to={open.needs === 'store' ? '/connect' : `/connect/${open.needs}`}>Connect now</Link></Note>}
            {open?.status === 'failed' && <Note tone="bad">{open.error}</Note>}
            {i.status === 'published' && <Note tone="ok">Published {when(i.published_at)}. {i.external_url && <Out to={i.external_url}>See it online</Out>}{i.results && ` ${number(i.results.likes)} likes, ${number(i.results.comments)} comments${i.results.reach === null ? '' : `, seen by ${number(i.results.reach)}`}.`}</Note>}
            {!locked && ['review', 'approved', 'scheduled'].includes(i.status) && <Note>If you save a change, this needs approval again.{!product && !outreach && !market && ' A new date alone does not: press Move.'}</Note>}
            <Split side={
                <>
                    {market && i.market && <MarketCheck i={i} changed={changed} />}
                    {!outreach && !product && !market && (
                        <Card title="Where and when">
                            <fieldset disabled={locked} className="flex flex-col gap-3.5">
                                {i.provider ? (
                                    <Select label="Publish to" {...f.at('place')} options={[['', i.places.length ? 'My usual place' : `${PROVIDERS[i.provider]}, after I connect it`], ...i.places.map((p): [string, string] => [`${p.account_id}|${p.target}`, p.target.startsWith('ig:') ? p.name : `${PROVIDERS[p.provider]}: ${p.name}`]), ['manual', 'I will post it myself']]} hint={!i.places.length ? <Link className="link" to={`/connect/${i.provider}`}>Connect {PROVIDERS[i.provider]}</Link> : undefined} />
                                ) : i.auto ? <Note>This is an automatic e-mail. After approval, switch it on under <Link className="font-bold underline" to="/customers/automatic">Automatic e-mails</Link>.</Note> : <Mut>This text is for you to use. It is not published by the app.</Mut>}
                                {i.group && <Note>For the group <b>{i.group.name}</b>{i.group.people !== null && `: ${many(i.group.people, 'person', 'people')} would get it now`}. Only people who agreed get it.</Note>}
                                {film && <>
                                    <Select label="Who can see the video?" {...f.at('privacy')} options={[['public', 'Everyone'], ['unlisted', 'Only people with the link'], ['private', 'Only me']]} />
                                    <Select label="Is it made for children?" {...f.at('kids')} options={[['', 'Please choose'], ['no', 'No'], ['yes', 'Yes']]} hint="YouTube asks for this" />
                                    {m.video.ai ? <Mut small>This film was made by AI, and YouTube shows that to viewers.</Mut> : <Check label="It shows realistic scenes made or changed by AI" value={v.synthetic} onValue={(x) => f.set('synthetic', x)} />}
                                </>}
                                {i.provider && <><Field label="Link" type="url" {...f.at('link')} placeholder="https://" />{!film && <Field label="Address of the photo" type="url" {...f.at('image_url')} placeholder="https://" hint={i.type === 'pin' ? 'Every Pin needs a photo.' : undefined} />}</>}
                                <Field label="Date and time" type="datetime-local" {...f.at('scheduled_at')} hint={i.provider ? 'Leave empty to publish on approval' : 'Shows it in your calendar'} />
                                {canMove && !locked && <Button kind="main" busy={now === `${path}/move`} onClick={() => send({ path: `${path}/move`, body: { scheduled_at: fromInput(v.scheduled_at) }, say: 'Moved. No new approval needed.' })}>Move to this time</Button>}
                            </fieldset>
                            {/^https?:/.test(v.image_url) && <img src={v.image_url} alt="The photo for this text" referrerPolicy="no-referrer" className="bg-ground max-h-60 w-full rounded-lg object-contain" />}
                            {i.ai_picture && v.image_url === m.image_url && <span><Pill tone="info">Made by AI</Pill></span>}
                            {m.image_idea && <Mut small>Photo idea: {m.image_idea}</Mut>}
                        </Card>
                    )}
                    {video && (film || i.video?.ready || i.film) && i.status !== 'published' && <Film i={i} locked={locked} changed={changed} />}
                    {!outreach && !product && !market && !film && <Pictures i={i} locked={locked || i.status === 'scheduled'} changed={changed} />}
                    {translated && <Card title="How to use it"><Bullets items={['Copy the text into this language in your shop.', 'Your shop is not changed by the app.']} />{i.product && <Mut small>For {i.product.title}</Mut>}</Card>}
                    {i.type === 'blog_post' && (
                        <Card title="Sources">
                            {m.sources?.length ? <Rows>{m.sources.map((s: { title: string; url: string }) => <Line key={s.url} title={<Out to={s.url}>{s.title}</Out>} text={new URL(s.url).hostname} />)}</Rows> : <Mut>No page was used. The text only says what your own data shows.</Mut>}
                            {!!m.sources?.length && <Mut small>The AI read these pages for general knowledge. Open them and check what the text says.</Mut>}
                        </Card>
                    )}
                    <Card title="Check before it goes out">
                        {(i.warnings ?? []).map((w) => <Note key={w} tone="wait">{w}</Note>)}
                        {(i.questions ?? []).map((x, k) => { const a = answers[k] ?? x.answer; return (
                            <div key={k} className={`flex flex-col gap-2 rounded-xl p-3.5 ${a === 'yes' ? 'bg-ok-soft' : 'bg-wait-soft'}`}>
                                <span><b>Is this true?</b> {x.text}</span>
                                {!locked && <div className="flex gap-5"><Check radio name={`q${k}`} label="Yes" value={a === 'yes'} onValue={() => setAnswers({ ...answers, [k]: 'yes' })} /><Check radio name={`q${k}`} label="No, I corrected it" value={a === 'no'} onValue={() => setAnswers({ ...answers, [k]: 'no' })} /></div>}
                            </div>
                        ); })}
                        {!i.warnings?.length && !i.questions?.length && <Rows><Line title="No open questions" text="No word from your avoid list, no unproven fact"><Pill tone="ok">Good</Pill></Line></Rows>}
                    </Card>
                    {!outreach && !product && !market && ['approved', 'scheduled', 'published'].includes(i.status) && can('content.write') && (
                        <Card title="Use it again">
                            <Mut small>Reworks this approved text for another channel. Uses 1 AI credit and needs its own approval.</Mut>
                            <Row>{[['pin', 'Make a Pin'], ['email', 'Make an e-mail'], ['ad_copy', 'Make an ad'], ['social_caption', 'Make a post']].filter(([t]) => t !== i.type).map(([type, label]) => <Button key={type} disabled={busy} onClick={() => send({ path: '/content', body: { type, brief: i.title, product_id: i.product_id, campaign_id: i.campaign_id, parent_id: i.id }, then: (r) => go(`/studio/${r.id}`) })}>{label}</Button>)}</Row>
                            {i.status !== 'published' && <Button disabled={busy} onClick={() => send({ path: `${path}/posted`, say: 'Marked as posted' })}>I posted it myself</Button>}
                        </Card>
                    )}
                </>
            }>
                <Card title="Text">
                    <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save(); }}>
                        <fieldset disabled={locked} className="flex flex-col gap-4">
                            <Field label={outreach ? 'Subject' : 'Title'} {...f.at('title')} hint={listing ? `${v.title.length} characters. Best between 20 and 70.` : i.market ? `${v.title.length} of ${i.market.rules.title} characters` : undefined} required />
                            {!!i.market?.rules.bullets && <Area label="Short points, one per line" rows={7} value={points} onValue={setPoints} error={Object.entries(errors).find(([k]) => k.startsWith('bullets'))?.[1]} hint={`${points.split('\n').filter((x) => x.trim()).length} of ${i.market.rules.bullets}. Each at most ${i.market.rules.bullet} characters.`} />}
                            <Area label={product || market ? 'Description' : 'Text'} rows={webPage ? 22 : 10} {...f.at('body')} hint={webPage ? 'A line that starts with ## is a heading.' : video ? 'This is posted with the video.' : listing ? `${v.body.length} characters. Best 150 or more.` : undefined} />
                            {!!i.market?.rules.words && <Area label="Hidden search words" rows={2} value={hidden} onValue={setHidden} error={errors.search_words} hint={`${new TextEncoder().encode(hidden).length} of ${i.market.rules.words}. Words that are already in the title are not needed.`} />}
                            {(product || webPage) && <><Field label="Title for Google" {...f.at('meta_title')} hint={`${v.meta_title.length} of 60 characters`} /><Area label="Description for Google" rows={2} {...f.at('meta_description')} hint={`${v.meta_description.length} of 155 characters`} /></>}
                            {['social_caption', 'pin', 'video_script'].includes(i.type) && <Field label="Hashtags" {...f.at('hashtags')} />}
                        </fieldset>
                        {!locked && <Row><Button submit busy={busy && now === path} disabled={!changed}>Save</Button><Button kind="danger" onClick={() => void remove()}>Delete</Button></Row>}
                    </form>
                </Card>
                {video && <Scenes list={scenes} set={setScenes} locked={locked} errors={errors} name={i.title} />}
                {(product || webPage) && <Faqs list={faqs} set={setFaqs} on={faqsOn} setOn={listing ? setFaqsOn : undefined} locked={locked} errors={errors} />}
                {!locked && !outreach && !translated && i.status !== 'scheduled' && (
                    <Card title="Not what you wanted?">
                        <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); send({ path: `${path}/rewrite`, body: { wish: wish || null }, say: 'Written again', then: () => setWish('') }); }}>
                            {!listing && !market && <Field label="What should be different? (optional)" value={wish} onValue={setWish} placeholder="Shorter, and mention free delivery" />}
                            <Button submit busy={now === `${path}/rewrite`}>Write it again</Button>
                            <Mut small>Uses {many(CREDITS[i.type] ?? 1, 'AI credit')} and replaces the text above. The old text is kept under Earlier versions.</Mut>
                        </form>
                    </Card>
                )}
                {!outreach && !market && (i.translations.length > 0 || (['approved', 'scheduled', 'published'].includes(i.status) && can('content.write'))) && <Translate i={i} />}
                {i.prompt_version && can('content.write') && <Rate key={i.prompt_version + String(i.rating?.good)} i={i} />}
                <Comments i={i} />
                {i.versions.length > 0 && <Versions i={i} locked={locked} changed={changed} />}
            </Split>
        </Page>
    );
}

/** How well the text fits the marketplace, counted without AI. */
function MarketCheck({ i, changed }: { i: Item; changed: boolean }) {
    const { can } = useMe();
    const m = i.market!;
    return (
        <>
            <Card title={<>{m.name}: <Score n={m.score} /></>}>
                <Rows>{m.checks.map((c) => <Line key={c.label} title={c.label} text={c.text}><Pill tone={c.passed ? 'ok' : 'wait'}>{c.passed ? 'Good' : 'To do'}</Pill></Line>)}</Rows>
                <Mut small>{changed ? 'Save to check your changes. ' : ''}These are usual limits. {m.name} decides in the end.</Mut>
            </Card>
            {m.words.length > 0 && <Card title="Words buyers use"><Row>{m.words.map((w) => <Pill key={w.word} tone={w.used ? 'ok' : 'off'}>{w.word}</Pill>)}</Row><Mut small>Green words are in the text. They come from your research and were not measured by {m.name}.</Mut></Card>}
            {i.status === 'approved' && can('data.export') && <Card title="Put it online"><Mut>Download all approved texts for {m.name} as a file, or copy this one into your listing there.</Mut><Button kind="main" href={download(`/catalogue/export?market=${i.channel}`)}>Download the file</Button></Card>}
        </>
    );
}

/** The finished film. It travels in small parts, so a weak line or a strict server is no problem. */
function Film({ i, locked, changed }: { i: Item; locked: boolean; changed: boolean }) {
    const client = useQueryClient();
    const { send, busy } = useSend();
    const [done, setDone] = useState<number | null>(null);
    const [problem, setProblem] = useState('');
    const film = i.meta?.video?.file ? i.meta.video : null;
    const making = i.film?.state?.status === 'making';
    const upload = async (file: File | null) => {
        if (!file) return;
        setProblem('');
        if (file.size > i.video!.max_mb * 1048576) return setProblem(`This file is too large. At most ${i.video!.max_mb} MB are possible.`);
        setDone(0);
        try {
            for (let at = 0; at < file.size; at += i.video!.part) {
                await api('POST', `/content/${i.id}/video?start=${at}&total=${file.size}&name=${encodeURIComponent(file.name.slice(-120))}`, file.slice(at, at + i.video!.part));
                setDone(Math.min(1, (at + i.video!.part) / file.size));
            }
            await client.invalidateQueries();
            toast('The video is here');
        } catch (e) {
            setProblem(e instanceof Error ? e.message : 'The upload did not work. Try again.');
        }
        setDone(null);
    };
    const remove = async () => { if ((await ask({ title: 'Remove this video?', text: 'The file is deleted here. Your script stays.', action: 'Remove', danger: true })) !== null) send({ method: 'DELETE', path: `/content/${i.id}/video`, say: 'Removed' }); };
    return (
        <Card title="Your finished video">
            {film ? <p className="break-words"><b>{film.name}</b><br />{number(Math.max(1, Math.round(film.size / 1048576)))} MB. It is deleted here once it is online.</p> : !making && <Mut>{i.film ? 'Film the scenes yourself, or let AI make a short film.' : 'Film the scenes, then add the file.'} {i.video?.ready ? 'After approval it goes to your YouTube channel.' : i.video ? 'Connect YouTube to publish it from here.' : 'You can download it and post it yourself.'}</Mut>}
            {film && <video key={film.file} controls playsInline preload="metadata" src={download(`/content/${i.id}/video`)} className="bg-ground max-h-[420px] w-full rounded-lg" />}
            {film?.ai && <Row><Pill tone="info">Made by AI</Pill><a className="link" href={download(`/content/${i.id}/video`)} download={film.name}>Download</a></Row>}
            {making && <Note><b>Your film is being made.</b> This takes some minutes. You can leave this page, and we tell you when it is ready.</Note>}
            {problem && <Note tone="bad">{problem}</Note>}
            {done !== null ? <><Bar label="Uploading" value={done} max={1} text={`${Math.round(done * 100)}%`} /><Mut small>Keep this page open.</Mut></>
                : !locked && !making && i.video && (i.video.ready || film) && (changed ? <Mut small>Save your changes first. Then you can add a file.</Mut> : <Files key={film?.file ?? ''} label={film ? 'Use another file' : 'Video file'} accept="video/*" hint={`MP4, MOV or WebM, at most ${i.video!.max_mb} MB`} onFile={(x) => void upload(x)} />)}
            {film && !locked && !making && done === null && <Button kind="danger" busy={busy} onClick={() => void remove()}>Remove the video</Button>}
            {i.film && !locked && !making && done === null && <AiFilm i={i} film={i.film} again={!!film} changed={changed} />}
        </Card>
    );
}

/** A short film from a description and the photo of the product. */
function AiFilm({ i, film, again, changed }: { i: Item; film: NonNullable<Item['film']>; again: boolean; changed: boolean }) {
    const { send, busy, errors } = useSend();
    const last = film.state;
    const [open, setOpen] = useState(last?.status === 'failed');
    const f = useForm({ idea: last?.idea ?? film.idea, shape: last?.shape ?? 'tall', seconds: String(last?.seconds ?? 5), photo: film.photo && (last?.photo ?? true) }, errors);
    const v = f.values;
    const price = (s: number) => many((s / 5) * film.credits, 'credit', 'credits');
    const make = async () => {
        if (again && (await ask({ title: 'Make a new film?', text: 'It takes the place of the video that is here now.', action: 'Make it' })) === null) return;
        send({ path: `/content/${i.id}/film`, body: { ...v, seconds: Number(v.seconds) }, say: 'Your film is being made' });
    };
    return (
        <div className="border-line flex flex-col gap-3.5 border-t pt-4">
            {last?.status === 'failed' && <Note tone="bad">{last.error} Your credits are back.</Note>}
            {!open ? <><Button onClick={() => setOpen(true)}>{again ? 'Make another film with AI' : 'Make a film with AI'}</Button><Mut small>From {price(5)}</Mut></>
                : changed ? <Mut small>Save your changes first. Then you can make a film.</Mut> : (
                    <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); void make(); }}>
                        <Area label="What should be seen?" rows={4} maxLength={1000} {...f.at('idea')} hint="One or two simple scenes work best. Films have no speech and no words on them." required />
                        <Select label="Shape" {...f.at('shape')} options={[['tall', 'Tall, for phones and Shorts'], ['wide', 'Wide, for YouTube and websites']]} />
                        <Select label="Length" {...f.at('seconds')} options={[5, 10, 15].map((s): [string, string] => [String(s), `${s} seconds, ${price(s)}`])} />
                        {film.photo && <Check label="Use the photo of my product" hint="So the film shows the real product" value={v.photo} onValue={(x) => f.set('photo', x)} />}
                        <Mut small>AI can get details wrong. Watch the film and confirm that it is honest before it goes out.</Mut>
                        <Row><Button submit kind="main" busy={busy}>Make the film</Button><Button onClick={() => setOpen(false)}>Cancel</Button></Row>
                    </form>
                )}
        </div>
    );
}

const safe = (t: string) => t.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
/** Plain text with "## " headings, as code for the editor of a shop or blog. */
function html(body: string, faqs: Faq[]): string {
    const parts: string[] = [];
    let text: string[] = [];
    const close = () => { if (text.length) parts.push(`<p>${text.map(safe).join('<br>')}</p>`); text = []; };
    for (const line of body.split('\n').map((x) => x.trim())) {
        if (line.startsWith('## ')) { close(); parts.push(`<h2>${safe(line.slice(3))}</h2>`); } else if (line) text.push(line); else close();
    }
    close();
    return [...parts, ...(faqs.length ? ['<h2>Common questions</h2>', ...faqs.map((f) => `<h3>${safe(f.question)}</h3>\n<p>${safe(f.answer)}</p>`)] : [])].join('\n');
}

const clock = (n: number) => `00:${String(Math.floor(n / 60)).padStart(2, '0')}:${String(n % 60).padStart(2, '0')},000`;
/** The parts of a video. What is said also becomes the subtitles. */
function Scenes({ list, set, locked, errors, name }: { list: Scene[]; set: (l: Scene[]) => void; locked: boolean; errors: Record<string, string>; name: string }) {
    const change = (k: number, patch: Partial<Scene>) => set(list.map((x, i) => (i === k ? { ...x, ...patch } : x)));
    const starts = list.map((_, k) => list.slice(0, k).reduce((n, s) => n + (s.seconds || 0), 0));
    const total = list.reduce((n, s) => n + (s.seconds || 0), 0);
    const subtitles = () => {
        const text = list.map((s, k) => ({ ...s, from: starts[k] })).filter((s) => s.words.trim()).map((s, k) => `${k + 1}\n${clock(s.from)} --> ${clock(s.from + s.seconds)}\n${s.words.trim()}\n`).join('\n');
        const a = Object.assign(document.createElement('a'), { href: URL.createObjectURL(new Blob([text], { type: 'text/plain' })), download: `${name.replace(/[^\p{L}\p{N}]+/gu, '-').slice(0, 60) || 'video'}.srt` });
        a.click();
        URL.revokeObjectURL(a.href);
    };
    return (
        <Card title={`Scenes, ${many(total, 'second')}`} action={list.some((s) => s.words.trim()) && <Button onClick={subtitles}>Save subtitles</Button>}>
            <Mut>Film one scene after the other. Most video apps can open the subtitles file.</Mut>
            <fieldset disabled={locked} className="flex flex-col gap-4">
                {list.map((s, k) => {
                    const fast = s.words.trim().split(/\s+/).filter(Boolean).length > s.seconds * 3;
                    return (
                        <div key={k} className="border-line flex flex-col gap-2.5 rounded-lg border p-3.5">
                            <Row between><b>Scene {k + 1}, {starts[k]} to {starts[k] + (s.seconds || 0)} seconds</b>{!locked && <Button onClick={() => set(list.filter((_, i) => i !== k))} label={`Remove scene ${k + 1}`}>Remove</Button>}</Row>
                            <Field label="Seconds" type="number" min={1} max={60} value={s.seconds || ''} onValue={(x) => change(k, { seconds: Number(x) })} error={errors[`scenes.${k}.seconds`]} />
                            <Area label="What you see" rows={2} value={s.picture} onValue={(picture) => change(k, { picture })} />
                            <Area label="What is said" rows={2} value={s.words} onValue={(words) => change(k, { words })} hint={fast ? 'This is a lot to say in such a short time.' : undefined} />
                        </div>
                    );
                })}
                {!locked && list.length < 12 && <Button onClick={() => set([...list, { seconds: 5, picture: '', words: '' }])}>Add a scene</Button>}
            </fieldset>
            {!locked && <Mut small>Press Save above to keep your changes.</Mut>}
        </Card>
    );
}

/** What the writer's customers think of the text. The AI avoids the same problem next time. */
function Rate({ i }: { i: Item }) {
    const { send, busy, errors } = useSend();
    const [open, setOpen] = useState(false);
    const [why, setWhy] = useState<string[]>(i.rating?.reasons ?? []);
    const [note, setNote] = useState(i.rating?.note ?? '');
    const path = `/content/${i.id}/rating`;
    return (
        <Card title="Did the AI do well?">
            {i.rating && !open && <Mut>You said: {i.rating.good ? 'good' : 'not good'}. Thank you.</Mut>}
            {open ? (
                <form className="flex flex-col gap-3" onSubmit={(e) => { e.preventDefault(); send({ path, body: { good: false, reasons: why, note: note || null }, say: 'Thank you. The next texts avoid it.', then: () => setOpen(false) }); }}>
                    {Object.entries(REASONS).map(([k, t]) => <Check key={k} label={t} value={why.includes(k)} onValue={(on) => setWhy(on ? [...why, k] : why.filter((x) => x !== k))} />)}
                    <Field label="What should be better? (optional)" value={note} onValue={setNote} error={errors.note} placeholder="Do not start with a question" />
                    <Row><Button submit kind="main" busy={busy}>Send</Button><Button onClick={() => setOpen(false)}>Cancel</Button></Row>
                </form>
            ) : <Row><Button disabled={busy} onClick={() => send({ path, body: { good: true }, say: 'Thank you' })}>Good</Button><Button onClick={() => setOpen(true)}>Not good</Button></Row>}
        </Card>
    );
}

/** The same text for other countries. The original stays as it is. */
function Translate({ i }: { i: Item }) {
    const go = useNavigate();
    const { can } = useMe();
    const { send, busy } = useSend<{ id: number }>();
    const left = LANGUAGES.filter((l) => l !== i.meta?.language && !i.translations.some((t) => t.language === l && t.status !== 'rejected'));
    const [to, setTo] = useState('');
    const ready = ['approved', 'scheduled', 'published'].includes(i.status) && can('content.write');
    return (
        <Card title="Other languages">
            {i.translations.length > 0 && <Rows>{i.translations.map((t) => <Line key={t.id} title={t.language} text={t.title}><Status of={t.status} /><Button to={`/studio/${t.id}`} label={`Open the text in ${t.language}`}>Open</Button></Line>)}</Rows>}
            {ready && (
                <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); send({ path: `/content/${i.id}/translate`, body: { language: to }, then: (r) => go(`/studio/${r.id}`) }); }}>
                    <Select label="Translate into" value={to} onValue={setTo} options={[['', 'Choose a language'], ...left.map((l): [string, string] => [l, l])]} />
                    <Button submit busy={busy} disabled={!to}>Translate</Button>
                    <Mut small>Uses 1 AI credit and makes a new draft. Let somebody who speaks the language read it before you use it.</Mut>
                </form>
            )}
        </Card>
    );
}

/** Remarks for the team. They are never published. */
function Comments({ i }: { i: Item }) {
    const { can, user } = useMe();
    const { send, busy, errors } = useSend();
    const [text, setText] = useState('');
    const path = `/content/${i.id}/comments`;
    return (
        <Card title={i.comments.length ? `Comments (${i.comments.length})` : 'Comments'}>
            {i.comments.length > 0 && <Rows>{i.comments.map((c) => (
                <Line key={c.id} title={<span className="font-normal break-words whitespace-pre-wrap">{c.text}</span>} text={`${c.by ?? 'Someone who left'}, ${when(c.created_at)}`}>
                    {(c.user_id === user.id || can('approvals.review')) && <Button disabled={busy} onClick={() => send({ method: 'DELETE', path: `${path}/${c.id}`, say: 'Comment deleted' })} label={`Delete the comment: ${c.text.slice(0, 40)}`}>Delete</Button>}
                </Line>
            ))}</Rows>}
            <form className="flex flex-col gap-3" onSubmit={(e) => { e.preventDefault(); send({ path, body: { text }, say: 'Comment added', then: () => setText('') }); }}>
                <Area label="Write to your team" rows={2} value={text} onValue={setText} error={errors.text} hint="Only your team sees this. The writer gets an e-mail." />
                <Button submit busy={busy} disabled={!text.trim()}>Add comment</Button>
            </form>
        </Card>
    );
}

const WHY: Record<string, string> = { edit: 'changed it', rewrite: 'had it written again', restore: 'put an older version back' };
function Versions({ i, locked, changed }: { i: Item; locked: boolean; changed: boolean }) {
    const { send, busy } = useSend();
    const restore = async (v: Version) => {
        const sure = await ask({ title: 'Use this version again?', text: `${changed ? 'Your unsaved changes are lost. ' : ''}The text of today is kept as a version too.${['review', 'approved', 'scheduled'].includes(i.status) ? ' It needs approval again.' : ''}`, action: 'Use this version' });
        if (sure !== null) send({ path: `/content/${i.id}/versions/${v.id}/restore`, say: 'The earlier text is back' });
    };
    return (
        <More title={`Earlier versions (${i.versions.length})`}>
            {i.versions.map((v) => (
                <Card key={v.id} title={v.title} action={!locked && <Button disabled={busy} onClick={() => void restore(v)} label={`Use the version “${v.title}” from ${when(v.created_at)}`}>Use this version</Button>}>
                    <Mut small>Until {when(v.created_at)}, when {v.by ?? 'someone'} {WHY[v.reason] ?? 'changed it'}.</Mut>
                    {v.body && <div className="bg-ground max-h-60 overflow-y-auto rounded-lg p-3.5 break-words whitespace-pre-wrap">{v.body}</div>}
                    {v.meta?.meta_title && <Mut small>Title for Google: {v.meta.meta_title}</Mut>}
                    {v.meta?.meta_description && <Mut small>Description for Google: {v.meta.meta_description}</Mut>}
                    {v.meta?.hashtags && <Mut small>{v.meta.hashtags.join(' ')}</Mut>}
                    {v.meta?.faqs && <Mut small>{v.meta.faqs.length} common questions</Mut>}
                </Card>
            ))}
        </More>
    );
}

type Faq = { question: string; answer: string };
function Faqs({ list, set, on, setOn, locked, errors }: { list: Faq[]; set: (l: Faq[]) => void; on: boolean; setOn?: (v: boolean) => void; locked: boolean; errors: Record<string, string> }) {
    const change = (k: number, patch: Partial<Faq>) => set(list.map((x, i) => (i === k ? { ...x, ...patch } : x)));
    return (
        <Card title="Common questions">
            <Mut>People read these below the text. Every answer must be true.</Mut>
            <fieldset disabled={locked} className="flex flex-col gap-4">
                {list.map((x, k) => (
                    <div key={k} className="border-line flex flex-col gap-2.5 rounded-lg border p-3.5">
                        <Field label={`Question ${k + 1}`} value={x.question} onValue={(question) => change(k, { question })} error={errors[`faqs.${k}.question`]} />
                        <Area label="Answer" rows={2} value={x.answer} onValue={(answer) => change(k, { answer })} error={errors[`faqs.${k}.answer`]} />
                        {!locked && <Button onClick={() => set(list.filter((_, i) => i !== k))} label={`Remove question ${k + 1}`}>Remove</Button>}
                    </div>
                ))}
                {!locked && list.length < 10 && <Button onClick={() => set([...list, { question: '', answer: '' }])}>Add a question</Button>}
                {list.length > 0 && setOn && <Check label="Put them on the product page" hint="Added below the description when the listing is approved" value={on} onValue={setOn} />}
            </fieldset>
            {!locked && <Mut small>Press Save above to keep your changes.</Mut>}
        </Card>
    );
}

const SIZES: Record<string, string> = { '1080x1080': 'Square post', '1080x1350': 'Tall post', '1080x1920': 'Story', '1000x1500': 'Pin', '1200x630': 'Link and e-mail' };
function Pictures({ i, locked, changed }: { i: Item; locked: boolean; changed: boolean }) {
    const { send, now } = useSend();
    const { has } = useMe();
    const [idea, setIdea] = useState<string>(i.meta?.image_idea ?? '');
    const path = `/content/${i.id}/picture`;
    const photo = i.meta?.image_url && !/\/media\//.test(i.meta.image_url) ? i.meta.image_url : i.product?.images?.[0];
    const last = i.pictures[0];
    const make = (body: object, say: string) => { if (changed) return toast('Save your changes first.', 'bad'); send({ path, body, say }); };
    if (locked && !last) return null;
    return (
        <Card title="Pictures">
            {last && (
                <>
                    <span><Pill tone={last.source === 'ai' ? 'info' : 'ok'}>{last.source === 'ai' ? 'Made by AI' : 'From your photo'}</Pill></span>
                    <ul className="flex flex-col gap-1.5">{Object.entries(last.sizes).map(([size, url]) => <li key={size} className="flex flex-wrap justify-between gap-2"><Out to={url}>{SIZES[size] ?? size}</Out><span className="text-mut text-sm">{size.replace('x', ' × ')}</span></li>)}</ul>
                    <Mut small>The size that fits this text is already chosen.</Mut>
                </>
            )}
            {!locked && (
                <>
                    {has('files') && <PickFile busy={now === path} pick={(file) => make({ file }, 'The picture is in the text')} />}
                    {photo && <><Button busy={now === path} onClick={() => make({ photo }, 'Every size is ready')}>Make every size from my photo</Button><Mut small>Free. Nothing in the photo is changed.</Mut></>}
                    {i.can_make_pictures ? (
                        <form className="flex flex-col gap-3" onSubmit={(e) => { e.preventDefault(); make({ idea }, 'The picture is ready'); }}>
                            <Area label="Or describe a new picture" rows={2} value={idea} onValue={setIdea} placeholder="A blue scarf on a wooden chair by a window" />
                            <Button submit busy={now === path} disabled={!idea.trim()}>Make it with AI</Button>
                            <Mut small>Uses {i.picture_credits} AI credits and can take a minute. An AI picture is not a photo of your product, so you confirm that it is honest before it goes out.</Mut>
                        </form>
                    ) : <Mut small>AI pictures are not switched on by your provider yet.</Mut>}
                </>
            )}
        </Card>
    );
}

/* ---------- campaigns ---------- */
type CampaignRow = { id: number; name: string; channel: string; objective: string; status: string; content_items_count: number; published_count: number } & Goal;
type Goal = { starts_on: string | null; ends_on: string | null; target_metric: string | null; target_value: string | null; progress: { value: number | null; source: string | null; currency: string | null } | null };
const TARGETS: Record<string, string> = { visits: 'Visits', clicks: 'Clicks', conversions: 'Orders or other goals', revenue: 'Sales in money', opens: 'E-mails opened' };
const dates = (c: Goal) => (c.starts_on && c.ends_on ? `${day(c.starts_on)} to ${day(c.ends_on)}` : c.starts_on ? `From ${day(c.starts_on)}` : c.ends_on ? `Until ${day(c.ends_on)}` : '');
const reached = (c: Goal, n: number) => (c.target_metric === 'revenue' && c.progress?.currency ? money(n, c.progress.currency) : number(n));
type FullCampaign = { id: number; name: string; channel: string; objective: string; status: string; budget_limit: string | null; currency: string; landing_url: string | null; utm: { source?: string; medium?: string; campaign?: string } | null; plan: string[] | null; tracking_link: string | null; content: Small[]; results: { id: number; source: string; figures: Record<string, any>; created_at: string }[] } & Goal;
const CHANNELS: [string, string][] = ['Facebook', 'Pinterest', 'E-mail', 'Instagram', 'Google', 'Other'].map((c) => [c, c]);

export function Campaigns() {
    const { can } = useMe();
    const go = useNavigate();
    const goal = useGoal();
    const q = useGet<CampaignRow[]>('/campaigns');
    const [adding, setAdding] = useState(false);
    const { send, busy, errors } = useSend();
    const f = useForm({ name: '', channel: 'Facebook', objective: '', landing_url: '' }, errors);
    return (
        <Page title="Campaigns" lead="Group texts around one goal and see what it brought." actions={can('content.write') && <Button kind="main" onClick={() => setAdding(!adding)}>New campaign</Button>}
            agent={goal.can ? { text: 'Say what you want to reach. The agent plans the campaign and writes the texts.', action: 'Plan a campaign for me', busy: goal.busy, onClick: () => goal.ask('Plan one campaign for my best product and write the posts for it') } : null}>
            <AreaTabs area="campaigns" open="/campaigns" />
            <How steps={['Name one goal, one channel and the page people should land on.', 'Add texts for it.', 'Use the tracking link in your posts. The results then appear here.']} />
            {adding && (
                <Card title="New campaign">
                    <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ path: '/campaigns', body: { ...v, landing_url: v.landing_url || null }, then: (c) => go(`/campaigns/${c.id}`) }))}>
                        <Grid min={240}><Field label="Name" {...f.at('name')} required autoFocus /><Select label="Channel" {...f.at('channel')} options={CHANNELS} /><Field label="Landing page" type="url" {...f.at('landing_url')} placeholder="https://" /></Grid>
                        <Field label="Goal" {...f.at('objective')} placeholder="20 orders of the table runner" required />
                        <Row><Button submit kind="main" busy={busy}>Create</Button><Button onClick={() => setAdding(false)}>Cancel</Button></Row>
                    </form>
                </Card>
            )}
            <Card><Load q={q}>{(list) => <Table head={['Campaign', 'Channel', 'Goal', 'Dates', 'Texts', 'Status', '']} empty="No campaigns yet." rows={list.map((c) => [c.name, c.channel, <>{c.objective}{c.target_metric && <span className="text-mut block text-sm">{TARGETS[c.target_metric]}: {reached(c, c.progress?.value ?? 0)} of {reached(c, Number(c.target_value))}</span>}</>, dates(c), `${c.published_count} of ${c.content_items_count} published`, <Status of={c.status} />, <Button to={`/campaigns/${c.id}`} label={`Open ${c.name}`}>Open</Button>])} />}</Load></Card>
        </Page>
    );
}

export function Campaign() {
    const { id } = useParams();
    const q = useGet<FullCampaign>(`/campaigns/${id}`);
    return <Load q={q}>{(c) => <CampaignPage key={c.id} c={c} />}</Load>;
}

/** The same campaign again, for another season or channel. */
function CopyCampaign({ c, close }: { c: FullCampaign; close: () => void }) {
    const go = useNavigate();
    const { send, busy, errors } = useSend<{ id: number }>();
    const f = useForm({ name: `${c.name} 2`.slice(0, 120), texts: true }, errors);
    return (
        <Card title="Copy this campaign">
            <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ path: `/campaigns/${c.id}/copy`, body: v, say: 'Copied', then: (r) => go(`/campaigns/${r.id}`) }))}>
                <Field label="Name of the new campaign" {...f.at('name')} required autoFocus />
                <Check label="Copy its texts too" hint="They become drafts and need approval again. Pictures and dates are not copied." {...f.at('texts')} />
                <Row><Button submit kind="main" busy={busy}>Copy</Button><Button onClick={close}>Cancel</Button></Row>
            </form>
        </Card>
    );
}

function CampaignPage({ c }: { c: FullCampaign }) {
    const go = useNavigate();
    const { can } = useMe();
    const { send, busy, errors } = useSend();
    const path = `/campaigns/${c.id}`;
    const [copying, setCopying] = useState(false);
    const f = useForm({ name: c.name, channel: c.channel, objective: c.objective, status: c.status, budget_limit: c.budget_limit ?? '', landing_url: c.landing_url ?? '', starts_on: c.starts_on ?? '', ends_on: c.ends_on ?? '', target_metric: c.target_metric ?? '', target_value: c.target_value ? String(Number(c.target_value)) : '', source: c.utm?.source ?? '', medium: c.utm?.medium ?? '', campaign: c.utm?.campaign ?? '' }, errors);
    const remove = async () => { if ((await ask({ title: `Delete “${c.name}”?`, text: 'Its texts stay in the studio.', action: 'Delete', danger: true })) !== null) send({ method: 'DELETE', path, then: () => go('/campaigns') }); };
    return (
        <Page title={c.name} back={['Campaigns', '/campaigns']} lead={[`${c.channel}. ${c.objective}`, dates(c)].filter(Boolean).join(' · ')} actions={can('content.write') && <><Button onClick={() => setCopying(!copying)}>Copy</Button><Button kind="main" to={`/studio/new?campaign=${c.id}`}>Add a text</Button></>}>
            {copying && <CopyCampaign c={c} close={() => setCopying(false)} />}
            <Split side={
                <>
                    {!!c.plan?.length && <Card title="Plan"><Bullets items={c.plan} /></Card>}
                    <Card title="Texts">{c.content.length ? <Rows>{c.content.map((i) => <Line key={i.id} title={<Link className="link" to={`/studio/${i.id}`}>{i.title}</Link>} text={`${TYPES[i.type]}${i.scheduled_at ? `, ${when(i.scheduled_at)}` : ''}`}><Status of={i.status} /></Line>)}</Rows> : <Mut>None yet.</Mut>}</Card>
                    <CampaignTests id={c.id} />
                </>
            }>
                <Card title="Results, last 30 days">
                    {c.target_metric && <Bar label={`Target: ${TARGETS[c.target_metric].toLowerCase()}`} value={c.progress?.value ?? 0} max={Number(c.target_value)} text={`${reached(c, c.progress?.value ?? 0)} of ${reached(c, Number(c.target_value))}`} color={(c.progress?.value ?? 0) >= Number(c.target_value) ? 'bg-ok' : undefined} />}
                    {c.target_metric && <Mut small>{c.progress?.source ? `Counted by ${FIGURES[c.progress.source] ?? c.progress.source}. Accounts only report the last 30 days.` : 'No connected account reports this yet.'}</Mut>}
                    <Table head={['Source', 'What it reports']} rows={c.results.map((r) => [FIGURES[r.source] ?? r.source, figures(r.figures)])} empty="No results yet." />
                    <Mut small>Shown when a connected account reports a campaign with this name.{c.results[0] && ` Read ${when(c.results[0].created_at)}.`}</Mut>
                </Card>
                {c.tracking_link && <Card title="Tracking link"><CopyLine label="Use this link in every post" value={c.tracking_link} /></Card>}
                {can('content.write') && (
                    <Card title="Details">
                        <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ method: 'PUT', path, body: { name: v.name, channel: v.channel, objective: v.objective, status: v.status, budget_limit: v.budget_limit || null, landing_url: v.landing_url || null, starts_on: v.starts_on || null, ends_on: v.ends_on || null, target_metric: v.target_metric || null, target_value: v.target_metric ? v.target_value || null : null, utm: { source: v.source || null, medium: v.medium || null, campaign: v.campaign || null } }, say: 'Saved' }))}>
                            <Grid min={220}>
                                <Field label="Name" {...f.at('name')} required />
                                <Select label="Channel" {...f.at('channel')} options={CHANNELS.some(([k]) => k === c.channel) ? CHANNELS : [[c.channel, c.channel], ...CHANNELS]} />
                                <Select label="Status" {...f.at('status')} options={[['planning', 'Planning'], ['active', 'Active'], ['paused', 'Paused'], ['finished', 'Finished']]} />
                                <Field label="Budget note (₹)" type="number" min={0} {...f.at('budget_limit')} hint="A reminder for you. The app never changes ad spend." />
                            </Grid>
                            <Field label="Goal" {...f.at('objective')} required />
                            <Grid min={180}>
                                <Field label="First day" type="date" {...f.at('starts_on')} />
                                <Field label="Last day" type="date" {...f.at('ends_on')} />
                                <Select label="What do you want to reach?" {...f.at('target_metric')} options={[['', 'No target'], ...Object.entries(TARGETS)]} />
                                {f.values.target_metric && <Field label="How many?" type="number" min={0} step="any" {...f.at('target_value')} hint={f.values.target_metric === 'revenue' ? 'In the currency of your Google Analytics' : undefined} required />}
                            </Grid>
                            <Mut small>On the first day a planned campaign becomes active, and after the last day it is finished. Posts still go out at their own time, and ads are never changed.</Mut>
                            <Field label="Landing page" type="url" {...f.at('landing_url')} placeholder="https://" />
                            <Grid min={180}><Field label="Source in the link" {...f.at('source')} /><Field label="Medium in the link" {...f.at('medium')} /><Field label="Name in the link" {...f.at('campaign')} /></Grid>
                            <Row><Button submit kind="main" busy={busy}>Save</Button><Button kind="danger" onClick={() => void remove()}>Delete</Button></Row>
                        </form>
                    </Card>
                )}
            </Split>
        </Page>
    );
}
