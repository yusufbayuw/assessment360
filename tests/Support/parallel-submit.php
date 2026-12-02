<?php

use App\Models\ReviewerAccount;
use App\Services\Assessment\ReviewerSubmissions;
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

if (getenv('APP_ENV') !== 'testing' || ! str_starts_with(basename((string) getenv('DB_DATABASE')), 'assessment360-concurrency-')) {
    exit(2);
}

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $reviewerId, $assignmentId, $ready, $start] = $argv;
$reviewer = ReviewerAccount::findOrFail((int) $reviewerId);
touch($ready);
$deadline = microtime(true) + 30;
do {
    clearstatcache(true, $start);
    if (is_file($start)) {
        try {
            app(ReviewerSubmissions::class)->submit($reviewer, (int) $assignmentId, 1);
            echo 'submitted';
        } catch (HttpExceptionInterface $error) {
            echo $error->getStatusCode();
        }
        exit(0);
    }
    usleep(10000);
} while (microtime(true) < $deadline);

exit(3);
