# Assessment360

Assessment360 is a white-label employee assessment application. The initial organization is Yayasan Taruna Bakti.

## Local setup

Install PHP 8.4, Composer 2, Node.js with npm, and MySQL or MariaDB. SQLite is suitable for local development and is the automated test default.

1. Run `composer install` and `npm ci`.
2. Copy `.env.example` to `.env` and configure a disposable or development database.
3. Run `php artisan key:generate`, `php artisan migrate` and `npm run build`.
4. Run `php artisan assessment:admin admin@example.test` and enter a unique password at the hidden prompt.
5. Start `php artisan serve` or use a local web server pointed to `public/`. Open `/admin` for the administration panel.

Run `php artisan test` and `vendor/bin/pint` before committing. See [implementation status](docs/IMPLEMENTATION_STATUS.md) and [the full specification](PROJECT_SPEC.md).
