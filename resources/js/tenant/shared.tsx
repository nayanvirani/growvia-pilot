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

/** The pages of the Research Lab. A super admin can switch two of them off. */
export function ResearchTabs({ open }: { open: string }) {
    const { has } = useMe();
    const items: [string, string, string?][] = [['Questions', '/research'], ['Keywords', '/research/keywords'], ['Competitors', '/research/shops', 'watch'], ['Google check', '/research/google', 'pages']];
    return <Tabs items={items.filter(([, , part]) => !part || has(part)).map(([name, to]) => [name, to, to === open])} />;
}

/** The pages under Analytics, with the open one marked. */
export const ANALYTICS = (open: number): [string, string, boolean][] => [['Sales and reports', '/analytics', open === 0], ['Before and now', '/analytics/progress', open === 1], ['Your buyers', '/analytics/buyers', open === 2]];
