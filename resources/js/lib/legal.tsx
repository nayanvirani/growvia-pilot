import type { ReactNode } from 'react';
import { Bullets } from './ui';

export const LEGAL: Record<string, string> = { terms: 'Terms of service', privacy: 'Privacy policy' };

/** Plain text with "# " for headings and "- " for lists. Nothing in it is ever run as HTML. */
export function LegalText({ text }: { text: string }) {
    const parts: ReactNode[] = [];
    let group: string[] = [];
    let list = false;
    const close = () => {
        if (group.length) parts.push(list ? <Bullets key={parts.length} items={group} /> : <p key={parts.length} className="[overflow-wrap:anywhere] whitespace-pre-line">{group.join('\n')}</p>);
        group = [];
    };
    for (const line of text.split('\n')) {
        const item = line.startsWith('- ');
        const heading = line.startsWith('# ');
        if (!line.trim() || heading || item !== list) close();
        list = item;
        if (heading) parts.push(<h2 key={parts.length} className="pt-2 text-lg font-bold">{line.slice(2)}</h2>);
        else if (line.trim()) group.push(item ? line.slice(2) : line);
    }
    close();
    return <div className="flex flex-col gap-3 leading-relaxed">{parts}</div>;
}
