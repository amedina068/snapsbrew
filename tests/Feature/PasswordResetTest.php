<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_password_link_screen_can_be_rendered()
    {
        $response = $this->get('/forgot-password');

        $response->assertStatus(200);
    }

    public function test_reset_password_link_can_be_requested()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_reset_password_screen_can_be_rendered()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
            $response = $this->get('/reset-password/'.$notification->token);

            $response->assertStatus(200);

            return true;
        });
    }

    public function test_password_can_be_reset_with_valid_token()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
            $response = $this->post('/reset-password', [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'password',
                'password_confirmation' => 'password',
            ]);

            $response->assertSessionHasNoErrors();

            return true;
        });
    }

    /** The Laravel logo is the only SVG with this view box. */
    #[TestWith(['/forgot-password'])]
    #[TestWith(['/reset-password/token'])]
    public function test_the_password_pages_show_the_name_of_the_app_and_not_the_laravel_logo(string $path)
    {
        config(['app.name' => 'Diner Test']);

        $this->get($path)
            ->assertOk()
            ->assertSeeText('Diner Test')
            ->assertDontSee('viewBox="0 0 316 316"', false);
    }

    public function test_a_reset_form_with_an_error_does_not_keep_the_token_in_the_session()
    {
        $user = User::factory()->create();

        $this->post('/reset-password', [
            'token' => 'the-reset-token',
            'email' => $user->email,
            'password' => '',
        ])->assertSessionHasErrors('password');

        $this->assertSame($user->email, session()->getOldInput('email'));
        $this->assertNull(session()->getOldInput('token'));
    }
}
