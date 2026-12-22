<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\SystemConfiguration;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SystemConfigurationBooleanTypeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const KEY = 'auto_downgrade_subscriptions_enabled';

    private User $admin;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(SystemConfigurationSeeder::class);

        $this->branch = Branch::factory()->create(['is_active' => true]);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->admin->branches()->attach($this->branch->id, ['assigned_at' => now(), 'assigned_by' => null]);
    }

    private function asAdmin(): static
    {
        Sanctum::actingAs($this->admin, ['staff']);

        return $this->withHeaders(['X-Branch-Id' => $this->branch->id]);
    }

    private function asUserWithRole(string $role): static
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->branches()->attach($this->branch->id, ['assigned_at' => now(), 'assigned_by' => null]);

        Sanctum::actingAs($user, ['staff']);

        return $this->withHeaders(['X-Branch-Id' => $this->branch->id]);
    }

    public function test_seeded_boolean_key_appears_in_the_configuration_list(): void
    {
        $response = $this->asAdmin()->getJson('/api/v1/system-configurations');

        $response->assertOk();
        $response->assertJsonFragment([
            'key' => self::KEY,
            'value' => '0',
            'type' => 'boolean',
        ]);
    }

    public function test_admin_enabling_the_toggle_stores_a_literal_one_not_an_empty_string(): void
    {
        $response = $this->asAdmin()->putJson('/api/v1/system-configurations/'.self::KEY, [
            'value' => true,
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('system_configurations', [
            'key' => self::KEY,
            'value' => '1',
        ]);
        $this->assertTrue(SystemConfiguration::getValue(self::KEY));
    }

    public function test_admin_disabling_the_toggle_stores_a_literal_zero(): void
    {
        $this->asAdmin()->putJson('/api/v1/system-configurations/'.self::KEY, ['value' => true]);

        $response = $this->asAdmin()->putJson('/api/v1/system-configurations/'.self::KEY, [
            'value' => false,
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('system_configurations', [
            'key' => self::KEY,
            'value' => '0',
        ]);
        $this->assertFalse(SystemConfiguration::getValue(self::KEY));
    }

    public function test_non_admin_role_is_forbidden_from_changing_the_toggle(): void
    {
        $this->asUserWithRole('manager')
            ->putJson('/api/v1/system-configurations/'.self::KEY, ['value' => true])
            ->assertForbidden();
    }
}
