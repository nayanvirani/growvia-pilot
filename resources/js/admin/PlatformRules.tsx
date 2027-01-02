import { useState } from 'react';
import { useGet, useSend } from '../lib/api';
import { ask } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day, many } from '../lib/format';
import { Area, Button, Card, Field, How, Line, Load, Mut, Out, Page, Pill, Row, Rows, Select } from '../lib/ui';

type Rule = { id: number; platform: string; name: string; text: string; source: string; checked_on: string; old: boolean };
type Data = { rules: Rule[]; platforms: Record<string, string>; today: string };

export function PlatformRules() {
    const q = useGet<Data>('/platform-rules');
    const [open, setOpen] = useState<number | 'new' | null>(null);
    return (
        <Page title="Rules of the platforms" back={['Providers', '/providers']} lead="What a platform allows sellers and apps to do. Workspaces see the rules of the platforms they use." actions={open !== 'new' && <Button kind="main" onClick={() => setOpen('new')}>Add a rule</Button>}>
            <How steps={['Read the rule on the page of the platform itself.', 'Write it down in one or two simple sentences, with the address and the day.', 'After 180 days it is marked as old. Read it again and change the day.']} />
            <Load q={q}>
                {(d) => (
                    <>
                        {open === 'new' && <Write d={d} close={() => setOpen(null)} />}
                        {!d.rules.length && open !== 'new' && <Card title="No rules yet"><p>Begin with the platforms your customers use most.</p></Card>}
                        {d.rules.some((r) => r.old) && <Card><Row><Pill tone="wait">Old</Pill>{many(d.rules.filter((r) => r.old).length, 'rule')} should be read again.</Row></Card>}
                        {d.rules.length > 0 && <Card title="All rules"><Rows>{d.rules.map((r) => (open === r.id ? <li key={r.id} className="py-3"><Write d={d} rule={r} close={() => setOpen(null)} /></li> : <Line key={r.id} title={r.name} text={<>{r.text} <Out to={r.source}>Read it there</Out>. Checked on {day(r.checked_on)}.</>}>{r.old && <Pill tone="wait">Old</Pill>}<Button label={`Change the rule of ${r.name}`} onClick={() => setOpen(r.id)}>Change</Button></Line>))}</Rows></Card>}
                    </>
                )}
            </Load>
        </Page>
    );
}

function Write({ d, rule, close }: { d: Data; rule?: Rule; close: () => void }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ platform: rule?.platform ?? Object.keys(d.platforms)[0], text: rule?.text ?? '', source: rule?.source ?? '', checked_on: d.today }, errors);
    const drop = async () => (await ask({ title: 'Delete this rule?', text: 'Workspaces do not see it any more.', action: 'Delete', danger: true })) !== null && send({ method: 'DELETE', path: `/platform-rules/${rule!.id}`, say: 'Deleted', then: close });
    return (
        <Card title={rule ? `Change: ${rule.name}` : 'New rule'}>
            <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ method: rule ? 'PUT' : 'POST', path: rule ? `/platform-rules/${rule.id}` : '/platform-rules', body: v, say: 'Saved', then: close }))}>
                <Select label="Platform" {...f.at('platform')} options={Object.entries(d.platforms)} />
                <Area label="The rule in simple words" {...f.at('text')} />
                <Field label="Where it stands" {...f.at('source')} placeholder="https://" />
                <Field label="You read it on" type="date" {...f.at('checked_on')} />
                <Row><Button submit kind="main" busy={busy}>Save</Button><Button onClick={close}>Cancel</Button>{rule && <Button kind="danger" onClick={() => void drop()}>Delete</Button>}</Row>
                <Mut small>This is information, not legal advice.</Mut>
            </form>
        </Card>
    );
}
