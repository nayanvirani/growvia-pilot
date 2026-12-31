import { Bot, PenLine, ShieldCheck, Users, type LucideIcon } from 'lucide-react';
import { useState } from 'react';
import { Link, Navigate } from 'react-router-dom';
import { appName, queries, useGet, useSend } from '../lib/api';
import { day, money, number } from '../lib/format';
import { Front } from '../lib/front';
import { LEGAL, LegalText } from '../lib/legal';
import { Bullets, Button, Check, Load, Mut } from '../lib/ui';
import type { Me } from './types';

type Versions = Record<string, number>;
type Site = {
    headline: string; intro: string | null; support_email: string | null; registration_open: boolean; trial_days: number; legal: Versions; works_with: string[];
    plans: { id: number; name: string; price_inr: number | null; description: string | null; limits: Record<string, number> }[];
};

const kinds = (v: Versions) => Object.keys(LEGAL).filter((k) => v[k]);

export const LegalLinks = ({ versions }: { versions?: Versions }) => (
    versions && kinds(versions).length > 0 ? <nav aria-label="Legal" className="flex flex-wrap gap-x-5 text-sm">{kinds(versions).map((k) => <Link key={k} className="link inline-flex min-h-8 items-center" to={`/${k}`}>{LEGAL[k]}</Link>)}</nav> : null
);

/** The box people tick. The texts open in a new tab, so nothing typed is lost. */
export function Agree({ versions, value, onValue, error }: { versions: Versions; value: boolean; onValue: (v: boolean) => void; error?: string }) {
    const link = (k: string) => <a className="link" href={`/${k}`} target="_blank" rel="noreferrer">{LEGAL[k].toLowerCase()}</a>;
    return <Check value={value} onValue={onValue} error={error} label={<>{versions.terms && <>I agree to the {link('terms')}</>}{versions.terms && versions.privacy && ' and '}{versions.privacy && <>{versions.terms ? '' : 'I '}have read the {link('privacy')}</>}.</>} />;
}

export function Legal({ kind }: { kind: string }) {
    const q = useGet<{ body: string; published_at: string }>(`/legal/${kind}`);
    if (q.error) return <Front title={LEGAL[kind]} lead="This text has not been published yet."><Link className="link" to="/">Back</Link></Front>;
    return <Load q={q}>{(d) => <Front title={LEGAL[kind]} lead={`${appName}, ${day(d.published_at)}`} wide={760}><LegalText text={d.body} /><Link className="link" to="/">Back</Link></Front>}</Load>;
}

/** Shown once after the terms or the privacy policy changed in an important way. */
export function AgreeAgain({ versions }: { versions: Me['agree'] }) {
    const { send, now, errors } = useSend();
    const [on, setOn] = useState(false);
    const what = kinds(versions).map((k) => LEGAL[k].toLowerCase()).join(' and ');
    return (
        <Front title="Please read this first" lead={`Our ${what} changed or are new. You need to agree before you go on.`}>
            <form className="flex flex-col gap-4.5" onSubmit={(e) => { e.preventDefault(); send({ path: '/agree', body: { agree: on ? Object.values(versions) : [] } }); }}>
                <Agree versions={versions} value={on} onValue={setOn} error={errors.agree} />
                <Button submit kind="main" full busy={now === '/agree'}>Continue</Button>
            </form>
            <Mut small>Your automations and planned posts keep running meanwhile.</Mut>
            <Mut small><button className="link" onClick={() => send({ path: '/logout', then: () => void queries.resetQueries() })}>Sign out</button></Mut>
        </Front>
    );
}

const PARTS: [LucideIcon, string, string][] = [
    [Bot, 'An agent that starts for you', 'Tell it what you sell. It looks at your shop, finds keywords and similar shops, and makes a plan.'],
    [PenLine, 'Texts for shop and channels', 'Product listings, posts, e-mails and ads, written with the facts of your products.'],
    [Users, 'Business buyers', 'Collect companies that could buy from you, see how well they fit, and prepare a first message.'],
    [ShieldCheck, 'You stay in charge', 'You decide what is published. A changed listing can be put back in most shops.'],
];
const LIMITS: [string, string, string][] = [['stores', 'shop', 'shops'], ['ai_credits', 'AI credit a month', 'AI credits a month'], ['leads', 'new company a month', 'new companies a month'], ['workflows', 'automation', 'automations'], ['members', 'person', 'people'], ['workspaces', 'client workspace', 'client workspaces']];

