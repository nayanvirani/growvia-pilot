import { OctagonX } from 'lucide-react';
import { Link } from 'react-router-dom';
import { useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { many, when } from '../lib/format';
import { Bullets, Button, Card, Grid, Line, Load, More, Mut, Note, Page, Row, Rows } from '../lib/ui';
import { useMe } from './me';
import type { Notices } from './types';

type State = { stopped_at: string | null; stopped_by: string | null; by_provider: boolean; agents: { id: number; title: string }[]; automations: number; planned: { id: number; title: string; email: boolean; at: string | null }[] };

/** In the header of every page, so nobody has to look for it. */
export function StopButton({ notices }: { notices?: Notices }) {
    const { can } = useMe();
    const { send, busy } = useSend();
    const look = 'border-[#E9B9B3] text-bad hover:bg-bad-soft flex min-h-11 items-center gap-1.5 rounded-lg border bg-white px-2.5 font-semibold md:px-3';
    if (notices?.stopped || notices?.provider_stopped) return <Link to="/agent/stopped" className={look}><OctagonX size={18} aria-hidden />Stopped</Link>;
    if (!can('workspace.manage') || !notices) return null;
    const stop = async () => {
        if ((await ask({ title: 'Stop everything?', text: 'The AI agent and the automations stop, and nothing is published or sent. Your shop keeps working. Only an owner can start it again.', action: 'Stop everything', danger: true })) !== null) send({ path: '/guard/stop', say: 'Everything is stopped' });
    };
    return <button type="button" className={look} disabled={busy} onClick={() => void stop()} aria-label="Stop everything"><OctagonX size={18} aria-hidden /><span className="hidden lg:inline">Stop everything</span></button>;
}

export function StopNotice({ notices }: { notices?: Notices }) {
    if (notices?.provider_stopped) return <Note tone="wait"><b>Your provider has paused all AI work for a moment.</b> Nothing is lost. It goes on later by itself.</Note>;
    if (!notices?.stopped) return null;
    return <Note tone="bad"><b>Everything is stopped.</b> Nothing goes out until an owner starts it again. <Link to="/agent/stopped" className="font-bold underline">See what waits</Link></Note>;
}

export function Stopped() {
    const { workspace } = useMe();
    const q = useGet<State>('/guard');
    const { send, busy } = useSend();
    return (
        <Load q={q}>
            {(d) => {
                const posts = d.planned.filter((p) => !p.email).length;
                const mails = d.planned.length - posts;
                const on = !d.stopped_at && !d.by_provider;
                return (
                    <Page title={on ? 'Everything is running' : 'Everything is stopped'} back={['Rules and limits', '/agent/rules']}
                        lead={d.stopped_at ? `${d.stopped_by ?? 'Somebody'} pressed “Stop everything”, ${when(d.stopped_at)}. Nothing goes out until an owner starts it again.` : d.by_provider ? 'Your provider has paused all AI work for a moment.' : 'Press “Stop everything” at the top of any page if something looks wrong.'}
                        actions={d.stopped_at && workspace.role === 'owner' && <Button kind="main" busy={busy} onClick={() => send({ path: '/guard/start', say: 'Everything runs again' })}>Start again</Button>}>
                        {!on && <Note tone="ok"><b>Your shop keeps working.</b> Customers can still buy. Only the work of this app has stopped.</Note>}
                        <Grid min={300}>
                            <Card title={on ? 'What the button stops' : 'Stopped now'}><Bullets items={['The AI agent and all its work', many(d.automations, 'automation'), posts ? many(posts, 'planned post or change', 'planned posts and changes') : 'Planned posts and changes in your shop', mails ? many(mails, 'planned e-mail') : 'E-mails']} /></Card>
                            <Card title="Still running"><Bullets items={['Orders and stock are read from your shop', 'Warnings about low stock', 'You can write and edit yourself']} /></Card>
                        </Grid>
                        <Card title="When you start again">
                            <p>Work that waits goes on where it stopped. Planned times that have passed are not sent late. You choose a new time for them under Approvals, History.</p>
                            {d.planned.length > 0 && <More title={`Show me the list first (${d.planned.length})`}><Rows>{d.planned.map((p) => <Line key={p.id} title={p.title} text={p.at ? `Planned for ${when(p.at)}` : 'As soon as possible'} />)}</Rows></More>}
                            {d.agents.length > 0 && <Mut>Waiting work of the agent: {d.agents.map((a) => a.title).join(', ')}.</Mut>}
                        </Card>
                        <Mut>Owners and admins can stop. Only owners can start again. Both are written in the activity log.</Mut>
                        {d.stopped_at && workspace.role !== 'owner' && <Row><Note>Ask an owner of this workspace to start it again.</Note></Row>}
                    </Page>
                );
            }}
        </Load>
    );
}
