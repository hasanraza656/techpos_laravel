<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UserPreferencesTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_picks_interface_language_and_me_returns_it(): void
    {
        $this->seed();
        $user = User::factory()->create();
        $this->actingAs($user, 'web');
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.locale', null);
        $this->putJson('/api/v1/account/preferences', ['locale' => 'ur'])->assertOk()->assertExactJson(['locale' => 'ur']);
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.locale', 'ur');
        $this->assertTrue(DB::table('audit_logs')->where('action', 'account.preferences_updated')->exists());
        // Null goes back to following the business default.
        $this->putJson('/api/v1/account/preferences', ['locale' => null])->assertOk()->assertExactJson(['locale' => null]);
        $this->assertNull($user->fresh()->locale);
    }

    public function test_only_translated_languages_are_accepted_and_guests_are_rejected(): void
    {
        $this->seed();
        $user = User::factory()->create();
        $this->actingAs($user, 'web');
        $this->putJson('/api/v1/account/preferences', ['locale' => 'ar'])->assertUnprocessable()->assertJsonValidationErrors(['locale']);
        $this->putJson('/api/v1/account/preferences', [])->assertUnprocessable()->assertJsonValidationErrors(['locale']);
        $this->assertNull($user->fresh()->locale);
    }

    public function test_guest_cannot_set_preferences(): void
    {
        $this->putJson('/api/v1/account/preferences', ['locale' => 'ur'])->assertUnauthorized();
    }
}
