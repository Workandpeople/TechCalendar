<?php

use App\Http\Controllers\Api\MobileAppointmentController;
use App\Http\Controllers\Api\MobileAppointmentDocumentController;
use App\Http\Controllers\Api\MobileAppointmentRefreshController;
use App\Http\Controllers\Api\MobileAuthController;
use App\Http\Controllers\Api\MobileMarController;
use App\Http\Controllers\Api\MobilePlanningController;
use App\Http\Controllers\Api\MobileReviewController;
use App\Http\Controllers\Tech\MymarDocumentController;
use App\Http\Controllers\Tech\MymarOnSiteReportController;
use Illuminate\Support\Facades\Route;

Route::prefix('mobile')->group(function (): void {
    Route::post('/login', [MobileAuthController::class, 'login'])
        ->middleware('throttle:10,1')
        ->name('api.mobile.login');
    Route::post('/forgot-password', [MobileAuthController::class, 'sendPasswordResetLink'])
        ->middleware('throttle:5,1')
        ->name('api.mobile.password.email');

    Route::middleware('mobile.token')->group(function (): void {
        Route::get('/me', [MobileAuthController::class, 'me'])
            ->name('api.mobile.me');
        Route::post('/logout', [MobileAuthController::class, 'logout'])
            ->name('api.mobile.logout');
        Route::post('/first-password', [MobileAuthController::class, 'updateFirstPassword'])
            ->name('api.mobile.first-password.update');
        Route::patch('/preferences', [MobileAuthController::class, 'updatePreferences'])
            ->name('api.mobile.preferences.update');
        Route::post('/push-tokens', [MobileAuthController::class, 'storePushToken'])
            ->name('api.mobile.push-tokens.store');
        Route::get('/planning', MobilePlanningController::class)
            ->name('api.mobile.planning');
        Route::get('/review/appointments/{id}/details', [MobileReviewController::class, 'details'])->whereNumber('id')->name('api.mobile.review.details');
        Route::get('/review/appointments/{id}/report-context', [MobileReviewController::class, 'context'])->whereNumber('id')->name('api.mobile.review.context');
        Route::post('/review/appointments/{id}/report', [MobileReviewController::class, 'report'])->whereNumber('id')->middleware('throttle:20,1')->name('api.mobile.review.report');
        Route::get('/review/appointments/{id}/document', [MobileReviewController::class, 'document'])->whereNumber('id')->name('api.mobile.review.document');
        Route::get('/appointments/{appointment}/details', [MobileAppointmentController::class, 'show'])->name('api.mobile.appointments.show');
        Route::get('/appointments/{appointment}/report-context', [MobileAppointmentController::class, 'reportContext'])->name('api.mobile.appointments.report-context');
        Route::get('/appointments/{appointment}/documents/{kind}/{document}', [MobileAppointmentController::class, 'download'])
            ->whereIn('kind', ['dossier', 'archive', 'lot'])->whereNumber('document')->name('api.mobile.documents.download');
        Route::post('/appointments/{appointment}/report', [MobileAppointmentController::class, 'report'])
            ->middleware('throttle:20,1')->name('api.mobile.appointments.report');
        Route::get('/mar/appointments/{rdv}', [MobileMarController::class, 'show'])->whereNumber('rdv')->name('api.mobile.mar.show');
        Route::get('/mar/appointments/{rdv}/report-context', [MobileMarController::class, 'reportContext'])->whereNumber('rdv')->name('api.mobile.mar.report-context');
        Route::post('/mar/appointments/{rdv}/report', [MymarOnSiteReportController::class, 'store'])
            ->whereNumber('rdv')->middleware('throttle:20,1')->name('api.mobile.mar.report');
        Route::get('/mar/appointments/{rdv}/documents/{document}', [MymarDocumentController::class, 'download'])
            ->whereNumber(['rdv', 'document'])->name('api.mobile.mar.documents.download');
        Route::post('/appointments/{appointment}/refresh', MobileAppointmentRefreshController::class)
            ->name('api.mobile.appointments.refresh');
        Route::post('/appointments/{appointment}/documents', [MobileAppointmentDocumentController::class, 'store'])
            ->name('api.mobile.appointments.documents.store');
    });
});
