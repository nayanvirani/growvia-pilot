import { Check as Tick, Copy as CopyIcon, Sparkles } from 'lucide-react';
import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import { Link, NavLink, useLocation } from 'react-router-dom';
import { toast } from './feedback';
import type { Loaded } from './api';

export type Tone = 'ok' | 'wait' | 'bad' | 'info' | 'off';
const TONES: Record<Tone, string> = { ok: 'bg-ok-soft text-ok', wait: 'bg-wait-soft text-wait', bad: 'bg-bad-soft text-bad', info: 'bg-sky text-info', off: 'bg-off-soft text-off' };

/* ---------- actions ---------- */
type ButtonProps = { children: ReactNode; to?: string; href?: string; kind?: 'main' | 'danger' | 'plain'; full?: boolean; busy?: boolean; disabled?: boolean; onClick?: () => void; submit?: boolean; big?: boolean; label?: string };
export function Button({ children, to, href, kind = 'plain', full, busy, disabled, onClick, submit, big, label }: ButtonProps) {
    const look = `inline-flex items-center justify-center gap-2 rounded-lg border font-semibold whitespace-nowrap transition-colors disabled:opacity-60 ${big ? 'min-h-14 px-6 text-lg' : 'min-h-11 px-4'} ${full ? 'w-full' : 'self-start'} ${
        { main: 'border-blue bg-blue text-white hover:bg-[#194fae]', danger: 'border-[#E9B9B3] bg-white text-bad hover:bg-bad-soft', plain: 'border-[#C3CEDC] bg-white hover:bg-ground' }[kind]
    }`;
    if (to) return <Link to={to} className={look} aria-label={label}>{children}</Link>;
    if (href) return <a href={href} className={look} {...(href.startsWith('http') ? { target: '_blank', rel: 'noreferrer' } : {})}>{children}</a>;
    return (
        <button type={submit ? 'submit' : 'button'} className={look} onClick={onClick} disabled={busy || disabled} aria-busy={busy} aria-label={label}>
            {busy && <span aria-hidden className="size-4 animate-spin rounded-full border-2 border-current border-t-transparent" />}
            {children}
        </button>
    );
}

export function CopyLine({ label, value }: { label: string; value: string }) {
    return (
        <div className="border-line bg-ground flex flex-wrap items-center justify-between gap-2.5 rounded-lg border px-3 py-2.5">
            <div className="min-w-0 flex-[1_1_260px]">
                <div className="text-mut text-sm">{label}</div>
                <div className="font-mono text-[15px] break-all">{value}</div>
            </div>
            <CopyButton value={value} />
        </div>
    );
}
export function CopyButton({ value, children = 'Copy' }: { value: string; children?: ReactNode }) {
    return (
        <Button onClick={() => (navigator.clipboard ? navigator.clipboard.writeText(value).then(() => toast('Copied')) : toast('Your browser does not allow copying here. Select the text instead.', 'bad'))}>
            <CopyIcon size={16} aria-hidden />
            {children}
        </Button>
    );
}

/* ---------- text ---------- */
export const Pill = ({ tone = 'off', children }: { tone?: Tone; children: ReactNode }) => <span className={`inline-block rounded-full px-2.5 py-0.5 text-[13px] font-semibold whitespace-nowrap ${TONES[tone]}`}>{children}</span>;
export const Note = ({ tone = 'info', children }: { tone?: Tone; children: ReactNode }) => <div className={`rounded-xl px-4 py-3.5 ${TONES[tone]}`}>{children}</div>;
export const Mut = ({ children, small }: { children: ReactNode; small?: boolean }) => <p className={`text-mut ${small ? 'text-sm' : ''}`}>{children}</p>;
export const Bullets = ({ items }: { items: ReactNode[] }) => <ul className="flex list-disc flex-col gap-1.5 pl-5 [overflow-wrap:anywhere]">{items.map((x, i) => <li key={i}>{x}</li>)}</ul>;
export const Code = ({ children }: { children: string }) => <pre className="bg-navy overflow-x-auto rounded-lg px-3.5 py-3 font-mono text-sm leading-relaxed text-white">{children}</pre>;
export const Out = ({ to, children }: { to: string; children: ReactNode }) => <a href={to} target="_blank" rel="noreferrer" className="link">{children}</a>;

/** **bold** inside otherwise plain guide texts. */
export const Rich = ({ children }: { children: string }) => <>{children.split('**').map((x, i) => (i % 2 ? <b key={i}>{x}</b> : x))}</>;

