import type { FormEvent, ReactNode } from 'react';
import { useState } from 'react';
import { Feedback } from './feedback';
import { appName, isAdmin, useSend } from './api';
import { Button, Card, Code, CopyButton, Field, Mut, Note, Pill, Row, Steps } from './ui';

/** The centred page used for signing in and for the first steps. */
export function Front({ title, lead, children, wide = 520, below }: { title: string; lead?: ReactNode; children?: ReactNode; wide?: number; below?: ReactNode }) {
    return (
        <div className={`flex min-h-screen flex-col items-center gap-5 px-4 py-8 md:py-12 ${isAdmin ? 'bg-navy' : ''}`}>
            <title>{title}</title>
            <header className={`text-[21px] font-bold ${isAdmin ? 'text-white' : 'text-navy'}`}>{appName}</header>
            <main className="border-line flex w-full flex-col gap-4.5 rounded-2xl border bg-white p-5 md:p-8" style={{ maxWidth: wide }}>
                <div className="flex flex-col gap-1.5">
                    <h1 className="text-[26px] leading-tight font-bold tracking-tight md:text-[30px]">{title}</h1>
                    {lead && <div className="text-mut text-base">{lead}</div>}
                </div>
                {children}
            </main>
            {below}
            <Feedback />
        </div>
    );
}

export function SignIn({ title, lead, done, links, remember }: { title: string; lead: string; done: () => void; links?: ReactNode; remember?: boolean }) {
    const [email, setEmail] = useState('');
    const [password, setPassword] = useState('');
    const [keep, setKeep] = useState(false);
    const [code, setCode] = useState<string | null>(null);
    const { send, busy, errors, problem } = useSend<{ two_factor?: boolean }>();
    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (code !== null) return send({ path: '/login/code', body: { code }, then: done });
        send({ path: '/login', body: { email, password, remember: keep }, then: (r) => (r?.two_factor === true ? setCode('') : done()) });
    };
    if (code !== null) {
        return (
            <Front title="Enter your 6-digit code" lead={`Open your authenticator app and type the code for ${appName}.`} wide={isAdmin ? 440 : 520}>
                <form onSubmit={submit} className="flex flex-col gap-4.5">
                    <Field key="code" label="Code" value={code} onValue={setCode} error={errors.code} autoComplete="one-time-code" placeholder="123 456" autoFocus required />
                    <Button submit kind="main" full busy={busy}>Continue</Button>
                </form>
                <Note><b>Lost your phone?</b> Type one of the recovery codes you saved when you turned this on.</Note>
            </Front>
        );
    }
    return (
        <Front title={title} lead={lead} wide={isAdmin ? 440 : 520}>
            <form onSubmit={submit} className="flex flex-col gap-4.5">
                <Field label="E-mail" type="email" value={email} onValue={setEmail} error={errors.email ?? (Object.keys(errors).length ? undefined : (problem ?? undefined))} autoComplete="username" required autoFocus />
                <Field label="Password" type="password" value={password} onValue={setPassword} error={errors.password} autoComplete="current-password" required />
                {remember && <label className="flex items-center gap-2.5"><input type="checkbox" className="accent-blue size-5" checked={keep} onChange={(e) => setKeep(e.target.checked)} />Keep me signed in on this device</label>}
                <Button submit kind="main" full busy={busy}>Sign in</Button>
            </form>
            {links}
        </Front>
    );
}

