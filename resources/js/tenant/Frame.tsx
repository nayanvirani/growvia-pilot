import { Bell, Box, CalendarCheck, ChartNoAxesColumn, CircleHelp, FileText, Flag, FlaskConical, House, Landmark, Lightbulb, ListChecks, Megaphone, MessageCircleQuestion, Menu, PenLine, Plug, Scale, Settings, SlidersHorizontal, Sparkles, SquareCheck, Target, TrendingUp, TriangleAlert, Users, Workflow, X, type LucideIcon } from 'lucide-react';
import { Suspense, useEffect, useRef, useState } from 'react';
import { Link, NavLink, Outlet, useLocation } from 'react-router-dom';
import { appName, chooseWorkspace, queries, useGet, useSend } from '../lib/api';
import { ask, Feedback } from '../lib/feedback';
import { day, when } from '../lib/format';
import { Mut, Note, Pill } from '../lib/ui';
import { useMe } from './me';
import { Search } from './Search';
import { News } from './News';
import { StopButton, StopNotice } from './Guard';
import type { Notices } from './types';

const NAV: [string, [string, LucideIcon, string][]][] = [
    ['', [['AI Agent', Sparkles, '/agent'], ['Command Center', House, '/'], ['Weekly plan', CalendarCheck, '/week'], ['Approvals', SquareCheck, '/approvals'], ['Tasks', ListChecks, '/tasks'], ['Ask about your shop', MessageCircleQuestion, '/ask']]],
    ['Look ahead', [['Forecast', TrendingUp, '/forecast'], ['Problems and chances', TriangleAlert, '/problems'], ['What if', SlidersHorizontal, '/what-if'], ['Goals', Flag, '/goals'], ['Decisions', Scale, '/decisions'], ['New products', Lightbulb, '/new-products']]],
    ['Money', [['Money in the bank', Landmark, '/money'], ['Invoices', FileText, '/documents']]],
    ['Grow', [['Products', Box, '/products'], ['Research Lab', FlaskConical, '/research'], ['Lead Finder', Target, '/leads'], ['Customers', Users, '/customers'], ['Marketing Studio', PenLine, '/studio'], ['Campaigns', Megaphone, '/campaigns']]],
    ['Run', [['Automations', Workflow, '/automations'], ['Analytics', ChartNoAxesColumn, '/analytics']]],
    ['Set up', [['Integrations', Plug, '/connect'], ['Settings', Settings, '/settings']]],
];
/** Parts a super admin can switch off. */
const PART: Record<string, string> = { '/week': 'plan', '/ask': 'ask', '/problems': 'problems', '/documents': 'documents', '/forecast': 'forecast', '/decisions': 'forecast', '/what-if': 'profit', '/goals': 'targets', '/money': 'money', '/new-products': 'ideas' };
const NEEDS: Record<string, string> = { '/customers': 'content.write', '/documents': 'content.write', '/money': 'workspace.manage' };
const PHONE: [string, LucideIcon, string][] = [['Home', House, '/'], ['Agent', Sparkles, '/agent'], ['Approve', SquareCheck, '/approvals'], ['Products', Box, '/products'], ['Ask', MessageCircleQuestion, '/ask']];

export const useNotices = () => useGet<Notices>('/notices', () => 45_000);

