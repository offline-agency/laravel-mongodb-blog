<?php

namespace App\Http\Requests;

use App\Models\Author;
use App\Models\Desk;
use Closure;
use Illuminate\Support\Str;

/**
 * Validation of the newsroom admin forms (authors and desks).
 */
final class NewsroomRules
{
    private const OBJECT_ID = 'regex:/^[a-f0-9]{24}$/';

    /**
     * @return array<string, mixed>
     */
    public static function author(?string $ignoreId): array
    {
        return [
            'name' => ['required', 'string', 'max:80', 'regex:/[A-Za-z0-9]/', self::uniqueSlug(Author::class, $ignoreId, 'An author with this name already exists.')],
            'desk_id' => ['nullable', 'string', self::OBJECT_ID, self::exists(Desk::class, 'This desk does not exist.')],
            'website' => ['nullable', 'string', 'max:200', 'url:http,https'],
            'links' => ['array', 'max:10'],
            'links.*.label' => ['required', 'string', 'max:40'],
            'links.*.url' => ['required', 'string', 'max:200', 'url:http,https'],
            'bio' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function desk(?string $ignoreId): array
    {
        return [
            'name' => ['required', 'string', 'max:80', 'regex:/[A-Za-z0-9]/', self::uniqueSlug(Desk::class, $ignoreId, 'A desk with this name already exists.')],
            'description' => ['required', 'string', 'max:1000'],
            'head_id' => ['nullable', 'string', self::OBJECT_ID, self::exists(Author::class, 'This author does not exist.')],
        ];
    }

    /**
     * @param  class-string<Author|Desk>  $model
     */
    private static function uniqueSlug(string $model, ?string $ignoreId, string $message): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($model, $ignoreId, $message): void {
            $query = $model::where('slug', Str::slug((string) $value));
            if ($ignoreId !== null) {
                $query->where('id', '!=', $ignoreId);
            }
            if ($query->exists()) {
                $fail($message);
            }
        };
    }

    /**
     * @param  class-string<Author|Desk>  $model
     */
    private static function exists(string $model, string $message): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($model, $message): void {
            if (is_string($value) && preg_match('/^[a-f0-9]{24}$/', $value) === 1 && ! $model::whereKey($value)->exists()) {
                $fail($message);
            }
        };
    }
}
