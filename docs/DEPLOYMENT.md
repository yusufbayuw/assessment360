# Deployment

Assessment360 requires PHP 8.4 or a compatible version selected by Composer, Composer 2, Node.js/npm for the asset build, and an InnoDB MySQL or MariaDB database. For PHP, enable ctype, curl, DOM, fileinfo, filter, GD, hash, iconv, intl, JSON, libxml, mbstring, OpenSSL, PDO with pdo_mysql, Phar, session, tokenizer, XML, XMLReader, XMLWriter and ZIP. Use pdo_sqlite and sqlite3 for local SQLite checks. On Linux, enable pcntl and posix for queue timeouts and signal handling.

## Configure

Set `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://assessment.example.org`, and a securely stored `APP_KEY`. Set the session cookie secure and keep it HTTP-only with SameSite=Lax. Set `SESSION_ENCRYPT=true`, `SESSION_DRIVER=database`, `CACHE_STORE=database`, and `QUEUE_CONNECTION=database` for the reference deployment. Use a shared cache across workers if distributed. Configure `DB_QUEUE_RETRY_AFTER=240`, above the worker timeout. Store the database credentials in the deployment secret store and set `DB_CONNECTION=mysql` or `mariadb` with the corresponding server, schema and credentials.

Set PHP `zend.exception_ignore_args=On`, `upload_max_filesize=6M`, `post_max_size=8M`, `max_input_vars=7500`, and a memory limit suited to PDF generation and the sized workload. Use a private writable volume for `storage/`, and make `bootstrap/cache/` writable. Keep report and temporary upload subdirectories private. The production document root is `public/`. Never link the private disk into the web root.

## Build and release

Complete the [Release acceptance checklist](RELEASE_ACCEPTANCE.md) with the responsible owners before an authorized deployment. Green CI alone is not production sign-off.

1. Build a tested release artifact with `composer install --no-dev --prefer-dist --optimize-autoloader`, `npm ci`, and `npm run build`.
2. Back up the intended application database and private storage. Review additive migrations and verify the target database before applying `php artisan migrate --force`. Reserve production migrations for the authorized deployment operator.
3. Run `php artisan optimize` and `php artisan queue:restart` after switching the release. Keep the original application key during an upgrade.
4. Verify `/up`, `/admin`, the reviewer login, employee portal if enabled, scheduler logs and expected synthetic period transition, queue age, and an authorized private export using approved synthetic staging records.
5. Provision the first system administrator through `php artisan assessment:admin <email>` with the hidden password prompt. The production seeder creates no users or assessment data.

## Web server

An Nginx site typically uses `root /srv/assessment360/public;`, a front-controller fallback `try_files $uri $uri/ /index.php?$query_string;`, and PHP-FPM for `/index.php`. Deny dotfile and arbitrary PHP execution locations. Set request body size to match the application upload bounds. Terminate TLS with a trusted certificate and use HSTS after verifying HTTPS.

## Scheduler

Run `php artisan schedule:run` every minute from the application directory using the application service account. Check `php artisan schedule:list` during rollout. Cluster deployments need one scheduler runner or coordinated shared-cache locking.

## Queue supervision

Use one of the following hosting patterns.

```ini
[program:assessment360-queue]
directory=/srv/assessment360
command=/usr/bin/php artisan queue:work database --sleep=2 --tries=3 --timeout=200 --max-time=3600
user=assessment
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
stopwaitsecs=245
redirect_stderr=true
stdout_logfile=/var/log/assessment360-queue.log
```

```ini
[Service]
Type=simple
User=assessment
WorkingDirectory=/srv/assessment360
ExecStart=/usr/bin/php artisan queue:work database --sleep=2 --tries=3 --timeout=200 --max-time=3600
Restart=always
RestartSec=5
TimeoutStopSec=245
```

Set the runtime to restart after code changes and monitor failed jobs. Review [Operations](OPERATIONS.md) before approving production use.
