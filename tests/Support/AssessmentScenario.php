<?php

namespace Tests\Support;

use App\Enums\AdminRole;
use App\Models\AssessmentPeriod;
use App\Models\Employee;
use App\Models\InstrumentTemplate;
use App\Models\InstrumentVersion;
use App\Models\ReviewerCategory;
use App\Models\ScoringPolicy;
use App\Models\User;

class AssessmentScenario
{
    public User $hr;

    public Employee $employee;

    public ReviewerCategory $category;

    public InstrumentVersion $version;

    public AssessmentPeriod $period;

    public function __construct()
    {
        $this->hr = User::factory()->create(['role' => AdminRole::HumanResources, 'active' => true]);
        $this->employee = Employee::factory()->create();
        $this->category = ReviewerCategory::factory()->create(['code' => 'PEER', 'name' => 'Rekan Sejawat']);
        $template = InstrumentTemplate::create(['code' => 'COMP', 'name' => 'Kompetensi']);
        $this->version = $template->versions()->create(['version' => 1, 'definition' => self::definition()]);
        $policy = ScoringPolicy::create([
            'name' => 'Pembobotan standar', 'missing_policy' => 'strict',
            'categories' => [['reviewer_category_id' => $this->category->id, 'weight' => 100, 'minimum' => 3]],
        ]);
        $this->period = AssessmentPeriod::create([
            'name' => 'Penilaian Contoh', 'year' => now()->year, 'starts_at' => now()->subMinute(), 'ends_at' => now()->addHour(),
            'scope_employee_ids' => [$this->employee->id], 'scoring_policy_id' => $policy->id,
        ]);
        $this->period->instrumentRules()->create([
            'position_id' => $this->employee->position_id,
            'reviewer_category_id' => $this->category->id,
            'instrument_version_id' => $this->version->id,
        ]);
    }

    public static function definition(): array
    {
        return [[
            'code' => 'teamwork', 'label' => 'Kerja Sama', 'weight' => 100,
            'indicators' => [[
                'code' => 'support', 'label' => 'Dukungan Tim', 'weight' => 100,
                'questions' => [
                    [
                        'code' => 'helps', 'label' => 'Membantu tim menyelesaikan tugas', 'weight' => 100,
                        'type' => 'numeric', 'min' => 1, 'max' => 5, 'required' => true, 'allow_na' => true,
                        'active' => true, 'reverse' => false,
                    ],
                    [
                        'code' => 'comment', 'label' => 'Catatan tambahan', 'weight' => 0,
                        'type' => 'long_text', 'required' => false, 'allow_na' => false, 'active' => true,
                    ],
                ],
            ]],
        ]];
    }
}
