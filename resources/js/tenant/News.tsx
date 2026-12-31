import { Link } from 'react-router-dom';
import { useGet, useSend } from '../lib/api';
import { when } from '../lib/format';
import { Card, Line, Note, Out, Rows } from '../lib/ui';
import type { NewsItem } from './types';

const More = ({ to }: { to: string }) => (to.startsWith('/') ? <Link className="link font-semibold" to={to}>Read more</Link> : <Out to={to}>Read more</Out>);

/** Messages from the platform. Each person closes them for themselves. */
export function News({ items }: { items: NewsItem[] }) {
    const { send, busy } = useSend();
    return items.map((n) => (
        <Note key={n.id} tone={n.tone === 'wait' ? 'wait' : 'info'}>
            <div className="flex items-start justify-between gap-3">
                <div className="flex min-w-0 flex-col gap-1">
                    <b className="break-words">{n.title}</b>
                    <p className="break-words whitespace-pre-wrap">{n.body}</p>
                    {n.link && <p><More to={n.link} /></p>}
                </div>
                <button aria-label={`Close: ${n.title}`} className="min-h-11 flex-none px-2 font-semibold underline" disabled={busy} onClick={() => send({ path: `/news/${n.id}/read` })}>Close</button>
            </div>
        </Note>
    ));
}

export function OldNews() {
    const items = useGet<NewsItem[]>('/news').data;
    if (!items?.length) return null;
    return <Card title="News"><Rows>{items.map((n) => <Line key={n.id} title={n.title} text={<><span className="block whitespace-pre-wrap">{n.body}</span>{when(n.created_at)}{n.link && <span className="block"><More to={n.link} /></span>}</>} />)}</Rows></Card>;
}
