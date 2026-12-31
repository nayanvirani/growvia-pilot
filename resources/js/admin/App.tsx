import { Building2, House, Menu, Plug } from 'lucide-react';
import { lazy, Suspense, useEffect, useState } from 'react';
import { Navigate, NavLink, Outlet, Route, Routes, useLocation } from 'react-router-dom';
import { ApiError, appName, queries, useGet, useSend } from '../lib/api';
import { Feedback } from '../lib/feedback';
import { Front, SignIn } from '../lib/front';
import { Button, Note } from '../lib/ui';
import { MeContext, useMe, type Me } from './shared';

const page = <K extends string>(load: () => Promise<Record<K, () => React.ReactNode>>, name: K) => lazy(() => load().then((m) => ({ default: m[name] })));
const platform = () => import('./Platform');
const customers = () => import('./Customers');
const pool = () => import('./Pool');
const guides = () => import('./Guides');
const business = () => import('./Business');
const requests = () => import('./Requests');
const announcements = () => import('./Announcements');

const Receipt = page(customers, 'Receipt');
const PAGES = [
    ['/', page(platform, 'Overview')], ['/plans', page(platform, 'Plans')], ['/settings', page(platform, 'General')], ['/settings/billing', page(platform, 'Billing')], ['/people', page(platform, 'Users')], ['/people/admins', page(platform, 'Admins')], ['/people/activity', page(platform, 'Activity')], ['/account', page(platform, 'Account')], ['/server', page(platform, 'Server')],
    ['/requests', page(requests, 'Requests')], ['/requests/announcements', page(announcements, 'Announcements')], ['/business', page(business, 'Business')], ['/settings/privacy', page(platform, 'Privacy')], ['/settings/backups', page(platform, 'Backups')], ['/business/health', page(business, 'Health')], ['/workspaces/:id/credits', page(customers, 'Credits')],
    ['/workspaces', page(customers, 'Workspaces')], ['/workspaces/:id', page(customers, 'Workspace')], ['/workspaces/:id/payment', page(customers, 'Pay')], ['/payments', page(customers, 'Payments')],
    ['/providers/ai', page(pool, 'AiPool')], ['/providers/ai/:id', page(pool, 'AiProvider')], ['/providers/image', page(pool, 'ImagePool')], ['/providers/image/:id', page(pool, 'ImageProvider')], ['/providers/mail', page(pool, 'MailPool')], ['/providers/mail/:id', page(pool, 'MailProvider')],
    ['/providers', page(guides, 'Providers')], ['/providers/agent', page(guides, 'AgentSettings')], ['/providers/:name', page(guides, 'Setup')],
] as const;
const NAV: [string, string][] = [['Overview', '/'], ['Workspaces', '/workspaces'], ['Requests', '/requests'], ['Payments', '/payments'], ['Business', '/business'], ['Plans', '/plans'], ['Providers', '/providers'], ['Settings', '/settings'], ['People', '/people']];

export default function App() {
    const { pathname } = useLocation();
    const q = useGet<Me>('/me');
    if (q.isPending) return null;
    if (!q.data || q.error) {
        if (q.error instanceof ApiError && q.error.status !== 401) return <Front title="This did not load" lead={q.error.message}><Button onClick={() => void q.refetch()}>Try again</Button></Front>;
        return <SignIn title="Super admin sign-in" lead="Runs the whole platform. Workspace accounts do not work here." done={() => void queries.resetQueries()} links={<p>Looking for your shop? <a className="link" href="/login">Workspace sign-in</a></p>} />;
    }
    if (pathname === '/login') return <Navigate to="/" replace />;
    const blocked = q.data.two_factor_required && !q.data.two_factor;
    return (
        <MeContext value={q.data}>
            <Routes>
                {!blocked && <Route path="/workspaces/:id/receipt/:kind/:entry" element={<Suspense fallback={null}><Receipt /></Suspense>} />}
                <Route element={<Frame blocked={blocked} />}>
                    {PAGES.filter(([path]) => !blocked || path === '/account').map(([path, Page]) => <Route key={path} path={path} element={<Page />} />)}
                    <Route path="*" element={<Navigate to={blocked ? '/account' : '/'} replace />} />
                </Route>
            </Routes>
        </MeContext>
    );
}

function Frame({ blocked }: { blocked: boolean }) {
    const me = useMe();
    const { send } = useSend();
    const { pathname } = useLocation();
    const [more, setMore] = useState(false);
    useEffect(() => { setMore(false); window.scrollTo(0, 0); }, [pathname]);
    const phone: [string, typeof House, string][] = [['Overview', House, '/'], ['Workspaces', Building2, '/workspaces'], ['Providers', Plug, '/providers']];
    return (
        <div className="min-h-screen pb-20 lg:pb-0">
            <header className="bg-navy text-white">
                <div className="mx-auto flex max-w-[1280px] flex-wrap items-center gap-x-4 px-4 md:px-8">
                    <div className="py-3.5 text-[17px] font-bold">{appName} <span className="font-normal opacity-80">Super admin</span></div>
                    <nav aria-label="Main" className="hidden flex-1 lg:flex">
                        {!blocked && NAV.map(([label, to]) => <NavLink key={to} to={to} end={to === '/'} className={({ isActive }) => `flex min-h-13 items-center border-b-[3px] px-2 font-semibold whitespace-nowrap xl:px-2.5 ${isActive ? 'border-amber' : 'border-transparent opacity-90 hover:opacity-100'}`}>{label}</NavLink>)}
                    </nav>
                    <div className="ml-auto flex items-center gap-4 font-semibold"><NavLink to="/account" className="flex min-h-11 items-center">{me.name}</NavLink><button className="min-h-11 opacity-90 hover:opacity-100" onClick={() => send({ path: '/logout', then: () => location.assign('/admin/login') })}>Sign out</button></div>
                </div>
            </header>
            <main className="mx-auto flex max-w-[1280px] flex-col gap-5 px-4 py-6 md:px-8 md:py-7">
                {blocked && <Note tone="wait"><b>Turn on two-step sign-in first.</b> It is required for super admins.</Note>}
                <Suspense fallback={null}><Outlet /></Suspense>
            </main>
            {!blocked && (
                <>
                    {more && <nav aria-label="More" className="border-line fixed inset-x-0 bottom-15 z-30 grid grid-cols-2 gap-1 border-t bg-white p-3 lg:hidden">{NAV.filter(([, to]) => !phone.some(([, , p]) => p === to)).map(([label, to]) => <NavLink key={to} to={to} className="flex min-h-11 items-center px-3 font-semibold">{label}</NavLink>)}</nav>}
                    <nav aria-label="Main, short" className="border-line fixed inset-x-0 bottom-0 z-30 flex border-t bg-white lg:hidden">
                        {phone.map(([label, Icon, to]) => <NavLink key={to} to={to} end={to === '/'} className={({ isActive }) => `flex min-h-15 flex-1 flex-col items-center justify-center gap-0.5 text-[13px] ${isActive ? 'text-blue font-bold' : 'font-medium'}`}><Icon size={20} aria-hidden />{label}</NavLink>)}
                        <button aria-expanded={more} className="flex min-h-15 flex-1 flex-col items-center justify-center gap-0.5 text-[13px] font-medium" onClick={() => setMore(!more)}><Menu size={20} aria-hidden />More</button>
                    </nav>
                </>
            )}
            <Feedback />
        </div>
    );
}
