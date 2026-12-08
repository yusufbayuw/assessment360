<?php

use App\Enums\AdminRole;
use App\Filament\Resources\AssessmentPeriodResource;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Models\Employee;
use App\Models\InstrumentTemplate;
use App\Models\ReviewerCategory;
use App\Models\ScoringPolicy;
use App\Models\User;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\InstrumentSpreadsheet;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ResultPublication;
use App\Services\Assessment\ReviewerCredentials;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AssessmentScenario;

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

$logo = imagecreatetruecolor(120, 80);
imagefill($logo, 0, 0, imagecolorallocate($logo, 23, 61, 52));
imagefilledellipse($logo, 60, 40, 44, 44, imagecolorallocate($logo, 233, 243, 237));
ob_start();
imagepng($logo);
$logoBytes = ob_get_clean();
if (! Storage::disk('local')->put('branding/browser-qa-logo.png', $logoBytes)) {
    throw new RuntimeException('Unable to create synthetic branding fixture.');
}
ApplicationSetting::create(['logo_path' => 'branding/browser-qa-logo.png']);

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

$scenario = new AssessmentScenario;
$scenario->employee->update(['full_name' => 'QA Peserta Salin Template']);
$manual = Employee::factory()->create([
    'full_name' => 'QA Peserta Manual',
    'position_id' => $scenario->employee->position_id,
    'organizational_unit_id' => $scenario->employee->organizational_unit_id,
]);
$scenario->category->update(['name' => 'QA Rekan Kerja']);
$secondCategory = ReviewerCategory::factory()->create(['name' => 'QA Penerima Layanan']);
ReviewerCategory::factory()->create(['name' => 'QA Penilaian Diri', 'is_self' => true, 'default_weight' => 10]);
ReviewerCategory::factory()->create(['name' => 'QA Rekan Konfigurabel', 'default_weight' => 45, 'default_minimum' => 1]);
ReviewerCategory::factory()->create(['name' => 'QA Atasan Konfigurabel', 'default_weight' => 45, 'default_minimum' => 1, 'anonymous' => false]);
$scenario->period->scoringPolicy->update([
    'name' => 'QA Template Pembobotan',
    'categories' => [
        ['reviewer_category_id' => $scenario->category->id, 'weight' => 60, 'minimum' => 3, 'instrument_version_id' => $scenario->version->id],
        ['reviewer_category_id' => $secondCategory->id, 'weight' => 40, 'minimum' => 3, 'instrument_version_id' => $scenario->version->id],
    ],
]);
$scenario->period->update([
    'name' => 'QA Konfigurasi Peserta',
    'scoring_policy_id' => null,
    'scope_employee_ids' => [$scenario->employee->id, $manual->id],
]);

$policyEmployee = Employee::factory()->create([
    'full_name' => 'QA Peserta Kebijakan',
    'position_id' => $scenario->employee->position_id,
    'organizational_unit_id' => $scenario->employee->organizational_unit_id,
]);
$policyPeriod = AssessmentPeriod::create([
    'name' => 'QA Ambang Peserta', 'year' => now()->year,
    'starts_at' => now()->addHour(), 'ends_at' => now()->addDay(),
    'scope_employee_ids' => [$policyEmployee->id],
]);

$portalVersion = $scenario->version->instrumentTemplate->versions()->create([
    'version' => 2,
    'definition' => AssessmentScenario::allTypesDefinition(),
]);
$portalPolicy = ScoringPolicy::create([
    'name' => 'QA Semua Tipe',
    'missing_policy' => 'strict',
    'categories' => [['reviewer_category_id' => $scenario->category->id, 'weight' => 100, 'minimum' => 3, 'instrument_version_id' => $portalVersion->id]],
]);
$portalPeriod = AssessmentPeriod::create([
    'name' => 'QA Portal Penilai',
    'year' => now()->year,
    'starts_at' => now()->subMinute(),
    'ends_at' => now()->addHour(),
    'scope_employee_ids' => [$scenario->employee->id],
    'scoring_policy_id' => $portalPolicy->id,
]);
app(PeriodLifecycle::class)->schedule($actor, $portalPeriod->id);
app(PeriodLifecycle::class)->advance($portalPeriod->id);
$issued = app(ReviewerCredentials::class)->issue($actor, $portalPeriod->id, [
    'type' => 'external_unidentified',
    'quantity' => 1,
], (string) Str::uuid())[0];
app(AssignmentMapping::class)->confirm($actor, $portalPeriod->id, [[
    'reviewer_account_id' => $issued['account']->id,
    'period_employee_id' => $portalPeriod->participants()->value('id'),
    'reviewer_category_id' => $scenario->category->id,
]]);

// A finalized period with no responses: exercise the actual pre-publication modal.
$finalized = AssessmentPeriod::create([
    'name' => 'QA Tinjau Publikasi', 'year' => now()->year,
    'starts_at' => now()->subMinute(), 'ends_at' => now()->addMinute(),
    'scope_employee_ids' => [$scenario->employee->id], 'scoring_policy_id' => $portalPolicy->id,
]);
app(PeriodLifecycle::class)->schedule($actor, $finalized->id);
try {
    Carbon::setTestNow($finalized->ends_at);
    app(PeriodLifecycle::class)->advance($finalized->id);
    app(ResultPublication::class)->process($actor, $finalized->id);
} finally {
    Carbon::setTestNow();
}

echo json_encode([
    'empty' => $empty->id,
    'large' => $large->id,
    'portalPeriod' => $portalPeriod->id,
    'portalAccount' => ['username' => $issued['account']->username, 'password' => $issued['password']],
    'policyParticipantUrl' => AssessmentPeriodResource::getUrl('participants', ['period' => $policyPeriod->id], panel: 'admin'),
    'participantUrl' => AssessmentPeriodResource::getUrl('participants', ['period' => $scenario->period->id], panel: 'admin'),
], JSON_THROW_ON_ERROR);
