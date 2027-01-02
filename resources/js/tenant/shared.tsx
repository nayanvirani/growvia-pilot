import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { Button, Field, Line, Load, Mut, Pill, Rows, Tabs, type Paged } from '../lib/ui';
import { useMe } from './me';
import { scoreTone, STATUS } from './types';

export const Status = ({ of }: { of: string }) => { const [text, tone] = STATUS[of] ?? [of, 'off' as const]; return <Pill tone={tone}>{text}</Pill>; };
export const Score = ({ n }: { n: number }) => <Pill tone={scoreTone(n)}>{n}</Pill>;

/** Hands a goal to the AI agent and opens the plan it makes. */
export function useGoal() {
    const go = useNavigate();
    const { can } = useMe();
    const { send, busy } = useSend<{ id: number }>();
    return { can: can('content.write'), busy, ask: (goal: string) => send({ path: '/agent/plan', body: { goal }, then: (run) => go(`/agent/plan/${run.id}`) }) };
}

/** Name, address, and the switch of a super admin that hides it. */
const AREAS = {
    products: [['All listings', '/products'], ['One catalogue', '/products/catalogue', 'catalogue'], ['Match products', '/products/match', 'catalogue'], ['Change many', '/products/change', 'catalogue']],
    connect: [['Connections', '/connect'], ['What each one allows', '/connect/allowed'], ['Reports you uploaded', '/connect/uploads', 'markets']],
    research: [['Questions', '/research'], ['Keywords', '/research/keywords'], ['Google search', '/research/search', 'search'], ['Competitors', '/research/shops', 'watch'], ['Google check', '/research/google', 'pages'], ['On marketplaces', '/research/visible', 'visibility']],
    analytics: [['Sales and reports', '/analytics'], ['Profit', '/analytics/profit', 'profit'], ['By channel', '/analytics/channels', 'profit'], ['What if', '/analytics/what-if', 'profit'], ['Stock and returns', '/analytics/stock', 'stockreturns'], ['Sending and cancellations', '/analytics/sending', 'stockreturns'], ['Before and now', '/analytics/progress'], ['Your buyers', '/analytics/buyers']],
    customers: [['All customers', '/customers'], ['Who comes back', '/customers/returning', 'returning'], ['Do e-mails arrive?', '/customers/arrive', 'returning'], ['Automatic e-mails', '/customers/automatic', 'automails']],
    campaigns: [['Campaigns', '/campaigns'], ['Ads', '/campaigns/ads', 'ads'], ['Comments and messages', '/campaigns/inbox', 'social'], ['How posts did', '/campaigns/posts', 'social'], ['Try and learn', '/campaigns/tests'], ['Page tests', '/campaigns/page-tests', 'splits'], ['Reviews', '/campaigns/reviews', 'reviews'], ['Offers', '/campaigns/offers', 'promotions']],
} satisfies Record<string, [string, string, string?][]>;

/** The pages of one area, with the open one marked. */
export function AreaTabs({ area, open }: { area: keyof typeof AREAS; open: string }) {
    const { has } = useMe();
    return <Tabs items={(AREAS[area] as [string, string, string?][]).filter(([, , part]) => !part || has(part)).map(([name, to]) => [name, to, to === open])} />;
}

/** Finds one product by its name or SKU. */
export function PickProduct({ pick, busy, action = 'Start' }: { pick: (p: { id: number; title: string }) => void; busy: boolean; action?: string }) {
    const [words, setWords] = useState('');
    const q = useGet<{ page: Paged<{ id: number; title: string; sku: string | null; store: { name: string } | null }> }>(`/products${search({ search: words.trim() })}`);
    return (
        // Enter only searches here. It must not send the form around it.
        <div className="flex flex-col gap-3" onKeyDown={(e) => { if (e.key === 'Enter' && e.target instanceof HTMLInputElement) e.preventDefault(); }}>
            <Field label="Which product?" value={words} onValue={setWords} placeholder="Search by name or SKU" />
            <Load q={q}>{(d) => (d.page.data.length ? <Rows>{d.page.data.slice(0, 6).map((p) => <Line key={p.id} title={p.title} text={[p.store?.name, p.sku].filter(Boolean).join(', ')}><Button disabled={busy} onClick={() => pick({ id: p.id, title: p.title })} label={`${action} ${p.title}`}>{action}</Button></Line>)}</Rows> : <Mut>No product has this name.</Mut>)}</Load>
        </div>
    );
}