/** The main address for visitors: what the product does and what it costs. */
export function Welcome() {
    const q = useGet<Site>('/site');
    if (q.error) return <Navigate to="/login" replace />;
    return (
        <Load q={q}>
            {(d) => {
                const start = d.registration_open ? <Button to="/register" kind="main" big>{d.trial_days ? `Try it free for ${d.trial_days} days` : 'Create an account'}</Button> : d.support_email ? <Button href={`mailto:${d.support_email}`} kind="main" big>Ask for access</Button> : null;
                return (
                    <div className="flex min-h-screen flex-col bg-white">
                        <title>{appName}</title>
                        <header className="mx-auto flex w-full max-w-[1100px] flex-wrap items-center justify-between gap-3 px-4 py-4 md:px-8">
                            <div className="text-navy text-[21px] font-bold">{appName}</div>
                            <Button to="/login">Sign in</Button>
                        </header>
                        <main>
                            <section className="bg-navy text-white">
                                <div className="mx-auto flex max-w-[1100px] flex-col items-start gap-5 px-4 py-14 md:px-8 md:py-20">
                                    <h1 className="max-w-[18ch] text-[34px] leading-[1.1] font-bold tracking-tight text-balance md:text-[52px]">{d.headline}</h1>
                                    {d.intro && <p className="max-w-[56ch] text-lg whitespace-pre-line">{d.intro}</p>}
                                    {start}
                                    {d.registration_open && <p className="text-sm">No card needed.</p>}
                                </div>
                            </section>
                            <section className="mx-auto flex max-w-[1100px] flex-col gap-8 px-4 py-12 md:px-8 md:py-16">
                                <h2 className="text-[26px] font-bold">What it does</h2>
                                <div className="grid gap-x-10 gap-y-7 md:grid-cols-2">
                                    {PARTS.map(([Icon, title, text]) => <div key={title} className="flex gap-3.5"><Icon size={24} className="text-blue mt-0.5 flex-none" aria-hidden /><div><h3 className="text-lg font-bold">{title}</h3><p className="text-mut">{text}</p></div></div>)}
                                </div>
                                {d.works_with.length > 0 && <p>Works with <b>{d.works_with.join(', ')}</b> and product lists from a spreadsheet.</p>}
                            </section>
                            {d.plans.length > 0 && (
                                <section id="prices" className="bg-ground">
                                    <div className="mx-auto flex max-w-[1100px] flex-col gap-6 px-4 py-12 md:px-8 md:py-16">
                                        <h2 className="text-[26px] font-bold">Plans and prices</h2>
                                        <div className="grid gap-4" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(min(230px, 100%), 1fr))' }}>
                                            {d.plans.map((p) => (
                                                <div key={p.id} className="border-line flex flex-col gap-3 rounded-xl border bg-white p-5">
                                                    <h3 className="text-lg font-bold">{p.name}</h3>
                                                    <p>{p.price_inr === null ? <b className="text-2xl">On request</b> : p.price_inr === 0 ? <b className="text-2xl">Free</b> : <><b className="text-2xl">{money(p.price_inr)}</b> a month</>}</p>
                                                    {p.description && <p className="text-mut">{p.description}</p>}
                                                    <Bullets items={LIMITS.filter(([k]) => p.limits[k] > 0).map(([k, one, more]) => `${number(p.limits[k])} ${p.limits[k] === 1 ? one : more}`)} />
                                                </div>
                                            ))}
                                        </div>
                                        <Mut>You pay by UPI, bank transfer or another way we agree on. Nothing is charged by itself.</Mut>
                                    </div>
                                </section>
                            )}
                        </main>
                        <footer className="mx-auto flex w-full max-w-[1100px] flex-wrap items-center justify-between gap-3 px-4 py-7 md:px-8">
                            <span>{appName}{d.support_email && <>, <a className="link" href={`mailto:${d.support_email}`}>{d.support_email}</a></>}</span>
                            <LegalLinks versions={d.legal} />
                        </footer>
                    </div>
                );
            }}
        </Load>
    );
}
