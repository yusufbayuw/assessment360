<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Filament\Pages\ImportData;
use App\Filament\Pages\ReportFiles;
use App\Filament\Resources\DevelopmentPlanResource;
use App\Models\ApplicationSetting;
use App\Models\DevelopmentPlan;
use App\Models\OrganizationalUnit;
use App\Models\ReportExport;
use App\Models\User;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\AssignmentSpreadsheet;
use App\Services\Assessment\MasterSpreadsheet;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReportCatalog;
use App\Services\Assessment\ReportDelivery;
use App\Services\Assessment\ResultPublication;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerSubmissions;
use App\Services\Assessment\Workbook;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class OperationalReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_workbook_round_trips_master_data_and_checks_hierarchy_before_commit(): void
    {
        $scenario = new AssessmentScenario;
        Storage::fake('local');
        $file = Storage::disk('local')->path('units.xlsx');
        $workbook = app(Workbook::class);
        $master = app(MasterSpreadsheet::class);
        $headers = $master->headers('units');
        $workbook->write($file, $headers, [
            ['CHILD', 'Unit Anak', 'Sekolah', 'PARENT', 'Ya'],
            ['PARENT', 'Unit Induk', 'Kantor', '', 'Ya'],
        ]);

        $rows = $workbook->read($file, $headers);
        $this->assertSame('Unit Anak', $rows[0]['nama']);
        $this->assertSame('Buat', $master->preview($scenario->hr, 'units', $rows)[0]['operation']);
        $this->assertDatabaseMissing('organizational_units', ['code' => 'CHILD']);
        $this->assertSame(2, $master->apply($scenario->hr, 'units', $rows));
        $this->assertSame('PARENT', OrganizationalUnit::where('code', 'CHILD')->firstOrFail()->parent->code);
        $this->assertSame('Perbarui', $master->preview($scenario->hr, 'units', $rows)[0]['operation']);

        $rows[1]['kode_induk'] = 'CHILD';
        $this->expectException(ValidationException::class);
        $master->preview($scenario->hr, 'units', $rows);
    }

    public function test_workbook_writes_formula_like_strings_as_literals(): void
    {
        Storage::fake('local');
        $file = Storage::disk('local')->path('literal.xlsx');
        app(Workbook::class)->write($file, ['nama'], [['=2+2']]);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($file));
        try {
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertStringContainsString('=2+2', $xml);
            $this->assertStringNotContainsString('<f>', $xml);
        } finally {
            $zip->close();
        }
    }

    public function test_imports_reuse_assignment_validation_and_confirmation(): void
    {
        $scenario = new AssessmentScenario;
        app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        $entry = app(ReviewerCredentials::class)->issue($scenario->hr, $scenario->period->id, [
            'type' => 'external_unidentified', 'quantity' => 1,
        ], (string) Str::uuid())[0];
        $rows = [[
            'row' => 2, 'nama_pengguna' => $entry['account']->username,
            'nomor_pegawai' => $scenario->employee->employee_number, 'kode_kategori' => $scenario->category->code,
        ]];

        $service = app(AssignmentSpreadsheet::class);
        $this->assertFalse($service->preview($scenario->hr, $scenario->period->id, $rows)[0]['existing']);
        $this->assertSame(1, $service->apply($scenario->hr, $scenario->period->id, $rows));
        $this->assertSame(0, $service->apply($scenario->hr, $scenario->period->id, $rows));
        $this->actingAs($scenario->hr)->get(ImportData::getUrl(panel: 'admin'))->assertOk()->assertSee('Pratinjau');
        $this->get(route('admin.import-template', 'assignments'))->assertOk()->assertDownload('templat-assignments.xlsx');
    }

    public function test_completion_export_is_private_and_contains_neither_answers_nor_credentials(): void
    {
        Storage::fake('local');
        $scenario = new AssessmentScenario;
        $period = app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        app(PeriodLifecycle::class)->advance($period->id);
        $entry = app(ReviewerCredentials::class)->issue($scenario->hr, $period->id, [
            'type' => 'external_named', 'recipient_name' => 'Penerima Uji Rahasia', 'quantity' => 1,
        ], (string) Str::uuid())[0];
        $reviewer = $entry['account'];
        app(AssignmentMapping::class)->confirm($scenario->hr, $period->id, [[
            'reviewer_account_id' => $reviewer->id,
            'period_employee_id' => $period->participants()->value('id'),
            'reviewer_category_id' => $scenario->category->id,
        ]]);
        $assignment = $reviewer->assignments()->firstOrFail();
        app(ReviewerSubmissions::class)->saveDraft($reviewer, $assignment->id, 0, ['helps' => 4, 'comment' => 'Teks individual rahasia'], review: true);
        app(ReviewerSubmissions::class)->submit($reviewer, $assignment->id, 1);

        $service = app(ReportDelivery::class);
        $export = $service->request($scenario->hr, 'completion', 'xlsx', ['period_id' => $period->id]);
        $service->generate($export->id);
        $export->refresh();
        Storage::disk('local')->assertExists($export->path());
        $headers = app(ReportCatalog::class)->headers('completion');
        $rows = app(Workbook::class)->read(Storage::disk('local')->path($export->path()), $headers);
        $text = json_encode($rows);
        $this->assertStringContainsString('Selesai', $text);
        $this->assertStringNotContainsString($entry['password'], $text);
        $this->assertStringNotContainsString('Teks individual rahasia', $text);
        $this->assertStringNotContainsString('Penerima Uji Rahasia', $text);

        $path = route('admin.report-download', $export);
        $otherHr = User::factory()->create(['role' => AdminRole::HumanResources, 'active' => true]);
        $this->actingAs($otherHr)->get($path)->assertForbidden();
        $this->actingAs($scenario->hr)->get(ReportFiles::getUrl(panel: 'admin'))->assertOk()->assertSee('Siap');
        $this->get($path)->assertOk()->assertDownload('assessment360-completion.xlsx');
        $this->assertStringContainsString('no-store', $this->get($path)->headers->get('Cache-Control'));

        ApplicationSetting::create(['enabled_modules' => ['master']]);
        $this->get($path)->assertForbidden();
        $this->travelTo($export->expires_at);
        $service->purge();
        Storage::disk('local')->assertMissing($export->path());
        $this->assertSame('expired', $export->fresh()->status);
    }

    public function test_delayed_exports_warn_only_the_owner_and_system_admin_and_prefill_valid_period(): void
    {
        $scenario = new AssessmentScenario;
        Queue::fake();
        $period = app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        $monitor = User::factory()->create(['role' => AdminRole::Monitor, 'active' => true]);
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $export = app(ReportDelivery::class)->request($scenario->hr, 'completion', 'xlsx', ['period_id' => $period->id]);
        $this->assertFalse($export->isDelayed());
        $this->travel(16)->minutes();
        $this->assertTrue($export->fresh()->isDelayed());
        $this->assertSame(1, ReportExport::delayed()->count());

        $this->actingAs($scenario->hr, 'web')->get(ReportFiles::getUrl(panel: 'admin'))->assertOk()
            ->assertSee('Ekspor membutuhkan waktu lebih lama')->assertSee('Antrean lebih dari 15 menit');
        $this->get('/admin')->assertOk()->assertDontSee('Periksa layanan aplikasi');
        $this->actingAs($monitor, 'web')->get(ReportFiles::getUrl(panel: 'admin'))->assertOk()
            ->assertDontSee('Ekspor membutuhkan waktu lebih lama');
        $this->get('/admin')->assertOk()->assertDontSee('Periksa layanan aplikasi');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::withQueryParams(['type' => 'completion', 'period' => $period->id])->test(ReportFiles::class)
            ->assertSet('data.type', 'completion')->assertSet('data.period_id', $period->id);
        Livewire::withQueryParams(['type' => 'aggregates', 'period' => $period->id])->test(ReportFiles::class)
            ->assertSet('data.type', null)->assertSet('data.period_id', null);
        $this->actingAs($admin, 'web')->get('/admin')->assertOk()
            ->assertSee('Periksa layanan aplikasi')->assertSee('1 ekspor belum selesai')->assertSee('1 periode belum beralih status');
        $this->get(ReportFiles::getUrl(panel: 'admin'))->assertOk()->assertDontSee('Ekspor membutuhkan waktu lebih lama');
        app(PeriodLifecycle::class)->advance($period->id);
        app(ReportDelivery::class)->markFailed($export->id, 'generation');
        $this->assertSame(0, ReportExport::delayed()->count());
        $this->get('/admin')->assertOk()->assertDontSee('Periksa layanan aplikasi');
        $this->assertSame('failed', $export->fresh()->status);
    }

    public function test_development_follow_up_is_bound_to_a_published_participant(): void
    {
        $scenario = new AssessmentScenario;
        $period = app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        $this->travelTo($period->ends_at);
        app(PeriodLifecycle::class)->advance($period->id);
        app(ResultPublication::class)->process($scenario->hr, $period->id);
        app(ResultPublication::class)->publish($scenario->hr, $period->id);
        $plan = DevelopmentPlan::create([
            'period_employee_id' => $period->participants()->value('id'), 'created_by' => $scenario->hr->id,
            'title' => 'Rencana latihan', 'objective' => 'Latihan kolaborasi', 'target_date' => now()->addWeek(),
            'status' => 'planned', 'activities' => [['type' => 'training', 'activity' => 'Latihan tim', 'target' => now()->addWeek()->toDateString(), 'status' => 'planned']],
        ]);
        $this->actingAs($scenario->hr)->get(DevelopmentPlanResource::getUrl(panel: 'admin'))->assertOk()->assertSee('Rencana latihan');
        ApplicationSetting::create(['enabled_modules' => []]);
        $this->get(DevelopmentPlanResource::getUrl(panel: 'admin'))->assertForbidden();
        $this->assertSame('Latihan tim', $plan->fresh()->activities[0]['activity']);
    }
}
