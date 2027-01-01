import { Building2, ChartNoAxesColumn, CreditCard, House, Inbox, Layers, LogOut, Menu, Plug, Settings, Sparkles, UserCog, Users, X, type LucideIcon } from 'lucide-react';
import { Suspense, useEffect, useState } from 'react';
import { NavLink, Outlet, useLocation } from 'react-router-dom';
import { appName, useSend } from '../lib/api';
import { Feedback } from '../lib/feedback';
import { Note } from '../lib/ui';
import { useMe } from './shared';

const NAV: [string, [string, LucideIcon, string][]][] = [
    ['', [['Overview', House, '/']]],
    ['Customers', [['Workspaces', Building2, '/workspaces'], ['Requests', Inbox, '/requests'], ['Payments', CreditCard, '/payments']]],
    ['Platform', [['Business', ChartNoAxesColumn, '/business'], ['Plans', Layers, '/plans'], ['AI team and features', Sparkles, '/features']]],
    ['Set up', [['Providers', Plug, '/providers'], ['Settings', Settings, '/settings'], ['People', Users, '/people']]],
];
const PHONE: [string, LucideIcon, string][] = [['Overview', House, '/'], ['Workspaces', Building2, '/workspaces'], ['Requests', Inbox, '/requests'], ['Providers', Plug, '/providers']];

/** The menu is on the left, as in a workspace. Its dark colour shows at a glance that this is the super admin side. */
export function Frame({ blocked }: { blocked: boolean }) {
    const me = useMe();
    const { send } = useSend();
    const { pathname } = useLocation();
    const [menu, setMenu] = useState(false);
    useEffect(() => { setMenu(false); window.scrollTo(0, 0); }, [pathname]);
    const row = 'flex min-h-11 items-center gap-2.5 rounded-lg px-3 text-left md:min-h-9';
    const item = ({ isActive }: { isActive: boolean }) => `${row} ${isActive ? 'bg-white text-navy font-bold' : 'font-medium hover:bg-white/10'}`;
    const side = (
        <>
            <div className="px-2.5 pr-10 break-words md:pr-2.5"><div className="text-[19px] font-bold">{appName}</div><div className="text-sm opacity-80">Super admin</div></div>
            <nav aria-label="Main" className="flex flex-1 flex-col gap-2.5">
                {!blocked && NAV.map(([group, items]) => (
                    <div key={group} className="flex flex-col gap-0.5">
                        {group && <div className="px-3 pb-1 text-[13px] opacity-75">{group}</div>}
                        {items.map(([label, Icon, to]) => <NavLink key={to} to={to} end={to === '/'} className={item}><Icon size={18} aria-hidden />{label}</NavLink>)}
                    </div>
                ))}
            </nav>
            <div className="flex flex-col gap-0.5 border-t border-white/20 pt-3">
                <NavLink to="/account" className={item}><UserCog size={18} aria-hidden /><span className="min-w-0 truncate">{me.name}</span></NavLink>
                <button className={`${row} font-medium hover:bg-white/10`} onClick={() => send({ path: '/logout', then: () => location.assign('/admin/login') })}><LogOut size={18} aria-hidden />Sign out</button>
            </div>
        </>
    );
    return (
        <div className="min-h-screen md:flex">
            <a href="#main" className="bg-blue sr-only z-50 rounded-lg px-4 py-2 text-white focus:not-sr-only focus:fixed focus:top-2 focus:left-2">Skip to content</a>
            <aside className="bg-navy sticky top-0 hidden h-screen w-59 flex-none flex-col gap-4 overflow-y-auto px-3.5 py-4 text-white md:flex">{side}</aside>
            {menu && (
                <div className="fixed inset-0 z-40 md:hidden">
                    <button aria-label="Close menu" className="bg-ink/45 absolute inset-0" onClick={() => setMenu(false)} />
                    <aside className="bg-navy absolute inset-y-0 left-0 flex w-72 flex-col gap-4 overflow-y-auto px-3.5 py-4.5 text-white">
                        <button aria-label="Close menu" className="absolute top-3 right-3 flex size-11 items-center justify-center" onClick={() => setMenu(false)}><X size={20} /></button>
                        {side}
                    </aside>
                </div>
            )}
            <div className="min-w-0 flex-1 pb-20 md:pb-0">
                <header className="bg-navy sticky top-0 z-20 flex items-center gap-2 px-4 py-2 text-white md:hidden">
                    <button aria-label="Open menu" className="flex size-11 flex-none items-center justify-center" onClick={() => setMenu(true)}><Menu size={22} /></button>
                    <div className="min-w-0 truncate"><b>{appName}</b> <span className="opacity-80">Super admin</span></div>
                </header>
                <main id="main" className="mx-auto flex max-w-[1240px] flex-col gap-5 px-4 py-6 md:px-8 md:py-7">
                    {blocked && <Note tone="wait"><b>Turn on two-step sign-in first.</b> It is required for super admins.</Note>}
                    <Suspense fallback={null}><Outlet /></Suspense>
                </main>
            </div>
            {!blocked && (
                <nav aria-label="Main, short" className="border-line fixed inset-x-0 bottom-0 z-30 flex border-t bg-white md:hidden">
                    {PHONE.map(([label, Icon, to]) => <NavLink key={to} to={to} end={to === '/'} className={({ isActive }) => `flex min-h-15 flex-1 flex-col items-center justify-center gap-0.5 text-[13px] ${isActive ? 'text-blue font-bold' : 'font-medium'}`}><Icon size={20} aria-hidden />{label}</NavLink>)}
                </nav>
            )}
            <Feedback />
        </div>
    );
}
