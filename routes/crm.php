<?php

use App\Http\Controllers\Crm\AutomaticCapceeController;
use App\Http\Controllers\Crm\CapceeReportController;
use App\Http\Controllers\Crm\DossierAddressController;
use App\Http\Controllers\Crm\DossierAppointmentController;
use App\Http\Controllers\Crm\DossierAppointmentRescheduleController;
use App\Http\Controllers\Crm\DossierArchivingController;
use App\Http\Controllers\Crm\DossierBillingController;
use App\Http\Controllers\Crm\DossierCommentPreviewController;
use App\Http\Controllers\Crm\DossierController;
use App\Http\Controllers\Crm\DossierExportController;
use App\Http\Controllers\Crm\DossierGlobalPlusController;
use App\Http\Controllers\Crm\DossierMailController;
use App\Http\Controllers\Crm\DossierPlanningAssignmentController;
use App\Http\Controllers\Crm\DossierPlanningController;
use App\Http\Controllers\Crm\DossierServiceController;
use App\Http\Controllers\Crm\DossierSmsController;
use App\Http\Controllers\Crm\DossierWorkflowController;
use App\Http\Controllers\Crm\GlobalPlusInstallerLookupController;
use App\Http\Controllers\Crm\LotDossierMembershipController;
use App\Http\Middleware\EnsureCrmV2Enabled;
use App\Models\Dossier;
use App\Services\Crm\DossierGlobalPlusLimit;
use App\Services\Crm\DossierMailLimit;
use Illuminate\Support\Facades\Route;

