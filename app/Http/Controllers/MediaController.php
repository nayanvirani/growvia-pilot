<?php

namespace App\Http\Controllers;

use App\Models\Picture;
use Illuminate\Support\Facades\Storage;

/** Pictures have to be public, because Facebook, Pinterest and mail programs fetch them. */
class MediaController extends Controller
{
    public function __invoke(string $token, string $size)
    {
        $picture = Picture::acrossTenants()->where('token', $token)->first();
        abort_unless($picture && in_array($size, $picture->sizes, true) && Storage::exists($picture->path($size)), 404);

        return Storage::response($picture->path($size), null, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'public, max-age=31536000, immutable', 'X-Content-Type-Options' => 'nosniff']);
    }
}
