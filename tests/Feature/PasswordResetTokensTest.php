<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * A password reset recovers a stolen account. The thief can hold an API token
 * of the account, so the reset revokes the tokens too.
 */
class PasswordResetTokensTest extends TestCase
{
    use RefreshDatabase;

    private function resetPassword(User $user): void
    {
        $this->post('/reset-password', [
            'token' => Password::createToken($user),
            'email' => $user->email,
            'password' => 'a-new-Passw0rd!',
            'password_confirmation' => 'a-new-Passw0rd!',
        ])->assertSessionHasNoErrors()->assertRedirect('/login');
    }

    public function test_a_password_reset_revokes_the_api_tokens_of_the_user_only(): void
    {
        $user = User::factory()->create();
        $user->createToken('CI');
        $other = User::factory()->create();
        $other->createToken('Other');

        $this->resetPassword($user);

        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(1, $other->tokens()->count());
    }

    public function test_a_reset_with_a_wrong_link_keeps_the_api_tokens(): void
    {
        $user = User::factory()->create();
        $user->createToken('CI');

        $this->post('/reset-password', [
            'token' => 'wrong',
            'email' => $user->email,
            'password' => 'a-new-Passw0rd!',
            'password_confirmation' => 'a-new-Passw0rd!',
        ])->assertSessionHasErrors('email');

        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_the_password_command_revokes_the_api_tokens(): void
    {
        $user = User::factory()->create();
        $user->createToken('CI');

        $this->artisan('snapsbrew:user:password', ['email' => $user->email, '--password' => 'a-new-Passw0rd!'])
            ->expectsOutputToContain('Revoked all the API tokens of this user.')
            ->assertSuccessful();

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_the_reset_email_says_that_the_tokens_stop_working(): void
    {
        $user = User::factory()->create();
        $mail = (new ResetPassword('the-token'))->toMail($user);

        $this->assertStringContainsString('revokes all your API tokens', implode(' ', [...$mail->introLines, ...$mail->outroLines]));
        $this->assertSame(route('password.reset', ['token' => 'the-token', 'email' => $user->email]), $mail->actionUrl);
    }

    public function test_the_reset_page_says_that_the_tokens_stop_working(): void
    {
        $this->get('/reset-password/a-token?email=person@example.test')
            ->assertOk()
            ->assertSee('revokes all your API tokens');
    }

    public function test_a_password_reset_keeps_the_signed_url_keys(): void
    {
        $user = User::factory()->create();
        $key = $user->createSignedUrlToken();
        $user->createToken('CI', ['api_requests']);

        $this->resetPassword($user);

        // The published images of the company use this key.
        $this->assertSame([$key->token_id], $user->tokens()->pluck('id')->all());
    }
}
