<?php

use App\Enums\AdminRole;
use App\Enums\PublicationApprovalPolicy;
use App\Filament\Resources\AggregateResultResource;
use App\Filament\Resources\AssessmentPeriodResource;
use App\Models\AggregateResult;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Models\CustomAdminRole;
use App\Models\DevelopmentPlan;
use App\Models\Employee;
use App\Models\InstrumentTemplate;
use App\Models\ReviewerCategory;
use App\Models\ScoringPolicy;
use App\Models\User;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\InstrumentBuilderState;
use App\Services\Assessment\InstrumentSpreadsheet;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ResultPublication;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerSubmissions;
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
foreach ([AdminRole::SuperAdministrator, AdminRole::Analyst, AdminRole::Monitor] as $role) {
    User::factory()->create([
        'name' => $role->label().' Browser QA',
        'email' => 'browser-qa-'.$role->value.'@example.test',
        'password' => $password,
        'role' => $role,
        'active' => true,
    ]);
}
// A separate authorized identity for settings conflict recovery.
User::factory()->create([
    'name' => 'Admin Pengaturan QA',
    'email' => 'browser-qa-settings-admin@example.test',
    'password' => $password,
    'role' => AdminRole::SuperAdministrator,
    'active' => true,
]);
// Distinct administrator identities for the shared-NAT regression; ordinary native login.
foreach (range(1, 10) as $index) {
    User::factory()->create([
        'name' => 'Admin REV-01 '.$index,
        'email' => "rev01-admin-{$index}@example.test",
        'password' => $password,
        'role' => AdminRole::HumanResources,
        'active' => true,
    ]);
}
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
$large = $builder->save($actor, $large->id, $large->revision, app(InstrumentSpreadsheet::class)->parse($rows));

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
ReviewerCategory::factory()->create(['name' => 'QA Atasan Konfigurabel', 'default_weight' => 45, 'default_minimum' => 1, 'anonymous' => false, 'relationship_policy' => ['type' => 'direct_supervisor', 'cross_unit' => true, 'target' => 1, 'maximum' => 1]]);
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
    'result_interpretation_policy' => [
        'bands' => [['label' => 'Perlu Pengembangan QA', 'minimum_score' => 0], ['label' => 'Memadai QA', 'minimum_score' => 70]],
        'target' => 75, 'self_comparison' => 'others', 'unit_minimum' => 4,
    ],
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
    'name' => 'QA Tinjau Publikasi', 'year' => now()->year, 'publication_policy' => PublicationApprovalPolicy::Direct,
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

$strict = AssessmentPeriod::create([
    'name' => 'QA Maker Checker', 'year' => now()->year,
    'starts_at' => now()->subMinute(), 'ends_at' => now()->addMinute(),
    'scope_employee_ids' => [$scenario->employee->id], 'scoring_policy_id' => $portalPolicy->id,
]);
app(PeriodLifecycle::class)->schedule($actor, $strict->id);
try {
    Carbon::setTestNow($strict->ends_at);
    app(PeriodLifecycle::class)->advance($strict->id);
    app(ResultPublication::class)->process($actor, $strict->id);
} finally {
    Carbon::setTestNow();
}

