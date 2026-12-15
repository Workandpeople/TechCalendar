<?php

namespace App\Http\Responses;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

final readonly class DocumentUploadResponse implements Responsable
{
    public function __construct(private string $url, private string $message) {}

    public function toResponse($request): JsonResponse|RedirectResponse
    {
        $request->session()->flash('status', $this->message);

        // Avoid following a redirect inside the upload request and loading the dossier twice.
        return $request->ajax() && $request->wantsJson()
            ? response()->json(['url' => $this->url], 201)
            : redirect()->to($this->url);
    }
}
