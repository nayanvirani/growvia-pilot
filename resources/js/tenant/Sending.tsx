import { useState } from 'react';
import { useGet, useSend } from '../lib/api';
import { day, many, number } from '../lib/format';
import { Button, Card, Field, Grid, Load, Mut, Note, Page, Table, Tile } from '../lib/ui';
import { useMe } from './me';
import { AreaTabs } from './shared';

type Sum = { orders: number; cancelled: number; cancelled_share: number | null; sent: number; late: number; late_share: number | null; arrived: number; slow: number; slow_share: number | null; days: number | null };
type Data = { weeks: (Sum & { from: string })[]; now: Sum; before: Sum; stores: (Sum & { name: string })[]; overdue: { count: number; list: { number: string; store: string | null; placed_at: string; send_by: string }[] }; send_days: number | null; known: boolean };

const part = (n: number, all: number, share: number | null) => (!all ? 'Not known' : share === null ? `${number(n)} of ${number(all)}` : `${share}% (${number(n)})`);
const before = (now: number | null, old: number | null) => (now === null || old === null ? 'In the last 4 weeks' : now === old ? 'Same as the 4 weeks before' : `${now > old ? 'Up' : 'Down'} from ${old}% in the 4 weeks before`);
const cells = (s: Sum) => [number(s.orders), part(s.late, s.sent, s.late_share), part(s.slow, s.arrived, s.slow_share), part(s.cancelled, s.orders, s.cancelled_share), s.days === null ? 'Not known' : many(s.days, 'day')];
const HEAD = ['Orders', 'Sent late', 'Arrived late', 'Cancelled', 'Until sent'];

export function Sending() {
    const q = useGet<Data>('/returns/sending');
    return (
        <Page title="Sending and cancellations" lead="Orders that left late, arrived late or were cancelled. Marketplaces lower your rank for all three.">
            <AreaTabs area="analytics" open="/analytics/sending" />
            <Load q={q}>
                {(d) => (
                    <>
                        {!d.known && <Note>Your shops have not told a day of sending yet. Enter your promise below, or upload an orders report with these dates.</Note>}
                        <Grid min={200}>
                            <Tile name="Should be sent already" value={number(d.overdue.count)} text="Paid, not sent, over the day" />
                            <Tile name="Sent late" value={part(d.now.late, d.now.sent, d.now.late_share)} text={before(d.now.late_share, d.before.late_share)} />
                            <Tile name="Arrived late" value={part(d.now.slow, d.now.arrived, d.now.slow_share)} text={before(d.now.slow_share, d.before.slow_share)} />
                            <Tile name="Cancelled" value={part(d.now.cancelled, d.now.orders, d.now.cancelled_share)} text={before(d.now.cancelled_share, d.before.cancelled_share)} />
                        </Grid>
                        {d.overdue.count > 0 && (
                            <Card title="Send these first">
                                <Table head={['Order', 'Shop', 'Ordered', 'Should be sent by']} rows={d.overdue.list.map((o) => [o.number, o.store ?? '', day(o.placed_at), day(o.send_by)])} />
                                {d.overdue.count > d.overdue.list.length && <Mut small>The oldest {d.overdue.list.length} of {number(d.overdue.count)}.</Mut>}
                            </Card>
                        )}
                        <Card title="By shop, last 4 weeks"><Table head={['Shop', ...HEAD]} rows={d.stores.map((s) => [s.name, ...cells(s)])} empty="No orders in the last 4 weeks." /></Card>
                        <Card title="Week by week"><Table head={['Week from', ...HEAD]} rows={[...d.weeks].reverse().map((w) => [day(w.from), ...cells(w)])} /></Card>
                        <Promise key={d.send_days} days={d.send_days} />
                        <Mut small>An order belongs to the week it was placed in. “Not known” means the shop does not tell this day. eBay and Flipkart tell only cancellations.</Mut>
                    </>
                )}
            </Load>
        </Page>
    );
}

function Promise({ days }: { days: number | null }) {
    const { can } = useMe();
    const { send, busy, errors } = useSend();
    const [value, setValue] = useState(String(days ?? ''));
    return (
        <Card title="When do you send?">
            <p>Amazon and Etsy give each order a day. For other shops, enter how many days after the order you send at the latest.</p>
            {can('content.write') ? (
                <form className="flex flex-col items-start gap-3" onSubmit={(e) => { e.preventDefault(); send({ method: 'PUT', path: '/returns/sending', body: { send_days: value === '' ? null : Number(value) }, say: 'Saved' }); }}>
                    <Field label="Days until sent" type="number" min={1} max={60} value={value} onValue={setValue} error={errors.send_days} hint="Leave it empty if you do not want to count this." />
                    <Button submit kind="main" busy={busy}>Save</Button>
                </form>
            ) : <Mut>{days ? many(days, 'day') : 'Nothing entered yet.'}</Mut>}
        </Card>
    );
}
