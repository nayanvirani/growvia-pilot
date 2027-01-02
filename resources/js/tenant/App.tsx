import { lazy, Suspense } from 'react';
import { Stopped } from './Guard';
import { Navigate, Route, Routes, useLocation } from 'react-router-dom';
import { ApiError, useGet } from '../lib/api';
import { Front } from '../lib/front';
import { Button } from '../lib/ui';
import { Account, Verify } from './Account';
import { Frame } from './Frame';
import { MeContext, useMe } from './me';
import { NotForYou } from './NotForYou';
import { AgreeAgain, Legal, Welcome } from './Public';
import type { Me } from './types';

/* Each area is its own file, loaded when it is first opened. */
const page = <K extends string>(load: () => Promise<Record<K, () => React.ReactNode>>, name: K) => lazy(() => load().then((m) => ({ default: m[name] })));
/* Pages that only some roles can use. The server checks the same abilities again. */
const only = (need: string, Page: React.ComponentType) => function Only() {
    return useMe().can(need) ? <Page /> : <NotForYou need={need} />;
};
const start = () => import('./Start');
const agent = () => import('./Agent');
const growth = () => import('./Growth');
const team = () => import('./Team');
const home = () => import('./Home');
const problems = () => import('./Problems');
const documents = () => import('./Documents');
const outlook = () => import('./Outlook');
const tries = () => import('./Try');
const fresh = () => import('./NewProducts');
const launches = () => import('./Launches');
const products = () => import('./Products');
const research = () => import('./Research');
const leads = () => import('./Leads');
const stages = () => import('./Stages');
const money = () => import('./Money');
const market = () => import('./Market');
const help = () => import('./Help');
const studio = () => import('./Studio');
const automations = () => import('./Automations');
const catalogue = () => import('./Catalogue');
const markets = () => import('./Markets');
const connect = () => import('./Connect');
const settings = () => import('./Settings');
const clients = () => import('./Clients');
const receipt = () => import('./Receipt');
const social = () => import('./Social');
const enquiries = () => import('./Enquiries');
const customers = () => import('./Customers');
const sell = () => import('./Sell');

