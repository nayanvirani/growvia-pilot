import { useNavigate } from 'react-router-dom';
import { useSend } from '../lib/api';
import { Pill, Tabs } from '../lib/ui';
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
    research: [['Questions', '/research'], ['Keywords', '/research/keywords'], ['Competitors', '/research/shops', 'watch'], ['Google check', '/research/google', 'pages']],
    analytics: [['Sales and reports', '/analytics'], ['Profit', '/analytics/profit', 'profit'], ['What if', '/analytics/what-if', 'profit'], ['Before and now', '/analytics/progress'], ['Your buyers', '/analytics/buyers']],
    campaigns: [['Campaigns', '/campaigns'], ['Ads', '/campaigns/ads', 'ads'], ['Try and learn', '/campaigns/tests']],
} satisfies Record<string, [string, string, string?][]>;

/** The pages of one area, with the open one marked. */
export function AreaTabs({ area, open }: { area: keyof typeof AREAS; open: string }) {
    const { has } = useMe();
    return <Tabs items={(AREAS[area] as [string, string, string?][]).filter(([, , part]) => !part || has(part)).map(([name, to]) => [name, to, to === open])} />;
}
