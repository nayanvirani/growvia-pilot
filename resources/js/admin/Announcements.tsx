import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { api, useGet, useSend } from '../lib/api';
import { ask, toast } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day, many, when } from '../lib/format';
import { Area, Button, Card, Check, Field, Grid, Load, Mut, Page, Pager, Pill, Row, Select, Tabs, type Paged } from '../lib/ui';

type News = { id: number; title: string; body: string; link: string | null; tone: string; plan_ids: number[] | null; ends_on: string; email: boolean; emailed: number | null; withdrawn_at: string | null; created_at: string; readers_count: number };
type Data = { page: Paged<News>; plans: { id: number; name: string }[]; today: string };
export const REQUEST_TABS = (on: 'open' | 'done' | 'news'): [string, string, boolean][] => [['Open', '/requests', on === 'open'], ['Answered', '/requests?status=done', on === 'done'], ['Announcements', '/requests/announcements', on === 'news']];

export function Announcements() {
    const [params, setParams] = useSearchParams();
    const q = useGet<Data>(`/announcements?page=${params.get('page') ?? 1}`);
    const [open, setOpen] = useState<number | 'new' | null>(null);
    return (
        <Page title="Announcements" lead="Tell workspaces about maintenance, new features or prices. They see it at the top of every page." actions={open !== 'new' && <Button kind="main" onClick={() => setOpen('new')}>New announcement</Button>}>
            <Tabs items={REQUEST_TABS('news')} />
            <Load q={q}>
                {(d) => (
                    <>
                        {open === 'new' && <Write d={d} close={() => setOpen(null)} />}
                        {!d.page.data.length && open !== 'new' && <Card><Mut>You have not written any announcement yet.</Mut></Card>}
                        {d.page.data.map((n) => (open === n.id ? <Write key={n.id} d={d} news={n} close={() => setOpen(null)} /> : <One key={n.id} d={d} n={n} edit={() => setOpen(n.id)} />))}
                        <Pager page={d.page} go={(n) => setParams({ page: String(n) })} />
                    </>
                )}
            </Load>
        </Page>
    );
}

function One({ d, n, edit }: { d: Data; n: News; edit: () => void }) {
    const { send, busy } = useSend();
    const over = n.ends_on < d.today;
    const live = !n.withdrawn_at && !over;
    const who = n.plan_ids ? n.plan_ids.map((id) => d.plans.find((p) => p.id === id)?.name ?? 'a deleted plan').join(', ') : 'Every workspace';
    const down = async () => { if ((await ask({ title: `Take down “${n.title}”?`, text: 'It disappears from every workspace. E-mails that are already sent cannot be called back.', action: 'Take down', danger: true })) !== null) send({ path: `/announcements/${n.id}/withdraw`, say: 'Taken down' }); };
    return (
        <Card title={n.title} action={<Pill tone={live ? 'ok' : 'off'}>{n.withdrawn_at ? 'Taken down' : over ? 'Over' : 'Showing'}</Pill>}>
            <p className="break-words whitespace-pre-wrap">{n.body}</p>
            {n.link && <Mut small><span className="break-all">Link: {n.link}</span></Mut>}
            <Mut small>{`${who}. Written ${when(n.created_at)}, shown until ${day(n.ends_on)}. Closed by ${many(n.readers_count, 'person', 'people')}.`}{n.email && ` ${n.emailed === null ? (n.withdrawn_at ? 'No e-mail was sent.' : 'The e-mails are being prepared.') : `E-mail for ${many(n.emailed, 'person', 'people')}.`}`}</Mut>
            {live && <Row><Button onClick={edit} label={`Change ${n.title}`}>Change</Button><Button kind="danger" disabled={busy} onClick={() => void down()} label={`Take down ${n.title}`}>Take down</Button></Row>}
        </Card>
    );
}

function Write({ d, news, close }: { d: Data; news?: News; close: () => void }) {
    const { send, busy, errors } = useSend();
    const later = new Date(new Date(d.today).getTime() + 14 * 864e5).toISOString().slice(0, 10);
    const f = useForm({ title: news?.title ?? '', body: news?.body ?? '', tone: news?.tone ?? 'info', link: news?.link ?? '', ends_on: news?.ends_on ?? later, email: false }, errors);
    const [plans, setPlans] = useState<number[]>([]);
    const [asking, setAsking] = useState(false);
    const save = async (v: typeof f.values) => {
        const { email, ...rest } = v;
        const body = { ...rest, link: v.link.trim() || null };
        if (news) return send({ method: 'PUT', path: `/announcements/${news.id}`, body, say: 'Saved', then: close });
        setAsking(true);
        try {
            const reach = await api<{ workspaces: number; people: number }>('GET', `/announcements/reach?${plans.map((id) => `plan_ids[]=${id}`).join('&')}`);
            const ok = await ask({ title: `Show this to ${many(reach.workspaces, 'workspace')}?`, text: email ? `${many(reach.people, 'owner or admin', 'owners and admins')} also get it by e-mail. An e-mail cannot be called back.` : 'It appears at the top of every page there. No e-mail is sent.', action: 'Publish' });
            if (ok !== null) send({ path: '/announcements', body: { ...body, email, plan_ids: plans }, say: 'Published', then: close });
        } catch (e) {
            toast((e as Error).message, 'bad');
        } finally {
            setAsking(false);
        }
    };
    return (
        <Card title={news ? 'Change the announcement' : 'New announcement'}>
            <form className="flex flex-col gap-4" onSubmit={f.submit((v) => void save(v))}>
                <Field label="Title" {...f.at('title')} required autoFocus placeholder="Short maintenance on Sunday" />
                <Area label="Message" rows={4} {...f.at('body')} required hint="Two or three sentences are enough." />
                <Grid min={220}>
                    <Select label="Kind" {...f.at('tone')} options={[['info', 'News'], ['wait', 'Important']]} />
                    <Field label="Show until" type="date" min={d.today} {...f.at('ends_on')} required />
                    <Field label="Link (optional)" {...f.at('link')} placeholder="/products or https://" />
                </Grid>
                {news ? <Mut small>Who sees it cannot change any more, and no new e-mail is sent.</Mut> : (
                    <>
                        <fieldset className="flex flex-col gap-2.5">
                            <legend className="mb-2 font-semibold">Who sees it?</legend>
                            <Check label="Every workspace" value={!plans.length} onValue={() => setPlans([])} />
                            {d.plans.map((p) => <Check key={p.id} label={`${p.name} plan`} value={plans.includes(p.id)} onValue={(on) => setPlans(on ? [...plans, p.id] : plans.filter((x) => x !== p.id))} />)}
                            <Mut small>Client workspaces of agencies do not see it. The agency does.</Mut>
                        </fieldset>
                        <Check label="Also send it by e-mail" hint="To owners and admins. Use it for news about the service, not for advertising." {...f.at('email')} />
                    </>
                )}
                <Row><Button submit kind="main" busy={busy || asking}>{news ? 'Save' : 'Publish'}</Button><Button onClick={close}>Cancel</Button></Row>
            </form>
        </Card>
    );
}
