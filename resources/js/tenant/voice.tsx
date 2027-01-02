import { Mic, Square, Volume2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from '../lib/feedback';

/* Talking and listening use the browser itself. No recording is sent to or kept by this app. */
type Heard = { results: ArrayLike<ArrayLike<{ transcript: string }> & { isFinal: boolean }> };
type Ear = { lang: string; interimResults: boolean; continuous: boolean; start(): void; stop(): void; abort(): void; onresult: ((e: Heard) => void) | null; onerror: ((e: { error: string }) => void) | null; onend: (() => void) | null };
const Listener = (window as unknown as Record<string, new () => Ear>).SpeechRecognition ?? (window as unknown as Record<string, new () => Ear>).webkitSpeechRecognition;
export const canTalk = () => isSecureContext && !!Listener;
const BUTTON = 'border-edge flex min-h-11 items-center gap-2 rounded-lg border bg-white px-4 font-semibold';

export function Talk({ heard, disabled }: { heard: (text: string) => void; disabled?: boolean }) {
    const [on, setOn] = useState(false);
    const ear = useRef<Ear | null>(null);
    useEffect(() => () => ear.current?.abort(), []);
    if (!canTalk()) return null;
    const start = () => {
        speechSynthesis?.cancel();
        const e = new Listener();
        Object.assign(e, { lang: navigator.language, interimResults: true, continuous: false });
        e.onresult = (r) => heard(Array.from(r.results).map((x) => x[0].transcript).join(' ').trim().slice(0, 500));
        e.onerror = (x) => x.error !== 'aborted' && toast(x.error === 'not-allowed' ? 'Allow the microphone for this page in your browser.' : x.error === 'no-speech' ? 'I heard nothing. Press and talk again.' : 'Listening did not work. Type your question.', 'bad');
        e.onend = () => setOn(false);
        ear.current = e;
        setOn(true);
        try { e.start(); } catch { setOn(false); }
    };
    return <button type="button" disabled={disabled} aria-pressed={on} className={`${BUTTON} ${on ? 'bg-bad-soft text-bad' : ''}`} onClick={() => (on ? ear.current?.stop() : start())}>{on ? <Square size={18} aria-hidden /> : <Mic size={18} aria-hidden />}{on ? 'Listening, press to stop' : 'Talk'}</button>;
}

/** Reads a text aloud with the voice of the phone. */
export function Listen({ text, about }: { text: string; about: string }) {
    const [on, setOn] = useState(false);
    useEffect(() => () => { if (on) speechSynthesis.cancel(); }, [on]);
    if (!('speechSynthesis' in window)) return null;
    const play = () => {
        speechSynthesis.cancel();
        if (on) return setOn(false);
        const u = new SpeechSynthesisUtterance(text);
        u.onend = u.onerror = () => setOn(false);
        setOn(true);
        speechSynthesis.speak(u);
    };
    return <button type="button" aria-label={on ? 'Stop reading' : `Listen to ${about}`} className={BUTTON} onClick={play}>{on ? <Square size={18} aria-hidden /> : <Volume2 size={18} aria-hidden />}{on ? 'Stop' : 'Listen'}</button>;
}
