<?php

namespace App\Services\Operations;

use App\Models\Quote;
use App\Support\WhatsApp;
use Illuminate\Support\Facades\URL;

/**
 * The customer's link to a quote: a signed address on the platform domain where the customer reads it and approves or
 * rejects it, with no login. The signature covers the quote and the moment it was sent, so a link only ever shows the
 * version that was sent; it stays readable for a while after the validity, which the page then shows as expired.
 *
 * Signed as a relative path and served from the public address, like AppointmentLink.
 */
class QuoteLink
{
    /**
     * Days after the last valid day while the link still opens (read-only, shown as expired).
     */
    public const int READABLE_DAYS_AFTER_VALIDITY = 90;

    public function show(Quote $quote): string
    {
        return $this->signed('quote.customer.show', $quote);
    }

    public function approve(Quote $quote): string
    {
        return $this->signed('quote.customer.approve', $quote);
    }

    public function reject(Quote $quote): string
    {
        return $this->signed('quote.customer.reject', $quote);
    }

    public function whatsapp(Quote $quote, ?string $number, string $business, string $total): ?string
    {
        return WhatsApp::url($number, "Olá! Aqui é da {$business}. Segue a proposta nº {$quote->number}, no valor de {$total}. "
            .'Você pode ver os detalhes e aprovar por este link: '.$this->show($quote));
    }

    /**
     * Whether the stamp of a link names the sending of this quote.
     */
    public function matches(Quote $quote, int $stamp): bool
    {
        return $quote->sent_at !== null && $quote->sent_at->getTimestamp() === $stamp;
    }

    private function signed(string $route, Quote $quote): string
    {
        $path = URL::temporarySignedRoute(
            $route,
            $quote->valid_until->copy()->endOfDay()->addDays(self::READABLE_DAYS_AFTER_VALIDITY),
            ['quote' => $quote->getKey(), 'stamp' => (int) $quote->sent_at?->getTimestamp()],
            absolute: false,
        );

        return config('platform.public_url').$path;
    }
}
