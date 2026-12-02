<?php

namespace Database\Seeders;

use App\Enums\AdminRole;
use App\Models\AssessmentPeriod;
use App\Models\DevelopmentPlan;
use App\Models\Employee;
use App\Models\InstrumentTemplate;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\ReviewerCategory;
use App\Models\ScoringPolicy;
use App\Models\User;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ResultPublication;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerSubmissions;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AssessmentDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('Data demo hanya tersedia pada lingkungan lokal atau pengujian.');
        }

        DB::transaction(function (): void {
            if (AssessmentPeriod::where('name', 'DEMO · Pengisian Berjalan')->exists()) {
                return;
            }
            $actor = User::firstOrCreate(['email' => 'demo-workflow@example.test'], [
                'name' => 'SDM Demo', 'password' => Str::random(48), 'role' => AdminRole::HumanResources, 'active' => true,
            ]);
            $office = OrganizationalUnit::create(['code' => 'DEMO-OFFICE', 'name' => 'Kantor Yayasan (Demo)', 'type' => 'Kantor']);
            $position = Position::create(['code' => 'DEMO-STAFF', 'name' => 'Staf Demo', 'category' => 'Staf', 'level' => 1]);
            $employees = [];
            foreach (['TK', 'SD', 'SMP', 'SMA', 'Universitas'] as $index => $name) {
                $unit = OrganizationalUnit::create([
                    'code' => 'DEMO-U'.($index + 1), 'name' => "{$name} (Demo)", 'type' => 'Pendidikan', 'parent_id' => $office->id,
                ]);
                $employees[] = $this->employee($unit, $position, $index + 1);
            }
            foreach ([6, 7, 8] as $number) {
                $employees[] = $this->employee($office, $position, $number);
            }

            $peer = null;
            foreach (['Atasan', 'Rekan Sejawat', 'Bawahan', 'Siswa', 'Orang Tua', 'Penilaian Diri', 'Pihak Eksternal'] as $index => $name) {
                $category = ReviewerCategory::create([
                    'code' => 'DEMO-C'.($index + 1), 'name' => $name, 'is_self' => $name === 'Penilaian Diri',
                ]);
                if ($name === 'Rekan Sejawat') {
                    $peer = $category;
                }
            }

            $instrument = InstrumentTemplate::create(['code' => 'DEMO-360', 'name' => 'Kolaborasi Tim Demo']);
            $version = $instrument->versions()->create(['version' => 1, 'definition' => [[
                'code' => 'kolaborasi', 'label' => 'Kolaborasi', 'weight' => 100,
                'indicators' => [[
                    'code' => 'dukungan', 'label' => 'Dukungan Tim', 'weight' => 100,
                    'questions' => [
                        ['code' => 'bantuan', 'label' => 'Membantu anggota tim menyelesaikan tugas.', 'type' => 'numeric',
                            'min' => 1, 'max' => 5, 'weight' => 100, 'required' => true, 'allow_na' => true, 'active' => true],
                        ['code' => 'refleksi', 'label' => 'Masukan tambahan', 'type' => 'long_text',
                            'weight' => 0, 'required' => false, 'allow_na' => false, 'active' => true],
                    ],
                ]],
            ]]]);
            $policy = ScoringPolicy::create(['name' => 'Kebijakan Demo', 'missing_policy' => 'strict', 'categories' => [[
                'reviewer_category_id' => $peer->id, 'weight' => 100, 'minimum' => 3,
            ]]]);

            $now = now()->toImmutable();
            $previousClock = Date::getTestNow();
            try {
                Date::setTestNow($now->subDays(30));
                $history = $this->createWindow($actor, 'DEMO · Hasil Terbit', $employees, $policy, $peer->id, $version->id, true);
            } finally {
                Date::setTestNow($previousClock);
            }
            app(PeriodLifecycle::class)->advance($history->id);
            app(ResultPublication::class)->process($actor, $history->id);
            app(ResultPublication::class)->publish($actor, $history->id);
            $this->createWindow($actor, 'DEMO · Pengisian Berjalan', $employees, $policy, $peer->id, $version->id, false);

            DevelopmentPlan::create([
                'period_employee_id' => $history->participants()->firstOrFail()->id,
                'created_by' => $actor->id, 'title' => 'Latihan Kolaborasi (Demo)', 'objective' => 'Latihan koordinasi tim menggunakan skenario sintetis.',
                'target_date' => $now->addWeeks(2), 'status' => 'planned',
                'activities' => [['type' => 'training', 'activity' => 'Latihan koordinasi', 'target' => $now->addWeeks(2)->toDateString(), 'status' => 'planned']],
            ]);
        });

        $this->command?->info('Data demo sintetis tersedia. Terbitkan ulang surat dari akun SDM lokal untuk mencoba masuk sebagai penilai.');
    }

    private function employee(OrganizationalUnit $unit, Position $position, int $number): Employee
    {
        return Employee::create([
            'employee_number' => 'DEMO-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT),
            'full_name' => "Pegawai Sintetis {$number}", 'organizational_unit_id' => $unit->id,
            'position_id' => $position->id, 'employment_status' => 'Tetap',
        ]);
    }

    private function createWindow(User $actor, string $name, array $employees, ScoringPolicy $policy, int $category, int $version, bool $finish): AssessmentPeriod
    {
        $period = AssessmentPeriod::create([
            'name' => $name, 'year' => now()->year, 'starts_at' => now()->subHour(), 'ends_at' => now()->addDays(2),
            'scope_employee_ids' => array_map(fn (Employee $employee): int => $employee->id, $employees),
            'scoring_policy_id' => $policy->id, 'description' => 'Periode sintetis untuk uji aplikasi.',
        ]);
        $period->instrumentRules()->create(['position_id' => $employees[0]->position_id, 'reviewer_category_id' => $category, 'instrument_version_id' => $version]);
        app(PeriodLifecycle::class)->schedule($actor, $period->id);
        app(PeriodLifecycle::class)->advance($period->id);
        $entries = app(ReviewerCredentials::class)->issue($actor, $period->id, ['type' => 'external_unidentified', 'quantity' => 4], (string) Str::uuid());
        $participantIds = $period->participants()->pluck('id');
        $submissions = app(ReviewerSubmissions::class);
        foreach ($entries as $index => $entry) {
            $reviewer = $entry['account'];
            app(AssignmentMapping::class)->confirm($actor, $period->id, $participantIds->map(fn (int $id): array => [
                'reviewer_account_id' => $reviewer->id, 'period_employee_id' => $id, 'reviewer_category_id' => $category,
            ])->all());
            foreach ($reviewer->assignments()->orderBy('id')->get() as $assignment) {
                if ($finish || $index <= 1) {
                    $submissions->saveDraft($reviewer, $assignment->id, 0, ['bantuan' => 2 + $index], review: true);
                    $submissions->submit($reviewer, $assignment->id, 1);
                } elseif ($index === 2) {
                    $submissions->saveDraft($reviewer, $assignment->id, 0, ['bantuan' => 4]);
                }
            }
        }

        return $period;
    }
}
