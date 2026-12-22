<?php

namespace App\Http\Controllers;

use App\Models\Segment;
use App\Services\Billing\PlanCatalog;
use App\Support\Money;
use App\Support\SalesChat;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The commercial landing page of the central host. Company hostnames never reach it: their routes are registered
 * first (routes/web.php) and serve the company site or redirect to it.
 */
class LandingController extends Controller
{
    public function __invoke(PlanCatalog $catalog): Response
    {
        return Inertia::render('welcome', [
            'segments' => Segment::query()
                ->where('active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'description'])
                ->map(fn (Segment $segment): array => [
                    'id' => $segment->id,
                    'name' => $segment->name,
                    'description' => $segment->description,
                ])
                ->values()
                ->all(),
            'plans' => array_map($this->present(...), $catalog->offers()),
            'chat' => SalesChat::config(),
        ]);
    }

    /**
     * The commercial conditions of a plan, the same ones shown in Minha Assinatura, so the public price and the charged
     * price can never differ. Amounts leave the server already formatted.
     *
     * @param  array<string, mixed>  $offer
     * @return array<string, mixed>
     */
    private function present(array $offer): array
    {
        return [
            'code' => $offer['code'],
            'name' => $offer['name'],
            'description' => $offer['description'],
            'trial_days' => $offer['trial_days'],
            'included_users' => $offer['included_users'],
            'extra_user_price' => $offer['extra_user_price_cents'] === null ? null : Money::format($offer['extra_user_price_cents']),
            'promotion_percent' => $offer['promotion_percent'],
            'promotion_until' => $offer['promotion_until'],
            'cycles' => array_map(fn (array $cycle): array => [
                'interval' => $cycle['interval'],
                'label' => $cycle['label'],
                'months' => $cycle['months'],
                'total' => Money::format($cycle['total_cents']),
                'monthly_equivalent' => Money::format($cycle['monthly_equivalent_cents']),
                'savings_percent' => $cycle['savings_percent'],
            ], $offer['cycles']),
        ];
    }
}
