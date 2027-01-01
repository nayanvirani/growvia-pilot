<?php

namespace App\Http\Controllers\Tenant;

use App\Catalog\Keywords;
use App\Growth\SearchWords;
use App\Http\Controllers\Controller;
use App\Models\Keyword;
use App\Models\Product;
use Illuminate\Http\Request;

/** The words buyers use, and whether the products use them too. */
class KeywordController extends Controller
{
    public function index(Request $request)
    {
        $f = $request->validate(['show' => 'nullable|in:hidden', 'search' => 'nullable|string|max:100']);
        $page = Keyword::where('hidden', ($f['show'] ?? null) === 'hidden')->when($f['search'] ?? null, fn ($q, $v) => $q->whereLike('word', "%{$v}%"))
            ->latest('id')->paginate(20, ['id', 'word', 'theme', 'hidden', 'research_project_id']);
        Keywords::use($page->getCollection());
        SearchWords::addTo($page->getCollection());

        return ['page' => $page, 'products' => Product::where('status', 'active')->count(), 'hidden' => Keyword::where('hidden', true)->count()];
    }

    /** What people typed into Google. */
    public function google(Request $request, SearchWords $words)
    {
        return $words->overview($request->validate(['show' => 'nullable|in:words,chances,pages', 'search' => 'nullable|string|max:100']));
    }

    public function store(Request $request)
    {
        $data = $request->validate(['words' => 'required|array|min:1|max:50', 'words.*' => 'string|max:120']);

        return response()->json(['added' => Keywords::add($data['words'])], 201);
    }

    public function update(Request $request, Keyword $keyword)
    {
        $keyword->update($request->validate(['hidden' => 'required|boolean']));

        return $keyword;
    }
}
