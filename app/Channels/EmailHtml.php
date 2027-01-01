<?php

namespace App\Channels;

/** The plain look of every e-mail: picture, text and one link. */
class EmailHtml
{
    /** @param array{body: string, image_url?: ?string, link?: ?string} $post */
    public static function body(array $post): string
    {
        return '<div style="font-family:Arial,sans-serif;font-size:16px;line-height:1.5;max-width:600px;margin:auto">'
            .(! empty($post['image_url']) ? '<p><img src="'.e($post['image_url']).'" alt="" style="max-width:100%"></p>' : '').'<p>'.nl2br(e($post['body']), false).'</p>'
            .(! empty($post['link']) ? '<p><a href="'.e($post['link']).'">'.e($post['link']).'</a></p>' : '').'</div>';
    }
}
