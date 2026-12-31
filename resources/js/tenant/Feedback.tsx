import { useNavigate } from 'react-router-dom';
import { useSend } from '../lib/api';
import { useForm } from '../lib/form';
import { Area, Button, Card, Check, Field, Note, Page, Row, Select } from '../lib/ui';
import { useMe } from './me';

const SCORES: [string, string][] = [['5', 'Very much'], ['4', 'Quite a lot'], ['3', 'A little'], ['2', 'Hardly'], ['1', 'Not at all']];

export function Feedback() {
    const { workspace } = useMe();
    const go = useNavigate();
    const { send, busy, errors } = useSend();
    const f = useForm({ score: '', hours_saved: '', would_pay: '', missing: '' }, errors);
    if (workspace.client) return <Page title="Give feedback" back={['Help', '/help']}><Note>Your agency manages this workspace. Tell them directly.</Note></Page>;
    return (
        <Page title="Give feedback" lead="Your honest answer helps most, also when it is bad." back={['Help', '/help']}>
            <Card>
                <form className="flex flex-col gap-5" onSubmit={f.submit((v) => send({ path: '/feedback', body: { score: Number(v.score) || null, hours_saved: v.hours_saved === '' ? null : Number(v.hours_saved), would_pay: v.would_pay || null, missing: v.missing || null }, say: 'Thank you. We read every answer.', then: () => go('/') }))}>
                    <fieldset className="flex flex-col gap-2.5">
                        <legend className="mb-2.5 font-bold">How much does the app help you?</legend>
                        {SCORES.map(([n, text]) => <Check key={n} radio name="score" label={text} value={f.values.score === n} onValue={() => f.setValues((v) => ({ ...v, score: n }))} />)}
                        {errors.score && !f.values.score && <Note tone="bad">Choose one answer.</Note>}
                    </fieldset>
                    <Field label="How many hours does it save you in a week?" type="number" min={0} max={168} hint="Your best guess. You can leave it empty" {...f.at('hours_saved')} />
                    <Select label="Is it worth its price to you?" options={[['', 'No answer'], ['yes', 'Yes'], ['unsure', 'I am not sure'], ['no', 'No']]} {...f.at('would_pay')} />
                    <Area label="What is missing, or what annoys you?" rows={4} {...f.at('missing')} />
                    <Row><Button submit kind="main" busy={busy}>Send</Button><Button to="/">Cancel</Button></Row>
                </form>
            </Card>
        </Page>
    );
}
