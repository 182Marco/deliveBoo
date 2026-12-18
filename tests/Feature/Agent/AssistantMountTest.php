<?php

namespace Tests\Feature\Agent;

use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// the Blade frames offer the assistant to signed-in people only, and only while AGENT_ENABLED is on (no database needed)
class AssistantMountTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        return User::where('role', User::RESTAURATEUR)->orderBy('id')->firstOrFail();
    }

    public function test_the_partner_frame_mounts_the_assistant_when_enabled(): void
    {
        config(['agent.enabled' => true]);
        $this->withoutVite()->actingAs($this->owner())->get('/account/avatar')->assertOk()->assertSee('id="assistant-root"', false);
    }

    public function test_nothing_is_mounted_while_it_is_off(): void
    {
        config(['agent.enabled' => false]);
        $this->withoutVite()->actingAs($this->owner())->get('/account/avatar')->assertOk()->assertDontSee('assistant-root', false);
    }

    public function test_the_backoffice_frame_mounts_it_for_admins(): void
    {
        config(['agent.enabled' => true]);
        $admin = User::where('role', User::ADMIN)->orderBy('id')->firstOrFail();
        $this->withoutVite()->actingAs($admin)->get('/platform/maps')->assertOk()->assertSee('id="assistant-root"', false);
    }
}
