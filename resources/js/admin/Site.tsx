import { useState } from 'react';
import { useParams } from 'react-router-dom';
import { useGet, useSend } from '../lib/api';
import { day, number } from '../lib/format';
import { LEGAL, LegalText } from '../lib/legal';
import { Area, Button, Card, Check, Field, How, Load, More, Mut, Note, Out, Page, Row, Select, Tabs } from '../lib/ui';
import { OUTLINE } from './outline';
import { TABS } from './Platform';
import { useGroup, useSettings, type Values } from './shared';

export const StartPage = () => <Load q={useSettings()}>{(d) => <StartForm values={d.values.site} address={d.address} />}</Load>;
function StartForm({ values, address }: { values: Values; address: string }) {
    const g = useGroup('site', values);
    return (
        <Page title="Settings" lead="What visitors see at your main address before they sign in." actions={<Out to={`${address}/`}>Open the start page</Out>}>
            <Tabs items={TABS} />
            <form className="flex flex-col gap-5" onSubmit={(e) => { e.preventDefault(); g.save(); }}>
                <Card>
                    <Check label="Show the start page" hint="When off, visitors go straight to the sign-in page" value={g.value('site.enabled')} onValue={(v) => g.set('site.enabled', v)} />
                    <Field label="Headline" {...g.at('site.headline')} hint="Also used by search engines" required />
                    <Area label="Introduction" {...g.at('site.intro')} rows={3} />
                    <Button submit kind="main" busy={g.busy}>Save</Button>
                </Card>
            </form>
            <Note>Plans and prices come from <b>Plans</b>. Only plans on sale are shown. You see the start page yourself only when you are signed out of your workspace.</Note>
        </Page>
    );
}

type Version = { id: number; ask_again: boolean; published_at: string; admin: { name: string } | null };
type Text = { id: number; body: string; agreed: number; versions: Version[] } | null;
type Data = { people: number; terms: Text; privacy: Text };

export function Terms() {
    const kind = useParams().kind === 'privacy' ? 'privacy' : 'terms';
    const q = useGet<Data>('/legal');
    return (
        <Page title="Settings" lead="People agree to these texts when they sign up.">
            <Tabs items={TABS.map(([a, b]) => (b === '/settings/legal' ? [a, b, true] : [a, b]))} />
            <How steps={['Start with the outline and fill in every place marked **[Write here]**.', 'Let a lawyer check the text. The outline is not legal advice.', 'Press **Publish**. Everybody who has an account is asked to agree once.', 'For later changes, choose if people have to agree again.']} />
            <Tabs label="Legal texts" items={[['Terms of service', '/settings/legal', kind === 'terms'], ['Privacy policy', '/settings/legal/privacy', kind === 'privacy']]} />
            <Load q={q}>{(d) => <Editor key={`${kind}${d[kind]?.id ?? ''}`} kind={kind} now={d[kind]} people={d.people} />}</Load>
        </Page>
    );
}

function Editor({ kind, now, people }: { kind: 'terms' | 'privacy'; now: Text; people: number }) {
    const { send, busy, errors } = useSend();
    const [body, setBody] = useState(now?.body ?? '');
    const [again, setAgain] = useState(true);
    return (
        <>
            {now ? <Note tone="ok">Published on {day(now.versions[0].published_at)}. {number(now.agreed)} of {number(people)} people agreed to this version. <a className="link" href={`/${kind}`} target="_blank" rel="noreferrer">Open the page</a></Note> : <Note tone="wait">Not published yet. Nobody is asked to agree.</Note>}
            <form onSubmit={(e) => { e.preventDefault(); send({ path: `/legal/${kind}`, body: { body, ask_again: again }, say: 'Published' }); }}>
                <Card title={LEGAL[kind]} action={!body && <Button onClick={() => setBody(OUTLINE[kind])}>Start with the outline</Button>}>
                    <Area label="Text" rows={20} value={body} onValue={setBody} error={errors.body} hint="Start a line with # for a heading and with - for a list." required />
                    {now && <Check label="People have to agree again" hint="Turn it off only for small corrections, such as spelling" value={again} onValue={setAgain} />}
                    <Row><Button submit kind="main" busy={busy}>Publish</Button></Row>
                </Card>
            </form>
            {body && <More title="How it will look"><LegalText text={body} /></More>}
            {now && now.versions.length > 1 && <Earlier versions={now.versions} />}
        </>
    );
}

function Earlier({ versions }: { versions: Version[] }) {
    const [id, setId] = useState(String(versions[1].id));
    const q = useGet<{ body: string }>(`/legal/${id}`);
    return (
        <More title={`Earlier versions (${versions.length - 1})`}>
            <Select label="Version" value={id} onValue={setId} options={versions.slice(1).map((v) => [v.id, `${day(v.published_at)}${v.admin ? `, ${v.admin.name}` : ''}${v.ask_again ? '' : ', small correction'}`])} />
            <Load q={q}>{(d) => <LegalText text={d.body} />}</Load>
            <Mut small>Published texts are kept, so it stays clear what people agreed to.</Mut>
        </More>
    );
}
