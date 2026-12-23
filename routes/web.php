<?php

use App\Http\Controllers\Account\FirstLoginPasswordController;
use App\Http\Controllers\Account\ProfileController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminSettingController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\RequestPerformanceController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Crm\LotDossierMembershipController;
use App\Http\Controllers\LocalCalendarController;
use App\Http\Controllers\Manager\LotFollowUpController;
use App\Http\Controllers\Manager\LotSynthesisController;
use App\Http\Controllers\Manager\ManagerDashboardController;
use App\Http\Controllers\Manager\ManagerDelegataireController;
use App\Http\Controllers\Manager\ManagerLotController;
use App\Http\Controllers\Manager\ManagerMailTemplateController;
use App\Http\Controllers\Manager\ManagerServiceController;
use App\Http\Controllers\Manager\ManagerUserController;
use App\Http\Controllers\Planner\AppointmentChangeReviewController;
use App\Http\Controllers\Planner\BookingPendingCountController;
use App\Http\Controllers\Planner\MymarBookingActionController;
use App\Http\Controllers\Planner\MymarFollowUpController;
use App\Http\Controllers\Planner\MymarPendingBookingController;
use App\Http\Controllers\Planner\PlannerAbsenceController;
use App\Http\Controllers\Planner\PlannerAppointmentCancellationController;
use App\Http\Controllers\Planner\PlannerAppointmentMailController;
use App\Http\Controllers\Planner\PlannerBookingController;
use App\Http\Controllers\Planner\PlannerDashboardController;
use App\Http\Controllers\Planner\PlannerTrackingController;
use App\Http\Controllers\Planner\TechnicianIncidentController;
use App\Http\Controllers\SupportReportController;
use App\Http\Controllers\Tech\MymarDocumentController;
use App\Http\Controllers\Tech\MymarOnSiteReportController;
use App\Http\Controllers\Tech\TechAppointmentController;
use App\Http\Controllers\Tech\TechPlanningController;
use App\Http\Middleware\EnsureCrmV2Enabled;
use Illuminate\Support\Facades\Route;

require __DIR__.'/crm.php';
require __DIR__.'/clients.php';

Route::get('/local/calendar', LocalCalendarController::class)
    ->withoutMiddleware('web')->name('local.calendar');

Route::view('/mobile/privacy', 'mobile.privacy')->withoutMiddleware('web')->name('mobile.privacy');

// This endpoint uses an encrypted, expiring error diagnostic instead of cookies or CSRF.
// It must also work when database-backed sessions are unavailable.
Route::post('/support/error', [SupportReportController::class, 'error'])
    ->withoutMiddleware('web')->name('support.error');
Route::post('/support/feedback', [SupportReportController::class, 'feedback'])
    ->middleware('auth')->name('support.feedback');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])
        ->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('login.store');

    Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');
    Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])
        ->name('password.email');

    Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');
    Route::post('/reset-password', [NewPasswordController::class, 'store'])
        ->name('password.store');
});