const FULL = [
    ['/settings/plan/receipt/:kind/:id', only('workspace.manage', page(receipt, 'Receipt'))],
    ['/start', page(start, 'Shop')], ['/start/building/:id', page(start, 'Building')], ['/start/result/:id', page(start, 'Result')], ['/start/accounts', page(start, 'Accounts')], ['/start/team', page(start, 'Team')],
] as const;
const FRAMED = [
    ['/', page(home, 'Home')], ['/week', page(growth, 'Week')], ['/week/month', page(growth, 'Month')], ['/ask', page(growth, 'AskShop')], ['/tasks', page(home, 'Tasks')], ['/analytics', page(home, 'Analytics')], ['/analytics/profit', page(money, 'Profit')], ['/analytics/channels', page(money, 'ByChannel')], ['/what-if', page(tries, 'WhatIf')], ['/what-if/saved', page(tries, 'SavedTries')], ['/what-if/model', page(tries, 'ShopModel')], ['/what-if/own', page(money, 'OwnFigures')], ['/analytics/what-if', () => <Navigate to="/what-if" replace />], ['/campaigns/budget', page(tries, 'Budget')], ['/goals', page(tries, 'Goals')], ['/goals/:id', page(tries, 'GoalPage')], ['/research/search', page(() => import('./SearchWords'), 'SearchWords')], ['/campaigns/page-tests', page(() => import('./PageTests'), 'PageTests')], ['/campaigns/page-tests/new', only('content.write', page(() => import('./PageTests'), 'NewPageTest'))], ['/campaigns/page-tests/:id', page(() => import('./PageTests'), 'PageTest')], ['/campaigns/ads', page(money, 'Ads')], ['/products/pages', page(money, 'ProductPages')], ['/products/pages/:id', page(money, 'ProductPage')], ['/analytics/progress', page(() => import('./Progress'), 'Progress')], ['/analytics/buyers', page(() => import('./Buyers'), 'Buyers')], ['/approvals', page(home, 'Approvals')],
    ['/problems', page(problems, 'Problems')], ['/problems/why', page(problems, 'WhySales')], ['/forecast', page(outlook, 'Forecast')], ['/forecast/products', page(outlook, 'ForecastProducts')], ['/forecast/exact', page(outlook, 'Exact')], ['/chances', page(outlook, 'Chances')], ['/risks', page(outlook, 'Risks')], ['/decisions', page(outlook, 'Decisions')], ['/decisions/new', page(outlook, 'Decide')],
    ['/money', only('workspace.manage', page(() => import('./Cash'), 'Cash'))], ['/new-products', page(fresh, 'NewProducts')], ['/new-products/gaps', page(fresh, 'Gaps')], ['/new-products/suppliers', only('content.write', page(() => import('./Suppliers'), 'Suppliers'))], ['/new-products/countries', only('content.write', page(() => import('./Countries'), 'Countries'))], ['/new-products/launches', only('content.write', page(launches, 'Launches'))], ['/new-products/launches/new', only('content.write', page(launches, 'NewLaunch'))], ['/new-products/launches/:id', only('content.write', page(launches, 'LaunchPage'))], ['/documents', only('content.write', page(documents, 'Documents'))], ['/documents/:id', only('content.write', page(documents, 'DocumentPage'))],
    ['/agent', page(agent, 'Agent')], ['/agent/rules', page(agent, 'Rules')], ['/agent/stopped', Stopped], ['/agent/team', page(team, 'Team')], ['/agent/knowledge', page(team, 'Knowledge')], ['/agent/meetings', only('content.write', page(() => import('./Meetings'), 'Meetings'))], ['/agent/plan/:id', page(agent, 'Plan')],
    ['/products/catalogue', page(catalogue, 'Catalogue')], ['/products/match', page(catalogue, 'Match')], ['/products/change', only('content.write', page(catalogue, 'ChangeMany'))],
    ['/products', page(products, 'Products')], ['/products/restock', page(products, 'Restock')], ['/products/prices', page(() => import('./Prices'), 'Prices')], ['/products/new', only('stores.manage', page(products, 'New'))], ['/products/still', page(products, 'Still')], ['/products/:id', page(products, 'Product')], ['/products/:id/connected', only('content.write', page(() => import('./Connected'), 'Connected'))],
    ['/research', page(research, 'Research')], ['/research/keywords', page(() => import('./Keywords'), 'Keywords')], ['/research/shops', page(market, 'Competitors')], ['/research/google', page(market, 'GoogleCheck')], ['/research/new', only('content.write', page(research, 'Ask'))], ['/research/:id', page(research, 'Findings')],
    ['/leads/enquiries', page(enquiries, 'Enquiries')], ['/leads/enquiries/new', only('content.write', page(enquiries, 'NewEnquiry'))], ['/leads/enquiries/sources', only('stores.manage', page(enquiries, 'Sources'))], ['/leads/enquiries/:id', page(enquiries, 'Enquiry')],
    ['/leads', page(leads, 'Leads')], ['/leads/ideal', page(leads, 'Ideal')], ['/leads/find', only('content.write', page(leads, 'Find'))], ['/leads/stages', page(stages, 'Stages')], ['/leads/score', page(stages, 'Weights')], ['/leads/results', page(leads, 'Results')], ['/leads/:id', page(leads, 'Lead')],
    ['/studio/files', page(() => import('./Files'), 'FileList')],
    ['/studio', page(studio, 'Studio')], ['/studio/brand/check', page(() => import('./BrandCheck'), 'BrandCheck')], ['/campaigns/ads/tired', page(() => import('./AdCheck'), 'TiredAds')], ['/campaigns/ads/which', page(() => import('./AdCheck'), 'WhichAd')], ['/studio/calendar', page(studio, 'Calendar')], ['/studio/brand', page(studio, 'Brand')], ['/studio/words', page(studio, 'Words')], ['/studio/new', only('content.write', page(studio, 'Create'))], ['/studio/:id', page(studio, 'Editor')],
    ['/customers', only('content.write', page(customers, 'Customers'))], ['/customers/arrive', only('content.write', page(() => import('./Arrive'), 'Arrive'))], ['/customers/returning', only('content.write', page(() => import('./Returning'), 'Returning'))], ['/customers/automatic', only('content.write', page(() => import('./Returning'), 'AutoMails'))], ['/settings/clients', only('workspace.manage', page(clients, 'Clients'))],
    ['/research/visible', page(sell, 'Visible')], ['/analytics/stock', page(sell, 'StockReturns')], ['/analytics/sending', page(() => import('./Sending'), 'Sending')], ['/campaigns/reviews', page(sell, 'Reviews')], ['/campaigns/inbox', page(social, 'SocialInbox')], ['/campaigns/posts', page(social, 'SocialPosts')],
    ['/campaigns/ads/new', only('content.write', page(() => import('./NewAd'), 'NewAd'))],
    ['/campaigns/offers', page(sell, 'Offers')], ['/campaigns/offers/new', only('content.write', page(sell, 'NewOffer'))], ['/campaigns/offers/:id', page(sell, 'Offer')],
    ['/campaigns', page(studio, 'Campaigns')], ['/campaigns/tests', page(() => import('./Tests'), 'Tests')], ['/campaigns/:id', page(studio, 'Campaign')],
    ['/automations', page(automations, 'Automations')], ['/automations/runs', page(automations, 'Runs')], ['/automations/:id', page(automations, 'Builder')],
    ['/help', page(help, 'Help')], ['/help/ask', page(help, 'Ask')], ['/help/feedback', page(() => import('./Feedback'), 'Feedback')],
    ['/connect/allowed', page(markets, 'Allowed')], ['/connect/uploads', page(markets, 'Uploads')], ['/connect/report/:platform', only('stores.manage', page(markets, 'Report'))],
    ['/connect', page(connect, 'Integrations')], ['/connect/:provider', page(connect, 'Connect')],
    ['/settings', page(settings, 'Workspace')], ['/settings/team', page(settings, 'Team')], ['/settings/plan', page(settings, 'Plan')], ['/settings/sign-in', page(settings, 'SignInSettings')], ['/settings/phone', page(() => import('./Phone'), 'Phone')], ['/approvals/one', only('approvals.review', page(home, 'OneByOne'))], ['/settings/activity', only('audit.view', page(settings, 'Activity'))],
] as const;

