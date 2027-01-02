<?php

namespace App\Growth;

use App\Catalog\Prices;
use App\Models\Document;
use App\Models\Product;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\UserError;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** Invoices and offers: read by fixed rules, checked by a person, then used for the cost of products. */
class Documents
{
    private const PAGES = 20;

    private const LETTERS = 200_000;

    /** The text of an uploaded file, in the order it stands on the page. */
    public static function text(UploadedFile $file): string
    {
        if (strtolower($file->getClientOriginalExtension()) !== 'pdf') {
            return Knowledge::text($file);
        }
        $tool = (new ExecutableFinder)->find('pdftotext');
        if (! $tool) {
            throw new UserError('PDF files cannot be read on this server yet. Your provider has to install “poppler-utils”. Until then use Word or text.');
        }
        // A list of arguments, no shell: the name of a file can never become a command.
        $run = new Process([$tool, '-layout', '-nopgbrk', '-enc', 'UTF-8', '-l', (string) self::PAGES, $file->getRealPath(), '-'], timeout: 20);
        try {
            $run->run();
        } catch (ProcessTimedOutException) {
            throw new UserError('This PDF takes too long to read. Save it again with fewer pages.');
        }
        if (! $run->isSuccessful()) {
            throw new UserError('This PDF could not be opened. Is it locked with a password?');
        }
        $text = mb_substr(mb_scrub($run->getOutput()), 0, self::LETTERS);
        if (mb_strlen(trim($text)) < 20) {
            throw new UserError('There is no text in this PDF. It is probably a scan or a photo. Type in the figures by hand.');
        }

        return $text;
    }

    public function add(UploadedFile $file, string $kind, Tenant $tenant, ?int $user): Document
    {
        $read = Paper::read(self::text($file), Prices::rules($tenant)['currency']);
        if (! $read['lines'] && $read['total'] === null) {
            throw new UserError('We found no products and no total in this file. Is it an invoice or an offer?');
        }
        $read['lines'] = $this->match($read['lines']);
        $d = Document::create($read + ['kind' => $kind, 'name' => mb_substr($file->getClientOriginalName(), 0, 200), 'user_id' => $user]);
        Audit::log('document.read', $d->name);

        return $d;
    }

    /** Only the same name or SKU is taken over by itself. Everything else a person chooses. */
    private function match(array $lines): array
    {
        $key = fn (?string $s) => mb_strtolower(trim((string) $s));
        $products = Product::where('status', 'active')->limit(5000)->get(['id', 'title', 'sku']);
        $names = $products->groupBy(fn ($p) => $key($p->title))->filter(fn ($g) => $g->count() === 1)->map(fn ($g) => $g[0]->id);
        $skus = $products->filter(fn ($p) => $p->sku)->groupBy(fn ($p) => $key($p->sku))->filter(fn ($g) => $g->count() === 1)->map(fn ($g) => $g[0]->id);

        return array_map(fn ($l) => ['product_id' => $names[$key($l['name'])] ?? $skus[$key($l['name'])] ?? null] + $l, $lines);
    }

    /** What would be different with these costs. Arithmetic only. @return list<array> */
    public function effect(Document $d, Tenant $tenant): array
    {
        $rules = Prices::rules($tenant);
        $products = Product::whereIn('id', array_filter(array_column($d->lines, 'product_id')))->get()->keyBy('id');
        $rows = [];
        foreach ($d->lines as $i => $l) {
            $p = $products[$l['product_id'] ?? 0] ?? null;
            if (! $p) {
                continue;
            }
            $same = $p->currency === $rules['currency'] && $d->currency === $rules['currency'];
            $left = fn ($cost) => $cost !== null && $p->price > 0 && $tenant->pricing !== null && $same ? round(Prices::left((float) $p->price, (float) $cost, $rules), 2) : null;
            $rows[] = ['line' => $i, 'product' => $p->only(['id', 'title']), 'cost' => $p->unit_cost === null ? null : (float) $p->unit_cost, 'new' => (float) $l['price'], 'left' => $left($p->unit_cost), 'left_new' => $left($l['price']), 'currency' => $d->currency, 'same' => $same];
        }

        return $rows;
    }

    public function change(Document $d, array $data): Document
    {
        $this->assertOpen($d);
        $doubts = array_values(array_diff($d->doubts ?? [], array_keys($data))); // Somebody looked at it.
        $d->update($data + ['doubts' => $doubts]);

        return $d;
    }

    /** Takes over the costs of an invoice. An offer changes nothing: it is only kept to compare. */
    public function use(Document $d, Tenant $tenant, bool $costs): int
    {
        $this->assertOpen($d);
        if ($d->doubts) {
            throw new UserError('Please check what is marked first. Press “Correct it”, look at it and save.');
        }

        return DB::transaction(function () use ($d, $tenant, $costs) {
            $n = 0;
            foreach ($costs && $d->kind === 'invoice' ? $this->effect($d, $tenant) : [] as $r) {
                if ($r['same']) {
                    Product::whereKey($r['product']['id'])->update(['unit_cost' => $r['new']]);
                    $n++;
                }
            }
            $d->update(['status' => 'used']);
            Audit::log('document.used', $d->name, ['costs' => $n]);

            return $n;
        });
    }

    private function assertOpen(Document $d): void
    {
        if ($d->status !== 'check') {
            throw new UserError('This document is already used. Delete it and upload it again to change it.');
        }
    }
}
