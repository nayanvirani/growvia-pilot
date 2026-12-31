import { useEffect, useRef, useSyncExternalStore } from 'react';

/** Short messages and "are you sure" questions, callable from anywhere. */
type Toast = { id: number; text: string; tone: 'ok' | 'bad' };
type Question = { title: string; text: string; action: string; danger?: boolean; input?: string; answer: (value: string | null) => void };

let state: { toasts: Toast[]; question: Question | null } = { toasts: [], question: null };
const listeners = new Set<() => void>();
const set = (next: Partial<typeof state>) => {
    state = { ...state, ...next };
    listeners.forEach((l) => l());
};

let id = 0;
export function toast(text: string, tone: Toast['tone'] = 'ok') {
    const t = { id: ++id, text, tone };
    set({ toasts: [...state.toasts.filter((x) => x.text !== text), t].slice(-3) });
    setTimeout(() => set({ toasts: state.toasts.filter((x) => x.id !== t.id) }), tone === 'bad' ? 9000 : 4500);
}

/** Resolves to the typed text (or "" without a text box), or to null when cancelled. */
export const ask = (q: Omit<Question, 'answer'>) => new Promise<string | null>((answer) => set({ question: { ...q, answer } }));

export function Feedback() {
    const { toasts, question } = useSyncExternalStore(
        (l) => (listeners.add(l), () => listeners.delete(l)),
        () => state,
    );
    const box = useRef<HTMLDialogElement>(null);
    useEffect(() => {
        if (question) box.current?.showModal();
    }, [question]);
    const close = (value: string | null) => {
        question?.answer(value);
        box.current?.close();
        set({ question: null });
    };
    return (
        <>
            <div role="status" className="pointer-events-none fixed inset-x-4 bottom-20 z-50 flex flex-col items-center gap-2 md:bottom-6">
                {toasts.map((t) => (
                    <div key={t.id} className={`pointer-events-auto max-w-lg rounded-xl px-5 py-3 font-semibold text-white shadow-lg ${t.tone === 'bad' ? 'bg-bad' : 'bg-navy'}`}>
                        {t.text}
                    </div>
                ))}
            </div>
            {question && (
                <dialog ref={box} aria-labelledby="ask-title" onCancel={() => close(null)} className="m-auto w-[min(460px,calc(100vw-32px))] rounded-2xl p-6">
                    <form
                        className="flex flex-col gap-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            close(String(new FormData(e.currentTarget).get('text') ?? ''));
                        }}
                    >
                        <h2 id="ask-title" className="text-xl font-bold">
                            {question.title}
                        </h2>
                        <p>{question.text}</p>
                        {question.input && (
                            <label className="flex flex-col gap-1.5 font-semibold">
                                {question.input}
                                <input name="text" className="field font-normal" type={question.input.toLowerCase().includes('password') ? 'password' : 'text'} required autoFocus />
                            </label>
                        )}
                        <div className="flex justify-end gap-2">
                            <button type="button" onClick={() => close(null)} className="border-edge min-h-11 rounded-lg border bg-white px-4 font-semibold">
                                Cancel
                            </button>
                            <button className={`min-h-11 rounded-lg px-4 font-semibold text-white ${question.danger ? 'bg-bad' : 'bg-blue'}`}>{question.action}</button>
                        </div>
                    </form>
                </dialog>
            )}
        </>
    );
}
