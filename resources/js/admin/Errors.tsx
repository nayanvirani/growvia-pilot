import { useSearchParams } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { day, many, number, when } from '../lib/format';
import { Button, Card, Code, CopyButton, How, Load, More, Mut, Page, Pager, Pill, Row, Tabs, type Paged } from '../lib/ui';

type Problem = { id: number; kind: string; type: string; message: string; place: string | null; page: string | null; trace: string | null; times: number; first_at: string; last_at: string; solved_at: string | null; tenant: { name: string } | null };
const KIND: Record<string, string> = { web: 'On a page', job: 'In the background', command: 'In a planned job', browser: 'In a browser' };
const TABS: [string, string][] = [['Money', '/business'], ['Use and health', '/business/health'], ['Errors', '/business/errors']];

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
            <Tabs items={[[`Open (${number(q.data?.open)})`, '/business/errors', show === 'open'], ['Solved', '/business/errors?show=solved', show === 'solved']]} />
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
