import { lazy, Suspense } from 'react';
import { Navigate, Route, Routes, useLocation } from 'react-router-dom';
import { ApiError, queries, useGet } from '../lib/api';
import { Front, SignIn } from '../lib/front';
import { Button } from '../lib/ui';
import { Frame } from './Frame';
import { MeContext, type Me } from './shared';

const page = <K extends string>(load: () => Promise<Record<K, () => React.ReactNode>>, name: K) => lazy(() => load().then((m) => ({ default: m[name] })));
const platform = () => import('./Platform');
const customers = () => import('./Customers');
const pool = () => import('./Pool');
const guides = () => import('./Guides');
const business = () => import('./Business');
const requests = () => import('./Requests');
const errors = () => import('./Errors');
const site = () => import('./Site');
const announcements = () => import('./Announcements');

const Receipt = page(customers, 'Receipt');
const PAGES = [
    ['/', page(platform, 'Overview')], ['/plans', page(platform, 'Plans')], ['/settings', page(platform, 'General')], ['/settings/billing', page(platform, 'Billing')], ['/people', page(platform, 'Users')], ['/people/admins', page(platform, 'Admins')], ['/people/activity', page(platform, 'Activity')], ['/account', page(platform, 'Account')], ['/server', page(platform, 'Server')],
    ['/requests', page(requests, 'Requests')], ['/requests/announcements', page(announcements, 'Announcements')], ['/business', page(business, 'Business')], ['/costs', page(() => import('./Costs'), 'Costs')], ['/features', page(() => import('./Costs'), 'Features')], ['/settings/privacy', page(platform, 'Privacy')], ['/settings/backups', page(platform, 'Backups')], ['/business/health', page(business, 'Health')], ['/business/texts', page(() => import('./Texts'), 'Texts')], ['/business/feedback', page(() => import('./Feedback'), 'Feedback')], ['/business/errors', page(errors, 'Errors')], ['/business/jobs', page(errors, 'Jobs')], ['/settings/site', page(site, 'StartPage')], ['/settings/legal', page(site, 'Terms')], ['/settings/legal/:kind', page(site, 'Terms')], ['/workspaces/:id/credits', page(customers, 'Credits')],
    ['/workspaces', page(customers, 'Workspaces')], ['/workspaces/:id', page(customers, 'Workspace')], ['/workspaces/:id/payment', page(customers, 'Pay')], ['/payments', page(customers, 'Payments')],
    ['/providers/ai', page(pool, 'AiPool')], ['/providers/ai/:id', page(pool, 'AiProvider')], ['/providers/image', page(pool, 'ImagePool')], ['/providers/image/:id', page(pool, 'ImageProvider')], ['/providers/video', page(pool, 'VideoPool')], ['/providers/video/:id', page(pool, 'VideoProvider')], ['/providers/mail', page(pool, 'MailPool')], ['/providers/mail/:id', page(pool, 'MailProvider')],
    ['/providers', page(guides, 'Providers')], ['/providers/agent', page(guides, 'AgentSettings')], ['/providers/access', page(guides, 'Access')], ['/providers/rules', page(() => import('./PlatformRules'), 'PlatformRules')], ['/providers/:name', page(guides, 'Setup')],
] as const;

export default function App() {
    const { pathname } = useLocation();
    const q = useGet<Me>('/me');
    // Only the first time. Later reloads must keep what is on screen: the code form after the password would be lost.
    if (q.isPending && !q.errorUpdateCount) return null;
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
