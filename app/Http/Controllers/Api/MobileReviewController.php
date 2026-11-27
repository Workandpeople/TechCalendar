<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Mobile\MobileReviewWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class MobileReviewController extends Controller
{
    public function details(Request $request, int $id, MobileReviewWorkspace $review)
    {
        abort_unless($review->allows($request->user()), 403);

        return response()->json(['documents' => [$review->document($id)], 'can_upload_document' => false, 'can_report' => true]);
    }

    public function context(Request $request, int $id, MobileReviewWorkspace $review)
    {
        abort_unless($review->allows($request->user()), 403);
        $review->document($id);

        return response()->json(['snapshot' => str_repeat('a', 64), 'can_report' => true, 'request_id' => (string) Str::uuid()]);
    }

    public function report(Request $request, int $id, MobileReviewWorkspace $review)
    {
        abort_unless($review->allows($request->user()), 403);
        $review->document($id);
        $request->validate(['request_id' => ['required', 'uuid'], 'reason' => ['required', 'in:absent,refused,forgotten,unreachable,access,other'],
            'photo' => ['required', 'image', 'max:10240'], 'comment' => ['nullable', 'required_if:reason,other', 'string', 'max:2000']]);

        return response()->json(['message' => 'Mode demonstration : exemple valide, aucune photo conservee et aucun signalement reel envoye.']);
    }

    public function document(Request $request, int $id, MobileReviewWorkspace $review)
    {
        abort_unless($review->allows($request->user()), 403);
        $review->document($id);

        return response($review->pdf())->withHeaders(['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="demonstration.pdf"',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }
}
