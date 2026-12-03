<?php

namespace App\Http\Controllers;

use App\Models\CustomerReview;
use App\Models\Tenant;
use App\Support\CurrentTenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * The picture or video of a review (Prompt AG): shown in Review Pelanggan and the Inbox, downloaded with ?unduh=1.
 * Private files, opened only by members of the review's agency.
 */
class ReviewFileController extends Controller
{
    public function show(Request $request, int $review, CurrentTenant $current): Response
    {
        abort_if($request->user() === null, 404);

        $row = CustomerReview::query()->withoutGlobalScopes()->find($review);
        $tenant = $row === null ? null : Tenant::query()->find($row->tenant_id);
        $path = (string) $row?->path;

        abort_if($tenant === null || $path === '' || ! str_starts_with($path, "reviews/{$tenant->getKey()}/"), 404);
        abort_unless($current->run($tenant, fn () => $current->roleOf($request->user()) !== null) && Storage::disk('local')->exists($path), 404);

        $disk = Storage::disk('local');
        $mime = (string) $disk->mimeType($path);
        $name = 'review-'.$row->getKey().'.'.strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return response()->file($disk->path($path), [
            'Content-Type' => $mime,
            'Content-Disposition' => $request->boolean('unduh') ? 'attachment; filename="'.$name.'"' : 'inline',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
