import { useSearchParams } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { ask, toast } from '../lib/feedback';
import { day, many, number, when } from '../lib/format';
import { Button, Card, Code, CopyButton, How, Line, Load, More, Mut, Page, Pager, Pill, Row, Rows, Tabs, type Paged } from '../lib/ui';

type Problem = { id: number; kind: string; type: string; message: string; place: string | null; page: string | null; trace: string | null; times: number; first_at: string; last_at: string; solved_at: string | null; tenant: { name: string } | null };
const KIND: Record<string, string> = { web: 'On a page', job: 'In the background', command: 'In a planned job', browser: 'In a browser' };
export const TABS: [string, string][] = [['Money', '/business'], ['Costs', '/costs'], ['Use and health', '/business/health'], ['Text quality', '/business/texts'], ['Feedback', '/business/feedback'], ['Errors', '/business/errors'], ['Failed jobs', '/business/jobs']];

const report = (e: Problem) => [`${e.type}: ${e.message}`, `Where: ${KIND[e.kind] ?? e.kind}${e.page ? `, ${e.page}` : ''}`, e.place && `Code: ${e.place}`, `Times: ${e.times}, first ${e.first_at}, last ${e.last_at}`, e.trace && `\n${e.trace}`].filter(Boolean).join('\n');

export function Errors() {
    const [params, setParams] = useSearchParams();
    const show = params.get('show') ?? 'open';
    const q = useGet<{ open: number; page: Paged<Problem> }>(`/errors${search({ show, page: params.get('page') ?? '' })}`);
    const { send, busy } = useSend();
    const all = async () => { if ((await ask({ title: 'Mark every open error as solved?', text: 'An error opens again by itself when it happens again.', action: 'Mark all' })) !== null) send({ path: '/errors/solve', say: 'All marked as solved' }); };
    return (
        <Page title="Errors" lead="Problems of the app itself. The same problem is listed once, with how often it happened." back={['Overview', '/']} actions={!!q.data?.open && show === 'open' && <Button busy={busy} onClick={() => void all()}>Mark all as solved</Button>}>
            <Tabs items={TABS} />
            <How steps={['Press **Copy for the developer** and send it to whoever looks after the app.', 'When it is fixed, press **Solved**.', 'If the same problem happens again, it opens again by itself.']} />
            <Tabs label="Open or solved" items={[[`Open (${number(q.data?.open)})`, '/business/errors', show === 'open'], ['Solved', '/business/errors?show=solved', show === 'solved']]} />
            <Load q={q}>
                {(d) => (
                    <>
                        {d.page.data.map((e) => (
                            <Card key={e.id} title={<span className="break-words">{e.message || e.type}</span>}>
                                <Row><Pill tone={e.solved_at ? 'ok' : 'bad'}>{e.solved_at ? `Solved ${day(e.solved_at)}` : many(e.times, 'time')}</Pill><span>{KIND[e.kind] ?? e.kind}{e.page && <>: <span className="break-all">{e.page}</span></>}</span></Row>
                                <Mut small>Last time: {when(e.last_at)}{e.times > 1 && `. First time: ${when(e.first_at)}`}.{e.tenant && ` Workspace: ${e.tenant.name}.`}</Mut>
                                <Row><CopyButton value={report(e)}>Copy for the developer</CopyButton>{!e.solved_at && <Button disabled={busy} onClick={() => send({ path: `/errors/solve/${e.id}`, say: 'Marked as solved' })} label={`Solved: ${e.message || e.type}`}>Solved</Button>}</Row>
                                {(e.place || e.trace) && <More title="Technical details"><Mut small><span className="break-all">{e.type}</span></Mut><Code>{e.trace || e.place || ''}</Code></More>}
                            </Card>
                        ))}
                        {!d.page.data.length && <Card><Mut>{show === 'open' ? 'No open errors.' : 'Nothing was marked as solved in the last 90 days.'}</Mut></Card>}
                        <Pager page={d.page} go={(n) => setParams({ show, page: String(n) })} />
                    </>
                )}
            </Load>
            <Mut small>E-mail addresses, keys and database values are left out here. Errors are deleted 90 days after they last happened.</Mut>
        </Page>
    );
}

type Job = { id: number; what: string; again: boolean; why: string | null; workspace: string | null; failed_at: string; error: string };

export function Jobs() {
    const [params, setParams] = useSearchParams();
    const q = useGet<Paged<Job>>(`/failed-jobs${search({ page: params.get('page') ?? '' })}`);
    const { send, busy } = useSend<{ again: number } | null>();
    const again = (id?: number) => send({ path: `/failed-jobs/again${id ? `/${id}` : ''}`, then: (r) => toast(r?.again ? `${many(r.again, 'job')} back in line` : 'No job here can be run again') });
    const clear = async () => { if ((await ask({ title: 'Remove every failed job?', text: 'They are not run again. This cannot be undone.', action: 'Remove all' })) !== null) send({ method: 'DELETE', path: '/failed-jobs', say: 'List cleared' }); };
    return (
        <Page title="Failed jobs" lead="Work in the background that gave up after its last try." back={['Overview', '/']} actions={!!q.data?.data.length && <><Button disabled={busy} onClick={() => void clear()}>Remove all</Button><Button kind="main" busy={busy} onClick={() => again()}>Run all safe ones again</Button></>}>
            <Tabs items={TABS} />
            <How steps={['Solve the cause first. For e-mails that is usually a provider under **Providers**.', 'Press **Run again**. If it fails once more, it comes back to this list.', 'Jobs that could do something twice cannot be run again. The list says what to do instead.']} />
            <Load q={q}>
                {(d) => (
                    <Card>
                        {d.data.length ? (
                            <Rows>
                                {d.data.map((j) => (
                                    <Line key={j.id} title={j.what} text={<><span className="block">{when(j.failed_at)}{j.workspace && `, ${j.workspace}`}</span><span className="block [overflow-wrap:anywhere]">{j.error}</span>{j.why && <span className="text-ink block">{j.why}</span>}</>}>
                                        {j.again && <Button disabled={busy} onClick={() => again(j.id)} label={`Run again: ${j.what}`}>Run again</Button>}
                                        <Button disabled={busy} onClick={() => send({ method: 'DELETE', path: `/failed-jobs/${j.id}`, say: 'Removed' })} label={`Remove: ${j.what}`}>Remove</Button>
                                    </Line>
                                ))}
                            </Rows>
                        ) : <Mut>No failed jobs.</Mut>}
                        <Pager page={d} go={(n) => setParams({ page: String(n) })} />
                    </Card>
                )}
            </Load>
            <Mut small>Failed jobs are deleted after 30 days.</Mut>
        </Page>
    );
}
