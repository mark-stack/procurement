<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * What the owner of an address is told when somebody registers with it a second time.
 *
 * The registration form cannot say "that address is taken" - that is a free check of who has an
 * account here - so it answers every caller the same way, and this is where the real answer goes: to
 * the only person entitled to it. It carries no link that signs anyone in.
 */
class RegistrationAttemptedEmail extends Notification implements ShouldQueue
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
        return (new MailMessage)
            ->subject('Someone tried to register with your email address')
            ->line('Someone has just tried to create a '.config('app.name').' account with this email address, which already has one.')
            ->line('If that was you, you do not need to do anything: sign in as usual, or reset your password if you have forgotten it.')
            ->action('Sign in', route('login'))
            ->line('If it was not you, you can ignore this email. Nothing about your account has changed.');
    }
}
