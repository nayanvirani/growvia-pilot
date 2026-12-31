import { useNavigate } from 'react-router-dom';
import { useSend } from '../lib/api';
import { Pill } from '../lib/ui';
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
