# Contributing

Contributions are welcome and are accepted via pull requests. Please review these guidelines before submitting one.

## Set up

You need PHP 8.4, 8.5 or 8.6 with `ext-mongodb`, Composer, Node.js 20 or later and Docker.

```bash
docker compose up -d mongo
composer install
npm ci && npm run build
cp .env.example .env && php artisan key:generate
composer test
node --test .github/release/release.test.mjs
```

The tests use the `blog_testing` database and reset it before every test. If MongoDB listens elsewhere, set `MONGO_HOST` and `MONGO_PORT`. See the README for the details.

## Guidelines

- Follow the [PSR-12 coding standard](https://www.php-fig.org/psr/psr-12/).
- Make sure the tests pass, and add tests for anything new. PHP 8.4 is the lowest supported version: do not use syntax or functions newer than that.
- Follow [SemVer](https://semver.org/). If you change behavior, update the README or `docs/`.
- Send a coherent commit history: each commit should be meaningful. [Squash](https://git-scm.com/book/en/v2/Git-Tools-Rewriting-History) intermediate commits before submitting, and [rebase](https://git-scm.com/book/en/v2/Git-Branching-Rebasing) on `main` to avoid merge conflicts.
- Use conventional-commit style subjects (`fix(admin): ...`, `docs: ...`, `test: ...`).

## Releases

Every pull request merged into `main` becomes a release once CI has passed. Put one of the labels `release:major`, `release:minor` or `release:patch` on the pull request to choose the bump; no label means a patch.
