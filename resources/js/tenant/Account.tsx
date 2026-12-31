import { useEffect, useState, type ReactNode } from 'react';
import { Link, Navigate, Route, Routes, useParams, useSearchParams } from 'react-router-dom';
import { appName, queries, useGet, useSend } from '../lib/api';
import { useForm } from '../lib/form';
import { Front, SignIn } from '../lib/front';
import { Button, Field, Load, More, Mut, Note, Row } from '../lib/ui';
import { Agree, LegalLinks } from './Public';
import { ROLES } from './types';

const refresh = () => void queries.resetQueries();

export const Account = ({ signedIn, email }: { signedIn: boolean; email?: string }) => (
    <Routes>
        <Route path="/login" element={<Login />} />
        <Route path="/register" element={<Register />} />
        <Route path="/forgot-password" element={<Forgot />} />
        <Route path="/reset-password" element={<Reset />} />
        <Route path="/invite/:token" element={<Invite signedIn={signedIn} email={email} />} />
        <Route path="*" element={<Navigate to="/login" replace />} />
    </Routes>
);

const useOptions = () => useGet<{ registration_open: boolean; trial_days: number; legal: Record<string, number> }>('/options');

function Login() {
    const options = useOptions();
    return (
        <SignIn title="Sign in to your workspace" lead="For shop owners and their teams." done={refresh} remember
            links={<><Row between><Link className="link" to="/forgot-password">Forgot your password?</Link>{options.data?.registration_open && <Link className="link" to="/register">Create an account</Link>}</Row><LegalLinks versions={options.data?.legal} /></>} />
    );
}

/** The box to agree, when there is something to agree to, and the versions to send along. */
function useAgree(versions: Record<string, number> = {}, error?: string): [number[], ReactNode] {
    const [on, setOn] = useState(false);
    return [on ? Object.values(versions) : [], Object.keys(versions).length > 0 && <Agree versions={versions} value={on} onValue={setOn} error={error} />];
}

function Register() {
    const options = useOptions();
    const { send, busy, errors } = useSend();
    const f = useForm({ name: '', workspace: '', email: '', password: '' }, errors);
    const [agree, box] = useAgree(options.data?.legal, errors.agree);
    if (options.data && !options.data.registration_open) return <Front title="By invitation only" lead="New accounts are closed right now. Ask the owner of a workspace to invite you."><Link className="link" to="/login">Back to sign in</Link></Front>;
    return (
        <Front title="Create your account" lead={options.data ? `Starts a free ${options.data.trial_days}-day trial. No card needed.` : 'Starts a free trial. No card needed.'}>
            <form className="flex flex-col gap-4.5" onSubmit={f.submit((body) => send({ path: '/register', body: { ...body, agree }, then: refresh }))}>
                <Field label="Your name" {...f.at('name')} autoComplete="name" required autoFocus />
                <Field label="Business name" {...f.at('workspace')} hint="This becomes your workspace. You can rename it later." required />
                <Field label="E-mail" type="email" {...f.at('email')} autoComplete="username" required />
                <Field label="Password" type="password" {...f.at('password')} hint="At least 8 characters with letters and numbers" autoComplete="new-password" required />
                {box}
                <Button submit kind="main" full busy={busy}>Create account</Button>
            </form>
            <p>Already have one? <Link className="link" to="/login">Sign in</Link></p>
        </Front>
    );
}

function Forgot() {
    const { send, busy, errors } = useSend<{ message: string }>();
    const f = useForm({ email: '' }, errors);
    return (
        <Front title="Reset your password" lead="Enter your e-mail. We send a link that lets you choose a new password.">
            <form className="flex flex-col gap-4.5" onSubmit={f.submit((body) => send({ path: '/forgot-password', body, say: 'If that address has an account, a link is on its way.' }))}>
                <Field label="E-mail" type="email" {...f.at('email')} autoComplete="username" required autoFocus />
                <Button submit kind="main" full busy={busy}>Send the link</Button>
            </form>
            <Link className="link" to="/login">Back to sign in</Link>
        </Front>
    );
}

