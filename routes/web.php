<?php

use App\Http\Controllers\AppointmentLinkController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\Portal\PortalController;
use App\Http\Controllers\QuoteLinkController;
use App\Http\Controllers\SalesContactController;
use App\Http\Controllers\Site\AssistantController;
use App\Http\Controllers\Site\SiteController;
use App\Http\Controllers\Site\SiteMediaController;
use App\Http\Controllers\Site\SiteRequestController;
use App\Services\Websites\WebsiteMedia;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Regional Portal
|--------------------------------------------------------------------------
|
| The directory of companies at portal.<domain>. Its own host, registered before the company hostnames, so it is never
| read as a company. Only its home, its category and region pages, robots and sitemap exist there (SiteHostGuard).
|
*/

Route::domain((string) config('platform.portal_host'))->group(function () {
    Route::get('/', [PortalController::class, 'index'])->middleware('throttle:portal-search')->name('portal.home');
    Route::get('/categorias/{categoria}', [PortalController::class, 'category'])->where('categoria', '[a-z0-9]+(?:-[a-z0-9]+)*')->middleware('throttle:portal-search')->name('portal.category');
    Route::get('/regioes/{uf}/{municipio?}/{categoria?}', [PortalController::class, 'region'])
        ->where(['uf' => '[A-Za-z]{2}', 'municipio' => '[a-z0-9]+(?:-[a-z0-9]+)*', 'categoria' => '[a-z0-9]+(?:-[a-z0-9]+)*'])
        ->middleware('throttle:portal-search')
        ->name('portal.region');
    Route::get('/robots.txt', [PortalController::class, 'robots'])->name('portal.robots');
    Route::get('/sitemap.xml', [PortalController::class, 'sitemap'])->name('portal.sitemap');
    Route::get('/localizacao/municipios', [LocationController::class, 'suggestions'])->middleware('throttle:location-suggest')->name('portal.location.suggest');
    Route::post('/localizacao/municipio', [LocationController::class, 'locate'])->middleware('throttle:location-locate')->name('portal.location.locate');
});

/*
|--------------------------------------------------------------------------
| Company hostnames
|--------------------------------------------------------------------------
|
| Any host other than the central one: a company's own verified domain, which serves its site, or an earlier platform
| subdomain, which redirects to the standard address. Unknown hosts are refused by TrustedHosts before routing, and
| SiteHostGuard answers 404 for any other path on these hosts. Registered first so they win over the central routes.
|
*/

Route::domain('{siteHost}')
    ->where(['siteHost' => '(?!(?:'.preg_quote((string) config('platform.central_host'), '#').'|'.preg_quote((string) config('platform.portal_host'), '#').')$)[^/]+'])
    ->group(function () {
        Route::get('/', [SiteController::class, 'hostPage'])->name('site.host.page');
        Route::get('/servicos', [SiteController::class, 'hostServices'])->name('site.host.services');
        Route::get('/solicitar', [SiteRequestController::class, 'show'])->name('site.host.request.show');
        Route::post('/solicitar', [SiteRequestController::class, 'store'])->middleware('throttle:site-request')->name('site.host.request.store');
        Route::get('/solicitar/horarios', [SiteRequestController::class, 'slots'])->middleware('throttle:site-slots')->name('site.host.request.slots');
        Route::get('/midia/{file}', SiteMediaController::class)->where('file', WebsiteMedia::FILE_PATTERN)->name('site.host.media');
        Route::get('/sitemap.xml', [SiteController::class, 'sitemap'])->name('site.host.sitemap');
        Route::get('/robots.txt', [SiteController::class, 'robots'])->name('site.host.robots');
        Route::get('/atendimento', [AssistantController::class, 'show'])->name('site.host.assistant.show');
        Route::post('/atendimento/conversa', [AssistantController::class, 'start'])->middleware(['throttle:assistant-public', 'throttle:assistant-start'])->name('site.host.assistant.start');
        Route::get('/atendimento/mensagens', [AssistantController::class, 'messages'])->middleware('throttle:assistant-public')->name('site.host.assistant.messages');
        Route::post('/atendimento/mensagens', [AssistantController::class, 'send'])->middleware('throttle:assistant-public')->name('site.host.assistant.send');
        Route::get('/localizacao/municipios', [LocationController::class, 'suggestions'])->middleware('throttle:location-suggest')->name('site.host.location.suggest');
        Route::post('/localizacao/municipio', [LocationController::class, 'locate'])->middleware('throttle:location-locate')->name('site.host.location.locate');
    });

