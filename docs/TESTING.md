# Testing

Use disposable databases and synthetic fixtures. The default PHPUnit configuration uses SQLite in memory. Run `php artisan test`, `vendor/bin/pint`, `npm run build`, and an isolated migration check. Never point the automated suite at a live database.

The suite covers admin and reviewer authorization, roles, module flags, instrument freezing, scheduling and deadline checks, reviewer issuance, reset, expiration and revocation, mapping, draft autosave, submission conflicts, scoring, snapshot privacy, publication, Excel, queued reports and development plans.

For MySQL or MariaDB acceptance, use an isolated test schema matching `assessment360_test_*`, select the desired test connection, and set `ASSESSMENT_TEST_DISPOSABLE=1`. Provide credentials through the process environment. Run all migrations, the same feature suite, simultaneous submission and queue jobs in that environment before production use. Keep the test schema distinct from development and production databases.

For release acceptance, validate the production build on desktop and mobile, verify a representative assessor workload, exercise deadlines with concurrent writes, test assessed cohort and forecasted report volume, and rehearse backup restore with the deployment owner. Use the existing Chromium scripts in `tests/Support` and the exact-commit workflow in `.github/workflows/ci.yml`. See [Implementation status](IMPLEMENTATION_STATUS.md) for the baseline and [Release acceptance](RELEASE_ACCEPTANCE.md) for persona coverage, evidence and open owner gates.
