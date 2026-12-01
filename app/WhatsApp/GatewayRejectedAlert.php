<?php

namespace App\WhatsApp;

use App\Jobs\SendPushAlert;
use App\Mail\WhatsAppGatewayRejected;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WaChannel;
use App\Push\PushTransport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * WhatsApp refuses the QR gateway itself (status 405, e.g. a WhatsApp Web version it no longer accepts; Prompt AH,
 * 1-12-2026). The numbers' logins are intact, so the agency is not asked to scan again: the number shows TEXT and the
 * platform owner is told (SUPPORT_EMAIL and push to every super admin), once per hour for the whole platform, since
 * every number on the gateway is refused at the same moment.
 */
final class GatewayRejectedAlert
{
    public const TEXT = 'Gateway ditolak WhatsApp, pengelola sedang menangani.';

    public const EVERY_MINUTES = 60;

    private const KEY = 'whatsapp-gateway-rejected-alert';

    /** @return bool whether the owner was told now (false: already told within the hour) */
    public static function tell(WaChannel $channel): bool
    {
        if (! Cache::add(self::KEY, now()->toIso8601String(), now()->addMinutes(self::EVERY_MINUTES))) {
            return false;
        }

        $tenant = Tenant::query()->find($channel->tenant_id)?->name ?? 'agensi tidak dikenal';
        $title = 'Gateway WhatsApp ditolak WhatsApp (405)';
        $body = "Nomor {$channel->name} ({$tenant}) ditolak WhatsApp berulang; nomor lain di gateway yang sama kemungkinan ikut terputus. "
            .'Login nomor masih utuh, agensi tidak diminta scan ulang. Cek versi WhatsApp Web di log gateway: journalctl -u jitu-gateway | grep 405';

        if ($to = config('jitu.support_email')) {
            try {
                Mail::to($to)->send(new WhatsAppGatewayRejected($channel->name, $tenant));
            } catch (Throwable $e) {
                report($e);
            }
        }

        try {
            if (app(PushTransport::class)->enabled() && ($ids = User::query()->where('is_super_admin', true)->pluck('id')->all()) !== []) {
                SendPushAlert::dispatchSync($ids, ['title' => $title, 'body' => mb_strimwidth($body, 0, 180, '…'), 'url' => url('/admin'), 'tag' => 'gateway-rejected']);
            }
        } catch (Throwable $e) {
            report($e);
        }

        return true;
    }
}
