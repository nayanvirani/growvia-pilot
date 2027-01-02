import { useEffect, useState } from 'react';
import { api, useGet, useSend } from '../lib/api';
import { when } from '../lib/format';
import { Bullets, Button, Card, Check, How, Line, Load, Mut, Note, Row, Rows, Split } from '../lib/ui';
import { SettingsFrame } from './Settings';

type Device = { id: number; name: string; hash: string; kinds: string[]; quiet: boolean; sent_at: string | null };
type Data = { key: string; kinds: Record<string, string>; devices: Device[] };
const APPLE = /iPhone|iPad/.test(navigator.userAgent);
const installed = () => matchMedia('(display-mode: standalone)').matches;
const can = () => isSecureContext && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
const bytes = (key: string) => Uint8Array.from(atob(key.replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0));
const sha = async (text: string) => [...new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(text)))].map((x) => x.toString(16).padStart(2, '0')).join('');
const current = async () => (can() ? ((await (await navigator.serviceWorker.getRegistration('/'))?.pushManager.getSubscription()) ?? null) : null);

/** Called before signing out, so a shared computer shows nothing of the person before. */
export async function silence() {
    try {
        const s = await current();
        if (!s) return;
        const hash = await sha(s.endpoint);
        const d = await api<Data>('GET', '/phone');
        const mine = d.devices.find((x) => x.hash === hash);
        if (mine) await api('DELETE', `/phone/${mine.id}`);
        await s.unsubscribe();
    } catch { /* Signing out must always work. */ }
}

export function Phone() {
    const q = useGet<Data>('/phone');
    const [here, setHere] = useState<string | null>(null);
    useEffect(() => { void current().then(async (s) => setHere(s ? await sha(s.endpoint) : '')); }, []);
    return (
        <SettingsFrame lead="Keep this app on your phone and choose which messages you get.">
            <How steps={['Put the app on your home screen.', 'Press **Get messages here** and allow it when your phone asks.', 'Press **Send a test** to see that it works.']} />
            <Load q={q}>
                {(d) => (
                    <Split side={<><Install /><Card title="What others can see"><p>Messages pass the service of your browser maker, such as Google or Apple. They only learn that something is new. The words come from this app, and only while you are signed in.</p></Card></>}>
                        {here !== null && <Here key={here + d.devices.length} d={d} mine={d.devices.find((x) => x.hash === here)} hash={here} changed={setHere} />}
                        <Others d={d} here={here ?? ''} />
                    </Split>
                )}
            </Load>
        </SettingsFrame>
    );
}

function Here({ d, mine, hash, changed }: { d: Data; mine?: Device; hash: string; changed: (h: string) => void }) {
    const { send, busy } = useSend<unknown>();
    const [kinds, setKinds] = useState(mine?.kinds ?? ['morning', 'problems', 'approvals']);
    const [quiet, setQuiet] = useState(mine?.quiet ?? true);
    const [problem, setProblem] = useState('');
    const [asking, setAsking] = useState(false);
    if (!can()) return (
        <Card title="Messages here">
            <Note tone="wait">{!isSecureContext ? 'Messages need a safe address that starts with https://. They work once the app is online.' : APPLE && !installed() ? 'On an iPhone or iPad, put the app on your home screen first and open it there.' : 'This browser cannot show messages. Try Chrome, Edge, Firefox or Safari.'}</Note>
        </Card>
    );
    const save = async () => {
        setProblem(''); setAsking(true);
        try {
            if ((await Notification.requestPermission()) !== 'granted') return setProblem('Your browser does not allow messages from this app. Open the settings of this page in your browser, allow notifications and try again.');
            await navigator.serviceWorker.register('/sw.js', { scope: '/' });
            const ready = await navigator.serviceWorker.ready;
            const s = (await ready.pushManager.getSubscription()) ?? (await ready.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: bytes(d.key) }));
            const h = await sha(s.endpoint);
            send({ path: '/phone', body: { endpoint: s.endpoint, kinds, quiet }, say: 'Saved', then: () => changed(h) });
        } catch {
            setProblem('The message service of your browser did not answer. Try again later.');
        } finally {
            setAsking(false);
        }
    };
    const off = async () => { const s = await current(); await s?.unsubscribe(); send({ method: 'DELETE', path: `/phone/${mine!.id}`, say: 'No more messages here', then: () => changed('') }); };
    return (
        <Card title={mine ? 'Messages you get here' : 'Get messages on this device'}>
            {Object.entries(d.kinds).map(([k, name]) => <Check key={k} label={name} value={kinds.includes(k)} onValue={(v) => setKinds(v ? [...kinds, k] : kinds.filter((x) => x !== k))} />)}
            <Check label="Nothing between 21:00 and 7:00" hint="In the time zone of your shop. Important messages wait until the morning" value={quiet} onValue={setQuiet} />
            {problem && <Note tone="bad">{problem}</Note>}
            <Row>
                <Button kind="main" busy={busy || asking} disabled={!kinds.length} onClick={() => void save()}>{mine ? 'Save' : 'Get messages here'}</Button>
                {mine && hash && <Button disabled={busy} onClick={() => send({ path: `/phone/${mine.id}/test`, say: 'Sent. It arrives in a few seconds.' })}>Send a test</Button>}
                {mine && <Button kind="danger" disabled={busy} onClick={() => void off()}>No messages here</Button>}
            </Row>
        </Card>
    );
}

function Others({ d, here }: { d: Data; here: string }) {
    const { send, busy } = useSend();
    const list = d.devices.filter((x) => x.hash !== here);
    if (!list.length) return null;
    return <Card title="Your other devices"><Rows>{list.map((x) => <Line key={x.id} title={x.name} text={x.sent_at ? `Last message ${when(x.sent_at)}` : 'No message yet'}><Button kind="danger" disabled={busy} label={`No messages on ${x.name}`} onClick={() => send({ method: 'DELETE', path: `/phone/${x.id}`, say: 'Removed' })}>Remove</Button></Line>)}</Rows></Card>;
}

function Install() {
    return (
        <Card title="Put the app on your phone">
            {installed() ? <p>You are using the installed app.</p> : <Bullets items={APPLE ? ['Open this page in Safari.', 'Press the **Share** button.'.replaceAll('**', ''), 'Choose Add to Home Screen.'] : ['Open this page in Chrome on your phone.', 'Press the menu with three dots.', 'Choose Add to Home screen or Install app.']} />}
            <Mut small>Nothing has to be downloaded from a store.</Mut>
        </Card>
    );
}
