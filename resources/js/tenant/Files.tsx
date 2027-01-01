import { useState } from 'react';
import { Link } from 'react-router-dom';
import { search, useGet, useSend } from '../lib/api';
import { ask, toast } from '../lib/feedback';
import { useForm } from '../lib/form';
import { day, many, number } from '../lib/format';
import { Area, Button, Card, Check, Field, Files as FileField, Load, Mut, Note, Out, Page, Pager, Pill, Row, Select, Tabs, type Paged } from '../lib/ui';
import { useMe } from './me';
import { PickProduct } from './shared';

type Picture = { id: number; source: 'ai' | 'photo'; name: string | null; prompt: string | null; maker: string | null; rights: string | null; rights_note: string | null; rights_until: string | null; over: boolean; created_at: string; content_item_id: number | null; sizes: Record<string, string> };
type Data = { ending: number; can_make: boolean; picture_credits: number; page: Paged<Picture> };
const SHOW: [string, string][] = [['all', 'All'], ['own', 'Your pictures'], ['ai', 'Made by AI'], ['ending', 'Permission ends']];
const RIGHTS: [string, string][] = [['own', 'We made it. We may use it everywhere'], ['allowed', 'Somebody else made it and allowed us to use it'], ['limited', 'Only for some places or for some time']];
const SIZE: Record<string, string> = { '1080x1080': 'Square post', '1080x1350': 'Tall post', '1080x1920': 'Story', '1000x1500': 'Pin', '1200x630': 'Link and e-mail' };
const title = (p: Picture) => p.name ?? p.prompt ?? (p.source === 'ai' ? 'AI picture' : 'Photo');
const seen = (p: Picture) => p.sizes['1080x1080'] ?? Object.values(p.sizes)[0];

/** Phones make very large photos. The largest size we need is 1920, so the rest is not sent. */
async function smaller(file: File): Promise<Blob> {
    try {
        const image = await createImageBitmap(file);
        const scale = Math.min(1, 2200 / Math.max(image.width, image.height));
        const canvas = Object.assign(document.createElement('canvas'), { width: Math.round(image.width * scale), height: Math.round(image.height * scale) });
        const pen = canvas.getContext('2d')!;
        pen.fillStyle = '#fff';
        pen.fillRect(0, 0, canvas.width, canvas.height);
        pen.drawImage(image, 0, 0, canvas.width, canvas.height);
        return (await new Promise<Blob | null>((done) => canvas.toBlob(done, 'image/jpeg', 0.9))) ?? file;
    } catch {
        return file;
    }
}

export function FileList() {
    const { can } = useMe();
    const edit = can('content.write');
    const [show, setShow] = useState('all');
    const [words, setWords] = useState('');
    const [page, setPage] = useState(1);
    const [adding, setAdding] = useState(false);
    const [making, setMaking] = useState(false);
    const q = useGet<Data>(`/files${search({ show, search: words.trim(), page })}`);
    return (
        <Page title="Files" lead="Every picture in one place, with who made it and where it may be used." actions={edit && !adding && !making && <><Button onClick={() => setMaking(true)}>{q.data?.can_make ? `Make a banner, ${many(q.data.picture_credits, 'credit')}` : 'Make a banner'}</Button><Button kind="main" onClick={() => setAdding(true)}>Upload a picture</Button></>}>
            <Tabs items={[['Texts', '/studio'], ['Calendar', '/studio/calendar'], ['Brand voice', '/studio/brand'], ['Files', '/studio/files', true], ['Word list', '/studio/words']]} />
            {adding && <Card title="Upload a picture" action={<Button onClick={() => setAdding(false)}>Cancel</Button>}><Details done={() => setAdding(false)} /></Card>}
            {making && <Banner ready={!!q.data?.can_make} credits={q.data?.picture_credits ?? 0} done={() => setMaking(false)} />}
            <Row>{SHOW.map(([key, name]) => <Button key={key} kind={key === show ? 'main' : 'plain'} onClick={() => { setShow(key); setPage(1); }}>{key === 'ending' && q.data?.ending ? `${name} (${number(q.data.ending)})` : name}</Button>)}</Row>
            <Field label="Search" value={words} onValue={(v: string) => { setWords(v); setPage(1); }} placeholder="Name, maker or description" />
            <Load q={q}>
                {(d) => (
                    <>
                        {d.page.data.length ? <ul className="grid gap-4" style={{ gridTemplateColumns: 'repeat(auto-fill, minmax(min(260px, 100%), 1fr))' }}>{d.page.data.map((p) => <One key={p.id} p={p} edit={edit} />)}</ul> : <Card><Mut>{show === 'all' && !words ? 'No pictures yet. Upload one, or let the agent make one inside a post.' : 'Nothing here.'}</Mut></Card>}
                        <Pager page={d.page} go={setPage} />
                        <Mut small>Pictures of your products stay in your shop. You find them on the page of each product.</Mut>
                    </>
                )}
            </Load>
        </Page>
    );
}

