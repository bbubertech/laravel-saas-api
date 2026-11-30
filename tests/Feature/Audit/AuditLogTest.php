<?php

namespace Tests\Feature\Audit;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PlanSeeder::class);
        $tenant = Tenant::factory()->create(['plan_id' => Plan::where('slug', 'growth')->value('id')]);
        $this->owner = $this->signIn('owner', $tenant);
    }

    public function test_customer_changes_are_recorded_with_old_and_new_values(): void
    {
        $id = $this->postJson('/api/v1/customers', ['name' => 'Ada'])->json('data.id');
        $this->patchJson("/api/v1/customers/{$id}", ['name' => 'Ada Lovelace']);
        $this->deleteJson("/api/v1/customers/{$id}");

        $logs = AuditLog::where('auditable_type', 'customer')->where('auditable_id', $id)->orderBy('id')->get();

        $this->assertSame(['created', 'updated', 'deleted'], $logs->pluck('event')->all());
        $this->assertSame(['name' => 'Ada'], $logs[1]->old_values);
        $this->assertSame(['name' => 'Ada Lovelace'], $logs[1]->new_values);
        $this->assertSame($this->owner->id, $logs[0]->user_id);
        $this->assertSame($this->owner->tenant_id, $logs[0]->tenant_id);
    }

    public function test_hidden_attributes_like_passwords_are_never_logged(): void
    {
        $user = User::factory()->for($this->owner->tenant)->create();
        $user->update(['password' => 'another-secret']);

        $logs = AuditLog::where('auditable_type', 'user')->where('auditable_id', $user->id)->get();

        $this->assertNotEmpty($logs);
        foreach ($logs as $log) {
            $this->assertArrayNotHasKey('password', $log->new_values ?? []);
            $this->assertArrayNotHasKey('password', $log->old_values ?? []);
        }
    }

    public function test_log_can_be_filtered_by_event_and_subject(): void
    {
        $customer = Customer::factory()->for($this->owner->tenant)->create();
        $customer->update(['company' => 'Initech']);

        $this->getJson('/api/v1/audit-logs?subject_type=customer&event=updated')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.subject.id', $customer->id)
            ->assertJsonPath('data.0.new_values.company', 'Initech');
    }

    public function test_entries_of_other_companies_are_not_visible(): void
    {
        Customer::factory()->for(Tenant::factory())->create();

        $this->getJson('/api/v1/audit-logs?subject_type=customer')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_members_cannot_read_the_audit_log(): void
    {
        $this->signIn('member', $this->owner->tenant);

        $this->getJson('/api/v1/audit-logs')->assertForbidden();
    }

    public function test_the_audit_log_requires_a_plan_that_includes_it(): void
    {
        $this->owner->tenant->update(['plan_id' => Plan::where('slug', 'starter')->value('id')]);

        $this->getJson('/api/v1/audit-logs')->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan');
    }
}
