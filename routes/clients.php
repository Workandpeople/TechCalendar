<?php

use App\Http\Controllers\Crm\ClientManagementController;
use App\Http\Controllers\Crm\ClientPortalController;
use App\Http\Controllers\Crm\DossierAddressController;
use App\Http\Controllers\Crm\GlobalPlusCatalogMappingController;
use App\Http\Controllers\Crm\LotReportExportController;
use App\Http\Controllers\Crm\PortalLotAppointmentRequestController;
use App\Http\Controllers\Crm\PortalTeamController;
use App\Http\Middleware\EnsureClientPortal;
use App\Http\Middleware\EnsureCrmV2Enabled;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', EnsureCrmV2Enabled::class])->group(function (): void {
    Route::prefix('manager')->name('manager.')->middleware('throttle:60,1,global-plus-mapping')->group(function (): void {
        Route::match(['get', 'put'], '/clients/{client}/global-plus', [GlobalPlusCatalogMappingController::class, 'organisation'])
            ->whereNumber('client')->name('clients.global-plus');
        Route::match(['get', 'put'], '/services/{service}/global-plus', [GlobalPlusCatalogMappingController::class, 'service'])
            ->whereNumber('service')->name('services.global-plus');
    });
    Route::prefix('manager/clients')->name('manager.clients.')->controller(ClientManagementController::class)->group(function (): void {
        Route::get('/categories', 'categories')->name('categories');
        Route::put('/categories/{kind}', 'updateCategories')->whereIn('kind', ['client', 'delegataire'])->name('categories.update');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{client}/edit', 'edit')->name('edit');
        Route::put('/{client}', 'update')->name('update');
        Route::post('/{client}/accounts', 'storeAccount')->name('accounts.store');
        Route::put('/{client}/accounts/{account}', 'updateAccount')->name('accounts.update');
    });
    Route::prefix('espace-client')->name('client.')->middleware(EnsureClientPortal::class)->controller(ClientPortalController::class)->group(function (): void {
        Route::prefix('equipe')->name('team.')->controller(PortalTeamController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('/nouveau', 'form')->name('create');
            Route::post('/', 'save')->middleware('throttle:10,1,portal-team')->name('store');
            Route::get('/{member}', 'form')->whereNumber('member')->name('edit');
            Route::put('/{member}', 'save')->whereNumber('member')->middleware('throttle:20,1,portal-team')->name('update');
        });
        Route::get('/rapports-lots', [LotReportExportController::class, 'index'])->middleware('throttle:60,1')->name('report-exports.index');
        Route::get('/rapports-lots/selection', [LotReportExportController::class, 'lots'])->middleware('throttle:60,1')->name('report-exports.lots');
        Route::post('/rapports-lots', [LotReportExportController::class, 'store'])->middleware('throttle:5,1')->name('report-exports.store');
        Route::get('/rapports-lots/{export}/telecharger', [LotReportExportController::class, 'download'])->whereUuid('export')->middleware('throttle:10,1')->name('report-exports.download');
        Route::get('/', 'index')->name('dossiers');
        Route::get('/dossiers/nouveau', 'create')->name('dossiers.create');
        Route::get('/dossiers/adresse/suggestions', [DossierAddressController::class, 'creationSuggestions'])->middleware('throttle:60,1')->name('dossiers.address.creation-suggestions');
        Route::post('/dossiers', 'store')->middleware('throttle:15,1')->name('dossiers.store');
        Route::get('/dossiers/{dossier}', 'show')->name('dossiers.show');
        Route::put('/dossiers/{dossier}', 'update')->whereNumber('dossier')->middleware('throttle:30,1,portal-edit')->name('dossiers.update');
        Route::put('/dossiers/{dossier}/traitement', 'markProcessing')
            ->whereNumber('dossier')->middleware('throttle:90,1,portal-processing')->name('dossiers.processing');
        Route::post('/dossiers/{dossier}/comments', 'comment')->middleware('throttle:30,1')->name('dossiers.comments');
        Route::post('/dossiers/{dossier}/documents', 'upload')->middleware('throttle:15,1')->name('dossiers.upload');
        Route::post('/dossiers/{dossier}/prestations/{operation}/recontrole', 'respondToNonConformity')
            ->middleware('throttle:15,1')->name('dossiers.recontrol');
        Route::get('/documents/{document}', 'download')->name('documents.download');
        Route::delete('/documents/{document}', 'removeDocument')->whereNumber('document')->middleware('throttle:15,1')->name('documents.destroy');
        Route::get('/dossiers/{dossier}/archive/{document}', 'archive')->whereNumber('document')->name('dossiers.archive');
        Route::get('/dossiers/{dossier}/documents-lots/{document}', 'lotDocument')->whereNumber('document')->name('dossiers.lot-documents.download');
        Route::get('/lots', 'lots')->name('lots');
        Route::get('/lots/{lot}', 'lot')->whereNumber('lot')->name('lots.show');
        Route::post('/lots/{lot}/demandes-rdv', [PortalLotAppointmentRequestController::class, 'store'])
            ->whereNumber('lot')->middleware('throttle:10,1,portal-lot-appointment-requests')->name('lots.appointment-requests.store');
    });
    Route::get('/planner/demandes-rdv-lots', [PortalLotAppointmentRequestController::class, 'index'])->name('planner.lot-appointment-requests');
    Route::patch('/planner/demandes-rdv-lots/{lotRequest}', [PortalLotAppointmentRequestController::class, 'review'])
        ->whereNumber('lotRequest')->middleware('throttle:30,1,planner-lot-appointment-requests')->name('planner.lot-appointment-requests.review');
});