function Banner({ ready, credits, done }: { ready: boolean; credits: number; done: () => void }) {
    const { send, busy, errors } = useSend();
    const f = useForm({ idea: '', shape: 'wide' }, errors);
    const [product, setProduct] = useState<{ id: number; title: string } | null>(null);
    return (
        <Card title="Make a banner" action={<Button onClick={done}>Cancel</Button>}>
            {!ready ? <Note>AI pictures are not set up yet. Your provider can switch them on. Until then, upload a picture of your own.</Note> : (
                <form className="flex flex-col gap-4" onSubmit={f.submit((v) => send({ path: '/files/banner', body: { ...v, product_id: product?.id ?? null }, say: 'Your banner is ready', then: done }))}>
                    <Area label="What should it show?" rows={2} {...f.at('idea')} required placeholder="A table set for a family dinner in warm evening light" hint="One part stays calm, so that you can put words there. The AI does not write on it, because it makes spelling mistakes." />
                    <Select label="Shape" {...f.at('shape')} options={[['wide', 'Wide: top of a page, e-mail or link'], ['square', 'Square: post'], ['tall', 'Tall: story or Pin']]} />
                    {product ? <Row><span>About <b>{product.title}</b></span><Button onClick={() => setProduct(null)}>Remove</Button></Row> : <details><summary className="link min-h-8 w-fit">Is it about one product?</summary><div className="pt-3"><PickProduct pick={setProduct} busy={busy} action="Choose" /></div></details>}
                    <Row><Button submit kind="main" busy={busy}>Make it</Button><Mut small>Uses {many(credits, 'AI credit')} and can take a minute. You get them back if it does not work. Your product may look different on it, so check it before you use it.</Mut></Row>
                </form>
            )}
        </Card>
    );
}

function One({ p, edit }: { p: Picture; edit: boolean }) {
    const [open, setOpen] = useState(false);
    const { send, busy } = useSend();
    const remove = async () => { if ((await ask({ title: 'Delete this picture?', text: 'Every size is deleted. This cannot be undone.', action: 'Delete', danger: true })) !== null) send({ method: 'DELETE', path: `/files/${p.id}`, say: 'Deleted' }); };
    return (
        <li className="border-line flex min-w-0 flex-col gap-3 rounded-xl border bg-white p-4">
            <img src={seen(p)} alt={title(p)} loading="lazy" className="bg-ground aspect-square w-full rounded-lg object-contain" />
            <b className="line-clamp-2 [overflow-wrap:anywhere]">{title(p)}</b>
            <Row><Pill tone={p.source === 'ai' ? 'info' : 'off'}>{p.source === 'ai' ? 'Made by AI' : 'Your picture'}</Pill>{p.over ? <Pill tone="bad">Permission ended</Pill> : p.rights_until && <Pill tone="wait">Until {day(p.rights_until)}</Pill>}</Row>
            <Mut small>{[p.maker && `By ${p.maker}`, p.rights_note ?? (p.source === 'ai' ? null : p.rights === null ? 'Nobody said yet where it may be used' : p.rights === 'own' ? 'May be used everywhere' : p.rights === 'allowed' ? 'Used with permission' : null), day(p.created_at)].filter(Boolean).join('. ')}</Mut>
            <details><summary className="min-h-8 font-semibold">{many(Object.keys(p.sizes).length, 'size')}</summary><ul className="flex flex-col gap-1.5 pt-2">{Object.entries(p.sizes).map(([size, url]) => <li key={size}><Out to={url}>{SIZE[size] ?? size}</Out> <span className="text-mut text-sm">{size.replace('x', ' × ')}</span></li>)}</ul></details>
            {p.content_item_id && <Link className="link" to={`/studio/${p.content_item_id}`}>Open its text</Link>}
            {edit && (open ? <Details p={p} done={() => setOpen(false)} /> : <Row><Button onClick={() => setOpen(true)} label={`Change ${title(p)}`}>Change</Button><Button kind="danger" busy={busy} onClick={() => void remove()} label={`Delete ${title(p)}`}>Delete</Button></Row>)}
        </li>
    );
}

