<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\EmailConfirmationNotification;
use App\Support\OutgoingMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Confirmation of the e-mail address of the signed-in account (see EmailOwnership for what waits for it).
 */
class EmailConfirmationController extends Controller
{
    public function send(Request $request): RedirectResponse
    {
        $user = $this->user($request);

        if ($user->hasVerifiedEmail()) {
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Seu e-mail já está confirmado.']);
        } elseif (! OutgoingMail::smtpActive()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'O envio de e-mails está indisponível agora. Tente mais tarde.']);
        } else {
            $user->notify(new EmailConfirmationNotification);
            Inertia::flash('toast', ['type' => 'success', 'message' => "Enviamos o link para {$user->email}. Confira também o spam."]);
        }

        return back();
    }

    /**
     * The link of the message. It asks for the sign-in of the same account: a mail scanner that opens links, or a person
     * whose address was typed by someone else, never confirms it by accident.
     */
    public function confirm(Request $request, int $user, string $hash): RedirectResponse
    {
        $account = $this->user($request);

        if (! $request->hasValidSignature(absolute: false) || $account->getKey() !== $user || ! hash_equals(EmailConfirmationNotification::hash($account), $hash)) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'Este link é inválido, expirou ou pertence a outra conta. Peça um novo no painel.']);

            return to_route('dashboard');
        }

        if (! $account->hasVerifiedEmail()) {
            $account->markEmailAsVerified();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'E-mail confirmado.']);

        return to_route('dashboard');
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
