<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Picture;
use App\Models\Product;
use App\Pictures\Library;
use App\Pictures\Pictures;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

/** Every picture of the workspace in one place. */
class FileController extends Controller
{
    public function __construct(private Library $library) {}

    public function index(Request $request)
    {
        $f = $request->validate(['show' => 'nullable|in:all,own,ai,ending', 'search' => 'nullable|string|max:100']);

        return $this->library->list($f['show'] ?? 'all', $f['search'] ?? null) + ['can_make' => Pictures::ready(), 'picture_credits' => (int) config('growvia.ai.picture_credits')];
    }

    /** A banner from an idea in words. */
    public function banner(Request $request, Pictures $pictures, TenantContext $context)
    {
        $data = $request->validate(['idea' => 'required|string|min:5|max:500', 'shape' => 'required|in:wide,square,tall', 'product_id' => 'nullable|integer']);
        set_time_limit(300);

        return response()->json($pictures->banner($context->id(), $data['idea'], $data['shape'], isset($data['product_id']) ? Product::findOrFail($data['product_id']) : null)->only(['id']), 201);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['file' => 'required|file|max:8192|mimetypes:image/jpeg,image/png,image/webp', 'crop' => 'nullable|boolean'] + $this->rules(), ['file.*' => 'Use a JPG, PNG or WebP picture of up to 8 MB.']);

        return response()->json($this->library->add($request->file('file')->get(), (bool) ($data['crop'] ?? false), array_diff_key($data, ['file' => 1, 'crop' => 1]))->only(['id']), 201);
    }

    public function update(Request $request, Picture $picture)
    {
        $picture->update($request->validate($this->rules()));

        return response()->noContent();
    }

    public function destroy(Picture $picture)
    {
        $this->library->delete($picture);

        return response()->noContent();
    }

    private function rules(): array
    {
        return ['name' => 'required|string|max:190', 'maker' => 'nullable|string|max:190', 'rights' => 'required|in:own,allowed,limited', 'rights_note' => 'nullable|string|max:300', 'rights_until' => 'nullable|date_format:Y-m-d'];
    }
}