Route::get('/', LandingController::class)->name('home');
Route::post('/contato', SalesContactController::class)->middleware('throttle:sales-contact')->name('sales-contact.store');

// Central sitemap and robots rules. A static public/robots.txt would take precedence over this route.
Route::get('/sitemap.xml', [SiteController::class, 'sitemap'])->name('site.sitemap');
Route::get('/robots.txt', [SiteController::class, 'robots'])->name('site.robots');

// Municipality lookups of the request form of the sites on their standard address (see LocationController).
Route::get('/localizacao/municipios', [LocationController::class, 'suggestions'])->middleware('throttle:location-suggest')->name('location.suggest');
Route::post('/localizacao/municipio', [LocationController::class, 'locate'])->middleware('throttle:location-locate')->name('location.locate');

// The customer's page of an appointment (confirm or cancel), reached only through a signed link. The signature is
// checked before the appointment is read, and the stamp ties the link to the appointment's current start.
Route::prefix('agendamento/{appointment}/{stamp}')
    ->whereNumber(['appointment', 'stamp'])
    ->middleware(['signed:relative', 'throttle:30,1'])
    ->group(function () {
        Route::get('/', [AppointmentLinkController::class, 'show'])->name('appointment.customer.show');
        Route::post('confirmar', [AppointmentLinkController::class, 'confirm'])->name('appointment.customer.confirm');
        Route::post('cancelar', [AppointmentLinkController::class, 'cancel'])->name('appointment.customer.cancel');
    });

// The customer's page of a quote (read, approve or reject), reached only through a signed link. The stamp ties the link
// to the sending of the quote.
Route::prefix('proposta/{quote}/{stamp}')
    ->whereNumber(['quote', 'stamp'])
    ->middleware(['signed:relative', 'throttle:30,1'])
    ->group(function () {
        Route::get('/', [QuoteLinkController::class, 'show'])->name('quote.customer.show');
        Route::post('aprovar', [QuoteLinkController::class, 'approve'])->name('quote.customer.approve');
        Route::post('recusar', [QuoteLinkController::class, 'reject'])->name('quote.customer.reject');
    });

Route::middleware(['auth'])->group(function () {
    Route::get('dashboard', DashboardController::class)
        ->middleware(['tenant.resolve', 'subscription.access'])
        ->name('dashboard');
});

require __DIR__.'/settings.php';
require __DIR__.'/tenant.php';
require __DIR__.'/field.php';
require __DIR__.'/rootadmin.php';

/*
|--------------------------------------------------------------------------
| Public company sites: /{segment}/{company}
|--------------------------------------------------------------------------
|
| The standard address of every company site, on the main domain. Registered last, so every platform route wins
| over them. A segment never receives a slug that is the first segment of a platform route (ReservedPaths), and the
| resolver refuses one as well. The company comes from these two slugs only. The visitor assistant endpoints are
| rate limited per visitor and per company.
|
*/

Route::prefix('{segment}/{company}')
    ->where(['segment' => '[a-z0-9]+(?:-[a-z0-9]+)*', 'company' => '[a-z0-9]+(?:-[a-z0-9]+)*'])
    ->group(function () {
        Route::get('/', [SiteController::class, 'page'])->name('site.page');
        Route::get('servicos', [SiteController::class, 'services'])->name('site.services');
        Route::get('solicitar', [SiteRequestController::class, 'show'])->name('site.request.show');
        Route::post('solicitar', [SiteRequestController::class, 'store'])->middleware('throttle:site-request')->name('site.request.store');
        Route::get('solicitar/horarios', [SiteRequestController::class, 'slots'])->middleware('throttle:site-slots')->name('site.request.slots');
        Route::get('midia/{file}', SiteMediaController::class)->where('file', WebsiteMedia::FILE_PATTERN)->name('site.media');
        Route::get('atendimento', [AssistantController::class, 'show'])->name('site.assistant.show');
        Route::post('atendimento/conversa', [AssistantController::class, 'start'])->middleware(['throttle:assistant-public', 'throttle:assistant-start'])->name('site.assistant.start');
        Route::get('atendimento/mensagens', [AssistantController::class, 'messages'])->middleware('throttle:assistant-public')->name('site.assistant.messages');
        Route::post('atendimento/mensagens', [AssistantController::class, 'send'])->middleware('throttle:assistant-public')->name('site.assistant.send');
    });
