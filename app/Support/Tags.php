<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/** Short words a team puts on companies and products to find them again. Never sent to a shop or to an AI. */
class Tags
{
    public const MOST = 20;

    public const LONG = 40;

    /** For a form. */
    public const RULES = ['tags' => 'present|array|max:'.self::MOST, 'tags.*' => 'string|max:'.self::LONG];

    /** "Fair" and "fair" are the same tag. The first spelling stays. @return list<string>|null */
    public static function clean(array $tags): ?array
    {
        $out = [];
        foreach ($tags as $tag) {
            $tag = mb_substr(trim(preg_replace('/[\s,]+/u', ' ', (string) $tag)), 0, self::LONG);
            if ($tag !== '') {
                $out[mb_strtolower($tag)] ??= $tag;
            }
        }

        return array_slice(array_values($out), 0, self::MOST) ?: null;
    }

    /** Whether the tag was new and there was room for it. */
    public static function add(Model $to, string $tag): bool
    {
        $before = $to->tags ?? [];
        $after = self::clean([...$before, $tag]) ?? [];
        if (count($after) <= count($before)) {
            return false;
        }
        $to->update(['tags' => $after]);

        return true;
    }

    /** Every tag in use, for a filter. @param class-string<Model> $model @return list<string> */
    public static function used(string $model): array
    {
        return $model::whereNotNull('tags')->limit(5000)->pluck('tags')->flatten()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->take(200)->values()->all();
    }
}
