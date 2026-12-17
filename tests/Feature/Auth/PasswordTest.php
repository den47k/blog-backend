<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\EmailOtpNotification;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithAuth;
use Tests\TestCase;

class PasswordTest extends TestCase
{
    use InteractsWithAuth;

    private const NEW_PASSWORD = 'a-brand-new-password';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    private function sentCode(User $user): string
    {
        $code = null;

        Notification::assertSentTo($user, EmailOtpNotification::class, function (EmailOtpNotification $n) use (&$code) {
            $code = $n->code;

            return $n->purpose === 'set_password';
        });

        return $code;
    }

    // ------------------------------------------------------------------- me

    public function test_me_tells_whether_the_user_has_a_password(): void
    {
        $withPassword = User::factory()->create(['password_changed_at' => now()]);
        $oauthOnly = User::factory()->create();

        $this->withBearer($this->tokenFor($withPassword))
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.hasPassword', true);

        $this->withBearer($this->tokenFor($oauthOnly))
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.hasPassword', false);
    }

    // --------------------------------------------------------------- change

    public function test_change_sets_the_new_password_and_signs_out_other_devices(): void
    {
        $user = User::factory()->create(['password_changed_at' => now()->subYear()]);
        $current = $this->login($user, 'Laptop');
        $other = $this->login($user, 'Phone');

        $this->withBearer($current['token'])
            ->putJson('/api/auth/password', [
                'current_password' => UserFactory::PASSWORD,
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])
            ->assertNoContent();

        $user->refresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->password));
        $this->assertTrue($user->password_changed_at->isToday());

        $this->assertDatabaseHas('devices', ['id' => $current['device_id']]);
        $this->assertDatabaseMissing('devices', ['id' => $other['device_id']]);

        $this->withBearer($current['token'])->getJson('/api/auth/me')->assertOk();
        $this->withBearer($other['token'])->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_change_rejects_a_wrong_current_password(): void
    {
        $user = User::factory()->create(['password_changed_at' => now()]);

        $this->withBearer($this->tokenFor($user))
            ->putJson('/api/auth/password', [
                'current_password' => 'not-my-password',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        $this->assertTrue(Hash::check(UserFactory::PASSWORD, $user->fresh()->password));
    }

    public function test_change_is_refused_without_a_password(): void
    {
        $user = User::factory()->create();

        $this->withBearer($this->tokenFor($user))
            ->putJson('/api/auth/password', [
                'current_password' => UserFactory::PASSWORD,
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_change_validates_the_new_password(): void
    {
        $user = User::factory()->create(['password_changed_at' => now()]);

        $this->withBearer($this->tokenFor($user))
            ->putJson('/api/auth/password', [
                'current_password' => UserFactory::PASSWORD,
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => 'something-else',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    // ------------------------------------------------------------------ set

    public function test_set_code_emails_a_code_to_a_user_without_a_password(): void
    {
        $user = User::factory()->create();

        $this->withBearer($this->tokenFor($user))
            ->postJson('/api/auth/password/set/code')
            ->assertNoContent();

        $this->assertMatchesRegularExpression('/^\d{6}$/', $this->sentCode($user));
    }

    public function test_set_code_is_refused_when_a_password_exists(): void
    {
        $user = User::factory()->create(['password_changed_at' => now()]);

        $this->withBearer($this->tokenFor($user))
            ->postJson('/api/auth/password/set/code')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        Notification::assertNothingSent();
    }

    public function test_set_with_the_code_sets_the_password_and_signs_out_other_devices(): void
    {
        $user = User::factory()->create();
        $current = $this->login($user, 'Laptop');
        $other = $this->login($user, 'Phone');

        $this->withBearer($current['token'])->postJson('/api/auth/password/set/code')->assertNoContent();

        $this->withBearer($current['token'])
            ->postJson('/api/auth/password/set', [
                'otp' => $this->sentCode($user),
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])
            ->assertNoContent();

        $user->refresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->password));
        $this->assertNotNull($user->password_changed_at);

        $this->assertDatabaseHas('devices', ['id' => $current['device_id']]);
        $this->assertDatabaseMissing('devices', ['id' => $other['device_id']]);
    }

    public function test_set_rejects_a_wrong_code(): void
    {
        $user = User::factory()->create();
        $token = $this->tokenFor($user);

        $this->withBearer($token)->postJson('/api/auth/password/set/code')->assertNoContent();
        $code = $this->sentCode($user);

        $this->withBearer($token)
            ->postJson('/api/auth/password/set', [
                'otp' => $code === '000000' ? '111111' : '000000',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['otp']);

        $this->assertNull($user->fresh()->password_changed_at);
    }

    public function test_set_is_refused_when_a_password_exists(): void
    {
        $user = User::factory()->create(['password_changed_at' => now()]);

        $this->withBearer($this->tokenFor($user))
            ->postJson('/api/auth/password/set', [
                'otp' => '123456',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->assertTrue(Hash::check(UserFactory::PASSWORD, $user->fresh()->password));
    }

    public function test_password_routes_require_a_full_session(): void
    {
        $this->putJson('/api/auth/password')->assertUnauthorized();
        $this->postJson('/api/auth/password/set/code')->assertUnauthorized();
        $this->postJson('/api/auth/password/set')->assertUnauthorized();
    }
}
