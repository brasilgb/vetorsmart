<?php

namespace App\Notifications;

use App\Models\User;
use App\Support\OutgoingMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * The link that confirms the address of an account, sent through the queue. The link names the address, so it stops
 * working when the e-mail is changed, and it only confirms for the signed-in owner of the account.
 */
class EmailConfirmationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    private const int LINK_HOURS = 24;

    /**
     * @var int
     */
    public $tries = 3;

    /**
     * Seconds to wait between attempts.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Checked again by the worker, at delivery time.
     */
    public function shouldSend(User $notifiable, string $channel): bool
    {
        return OutgoingMail::smtpActive() && ! $notifiable->hasVerifiedEmail();
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Confirme seu e-mail · VetorSmart')
            ->greeting('Confirme seu e-mail')
            ->line('Use o botão abaixo para confirmar que este endereço é seu.')
            ->action('Confirmar e-mail', self::link($notifiable))
            ->line(self::validity())
            ->line('Se você não criou uma conta na VetorSmart, ignore esta mensagem.')
            ->salutation('Equipe VetorSmart');
    }

    public static function link(User $user): string
    {
        return config('platform.public_url').URL::temporarySignedRoute(
            'email-confirmation.confirm',
            now()->addHours(self::LINK_HOURS),
            ['user' => $user->getKey(), 'hash' => self::hash($user)],
            absolute: false,
        );
    }

    public static function hash(User $user): string
    {
        return sha1($user->getEmailForVerification());
    }

    public static function validity(): string
    {
        return 'O link vale por '.self::LINK_HOURS.' horas. Depois disso, peça outro no painel.';
    }
}
