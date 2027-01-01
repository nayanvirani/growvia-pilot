import { createContext, use } from 'react';
import { chooseWorkspace, currentWorkspace } from '../lib/api';
import type { Me, Workspace } from './types';

export const MeContext = createContext<Me | null>(null);

export function useMe(): { user: Me['user']; tenants: Workspace[]; workspace: Workspace; can: (ability: string) => boolean; has: (feature: string) => boolean } {
    const me = use(MeContext)!;
    const workspace = me.tenants.find((t) => t.id === currentWorkspace()) ?? me.tenants[0];
    if (workspace && workspace.id !== currentWorkspace()) chooseWorkspace(workspace.id);
    return { ...me, workspace, has: (feature) => !!workspace?.features.includes(feature), can: (ability) => workspace?.abilities.includes('*') || workspace?.abilities.includes(ability) };
}
