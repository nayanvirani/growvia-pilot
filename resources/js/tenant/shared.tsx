import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { Button, Card, Field, Line, Load, Mut, Pill, Row, Rows, Tabs, type Paged } from '../lib/ui';
import { useMe } from './me';
import { scoreTone, STATUS } from './types';

export const Status = ({ of }: { of: string }) => { const [text, tone] = STATUS[of] ?? [of, 'off' as const]; return <Pill tone={tone}>{text}</Pill>; };
export const Score = ({ n }: { n: number }) => <Pill tone={scoreTone(n)}>{n}</Pill>;

export const TagList = ({ tags }: { tags: string[] | null }) => (tags?.length ? <span className="mt-1 flex flex-wrap gap-1.5">{tags.map((t) => <Pill key={t} tone="off">{t}</Pill>)}</span> : null);

/** Tags of a company or a product. They are saved one by one. */
export function TagCard({ tags, path, edit }: { tags: string[] | null; path: string; edit: boolean }) {
    const [word, setWord] = useState('');
    const { send, busy, errors } = useSend();
    const list = tags ?? [];
    const save = (next: string[]) => send({ method: 'PUT', path, body: { tags: next }, say: 'Saved', then: () => setWord('') });
    return (
        <Card title="Tags">
            {list.length ? (edit ? <Row>{list.map((t) => <Button key={t} disabled={busy} label={`Remove the tag ${t}`} onClick={() => save(list.filter((x) => x !== t))}>{t} ×</Button>)}</Row> : <TagList tags={list} />) : <Mut>None yet. A tag is a word of your own, for example “Trade fair”. Only your team sees it.</Mut>}
            {edit && <form className="flex flex-col gap-3.5" onSubmit={(e) => { e.preventDefault(); if (word.trim()) save([...list, word.trim()]); }}><Field label="New tag" value={word} onValue={setWord} maxLength={40} error={errors.tags ?? errors[`tags.${list.length}`]} /><Row><Button submit busy={busy}>Add the tag</Button></Row></form>}
        </Card>
    );
}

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
    analytics: [['Sales and reports', '/analytics'], ['Profit', '/analytics/profit', 'profit'], ['By channel', '/analytics/channels', 'profit'], ['What if', '/what-if', 'profit'], ['Stock and returns', '/analytics/stock', 'stockreturns'], ['Sending and cancellations', '/analytics/sending', 'stockreturns'], ['Before and now', '/analytics/progress'], ['Your buyers', '/analytics/buyers']],
    customers: [['All customers', '/customers'], ['Who comes back', '/customers/returning', 'returning'], ['Do e-mails arrive?', '/customers/arrive', 'returning'], ['Automatic e-mails', '/customers/automatic', 'automails']],
    campaigns: [['Campaigns', '/campaigns'], ['Ads', '/campaigns/ads', 'ads'], ['Share out the budget', '/campaigns/budget', 'share'], ['Comments and messages', '/campaigns/inbox', 'social'], ['How posts did', '/campaigns/posts', 'social'], ['Try and learn', '/campaigns/tests'], ['Page tests', '/campaigns/page-tests', 'splits'], ['Reviews', '/campaigns/reviews', 'reviews'], ['Offers', '/campaigns/offers', 'promotions']],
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