function Reset() {
    const [params] = useSearchParams();
    const { send, busy, errors } = useSend();
    const f = useForm({ password: '' }, errors);
    return (
        <Front title="Choose a new password" lead={params.get('email')}>
            <form className="flex flex-col gap-4.5" onSubmit={f.submit((v) => send({ path: '/reset-password', body: { ...v, token: params.get('token'), email: params.get('email') }, say: 'Password changed. Sign in with the new one.', then: () => location.assign('/login') }))}>
                <Field label="New password" type="password" {...f.at('password')} error={errors.password ?? errors.email ?? errors.token} hint="At least 8 characters with letters and numbers" autoComplete="new-password" required autoFocus />
                <Button submit kind="main" full busy={busy}>Change password</Button>
            </form>
            <Link className="link" to="/forgot-password">Ask for a new link</Link>
        </Front>
    );
}

function Invite({ signedIn, email }: { signedIn: boolean; email?: string }) {
    const { token } = useParams();
    const q = useGet<{ email: string; role: string; workspace: string; brand: { name: string } | null; has_account: boolean }>(`/invitations/${token}`);
    const { send, busy, errors } = useSend();
    const f = useForm({ name: '', password: '' }, errors);
    const [agree, box] = useAgree(useOptions().data?.legal, errors.agree);
    const go = () => { refresh(); location.assign('/'); };
    if (q.error) return <Front title="This invitation is no longer valid" lead="Ask the person who invited you for a new one."><Link className="link" to="/">Go to sign in</Link></Front>;
    return (
        <Load q={q}>
            {(i) => (
                <Front title={`Join ${i.workspace}`} lead={`${i.brand ? `${i.brand.name} invited you` : 'You were invited'} as ${ROLES[i.role]}, for ${i.email}.`}>
                    {signedIn && email === i.email ? (
                        <Button kind="main" full busy={busy} onClick={() => send({ path: `/invitations/${token}/accept`, then: go })}>Join the workspace</Button>
                    ) : signedIn ? (
                        <><Note tone="wait">You are signed in as {email}. Sign out and open this link again with {i.email}.</Note><Button onClick={() => send({ path: '/logout', then: refresh })}>Sign out</Button></>
                    ) : i.has_account ? (
                        <><p>You already have an account at {appName}.</p><Button kind="main" full to={`/login?next=/invite/${token}`}>Sign in to join</Button></>
                    ) : (
                        <form className="flex flex-col gap-4.5" onSubmit={f.submit((v) => send({ path: '/register', body: { ...v, email: i.email, invitation: token, agree }, then: go }))}>
                            <Field label="Your name" {...f.at('name')} autoComplete="name" required autoFocus />
                            <Field label="Choose a password" type="password" {...f.at('password')} hint="At least 8 characters with letters and numbers" autoComplete="new-password" required />
                            {box}
                            <Button submit kind="main" full busy={busy}>Join the workspace</Button>
                        </form>
                    )}
                </Front>
            )}
        </Load>
    );
}

export function Verify({ email, name }: { email: string; name: string }) {
    const { send, now, errors } = useSend();
    const f = useForm({ email, current: '' }, errors);
    // Coming back from the inbox checks again by itself.
    useEffect(() => {
        const look = () => document.visibilityState === 'visible' && void queries.invalidateQueries({ queryKey: ['/me'] });
        document.addEventListener('visibilitychange', look);
        return () => document.removeEventListener('visibilitychange', look);
    }, []);
    return (
        <Front title="Check your inbox" lead={`We sent a link to ${email}. Open it to confirm your address.`}>
            <Note>Nothing there after a few minutes? Look in spam, or send it again.</Note>
            <Row>
                <Button busy={now === '/verify-email/again'} onClick={() => send({ path: '/verify-email/again', say: 'Sent. Look in your inbox in a minute.' })}>Send it again</Button>
                <Button kind="main" onClick={refresh}>I confirmed it</Button>
            </Row>
            <More title="Is the address wrong?">
                <form className="flex flex-col gap-3.5" onSubmit={f.submit((v) => send({ method: 'PUT', path: '/profile', body: { name, ...v }, say: 'Changed. We sent a new link.', then: () => f.set('current', '') }))}>
                    <Field label="Correct address" type="email" {...f.at('email')} autoComplete="email" required />
                    <Field label="Your password" type="password" {...f.at('current')} autoComplete="current-password" required />
                    <Button submit busy={now === '/profile'}>Change and send the link</Button>
                </form>
            </More>
            <Mut small><button className="link" onClick={() => send({ path: '/logout', then: refresh })}>Sign out</button></Mut>
        </Front>
    );
}
