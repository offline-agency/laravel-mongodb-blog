<?php

namespace App\Http\Requests;

use App\Support\BlogImages;
use Illuminate\Validation\Rule;

/**
 * Validation shared by the HTTP form requests and the Livewire admin forms.
 */
final class ArticleRules
{
    public const FIELDS = ['title', 'excerpt', 'content', 'author', 'media_path', 'publication_date', 'category_ids'];

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'excerpt' => ['required', 'string', 'max:500'],
            'content' => ['required', 'string', 'max:20000'],
            'author' => ['required', 'string', 'max:120'],
            'media_path' => ['required', 'string', Rule::in(BlogImages::all())],
            'publication_date' => ['required', 'date'],
            'category_ids' => ['required', 'array', 'min:1'],
            'category_ids.*' => ['required', 'string', 'distinct', 'regex:/^[a-f0-9]{24}$/'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function categoryRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80', 'regex:/[A-Za-z0-9]/'],
            'description' => ['required', 'string', 'max:1000'],
            'media_path' => ['required', 'string', Rule::in(BlogImages::all())],
        ];
    }
}
