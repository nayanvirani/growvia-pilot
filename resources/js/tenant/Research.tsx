import { useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { lines, useForm } from '../lib/form';
import { day, many, when } from '../lib/format';
import { Area, Bullets, Button, Card, Check, CopyButton, Field, Grid, How, Line, Load, More, Mut, Note, Out, Page, Pill, Row, Rows, Split, Table, Tabs } from '../lib/ui';
import { useMe } from './me';
import { useGoal } from './shared';

type Project = { id: number; title: string; category: string; country: string; status: string; researched_at: string | null; repeat_at: string | null };
type Findings = {
    summary: string; keywords: { theme: string; intent: string; words: string[] }[]; competitors: { source_index: number; promises: string; leaves_out: string; confidence: string }[];
    ideas: { idea: string; why: string; confidence: string }[]; seasons: { idea: string; confidence: string }[]; caveats: string[];
};
type List = { projects: Project[]; can_search: boolean; category: string | null; country: string; ideas: string[] };
const STATE: Record<string, [string, 'ok' | 'info' | 'bad' | 'off']> = { complete: ['Finished', 'ok'], running: ['Working', 'info'], failed: ['Did not work', 'bad'], draft: ['Not run yet', 'off'] };

export function Research() {
    const { can } = useMe();
    const q = useGet<List>('/research');
    const goal = useGoal();
    return (
        <Page title="Research Lab" lead="Learn about a market from public pages. Every finding shows its source." actions={can('content.write') && <Button kind="main" to="/research/new">Ask a question</Button>}
            agent={goal.can && q.data?.category ? { text: `The agent can compare shops that sell ${q.data.category} and turn what it finds into posts.`, action: 'Research my market', busy: goal.busy, onClick: () => goal.ask('Research my market, then write posts from the best ideas') } : null}>
            <How steps={['Pick a question, or type your own.', 'The app finds and reads up to 5 public pages.', 'Turn an idea into a task or a post.']} />
            <Tabs items={[['Questions', '/research', true], ['Keywords', '/research/keywords', false]]} />
            <Load q={q}>
                {(d) => (
                    <Card title="Your questions">
                        <Table head={['Question', 'Market', 'Status', 'Last run', '']} empty="Nothing asked yet." rows={d.projects.map((p) => { const [text, tone] = STATE[p.status] ?? STATE.draft; return [<>{p.title}{p.repeat_at && <span className="text-mut block text-sm">Repeats monthly, next on {day(p.repeat_at)}</span>}</>, `${p.category}, ${p.country}`, <Pill tone={tone}>{text}</Pill>, p.researched_at ? day(p.researched_at) : 'Never', <Button to={`/research/${p.id}`} label={`Open ${p.title}`}>Open</Button>]; })} />
                    </Card>
                )}
            </Load>
        </Page>
    );
}

export function Ask() {
    const go = useNavigate();
    const q = useGet<List>('/research');
    const { send, busy, errors } = useSend<{ id: number }>();
    const f = useForm({ question: '', category: '', country: '', urls: '' }, errors);
    const find = (question: string) => send({ path: '/research', body: { question, category: f.values.category || null, country: f.values.country || null, urls: lines(f.values.urls) }, then: (r) => go(`/research/${r.id}`) });
    const badUrl = Object.entries(errors).find(([k]) => k.startsWith('urls'))?.[1];
    return (
        <Page title="Ask a market question" lead="Pick a question. The pages and the keywords are found for you." back={['Research Lab', '/research']}>
            <Load q={q}>
                {(d) => (
                    <>
                        {!d.can_search && <Note tone="wait">Web search is not switched on by your provider yet. Add the pages to read yourself, under “I want to choose the pages myself”.</Note>}
                        {d.ideas.length > 0 && d.can_search && <Card title="Good questions for your shop"><Rows>{d.ideas.map((i) => <Line key={i} title={i}><Button kind="main" busy={busy} onClick={() => find(i)} label={`Find out: ${i}`}>Find out</Button></Line>)}</Rows></Card>}
                        <form className="flex flex-col gap-5" onSubmit={f.submit((v) => find(v.question))}>
                            <Card title="Ask your own"><Field label="Your question" {...f.at('question')} placeholder="Can I sell cushion covers in France?" required /><Button submit kind="main" busy={busy}>Find out</Button>{busy && <Mut>Reading the pages. This can take a minute.</Mut>}</Card>
                            <More title="I want to choose the pages myself">
                                <Grid min={240}><Field label="Product group" {...f.at('category')} placeholder={d.category ?? 'Home textiles'} /><Field label="Country" {...f.at('country')} placeholder={d.country} /></Grid>
                                <Area label="Pages to read, one per line" {...f.at('urls')} error={badUrl} hint="Up to 5 public pages, each starting with https://" />
                            </More>
                        </form>
                    </>
                )}
            </Load>
        </Page>
    );
}

const sure = (c: string) => <Pill tone={c === 'high' ? 'ok' : c === 'medium' ? 'info' : 'off'}>{c === 'high' ? 'Well supported' : c === 'medium' ? 'Likely' : 'A guess'}</Pill>;

type Changes = { since: string | null; items: string[]; new_pages: string[]; gone_pages: string[] };

export function Findings() {
    const { id } = useParams();
    const go = useNavigate();
    const { can } = useMe();
    const q = useGet<Project & { question: string | null; findings: Findings | null; sources: { url: string; title: string; read_at: string }[] | null; error: string | null; changes: Changes | null }>(`/research/${id}`, (p) => (p?.status === 'running' ? 4000 : false));
    const { send, now, busy } = useSend();
    const [made, setMade] = useState<string[]>([]);
    const task = (idea: string) => send({ path: `/research/${id}/task`, body: { idea }, say: 'Task created', then: () => setMade((m) => [...m, idea]) });
    const campaign = (idea: string) => send({ path: `/research/${id}/campaign`, body: { idea }, say: 'Campaign created', then: (r) => go(`/campaigns/${r.id}`) });
    const remove = async () => { if ((await ask({ title: 'Delete this research?', text: 'The findings are removed. Tasks and texts made from them stay.', action: 'Delete', danger: true })) !== null) send({ method: 'DELETE', path: `/research/${id}`, then: () => go('/research') }); };
    return (
        <Load q={q}>
            {(p) => {
                const d = p.findings;
                const words = d?.keywords.flatMap((k) => k.words) ?? [];
                return (
                    <Page title={p.title} back={['Research Lab', '/research']} lead={`${p.category}, ${p.country}.${p.researched_at ? ` Read ${when(p.researched_at)}.` : ''}`}
                        actions={can('content.write') && <><Button kind="danger" onClick={() => void remove()}>Delete</Button><Button busy={now === `/research/${id}/again`} onClick={() => send({ path: `/research/${id}/again`, say: 'Read again' })}>Run again</Button></>}>
                        {p.status === 'running' && <Note>Reading the pages. The result appears here by itself.</Note>}
                        {p.error && <Note tone="bad">{p.error}</Note>}
                        {p.changes && (
                            <Card title={`What changed since ${day(p.changes.since)}`}>
                                {p.changes.items.length ? <Bullets items={p.changes.items} /> : <Mut>Nothing important was noticed.</Mut>}
                                {p.changes.new_pages.length > 0 && <Mut small>New pages read: {p.changes.new_pages.join(', ')}</Mut>}
                                {p.changes.gone_pages.length > 0 && <Mut small>Not read this time: {p.changes.gone_pages.join(', ')}</Mut>}
                            </Card>
                        )}
                        {d && can('content.write') && (
                            <Card title="Keep watching this market">
                                <Check label="Ask this again every month" hint={p.repeat_at ? `Next on ${day(p.repeat_at)}. You get a notice in the app with what changed.` : 'Uses 1 AI credit each time. You get a notice in the app with what changed.'} value={!!p.repeat_at} onValue={(on) => send({ method: 'PUT', path: `/research/${id}/repeat`, body: { on }, say: on ? 'It repeats every month' : 'It no longer repeats' })} />
                            </Card>
                        )}
                        {d && (
                            <>
                                <Card title="Short answer"><p className="text-[17px]">{d.summary}</p><Note tone="wait">Based on {many(p.sources?.length ?? 0, 'page')}. Treat it as a starting point, not as market data.</Note></Card>
                                <Split side={
                                    <>
                                        <Card title="Sources">{p.sources?.length ? <Rows>{p.sources.map((s) => <Line key={s.url} title={<Out to={s.url}>{s.title || s.url}</Out>} text={`Read ${when(s.read_at)}`} />)}</Rows> : <Mut>No pages were read.</Mut>}</Card>
                                        {d.seasons.length > 0 && <Card title="Season ideas"><Rows>{d.seasons.map((s) => <Line key={s.idea} title={s.idea}>{sure(s.confidence)}</Line>)}</Rows><Mut small>Estimates. Check them against your own orders.</Mut></Card>}
                                        {d.caveats.length > 0 && <Card title="Good to know"><Bullets items={d.caveats} /></Card>}
                                    </>
                                }>
                                    {d.ideas.length > 0 && (
                                        <Card title="Ideas to use">
                                            <Rows>{d.ideas.map((i) => <Line key={i.idea} title={i.idea} text={i.why}>{sure(i.confidence)}{can('content.write') && <Row>{made.includes(i.idea) ? <Pill tone="ok">Task made</Pill> : <Button disabled={busy} onClick={() => task(i.idea)}>Make a task</Button>}<Button to={`/studio/new?brief=${encodeURIComponent(i.idea)}`}>Write a post</Button><Button disabled={busy} onClick={() => campaign(i.idea)}>Make a campaign</Button></Row>}</Line>)}</Rows>
                                        </Card>
                                    )}
                                    <Card title="Words buyers use" action={words.length > 0 && <CopyButton value={words.join('\n')}>Copy all</CopyButton>}>
                                        <Table head={['Theme', 'What they want', 'Words']} rows={d.keywords.map((k) => [k.theme, k.intent, k.words.join(', ')])} />
                                        <Mut small>The agent uses these words when it writes your listings.</Mut>
                                    </Card>
                                    {d.competitors.length > 0 && <Card title="What similar shops say"><Rows>{d.competitors.map((c, i) => <Line key={i} title={p.sources?.[c.source_index]?.title ?? 'A shop'} text={<>{c.promises}{c.leaves_out && <><br />Leaves out: {c.leaves_out}</>}</>}>{sure(c.confidence)}</Line>)}</Rows></Card>}
                                </Split>
                            </>
                        )}
                    </Page>
                );
            }}
        </Load>
    );
}
