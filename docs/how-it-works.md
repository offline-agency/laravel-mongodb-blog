# How it works

This demo blog stores articles and categories in MongoDB. Each article embeds a copy of its categories, and each category embeds a copy of its articles. [`offline-agency/laravel-mongo-auto-sync`](https://github.com/offline-agency/laravel-mongo-auto-sync) 4.0 keeps both sides consistent. The README has a [step-by-step walkthrough](../README.md#walkthrough-one-link-two-documents) with the stored documents after each step. This page explains the pieces.

## The problem

Without the package, saving an article only writes the `articles` collection. The copy of the article inside each category stays stale, so every write needs extra code that updates each related document.

## The models

| Class | Role |
|---|---|
| `App\Models\Article` | Document in `articles`. Embeds `MiniCategory`, has many `Comment` |
| `App\Models\Category` | Document in `categories`. Embeds `MiniArticle` |
| `App\Models\MiniCategory` | Copy of a category stored inside an article |
| `App\Models\MiniArticle` | Copy of an article stored inside a category |
| `App\Models\Comment` | Referenced document (`article_id`), deleted with its article |
| `App\User` | Plain `mongodb/laravel-mongodb` model. Users have no synced relationship, so it does not use the AutoSync traits |

`Article` and `Category` extend `OfflineAgency\MongoAutoSync\Http\Models\MDModel` and name their collection with `$table`.

## Describing fields: `$items`

`$items` lists the fields the package reads from the request:

| Flag | Meaning |
|---|---|
| `is-ml` | Multilingual field: stored as a map per language, for example `{"en": "..."}`, using the current locale and keeping the other languages |
| `is-md` | Date field: stored as a MongoDB date |
| `is-editable` | Whether the field can change on update (`false` to lock it) |

## Describing relationships: `$mongoRelation`

```php
protected $mongoRelation = [
    'categories' => [
        'type' => 'EmbedsMany',
        'mode' => 'classic',
        'model' => MiniCategory::class,         // what the article stores about a category
        'modelTarget' => Category::class,       // where the original lives
        'methodOnTarget' => 'articles',         // where the category stores the article
        'modelOnTarget' => MiniArticle::class,
    ],
    'comments' => [
        'type' => 'HasMany',                    // a referenced relation
        'model' => Comment::class,
        'has-target' => false,
        'foreignKey' => 'article_id',
        'onParentDelete' => 'delete',
    ],
];
```

In AutoSync 4.0 a full request must name every relation, otherwise the write throws `InvalidRequestException` before anything is stored.

## Writing with sync

| Call | What it does |
|---|---|
| `$model->storeWithSync($request, $extra)` | Creates the document and writes the copies on the related models |
| `$model->updateWithSync($request, $extra, $options)` | Updates the document and the copies. `['request_type' => 'partial']` sends only some fields. `['sync_targets' => false]` skips the copies (repair them later with `php artisan mongo-sync:analyse --fix`) |
| `$model->destroyWithSync()` | Deletes the document and removes the copies |

`$extra` is an array merged over the request values.

In this repository all writes go through [`ArticleWriter`](../app/Services/ArticleWriter.php) and [`CategoryWriter`](../app/Services/CategoryWriter.php). The admin forms, the seeders, the tests and the benchmark use them, so the request shape is built in one place. Article numbers come from an atomic counter, [`ArticleNumber::next()`](../app/Support/ArticleNumber.php), because `getAID()` was removed in 4.0.

## Reading

Queries use the normal Eloquent builder of `mongodb/laravel-mongodb`. Translated fields are queried with dot notation:

```php
Article::where('slug.'.cl(), $slug)->first();
Article::where('categories.slug.'.cl(), $slug)->simplePaginate(10);
```

`cl()` returns the current locale. In views, `@ml($article['title'])` prints the value for the current locale, and `getTranslatedContent($article['slug'])` returns it as a string. The MongoDB indexes behind these queries are created by `php artisan migrate`.

## Admin

The admin ([`app/Livewire/Admin`](../app/Livewire/Admin)) is built with Livewire. **Sync health** runs `mongo-sync:check-config` and `mongo-sync:analyse`, and the article form shows the **Stored projections** panel that compares both sides of each link.

## Tests

The tests in [`tests/`](../tests) run against a real MongoDB and reset the `blog_testing` database before each test. See [Testing](../README.md#testing).
