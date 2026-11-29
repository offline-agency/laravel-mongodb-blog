<?php

namespace App\Support;

/**
 * The images an article or a category can use: the files in public/images/blog.
 */
final class BlogImages
{
    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $files = getMedias(public_path('images/blog'));
        sort($files);

        return $files;
    }
}