function Details({ p, done }: { p?: Picture; done: () => void }) {
    const { send, busy, errors } = useSend();
    const [file, setFile] = useState<File | null>(null);
    const [crop, setCrop] = useState(false);
    const f = useForm({ name: p ? title(p).slice(0, 190) : '', maker: p?.maker ?? '', rights: p?.rights ?? 'own', rights_note: p?.rights_note ?? '', rights_until: p?.rights_until ?? '' }, errors);
    const save = async () => {
        const data = Object.fromEntries(Object.entries(f.values).filter(([k, v]) => v !== '' && !(f.values.rights === 'own' && ['rights_note', 'rights_until'].includes(k))));
        if (p) return send({ method: 'PUT', path: `/files/${p.id}`, body: { maker: null, rights_note: null, rights_until: null, ...data }, say: 'Saved', then: done });
        if (!file) return toast('Choose a picture first.', 'bad');
        const body = new FormData();
        body.append('file', await smaller(file), 'picture.jpg');
        body.append('crop', crop ? '1' : '0');
        for (const [k, v] of Object.entries(data)) body.append(k, v);
        send({ path: '/files', body, say: 'Ready in every size', then: done });
    };
    return (
        <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); void save(); }}>
            {!p && <FileField label="Picture" accept="image/jpeg,image/png,image/webp" error={errors.file} hint="JPG, PNG or WebP. You get it in every size your channels need." onFile={(x) => { setFile(x); if (x && !f.values.name) f.set('name', x.name.replace(/\.\w+$/, '').slice(0, 190)); }} />}
            <Field label="Name" {...f.at('name')} required />
            <Field label="Who made it?" {...f.at('maker')} placeholder="Our own photo, or the name of the photographer" />
            <Select label="May you use it?" {...f.at('rights')} options={RIGHTS} />
            {f.values.rights !== 'own' && <><Field label="Where may it be used?" {...f.at('rights_note')} placeholder="Only Instagram and our shop" /><Field label="Until when?" type="date" {...f.at('rights_until')} hint="Afterwards it cannot be put into new texts. Leave it empty if there is no end." /></>}
            {!p && <Check label="Fill the whole size" hint="Cuts off the edges. Without it the whole picture is shown on white." value={crop} onValue={setCrop} />}
            <Row><Button submit kind="main" busy={busy}>{p ? 'Save' : 'Upload'}</Button>{p && <Button onClick={done}>Cancel</Button>}</Row>
        </form>
    );
}

/** In the editor of a text. */
export function PickFile({ pick, busy }: { pick: (id: number) => void; busy: boolean }) {
    const [open, setOpen] = useState(false);
    const q = useGet<Data>(open ? '/files' : null);
    if (!open) return <Button onClick={() => setOpen(true)}>Choose from your files</Button>;
    return (
        <Load q={q}>
            {(d) => {
                const list = d.page.data.filter((p) => !p.over);
                return list.length ? <div className="grid grid-cols-3 gap-2">{list.map((p) => <button key={p.id} type="button" disabled={busy} onClick={() => pick(p.id)} aria-label={`Use ${title(p)}`} className="border-line hover:border-blue overflow-hidden rounded-lg border"><img src={seen(p)} alt="" loading="lazy" className="aspect-square w-full object-cover" /></button>)}</div> : <Note>No pictures yet. <Link className="font-bold underline" to="/studio/files">Upload one</Link></Note>;
            }}
        </Load>
    );
}