Route::middleware('auth')->group(function (): void {
    Route::get('/', function () {
        $user = auth()->user();

        if ($user->must_change_password) {
            return redirect()->route('profile');
        }

        if ($user->isExternal()) {
            return redirect()->route('client.dossiers');
        }

        if ($user->admin) {
            return redirect()->route('admin.dashboard');
        }

        if ($user->role === 0) {
            return redirect()->route('manager.dashboard');
        }

        if ($user->role === 1) {
            return redirect()->route('planner.dashboard');
        }

        return redirect()->route('tech.planning');
    })->name('dashboard');

    Route::get('/profile', [ProfileController::class, 'show'])->name('profile');
    Route::get('/planner/incidents', [TechnicianIncidentController::class, 'index'])->name('planner.incidents');
    Route::get('/planner/rdv-modifies', [AppointmentChangeReviewController::class, 'index'])->name('planner.appointment-changes');
    Route::patch('/planner/rdv-modifies', [AppointmentChangeReviewController::class, 'updateBulk'])
        ->middleware('throttle:10,1')->name('planner.appointment-changes.bulk');
    Route::patch('/planner/rdv-modifies/{appointment}', [AppointmentChangeReviewController::class, 'update'])
        ->whereNumber('appointment')->middleware('throttle:30,1')->name('planner.appointment-changes.update');
    Route::get('/planner/incidents/counts', [TechnicianIncidentController::class, 'counts'])
        ->middleware('throttle:20,1,planning-incidents-count')->name('planner.incidents.counts');
    Route::patch('/planner/incidents/{incident}', [TechnicianIncidentController::class, 'update'])
        ->whereNumber('incident')->middleware('throttle:30,1')->name('planner.incidents.update');
    Route::get('/planner/incidents/{incident}/status', [TechnicianIncidentController::class, 'statusContext'])
        ->whereNumber('incident')->middleware('throttle:30,1')->name('planner.incidents.status.context');
    Route::post('/planner/incidents/{incident}/status', [TechnicianIncidentController::class, 'changeStatus'])
        ->whereNumber('incident')->middleware('throttle:10,1')->name('planner.incidents.status.update');
    Route::post('/planner/incidents/{incident}/status/resume', [TechnicianIncidentController::class, 'resumeStatus'])
        ->whereNumber('incident')->middleware('throttle:10,1')->name('planner.incidents.status.resume');
    Route::put('/profile', [ProfileController::class, 'update'])->middleware('throttle:20,1')->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'password'])->middleware('throttle:5,1')->name('profile.password');
    Route::put('/profile/notifications', [ProfileController::class, 'notifications'])->middleware('throttle:20,1')->name('profile.notifications');
    Route::post('/account/first-password', [FirstLoginPasswordController::class, 'update'])
        ->name('account.first-password.update');

    Route::get('/admin/dashboard', AdminDashboardController::class)->name('admin.dashboard');
    Route::post('/admin/dashboard/health/run', [AdminDashboardController::class, 'runHealthCheck'])->name('admin.dashboard.health.run');
    Route::post('/admin/dashboard/logs/clear', [AdminDashboardController::class, 'clearLogs'])->name('admin.dashboard.logs.clear');
    Route::get('/admin/dashboard/coffrac/logs', [AdminDashboardController::class, 'coffracLogs'])->name('admin.dashboard.coffrac.logs');
    Route::post('/admin/dashboard/tests/run', [AdminDashboardController::class, 'runTests'])->name('admin.dashboard.tests.run');
    Route::get('/admin/telemetrie', [RequestPerformanceController::class, 'index'])->name('admin.performance.index');
    Route::post('/admin/telemetrie', [RequestPerformanceController::class, 'start'])
        ->middleware('throttle:6,1,admin-performance-start')->name('admin.performance.start');
    Route::delete('/admin/telemetrie', [RequestPerformanceController::class, 'stop'])
        ->middleware('throttle:6,1,admin-performance-stop')->name('admin.performance.stop');

    Route::get('/admin/users', [AdminUserController::class, 'index'])->name('admin.users');
    Route::post('/admin/users', [AdminUserController::class, 'store'])->name('admin.users.store');
    Route::put('/admin/users/{user}', [AdminUserController::class, 'update'])->name('admin.users.update');
    Route::delete('/admin/users/{user}', [AdminUserController::class, 'destroy'])->name('admin.users.destroy');
    Route::post('/admin/users/{user}/restore', [AdminUserController::class, 'restore'])->name('admin.users.restore');
    Route::delete('/admin/users/{user}/force', [AdminUserController::class, 'forceDelete'])->name('admin.users.force-delete');
    Route::post('/admin/users/{user}/send-reset-link', [AdminUserController::class, 'sendResetLink'])->name('admin.users.send-reset-link');

    Route::get('/admin/settings', [AdminSettingController::class, 'index'])->name('admin.settings');
    Route::post('/admin/settings/diagnostics', [AdminSettingController::class, 'diagnose'])->middleware('throttle:20,1')->name('admin.settings.diagnostics');
    Route::put('/admin/settings', [AdminSettingController::class, 'update'])->name('admin.settings.update');
    Route::delete('/admin/settings', [AdminSettingController::class, 'destroy'])->name('admin.settings.destroy');
    Route::delete('/admin/settings/external-appointments', [AdminSettingController::class, 'resetExternalAppointments'])->name('admin.settings.external-appointments.reset');

    Route::get('/manager/dashboard', ManagerDashboardController::class)->name('manager.dashboard');
    Route::get('/manager/dashboard/data', [ManagerDashboardController::class, 'data'])->name('manager.dashboard.data');
    Route::post('/manager/dashboard/refresh', [ManagerDashboardController::class, 'refresh'])->name('manager.dashboard.refresh');
    Route::get('/manager/users', [ManagerUserController::class, 'index'])->name('manager.users');
    Route::post('/manager/users', [ManagerUserController::class, 'store'])->name('manager.users.store');
    Route::put('/manager/users/{user}', [ManagerUserController::class, 'update'])->name('manager.users.update');
    Route::delete('/manager/users/{user}', [ManagerUserController::class, 'destroy'])->name('manager.users.destroy');
    Route::post('/manager/users/{user}/restore', [ManagerUserController::class, 'restore'])->name('manager.users.restore');
    Route::delete('/manager/users/{user}/force', [ManagerUserController::class, 'forceDelete'])->name('manager.users.force-delete');
    Route::post('/manager/users/{user}/send-reset-link', [ManagerUserController::class, 'sendResetLink'])->name('manager.users.send-reset-link');
    Route::post('/manager/users/{user}/absences', [ManagerUserController::class, 'storeAbsence'])->name('manager.users.absences.store');
    Route::delete('/manager/users/{user}/absences/{absence}', [ManagerUserController::class, 'destroyAbsence'])->name('manager.users.absences.destroy');
    Route::get('/manager/delegataires', [ManagerDelegataireController::class, 'index'])->name('manager.delegataires');
    Route::post('/manager/delegataires/sync', [ManagerDelegataireController::class, 'sync'])->name('manager.delegataires.sync');
    Route::get('/manager/mail-templates', [ManagerMailTemplateController::class, 'index'])->name('manager.mail-templates');
    Route::post('/manager/mail-templates/senders', [ManagerMailTemplateController::class, 'storeSender'])->name('manager.mail-templates.senders.store');
    Route::put('/manager/mail-templates/senders/{mailSender}', [ManagerMailTemplateController::class, 'updateSender'])->name('manager.mail-templates.senders.update');
    Route::delete('/manager/mail-templates/senders/{mailSender}', [ManagerMailTemplateController::class, 'destroySender'])->name('manager.mail-templates.senders.destroy');
    Route::post('/manager/mail-templates', [ManagerMailTemplateController::class, 'store'])->name('manager.mail-templates.store');
    Route::put('/manager/mail-templates/{mailTemplate}', [ManagerMailTemplateController::class, 'update'])->name('manager.mail-templates.update');
    Route::delete('/manager/mail-templates/{mailTemplate}', [ManagerMailTemplateController::class, 'destroy'])->name('manager.mail-templates.destroy');
    Route::post('/manager/mail-templates/preview', [ManagerMailTemplateController::class, 'preview'])->name('manager.mail-templates.preview');
    Route::get('/manager/services', [ManagerServiceController::class, 'index'])->name('manager.services');
    Route::post('/manager/services', [ManagerServiceController::class, 'store'])->name('manager.services.store');
    Route::put('/manager/services/{service}', [ManagerServiceController::class, 'update'])->name('manager.services.update');
    Route::delete('/manager/services/{service}', [ManagerServiceController::class, 'destroy'])->name('manager.services.destroy');
    Route::get('/manager/lots', [ManagerLotController::class, 'index'])->name('manager.lots');
    Route::get('/manager/lots/modele.xlsx', [ManagerLotController::class, 'template'])->name('manager.lots.template');
    Route::post('/manager/lots', [ManagerLotController::class, 'store'])->name('manager.lots.store');
    Route::patch('/manager/lots/{lot}', [ManagerLotController::class, 'update'])->name('manager.lots.update');
    Route::post('/manager/lots/{lot}/service-preview', [ManagerLotController::class, 'previewService'])->middleware('throttle:60,1')->name('manager.lots.service-preview');
    Route::patch('/manager/lots/{lot}/appointment-targets', [ManagerLotController::class, 'updateAppointmentTargets'])->name('manager.lots.appointment-targets.update');
    Route::delete('/manager/lots/{lot}', [ManagerLotController::class, 'destroy'])->name('manager.lots.destroy');
    Route::post('/manager/lots/imports', [ManagerLotController::class, 'startImport'])->name('manager.lots.imports.store');
    Route::get('/manager/lots/imports/{preview}', [ManagerLotController::class, 'importStatus'])->name('manager.lots.imports.show');
    Route::post('/manager/lots/imports/{preview}/retry', [ManagerLotController::class, 'retryImport'])->name('manager.lots.imports.retry');
    Route::patch('/manager/lots/imports/{preview}/rows/{rowNumber}', [ManagerLotController::class, 'updateImportRow'])->name('manager.lots.imports.rows.update');
    Route::post('/manager/lots/imports/{preview}/confirm', [ManagerLotController::class, 'confirmImport'])->name('manager.lots.imports.confirm');
    Route::get('/manager/lots/{lot}/documents', [ManagerLotController::class, 'documents'])->name('manager.lots.documents.index');
    Route::get('/manager/lots/appointments/{lotAppointment}/suivi', [LotFollowUpController::class, 'show'])->name('manager.lots.appointments.follow-up');
    Route::post('/manager/lots/appointments/{lotAppointment}/suivi', [LotFollowUpController::class, 'store'])->middleware('throttle:30,1');
    Route::patch('/manager/lots/appointments/{lotAppointment}/visits', [ManagerLotController::class, 'updateAppointmentVisits'])->name('manager.lots.appointments.visits.update');
    Route::patch('/manager/lots/appointments/{lotAppointment}/stats-exclusion', [ManagerLotController::class, 'updateAppointmentStatsExclusion'])->name('manager.lots.appointments.stats-exclusion.update');
    Route::get('/manager/lots/appointments/{lotAppointment}/global-plus', [ManagerLotController::class, 'globalPlusStatus'])->name('manager.lots.appointments.global-plus.status');
    Route::get('/manager/lots/appointments/{lotAppointment}/global-plus/references', [ManagerLotController::class, 'globalPlusReferences'])->name('manager.lots.appointments.global-plus.references');
    Route::post('/manager/lots/appointments/{lotAppointment}/global-plus', [ManagerLotController::class, 'storeAppointmentGlobalPlus'])->name('manager.lots.appointments.global-plus.store');
    Route::put('/manager/lots/appointments/{lotAppointment}/global-plus/documents', [ManagerLotController::class, 'syncAppointmentGlobalPlusDocuments'])->name('manager.lots.appointments.global-plus.documents.sync');
    Route::patch('/manager/lots/appointments/{lotAppointment}/global-plus', [ManagerLotController::class, 'updateAppointmentGlobalPlus'])->name('manager.lots.appointments.global-plus.update');
    Route::patch('/manager/lots/appointments/{lotAppointment}/reset-processing', [ManagerLotController::class, 'resetAppointmentProcessing'])->name('manager.lots.appointments.reset-processing');
    Route::post('/manager/lots/appointments/{lotAppointment}/documents', [ManagerLotController::class, 'storeAppointmentDocument'])->name('manager.lots.appointments.documents.store');
    Route::patch('/manager/lots/appointments/documents/{document}', [ManagerLotController::class, 'updateAppointmentDocument'])->name('manager.lots.appointments.documents.update');
    Route::delete('/manager/lots/appointments/documents/{document}', [ManagerLotController::class, 'destroyAppointmentDocument'])->name('manager.lots.appointments.documents.destroy');
    Route::patch('/manager/lots/appointments/{lotAppointment}', [ManagerLotController::class, 'updateAppointment'])->name('manager.lots.appointments.update');
    Route::get('/manager/lots/{lot}/download', [ManagerLotController::class, 'download'])->name('manager.lots.download');
    Route::middleware(EnsureCrmV2Enabled::class)->group(function (): void {
        Route::get('/manager/lots/depuis-dossiers', [LotDossierMembershipController::class, 'create'])->name('manager.lots.from-dossiers');
        Route::get('/manager/lots/depuis-dossiers/recherche', [LotDossierMembershipController::class, 'candidates'])
            ->middleware('throttle:60,1,lot-dossier-search')->name('manager.lots.from-dossiers.search');
        Route::post('/manager/lots/depuis-dossiers', [LotDossierMembershipController::class, 'store'])
            ->middleware('throttle:10,1,lot-dossier-create')->name('manager.lots.from-dossiers.store');
        Route::get('/manager/lots/{lot}/synthesis', [LotSynthesisController::class, 'show'])->name('manager.lots.synthesis.show');
        Route::post('/manager/lots/{lot}/synthesis', [LotSynthesisController::class, 'store'])
            ->middleware('throttle:10,1,lot-synthesis')->name('manager.lots.synthesis.store');
        Route::get('/manager/lots/{lot}/synthesis/download', [LotSynthesisController::class, 'download'])->name('manager.lots.synthesis.download');
    });
    Route::get('/manager/lots/{lot}', [ManagerLotController::class, 'show'])->name('manager.lots.show');
    Route::get('/manager/appointments', [PlannerTrackingController::class, 'index'])->name('manager.appointments');
    Route::get('/manager/appointments/modify', [PlannerBookingController::class, 'index'])->name('manager.appointments.modify');
    Route::post('/manager/appointments/search', [PlannerTrackingController::class, 'search'])->name('manager.appointments.search');
    Route::get('/manager/appointments/coffrac/placed/status', [PlannerTrackingController::class, 'placedCoffracSyncStatus'])->name('manager.appointments.coffrac.placed.status');
    Route::post('/manager/appointments/coffrac/placed/refresh', [PlannerTrackingController::class, 'refreshPlacedCoffracAppointments'])->name('manager.appointments.coffrac.placed.refresh');

    Route::get('/planner/dashboard', PlannerDashboardController::class)->name('planner.dashboard');
    Route::get('/planner/absences/technicians', [PlannerAbsenceController::class, 'technicians'])
        ->middleware(EnsureCrmV2Enabled::class)->name('planner.absences.technicians');
    Route::post('/planner/absences', [PlannerAbsenceController::class, 'store'])
        ->middleware(EnsureCrmV2Enabled::class)->name('planner.absences.store');
    Route::get('/planner/book', [PlannerBookingController::class, 'index'])->name('planner.book');
    Route::get('/planner/book/counts', BookingPendingCountController::class)->middleware('throttle:60,1,planning-booking-count')->name('planner.book.counts');
    Route::get('/planner/book/mar', MymarPendingBookingController::class)->middleware('throttle:60,1')->name('planner.book.mar.index');
    Route::post('/planner/book/mar/place', [MymarBookingActionController::class, 'place'])->middleware('throttle:15,1')->name('planner.book.mar.place');
    Route::post('/planner/book/mar/problem', [MymarBookingActionController::class, 'problem'])->middleware('throttle:15,1')->name('planner.book.mar.problem');
    Route::get('/planner/book/mar/dossiers/{dossier}/placement-rapide', [MymarBookingActionController::class, 'quick'])
        ->whereNumber('dossier')->middleware('throttle:30,1')->name('planner.book.mar.quick');
    Route::get('/planner/book/mar/dossiers/{dossier}/suivi', [MymarFollowUpController::class, 'index'])
        ->whereNumber('dossier')->middleware('throttle:45,1')->name('planner.book.mar.follow-up');
    Route::post('/planner/book/mar/dossiers/{dossier}/suivi', [MymarFollowUpController::class, 'store'])
        ->whereNumber('dossier')->middleware('throttle:15,1')->name('planner.book.mar.follow-up.store');
    Route::get('/planner/book/mar/requests/{id}', [MymarBookingActionController::class, 'status'])->middleware('throttle:60,1')->name('planner.book.mar.status');
    Route::get('/planner/book/mar/appointments/{rdv}/replacement-rapide', [MymarBookingActionController::class, 'scheduled'])
        ->whereNumber('rdv')->middleware('throttle:30,1')->name('planner.book.mar.scheduled');
    Route::post('/planner/book/mar/appointments/{rdv}/confirmation-mail', [MymarBookingActionController::class, 'confirmationMail'])
        ->whereNumber('rdv')->middleware('throttle:15,1')->name('planner.book.mar.confirmation-mail');
    Route::post('/planner/book/mar/reschedule', [MymarBookingActionController::class, 'reschedule'])
        ->middleware('throttle:20,1')->name('planner.book.mar.reschedule');
    Route::get('/planner/appointments/modify', [PlannerBookingController::class, 'index'])->name('planner.appointments.modify');
    Route::get('/planner/book/crm-appointments', [PlannerBookingController::class, 'crmAppointments'])->name('planner.book.crm-appointments.index');
    Route::post('/planner/book/crm-appointments/refresh', [PlannerBookingController::class, 'refreshCrmAppointments'])->name('planner.book.crm-appointments.refresh');
    Route::post('/planner/book/crm-appointments/{crmAppointmentId}/refresh', [PlannerBookingController::class, 'refreshCrmAppointment'])->name('planner.book.crm-appointments.refresh-one');
    Route::patch('/planner/book/crm-appointments/{crmAppointmentId}', [PlannerBookingController::class, 'updateCrmAppointment'])->name('planner.book.crm-appointments.update');
    Route::post('/planner/book/crm-appointments/{crmAppointmentId}/problem', [PlannerBookingController::class, 'markCrmAppointmentProblem'])->name('planner.book.crm-appointments.problem');
    Route::post('/planner/book/analyze', [PlannerBookingController::class, 'analyze'])->name('planner.book.analyze');
    Route::post('/planner/book/technicians/search', [PlannerBookingController::class, 'searchTechnicians'])->name('planner.book.technicians.search');
    Route::post('/planner/book/calendar-window', [PlannerBookingController::class, 'calendarWindow'])->name('planner.book.calendar-window');
    Route::post('/planner/book/lots/appointments/{lotAppointment}/contact', [PlannerBookingController::class, 'processLotContactAppointment'])->name('planner.book.lots.appointments.contact');
    Route::post('/planner/book/lots/pair', \App\Http\Controllers\Planner\LinkedLotBookingController::class)
        ->middleware('throttle:10,1,linked-lot-booking')->name('planner.book.lots.pair');
    Route::get('/planner/book/lots/appointments/{lotAppointment}/dossier', [PlannerBookingController::class, 'lotDossier'])->name('planner.book.lots.appointments.dossier');
    Route::post('/planner/book/lots/appointments/{lotAppointment}/dossier', [PlannerBookingController::class, 'prepareLotDossier'])
        ->middleware('throttle:30,1,lot-dossier-prepare')->name('planner.book.lots.appointments.dossier.prepare');
    Route::get('/planner/book/lots/appointments/{lotAppointment}/notes', [LotFollowUpController::class, 'planningNotes'])->name('planner.book.lots.appointments.notes');
    Route::get('/planner/book/lots/appointments/{lotAppointment}/apercu-suivi', [LotFollowUpController::class, 'preview'])
        ->middleware('throttle:60,1,lot-follow-up-preview')->name('planner.book.lots.appointments.follow-up-preview');
    Route::post('/planner/book/lots/appointments/{lotAppointment}/notes', [LotFollowUpController::class, 'storePlanningNote'])->middleware('throttle:30,1');
    Route::get('/planner/book/lots/{lot}', [PlannerBookingController::class, 'lotOverview'])->name('planner.book.lots.show');
    Route::get('/planner/book/lots/appointments/{lotAppointment}/global-plus', [PlannerBookingController::class, 'globalPlusStatus'])->name('planner.book.lots.appointments.global-plus.status');
    Route::get('/planner/book/lots/appointments/{lotAppointment}/global-plus/references', [PlannerBookingController::class, 'globalPlusReferences'])->name('planner.book.lots.appointments.global-plus.references');
    Route::post('/planner/book/lots/appointments/{lotAppointment}/global-plus', [PlannerBookingController::class, 'storeLotAppointmentGlobalPlus'])->name('planner.book.lots.appointments.global-plus.store');
    Route::put('/planner/book/lots/appointments/{lotAppointment}/global-plus/documents', [PlannerBookingController::class, 'syncLotAppointmentGlobalPlusDocuments'])->name('planner.book.lots.appointments.global-plus.documents.sync');
    Route::post('/planner/book/appointments', [PlannerBookingController::class, 'store'])->name('planner.book.appointments.store');
    Route::post('/planner/book/appointments/{appointment}/mail-preview', [PlannerAppointmentMailController::class, 'preview'])->name('planner.book.appointments.mail.preview');
    Route::post('/planner/book/appointments/{appointment}/mail', [PlannerAppointmentMailController::class, 'send'])->name('planner.book.appointments.mail.send');
    Route::get('/planner/book/appointments/{appointment}/mail-status', [PlannerAppointmentMailController::class, 'status'])->middleware('throttle:60,1')->name('planner.book.appointments.mail.status');
    Route::get('/planner/tracking', [PlannerTrackingController::class, 'index'])->name('planner.tracking');
    Route::post('/planner/tracking/search', [PlannerTrackingController::class, 'search'])->name('planner.tracking.search');
    Route::get('/planner/tracking/coffrac/placed/status', [PlannerTrackingController::class, 'placedCoffracSyncStatus'])->name('planner.tracking.coffrac.placed.status');
    Route::post('/planner/tracking/coffrac/placed/refresh', [PlannerTrackingController::class, 'refreshPlacedCoffracAppointments'])->name('planner.tracking.coffrac.placed.refresh');
    Route::post('/planner/tracking/events', [PlannerTrackingController::class, 'events'])->name('planner.tracking.events');
    Route::patch('/planner/tracking/appointments/{appointment}/comment', [PlannerTrackingController::class, 'updateComment'])
        ->name('planner.tracking.appointments.comment');
    Route::post('/planner/tracking/appointments/{appointment}/problem', [PlannerTrackingController::class, 'markProblem'])
        ->name('planner.tracking.appointments.problem');
    Route::post('/planner/tracking/appointments/{appointment}/coffrac/refresh', [PlannerTrackingController::class, 'refreshCoffracAppointment'])
        ->name('planner.tracking.appointments.coffrac.refresh');
    Route::patch('/planner/tracking/appointments/{appointment}/details', [PlannerTrackingController::class, 'updateDetails'])
        ->name('planner.tracking.appointments.details');
    Route::delete('/planner/tracking/appointments/{appointment}', [PlannerAppointmentCancellationController::class, 'destroy'])
        ->name('planner.tracking.appointments.destroy');
    Route::patch('/planner/tracking/appointments/{appointment}/technician', [PlannerTrackingController::class, 'reassignTechnician'])
        ->name('planner.tracking.appointments.technician');

    Route::get('/tech/planning', [TechPlanningController::class, 'index'])->name('tech.planning');
    Route::get('/mar/appointments/{rdv}/documents', [MymarDocumentController::class, 'index'])
        ->whereNumber('rdv')->middleware('throttle:60,1')->name('mymar.documents.index');
    Route::get('/mar/appointments/{rdv}/documents/{document}', [MymarDocumentController::class, 'download'])
        ->whereNumber(['rdv', 'document'])->middleware('throttle:30,1')->name('mymar.documents.download');
    Route::middleware(EnsureCrmV2Enabled::class)->group(function (): void {
        Route::get('/tech/mar/appointments/{rdv}/on-site-report', [MymarOnSiteReportController::class, 'show'])
            ->whereNumber('rdv')->middleware('throttle:30,1')->name('tech.mar.on-site.show');
        Route::post('/tech/mar/appointments/{rdv}/on-site-report', [MymarOnSiteReportController::class, 'store'])
            ->whereNumber('rdv')->middleware('throttle:10,1')->name('tech.mar.on-site.store');
        Route::post('/tech/mar/appointments/{rdv}/on-site-report/transmit', [MymarOnSiteReportController::class, 'transmit'])
            ->whereNumber('rdv')->middleware('throttle:10,1')->name('tech.mar.on-site.transmit');
        Route::get('/tech/mar/incidents/{incident}/photo', [MymarOnSiteReportController::class, 'photo'])
            ->whereNumber('incident')->name('tech.mar.on-site.photo');
        Route::get('/tech/planning/appointments/{appointment}', [TechAppointmentController::class, 'show'])->whereNumber('appointment')->name('tech.appointments.show');
        Route::post('/tech/planning/appointments/{appointment}/on-site-report', [TechAppointmentController::class, 'report'])
            ->whereNumber('appointment')->middleware('throttle:10,1')->name('tech.appointments.on-site-report');
        Route::get('/tech/planning/appointments/{appointment}/documents/{kind}/{document}', [TechAppointmentController::class, 'download'])
            ->whereNumber(['appointment', 'document'])->whereIn('kind', ['dossier', 'archive', 'lot'])->name('tech.documents.download');
    });
    Route::post('/tech/planning/events', [TechPlanningController::class, 'events'])->name('tech.planning.events');
    Route::post('/tech/planning/appointments/{appointment}/coffrac/refresh', [TechPlanningController::class, 'refreshCoffracAppointment'])
        ->name('tech.planning.appointments.coffrac.refresh');

    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');
});