/* ---------- layout ---------- */
export const Row = ({ children, end, between }: { children: ReactNode; end?: boolean; between?: boolean }) => <div className={`flex flex-wrap items-center gap-2.5 ${end ? 'justify-end' : between ? 'justify-between' : ''}`}>{children}</div>;
export const Grid = ({ children, min = 300 }: { children: ReactNode; min?: number }) => <div className="grid items-start gap-4 md:gap-5" style={{ gridTemplateColumns: `repeat(auto-fit, minmax(min(${min}px, 100%), 1fr))` }}>{children}</div>;
export const Split = ({ children, side }: { children: ReactNode; side: ReactNode }) => (
    <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(300px,34%)]">
        <div className="flex min-w-0 flex-col gap-5">{children}</div>
        <div className="flex min-w-0 flex-col gap-5">{side}</div>
    </div>
);
export function Card({ title, action, children, soft }: { title?: ReactNode; action?: ReactNode; children?: ReactNode; soft?: boolean }) {
    return (
        <section className={`border-line flex min-w-0 flex-col gap-3.5 rounded-xl border p-4 md:p-5 ${soft ? 'bg-[#FFF7E6]' : 'bg-white'}`}>
            {title && <div className="flex flex-wrap items-center justify-between gap-2.5"><h2 className="text-lg leading-snug font-bold">{title}</h2>{action}</div>}
            {children}
        </section>
    );
}
export const Tile = ({ name, value, text }: { name: string; value: string; text: string }) => <div className="border-line flex flex-col gap-0.5 rounded-xl border bg-white px-4.5 py-4"><span>{name}</span><span className="text-[28px] leading-tight font-bold break-words">{value}</span><span className="text-mut text-sm">{text}</span></div>;
export const Rows = ({ children }: { children: ReactNode }) => <ul className="divide-line flex flex-col divide-y">{children}</ul>;
/** One line of a list: a name, a short explanation and what can be done. */
export const Line = ({ title, text, children }: { title: ReactNode; text?: ReactNode; children?: ReactNode }) => (
    <li className="flex flex-wrap items-center justify-between gap-2.5 py-3 first:pt-0 last:pb-0">
        <div className="min-w-0 flex-[1_1_200px]">
            <div className="font-semibold break-words">{title}</div>
            {text && <div className="text-mut text-sm break-words">{text}</div>}
        </div>
        {children && <div className="flex flex-wrap items-center gap-2.5">{children}</div>}
    </li>
);
/** A table on wide screens; on a phone every row becomes a small card, so nothing is hidden sideways. */
/** Give "keys" when rows hold buttons or fields, so that a button never turns into the one of another row. */
export function Table({ head, rows, keys, empty = 'Nothing here yet.' }: { head: string[]; rows: ReactNode[][]; keys?: (string | number)[]; empty?: ReactNode }) {
    if (!rows.length) return <Mut>{empty}</Mut>;
    return (
        <div className="relative overflow-x-auto">
            <table className={`w-full text-left max-md:block ${head.length > 4 ? 'md:min-w-[560px]' : head.length > 3 ? 'md:min-w-[440px]' : ''}`}>
                <thead className="max-md:sr-only">
                    <tr>{head.map((h, i) => <th key={i} scope="col" className="text-mut border-line border-b px-3 py-2.5 text-sm font-semibold first:pl-0 last:pr-0">{h || <span className="sr-only">Actions</span>}</th>)}</tr>
                </thead>
                <tbody className="max-md:divide-line max-md:block max-md:divide-y">
                    {rows.map((r, i) => (
                        <tr key={keys?.[i] ?? i} className="max-md:block max-md:py-3 max-md:first:pt-0 max-md:last:pb-0">
                            {r.map((c, k) =>
                                k ? (
                                    <td key={k} className="md:border-line align-middle max-md:flex max-md:items-center max-md:justify-between max-md:gap-4 max-md:py-1.5 max-md:text-right md:border-b md:px-3 md:py-3 md:last:pr-0">
                                        {head[k] && <span aria-hidden className="text-mut flex-none text-sm md:hidden">{head[k]}</span>}
                                        <div className="min-w-0 break-words">{c}</div>
                                    </td>
                                ) : <th key={k} scope="row" className="md:border-line align-middle font-semibold max-md:block max-md:pb-1.5 md:border-b md:py-3 md:pr-3">{c}</th>,
                            )}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
export function Bar({ label, value, max, text, color = 'bg-blue' }: { label: string; value: number; max: number; text?: string; color?: string }) {
    const part = max ? Math.min(100, (100 * value) / max) : 0;
    return (
        <div className="flex flex-col gap-1.5">
            <div className="flex justify-between gap-3 text-sm"><span>{label}</span><span className="font-semibold">{text ?? `${value.toLocaleString('en-IN')} of ${max.toLocaleString('en-IN')}`}</span></div>
            <div className="h-2 overflow-hidden rounded-full bg-[#DDE6F2]" role="progressbar" aria-label={label} aria-valuenow={Math.round(part)} aria-valuemin={0} aria-valuemax={100}><div className={`h-2 ${color}`} style={{ width: `${part}%` }} /></div>
        </div>
    );
}
export type StepState = 'done' | 'now' | 'todo' | 'bad';
export const Dot = ({ n, state = 'todo' }: { n: number; state?: StepState }) => (
    <span className={`inline-flex size-8 flex-none items-center justify-center rounded-full font-bold ${{ done: 'bg-ok text-white', now: 'bg-blue text-white', todo: 'border-edge border-2 bg-white', bad: 'bg-bad-soft text-bad' }[state]}`}>
        {state === 'done' ? <Tick size={17} aria-label="Done" /> : state === 'bad' ? '!' : n}
    </span>
);
export type Step = { title: string; body: ReactNode; state?: StepState };
export const Steps = ({ steps }: { steps: (Step | false | null | undefined)[] }) => (
    <ol className="border-line divide-line divide-y rounded-xl border bg-white px-4 md:px-5">
        {steps.filter((s): s is Step => !!s).map((s, i) => (
            <li key={s.title} className="flex gap-3 py-5 md:gap-4">
                <Dot n={i + 1} state={s.state} />
                <div className="[overflow-wrap:anywhere] flex min-w-0 flex-1 flex-col gap-3"><h2 className="mt-0.5 text-lg leading-snug font-bold">{s.title}</h2>{s.body}</div>
            </li>
        ))}
    </ol>
);
export function Tabs({ items, label = 'Sections' }: { items: [string, string, boolean?][]; label?: string }) {
    const nav = useRef<HTMLElement>(null);
    const { pathname, search } = useLocation();
    // On a phone the chosen one may be outside the screen.
    useEffect(() => {
        const on = nav.current?.querySelector<HTMLElement>('[data-on]');
        if (on) nav.current!.scrollLeft = on.offsetLeft - nav.current!.offsetLeft - 48;
    }, [pathname, search]);
    return (
        <nav ref={nav} aria-label={label} className="border-line flex gap-x-6 overflow-x-auto border-b">
            {items.map(([name, to, on]) => (
                <NavLink key={to} to={to} end>{({ isActive }) => <span data-on={(on ?? isActive) || undefined} className={`block border-b-[3px] py-2.5 font-semibold whitespace-nowrap ${(on ?? isActive) ? 'border-blue text-ink' : 'text-mut border-transparent'}`}>{name}</span>}</NavLink>
            ))}
        </nav>
    );
}

type PageProps = { title: string; lead?: ReactNode; actions?: ReactNode; back?: [string, string]; agent?: { text: ReactNode; action: string; to?: string; onClick?: () => void; busy?: boolean } | null; children?: ReactNode };
export function Page({ title, lead, actions, back, agent, children }: PageProps) {
    return (
        <>
            <title>{title}</title>
            <div className="flex flex-wrap items-end justify-between gap-4">
                <div className="flex max-w-[680px] min-w-0 flex-[1_1_340px] flex-col gap-1.5">
                    {back && <Link to={back[1]} className="link">← {back[0]}</Link>}
                    <h1 className="text-[26px] leading-tight font-bold tracking-tight break-words md:text-[30px]">{title}</h1>
                    {lead && <div className="text-mut text-base">{lead}</div>}
                </div>
                {actions && <Row>{actions}</Row>}
            </div>
            {agent && (
                <section aria-label="AI agent" className="bg-navy flex flex-wrap items-center justify-between gap-3.5 rounded-xl px-5 py-4 text-white">
                    <div className="flex flex-[1_1_320px] gap-3"><Sparkles className="text-amber mt-0.5 flex-none" size={22} aria-hidden /><p className="text-base">{agent.text}</p></div>
                    <AgentButton {...agent} />
                </section>
            )}
            {children}
        </>
    );
}
function AgentButton({ action, to, onClick, busy }: { action: string; to?: string; onClick?: () => void; busy?: boolean }) {
    const look = 'bg-amber text-ink inline-flex min-h-11 items-center rounded-lg px-4 font-bold disabled:opacity-60';
    return to ? <Link to={to} className={look}>{action}</Link> : <button type="button" className={look} onClick={onClick} disabled={busy}>{busy ? 'One moment…' : action}</button>;
}

/** Shows a loading state or the problem until the data is there. */
export function Load<T>({ q, children }: { q: Loaded<T>; children: (data: T) => ReactNode }) {
    if (q.data !== undefined && !(q.error && q.isPlaceholderData)) return <>{children(q.data)}</>;
    if (q.error) return <Card><p>{q.error.message}</p><Button onClick={() => void q.refetch()}>Try again</Button></Card>;
    return <div role="status" className="text-mut flex items-center gap-3 py-8"><span className="border-blue size-5 animate-spin rounded-full border-2 border-t-transparent" />Loading…</div>;
}

export type Paged<T> = { data: T[]; current_page: number; total?: number; last_page?: number; next_page_url: string | null; prev_page_url: string | null };
export function Pager({ page, go }: { page: Paged<unknown>; go: (n: number) => void }) {
    if (!page.next_page_url && !page.prev_page_url) return page.total ? <Mut small>{page.total} in total</Mut> : null;
    return (
        <Row between>
            <Mut small>Page {page.current_page}{page.last_page ? ` of ${page.last_page}` : ''}{page.total ? `, ${page.total} in total` : ''}</Mut>
            <Row><Button disabled={!page.prev_page_url} onClick={() => go(page.current_page - 1)}>Previous</Button><Button disabled={!page.next_page_url} onClick={() => go(page.current_page + 1)}>Next</Button></Row>
        </Row>
    );
}

/* ---------- inputs ---------- */
type InputProps = { label: string; name?: string; value?: any; onValue?: (v: any) => void; hint?: ReactNode; error?: string; required?: boolean; placeholder?: string; maxLength?: number };
const Wrap = ({ id, label, hint, error, children }: { id: string; label: string; hint?: ReactNode; error?: string; children: ReactNode }) => (
    <div className="flex min-w-0 flex-col gap-1.5">
        <label htmlFor={id} className="font-semibold">{label}</label>
        {children}
        {error ? <p id={`${id}-note`} role="alert" className="text-bad text-sm font-semibold">{error}</p> : hint ? <p id={`${id}-note`} className="text-mut text-sm">{hint}</p> : null}
    </div>
);
export function Field({ label, hint, error, value, onValue, type = 'text', ...rest }: InputProps & { type?: string; min?: number | string; max?: number | string; step?: string; autoComplete?: string; inputMode?: 'numeric'; autoFocus?: boolean; readOnly?: boolean }) {
    const id = useId();
    return <Wrap {...{ id, label, hint, error }}><input id={id} type={type} dir={type === 'text' ? 'auto' : undefined} className="field" value={value ?? ''} onChange={(e) => onValue?.(e.target.value)} aria-invalid={!!error} aria-describedby={error || hint ? `${id}-note` : undefined} {...rest} /></Wrap>;
}
export function Area({ label, hint, error, value, onValue, rows = 3, ...rest }: InputProps & { rows?: number }) {
    const id = useId();
    return <Wrap {...{ id, label, hint, error }}><textarea id={id} dir="auto" rows={rows} className="field resize-y" value={value ?? ''} onChange={(e) => onValue?.(e.target.value)} aria-invalid={!!error} aria-describedby={error || hint ? `${id}-note` : undefined} {...rest} /></Wrap>;
}
export function Select({ label, hint, error, value, onValue, options, name }: InputProps & { options: [string | number, string][] }) {
    const id = useId();
    return <Wrap {...{ id, label, hint, error }}><select id={id} name={name} className="field" value={value ?? ''} onChange={(e) => onValue?.(e.target.value)} aria-invalid={!!error}>{options.map(([v, t]) => <option key={v} value={v}>{t}</option>)}</select></Wrap>;
}
export function Files({ label, hint, error, onFile, accept = '.csv' }: { label: string; hint?: ReactNode; error?: string; accept?: string; onFile: (f: File | null) => void }) {
    const id = useId();
    return <Wrap {...{ id, label, hint, error }}><input id={id} type="file" accept={accept} className="field" onChange={(e) => onFile(e.target.files?.[0] ?? null)} /></Wrap>;
}
export function Check({ label, hint, value, onValue, radio, name, error }: { label: ReactNode; hint?: ReactNode; value: any; onValue: (v: any) => void; radio?: boolean; name?: string; error?: string }) {
    const id = useId();
    return (
        <div className="flex items-start gap-2.5">
            <input id={id} name={name} type={radio ? 'radio' : 'checkbox'} checked={!!value} onChange={(e) => onValue(e.target.checked)} className="accent-blue mt-0.5 size-5 flex-none" />
            <label htmlFor={id}>{label}{hint && <span className="text-mut block text-sm">{hint}</span>}{error && <span role="alert" className="text-bad block text-sm font-semibold">{error}</span>}</label>
        </div>
    );
}
export function More({ title, children }: { title: string; children: ReactNode }) {
    const [open, setOpen] = useState(false);
    return (
        <details className="border-line rounded-xl border bg-white px-5 py-4" onToggle={(e) => setOpen(e.currentTarget.open)}>
            <summary className="min-h-7 text-base font-bold">{title}</summary>
            {open && <div className="flex flex-col gap-3.5 pt-3.5">{children}</div>}
        </details>
    );
}

/** The same short explanation at the top of every main page. */
export const How = ({ steps }: { steps: string[] }) => (
    <More title="How this page works"><ol className="flex list-decimal flex-col gap-1.5 pl-5">{steps.map((s) => <li key={s}><Rich>{s}</Rich></li>)}</ol></More>
);
