<?php

namespace App\Http\Requests;

use App\Models\Category;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class CategoryRequest extends FormRequest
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
        $rules = ArticleRules::categoryRules();
        $rules['name'][] = self::uniqueSlug($this->route('id'));

        return $rules;
    }

    /**
     * The slug is the public URL of the category, so two categories cannot share it.
     */
    public static function uniqueSlug(?string $ignoreId): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignoreId): void {
            $query = Category::where('slug.'.cl(), Str::slug((string) $value));
            if ($ignoreId !== null) {
                $query->where('id', '!=', $ignoreId);
            }
            if ($query->exists()) {
                $fail('A category with this name already exists.');
            }
        };
    }

    /**
     * @return array{name: string, description: string, media_path: string}
     */
    public function category(): array
    {
        /** @var array{name: string, description: string, media_path: string} */
        return $this->safe()->only(['name', 'description', 'media_path']);
    }
}
