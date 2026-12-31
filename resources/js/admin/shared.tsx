import { createContext, use, useState } from 'react';
import { useGet, useSend } from '../lib/api';
import type { Tone } from '../lib/ui';

export type Me = { id: number; name: string; email: string; two_factor: boolean; two_factor_required: boolean };
export const MeContext = createContext<Me | null>(null);
export const useMe = () => use(MeContext)!;

export const STATUS: Record<string, [string, Tone]> = { trialing: ['Trial', 'info'], active: ['Active', 'ok'], past_due: ['Payment overdue', 'wait'], expired: ['Read-only', 'bad'], suspended: ['Suspended', 'bad'] };
export const METHODS: [string, string][] = [['upi', 'UPI'], ['bank_transfer', 'Bank transfer'], ['cash', 'Cash'], ['cheque', 'Cheque'], ['card', 'Card'], ['other', 'Other'], ['complimentary', 'Complimentary (free)']];
export const method = (key: string) => METHODS.find(([k]) => k === key)?.[1] ?? key;

type Secret = { set: boolean };
export type Values = Record<string, any>;
export type SettingsData = { values: Record<string, Values>; address: string; search_ready: boolean; status: Record<string, { configured: boolean; enabled: boolean }> };
export const useSettings = () => useGet<SettingsData>('/settings');

const short = (key: string) => key.replace(/^growvia\./, '');

/** The form behind one group of settings. Secrets are only sent when a new one was typed. */
export function useGroup(group: string, start: Values) {
    const { send, busy, errors } = useSend<SettingsData>();
    const isSecret = (v: unknown): v is Secret => typeof v === 'object' && v !== null && 'set' in v;
    const [typed, setTyped] = useState<Values>({});
    const find = (name: string) => Object.keys(start).find((k) => short(k) === name || k === name)!;
    return {
        busy, errors, changed: Object.keys(typed).length > 0,
        value: (name: string) => { const k = find(name); return k in typed ? typed[k] : isSecret(start[k]) ? '' : start[k]; },
        set: (name: string, v: any) => setTyped((t) => ({ ...t, [find(name)]: v })),
        /** Props for an input. */
        at: (name: string) => {
            const k = find(name);
            const secret = isSecret(start[k]);
            return { value: k in typed ? typed[k] : secret ? '' : (start[k] ?? ''), onValue: (v: any) => setTyped((t) => ({ ...t, [k]: v })), error: errors[k], ...(secret ? { type: 'password', autoComplete: 'off', placeholder: (start[k] as Secret).set ? 'Saved. Type to replace it' : '' } : {}) };
        },
        save: (then?: () => void, extra: Values = {}) => send({ method: 'PUT', path: `/settings/${group}`, body: { values: { ...typed, ...Object.fromEntries(Object.entries(extra).map(([k, v]) => [find(k), v])) } }, say: 'Saved', then: () => { setTyped({}); then?.(); } }),
    };
}
export type Group = ReturnType<typeof useGroup>;
