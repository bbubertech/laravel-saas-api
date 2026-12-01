<?php

namespace Tests\Feature\Bulk;

use App\Jobs\Imports\StartCustomerImport;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CustomerTransferTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->seed(PlanSeeder::class);
        $tenant = Tenant::factory()->create(['plan_id' => Plan::where('slug', 'growth')->value('id')]);
        $this->owner = $this->signIn('owner', $tenant);
    }

    public function test_csv_import_creates_customers_and_reports_bad_rows(): void
    {
        $csv = "Name,Email,Phone,Company\n"
            ."Ada Lovelace,ada@example.test,,Analytical\n"
            ."Alan Turing,alan@example.test,,Bletchley\n"
            .",missing-name@example.test,,\n"
            ."Grace Hopper,not-an-email,,Navy\n";

        $response = $this->postJson('/api/v1/customers/import', [
            'file' => UploadedFile::fake()->createWithContent('customers.csv', $csv),
        ])->assertAccepted();

        $this->getJson('/api/v1/imports/'.$response->json('data.id'))
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.total_rows', 4)
            ->assertJsonPath('data.processed_rows', 4)
            ->assertJsonPath('data.failed_rows', 2)
            ->assertJsonPath('data.progress', 100)
            ->assertJsonPath('data.errors.0.line', 4)
            ->assertJsonPath('data.errors.1.line', 5);

        $this->assertSame(2, Customer::where('tenant_id', $this->owner->tenant_id)->count());
    }

    public function test_import_updates_existing_customers_matched_by_email(): void
    {
        Customer::factory()->for($this->owner->tenant)->create(['email' => 'ada@example.test', 'company' => 'Old']);

        $this->postJson('/api/v1/customers/import', [
            'file' => UploadedFile::fake()->createWithContent('c.csv', "name,email,company\nAda,ada@example.test,New\n"),
        ])->assertAccepted();

        $this->assertSame(1, Customer::where('tenant_id', $this->owner->tenant_id)->count());
        $this->assertSame('New', Customer::where('email', 'ada@example.test')->value('company'));
    }

    public function test_import_runs_on_the_bulk_queue(): void
    {
        Queue::fake();

        $this->postJson('/api/v1/customers/import', [
            'file' => UploadedFile::fake()->createWithContent('c.csv', "name\nAda\n"),
        ])->assertAccepted()->assertJsonPath('data.status', 'pending');

        Queue::assertPushedOn('bulk', StartCustomerImport::class);
    }

    public function test_import_needs_a_plan_with_bulk_import(): void
    {
        $this->owner->tenant->update(['plan_id' => Plan::where('slug', 'starter')->value('id')]);

        $this->postJson('/api/v1/customers/import', [
            'file' => UploadedFile::fake()->createWithContent('c.csv', "name\nAda\n"),
        ])->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan');
    }

    public function test_export_writes_a_csv_available_through_a_signed_link(): void
    {
        Customer::factory()->count(3)->for($this->owner->tenant)->create();
        Customer::factory()->for(Tenant::factory())->create();

        $id = $this->postJson('/api/v1/customers/export')->assertAccepted()->json('data.id');
        $url = $this->getJson("/api/v1/exports/{$id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.rows', 3)
            ->json('data.download_url');

        $this->assertNotNull($url);
        $this->get($url)->assertOk()->assertDownload("customers-{$id}.csv");
        $this->get("/api/v1/exports/{$id}/download")->assertForbidden();
    }

    public function test_imports_of_another_company_are_not_visible(): void
    {
        $other = $this->userWithRole('owner', Tenant::factory()->create(['plan_id' => $this->owner->tenant->plan_id]));
        $this->actingAs($other, 'api');
        $id = $this->postJson('/api/v1/customers/import', [
            'file' => UploadedFile::fake()->createWithContent('c.csv', "name\nAda\n"),
        ])->json('data.id');

        $this->actingAs($this->owner, 'api');

        $this->getJson("/api/v1/imports/{$id}")->assertNotFound();
    }
}
