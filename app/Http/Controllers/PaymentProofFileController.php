<?php

namespace App\Http\Controllers;

use App\Digital\PaymentProofs;
use App\Models\Lead;
use App\Models\PaymentProof;
use App\Models\Tenant;
use App\Support\CurrentTenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** A transfer proof a buyer uploaded on /bukti/{token}, shown only to members of that agency who may open the lead. */
class PaymentProofFileController extends Controller
{
    public function show(Request $request, int $proof, CurrentTenant $current): Response
    {
        abort_if($request->user() === null, 404);

        $row = PaymentProof::query()->withoutGlobalScopes()->find($proof);
        $tenant = $row === null ? null : Tenant::query()->find($row->tenant_id);
        $lead = $tenant === null ? null : Lead::query()->withoutGlobalScopes()->where('tenant_id', $tenant->getKey())->find($row->lead_id);

        abort_if($lead === null || ! str_starts_with($row->path, "{$tenant->getKey()}/{$lead->getKey()}/"), 404);

        $allowed = $current->run($tenant, fn () => $current->roleOf($request->user()) !== null && Gate::forUser($request->user())->allows('view', $lead));
        $disk = Storage::disk(PaymentProofs::DISK);

        // The same answer for "no such file" and "not yours", so ids cannot be probed.
        abort_unless($allowed && $disk->exists($row->path), 404);

        // The type checked at upload, never guessed again. A picture gets a locked-down sandbox; a PDF cannot (the
        // browser's viewer would not open), and its content was checked to really be a PDF.
        return response()->file($disk->path($row->path), [
            'Content-Type' => $row->mime,
            'Content-Disposition' => 'inline; filename="bukti-transfer-'.$row->getKey().'.'.pathinfo($row->path, PATHINFO_EXTENSION).'"',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ] + ($row->isPdf() ? [] : ['Content-Security-Policy' => "default-src 'none'; sandbox"]));
    }
}
