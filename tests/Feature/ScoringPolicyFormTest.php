<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Filament\Resources\Pages\ManageScoringPolicies;
use App\Models\ReviewerCategory;
use App\Models\ScoringPolicy;
use App\Models\User;
use App\Services\Assessment\ScoringConfiguration;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ScoringPolicyFormTest extends TestCase
{
    use RefreshDatabase;

    public function test_invalid_weight_configuration_shows_error_and_valid_correction_can_be_saved(): void
    {
        $this->login();
        $rows = $this->rows();
        $data = ['name' => 'Template QA', 'missing_policy' => 'strict', 'categories' => $rows];
        $page = Livewire::test(ManageScoringPolicies::class)
            ->callAction('create', data: $data)
            ->assertHasActionErrors(['categories'])
            ->assertActionMounted('create');
        $this->assertStringContainsString('Bobot penilaian diri harus 0%', $page->instance()->getErrorBag()->first('mountedActions.0.data.categories'));
        $this->assertDatabaseCount('scoring_policies', 0);

        $rows[2]['weight'] = 0;
        $rows[2]['minimum'] = 1;
        $page->fillForm(array_replace($data, ['categories' => $rows]))->callMountedAction()
            ->assertHasActionErrors(['categories']);
        $this->assertStringContainsString('Total bobot kategori harus 100', $page->instance()->getErrorBag()->first('mountedActions.0.data.categories'));
        $this->assertDatabaseCount('scoring_policies', 0);

        $rows[0]['weight'] = 50;
        $rows[1]['weight'] = 50;
        $rows[0]['minimum'] = 2;
        $page->fillForm(array_replace($data, ['categories' => $rows]))->callMountedAction()
            ->assertHasActionErrors(['categories']);
        $this->assertStringContainsString('minimal tiga penilai berbeda', $page->instance()->getErrorBag()->first('mountedActions.0.data.categories'));
        $this->assertDatabaseCount('scoring_policies', 0);

        $rows[0]['minimum'] = 3;
        $page->fillForm(array_replace($data, ['categories' => $rows]))->callMountedAction()->assertHasNoActionErrors();
        $policy = ScoringPolicy::where('name', 'Template QA')->firstOrFail();
        $snapshot = ScoringConfiguration::snapshot($policy);
        $this->assertSame(0.0, $snapshot['categories'][$rows[2]['reviewer_category_id']]['weight']);
        $this->assertSame(1, $snapshot['categories'][$rows[2]['reviewer_category_id']]['minimum']);
        $this->assertDatabaseCount('scoring_policies', 1);
    }

    public function test_edit_rejects_invalid_total_without_mutating_existing_policy(): void
    {
        $this->login();
        $rows = $this->rows();
        $rows[0]['weight'] = 50;
        $rows[1]['weight'] = 50;
        $rows[2]['weight'] = 0;
        // Existing versions normalized self minimum only in the frozen snapshot.
        $policy = ScoringPolicy::create(['name' => 'Existing QA', 'missing_policy' => 'strict', 'categories' => $rows]);
        $original = $policy->fresh()->categories;
        $rows[2]['minimum'] = 1;
        $rows[0]['weight'] = 40;

        $page = Livewire::test(ManageScoringPolicies::class)
            ->callAction(TestAction::make('edit')->table($policy), data: [
                'name' => 'Existing QA', 'missing_policy' => 'strict', 'categories' => $rows,
            ])
            ->assertHasActionErrors(['categories']);
        $this->assertStringContainsString('Total bobot kategori harus 100', $page->instance()->getErrorBag()->first('mountedActions.0.data.categories'));
        $this->assertSame($original, $policy->fresh()->categories);

        $rows[1]['weight'] = 60;
        Livewire::test(ManageScoringPolicies::class)
            ->callAction(TestAction::make('edit')->table($policy), data: [
                'name' => 'Existing QA', 'missing_policy' => 'strict', 'categories' => $rows,
            ])->assertHasNoActionErrors();
        $this->assertEquals(40, $policy->fresh()->categories[0]['weight']);
        $this->assertEquals(1, $policy->fresh()->categories[2]['minimum']);
    }

    private function login(): void
    {
        $hr = User::factory()->create(['role' => AdminRole::HumanResources, 'active' => true]);
        $this->actingAs($hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function rows(): array
    {
        $manager = ReviewerCategory::factory()->create(['name' => 'Atasan QA', 'is_self' => false]);
        $peer = ReviewerCategory::factory()->create(['name' => 'Rekan Sejawat QA', 'is_self' => false]);
        $self = ReviewerCategory::factory()->create(['name' => 'Penilaian Diri QA', 'is_self' => true]);

        return [
            ['reviewer_category_id' => $manager->id, 'weight' => 45, 'minimum' => 3],
            ['reviewer_category_id' => $peer->id, 'weight' => 45, 'minimum' => 3],
            ['reviewer_category_id' => $self->id, 'weight' => 10, 'minimum' => 3],
        ];
    }
}
