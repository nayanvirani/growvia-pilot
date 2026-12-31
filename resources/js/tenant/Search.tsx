import { Search as Icon } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useGet } from '../lib/api';
import { Mut } from '../lib/ui';

type Hit = { group: string; title: string; text: string | null; to: string };

/** Finds products, texts, companies and pages from anywhere. Opens with the button or Ctrl+K. */
export function Search({ pages }: { pages: [string, string][] }) {
    const box = useRef<HTMLDialogElement>(null);
    const [open, setOpen] = useState(false);
    const show = () => { setOpen(true); box.current?.showModal(); };
    useEffect(() => {
        const key = (e: KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k' && !document.querySelector('dialog[open]')) { e.preventDefault(); show(); }
        };
        document.addEventListener('keydown', key);
        return () => document.removeEventListener('keydown', key);
    }, []);
    return (
        <>
            <button className="flex min-h-11 min-w-11 items-center justify-center gap-1.5 font-semibold" aria-label="Search" onClick={show}><Icon size={19} aria-hidden /><span className="hidden lg:inline">Search</span></button>
            <dialog ref={box} aria-label="Search" onClose={() => setOpen(false)} onClick={(e) => e.target === box.current && box.current?.close()} className="mx-auto mt-[8vh] w-[min(600px,calc(100vw-24px))] rounded-2xl p-0">
                {open && <Panel pages={pages} close={() => box.current?.close()} />}
            </dialog>
        </>
    );
}

function Panel({ pages, close }: { pages: [string, string][]; close: () => void }) {
    const go = useNavigate();
    const [words, setWords] = useState('');
    const [asked, setAsked] = useState('');
    const [on, setOn] = useState(0);
    const w = words.trim();
    useEffect(() => { const t = setTimeout(() => setAsked(w), 250); return () => clearTimeout(t); }, [w]);
    const q = useGet<Hit[]>(asked.length > 1 ? `/search?q=${encodeURIComponent(asked)}` : null);
    const ready = w.length > 1 && w === asked && !q.isPlaceholderData && !q.isPending;
    const hits: Hit[] = [
        ...pages.filter(([label]) => !w || label.toLowerCase().includes(w.toLowerCase())).map(([title, to]) => ({ group: 'Pages', title, text: null, to })),
        ...(ready ? (q.data ?? []) : []),
    ];
    const at = Math.min(on, hits.length - 1);
    const pick = (h?: Hit) => { if (h) { close(); go(h.to); } };
    return (
        <div className="flex max-h-[78vh] flex-col">
            <div className="border-line border-b p-3">
                <input
                    autoFocus role="combobox" aria-label="Search" aria-expanded aria-controls="hits" aria-activedescendant={at >= 0 ? `hit-${at}` : undefined} className="field" placeholder="Product, text, company or page" value={words} maxLength={80}
                    onChange={(e) => { setWords(e.target.value); setOn(0); }}
                    onKeyDown={(e) => {
                        if (e.key === 'ArrowDown') { e.preventDefault(); setOn(Math.min(at + 1, hits.length - 1)); }
                        if (e.key === 'ArrowUp') { e.preventDefault(); setOn(Math.max(at - 1, 0)); }
                        if (e.key === 'Enter') { e.preventDefault(); pick(hits[at]); }
                    }}
                />
            </div>
            <div id="hits" role="listbox" aria-label="Results" className="overflow-y-auto p-2">
                {hits.map((h, i) => (
                    <button key={h.group + h.to} id={`hit-${i}`} role="option" aria-selected={i === at} tabIndex={-1} onMouseMove={() => setOn(i)} onClick={() => pick(h)} className={`flex min-h-11 w-full items-center justify-between gap-3 rounded-lg px-3 py-1.5 text-left ${i === at ? 'bg-sky' : ''}`}>
                        <span className="min-w-0"><span className="block truncate font-semibold">{h.title}</span>{h.text && <span className="text-mut block truncate text-sm">{h.text}</span>}</span>
                        <span className="text-mut flex-none text-sm">{h.group}</span>
                    </button>
                ))}
                {!hits.length && <div className="p-3" role="status"><Mut>{q.error ? q.error.message : ready ? 'Nothing found.' : w.length > 1 ? 'Searching…' : 'Type two letters or more.'}</Mut></div>}
            </div>
        </div>
    );
}
