<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ArticleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ArticleRules::rules();
    }

    /**
     * @return array{title: string, excerpt: string, content: string, author: string, media_path: string, publication_date: string, category_ids: list<string>}
     */
    public function article(): array
    {
        /** @var array{title: string, excerpt: string, content: string, author: string, media_path: string, publication_date: string, category_ids: list<string>} */
        return $this->safe()->only(ArticleRules::FIELDS);
    }
}