/** Turning two-step sign-in on and off, for both sides. */
export function TwoStep({ on, required }: { on: boolean; required?: boolean }) {
    const [password, setPassword] = useState('');
    const [code, setCode] = useState('');
    const [setup, setSetup] = useState<{ secret: string; qr: string } | null>(null);
    const [codes, setCodes] = useState<string[] | null>(null);
    const { send, busy, errors } = useSend();
    const go = (f: () => void) => (e: FormEvent) => (e.preventDefault(), f());
    if (codes) {
        return (
            <Card title="Save your recovery codes" action={<Pill tone="ok">On</Pill>}>
                <p>Each code signs you in once if you lose your phone. <b>They are shown only now.</b></p>
                <Code>{codes.join('\n')}</Code>
                <Row><CopyButton value={codes.join('\n')}>Copy all</CopyButton><Button kind="main" onClick={() => setCodes(null)}>I saved them</Button></Row>
            </Card>
        );
    }
    if (on) {
        return (
            <Card title="Two-step sign-in" action={<Pill tone="ok">On</Pill>}>
                <p>Signing in needs your password and a code from your phone.</p>
                {!required && (
                    <form className="flex flex-col gap-3" onSubmit={go(() => send({ path: '/two-factor/disable', body: { password }, say: 'Two-step sign-in is off', then: () => setPassword('') }))}>
                        <Field label="Your password" type="password" value={password} onValue={setPassword} error={errors.password} autoComplete="current-password" required />
                        <Button submit kind="danger" busy={busy}>Turn off</Button>
                        <Mut small>To get new recovery codes, turn it off and on again.</Mut>
                    </form>
                )}
            </Card>
        );
    }
    return (
        <Steps
            steps={[
                {
                    title: 'Confirm it is you',
                    state: setup ? 'done' : 'now',
                    body: !setup && (
                        <form className="flex flex-col gap-3" onSubmit={go(() => send({ path: '/two-factor/start', body: { password }, then: setSetup }))}>
                            <Field label="Your password" type="password" value={password} onValue={setPassword} error={errors.password} autoComplete="current-password" required />
                            <Button submit kind="main" busy={busy}>Continue</Button>
                        </form>
                    ),
                },
                {
                    title: 'Scan the code with an authenticator app',
                    state: setup ? 'now' : 'todo',
                    body: setup ? (
                        <>
                            <img src={setup.qr} alt="QR code for your authenticator app" width={200} height={200} className="border-line rounded-lg border" />
                            <Mut>Any authenticator app works, for example Google Authenticator. Cannot scan? Type this key: <span className="font-mono break-all">{setup.secret}</span></Mut>
                        </>
                    ) : <Mut>Any authenticator app works, for example Google Authenticator.</Mut>,
                },
                {
                    title: 'Type the 6-digit code it shows',
                    body: setup && (
                        <form className="flex flex-col gap-3" onSubmit={go(() => send({ path: '/two-factor/confirm', body: { code }, then: (r: { recovery_codes: string[] }) => { setCodes(r.recovery_codes); setSetup(null); setPassword(''); setCode(''); } }))}>
                            <Field label="Code" value={code} onValue={setCode} error={errors.code} inputMode="numeric" autoComplete="one-time-code" placeholder="123456" required />
                            <Button submit kind="main" busy={busy}>Turn on</Button>
                        </form>
                    ),
                },
                { title: 'Save your recovery codes', body: <Mut>You get a list of codes. Each one signs you in once if you lose your phone. They are shown only one time.</Mut> },
            ]}
        />
    );
}

export function ChangePassword({ hint }: { hint: string }) {
    const [current, setCurrent] = useState('');
    const [password, setPassword] = useState('');
    const { send, busy, errors } = useSend();
    return (
        <Card title="Password">
            <form className="flex flex-col gap-3.5" onSubmit={(e) => (e.preventDefault(), send({ method: 'PUT', path: '/password', body: { current, password }, say: 'Password changed', then: () => { setCurrent(''); setPassword(''); } }))}>
                <Field label="Current password" type="password" value={current} onValue={setCurrent} error={errors.current} autoComplete="current-password" required />
                <Field label="New password" type="password" value={password} onValue={setPassword} error={errors.password} hint={hint} autoComplete="new-password" required />
                <Button submit kind="main" busy={busy}>Change password</Button>
            </form>
        </Card>
    );
}
