<?php

namespace App\Studio;

use App\Models\Approval;
use App\Models\ContentItem;
use App\Support\UserError;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** The film for a video script. It arrives in small parts, waits here and is deleted once it is online. */
class Videos
{
    /** Small enough for every usual server limit. */
    public const PART = 4_000_000;

    /** Films that may wait in one workspace at the same time. */
    private const WAITING = 5;

    /** @return bool Whether the file is complete now */
    public function part(ContentItem $item, string $bytes, int $start, int $total, string $name): bool
    {
        $max = (int) config('growvia.youtube.max_mb');
        if ($total > $max * 1_048_576) {
            throw new UserError("This file is too large. At most {$max} MB are possible.");
        }
        if ($bytes === '' || strlen($bytes) > self::PART || $start + strlen($bytes) > $total) {
            throw new UserError('The file did not arrive. Choose it again.');
        }
        $this->assertFree($item);
        if (($item->meta['film']['status'] ?? '') === 'making') {
            throw new UserError('An AI film is being made for this script. Wait until it is ready.');
        }
        $part = "videos/{$item->tenant_id}/{$item->id}.part";
        if ($start === 0) {
            if (! self::mime($bytes)) {
                throw new UserError('This is not a video we can use. Choose an MP4, MOV or WebM file.');
            }
            $this->assertRoom($item);
            Storage::put($part, $bytes);
        } else {
            // Two uploads of the same film at once would mix their parts.
            $file = Storage::exists($part) ? fopen(Storage::path($part), 'r+b') : null;
            if (! $file || ! flock($file, LOCK_EX) || fstat($file)['size'] !== $start) {
                throw new UserError('The upload was interrupted. Choose the file again.');
            }
            fseek($file, 0, SEEK_END);
            $written = fwrite($file, $bytes);
            fclose($file);
            if ($written !== strlen($bytes)) {
                throw new UserError('The video could not be saved. Try again later.');
            }
        }
        if ($start + strlen($bytes) < $total) {
            return false;
        }
        $token = Str::random(40);
        $file = fopen(Storage::path($part), 'rb');
        $mime = self::mime((string) fread($file, 4096));
        fclose($file);
        $this->forget($item);
        Storage::move($part, "videos/{$item->tenant_id}/{$token}");
        $old = $item->meta['video'] ?? [];
        $item->update(['meta' => ['video' => ['file' => $token, 'name' => mb_substr(basename($name), 0, 120), 'size' => $total, 'mime' => $mime, 'privacy' => $old['privacy'] ?? 'public', 'kids' => $old['kids'] ?? null, 'synthetic' => empty($old['ai']) && ($old['synthetic'] ?? false)]] + ($item->meta ?? []), 'questions' => self::withoutFilm($item)]);

        return true;
    }

    public function assertRoom(ContentItem $item): void
    {
        if (ContentItem::where('type', 'video_script')->where('status', '!=', 'published')->whereKeyNot($item->id)->whereNotNull('meta->video->file')->count() >= self::WAITING) {
            throw new UserError('Five videos are already waiting here. Publish or remove one first.');
        }
    }

    /** A film made by AI. It always says so, also on YouTube. */
    public function keep(ContentItem $item, string $bytes, string $name): void
    {
        $this->assertFree($item);
        $token = Str::random(40);
        Storage::put("videos/{$item->tenant_id}/{$token}", $bytes) ?: throw new UserError('The film could not be saved. Try again later.');
        $this->forget($item);
        $old = $item->meta['video'] ?? [];
        $item->update(['meta' => ['video' => ['file' => $token, 'name' => $name, 'size' => strlen($bytes), 'mime' => self::mime(substr($bytes, 0, 4096)), 'privacy' => $old['privacy'] ?? 'public', 'kids' => $old['kids'] ?? null, 'synthetic' => true, 'ai' => true]] + ($item->meta ?? [])]);
    }

    public function assertFree(ContentItem $item): void
    {
        if ($item->type !== 'video_script' || $item->status === 'published') {
            throw new UserError('A video can only be added to a video script that is not online yet.');
        }
        if (Approval::where('content_item_id', $item->id)->where('status', 'executing')->exists()) {
            throw new UserError('This video is going out right now.');
        }
    }

    /** Deletes the file. What the text says about it stays. */
    public function forget(ContentItem $item): void
    {
        if ($token = $item->meta['video']['file'] ?? null) {
            Storage::delete("videos/{$item->tenant_id}/{$token}");
            $item->update(['meta' => ['video' => array_diff_key($item->meta['video'], ['file' => 1])] + $item->meta]);
        }
    }

    public static function path(int $tenant, array $video): ?string
    {
        $file = "videos/{$tenant}/".($video['file'] ?? '');

        return preg_match('/^[A-Za-z0-9]{40}$/', $video['file'] ?? '') && Storage::exists($file) ? Storage::path($file) : null;
    }

    /** Uploads nobody finished, and files whose text is gone. */
    public static function clean(): int
    {
        $n = 0;
        foreach (Storage::allFiles('videos') as $file) {
            $known = ! str_ends_with($file, '.part') && ContentItem::acrossTenants()->where('meta->video->file', basename($file))->exists();
            if (! $known && Storage::lastModified($file) < now()->subDay()->getTimestamp()) {
                Storage::delete($file);
                $n++;
            }
        }

        return $n;
    }

    /** The question about an AI film goes when the film goes. */
    public static function withoutFilm(ContentItem $item): ?array
    {
        return array_values(array_filter($item->questions ?? [], fn ($q) => ($q['kind'] ?? null) !== 'film')) ?: null;
    }

    public static function mime(string $start): ?string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($start) ?: '';

        return str_starts_with($mime, 'video/') ? $mime : (substr($start, 4, 4) === 'ftyp' ? 'video/mp4' : null);
    }
}
