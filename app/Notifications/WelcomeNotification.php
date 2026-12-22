<?php

namespace App\Notifications;

use App\Models\User;
use App\Support\OutgoingMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Welcome e-mail for a new account: the owner who registered the company, or a member added to the team. The
 * account works from the start; the owner's message carries the link that confirms the address. Sent through the queue, and only when SMTP is active
 * (see OutgoingMail): without it the message is skipped instead of being written to the log.
 */
class WelcomeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @var int
     */
    public $tries = 3;

    /**
     * @param  string  $companyName  The company the account belongs to.
     * @param  bool  $addedByTeam  True for a member created by the company's team, false for the owner who registered.
     */
    public function __construct(
        public string $companyName,
        public bool $addedByTeam = false,
    ) {
        $this->afterCommit();
    }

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
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return OutgoingMail::smtpActive();
    }

    public function toMail(User $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('Boas-vindas à VetorSmart')
            ->greeting('Olá, '.$notifiable->name.'!');

        $message = $this->addedByTeam
            ? $message->line("Você foi adicionado à equipe de {$this->companyName} na VetorSmart. Use o e-mail e a senha que a empresa definiu para entrar.")
            : $message->line("A conta de {$this->companyName} na VetorSmart está pronta. Você já pode configurar o atendimento, a agenda e o site da empresa.");

        // The owner confirms the address from this same message, so the registration sends only one e-mail.
        $message = $this->addedByTeam || $notifiable->hasVerifiedEmail()
            ? $message->action('Acessar o painel', route('login'))
            : $message
                ->line('Confirme seu e-mail para enviar mensagens aos seus clientes e contratar um plano.')
                ->action('Confirmar e-mail', EmailConfirmationNotification::link($notifiable))
                ->line(EmailConfirmationNotification::validity());

        return $message
            ->line('Se você não reconhece este cadastro, responda a este e-mail.')
            ->salutation('Equipe VetorSmart');
    }
}
