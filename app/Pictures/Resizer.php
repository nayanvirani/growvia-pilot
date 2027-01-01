<?php

namespace App\Pictures;

/** Makes one picture fit the sizes of each channel. */
class Resizer
{
    /** size => where it is used */
    public const SIZES = [
        '1080x1080' => 'Square post', '1080x1350' => 'Tall post', '1080x1920' => 'Story', '1000x1500' => 'Pin', '1200x630' => 'Link and e-mail',
    ];

    /** The size each kind of text uses first. */
    public const FOR_TYPE = ['social_caption' => '1080x1080', 'pin' => '1000x1500', 'email' => '1200x630', 'blog_outline' => '1200x630', 'ad_copy' => '1080x1080', 'creative_brief' => '1080x1080', 'blog_post' => '1200x630', 'landing_page' => '1200x630', 'video_script' => '1080x1920'];

    /** Checked before decoding, so a small file that unfolds into a huge picture cannot fill the memory. */
    public static function readable(string $bytes): bool
    {
        $info = @getimagesizefromstring($bytes);

        return $info && in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) && $info[0] >= 200 && $info[1] >= 200 && $info[0] * $info[1] <= 40_000_000;
    }

    /**
     * @param  bool  $crop  Fill the whole size and cut the edges. Otherwise the picture is shown whole on white.
     * @return array<string, string> size => JPEG bytes
     */
    public static function all(string $bytes, bool $crop): array
    {
        $source = @imagecreatefromstring($bytes);
        if (! $source) {
            return [];
        }
        [$w, $h] = [imagesx($source), imagesy($source)];
        $out = [];
        foreach (array_keys(self::SIZES) as $size) {
            [$tw, $th] = array_map('intval', explode('x', $size));
            $scale = $crop ? max($tw / $w, $th / $h) : min($tw / $w, $th / $h);
            [$nw, $nh] = [(int) round($w * $scale), (int) round($h * $scale)];
            $canvas = imagecreatetruecolor($tw, $th);
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
            imagecopyresampled($canvas, $source, intdiv($tw - $nw, 2), intdiv($th - $nh, 2), 0, 0, $nw, $nh, $w, $h);
            ob_start();
            imagejpeg($canvas, null, 86);
            $out[$size] = ob_get_clean();
        }

        return $out;
    }
}