export default function App() {
    const { pathname, search } = useLocation();
    const open = /^\/(login|register|forgot-password|reset-password|invite)(\/|$)/.test(pathname);
    const q = useGet<Me>('/me');
    if (/^\/(terms|privacy)\/?$/.test(pathname)) return <Legal kind={pathname.split('/')[1]} />;
    // Only the first time. Later reloads must keep what is on screen: the code form after the password would be lost.
    if (q.isPending && !q.errorUpdateCount) return null;
    const signedIn = !!q.data && !q.error;
    if (!signedIn && !open) {
        if (q.error instanceof ApiError && q.error.status !== 401) return <Front title="This did not load" lead={q.error.message}><Button onClick={() => void q.refetch()}>Try again</Button></Front>;
        if (pathname === '/') return <Welcome />;
        return <Navigate to={`/login${pathname === '/' ? '' : `?next=${encodeURIComponent(pathname + search)}`}`} replace />;
    }
    if (!signedIn || pathname.startsWith('/invite')) return <Account signedIn={signedIn} email={q.data?.user.email} />;
    if (open) return <Navigate to={safe(new URLSearchParams(search).get('next'))} replace />;
    if (!q.data!.user.verified) return <Verify email={q.data!.user.email} name={q.data!.user.name} />;
    if (Object.keys(q.data!.agree).length) return <AgreeAgain versions={q.data!.agree} />;
    return (
        <MeContext value={q.data!}>
            <Suspense fallback={null}>
                <Routes>
                    {FULL.map(([path, Page]) => <Route key={path} path={path} element={<Page />} />)}
                    <Route element={<Frame />}>
                        {FRAMED.map(([path, Page]) => <Route key={path} path={path} element={<Page />} />)}
                        <Route path="*" element={<Navigate to="/" replace />} />
                    </Route>
                </Routes>
            </Suspense>
        </MeContext>
    );
}

/** Only paths inside this app, never another website. */
const safe = (next: string | null) => (next && /^\/(?![/\\])/.test(next) ? next : '/');
