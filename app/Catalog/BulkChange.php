<?php

namespace App\Catalog;

use App\Approvals\Approvals;
use App\Models\ContentItem;
use App\Models\Product;
use App\Stores\Markets;
use App\Support\UserError;
use Illuminate\Support\Facades\DB;

/** One small change in the titles of many listings. No AI: what the preview shows is exactly what is sent. */
class BulkChange
{
    public const MOST = 200;

    private const LONGEST = 200;

    /** @param array{what: string, find?: ?string, text?: ?string, products: string, ids?: list<int>, stores?: list<int>} $c */
    public function preview(array $c): array
    {
        $text = trim($c['text'] ?? '');
        if ($c['what'] === 'end' && $text === '') {
            throw new UserError('Enter the words to add.');
        }
        $query = Product::with('store:id,name,mode,platform')->where('status', 'active')->whereHas('store', fn ($q) => $q->where('status', 'connected')->where('platform', '!=', 'web'))
            ->when($c['stores'] ?? [], fn ($q, $v) => $q->whereIn('store_id', $v))
            ->when($c['products'] === 'weak', fn ($q) => $q->where('score', '<', 50))
            ->when($c['products'] === 'chosen', fn ($q) => $q->whereIn('id', $c['ids'] ?? []))
            ->when($c['what'] === 'replace', fn ($q) => $q->whereLike('title', '%'.addcslashes($c['find'], '%_\\').'%'));
        $waiting = ContentItem::where('type', 'listing')->whereIn('status', ['review', 'approved'])->whereNotNull('product_id')->pluck('product_id')->flip();
        $rows = [];
        foreach ($query->orderBy('title')->limit(self::MOST)->get() as $p) {
            [$new, $problem] = $this->title($p, $c, $text);
            $problem ??= match (true) {
                $new === $p->title => 'Nothing changes', mb_strlen($new) > self::LONGEST => 'The title would be too long',
                isset($waiting[$p->id]) => 'A new text is already waiting', default => null,
            };
            if ($problem !== 'Nothing changes') {
                $rows[] = ['id' => $p->id, 'store' => $p->store->name, 'direct' => Markets::takes($p->store, 'texts'), 'now' => $p->title, 'after' => $problem ? null : $new, 'problem' => $problem];
            }
        }

        return ['rows' => $rows, 'most' => self::MOST];
    }

    /** @return array{0: string, 1: ?string} */
    private function title(Product $p, array $c, string $text): array
    {
        if ($c['what'] === 'replace') {
            return [trim(preg_replace('/\s+/u', ' ', str_ireplace($c['find'], $text, $p->title))), null];
        }
        if ($c['what'] === 'size') {
            $text = self::size($p);
            if (! $text) {
                return [$p->title, 'The size is not known'];
            }
        }

        return [str_contains(mb_strtolower($p->title), mb_strtolower($text)) ? $p->title : rtrim($p->title, ' ,').", {$text}", null];
    }

    /** Only what the shop or the owner says. Nothing is guessed. */
    private static function size(Product $p): ?string
    {
        foreach ($p->specs ?? [] as $s) {
            if (preg_match('/^(size|dimensions?|measurements?|length|volume|weight|capacity)\b/i', trim($s['name'] ?? '')) && trim($s['value'] ?? '') !== '' && mb_strlen($s['value']) <= 40) {
                return trim($s['value']);
            }
        }
        foreach ([...($p->facts ?? []), (string) $p->description] as $t) {
            if (preg_match('/\d+(?:[.,]\d+)?\s*(?:cm|mm|m|inch|inches|in)?\s*[x×]\s*\d+(?:[.,]\d+)?\s*(?:cm|mm|m|inches|inch|in)\b/iu', $t, $m)) {
                return trim($m[0]);
            }
        }

        return null;
    }

    /** @param list<int> $ids Rows the person left ticked */
    public function request(array $c, array $ids, Approvals $approvals, int $user): array
    {
        $rows = array_filter($this->preview($c)['rows'], fn ($r) => $r['after'] !== null && in_array($r['id'], $ids, true));
        if (! $rows) {
            throw new UserError('None of these listings can be changed any more. Look at the list again.');
        }
        DB::transaction(function () use ($rows, $approvals, $user) {
            foreach ($rows as $r) {
                // Empty fields leave the rest of the listing as it is.
                $item = ContentItem::create(['product_id' => $r['id'], 'type' => 'listing', 'title' => $r['after'], 'body' => '', 'meta' => ['bulk' => true], 'created_by' => $user])->refresh();
                $approvals->request($item, $user, 'Part of a change of many products.');
            }
        });

        return ['sent' => count($rows), 'files' => count(array_filter($rows, fn ($r) => ! $r['direct']))];
    }

    /** Approved titles for places without a direct connection. */
    public function rows(): iterable
    {
        $newest = ContentItem::where('type', 'listing')->where('status', 'approved')->whereHas('product.store', fn ($q) => $q->where('platform', '!=', 'web')->where(fn ($q) => $q->where('mode', 'file')->orWhereNotIn('platform', Markets::with('texts'))))->groupBy('product_id')->selectRaw('MAX(id)');
        foreach (ContentItem::with('product.store:id,name')->whereIn('id', $newest)->orderBy('id')->lazy(200) as $i) {
            yield [$i->product->store->name, $i->product->sku ?? $i->product->external_id, $i->title, $i->body ?: $i->product->description];
        }
    }
}
