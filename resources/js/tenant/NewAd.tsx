import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useGet, useSend } from '../lib/api';
import { useForm } from '../lib/form';
import { money, number } from '../lib/format';
import { Area, Button, Card, Check, Field, Grid, How, Load, Mut, Note, Page, Row, Select } from '../lib/ui';
import { useMe } from './me';
import { PickProduct } from './shared';

type Place = { source: string; account: string; currency: string | null; missing: string | null };
type Options = { places: Place[]; plan: { amount: number; currency: string } | null; left: number | null; days: number; payer: string; countries: { code: string; name: string; eu: boolean }[] };
type Texts = { headlines?: string[]; descriptions?: string[]; words?: string[]; text?: string; title?: string };

const NAMES: Record<string, string> = { meta_ads: 'Facebook and Instagram', google_ads: 'Google search' };
const rows = (v: string) => v.split('\n').map((x) => x.trim()).filter(Boolean);
/** A date of the person's own calendar, n days from today. */
const inDays = (n: number) => { const d = new Date(); d.setDate(d.getDate() + n); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; };
const daysTo = (date: string) => Math.max(0, Math.round((Date.parse(date) - Date.parse(inDays(0))) / 864e5) + 1);

export function NewAd() {
    const q = useGet<Options>('/ads/new');
    return (
        <Page title="Start an ad" lead="One product, one country, a daily budget and a last day. Nothing starts before it is approved." back={['Ads', '/campaigns/ads']}>
            <How steps={['Choose where the ad appears and for which product.', 'Let the agent write the words, and change what you do not like.', 'Say how much it may cost a day and when it ends. Then send it for approval.']} />
            <Load q={q}>{(d) => (d.places.length ? <Form d={d} /> : <Card title="Connect an ad account first"><p>Campaigns can be started on Google and on Facebook and Instagram, if your provider offers it and you allowed changes.</p><Row><Button kind="main" to="/connect/meta">Connect Meta</Button><Button to="/connect/google">Connect Google</Button></Row></Card>)}</Load>
        </Page>
    );
}

function Form({ d }: { d: Options }) {
    const { can } = useMe();
    const go = useNavigate();
    const { send, busy, errors } = useSend();
    const [product, setProduct] = useState<{ id: number; title: string } | null>(null);
    const f = useForm({ source: (d.places.find((p) => !p.missing) ?? d.places[0]).source, country: 'IN', budget: '', until: inDays(13), payer: d.payer, text: '', title: '', headlines: '', descriptions: '', words: '', ordinary: false }, errors);
    const v = f.values;
    const place = d.places.find((p) => p.source === v.source)!;
    const google = v.source === 'google_ads';
    const days = daysTo(v.until);
    const month = Number(v.budget) * Math.min(30, days);
    const write = () => send({ path: '/ads/texts', body: { product: product!.id, source: v.source, country: v.country }, then: (t: Texts) => f.setValues((old) => ({ ...old, text: t.text ?? old.text, title: t.title ?? old.title, headlines: t.headlines?.join('\n') ?? old.headlines, descriptions: t.descriptions?.join('\n') ?? old.descriptions, words: t.words?.join('\n') ?? old.words })) });
    const first = (key: string) => errors[key] ?? Object.entries(errors).find(([k]) => k.startsWith(`${key}.`))?.[1];

    return (
        <form className="flex flex-col gap-4" onSubmit={f.submit(() => send({ path: '/ads/start', body: { ...v, product: product!.id, headlines: rows(v.headlines), descriptions: rows(v.descriptions), words: rows(v.words) }, say: 'Ready. It starts after it is approved.', then: () => go(can('approvals.review') ? '/approvals?show=ads' : '/campaigns/ads') }))}>
            <Card title="1. Where and what">
                <Grid min={240}>
                    <Select label="Where" {...f.at('source')} options={d.places.map((p) => [p.source, NAMES[p.source]])} hint={`Ad account: ${place.account}`} />
                    <Select label="Country" {...f.at('country')} options={d.countries.map((c) => [c.code, c.name])} hint="Choose only a country you deliver to" />
                </Grid>
                {place.missing && <Note tone="wait">{place.missing}</Note>}
                {product ? <Row between><b className="min-w-0 break-words">{product.title}</b><Button onClick={() => setProduct(null)}>Choose another product</Button></Row> : <PickProduct busy={busy} action="Choose" pick={setProduct} />}
            </Card>
            {product && !place.missing && (
                <>
                    <Card title="2. The words" action={<Button disabled={busy} onClick={write}>Write them for me (1 credit)</Button>}>
                        {google ? (
                            <>
                                <Area label="Headlines, one on each line" rows={7} {...f.at('headlines')} error={first('headlines')} hint="At least 3, each up to 30 characters. Google mixes them" required />
                                <Area label="Descriptions, one on each line" rows={4} {...f.at('descriptions')} error={first('descriptions')} hint="2 to 4, each up to 90 characters" required />
                                <Area label="What people search for, one on each line" rows={7} {...f.at('words')} error={first('words')} hint="The ad is shown when somebody searches for something with this meaning. Exact wishes such as “cotton table runner” cost less than “table”" required />
                            </>
                        ) : (
                            <>
                                <Area label="Text" rows={4} maxLength={500} {...f.at('text')} required />
                                <Field label="Headline below the photo" maxLength={40} {...f.at('title')} hint="Up to 40 characters" required />
                                <Mut small>The ad shows the first photo of the product, and a button that opens its page in your shop.</Mut>
                            </>
                        )}
                        <Mut small>Write only what is true. You are responsible for your ad.</Mut>
                    </Card>
                    <Card title="3. What it may cost">
                        <Grid min={240}>
                            <Field label={`Daily budget in ${place.currency}`} type="number" min={0.01} step="any" {...f.at('budget')} required />
                            <Field label="Last day" type="date" min={inDays(0)} max={inDays(d.days)} {...f.at('until')} hint={`At most ${number(d.days)} days from today`} required />
                        </Grid>
                        {d.countries.find((c) => c.code === v.country)?.eu && !google && <Field label="Who pays for the ad?" maxLength={100} {...f.at('payer')} hint="In the European Union, Meta shows this name next to the ad" required />}
                        {Number(v.budget) > 0 && days > 0 && <Note tone={d.left !== null && month > d.left ? 'bad' : 'ok'}>At most about <b>{money(Number(v.budget) * days, place.currency!)}</b> in {number(days)} {days === 1 ? 'day' : 'days'}. {d.left !== null && (month > d.left ? <>Only <b>{money(d.left, place.currency!)}</b> of your plan is left, so this is too much.</> : <>Of your plan, {money(d.left, place.currency!)} is left for the next 30 days.</>)}</Note>}
                        <Mut small>On a single day {google ? 'Google may spend up to twice' : 'Meta may spend clearly more than'} the daily budget, and less on other days. You pay the ad account directly, not us.</Mut>
                        <Check label="This is an ordinary product" hint="It is not about credit, jobs, housing, politics, medicine, alcohol or anything else with special rules for ads" {...f.at('ordinary')} />
                    </Card>
                    <Row><Button submit kind="main" disabled={busy || !v.ordinary}>Send for approval</Button><Mut small>{google ? 'Google' : 'Meta'} checks every new ad. This can take a day.</Mut></Row>
                </>
            )}
        </form>
    );
}