export function Frame() {
    const { workspace, can, has } = useMe();
    const { pathname } = useLocation();
    const [menu, setMenu] = useState(false);
    const notices = useNotices().data;
    useEffect(() => { setMenu(false); window.scrollTo(0, 0); }, [pathname]);
    if (!workspace) return <NoWorkspace />;
    if (workspace.suspended) return <div className="p-8"><Note tone="bad">This workspace is suspended. Contact support.</Note></div>;
    const side = (
        <>
            <div className="text-navy px-2.5 text-[19px] font-bold break-words">{workspace.brand?.logo_url ? <img src={workspace.brand.logo_url} alt={workspace.brand.name} referrerPolicy="no-referrer" className="max-h-10 max-w-full object-contain" /> : (workspace.brand?.name ?? appName)}</div>
            <nav aria-label="Main" className="flex flex-col gap-2.5">
                {NAV.map(([group, all]): [string, typeof all] => [group, all.filter(([, , to]) => (!NEEDS[to] || can(NEEDS[to])) && (!PART[to] || has(PART[to])))]).filter(([, items]) => items.length > 0).map(([group, items]) => (
                    <div key={group} className="flex flex-col gap-0.5">
                        {group && <div className="text-mut px-3 pb-1 text-[13px]">{group}</div>}
                        {items.map(([label, Icon, to]) => (
                            <NavLink key={to} to={to} end={to === '/'} className={({ isActive }) => `flex min-h-11 items-center md:min-h-9 gap-2.5 rounded-lg px-3 ${isActive ? 'bg-sky text-blue font-bold' : 'hover:bg-ground font-medium'}`}>
                                <Icon size={18} aria-hidden />
                                <span className="flex-1">{label}</span>
                                {to === '/approvals' && !!notices?.pending && <Pill tone="wait">{notices.pending}</Pill>}
                                {to === '/problems' && !!notices?.problems && <Pill tone="wait">{notices.problems}</Pill>}
                            </NavLink>
                        ))}
                    </div>
                ))}
            </nav>
            <AgentCard onboarded={workspace.onboarded} toConnect={can('stores.manage') ? notices?.to_connect ?? 0 : 0} can={can('content.write')} />
        </>
    );
    return (
        <div className="min-h-screen md:flex">
            <a href="#main" className="bg-blue sr-only z-50 rounded-lg px-4 py-2 text-white focus:not-sr-only focus:fixed focus:top-2 focus:left-2">Skip to content</a>
            <aside className="border-line sticky top-0 hidden h-screen w-59 flex-none flex-col gap-4 overflow-y-auto border-r bg-white px-3.5 py-4 md:flex md:gap-3">{side}</aside>
            {menu && (
                <div className="fixed inset-0 z-40 md:hidden">
                    <button aria-label="Close menu" className="bg-ink/45 absolute inset-0" onClick={() => setMenu(false)} />
                    <aside className="absolute inset-y-0 left-0 flex w-72 flex-col gap-4 overflow-y-auto bg-white px-3.5 py-4.5">
                        <button aria-label="Close menu" className="absolute top-3 right-3 flex size-11 items-center justify-center" onClick={() => setMenu(false)}><X size={20} /></button>
                        {side}
                    </aside>
                </div>
            )}
            <div className="min-w-0 flex-1 pb-20 md:pb-0">
                <Header notices={notices} openMenu={() => setMenu(true)} />
                <main id="main" className="mx-auto flex max-w-[1240px] flex-col gap-5 px-4 py-6 md:px-8 md:py-7">
                    <StopNotice notices={notices} />
                    <PlanNotice notices={notices} zone={workspace.timezone} />
                    <BrokenNotice broken={notices?.broken} />
                    <News items={notices?.news ?? []} />
                    <Suspense fallback={null}><Outlet key={workspace.id} /></Suspense>
                </main>
            </div>
            <nav aria-label="Main, short" className="border-line fixed inset-x-0 bottom-0 z-30 flex border-t bg-white md:hidden">
                {PHONE.filter(([, , to]) => !PART[to] || has(PART[to])).map(([label, Icon, to]) => (
                    <NavLink key={to} to={to} end={to === '/'} className={({ isActive }) => `relative flex min-h-15 flex-1 flex-col items-center justify-center gap-0.5 text-[13px] ${isActive ? 'text-blue font-bold' : 'font-medium'}`}>
                        <Icon size={20} aria-hidden />{label}
                        {to === '/approvals' && !!notices?.pending && <span className="bg-amber text-ink absolute top-1 left-1/2 ml-1.5 rounded-full px-1.5 text-[11px] font-bold">{notices.pending}</span>}
                    </NavLink>
                ))}
            </nav>
            <Feedback />
        </div>
    );
}

