@php
    $flash = session('appointment_status');
    $title = match ($state) {
        'pending' => 'Confirme seu atendimento',
        'confirmed' => ($asksCustomer ?? true) ? 'Presença confirmada' : 'Agendamento confirmado',
        'awaiting_team' => 'Pedido de horário recebido',
        'cancelled' => 'Agendamento cancelado',
        'closed' => 'Agendamento encerrado',
        default => 'Link indisponível',
    };
@endphp
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $title }}{{ isset($business) ? ' · '.$business : '' }}</title>
    <style>
        :root { --accent: {{ $accent ?? '#2563EB' }}; --accent-dark: color-mix(in srgb, var(--accent) 82%, #000); --text: #0B1220; --muted: #475569; --border: #CBD5E1; --ok: #15803D; --ok-tone: #DCFCE7; --warn-tone: #FEF3C7; --danger: #B91C1C; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; color: var(--text); background: #F8FAFC; line-height: 1.55; font-size: 16px; }
        main { max-width: 480px; margin: 0 auto; padding: 32px 16px 48px; }
        .card { background: #fff; border: 1px solid var(--border); border-radius: 16px; padding: 24px 20px; }
        .business { font-weight: 700; color: var(--muted); margin: 0 0 4px; font-size: .95rem; }
        h1 { font-size: 1.5rem; line-height: 1.25; margin: 0 0 16px; }
        dl { margin: 0 0 20px; display: grid; gap: 10px; }
        dt { font-size: .85rem; color: var(--muted); }
        dd { margin: 0; font-weight: 600; }
        .notice { border-radius: 10px; padding: 12px 14px; margin: 0 0 20px; }
        .notice.ok { background: var(--ok-tone); color: #14532D; }
        .notice.warn { background: var(--warn-tone); color: #713F12; }
        form { margin: 0; }
        .actions { display: grid; gap: 12px; }
        button { width: 100%; min-height: 52px; border-radius: 12px; font: inherit; font-weight: 700; cursor: pointer; }
        button.primary { background: var(--accent); color: #fff; border: 0; }
        button.primary:hover { background: var(--accent-dark); }
        button.danger { background: #fff; color: var(--danger); border: 1px solid var(--danger); }
        button:focus-visible, textarea:focus-visible, summary:focus-visible { outline: 3px solid var(--text); outline-offset: 2px; }
        details { border-top: 1px solid var(--border); padding-top: 16px; margin-top: 8px; }
        summary { cursor: pointer; color: var(--danger); font-weight: 600; min-height: 44px; display: flex; align-items: center; }
        label { display: block; font-weight: 600; margin: 12px 0 6px; }
        textarea { width: 100%; min-height: 96px; font: inherit; padding: 12px; border: 1px solid #94A3B8; border-radius: 10px; resize: vertical; margin-bottom: 12px; }
        .error { color: var(--danger); font-size: .9rem; margin: -6px 0 12px; }
        .contact { margin: 20px 0 0; color: var(--muted); font-size: .9rem; }
        footer { text-align: center; color: var(--muted); font-size: .8rem; margin-top: 24px; }
    </style>
</head>
<body>
<main>
    <div class="card">
        @if ($state === 'unavailable')
            <h1>{{ $title }}</h1>
            <p>Este link não é mais válido. O agendamento pode ter sido remarcado, e nesse caso você recebeu um novo link, ou o horário já passou.</p>
            <p>Para qualquer dúvida, fale diretamente com a empresa.</p>
        @else
            <p class="business">{{ $business }}</p>
            <h1>{{ $title }}</h1>

            @if ($flash === 'confirmed')
                <p class="notice ok" role="status">Obrigado! A empresa foi avisada de que você confirmou o atendimento.</p>
            @elseif ($flash === 'cancelled')
                <p class="notice warn" role="status">Seu agendamento foi cancelado e o horário foi liberado. A empresa foi avisada.</p>
            @elseif ($state === 'awaiting_team')
                <p class="notice warn">O horário está reservado e aguarda a confirmação da empresa. Você recebe um e-mail quando ela confirmar.</p>
            @elseif ($state === 'closed')
                <p class="notice warn">Este atendimento já começou ou não pode mais ser alterado por aqui. Fale com a empresa.</p>
            @endif

            <dl>
                <div><dt>Serviço</dt><dd>{{ $service }}</dd></div>
                <div><dt>Data</dt><dd>{{ $date }}</dd></div>
                <div><dt>Horário</dt><dd>{{ $time }} <span style="font-weight:400;color:var(--muted)">(horário local da empresa)</span></dd></div>
                @if ($professional)
                    <div><dt>Profissional</dt><dd>{{ $professional }}</dd></div>
                @endif
            </dl>

            @if (in_array($state, ['pending', 'confirmed', 'awaiting_team'], true))
                <div class="actions">
                    @if ($state === 'pending')
                        <form method="POST" action="{{ $confirmUrl }}">
                            @csrf
                            <button type="submit" class="primary">Confirmar presença</button>
                        </form>
                    @elseif ($state === 'confirmed')
                        <p class="notice ok">{{ ($asksCustomer ?? true) ? 'Sua presença está confirmada.' : 'Seu agendamento está confirmado.' }}</p>
                    @endif

                    <details @if ($errors->has('reason')) open @endif>
                        <summary>Não vou poder comparecer</summary>
                        <form method="POST" action="{{ $cancelUrl }}">
                            @csrf
                            <label for="reason">Motivo <span style="font-weight:400;color:var(--muted)">(opcional)</span></label>
                            <textarea id="reason" name="reason" maxlength="300" @if ($errors->has('reason')) aria-invalid="true" aria-describedby="reason-error" @endif>{{ old('reason') }}</textarea>
                            @error('reason')<p class="error" id="reason-error">{{ $message }}</p>@enderror
                            <button type="submit" class="danger">Cancelar agendamento</button>
                        </form>
                    </details>
                </div>
            @endif

            @if ($contact !== [])
                <p class="contact">Contato da empresa: {{ implode(' · ', $contact) }}</p>
            @endif
        @endif
    </div>
    <footer>Página segura enviada pela VetorSmart em nome da empresa.</footer>
</main>
</body>
</html>
