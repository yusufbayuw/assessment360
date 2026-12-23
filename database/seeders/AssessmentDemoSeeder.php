<?php

namespace Database\Seeders;

use App\Enums\AdminRole;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\DevelopmentPlan;
use App\Models\DocumentTemplate;
use App\Models\Employee;
use App\Models\InstrumentTemplate;
use App\Models\InstrumentVersion;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\ReportExport;
use App\Models\ReviewerAccount;
use App\Models\ReviewerCategory;
use App\Models\ScoringPolicy;
use App\Models\User;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\InstrumentDefinition;
use App\Services\Assessment\ParticipantPlans;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReportDelivery;
use App\Services\Assessment\ResultPublication;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerLetterSecrets;
use App\Services\Assessment\ReviewerSubmissions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AssessmentDemoSeeder extends Seeder
{
    public const READY_PERIOD = 'DEMO · Persiapan Lengkap';

    public const LOGINS = [
        'super_admin' => 'demo-admin@example.test',
        'hr' => 'demo-workflow@example.test',
        'monitor' => 'demo-monitor@example.test',
        'analyst' => 'demo-analyst@example.test',
    ];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('Data demo hanya tersedia pada lingkungan lokal atau pengujian.');
        }

        if (AssessmentPeriod::where('name', self::READY_PERIOD)->exists()) {
            $this->command?->info('Dataset demo lengkap sudah tersedia; data dan kata sandi tidak diubah.');

            return;
        }
        if (AssessmentPeriod::where('name', 'DEMO · Pengisian Berjalan')->exists()
            || OrganizationalUnit::where('code', 'DEMO-OFFICE')->exists()
            || User::whereIn('email', self::LOGINS)->exists()) {
            throw new \RuntimeException('Dataset demo lama atau akun demo sudah ada. Gunakan database demo lokal baru; data lama tidak dihapus atau ditimpa.');
        }

        $password = $this->demoPassword();
        DB::transaction(function () use ($password): void {
            $users = [];
            foreach (AdminRole::cases() as $role) {
                $users[$role->value] = User::create([
                    'email' => self::LOGINS[$role->value], 'name' => $role->label().' Demo',
                    'password' => $password ?? Str::random(48), 'role' => $role, 'active' => true,
                ]);
            }
            $actor = $users[AdminRole::HumanResources->value];
            [$office, $employees, $positions] = $this->organization();
            $categories = $this->categories();
            $versions = $this->instruments();
            $policies = $this->policies($categories, $versions['general']);
            $historyPeople = array_slice($employees, 0, 10);
            $officePeople = array_slice($employees, 0, 6);
            $now = now()->toImmutable();

            $old = $this->historical($actor, $users[AdminRole::SuperAdministrator->value], 'DEMO · Riwayat Terarsip', $historyPeople, $policies['history'], $categories, $now->subDays(70), 'archived');
            $recent = $this->historical($actor, $users[AdminRole::SuperAdministrator->value], 'DEMO · Hasil Terbit', $historyPeople, $policies['history'], $categories, $now->subDays(30), 'published');
            $this->historical($actor, $users[AdminRole::SuperAdministrator->value], 'DEMO · Siap Diolah', array_slice($officePeople, 0, 4), $policies['history'], $categories, $now->subDays(7), 'closed');
            $this->historical($actor, $users[AdminRole::SuperAdministrator->value], 'DEMO · Tinjau Publikasi', array_slice($officePeople, 0, 4), $policies['history'], $categories, $now->subDays(3), 'finalized');

            $active = $this->period('DEMO · Pengisian Berjalan', $employees, $policies['staff'], $now->subDay(), $now->addDays(30));
            // The active period illustrates unit scope (including child units), not only explicit employees.
            $active->update(['scope_unit_ids' => [$office->id], 'scope_employee_ids' => [], 'include_subunits' => true]);
            $this->positionRules($active, $positions, $categories, $versions);
            foreach (['leader' => ['LEADER', 'HEAD', 'COORD'], 'teacher' => ['TEACHER'], 'service' => ['SERVICE']] as $key => $codes) {
                $ids = collect($employees)->filter(fn (Employee $employee): bool => in_array($employee->position_id, array_map(fn (string $code): int => $positions[$code]->id, $codes), true))->pluck('id')->all();
                app(ParticipantPlans::class)->save($actor, $active->id, $ids, [
                    'categories' => $policies[$key]->categories, 'missing_policy' => $policies[$key]->missing_policy,
                ], $policies[$key]->id);
            }
            app(PeriodLifecycle::class)->schedule($actor, $active->id);
            app(PeriodLifecycle::class)->advance($active->id);
            $this->populateActive($actor, $active->fresh(), array_slice($employees, 0, 12), $categories);

            $scheduled = $this->period('DEMO · Terjadwal', $officePeople, $policies['history'], $now->addDays(35), $now->addDays(42));
            app(PeriodLifecycle::class)->schedule($actor, $scheduled->id);
            $this->internalAccounts($actor, $scheduled, array_slice($officePeople, 0, 2));
            $this->mapSelf($actor, $scheduled);
            $this->period(self::READY_PERIOD, $officePeople, $policies['history'], $now->addDays(45), $now->addDays(52));
            $this->period('DEMO · Persiapan Belum Lengkap', array_slice($employees, 6, 6), null, $now->addDays(45), $now->addDays(52));

            foreach (['planned', 'in_progress', 'completed', 'cancelled'] as $index => $status) {
                $participant = $recent->participants()->where('employee_id', $officePeople[$index]->id)->firstOrFail();
                DevelopmentPlan::create([
                    'period_employee_id' => $participant->id, 'created_by' => $actor->id,
                    'title' => ['Latihan Kolaborasi', 'Pendampingan Komunikasi', 'Coaching Pelayanan', 'Pelatihan Alternatif'][$index].' (Demo)',
                    'objective' => 'Contoh rencana pengembangan berdasarkan hasil penilaian sintetis.',
                    'target_date' => $now->addWeeks(2), 'status' => $status,
                    'activities' => [['type' => ['training', 'coaching', 'follow_up', 'training'][$index], 'activity' => 'Kegiatan pengembangan (Demo)',
                        'target' => $now->addWeeks(2)->toDateString(), 'status' => $status]],
                ]);
            }
            DocumentTemplate::create(['name' => 'Surat Penugasan Demo',
                'body' => 'Yth. {{ recipient }}, silakan selesaikan penilaian periode {{ period }} sebelum {{ deadline }} melalui {{ application_url }}. Surat ini adalah contoh sintetis.']);
            // Terminal synthetic export records only: no fake running jobs or missing "ready" files.
            foreach ([$actor, $users[AdminRole::Analyst->value]] as $owner) {
                $failed = ReportExport::create(['requested_by' => $owner->id, 'type' => 'period', 'format' => 'pdf',
                    'parameters' => ['period_id' => $recent->id], 'expires_at' => $now->addDay()]);
                app(ReportDelivery::class)->markFailed($failed->id, 'pdf_size');
                ReportExport::create(['requested_by' => $owner->id, 'type' => 'period', 'format' => 'xlsx',
                    'parameters' => ['period_id' => $old->id], 'expires_at' => $now->subDay()])->forceFill(['status' => 'expired'])->save();
            }
        });

        $this->command?->info('Data demo lengkap tersedia: 36 pegawai, 8 periode, dan empat role administrasi.');
        foreach (self::LOGINS as $role => $email) {
            $this->command?->info(AdminRole::from($role)->label().': '.$email);
        }
        if ($password === null) {
            $this->command?->warn('Password admin demo dibuat acak. Atur ASSESSMENT_DEMO_PASSWORD sebelum seeding pertama atau gunakan administrator lokal yang sudah Anda miliki untuk mengatur akun demo.');
        }
        $this->command?->info('Untuk login penilai, buka Daftar Akun Penilai pada periode Pengisian Berjalan, pilih penerima, lalu Kredensial > Lihat/Salin.');
    }

    private function demoPassword(): ?string
    {
        $password = getenv('ASSESSMENT_DEMO_PASSWORD');
        if ($password === false && app()->environment('local') && $this->command !== null && defined('STDIN') && stream_isatty(STDIN) && ! $this->command->option('no-interaction')) {
            $password = $this->command->secret('Kata sandi untuk 4 akun demo lokal (minimal 12 karakter)', false);
        }
        if ($password === false || $password === null) {
            return null;
        }
        if (strlen($password) < 12 || strlen($password) > 72) {
            throw new \RuntimeException('Kata sandi demo harus 12–72 byte.');
        }

        return $password;
    }

    private function organization(): array
    {
        $office = OrganizationalUnit::create(['code' => 'DEMO-OFFICE', 'name' => 'Kantor Pusat (Demo)', 'type' => 'Kantor']);
        $units = [$office];
        foreach (['TK', 'SD', 'SMP', 'SMA', 'Universitas'] as $index => $name) {
            $units[] = OrganizationalUnit::create(['code' => 'DEMO-U'.($index + 1), 'name' => $name.' (Demo)', 'type' => 'Pendidikan', 'parent_id' => $office->id]);
        }
        $positions = [];
        foreach ([
            'LEADER' => ['Pimpinan Organisasi', 'Pimpinan', null],
            'HEAD' => ['Kepala Unit', 'Pimpinan', 'LEADER'],
            'COORD' => ['Koordinator', 'Koordinator', 'HEAD'],
            'TEACHER' => ['Pengajar', 'Pendidik', 'COORD'],
            'ADMIN' => ['Administrasi', 'Staf', 'COORD'],
            'TECH' => ['Teknisi', 'Staf', 'COORD'],
            'SERVICE' => ['Pelayanan', 'Staf', 'COORD'],
            'STAFF' => ['Staf Umum', 'Staf', 'COORD'],
        ] as $code => [$name, $category, $parent]) {
            $positions[$code] = Position::create(['code' => 'DEMO-'.$code, 'name' => $name.' (Demo)', 'category' => $category, 'parent_id' => $parent ? $positions[$parent]->id : null]);
        }
        $employees = [];
        foreach ($units as $index => $unit) {
            $head = $this->employee($unit, $positions[$index === 0 ? 'LEADER' : 'HEAD'], count($employees) + 1, $index === 0 ? null : $employees[0]->id);
            $employees[] = $head;
            $coordinator = $this->employee($unit, $positions['COORD'], count($employees) + 1, $head->id);
            $employees[] = $coordinator;
            foreach ($index === 0 ? ['ADMIN', 'TECH', 'SERVICE', 'STAFF'] : ['TEACHER', 'TEACHER', 'ADMIN', 'SERVICE'] as $code) {
                $employees[] = $this->employee($unit, $positions[$code], count($employees) + 1, $coordinator->id);
            }
        }

        return [$office, $employees, $positions];
    }

    private function employee(OrganizationalUnit $unit, Position $position, int $number, ?int $supervisor): Employee
    {
        return Employee::create([
            'employee_number' => 'DEMO-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT),
            'full_name' => sprintf('Pegawai Sintetis %02d', $number), 'organizational_unit_id' => $unit->id,
            'position_id' => $position->id, 'supervisor_id' => $supervisor, 'employment_status' => 'Tetap',
        ]);
    }

    private function categories(): array
    {
        $categories = [];
        foreach ([
            'supervisor' => ['Atasan', 20, 1, false],
            'peer' => ['Rekan Sejawat', 30, 3, true],
            'subordinate' => ['Bawahan', 10, 2, true],
            'student' => ['Siswa', 10, 3, true],
            'parent' => ['Orang Tua', 10, 3, true],
            'self' => ['Penilaian Diri', 10, 1, false],
            'external' => ['Pihak Eksternal', 10, 1, true],
        ] as $key => [$name, $weight, $minimum, $anonymous]) {
            $categories[$key] = ReviewerCategory::create([
                'code' => 'DEMO-'.strtoupper($key), 'name' => $name, 'is_self' => $key === 'self',
                'default_weight' => $weight, 'default_minimum' => $minimum, 'anonymous' => $anonymous,
            ]);
        }

        return $categories;
    }

    private function instruments(): array
    {
        $versions = [];
        foreach (['general' => ['Kompetensi Umum', 'Pelayanan'], 'leader' => ['Kompetensi Pimpinan', 'Kepemimpinan'], 'teacher' => ['Kompetensi Pengajar', 'Pembelajaran']] as $key => [$title, $fourth]) {
            $template = InstrumentTemplate::create(['code' => 'DEMO-'.strtoupper($key), 'name' => $title.' (Demo)']);
            $definition = [];
            foreach (['Integritas', 'Kolaborasi', 'Komunikasi', $fourth] as $index => $label) {
                $questions = [[
                    'code' => 'nilai_'.($index + 1), 'label' => 'Menunjukkan kompetensi '.$label.' dalam pekerjaan.',
                    'type' => 'numeric', 'min' => 1, 'max' => 5, 'weight' => 100, 'required' => true, 'allow_na' => true, 'active' => true,
                ]];
                if ($index === 0) {
                    $choices = [['code' => 'low', 'label' => 'Perlu pengembangan', 'score' => 0], ['code' => 'high', 'label' => 'Baik', 'score' => 1]];
                    foreach ([
                        ['code' => 'frekuensi', 'label' => 'Frekuensi perilaku', 'type' => 'likert', 'options' => $choices],
                        ['code' => 'kondisi', 'label' => 'Kondisi yang paling sesuai', 'type' => 'single_choice', 'options' => $choices],
                        ['code' => 'observasi', 'label' => 'Aspek yang diamati', 'type' => 'multiple_choice', 'options' => $choices],
                        ['code' => 'contoh', 'label' => 'Pernah mengamati perilaku ini?', 'type' => 'yes_no', 'options' => [['code' => 'yes', 'label' => 'Ya', 'score' => 1], ['code' => 'no', 'label' => 'Tidak', 'score' => 0]]],
                        ['code' => 'catatan', 'label' => 'Catatan singkat', 'type' => 'short_text'],
                        ['code' => 'refleksi', 'label' => 'Masukan tambahan', 'type' => 'long_text'],
                    ] as $question) {
                        $questions[] = [...$question, 'weight' => 0, 'required' => false, 'allow_na' => false, 'active' => true];
                    }
                }
                $definition[] = ['code' => 'dimensi_'.($index + 1), 'label' => $label, 'weight' => 25,
                    'indicators' => [['code' => 'perilaku', 'label' => 'Perilaku kerja', 'weight' => 100, 'questions' => $questions]]];
            }
            $versions[$key] = $template->versions()->create(['version' => 1, 'definition' => $definition]);
            if ($key === 'general') {
                $template->versions()->create(['version' => 2, 'definition' => $definition]);
            }
        }

        return $versions;
    }

    private function policies(array $categories, InstrumentVersion $general): array
    {
        $policies = [];
        foreach ([
            'history' => ['peer' => 80, 'self' => 20],
            'staff' => ['peer' => 50, 'supervisor' => 30, 'self' => 20],
            'leader' => ['peer' => 30, 'subordinate' => 30, 'supervisor' => 20, 'self' => 20],
            'teacher' => ['peer' => 20, 'supervisor' => 20, 'student' => 20, 'parent' => 20, 'self' => 20],
            'service' => ['peer' => 30, 'supervisor' => 20, 'external' => 30, 'self' => 20],
        ] as $name => $weights) {
            $rows = [];
            foreach ($weights as $key => $weight) {
                $category = $categories[$key];
                $rows[] = ['reviewer_category_id' => $category->id, 'weight' => $weight, 'minimum' => $category->default_minimum, 'anonymous' => $category->anonymous,
                    ...($name === 'history' ? ['instrument_version_id' => $general->id] : [])];
            }
            $policies[$name] = ScoringPolicy::create(['name' => 'DEMO · '.['history' => 'Pembanding Riwayat', 'staff' => 'Staf', 'leader' => 'Pimpinan', 'teacher' => 'Pengajar', 'service' => 'Pelayanan'][$name],
                'missing_policy' => 'strict', 'categories' => $rows]);
        }

        return $policies;
    }

    private function period(string $name, array $employees, ?ScoringPolicy $policy, CarbonImmutable $start, CarbonImmutable $end): AssessmentPeriod
    {
        return AssessmentPeriod::create(['name' => $name, 'year' => $start->year, 'starts_at' => $start, 'ends_at' => $end,
            'scope_employee_ids' => array_map(fn (Employee $employee): int => $employee->id, $employees), 'scoring_policy_id' => $policy?->id,
            'description' => 'Skenario UAT sintetis, bukan penilaian pegawai sebenarnya.']);
    }

    private function positionRules(AssessmentPeriod $period, array $positions, array $categories, array $versions): void
    {
        $rows = [];
        foreach ($positions as $code => $position) {
            $version = match ($code) {
                'LEADER', 'HEAD', 'COORD' => $versions['leader'],
                'TEACHER' => $versions['teacher'],
                default => $versions['general'],
            };
            foreach ($categories as $category) {
                $rows[] = ['position_id' => $position->id, 'reviewer_category_id' => $category->id, 'instrument_version_id' => $version->id];
            }
        }
        $period->instrumentRules()->createMany($rows);
    }

    private function internalAccounts(User $actor, AssessmentPeriod $period, array $employees): array
    {
        $entries = app(ReviewerCredentials::class)->issueInternalMany($actor, $period->id, array_map(fn (Employee $person): int => $person->id, $employees), null, (string) Str::uuid());

        return collect($entries)->pluck('account')->mapWithKeys(fn (ReviewerAccount $account): array => [$account->recipient->employee_id => $account])->all();
    }

    private function mapSelf(User $actor, AssessmentPeriod $period): void
    {
        $preview = app(AssignmentMapping::class)->previewSelf($actor, $period->id);
        if ($preview['preview'] !== []) {
            app(AssignmentMapping::class)->confirm($actor, $period->id, array_column($preview['preview'], 'attributes'));
        }
    }

    private function historical(User $actor, User $checker, string $name, array $employees, ScoringPolicy $policy, array $categories, CarbonImmutable $start, string $status): AssessmentPeriod
    {
        $clock = Date::getTestNow();
        try {
            Date::setTestNow($start);
            $period = $this->period($name, $employees, $policy, $start->subHour(), $start->addDay());
            app(PeriodLifecycle::class)->schedule($actor, $period->id);
            app(PeriodLifecycle::class)->advance($period->id);
            $accounts = $this->internalAccounts($actor, $period, $employees);
            $this->mapSelf($actor, $period);
            $rows = [];
            foreach ($period->participants()->orderBy('id')->get() as $participant) {
                $peers = collect($employees)->filter(fn (Employee $person): bool => $person->id !== $participant->employee_id && $person->organizational_unit_id === $participant->organizational_unit_id)->take(3);
                foreach ($peers as $peer) {
                    $rows[] = $this->row($accounts[$peer->id], $participant->id, $categories['peer']);
                }
            }
            app(AssignmentMapping::class)->confirm($actor, $period->id, $rows);
            $participantIndexes = $period->participants()->orderBy('id')->pluck('id')->flip();
            $peerCounts = [];
            foreach ($accounts as $account) {
                foreach ($account->assignments()->orderBy('id')->get() as $assignment) {
                    $index = $participantIndexes[$assignment->period_employee_id];
                    $peer = $assignment->reviewer_category_id === $categories['peer']->id;
                    $ordinal = $peer ? ($peerCounts[$index] = ($peerCounts[$index] ?? 0) + 1) : 0;
                    // Recent results demonstrate all five report states with real submissions.
                    if ($status === 'published' && $peer && ($index === 6 || ($index === 7 && $ordinal > 1))) {
                        continue;
                    }
                    $na = $status === 'published' && $peer && ($index === 9 || ($index === 8 && $ordinal === 1));
                    $this->answer($account, $assignment, $index, $status === 'archived' ? 0 : 1, true, $na);
                }
            }
        } finally {
            Date::setTestNow($clock);
        }
        app(PeriodLifecycle::class)->advance($period->id);
        if ($status !== 'closed') {
            app(ResultPublication::class)->process($actor, $period->id);
        }
        if (in_array($status, ['archived', 'published'], true)) {
            app(ResultPublication::class)->publish($checker, $period->id);
        }
        if ($status === 'archived') {
            app(PeriodLifecycle::class)->archive($actor, $period->id);
        }
        foreach ($accounts as $account) {
            app(ReviewerLetterSecrets::class)->forget($account);
        }

        return $period->fresh();
    }

    private function row(ReviewerAccount $account, int $participant, ReviewerCategory $category): array
    {
        return ['reviewer_account_id' => $account->id, 'period_employee_id' => $participant, 'reviewer_category_id' => $category->id];
    }

    private function populateActive(User $actor, AssessmentPeriod $period, array $people, array $categories): void
    {
        $accounts = $this->internalAccounts($actor, $period, $people);
        $this->mapSelf($actor, $period);
        $rows = [];
        $participants = $period->participants()->whereIn('employee_id', array_keys($accounts))->get()->keyBy('employee_id');
        foreach ($people as $person) {
            $participant = $participants[$person->id];
            $config = $participant->scoringConfiguration($period)['categories'];
            foreach ($people as $reviewer) {
                if ($person->id === $reviewer->id) {
                    continue;
                }
                $key = match (true) {
                    $person->supervisor_id === $reviewer->id => 'supervisor',
                    $reviewer->supervisor_id === $person->id => 'subordinate',
                    $person->organizational_unit_id === $reviewer->organizational_unit_id => 'peer',
                    default => null,
                };
                if ($key !== null && isset($config[$categories[$key]->id])) {
                    $rows[] = $this->row($accounts[$reviewer->id], $participant->id, $categories[$key]);
                }
            }
        }
        $credentials = app(ReviewerCredentials::class);
        $external = [];
        foreach (['student' => 'Siswa Demo', 'parent' => 'Orang Tua Demo', 'external' => 'Mitra Demo'] as $key => $label) {
            $named = $credentials->issue($actor, $period->id, ['type' => 'external_named', 'recipient_name' => $label, 'quantity' => 1], (string) Str::uuid())[0]['account'];
            $anonymous = $credentials->issue($actor, $period->id, ['type' => 'external_unidentified', 'quantity' => 2], (string) Str::uuid());
            $reviewers = [$named, ...array_column($anonymous, 'account')];
            $external = [...$external, ...$reviewers];
            foreach ($participants as $participant) {
                if (isset($participant->scoringConfiguration($period)['categories'][$categories[$key]->id])) {
                    foreach ($reviewers as $reviewer) {
                        $rows[] = $this->row($reviewer, $participant->id, $categories[$key]);
                    }
                }
            }
        }
        app(AssignmentMapping::class)->confirm($actor, $period->id, $rows);
        foreach (array_values([...array_values($accounts), ...$external]) as $index => $account) {
            foreach ($account->assignments()->orderBy('id')->get() as $number => $assignment) {
                if ($index % 4 === 0 || ($index % 4 === 1 && $number === 0)) {
                    $this->answer($account, $assignment, $number, 1, true);
                } elseif ($index % 4 === 2 && $number === 0) {
                    $this->answer($account, $assignment, $number, 1, false);
                }
            }
        }
        // An expired account is issued and mapped in its valid historical access window.
        $clock = Date::getTestNow();
        $now = now()->toImmutable();
        try {
            Date::setTestNow($now->subHours(2));
            $expired = $credentials->issue($actor, $period->id, ['type' => 'external_named', 'recipient_name' => 'Akun Demo Kedaluwarsa',
                'quantity' => 1, 'expires_at' => $now->subHour()->utc()->toDateTimeString()], (string) Str::uuid())[0]['account'];
            app(AssignmentMapping::class)->confirm($actor, $period->id, [$this->row($expired, $participants->first()->id, $categories['peer'])]);
        } finally {
            Date::setTestNow($clock);
        }
        app(ReviewerLetterSecrets::class)->forget($expired);
        $revoked = $credentials->issue($actor, $period->id, ['type' => 'external_named', 'recipient_name' => 'Akun Demo Dicabut', 'quantity' => 1], (string) Str::uuid())[0]['account'];
        app(AssignmentMapping::class)->confirm($actor, $period->id, [$this->row($revoked, $participants->first()->id, $categories['peer'])]);
        $credentials->revoke($actor, $revoked);
        $legacy = $credentials->issue($actor, $period->id, ['type' => 'external_named', 'recipient_name' => 'Akun Demo Perlu Reset', 'quantity' => 1], (string) Str::uuid())[0]['account'];
        app(ReviewerLetterSecrets::class)->forget($legacy);
    }

    private function answer(ReviewerAccount $account, AssessmentAssignment $assignment, int $index, int $improvement, bool $complete, bool $na = false): void
    {
        $answers = [];
        foreach (range(1, 4) as $dimension) {
            $answers['nilai_'.$dimension] = $na ? InstrumentDefinition::NOT_APPLICABLE : min(5, 2 + ($index + $dimension) % 3 + $improvement);
        }
        if ($complete) {
            $answers += ['frekuensi' => 'high', 'kondisi' => 'high', 'observasi' => ['high'], 'contoh' => 'yes', 'catatan' => 'Contoh sintetis', 'refleksi' => 'Masukan demo, bukan data pegawai nyata.'];
        } else {
            $answers = array_slice($answers, 0, 1, true);
        }
        $submissions = app(ReviewerSubmissions::class);
        $revision = $submissions->saveDraft($account, $assignment->id, 0, $answers, review: $complete);
        if ($complete) {
            $submissions->submit($account, $assignment->id, $revision);
        }
    }
}
