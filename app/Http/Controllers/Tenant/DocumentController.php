<?php

namespace App\Http\Controllers\Tenant;

use App\Growth\Documents;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\Product;
use App\Support\Audit;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Invoices and offers from suppliers. */
class DocumentController extends Controller
{
    public function __construct(private Documents $documents, private TenantContext $context) {}

    public function index()
    {
        return ['today' => $this->today(), 'page' => Document::latest('id')->paginate(20, ['id', 'kind', 'name', 'status', 'supplier', 'total', 'currency', 'due_on', 'paid_on', 'created_at'])];
    }

    public function show(Document $document)
    {
        $chosen = array_filter(array_column($document->lines, 'product_id'));
        $products = Product::where('status', 'active')->orderBy('title')->limit(1000)->get(['id', 'title'])->concat(Product::whereIn('id', $chosen)->get(['id', 'title']))->unique('id')->values();

        return ['document' => $document, 'effect' => $this->documents->effect($document, $this->context->tenant()), 'products' => $products, 'today' => $this->today()];
    }

    private function today(): string
    {
        return now($this->context->tenant()->timezone)->toDateString();
    }

    public function store(Request $request)
    {
        $data = $request->validate(['file' => 'required|file|max:8192|extensions:pdf,docx,txt', 'kind' => 'required|in:invoice,offer'], ['file.extensions' => 'Use a PDF, a Word file (.docx) or a text file.']);

        return response()->json(['id' => $this->documents->add($data['file'], $data['kind'], $this->context->tenant(), $request->user()->id)->id], 201);
    }

    public function update(Request $request, Document $document)
    {
        $money = 'nullable|numeric|between:0,999999999999';
        $data = $request->validate([
            'supplier' => 'required|string|max:150', 'number' => 'nullable|string|max:60', 'currency' => 'required|string|size:3|alpha', 'tax' => $money, 'total' => $money, 'dated_on' => 'nullable|date', 'due_on' => 'nullable|date',
            'lines' => 'present|array|max:100', 'lines.*.name' => 'required|string|max:200', 'lines.*.quantity' => 'required|numeric|between:0.001,99999999', 'lines.*.price' => 'required|numeric|between:0,9999999999',
            'lines.*.product_id' => ['nullable', 'integer', Rule::exists('products', 'id')->where('tenant_id', $this->context->id())],
        ]);
        $data['currency'] = strtoupper($data['currency']);
        $data['lines'] = array_map(fn ($l) => ['name' => $l['name'], 'quantity' => (float) $l['quantity'], 'price' => (float) $l['price'], 'total' => round($l['quantity'] * $l['price'], 2), 'product_id' => $l['product_id'] ?? null], array_values($data['lines']));

        return $this->show($this->documents->change($document, $data + ['tax' => null, 'total' => null, 'dated_on' => null, 'due_on' => null]));
    }

    public function use(Request $request, Document $document)
    {
        return ['changed' => $this->documents->use($document, $this->context->tenant(), $request->boolean('costs'))];
    }

    public function paid(Request $request, Document $document)
    {
        $document->update(['paid_on' => $request->boolean('paid') ? $this->today() : null]);
        Audit::log($document->paid_on ? 'document.paid' : 'document.not_paid', $document->name);

        return response()->noContent();
    }

    public function destroy(Document $document)
    {
        $document->delete();
        Audit::log('document.deleted', $document->name);

        return response()->noContent();
    }
}
