<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_can_be_updated(): void
    {
        $user = User::factory()->create([
            'name' => '旧名字',
            'email' => 'old@example.com',
            'email_verified_at' => now(),
        ]);
        $token = $user->createToken('phpunit')->plainTextToken;

        $this->withToken($token)
            ->putJson('/api/v1/profile', [
                'name' => '新名字',
                'email' => 'new@example.com',
            ])
            ->assertOk()
            ->assertJsonPath('data.user.name', '新名字')
            ->assertJsonPath('data.user.email', 'new@example.com')
            ->assertJsonPath('data.user.email_verified_at', null);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => '新名字',
            'email' => 'new@example.com',
        ]);
    }

    public function test_profile_email_must_be_unique(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);
        $user = User::factory()->create(['email' => 'mine@example.com']);
        $token = $user->createToken('phpunit')->plainTextToken;

        $this->withToken($token)
            ->putJson('/api/v1/profile', [
                'name' => '名字',
                'email' => 'taken@example.com',
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_password_can_be_updated_and_other_tokens_are_revoked(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $user->createToken('other-device');
        $current = $user->createToken('current-device')->plainTextToken;

        $this->withToken($current)
            ->putJson('/api/v1/profile/password', [
                'current_password' => 'password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'new-password',
            'device_name' => 'phpunit',
        ])->assertOk();
    }

    public function test_password_update_requires_the_current_password(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $token = $user->createToken('phpunit')->plainTextToken;

        $this->withToken($token)
            ->putJson('/api/v1/profile/password', [
                'current_password' => 'wrong-password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['current_password']);
    }
}
