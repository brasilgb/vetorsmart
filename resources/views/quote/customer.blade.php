@php
    $flash = session('quote_status');
    $stateLabel = match ($state) {
        'sent' => 'Aguardando sua resposta',
        'approved' => 'Aprovada',
        'rejected' => 'Recusada',
        'cancelled' => 'Cancelada pela empresa',
        'expired' => 'Vencida',
        default => null,
    };
@endphp
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $state === 'unavailable' ? 'Link indisponível' : 'Proposta nº '.$number.' · '.$business }}</title>
    <style>
        :root { --accent: {{ $accent ?? '#2563EB' }}; --accent-dark: color-mix(in srgb, var(--accent) 82%, #000); --text: #0B1220; --muted: #475569; --border: #CBD5E1; --ok-tone: #DCFCE7; --ok-ink: #14532D; --warn-tone: #FEF3C7; --warn-ink: #713F12; --danger: #B91C1C; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; color: var(--text); background: #F8FAFC; line-height: 1.55; font-size: 16px; }
        main { max-width: 760px; margin: 0 auto; padding: 32px 16px 48px; }
        .card { background: #fff; border: 1px solid var(--border); border-radius: 16px; padding: 24px 20px; }
        header.doc { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 12px; align-items: flex-start; border-bottom: 1px solid var(--border); padding-bottom: 16px; margin-bottom: 16px; }
        .business { font-weight: 700; font-size: 1.15rem; margin: 0; }
        .muted { color: var(--muted); font-size: .9rem; margin: 2px 0 0; }
        h1 { font-size: 1.4rem; margin: 0; }
        .badge { display: inline-block; border-radius: 999px; padding: 2px 10px; font-size: .8rem; font-weight: 600; background: #F1F5F9; color: #334155; margin-top: 6px; }
        .badge.approved { background: var(--ok-tone); color: var(--ok-ink); }
        .badge.sent { background: #DBEAFE; color: #1E3A8A; }
        .badge.rejected, .badge.cancelled, .badge.expired { background: var(--warn-tone); color: var(--warn-ink); }
        .table-wrap { overflow-x: auto; margin: 0 -4px; }
        table { width: 100%; border-collapse: collapse; font-size: .95rem; min-width: 480px; }
        th, td { text-align: left; padding: 10px 4px; border-bottom: 1px solid #E2E8F0; vertical-align: top; }
        th { font-size: .8rem; color: var(--muted); font-weight: 600; text-transform: uppercase; letter-spacing: .02em; }
        td.num, th.num { text-align: right; white-space: nowrap; }
        .totals { margin: 16px 0 0 auto; max-width: 320px; display: grid; gap: 4px; }
        .totals div { display: flex; justify-content: space-between; gap: 16px; }
        .totals .grand { font-size: 1.25rem; font-weight: 700; border-top: 1px solid var(--border); padding-top: 8px; margin-top: 4px; }
        .notes { white-space: pre-line; background: #F8FAFC; border-radius: 10px; padding: 12px 14px; margin: 20px 0 0; }
        h2 { font-size: 1rem; margin: 24px 0 8px; }
        .notice { border-radius: 10px; padding: 12px 14px; margin: 0 0 16px; }
        .notice.ok { background: var(--ok-tone); color: var(--ok-ink); }
        .notice.warn { background: var(--warn-tone); color: var(--warn-ink); }
        .decision { margin-top: 24px; border-top: 1px solid var(--border); padding-top: 20px; display: grid; gap: 16px; }
        .check { display: flex; gap: 10px; align-items: flex-start; }
        .check input { width: 22px; height: 22px; margin-top: 2px; accent-color: var(--accent); flex: none; }
        button { width: 100%; min-height: 52px; border-radius: 12px; font: inherit; font-weight: 700; cursor: pointer; }
        button.primary { background: var(--accent); color: #fff; border: 0; margin-top: 12px; }
        button.primary:hover { background: var(--accent-dark); }
        button.danger { background: #fff; color: var(--danger); border: 1px solid var(--danger); }
        button.link { background: none; border: 0; color: var(--accent); width: auto; min-height: 44px; padding: 0; font-weight: 600; }
        button:focus-visible, textarea:focus-visible, summary:focus-visible, input:focus-visible { outline: 3px solid var(--text); outline-offset: 2px; }
        details summary { cursor: pointer; color: var(--danger); font-weight: 600; min-height: 44px; display: flex; align-items: center; }
        label { display: block; font-weight: 600; margin: 8px 0 6px; }
        textarea { width: 100%; min-height: 96px; font: inherit; padding: 12px; border: 1px solid #94A3B8; border-radius: 10px; resize: vertical; margin-bottom: 12px; }
        .error { color: var(--danger); font-size: .9rem; margin: 6px 0 0; }
        footer { text-align: center; color: var(--muted); font-size: .8rem; margin-top: 24px; }
        @media print {
            body { background: #fff; }
            main { padding: 0; }
            .card { border: 0; padding: 0; }
            .decision, .no-print, footer { display: none !important; }
        }
    </style>
</head>
<body>
<main>
    <div class="card">
        @if ($state === 'unavailable')
            <h1>Link indisponível</h1>
            <p>Este link não é mais válido. Se a empresa enviou uma nova versão da proposta, use o link mais recente.</p>
        @else
            <header class="doc">
                <div>
                    <p class="business">{{ $business }}</p>
                    @if ($contact !== [])<p class="muted">{{ implode(' · ', $contact) }}</p>@endif
                </div>
                <div style="text-align:right">
                    <h1>Proposta nº {{ $number }}</h1>
                    <p class="muted">Emitida em {{ $sentAt }} · válida até {{ $validUntil }}</p>
                    @if ($stateLabel)<span class="badge {{ $state }}">{{ $stateLabel }}</span>@endif
                </div>
            </header>

            @if ($flash === 'approved')
                <p class="notice ok" role="status">Proposta aprovada! A empresa foi avisada e vai entrar em contato para combinar o atendimento.</p>
            @elseif ($flash === 'rejected')
                <p class="notice warn" role="status">Recebemos sua resposta. A empresa foi avisada de que a proposta foi recusada.</p>
            @elseif ($state === 'approved' && $decidedAt)
                <p class="notice ok">Você aprovou esta proposta em {{ $decidedAt }}.</p>
            @elseif ($state === 'expired')
                <p class="notice warn">Esta proposta venceu em {{ $validUntil }}. Fale com a empresa para receber uma proposta atualizada.</p>
            @elseif ($state === 'cancelled')
                <p class="notice warn">Esta proposta foi substituída ou cancelada pela empresa.</p>
            @endif

            @if ($customer)<p class="muted" style="margin-bottom:12px">Para: {{ $customer }}</p>@endif

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th scope="col">Descrição</th><th scope="col" class="num">Qtd.</th><th scope="col" class="num">Valor unit.</th><th scope="col" class="num">Total</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($items as $item)
                            <tr><td>{{ $item['description'] }}</td><td class="num">{{ $item['quantity'] }}</td><td class="num">{{ $item['unit'] }}</td><td class="num">{{ $item['total'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="totals">
                @if ($discount)
                    <div><span>Subtotal</span><span>{{ $subtotal }}</span></div>
                    <div><span>Desconto</span><span>− {{ $discount }}</span></div>
                @endif
                <div class="grand"><span>Total</span><span>{{ $total }}</span></div>
            </div>

            @if ($notes)
                <h2>Condições</h2>
                <p class="notes">{{ $notes }}</p>
            @endif

            <p class="no-print" style="margin-top:16px"><button type="button" class="link" onclick="window.print()">Imprimir ou salvar em PDF</button></p>

            @if ($approveUrl && $rejectUrl)
                <section class="decision" aria-labelledby="decision-title">
                    <h2 id="decision-title" style="margin:0">Sua resposta</h2>
                    <form method="POST" action="{{ $approveUrl }}">
                        @csrf
                        <label class="check" style="font-weight:400">
                            <input type="checkbox" name="agree" value="1" required @if ($errors->has('agree')) aria-invalid="true" aria-describedby="agree-error" @endif>
                            <span>Li a proposta nº {{ $number }} e aprovo o valor total de <strong>{{ $total }}</strong> e as condições acima.</span>
                        </label>
                        @error('agree')<p class="error" id="agree-error">{{ $message }}</p>@enderror
                        <button type="submit" class="primary">Aprovar proposta</button>
                    </form>

                    <details @if ($errors->has('reason')) open @endif>
                        <summary>Recusar proposta</summary>
                        <form method="POST" action="{{ $rejectUrl }}">
                            @csrf
                            <label for="reason">Motivo <span style="font-weight:400;color:var(--muted)">(opcional, ajuda a empresa a melhorar a proposta)</span></label>
                            <textarea id="reason" name="reason" maxlength="500">{{ old('reason') }}</textarea>
                            @error('reason')<p class="error">{{ $message }}</p>@enderror
                            <button type="submit" class="danger">Recusar proposta</button>
                        </form>
                    </details>
                </section>
            @endif
        @endif
    </div>
    <footer>Página segura enviada pela VetorSmart em nome da empresa.</footer>
</main>
</body>
</html>