// Published report with three dimensions and one missing participant.
$definition = [];
foreach (['Kerja Sama', 'Komunikasi', 'Disiplin'] as $index => $label) {
    $dimension = AssessmentScenario::definition()[0];
    $dimension['code'] = 'qa_dimension_'.$index;
    $dimension['label'] = $label;
    $dimension['weight'] = $index === 0 ? 40 : 30;
    $dimension['indicators'][0]['code'] = 'qa_indicator_'.$index;
    $dimension['indicators'][0]['questions'][0]['code'] = 'qa_score_'.$index;
    $dimension['indicators'][0]['questions'][1]['code'] = 'qa_note_'.$index;
    $definition[] = $dimension;
}
$reportVersion = $scenario->version->instrumentTemplate->versions()->create(['version' => 3, 'definition' => $definition]);
$reportPolicy = ScoringPolicy::create([
    'name' => 'QA Pembobotan Laporan', 'missing_policy' => 'strict',
    'categories' => [['reviewer_category_id' => $scenario->category->id, 'weight' => 100, 'minimum' => 3, 'instrument_version_id' => $reportVersion->id]],
]);
$reportPeriod = AssessmentPeriod::create([
    'name' => 'QA Laporan Terpublikasi', 'year' => now()->year,
    'starts_at' => now()->subMinutes(2), 'ends_at' => now()->addMinutes(2),
    'scope_employee_ids' => [$scenario->employee->id, $manual->id], 'scoring_policy_id' => $reportPolicy->id,
    'employee_portal_policy' => ['enabled' => true, 'confirmation' => 'required', 'allow_response' => true, 'deadline_days' => 7],
    'result_interpretation_policy' => [
        'bands' => [['label' => 'Perlu Pengembangan QA', 'minimum_score' => 0], ['label' => 'Memadai QA', 'minimum_score' => 70], ['label' => 'Melampaui QA', 'minimum_score' => 85]],
        'target' => 80, 'unit_minimum' => 5,
    ],
]);
app(PeriodLifecycle::class)->schedule($actor, $reportPeriod->id);
app(PeriodLifecycle::class)->advance($reportPeriod->id);
$reportTarget = $reportPeriod->participants()->where('employee_id', $scenario->employee->id)->firstOrFail();
$reportEntries = app(ReviewerCredentials::class)->issue($actor, $reportPeriod->id, ['type' => 'external_unidentified', 'quantity' => 3], (string) Str::uuid());
foreach ($reportEntries as $entry) {
    $account = $entry['account'];
    app(AssignmentMapping::class)->confirm($actor, $reportPeriod->id, [[
        'reviewer_account_id' => $account->id, 'period_employee_id' => $reportTarget->id, 'reviewer_category_id' => $scenario->category->id,
    ]]);
    $assignment = $account->assignments()->firstOrFail();
    app(ReviewerSubmissions::class)->saveDraft($account, $assignment->id, 0, ['qa_score_0' => 5, 'qa_score_1' => 4, 'qa_score_2' => 3], review: true);
    app(ReviewerSubmissions::class)->submit($account, $assignment->id, 1);
}
unset($reportEntries, $entry);
try {
    Carbon::setTestNow($reportPeriod->ends_at);
    app(PeriodLifecycle::class)->advance($reportPeriod->id);
    app(ResultPublication::class)->process($actor, $reportPeriod->id);
    app(ResultPublication::class)->publish(User::where('email', 'browser-qa-super_admin@example.test')->firstOrFail(), $reportPeriod->id);
} finally {
    Carbon::setTestNow();
}
$reportResult = AggregateResult::published()->where('period_employee_id', $reportTarget->id)->firstOrFail();
DevelopmentPlan::create([
    'period_employee_id' => $reportTarget->id, 'created_by' => $actor->id,
    'title' => 'QA Rencana Pengembangan', 'objective' => 'Latihan kolaborasi QA',
    'target_date' => now()->addWeek()->toDateString(), 'status' => 'planned',
    'responsible_employee_id' => $manual->id,
    'activities' => [['type' => 'training', 'activity' => 'Latihan QA', 'target' => now()->addWeek()->toDateString(), 'status' => 'planned']],
]);

$qaScopedRole = CustomAdminRole::create(['name' => 'Analis Unit Browser QA', 'permissions' => ['results'], 'active' => true]);
User::factory()->create([
    'name' => 'Analis Unit Terbatas QA',
    'email' => 'browser-qa-scoped@example.test',
    'password' => $password,
    'custom_admin_role_id' => $qaScopedRole->id,
    'scope_unit_id' => $reportTarget->organizational_unit_id,
    'active' => true,
]);

