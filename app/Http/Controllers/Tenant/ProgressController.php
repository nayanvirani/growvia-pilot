<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Reports\Progress;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

/** Figures from before the customer started, next to those of now. */
class ProgressController extends Controller
{
    private const FIGURE = 'nullable|numeric|min:0|max:999999999999';

    public function __construct(private TenantContext $context) {}

    public function show()
    {
        return $this->progress()->overview();
    }

    public function plan(Request $request)
    {
        $data = $request->validate(['start' => 'required|date_format:Y-m', 'currency' => 'required|string|size:3|alpha:ascii|uppercase', ...$this->figures('targets')]);
        $this->progress()->plan($data);

        return $this->progress()->overview();
    }

    public function month(Request $request, string $month)
    {
        $this->progress()->type($month, $request->validate($this->figures('figures'))['figures'] ?? []);

        return $this->progress()->overview();
    }

    private function progress(): Progress
    {
        return new Progress($this->context->tenant());
    }

    private function figures(string $key): array
    {
        return [$key => 'present|array:'.implode(',', Progress::FIGURES), ...array_fill_keys(array_map(fn ($f) => "{$key}.{$f}", Progress::FIGURES), self::FIGURE)];
    }
}
