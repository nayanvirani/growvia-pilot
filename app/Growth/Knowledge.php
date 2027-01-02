<?php

namespace App\Growth;

use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Catalog\Facts;
use App\Models\Product;
use App\Models\ShopFact;
use App\Support\Audit;
use App\Support\UserError;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use ZipArchive;

/** What is true for the whole shop. Texts use only facts a person confirmed. */
class Knowledge
{
    /** Topic => name and the question to ask when nothing is known. */
    public const TOPICS = [
        'shipping' => ['Shipping', 'How long does delivery take, and what does it cost?'],
        'returns' => ['Returns', 'Can buyers send something back? How long, and who pays?'],
        'materials' => ['Materials and making', 'What are your products made of, and how?'],
        'care' => ['Care', 'How should buyers clean or look after your products?'],
        'warranty' => ['Warranty', 'Do you give a warranty? For how long?'],
        'wholesale' => ['Orders for companies', 'From how many pieces do companies buy? Are there samples?'],
        'other' => ['Other', 'What else should buyers know?'],
    ];

    /** What a fact is for: texts use facts, plans and answers use goals and decisions. */
    public const KINDS = ['fact', 'goal', 'decision'];

    /** After so many days a person is asked whether a fact is still true. */
    private const OLD = 330;

    private const MOST = 60;

    private const LETTERS = 20000;

    public function __construct(private AiRouter $ai, private Prompts $prompts) {}

    /** For every text the AI writes. @return list<string> */
    public static function confirmed(): array
    {
        return self::valid()->where('kind', 'fact')->whereNull('product_id')->orderBy('topic')->limit(self::MOST)->pluck('text')->all();
    }

    /** What the owner wants and has decided, for plans and answers. Never for texts that buyers read. @return list<string> */
    public static function aims(): array
    {
        return self::valid()->whereIn('kind', ['goal', 'decision'])->latest('confirmed_at')->limit(20)->get(['kind', 'text', 'good_until'])
            ->map(fn ($f) => ucfirst($f->kind).": {$f->text}".($f->good_until ? " (until {$f->good_until->toDateString()})" : ''))->all();
    }

    private static function valid(): Builder
    {
        return ShopFact::where('status', 'confirmed')->where(fn ($q) => $q->whereNull('good_until')->orWhere('good_until', '>=', now()->toDateString()));
    }

    /** Facts a person should look at again: over, or confirmed long ago. @return list<int> */
    public static function old(): array
    {
        return ShopFact::where('status', 'confirmed')->where(fn ($q) => $q->where('good_until', '<', now()->toDateString())->orWhere('confirmed_at', '<', now()->subDays(self::OLD)))->pluck('id')->all();
    }

    public function save(string $topic, string $text, ?ShopFact $fact = null, array $more = []): ShopFact
    {
        if (! $fact && ShopFact::count() >= 300) {
            throw new UserError('There are 300 facts already. Delete some that you do not need.');
        }
        $data = ['topic' => $topic, 'text' => $text, 'status' => 'confirmed', 'confirmed_by' => auth()->user()?->name, 'confirmed_at' => now()] + $more;
        if ($fact?->product_id && $product = Product::find($fact->product_id)) {
            // Belongs to one product, so it is remembered there, and the next text about it can use it.
            Facts::save($product, [...Facts::without($product->facts, $fact->text ? [$this->line($fact, $fact->text)] : []), $this->line($fact, $text)], $product->not_true ?? []);
        }
        $fact ? $fact->update($data) : $fact = ShopFact::create($data + ['source' => 'Typed in']);
        Audit::log('fact.confirmed', self::TOPICS[$topic][0]);

        return $fact;
    }

    private function line(ShopFact $fact, string $text): string
    {
        return $fact->question ? "{$fact->question} {$text}" : $text;
    }

    /**
     * What the AI read somewhere. It waits for a person, and it never replaces what is already known about the topic.
     *
     * @param  list<array{topic: string, text: string}>  $facts
     */
    public static function suggest(array $facts, string $source): int
    {
        $known = ShopFact::whereNotNull('text')->pluck('text')->map(mb_strtolower(...))->all();
        $added = 0;
        foreach (array_slice($facts, 0, 15) as $f) {
            $text = mb_substr(trim($f['text']), 0, 600);
            if ($text === '' || in_array(mb_strtolower($text), $known, true)) {
                continue;
            }
            ShopFact::create(['topic' => isset(self::TOPICS[$f['topic']]) ? $f['topic'] : 'other', 'text' => $text, 'status' => 'check', 'source' => mb_substr($source, 0, 250)]);
            $known[] = mb_strtolower($text);
            $added++;
        }

        return $added;
    }

    /** Questions that came up while a product text was written. @param list<string> $questions */
    public static function wonder(Product $product, array $questions): void
    {
        $room = 20 - ShopFact::where('status', 'asked')->count();
        foreach (array_slice(array_filter(array_map(trim(...), $questions)), 0, min(2, max(0, $room))) as $q) {
            ShopFact::firstOrCreate(['product_id' => $product->id, 'question' => mb_substr($q, 0, 300)], ['topic' => 'other', 'status' => 'asked', 'source' => 'Came up while writing']);
        }
    }

    /** Reads a text or a file and keeps what it says as facts to check. */
    public function read(string $text, string $source): int
    {
        $text = trim(preg_replace('/[ \t]+/u', ' ', mb_scrub($text)));
        if (mb_strlen($text) < 20) {
            throw new UserError('There is too little text to read.');
        }

        return self::suggest($this->ai->run($this->prompts->facts(mb_substr($text, 0, self::LETTERS), array_map(fn ($t) => $t[0], self::TOPICS)))->data['facts'], $source);
    }

    public static function text(UploadedFile $file): string
    {
        if (strtolower($file->getClientOriginalExtension()) !== 'docx') {
            return (string) file_get_contents($file->getRealPath());
        }
        $zip = new ZipArchive;
        if ($zip->open($file->getRealPath(), ZipArchive::RDONLY) !== true || ! $in = $zip->getStream('word/document.xml')) {
            throw new UserError('This Word file could not be read. Save it again, or paste the text.');
        }
        // A small file can unpack to a huge one, so only the first part is read.
        $xml = stream_get_contents($in, 3_000_000);
        fclose($in);
        $zip->close();

        return html_entity_decode(strip_tags(str_replace(['</w:p>', '</w:tc>'], ["\n", ' '], $xml)), ENT_QUOTES | ENT_XML1);
    }
}
