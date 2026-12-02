# Assessment360

Assessment360 is a white-label employee assessment application. The initial organization is Yayasan Taruna Bakti. Filament serves the Indonesian administration panel at `/admin`, and the separate reviewer portal is at `/`.

## Local setup

Install PHP 8.4, Composer 2, and a Node.js/npm runtime compatible with the lockfile. Use SQLite for local experimentation or a dedicated MySQL/MariaDB database.

1. Run `composer install` and `npm ci`.
2. Copy `.env.example` to `.env` when creating a new local environment. For SQLite, create an empty `database/database.sqlite` if it does not exist. For MySQL or MariaDB, set the connection and point it to a dedicated database.
3. Run `php artisan key:generate` for a fresh environment. Run `php artisan migrate` and `npm run build`.
4. Run `php artisan assessment:admin admin@example.test` and enter a unique password at the hidden prompt.
5. Start `php artisan serve` or point a local web server to `public/`. Open `/admin`, then create a separate SDM user in Pengguna Administrasi for reviewer issuance and recipient mapping.
6. Run `php artisan schedule:work` and `php artisan queue:work database --timeout=200` in separate terminals for automatic period transitions and exports.

Keep the existing application key when connecting to an existing database with encrypted data.

## Synthetic demo

Run `php artisan db:seed --class=AssessmentDemoSeeder` on a local or test database. The demo includes an open period, a published period, drafts, completed assignments, and a development plan. To try reviewer sign-in, use a local SDM account to reset an open demo reviewer and download its confidential letter.

## Verification and deployment

Run `php artisan test`, `vendor/bin/pint`, and `npm run build`. The test suite defaults to in-memory SQLite and rejects unmarked databases. For deployment requirements and remaining acceptance work, see [Deployment](docs/DEPLOYMENT.md), [Testing](docs/TESTING.md), and [Implementation status](docs/IMPLEMENTATION_STATUS.md). The full product brief is in [PROJECT_SPEC.md](PROJECT_SPEC.md).
