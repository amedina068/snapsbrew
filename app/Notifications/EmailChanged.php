<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the old address that the email of an account changed. The new address
 * gets the password resets, so the owner of the account must know of a change
 * that another person made.
 *
 * The text does not show the new address, because the person who made the
 * change chose it.
 */
class EmailChanged extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $app = config('app.name');

        return (new MailMessage)
            ->subject("The email address of your {$app} account changed")
            ->line("Your {$app} account has a new email address. This address no longer opens the account.")
            ->line('If you made this change, you do not need to do anything.')
            ->line("If you did not make this change, tell the owner of this {$app} instance at once. The owner can find the account with `snapsbrew:user:list` and set a new password with `snapsbrew:user:password`.");
    }
}
