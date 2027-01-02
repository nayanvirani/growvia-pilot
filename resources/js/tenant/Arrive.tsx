import { useGet } from '../lib/api';
import { number } from '../lib/format';
import { Bullets, Button, Card, Grid, Load, Mut, Note, Page, Table, Tile } from '../lib/ui';
import { useMe } from './me';
import { AreaTabs } from './shared';

type Mail = { sent: number; bounced: number; complaints: number; bounced_share: number | null; complaint_share: number | null; state: 'few' | 'good' | 'watch' | 'bad'; tips: string[]; worst: { name: string; sent: number; bounced: number; complaints: number }[] };
const SAYS = { few: ['info', 'Fewer than 200 e-mails were sent in 30 days. That is too few to judge.'], good: ['ok', 'Your e-mails arrive well.'], watch: ['wait', 'Still fine, but watch it. Follow the steps below.'], bad: ['bad', 'Too many e-mails do not arrive or are marked as spam. Do the steps below before you send the next one.'] } as const;

export function Arrive() {
    const { can } = useMe();
    const q = useGet<{ connected: boolean; mail: Mail | null }>('/returning/arrive');
    return (
        <Page title="Do your e-mails arrive?" lead="E-mails that came back, and people who pressed “spam”. Too many of them, and mailboxes block you.">
            <AreaTabs area="customers" open="/customers/arrive" />
            <Load q={q}>
                {({ connected, mail: m }) => !m ? (
                    <Card title={connected ? 'No figures yet' : 'Connect Mailchimp or Klaviyo'}><p>{connected ? 'They appear some hours after your first e-mail went out.' : 'Your e-mails go out there, and the figures come from there.'}</p>{!connected && can('stores.manage') && <Button kind="main" to="/connect">Open connections</Button>}</Card>
                ) : (
                    <>
                        <Note tone={SAYS[m.state][0]}>{SAYS[m.state][1]}</Note>
                        <Grid min={200}>
                            <Tile name="Sent" value={number(m.sent)} text="In the last 30 days" />
                            <Tile name="Came back" value={m.bounced_share === null ? number(m.bounced) : `${m.bounced_share}%`} text={`${number(m.bounced)} e-mails. Good is below 2%`} />
                            <Tile name="Marked as spam" value={m.complaint_share === null ? number(m.complaints) : `${m.complaint_share}%`} text={`${number(m.complaints)} people. Good is below 0.1%`} />
                        </Grid>
                        {!!m.tips.length && <Card title="What to do"><Bullets items={m.tips} /></Card>}
                        {!!m.worst.length && <Card title="Where it happened most"><Table head={['E-mail', 'Sent', 'Came back', 'Marked as spam']} rows={m.worst.map((w) => [w.name, number(w.sent), number(w.bounced), number(w.complaints)])} /></Card>}
                        <Mut small>Counted by Mailchimp and Klaviyo. Gmail does not tell them who pressed “spam”, so the real number can be higher.</Mut>
                    </>
                )}
            </Load>
        </Page>
    );
}
