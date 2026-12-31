<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * The login limit counts the email that the visitor types. So another
 * spelling of the email of a user must not log in.
 */
class LoginEmailMatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_another_spelling_of_the_email_does_not_log_in(): void
    {
        User::factory()->create(['email' => 'ana@example.com']);
        $this->compareEmailsAsMySql();

        $this->post('/login', ['email' => "an\u{200B}a@example.com", 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_the_password_command_returns_a_one_time_login_link(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com']);

        Artisan::call('snapsbrew:user:password', ['email' => 'ana@example.com', '--generate' => true, '--json' => true]);
        $url = json_decode(Artisan::output(), true)['data']['login_url'];

        $this->get($url);
        $this->assertAuthenticatedAs($user);
    }

    /**
     * MySQL ignores some characters when it compares an email. SQLite
     * does not, so this provider finds the user as MySQL does.
     */
    private function compareEmailsAsMySql(): void
    {
        Auth::provider('as-mysql', fn ($app, array $config) => new class($app['hash'], $config['model']) extends EloquentUserProvider
        {
            public function retrieveByCredentials(array $credentials)
            {
                $credentials['email'] = str_replace("\u{200B}", '', $credentials['email']);

                return parent::retrieveByCredentials($credentials);
            }
        });
        config(['auth.providers.users.driver' => 'as-mysql']);
        Auth::forgetGuards();
    }
}
