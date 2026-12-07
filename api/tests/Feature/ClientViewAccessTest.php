<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClientViewAccessTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function grant(User $u, string ...$keys): void
    {
        foreach ($keys as $k) {
            DB::table('user_permissions')->insert(['user_id' => $u->id, 'permission_id' => DB::table('permissions')->where('key', $k)->value('id'), 'allowed' => true]);
        }
        app(\App\Support\Permissions::class)->flush();
    }

    private function setUpClient(): array
    {
        $admin = User::factory()->admin()->create();
        $c = Client::create(['company_name' => 'Acme', 'state' => 'Kerala', 'account_manager_id' => $admin->id]);
        \App\Models\Invoice::forceCreate(['client_id' => $c->id, 'invoice_no' => 'DFP-1', 'status' => 'unpaid', 'issue_date' => today(), 'due_date' => today()->subDay(),
            'subtotal' => 1000, 'total' => 1180, 'amount_paid' => 180]);

        return [$admin, $c];
    }

    public function test_view_only_employee_sees_client_details_but_not_amounts(): void
    {
        [, $c] = $this->setUpClient();
        $emp = User::factory()->create(['clients_scope' => 'all']);
        $this->grant($emp, 'clients.view');
        Sanctum::actingAs($emp);

        $this->getJson('/v1/clients')->assertOk()->assertJsonPath('data.0.company_name', 'Acme')->assertJsonPath('data.0.outstanding', null);
        $this->getJson("/v1/clients/{$c->id}")->assertOk()->assertJsonPath('company_name', 'Acme')
            ->assertJsonPath('stats', ['billed' => null, 'paid' => null, 'outstanding' => null, 'overdue' => null]);
    }

    public function test_staff_with_invoice_access_see_amounts(): void
    {
        [, $c] = $this->setUpClient();
        $emp = User::factory()->create(['clients_scope' => 'all']);
        $this->grant($emp, 'clients.view', 'invoices.view');
        Sanctum::actingAs($emp);

        $this->getJson('/v1/clients')->assertJsonPath('data.0.outstanding', 1000);
        $this->getJson("/v1/clients/{$c->id}")->assertJsonPath('stats.billed', 1180)->assertJsonPath('stats.outstanding', 1000)->assertJsonPath('stats.overdue', 1);
    }

    public function test_theirs_scope_only_shows_managed_clients(): void
    {
        [, $c] = $this->setUpClient();
        $emp = User::factory()->create();
        $this->grant($emp, 'clients.view');
        Sanctum::actingAs($emp);

        $this->getJson('/v1/clients')->assertJsonCount(0, 'data');
        $this->getJson("/v1/clients/{$c->id}")->assertForbidden();
    }
}
