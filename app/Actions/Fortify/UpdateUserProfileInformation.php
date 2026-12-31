<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Notifications\EmailChanged;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    /**
     * Validate and update the given user's profile information.
     *
     * The new address gets the password resets. So a stolen session must not be
     * enough to change it: a new email needs the current password.
     *
     * @param  array<string, string>  $input
     */
    public function update(User $user, array $input): void
    {
        // The users table stores the email in lowercase. Lowercase it before
        // the unique rule, which compares with case on SQLite.
        if (is_string($input['email'] ?? null)) {
            $input['email'] = Str::lower(trim($input['email']));
        }

        $emailChanged = ($input['email'] ?? null) !== $user->email;

        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email:strict',
                'max:255',
                Rule::unique('users')->ignore($user->id),
            ],
            'current_password' => $emailChanged ? ['required', 'string', 'current_password:web'] : ['exclude'],
        ], [
            'current_password.required' => 'Enter your current password to change the email address.',
        ])->validateWithBag('updateProfileInformation');

        $oldEmail = $user->email;

        $user->forceFill([
            'name' => $input['name'],
            'email' => $input['email'],
        ])->save();

        if ($emailChanged) {
            // A mail fault must not undo the change. The log keeps the fault.
            rescue(fn () => Notification::route('mail', $oldEmail)->notify(new EmailChanged));
        }
    }
}
