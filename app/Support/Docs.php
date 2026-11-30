<?php

namespace App\Support;

use Illuminate\Support\Str;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;
use League\CommonMark\Normalizer\SlugNormalizer;

/**
 * The repository's Markdown documentation, rendered for /admin/docs.
 *
 * Only the documents listed here can be opened. Links between them stay in the app,
 * images under public/ are served from the app, other repository files open on GitHub.
 */
final class Docs
{
    public const REPOSITORY = 'https://github.com/offline-agency/laravel-mongodb-blog/blob/main/';

    /**
     * @var array<string, array{title: string, path: string}>
     */
    public const PAGES = [
        'overview' => ['title' => 'Overview', 'path' => 'README.md'],
        'benchmark-method' => ['title' => 'Benchmark method', 'path' => 'docs/benchmarks/README.md'],
        'benchmark-results' => ['title' => 'Benchmark results', 'path' => 'docs/benchmarks/blog-benchmark-full.md'],
    ];

    /**
     * @return array{title: string, html: string, toc: list<array{id: string, title: string}>}|null
     */
    public static function render(string $page): ?array
    {
        if (! array_key_exists($page, self::PAGES)) {
            return null;
        }

        $path = self::PAGES[$page]['path'];
        $markdown = self::rewriteLinks((string) file_get_contents(base_path($path)), dirname($path));

        $html = Str::markdown($markdown, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'heading_permalink' => ['insert' => 'after', 'symbol' => '#', 'id_prefix' => '', 'fragment_prefix' => '', 'title' => 'Link to this section', 'aria_hidden' => false],
        ], [new HeadingPermalinkExtension]);

        return ['title' => self::PAGES[$page]['title'], 'html' => $html, 'toc' => self::toc($markdown)];
    }

    /**
     * The level-2 headings, with the ids the permalink extension gives them.
     *
     * @return list<array{id: string, title: string}>
     */
    private static function toc(string $markdown): array
    {
        $normalizer = new SlugNormalizer;
        $toc = [];
        $inCode = false;
        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            if (str_starts_with($line, '```')) {
                $inCode = ! $inCode;
            }
            if (! $inCode && preg_match('/^## (.+)$/', $line, $match) === 1) {
                $title = trim(str_replace('`', '', $match[1]));
                $toc[] = ['id' => $normalizer->normalize($title), 'title' => $title];
            }
        }

        return $toc;
    }

    /**
     * Rewrites relative Markdown link and image targets: [text](target) and ![alt](target).
     */
    private static function rewriteLinks(string $markdown, string $directory): string
    {
        return (string) preg_replace_callback('/(\]\()([^)\s]+)(\))/', function (array $match) use ($directory) {
            $target = $match[2];
            if (preg_match('/^([a-z][a-z0-9+.-]*:|#)/i', $target) === 1) {
                return $match[0]; // absolute URL or in-page anchor
            }

            [$file, $anchor] = array_pad(explode('#', $target, 2), 2, null);
            $path = self::normalise(($directory === '.' ? '' : $directory.'/').$file);

            foreach (self::PAGES as $slug => $page) {
                if ($page['path'] === $path) {
                    return $match[1].route('admin.docs', $slug).($anchor === null ? '' : '#'.$anchor).$match[3];
                }
            }

            if (str_starts_with($path, 'public/')) {
                return $match[1].asset(substr($path, strlen('public/'))).$match[3];
            }

            return $match[1].self::REPOSITORY.$path.($anchor === null ? '' : '#'.$anchor).$match[3];
        }, $markdown);
    }

    private static function normalise(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }
}
