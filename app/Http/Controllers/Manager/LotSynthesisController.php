<?php

namespace App\Http\Controllers\Manager;

use App\Http\Controllers\Controller;
use App\Models\Lot;
use App\Services\Crm\DocumentResponseHeaders;
use App\Services\LotSynthesis;
use App\Services\LotSynthesisPreview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class LotSynthesisController extends Controller
{
    public function show(Request $request, Lot $lot, LotSynthesisPreview $preview): Response
    {
        $this->authorizeManager($request);
        $synthesis = $lot->synthesis;
        $disk = Storage::disk('local');
        $available = $synthesis && $disk->exists($synthesis['path']);
        $spreadsheet = $available && in_array($synthesis['format'], ['xlsx', 'csv'], true)
            ? $preview->spreadsheet($disk->path($synthesis['path']), $synthesis['format'], $request->integer('sheet'))
            : null;

        return response()->view('manager.lots.synthesis', compact('lot', 'synthesis', 'available', 'spreadsheet'), 200, [
            'Cache-Control' => 'private, no-store',
            'X-Frame-Options' => 'SAMEORIGIN',
        ]);
    }

    public function store(Request $request, Lot $lot, LotSynthesis $syntheses): RedirectResponse
    {
        $this->authorizeManager($request);
        $payload = $request->validate(['synthesis' => ['required', ...LotSynthesis::RULES]]);
        $syntheses->replace($lot, $payload['synthesis']);

        return to_route('manager.lots.synthesis.show', $lot)->with('status', 'Synthèse enregistrée.');
    }

    public function download(Request $request, Lot $lot): StreamedResponse
    {
        $this->authorizeManager($request);
        $synthesis = $lot->synthesis;
        $disk = Storage::disk('local');
        abort_unless($synthesis && $disk->exists($synthesis['path']), 404);
        $inline = $request->boolean('inline') && $synthesis['format'] === 'pdf';

        return $disk->response(
            $synthesis['path'],
            $synthesis['name'],
            DocumentResponseHeaders::forFile('application/pdf', $inline),
            $inline ? 'inline' : 'attachment',
        );
    }

    private function authorizeManager(Request $request): void
    {
        abort_unless($request->user()?->admin || $request->user()?->role === 0, 403);
    }
}
