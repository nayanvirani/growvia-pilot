import { useGet } from '../lib/api';
import { money, number, when } from '../lib/format';
import { Bar, Button, Card, How, Line, Load, Mut, Note, Out, Page, Pill, Row, Rows, Split, Table, type Tone } from '../lib/ui';
import { useMe } from './me';

type State = 'tired' | 'weaker' | 'good' | 'unknown';
type Ad = { name: string; source: string; from: string; spend: number; currency: string | null; weeks: { week: string; rate: number; seen: number | null }[]; now: number | null; best: number | null; seen: number | null; state: State };
type Tired = { ads: Ad[]; libraries: { name: string; meta: string; google: string }[] };
const STATE: Record<State, [string, Tone]> = { tired: ['Gets tired', 'bad'], weaker: ['Gets weaker', 'wait'], good: ['Good', 'ok'], unknown: ['Too early to say', 'off'] };
const BACK: [string, string] = ['Ads', '/campaigns/ads'];

export function TiredAds() {
    const { can, has } = useMe();
    const q = useGet<Tired>('/ads/tired');
    const edit = can('content.write');
    return (
        <Page title="Ads that get tired" lead="When people have seen an ad often, they click less. New pictures then help more than more money." back={BACK}>
            <How steps={['The app keeps the clicks of each week for every campaign.', 'After 3 whole weeks it compares the last week with the best one before.', 'Is it 30% lower, then the ad gets tired and you get a notice.']} />
            <Load q={q}>
                {(d) => (
                    <>
                        {d.ads.filter((a) => a.state === 'tired').map((a) => (
                            <Split key={a.source + a.name} side={
                                <Card title="What to do">
                                    <Rows><Line title="Show a new picture" text="Another view, in use, with a person's hand or a size" /><Line title="Start with another sentence" text="Name the use or the size first" /><Line title="Keep the old one next to it" text="Then you see after a week which is better" /></Rows>
                                    {edit && <Row><Button kind="main" label={`Write new texts for ${a.name}`} to={`/studio/new?type=ad_copy&brief=${encodeURIComponent(`New short ads for the campaign “${a.name}”. Start differently than before.`.slice(0, 300))}`}>Write new texts</Button><Button to="/campaigns/ads">Pause it</Button></Row>}
                                </Card>
                            }>
                                <Card title={`${a.from}: ${a.name}`} action={<Pill tone="bad">Gets tired</Pill>}>
                                    <Mut>Clicks for 100 views, each week</Mut>
                                    {a.weeks.map((w, i) => <Bar key={w.week} label={`Week ${i + 1}`} value={w.rate} max={Math.max(...a.weeks.map((x) => x.rate))} text={number(w.rate)} />)}
                                    {a.seen !== null && <p>In the last week each person saw it {number(a.seen)} times.</p>}
                                </Card>
                            </Split>
                        ))}
                        <Card title="All running ads">
                            <Table head={['Ad', 'Spent in 30 days', 'Clicks for 100 views', 'Seen by each person', '']} keys={d.ads.map((a) => a.source + a.name)} rows={d.ads.map((a) => [
                                <span key="n">{a.name}<Mut small>{a.from}</Mut></span>, money(a.spend, a.currency), a.now === null ? 'Not known yet' : `${number(a.now)}${a.best !== null && a.state !== 'good' ? `, was ${number(a.best)}` : ''}`, a.seen === null ? (a.source === 'meta_ads' ? 'Not known yet' : `${a.from} does not say`) : `${number(a.seen)} times`, <Pill key="s" tone={STATE[a.state][1]}>{STATE[a.state][0]}</Pill>,
                            ])} empty="No ad ran in the last 30 days." />
                            <Mut small>A week counts from 500 views. Ads from uploaded reports have no weeks, so nothing can be said about them.</Mut>
                        </Card>
                        {has('watch') && <Card title="Ads other shops show now">
                            {d.libraries.length ? <Rows>{d.libraries.map((l) => <Line key={l.name} title={l.name}><Out to={l.meta}>Look at Meta</Out><Out to={l.google}>Look at Google</Out></Line>)}</Rows> : <Row><Mut>Watch some similar shops first.</Mut><Button to="/research/shops">Choose shops</Button></Row>}
                            <Mut small>These are the public ad libraries of Meta and Google. An ad that runs for many weeks probably works. What others spend or sell is not public.</Mut>
                        </Card>}
                    </>
                )}
            </Load>
        </Page>
    );
}

type Which = { connected: boolean; read_at: string | null; currency: string | null; left: string[]; rows: { from: string; spend: number; says: number; seen: number | null; orders: number | null; gap: number | null; outside: boolean }[] };

export function WhichAd() {
    const q = useGet<Which>('/ads/which');
    return (
        <Page title="Which ad sold?" lead="What the ad platforms say, next to what Google Analytics saw in your shop." back={BACK}>
            <Load q={q}>
                {(d) => (
                    <>
                        {!d.connected && <Note tone="wait">Connect Google Analytics, with sales switched on. Then you see what your own shop saw. <Row><Button to="/connect/google">Connect Google</Button></Row></Note>}
                        <Card title="The last 30 days">
                            <Table head={['Ads from', 'Spent', 'The platform says', 'Your shop saw', 'Difference']} keys={d.rows.map((r) => r.from)} rows={d.rows.map((r) => [
                                r.from, money(r.spend, d.currency), money(r.says, d.currency), r.outside ? 'Sold on the marketplace' : r.seen === null ? 'Not known' : <span key="s">{money(r.seen, d.currency)}<Mut small>{number(r.orders)} orders</Mut></span>, r.gap === null ? '' : money(r.gap, d.currency),
                            ])} empty="No ad ran in the last 30 days." />
                            {d.read_at && <Mut small>Google Analytics, read {when(d.read_at)}.</Mut>}
                            {d.left.length > 0 && <Mut small>Ads in {d.left.join(', ')} are left out here.</Mut>}
                        </Card>
                        <Card title="The truth is between both">
                            <Rows><Line title="Platforms count more" text="They also count people who only saw an ad and bought later. Two platforms can count the same order." /><Line title="Your shop counts less" text="It loses people who buy later on another device, or who do not agree to be counted." /><Line title="So look at the direction" text="When both figures go up after you spend more, the ad works." /></Rows>
                            <Mut small>An ad is recognised by its tags, such as “facebook / paid”. Google adds them by itself. At Meta, set them under URL parameters of the ad: utm_source=facebook and utm_medium=paid.</Mut>
                        </Card>
                    </>
                )}
            </Load>
        </Page>
    );
}
