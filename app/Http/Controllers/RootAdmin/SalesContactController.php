<?php

namespace App\Http\Controllers\RootAdmin;

use App\Http\Controllers\Controller;
use App\Models\SalesContact;
use App\Support\PlatformTime;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Contacts received through the landing page and their delivery to the CRM. Read-only: they are answered in VetorLeads.
 */
class SalesContactController extends Controller
{
    public function __invoke(): Response
    {
        return Inertia::render('rootadmin/sales-contacts/index', [
            'contacts' => SalesContact::query()->latest('id')->paginate(30)->through(fn (SalesContact $contact): array => [
                ...$contact->only(['id', 'name', 'email', 'phone', 'company_name', 'message', 'crm_error']),
                'created_at' => PlatformTime::dateTime($contact->created_at),
                'crm_sent_at' => PlatformTime::dateTime($contact->crm_sent_at),
            ]),
        ]);
    }
}