function AgentCard({ onboarded, toConnect, can }: { onboarded: boolean; toConnect: number; can: boolean }) {
    if (!can) return null;
    const left = onboarded ? toConnect : 2;
    return (
        <Link to={!onboarded ? '/start' : toConnect ? '/start/accounts' : '/agent'} className="bg-navy flex flex-col gap-2 rounded-xl p-3.5 text-white">
            <span className="font-bold">{onboarded ? 'Your AI agent is ready' : 'Let the AI agent set you up'}</span>
            <span className="h-1.5 rounded-full bg-[#48648C]"><span className="bg-amber block h-1.5 rounded-full" style={{ width: onboarded ? `${100 - left * 20}%` : '10%' }} /></span>
            <span className="text-sm">{!onboarded ? 'One question, one click' : left ? (left === 1 ? '1 kind of account left to connect' : 'Connect your store and channels') : 'Tell it what you want'}</span>
        </Link>
    );
}

function Header({ notices, openMenu }: { notices?: Notices; openMenu: () => void }) {
    const { user, tenants, workspace, can, has } = useMe();
    const { send } = useSend();
    const [open, setOpen] = useState<'bell' | 'user' | null>(null);
    const box = useRef<HTMLDivElement>(null);
    const { pathname } = useLocation();
    useEffect(() => setOpen(null), [pathname]);
    useEffect(() => {
        const out = (e: Event) => (e instanceof KeyboardEvent ? e.key === 'Escape' : !box.current?.contains(e.target as Node)) && setOpen(null);
        document.addEventListener('pointerdown', out);
        document.addEventListener('keydown', out);
        return () => { document.removeEventListener('pointerdown', out); document.removeEventListener('keydown', out); };
    }, []);
    const bell = () => {
        if (open !== 'bell' && notices?.unread) send({ path: '/alerts/read' });
        setOpen(open === 'bell' ? null : 'bell');
    };
    return (
        <header className="border-line sticky top-0 z-20 flex items-center justify-between gap-2.5 border-b bg-white px-4 py-2 md:static md:px-8 md:py-3">
            <div className="flex min-w-0 items-center gap-2">
                <button aria-label="Open menu" className="flex size-11 flex-none items-center justify-center md:hidden" onClick={openMenu}><Menu size={22} /></button>
                <div className="min-w-0 truncate"><b>{workspace.name}</b> <span className="text-mut hidden sm:inline">{workspace.client ? '' : `${workspace.plan} plan`}</span></div>
            </div>
            <div ref={box} className="relative flex items-center gap-1 md:gap-3">
                <StopButton notices={notices} />
                <Search pages={NAV.flatMap(([, items]) => items).filter(([, , to]) => (!NEEDS[to] || can(NEEDS[to])) && (!PART[to] || has(PART[to]))).map(([label, , to]): [string, string] => [label, to]).concat([['Help', '/help']])} />
                <Link to="/help" aria-label="Help" className="hidden min-h-11 items-center gap-1.5 font-semibold sm:flex"><CircleHelp size={18} aria-hidden />Help</Link>
                <button aria-label={`Notices, ${notices?.unread ?? 0} unread`} aria-expanded={open === 'bell'} className="relative flex size-11 items-center justify-center" onClick={bell}>
                    <Bell size={20} aria-hidden />
                    {!!notices?.unread && <span className="bg-bad absolute top-1.5 right-1.5 size-2.5 rounded-full" />}
                </button>
                <button aria-expanded={open === 'user'} className="flex min-h-11 items-center gap-2 font-semibold" onClick={() => setOpen(open === 'user' ? null : 'user')}>
                    <span className="bg-sky text-info flex size-9 items-center justify-center rounded-full font-bold">{user.name.charAt(0).toUpperCase()}</span>
                    <span className="hidden md:inline">{user.name}</span>
                </button>
                {open === 'bell' && (
                    <div className="border-line absolute top-12 right-0 z-30 flex max-h-[70vh] w-[min(380px,calc(100vw-32px))] flex-col overflow-y-auto rounded-xl border bg-white p-2 shadow-lg">
                        {notices?.items.length ? notices.items.map((n) => {
                            const body = <><span className={`mt-1.5 size-2 flex-none rounded-full ${n.level === 'error' ? 'bg-bad' : 'bg-blue'}`} /><span className="min-w-0"><span className="block">{n.message}</span><span className="text-mut text-sm">{when(n.created_at)}</span></span></>;
                            return n.link ? <Link key={n.id} to={n.link} className="hover:bg-ground flex gap-2.5 rounded-lg p-2.5">{body}</Link> : <div key={n.id} className="flex gap-2.5 p-2.5">{body}</div>;
                        }) : <div className="p-3"><Mut>No notices yet.</Mut></div>}
                    </div>
                )}
                {open === 'user' && (
                    <div className="border-line absolute top-12 right-0 z-30 flex w-72 flex-col rounded-xl border bg-white p-2 shadow-lg">
                        <div className="text-mut truncate px-3 py-2 text-sm">{user.email}</div>
                        {tenants.length > 1 && tenants.map((t) => (
                            <button key={t.id} className={`hover:bg-ground min-h-11 truncate rounded-lg px-3 text-left ${t.id === workspace.id ? 'font-bold' : ''}`} onClick={() => { chooseWorkspace(t.id); void queries.resetQueries(); setOpen(null); }}>{t.name}</button>
                        ))}
                        <Link to="/settings/sign-in" className="hover:bg-ground flex min-h-11 items-center rounded-lg px-3">Your account</Link>
                        <Link to="/help" className="hover:bg-ground flex min-h-11 items-center rounded-lg px-3">Help</Link>
                        <button className="hover:bg-ground min-h-11 rounded-lg px-3 text-left" onClick={() => void import('./Phone').then((m) => m.silence()).catch(() => {}).finally(() => send({ path: '/logout', then: () => location.assign('/login') }))}>Sign out</button>
                    </div>
                )}
            </div>
        </header>
    );
}

