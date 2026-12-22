<?php

namespace App\Http\Controllers;

use App\Http\Requests\SalesContactRequest;
use App\Models\SalesContact;
use App\Services\SalesCrm;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Arr;
use Inertia\Inertia;

/**
 * Contact form of the commercial landing page.
 */
class SalesContactController extends Controller
{
    public function __invoke(SalesContactRequest $request, SalesCrm $crm): RedirectResponse
    {
        $crm->queue(SalesContact::create(Arr::except($request->validated(), 'website')));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Mensagem recebida. Vamos responder pelo contato informado.']);

        return back();
    }
}
