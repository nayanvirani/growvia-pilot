import { useState } from 'react';
import { useGet, useSend } from '../lib/api';
import { useForm } from '../lib/form';
import { money, number } from '../lib/format';
import { Button, Card, Field, Grid, How, Load, Mut, Note, Page, Pill, Row, Select, Table, Tabs } from '../lib/ui';
import { useMe } from './me';

type Key = 'visits' | 'inquiries' | 'leads' | 'orders' | 'sales' | 'hours';
type Values = Partial<Record<Key, number>>;
type Month = { month: string; typed: Values; counted: Values; values: Values };
type Compare = { key: Key; before: number | null; latest: { month: string; value: number } | null; target: number | null; change: number | null; reached: boolean | null };
type Data = { choices: string[]; start: string | null; currency: string; targets: Values; compare?: Compare[]; months?: Month[]; google_visits?: number | null };

const FIGURES: [Key, string, string][] = [
    ['visits', 'Visits to your shop', 'From Google Analytics or your shop system'],
    ['inquiries', 'Inquiries', 'E-mails, calls and messages from possible buyers'],
    ['leads', 'New companies in the Lead Finder', 'Counted by the app'],
    ['orders', 'Orders', 'Counted when your shop is connected'],
    ['sales', 'Sales', 'Counted when your shop is connected'],
    ['hours', 'Hours spent on texts and marketing', 'Your best guess is enough'],
];
const NAME = Object.fromEntries(FIGURES.map(([k, n]) => [k, n])) as Record<Key, string>;
const month = (m: string) => new Intl.DateTimeFormat('en-GB', { month: 'long', year: 'numeric' }).format(new Date(`${m}-01T00:00`));
const show = (key: Key, v: number | null | undefined, currency: string) => (v === null || v === undefined ? <span className="text-mut">Not known</span> : key === 'sales' ? money(v, currency) : number(v));
const text = (v: Values) => Object.fromEntries(FIGURES.map(([k]) => [k, v[k] === undefined ? '' : String(v[k])])) as Record<Key, string>;
const numbers = (v: Record<string, string>) => Object.fromEntries(FIGURES.map(([k]) => [k, v[k] === '' ? null : v[k]]));

function Plan({ d, done }: { d: Data; done?: () => void }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ start: d.start ?? d.choices[0], currency: d.currency, ...text(d.targets) }, errors);
    const choices = d.start && !d.choices.includes(d.start) ? [...d.choices, d.start] : d.choices;
    return (
        <Card title={d.start ? 'Start and targets' : 'Where did you start?'}>
            <form className="flex flex-col gap-4" onSubmit={f.submit(({ start, currency, ...rest }) => send({ method: 'PUT', path: '/progress', body: { start, currency: currency.trim().toUpperCase(), targets: numbers(rest) }, say: 'Saved', then: done }))}>
                <Grid min={220}>
                    <Select label="Last month before you started" options={choices.map((m) => [m, month(m)])} {...f.at('start')} />
                    <Field label="Currency of your sales" hint="Three letters, such as INR or EUR" {...f.at('currency')} />
                </Grid>
                <b>What do you want to reach in a month? You can leave this empty.</b>
                <Grid min={220}>{FIGURES.map(([k, name]) => <Field key={k} type="number" min={0} step="any" label={name} hint={k === 'hours' ? 'At most' : 'At least'} {...f.at(k)} error={errors[`targets.${k}`]} />)}</Grid>
                <Row><Button submit kind="main" busy={busy}>{d.start ? 'Save' : 'Start'}</Button>{done && <Button onClick={done}>Cancel</Button>}</Row>
            </form>
        </Card>
    );
}

