<?php

namespace App\Http\Controllers\Admin;

use App\Services\RequestPerformanceCapture;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

class RequestPerformanceController
{
    public function index(Request $request, RequestPerformanceCapture $capture): Response
    {
        $this->authorize($request);

        // List only reviewed GET pages. Some GET endpoints dispatch jobs or sync with third parties.
        $probes = config('crm.v2_enabled') ? [
            ['Dossiers CRM', 'v2.dossiers.index', [], false],
            ['Rapports Genius · 100 lignes (appel JSON)', 'v2.dossiers.index', ['status' => 'report', 'per_page' => 100], true],
            ['Lots · cartes', 'manager.lots', [], false],
            ['Lots · liste', 'manager.lots', ['view' => 'list'], false],
            ['Prendre un RDV', 'planner.book', [], false],
            ['Suivi des RDV', 'planner.tracking', [], false],
        ] : [];

        return response()->view('admin.performance', [
            'report' => $capture->report(),
            'probes' => $probes,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function start(Request $request, RequestPerformanceCapture $capture): RedirectResponse
    {
        $this->authorize($request);

        try {
            $started = $capture->start();
        } catch (RuntimeException) {
            return to_route('admin.performance.index')->withErrors(['capture' => 'Stockage de la capture indisponible.']);
        }

        return to_route('admin.performance.index')->with('status', $started
            ? 'Capture démarrée. Reproduisez les lenteurs dans le CRM.' : 'Une capture est déjà en cours.');
    }

    public function stop(Request $request, RequestPerformanceCapture $capture): RedirectResponse
    {
        $this->authorize($request);
        $capture->stop();

        return to_route('admin.performance.index');
    }

    private function authorize(Request $request): void
    {
        $user = $request->user();
        abort_unless($user?->admin && ! $user->isExternal() && ! $user->trashed() && ! $user->must_change_password, 403);
    }
}
