<?php

namespace App\Filament\Admin\Pages;

use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\Tenant;
use App\Privacy\PlatformLeadConsent;
use App\Privacy\PlatformLeadExport;
use App\Support\Audit;
use App\Support\Industry;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * "Data Lead" (Prompt Z, platform admins only): how many leads each business category and agency has, and whether the
 * agency allows the platform to download them (PlatformLeadConsent, off by default). The download (one .xlsx,
 * PlatformLeadExport) takes only consenting agencies and needs two-step verification on the account, the password
 * again, and stays under a rate limit. Each download is logged per agency (visible to that agency in Data & privasi)
 * and the file is never kept on the server. There is no way to message, import or send this data anywhere from here.
 */
class LeadData extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static ?string $navigationLabel = 'Data Lead';

    protected static ?string $title = 'Data Lead';

    protected static ?string $slug = 'data-lead';

    protected static ?int $navigationSort = 9;

    protected string $view = 'filament.admin.lead-data';

    public const PER_HOUR = 5;

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_super_admin;
    }

    /** @return list<array{id: int, name: string, industry: string, leads: int, consent: bool, since: ?string, by: ?string}> */
    public function agencies(): array
    {
        $granted = PlatformLeadConsent::grantedTenantIds()->flip();
        $counts = Lead::query()->withoutGlobalScope('tenant')->select('tenant_id', DB::raw('count(*) as n'))->groupBy('tenant_id')->pluck('n', 'tenant_id');

        return Tenant::query()->orderBy('name')->get()->map(function (Tenant $t) use ($granted, $counts) {
            $consent = $granted->has($t->getKey()) ? PlatformLeadConsent::current($t) : null;

            return [
                'id' => $t->getKey(), 'name' => $t->name, 'industry' => $t->industry()->label(), 'leads' => (int) ($counts[$t->getKey()] ?? 0),
                'consent' => $consent !== null, 'since' => $consent?->created_at?->timezone('Asia/Jakarta')->format('d M Y H:i'), 'by' => $consent?->user?->name,
            ];
        })->all();
    }

    /** @return array<string, array{label: string, agencies: int, leads: int, consenting: int, downloadable: int}> */
    public function categories(): array
    {
        $out = [];

        foreach ($this->agencies() as $a) {
            $row = &$out[$a['industry']];
            $row ??= ['label' => $a['industry'], 'agencies' => 0, 'leads' => 0, 'consenting' => 0, 'downloadable' => 0];
            $row['agencies']++;
            $row['leads'] += $a['leads'];
            $row['consenting'] += $a['consent'] ? 1 : 0;
            $row['downloadable'] += $a['consent'] ? $a['leads'] : 0;
            unset($row);
        }

        return $out;
    }

    public function hasTwoFactor(): bool
    {
        return filled(auth()->user()?->getAppAuthenticationSecret());
    }

    /** The newest downloads, for the record. */
    public function history()
    {
        return AuditLog::query()->with(['user:id,name', 'tenant:id,name'])->where('action', 'platform_leads.export')->whereNull('tenant_id')->latest('id')->limit(20)->get();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('twoFactor')->label('Aktifkan verifikasi dua langkah')->icon(Heroicon::OutlinedShieldCheck)->color('warning')
                ->visible(fn () => ! $this->hasTwoFactor())
                ->url(fn () => Filament::getProfileUrl()),
            Action::make('download')->label('Unduh Excel')->icon(Heroicon::OutlinedArrowDownTray)
                ->disabled(fn () => ! $this->hasTwoFactor())
                ->tooltip(fn () => $this->hasTwoFactor() ? null : 'Aktifkan verifikasi dua langkah di profil dulu.')
                ->modalHeading('Unduh data lead agensi yang menyetujui')
                ->modalDescription('Hanya agensi yang menyalakan izin di Data & privasi mereka. Tanpa isi chat, bukti bayar, atau data rekening. Unduhan dicatat dan terlihat oleh tiap agensi terkait. Data ini tidak boleh dipakai untuk menghubungi pembeli atau diberikan ke agensi lain.')
                ->modalSubmitActionLabel('Unduh')
                ->schema([
                    Select::make('industries')->label('Kategori bisnis')->multiple()->options(Industry::options())->placeholder('Semua kategori'),
                    Select::make('tenants')->label('Agensi')->multiple()->searchable()
                        ->options(fn () => Tenant::query()->whereIn('id', PlatformLeadConsent::grantedTenantIds())->orderBy('name')->pluck('name', 'id')->all())
                        ->placeholder('Semua agensi yang menyetujui'),
                    DatePicker::make('from')->label('Lead masuk dari'),
                    DatePicker::make('until')->label('Sampai'),
                    TextInput::make('password')->label('Kata sandi Anda')->password()->required()->revealable(false),
                ])
                ->action(fn (array $data) => $this->download($data)),
        ];
    }

    public function download(array $data): mixed
    {
        $user = auth()->user();

        if (! $user?->is_super_admin || ! $this->hasTwoFactor()) {
            abort(403);
        }

        if (! Hash::check((string) ($data['password'] ?? ''), (string) $user->password)) {
            throw ValidationException::withMessages(['mountedActions.0.data.password' => 'Kata sandi salah.']);
        }

        $key = 'platform-leads:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($key, self::PER_HOUR)) {
            Notification::make()->title('Terlalu sering')->body('Unduhan dibatasi '.self::PER_HOUR.' kali per jam.')->warning()->send();

            return null;
        }

        RateLimiter::hit($key, 3600);
        $filters = array_intersect_key($data, array_flip(['industries', 'tenants', 'from', 'until']));
        $result = app(PlatformLeadExport::class)->write($filters);
        $names = Tenant::query()->whereIn('id', array_keys($result['per_tenant']))->pluck('name', 'id');

        Audit::log('platform_leads.export', 'Unduh data lead platform ('.$result['rows'].' baris)', ['filters' => $filters, 'rows' => $result['rows'], 'per_tenant' => $result['per_tenant']], null);

        foreach ($result['per_tenant'] as $tenantId => $rows) {
            Audit::log('platform_leads.export', 'Pengelola platform ('.$user->name.') mengunduh '.$rows.' lead agensi ini', ['filters' => $filters, 'rows' => $rows],
                Tenant::query()->find($tenantId) ?? null);
        }

        return response()->download($result['path'], 'data-lead-'.now()->format('Ymd-His').'.xlsx')->deleteFileAfterSend();
    }
}