function Figures({ m, d }: { m: Month; d: Data }) {
    const { send, busy, errors } = useSend();
    const f = useForm(text(m.typed));
    return (
        <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ method: 'PUT', path: `/progress/${m.month}`, body: { figures: numbers(v) }, say: `${month(m.month)} is saved` }))}>
            <Grid min={220}>
                {FIGURES.map(([k, name, hint]) => (
                    <Field key={k} type="number" min={0} step="any" label={k === 'sales' ? `${name} in ${d.currency}` : name} {...f.at(k)} error={errors[`figures.${k}`]}
                        hint={m.counted[k] !== undefined ? `Counted: ${number(m.counted[k])}. Leave empty to use it.` : hint} />
                ))}
            </Grid>
            {!!d.google_visits && <Mut small>Google Analytics reports {number(d.google_visits)} visits in the last 30 days.</Mut>}
            <Button submit kind="main" busy={busy}>Save {month(m.month)}</Button>
        </form>
    );
}

/** The month before the customer started next to the newest month. */
export function Progress() {
    const { can } = useMe();
    const q = useGet<Data>('/progress');
    const [edit, setEdit] = useState(false);
    const [picked, setPicked] = useState<string | null>(null);
    const write = can('content.write');
    return (
        <Page title="Before and now" lead="Compare the month before you started with your newest month.">
            <Tabs items={[['Sales and reports', '/analytics', false], ['Before and now', '/analytics/progress', true]]} />
            <Load q={q}>
                {(d) => {
                    if (!d.start || !d.months || !d.compare) {
                        return (
                            <>
                                <How steps={['Choose the last month before you started with this app.', 'Add the figures you know for that month. Orders and sales are filled in when your shop covers it.', 'Come back once a month. The app reminds you.']} />
                                {write ? <Plan d={d} /> : <Card><Mut>Nobody has set a starting month yet.</Mut></Card>}
                            </>
                        );
                    }
                    const start = d.months.at(-1)!;
                    const chosen = d.months.find((m) => m.month === picked) ?? (Object.keys(start.typed).length ? d.months[0] : start);
                    return (
                        <>
                            {d.months.length === 1 && <Note>The first comparison appears when the month after {month(d.start)} is over.</Note>}
                            <Card title={`Compared with ${month(d.start)}`} action={write && !edit && <Button onClick={() => setEdit(true)}>Change start and targets</Button>}>
                                <Table head={['Figure', 'Before', 'Now', 'Change', 'Target']} rows={d.compare.map((c) => [
                                    NAME[c.key], show(c.key, c.before, d.currency),
                                    c.latest ? <span>{show(c.key, c.latest.value, d.currency)} <span className="text-mut text-sm">{month(c.latest.month)}</span></span> : show(c.key, null, d.currency),
                                    c.change === null ? '' : c.change === 0 ? 'The same' : `${number(Math.abs(c.change))}% ${c.change > 0 ? 'more' : 'less'}`,
                                    c.target === null ? '' : <span className="flex flex-wrap items-center gap-2">{c.key === 'hours' && 'At most '}{show(c.key, c.target, d.currency)}{c.reached !== null && <Pill tone={c.reached ? 'ok' : 'wait'}>{c.reached ? 'Reached' : 'Not yet'}</Pill>}</span>,
                                ])} />
                                <Mut small>This shows what changed, not why. Seasons, prices and offers count too. Sales in other currencies than {d.currency} are left out.</Mut>
                            </Card>
                            {edit && <Plan d={d} done={() => setEdit(false)} />}
                            {write && (
                                <Card title="Add the figures of a month">
                                    <Select label="Month" value={chosen.month} onValue={setPicked} options={d.months.map((m) => [m.month, m.month === d.start ? `${month(m.month)} (before)` : month(m.month)])} />
                                    <Figures key={chosen.month} m={chosen} d={d} />
                                </Card>
                            )}
                            {d.months.length > 1 && (
                                <Card title="All months">
                                    <Table head={['Month', 'Visits', 'Inquiries', 'Companies', 'Orders', 'Sales', 'Hours']} rows={d.months.map((m) => [month(m.month), ...FIGURES.map(([k]) => show(k, m.values[k], d.currency))])} />
                                </Card>
                            )}
                        </>
                    );
                }}
            </Load>
        </Page>
    );
}
