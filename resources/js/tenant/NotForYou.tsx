import { Button, Card, Page, Row } from '../lib/ui';
import { useMe } from './me';
import { ROLES } from './types';

/** Shown instead of a page that a person cannot use, for example after opening a link from a colleague. */
export function NotForYou({ need }: { need: string }) {
    const { workspace } = useMe();
    const who = ['content.write', 'workflows.manage'].includes(need) ? 'owners, admins and marketers' : 'owners and admins';
    return (
        <Page title="Your role cannot use this page">
            <Card>
                <p>This page is for {who}. Your role in {workspace.name} is <b>{ROLES[workspace.role] ?? workspace.role}</b>.</p>
                <p>If you need it, ask an owner or admin to change your role.</p>
                <Row><Button kind="main" to="/">Go to the start page</Button><Button to="/settings/team">See who to ask</Button></Row>
            </Card>
        </Page>
    );
}
