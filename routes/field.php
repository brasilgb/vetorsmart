<?php

use App\Http\Controllers\Field\FieldAppController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Field app (/campo)
|--------------------------------------------------------------------------
|
| The only area a user with the "field" role reaches: ResolveTenant refuses every company route whose name does not
| start with "field.". Panel users linked to a professional may open it too. The manifest and the service worker carry
| no company data and are public, because the browser fetches them on its own.
|
*/

Route::get('campo/manifesto', [FieldAppController::class, 'manifest'])->name('field.manifest');
Route::get('campo/sw', [FieldAppController::class, 'worker'])->name('field.worker');

Route::middleware(['auth', 'tenant.resolve', 'subscription.access'])->group(function () {
    Route::get('campo', [FieldAppController::class, 'show'])->name('field.show');
    Route::get('campo/dados', [FieldAppController::class, 'data'])->middleware('throttle:60,1')->name('field.data');
    Route::post('campo/atendimentos/{appointment}/registros', [FieldAppController::class, 'store'])->whereNumber('appointment')->middleware('throttle:60,1')->name('field.checks.store');
});
