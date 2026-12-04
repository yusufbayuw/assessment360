<?php

use App\Enums\AdminRole;
use App\Models\InstrumentTemplate;
use App\Models\User;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\InstrumentSpreadsheet;
use Illuminate\Contracts\Console\Kernel;

$database = (string) getenv('DB_DATABASE');
$runnerTemp = realpath((string) getenv('RUNNER_TEMP'));
$password = (string) getenv('BROWSER_QA_PASSWORD');

if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('APP_ENV') !== 'testing'
    || getenv('DB_CONNECTION') !== 'sqlite' || (string) getenv('DB_URL') !== ''
    || $runnerTemp === false || realpath($database) !== $runnerTemp.'/assessment360-browser.sqlite'
    || strlen($password) < 24) {
    exit(2);
}

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$actor = User::factory()->create([
    'name' => 'SDM Browser QA',
    'email' => 'browser-qa@example.test',
    'password' => $password,
    'role' => AdminRole::HumanResources,
    'active' => true,
]);
$template = InstrumentTemplate::create(['code' => 'BROWSER-QA', 'name' => 'Instrumen Browser QA']);
$builder = app(InstrumentBuilder::class);
$empty = $builder->start($actor, $template->id);
$large = $builder->start($actor, $template->id);
$rows = [];
for ($n = 0; $n < 100; $n++) {
    $values = InstrumentSpreadsheet::EXAMPLE;
    $values[0] = 'Dimensi '.(intdiv($n, 10) + 1);
    $values[1] = 'Indikator '.(intdiv($n % 10, 4) + 1);
    $values[2] = 'Pertanyaan '.($n + 1);
    $rows[] = ['row' => $n + 2, ...array_combine(InstrumentSpreadsheet::HEADERS, $values)];
}
$builder->save($actor, $large->id, $large->revision, app(InstrumentSpreadsheet::class)->parse($rows));

echo json_encode(['empty' => $empty->id, 'large' => $large->id], JSON_THROW_ON_ERROR);
