<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Services\OAuthConnections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Laravel\Sanctum\PersonalAccessToken;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    public function __construct(private OAuthConnections $oauthConnections) {}

    /**
     * Validate and reset the user's forgotten password.
     *
     * A reset recovers a stolen account, and the thief can hold an API token or
     * an OAuth connection. So the reset also revokes them. The signed URL keys
     * stay, because the published images of the company use them. They open no
     * API route.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        DB::transaction(function () use ($user, $input): void {
            $user->forceFill([
                'password' => Hash::make($input['password']),
            ])->save();

            $user->tokens()->get()
                ->reject(fn (PersonalAccessToken $token): bool => $token->abilities === ['signed_url'])
                ->each->delete();

            $this->oauthConnections->revokeAll($user);
        });
    }
}
