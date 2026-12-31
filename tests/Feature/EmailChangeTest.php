<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\EmailChanged;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The email gets the password resets. A person with a stolen session must not
 * change it without the password, and the old address must know of a change.
 */
class EmailChangeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->user = User::factory()->create(['email' => 'old@example.com']);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function save(array $input): TestResponse
    {
        return $this->actingAs($this->user)->put('/user/profile-information', [
            'name' => 'Ana',
            'email' => 'old@example.com',
            ...$input,
        ]);
    }

    public function test_a_new_email_needs_the_current_password(): void
    {
        $this->save(['email' => 'new@example.com'])->assertSessionHasErrorsIn('updateProfileInformation', 'current_password');
        $this->save(['email' => 'new@example.com', 'current_password' => 'wrong'])->assertSessionHasErrorsIn('updateProfileInformation', 'current_password');

        $this->assertSame('old@example.com', $this->user->fresh()->email);
        Notification::assertNothingSent();
    }

    public function test_the_current_password_changes_the_email_and_tells_the_old_address(): void
    {
        $this->save(['email' => 'new@example.com', 'current_password' => 'password'])->assertSessionHasNoErrors();

        $this->assertSame('new@example.com', $this->user->fresh()->email);
        Notification::assertSentOnDemand(
            EmailChanged::class,
            fn (EmailChanged $notice, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'old@example.com',
        );
    }

    public function test_a_new_name_needs_no_password(): void
    {
        $this->save(['name' => 'Berta'])->assertSessionHasNoErrors();

        $this->assertSame('Berta', $this->user->fresh()->name);
        Notification::assertNothingSent();
    }

    public function test_the_password_guesses_are_limited_for_each_user(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"]);
            $this->save(['email' => 'new@example.com', 'current_password' => "guess-{$i}"]);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99']);
        $this->save(['email' => 'new@example.com', 'current_password' => 'password'])->assertStatus(429);
        $this->assertSame('old@example.com', $this->user->fresh()->email);
    }
}