// Use the existing large builder fixture as an actual reviewer instrument.
$longVersion = $scenario->version->instrumentTemplate->versions()->create([
    'version' => 4,
    'definition' => InstrumentBuilderState::definition($large->state),
]);
$longPolicy = ScoringPolicy::create([
    'name' => 'QA Penilaian Panjang',
    'missing_policy' => 'strict',
    'categories' => [['reviewer_category_id' => $scenario->category->id, 'weight' => 100, 'minimum' => 3, 'instrument_version_id' => $longVersion->id]],
]);
$longPeriod = AssessmentPeriod::create([
    'name' => 'QA Formulir Panjang',
    'year' => now()->year,
    'starts_at' => now()->subMinute(),
    'ends_at' => now()->addHours(2),
    'scope_employee_ids' => [$scenario->employee->id],
    'scoring_policy_id' => $longPolicy->id,
]);
app(PeriodLifecycle::class)->schedule($actor, $longPeriod->id);
app(PeriodLifecycle::class)->advance($longPeriod->id);
$longIssued = app(ReviewerCredentials::class)->issue($actor, $longPeriod->id, [
    'type' => 'external_unidentified',
    'quantity' => 1,
], (string) Str::uuid())[0];
app(AssignmentMapping::class)->confirm($actor, $longPeriod->id, [[
    'reviewer_account_id' => $longIssued['account']->id,
    'period_employee_id' => $longPeriod->participants()->value('id'),
    'reviewer_category_id' => $scenario->category->id,
]]);

$sharedPeriod = AssessmentPeriod::create([
    'name' => 'QA Login IP Bersama',
    'year' => now()->year,
    'starts_at' => now()->subMinute(),
    'ends_at' => now()->addHours(2),
    'scope_employee_ids' => [$scenario->employee->id],
    'scoring_policy_id' => $longPolicy->id,
]);
app(PeriodLifecycle::class)->schedule($actor, $sharedPeriod->id);
app(PeriodLifecycle::class)->advance($sharedPeriod->id);
$sharedAccounts = app(ReviewerCredentials::class)->issue($actor, $sharedPeriod->id, [
    'type' => 'external_unidentified', 'quantity' => 36,
], (string) Str::uuid());

$guidedDraft = AssessmentPeriod::create([
    'name' => 'QA Guided Draf',
    'year' => now()->year,
    'starts_at' => now()->addDays(2),
    'ends_at' => now()->addDays(3),
]);

echo json_encode([
    'guidedDraft' => $guidedDraft->id,
    'sharedIpAccounts' => array_map(fn (array $entry): array => [
        'username' => $entry['account']->username, 'password' => $entry['password'],
    ], $sharedAccounts),
    'longPortalAccount' => ['username' => $longIssued['account']->username, 'password' => $longIssued['password']],
    'reportPeriod' => $reportPeriod->id,
    'taskContinuity' => [
        'periodName' => $reportPeriod->name,
        'otherReportUrl' => AggregateResultResource::getUrl('view', ['record' => AggregateResult::where('assessment_period_id', $reportPeriod->id)->where('id', '!=', $reportResult->id)->firstOrFail()], panel: 'admin'),
        'otherParticipantLabel' => $reportPeriod->participants()->where('id', '!=', $reportTarget->id)->firstOrFail()->identity_snapshot['name'].' · '.$reportPeriod->name,
    ],
    'employeePortal' => ['username' => $scenario->employee->employee_number, 'result' => $reportResult->id, 'otherResult' => AggregateResult::where('assessment_period_id', $reportPeriod->id)->where('id', '!=', $reportResult->id)->firstOrFail()->id],
    'reportUrl' => AggregateResultResource::getUrl('view', ['record' => $reportResult], panel: 'admin'),
    'empty' => $empty->id,
    'large' => $large->id,
    'portalPeriod' => $portalPeriod->id,
    'portalAccount' => ['username' => $issued['account']->username, 'password' => $issued['password']],
    'policyParticipantUrl' => AssessmentPeriodResource::getUrl('participants', ['period' => $policyPeriod->id], panel: 'admin'),
    'participantUrl' => AssessmentPeriodResource::getUrl('participants', ['period' => $scenario->period->id], panel: 'admin'),
], JSON_THROW_ON_ERROR);