function BrokenNotice({ broken }: { broken?: Notices['broken'] }) {
    if (!broken?.length) return null;
    return (
        <Note tone="bad">
            <b>{broken.map((b) => b.name).join(' and ')} {broken.length === 1 ? 'needs' : 'need'} to be connected again.</b> Approved texts wait until then.{' '}
            <Link to={broken.length === 1 ? `/connect/${broken[0].provider}` : '/connect'} className="font-bold underline">Connect again</Link>
        </Note>
    );
}

function PlanNotice({ notices, zone }: { notices?: Notices; zone: string }) {
    if (!notices) return null;
    const { status, period_end, read_only_at, trial, ending, claimed } = notices.plan;
    if (notices.plan.managed) return (
        <>
            {status === 'expired' && <Note tone="bad"><b>This workspace is read-only right now.</b> You can look at everything, but not change it. Contact the agency that manages it.</Note>}
            {!notices.working && <Note tone="wait">Background work is paused right now. Nothing is lost.</Note>}
        </>
    );
    const what = trial ? 'Your trial' : 'Your plan';
    const how = claimed ? 'You told us that you have paid. We are checking it.' : <Link to="/settings/plan" className="font-bold underline">How to renew</Link>;
    return (
        <>
            {status === 'expired' && <Note tone="bad"><b>{what} ended on {day(period_end, zone)}.</b> You can look at everything, but not change it. {how}</Note>}
            {status === 'past_due' && <Note tone="wait"><b>{what} ended on {day(period_end, zone)}.</b> Everything keeps working until {day(read_only_at, zone)}. {how}</Note>}
            {(status === 'trialing' || status === 'active') && ending && <Note><b>{what} ends on {day(period_end, zone)}.</b> {how}</Note>}
            {!notices.working && <Note tone="wait">Background work is paused right now, so syncs and the AI agent wait. Your provider has been told. Nothing is lost.</Note>}
        </>
    );
}

function NoWorkspace() {
    const { send, busy } = useSend();
    const create = async () => {
        const name = await ask({ title: 'Create a workspace', text: 'You are not part of any workspace yet.', input: 'Business name', action: 'Create' });
        if (name) send({ path: '/workspaces', body: { name }, then: () => void queries.resetQueries() });
    };
    return <div className="flex flex-col gap-4 p-8"><p>You are not part of any workspace yet.</p><button className="bg-blue min-h-11 self-start rounded-lg px-4 font-semibold text-white" disabled={busy} onClick={() => void create()}>Create a workspace</button><Feedback /></div>;
}
