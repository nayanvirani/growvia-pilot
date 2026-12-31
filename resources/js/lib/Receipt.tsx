import { useGet } from './api';
import { day, money } from './format';
import { method } from './payments';
import { Button, Load, Mut, Note, Row } from './ui';

type Data = {
    number: string; paid_on: string; voided: boolean; from: string; to: string; workspace: string; item: string; cycle: [string, string] | null;
    amount: string; currency: string; method: string; reference: string | null; support_email: string | null;
};

/** One printed page. The browser's own print window also saves it as a PDF. */
export function ReceiptPage({ path, back }: { path: string; back: string }) {
    const q = useGet<Data>(path);
    return (
        <main className="mx-auto flex max-w-3xl flex-col gap-5 p-4 md:p-8 print:max-w-none print:p-0">
            <div className="print:hidden"><Row><Button to={back}>Back</Button><Button kind="main" onClick={() => window.print()}>Print or save as PDF</Button></Row></div>
            <Load q={q}>
                {(r) => (
                    <article className="border-line flex flex-col gap-7 rounded-xl border bg-white p-6 md:p-10 print:border-0 print:p-0">
                        {r.voided && <Note tone="bad">This entry was voided. The receipt is no longer valid.</Note>}
                        <header className="flex flex-wrap items-start justify-between gap-6">
                            <p className="max-w-sm break-words whitespace-pre-wrap">{r.from}</p>
                            <div className="sm:text-right"><h1 className="text-3xl font-bold">Receipt</h1><p>{r.number}</p><p>Paid on {day(r.paid_on)}</p></div>
                        </header>
                        <section><h2 className="text-mut text-sm font-semibold">Received from</h2><p className="break-words whitespace-pre-wrap">{r.to}</p>{r.to !== r.workspace && <Mut small>Workspace: {r.workspace}</Mut>}</section>
                        <table className="w-full text-left">
                            <thead><tr className="border-edge border-b"><th scope="col" className="text-mut py-2.5 pr-3 text-sm font-semibold">For</th><th scope="col" className="text-mut py-2.5 text-right text-sm font-semibold">Amount</th></tr></thead>
                            <tbody><tr className="border-line border-b align-top"><td className="py-3 pr-3">{r.item}{r.cycle && <span className="text-mut block text-sm">{day(r.cycle[0])} to {day(r.cycle[1])}</span>}</td><td className="py-3 text-right whitespace-nowrap">{money(r.amount, r.currency)}</td></tr></tbody>
                            <tfoot><tr><th scope="row" className="py-3 pr-3">Total received</th><td className="py-3 text-right text-xl font-bold whitespace-nowrap">{money(r.amount, r.currency)}</td></tr></tfoot>
                        </table>
                        <p>Paid by {method(r.method)}{r.reference && <>, reference <span className="break-all">{r.reference}</span></>}</p>
                        {r.support_email && <Mut small>Questions about this receipt? {r.support_email}</Mut>}
                    </article>
                )}
            </Load>
        </main>
    );
}