Route::prefix('v2')->name('v2.')->middleware(['auth', EnsureCrmV2Enabled::class, 'can:viewAny,'.Dossier::class])->group(function (): void {
    Route::get('/global-plus/installateurs/recherche', GlobalPlusInstallerLookupController::class)
        ->middleware('throttle:15,1,global-plus-installer-lookup')->name('global-plus.installers.lookup');
    Route::get('/dossiers', [DossierController::class, 'index'])->name('dossiers.index');
    Route::get('/dossiers/export', DossierExportController::class)->middleware('throttle:5,1')->name('dossiers.export');
    Route::get('/dossiers/nouveau', [DossierController::class, 'create'])->name('dossiers.create');
    Route::get('/dossiers/adresse/suggestions', [DossierAddressController::class, 'creationSuggestions'])->middleware('throttle:60,1')->name('dossiers.address.creation-suggestions');
    Route::get('/documents/{document}', [DossierController::class, 'download'])->name('documents.download');
    Route::patch('/documents/{document}/partage', [DossierController::class, 'shareDocument'])->name('documents.sharing');
    Route::patch('/dossiers/{dossier}/commentaires/{comment}/partage', [DossierController::class, 'shareComment'])->whereNumber('comment')->name('dossiers.comments.sharing');
    Route::get('/dossiers/{dossier}/commentaires/apercu', DossierCommentPreviewController::class)
        ->withTrashed()->middleware('throttle:60,1,dossier-comment-preview')->name('dossiers.comments.preview');
    Route::get('/dossiers/{dossier}', [DossierController::class, 'show'])->withTrashed()->name('dossiers.show');
    Route::get('/dossiers/{dossier}/sms/suivi', [DossierSmsController::class, 'status'])->middleware('throttle:60,1')->name('dossiers.sms.status');
    Route::post('/dossiers/{dossier}/sms/apercu', [DossierSmsController::class, 'preview'])->middleware('throttle:30,1')->name('dossiers.sms.preview');
    Route::post('/dossiers/{dossier}/sms', [DossierSmsController::class, 'store'])->middleware('throttle:10,1')->name('dossiers.sms.store');
    Route::post('/dossiers/{dossier}/sms/{sms}/file', [DossierSmsController::class, 'resume'])->middleware('throttle:10,1')->name('dossiers.sms.resume');
    Route::get('/dossiers/{dossier}/modifier', [DossierController::class, 'edit'])->name('dossiers.edit');
    Route::get('/dossiers/{dossier}/lot', [LotDossierMembershipController::class, 'edit'])->name('dossiers.lot.edit');
    Route::put('/dossiers/{dossier}/lot', [LotDossierMembershipController::class, 'update'])
        ->middleware('throttle:20,1,dossier-lot-membership')->name('dossiers.lot.update');
    Route::get('/dossiers/{dossier}/adresse/suggestions', [DossierAddressController::class, 'suggestions'])->middleware('throttle:60,1')->name('dossiers.address.suggestions');
    Route::patch('/dossiers/{dossier}/adresse', [DossierAddressController::class, 'update'])->middleware('throttle:10,1')->name('dossiers.address.update');
    Route::post('/dossiers/{dossier}/email/apercu', [DossierMailController::class, 'preview'])->middleware('throttle:30,1,dossier-mail-preview')->name('dossiers.mail.preview');
    Route::post('/dossiers/{dossier}/email', [DossierMailController::class, 'store'])->middleware('throttle:'.DossierMailLimit::NAME)->name('dossiers.mail.store');
    Route::get('/dossiers/{dossier}/email/suivi', [DossierMailController::class, 'status'])->middleware('throttle:30,1,dossier-mail-status')->name('dossiers.mail.status');
    Route::get('/dossiers/{dossier}/carte', [DossierController::class, 'mapPreview'])->middleware('throttle:60,1')->name('dossiers.map');
    Route::get('/dossiers/{dossier}/capcee/suivi', [CapceeReportController::class, 'status'])->middleware('throttle:60,1')->name('capcee.status');
    Route::get('/dossiers/{dossier}/capcee/envois/{delivery}/pdf', [CapceeReportController::class, 'download'])->name('capcee.download');
    Route::get('/dossiers/{dossier}/prestations/{operation}/capcee/nouveau', [CapceeReportController::class, 'create'])->name('capcee.create');
    Route::get('/dossiers/{dossier}/prestations/{operation}/capcee/{report}/nouvelle-version', [CapceeReportController::class, 'create'])->name('capcee.revision');
    Route::get('/dossiers/{dossier}/documents-lots/{document}', [DossierController::class, 'downloadLotDocument'])->withTrashed()->whereNumber('document')->name('dossiers.lot-documents.download');
    Route::get('/dossiers/{dossier}/documents-collectes/{document}', [DossierController::class, 'downloadCollectedDocument'])->withTrashed()->whereNumber('document')->name('dossiers.collected-documents.download');
    Route::patch('/dossiers/{dossier}/documents-collectes/{document}/partage', [DossierController::class, 'shareCollectedDocument'])->whereNumber('document')->name('dossiers.collected-documents.sharing');
    Route::patch('/dossiers/{dossier}/documents-lots/{document}/partage', [DossierController::class, 'shareLotDocument'])->whereNumber('document')->name('dossiers.lot-documents.sharing');
    Route::get('/dossiers/{dossier}/prestations/{operation}/rendez-vous', [DossierPlanningController::class, 'index'])->name('dossiers.appointments.index');
    Route::prefix('/dossiers/{dossier}/prestations/{operation}/global-plus')->name('dossiers.global-plus.')->group(function (): void {
        Route::get('/', [DossierGlobalPlusController::class, 'show'])->middleware('throttle:'.DossierGlobalPlusLimit::STATUS)->name('show');
        Route::get('/references', [DossierGlobalPlusController::class, 'references'])->middleware('throttle:'.DossierGlobalPlusLimit::REFERENCES)->name('references');
        Route::post('/', [DossierGlobalPlusController::class, 'store'])->middleware('throttle:'.DossierGlobalPlusLimit::SEND)->name('store');
        Route::put('/documents', [DossierGlobalPlusController::class, 'documents'])->middleware('throttle:'.DossierGlobalPlusLimit::DOCUMENTS)->name('documents');
        Route::post('/numero', [DossierGlobalPlusController::class, 'reference'])->middleware('throttle:'.DossierGlobalPlusLimit::NUMBER)->name('reference');
        Route::post('/numero/rechercher', [DossierGlobalPlusController::class, 'recoverReference'])->middleware('throttle:'.DossierGlobalPlusLimit::NUMBER)->name('reference.recover');
    });
    Route::get('/dossiers/{dossier}/prestations/{operation}/replacement-rapide', [DossierAppointmentRescheduleController::class, 'show'])
        ->middleware('throttle:60,1')->name('dossiers.appointments.reschedule');
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::patch('/dossiers/{dossier}/prestations/{operation}/replacement-rapide', [DossierAppointmentRescheduleController::class, 'update']);
        Route::post('/dossiers/actions-groupees', [DossierArchivingController::class, 'batch'])->name('dossiers.batch');
        Route::patch('/dossiers/{dossier}/prestations/{operation}/fiche', DossierServiceController::class)->name('dossiers.operations.service');
        Route::patch('/dossiers/{dossier}/capcee/automatique/{submission}', [AutomaticCapceeController::class, 'update'])->name('capcee.automatic.update');
        Route::delete('/dossiers/{dossier}', [DossierArchivingController::class, 'destroy'])->name('dossiers.destroy');
        Route::post('/dossiers/{dossier}/restaurer', [DossierArchivingController::class, 'restore'])->withTrashed()->name('dossiers.restore');
        Route::post('/dossiers/{dossier}/prestations/{operation}/facturation', DossierBillingController::class)->name('dossiers.billing.store');
        Route::post('/dossiers/{dossier}/facturation', [DossierBillingController::class, 'store'])->name('dossiers.billing.mark');
        Route::delete('/documents/{document}', [DossierController::class, 'removeDocument'])->name('documents.destroy');
        Route::delete('/dossiers/{dossier}/commentaires/{comment}', [DossierController::class, 'removeComment'])->whereNumber('comment')->name('dossiers.comments.destroy');
        Route::delete('/dossiers/{dossier}/documents-collectes/{document}', [DossierController::class, 'removeCollectedDocument'])->whereNumber('document')->name('dossiers.collected-documents.destroy');
        Route::patch('/dossiers/{dossier}/rendez-vous/{appointment}/technicien', [DossierAppointmentController::class, 'update'])->whereNumber('appointment')->name('dossiers.appointments.technician');
        Route::patch('/dossiers/{dossier}/suivi-planning', DossierPlanningAssignmentController::class)->name('dossiers.planning-assignment');
        Route::patch('/dossiers/{dossier}/prestations/{operation}/etat', [DossierWorkflowController::class, 'status'])->name('dossiers.operations.status');
        Route::post('/dossiers/{dossier}/prestations/{operation}/etat-jumeau', [DossierWorkflowController::class, 'linkedStatus'])
            ->middleware('throttle:20,1')->name('dossiers.operations.linked-status');
        Route::post('/dossiers/{dossier}/prestations/{operation}/apres-visite', [DossierWorkflowController::class, 'postVisit'])->name('dossiers.operations.post-visit');
        Route::post('/dossiers/{dossier}/prestations/{operation}/reprendre', [DossierWorkflowController::class, 'reopen'])->name('dossiers.operations.reopen');
        Route::post('/dossiers/{dossier}/prestations/{operation}/probleme', [DossierWorkflowController::class, 'problem'])->name('dossiers.operations.problem');
        Route::post('/dossiers/{dossier}/prestations/{operation}/capcee', [CapceeReportController::class, 'store'])->name('capcee.store');
        Route::post('/dossiers/{dossier}/prestations/{operation}/capcee/{report}/versions', [CapceeReportController::class, 'store'])->name('capcee.versions.store');
        Route::post('/dossiers/{dossier}/capcee/envois/{delivery}/reprendre', [CapceeReportController::class, 'retry'])->name('capcee.retry');
        Route::post('/dossiers', [DossierController::class, 'store'])->name('dossiers.store');
        Route::put('/dossiers/{dossier}', [DossierController::class, 'update'])->name('dossiers.update');
        Route::post('/dossiers/{dossier}/commentaires', [DossierController::class, 'comment'])->name('dossiers.comments.store');
        Route::post('/dossiers/{dossier}/documents', [DossierController::class, 'document'])->name('dossiers.documents.store');
        Route::post('/dossiers/{dossier}/prestations/{operation}/rendez-vous', [DossierPlanningController::class, 'store'])->name('dossiers.appointments.store');
        Route::delete('/dossiers/{dossier}/prestations/{operation}/rendez-vous/{appointment}', [DossierPlanningController::class, 'destroy'])->whereNumber('appointment')->name('dossiers.appointments.destroy');
    });
});
