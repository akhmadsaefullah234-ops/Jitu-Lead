<?php

namespace App\Mail;

use App\Models\AgencySender;
use App\Models\Store;
use App\Models\Tenant;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * /admin > Agensi > "Email pengirim" (Prompt AJ), for the platform owner only: the name, address and Reply-To an
 * agency's buyer emails come from, and "Domain sudah diverifikasi di Resend". Until that is ticked the agency keeps
 * the platform sender. "Kirim email uji" sends one email to the owner from the address in the form, without saving
 * and without any call to Resend's API (the SMTP key may only send). docs/agency-sender.md has the DNS steps.
 */
final class AgencySenderAdmin
{
    public static function action(): Action
    {
        return Action::make('sender')->label('Email pengirim')->icon(Heroicon::OutlinedEnvelope)
            ->modalHeading('Email pengirim agensi')
            ->modalDescription('Dipakai untuk email ke pembeli agensi ini (instruksi bayar, akses produk digital, pengingat bayar, dan email pembeli lain). Email platform tidak berubah.')
            ->fillForm(fn (Tenant $record) => self::defaults($record))
            ->schema([
                TextInput::make('name')->label('Nama tampilan')->required()->maxLength(100)->placeholder('Quickers'),
                TextInput::make('address')->label('Alamat pengirim')->required()->maxLength(254)
                    ->placeholder('pesanan@quicker.'.(AgencySenders::baseDomain() ?: 'jitulead.com'))
                    ->helperText('Harus di subdomain agensi: nama@{subdomain}.'.(AgencySenders::baseDomain() ?: 'jitulead.com').', atau domain sendiri yang sudah diverifikasi.'),
                TextInput::make('reply_to')->label('Reply-To')->email()->maxLength(254)
                    ->helperText('Balasan pembeli masuk ke sini. Kosong: email agensi di Profil agensi.'),
                Toggle::make('verified')->label('Domain sudah diverifikasi di Resend')
                    ->helperText('Nyalakan hanya setelah domain berstatus Verified di Resend. Mati: email pembeli tetap dari pengirim platform.'),
                Text::make('Bila pengirim agensi ditolak, email dikirim ulang sekali dari pengirim platform, tercatat di lead, dan Anda diberi tahu sekali sehari. Langkah DNS: docs/agency-sender.md.'),
            ])
            ->extraModalFooterActions([
                Action::make('sendTest')->label('Kirim email uji')->color('gray')->icon(Heroicon::OutlinedPaperAirplane)
                    ->action(function (Action $action, Tenant $record) {
                        $data = $action->getParentAction()?->getRawData() ?: ($action->getLivewire()->mountedActions[0]['data'] ?? []);
                        [$ok, $message] = self::sendTest($record, (array) $data, (string) auth()->user()?->email);
                        Notification::make()->title($ok ? 'Email uji terkirim' : 'Email uji gagal')->body($message)
                            ->{$ok ? 'success' : 'danger'}()->persistent()->send();
                    }),
            ])
            ->action(function (Tenant $record, array $data) {
                $values = self::clean($data);

                if ($values['name'] === '') {
                    throw ValidationException::withMessages(['mountedActions.0.data.name' => 'Nama tampilan wajib diisi.']);
                }

                if ($problem = AgencySenders::problem($record, $values['address'], $values['verified'])) {
                    throw ValidationException::withMessages(['mountedActions.0.data.address' => $problem]);
                }

                $sender = AgencySenders::of($record) ?? (new AgencySender)->forceFill(['tenant_id' => $record->getKey()]);
                $sender->forceFill($values + ['domain' => AgencySenders::domainOf($values['address'])])->save();

                Notification::make()->title('Email pengirim disimpan')->success()
                    ->body(AgencySenders::active($record) !== null
                        ? "Email pembeli {$record->name} kini dari \"{$sender->name}\" <{$sender->address}>."
                        : 'Belum dipakai: email pembeli tetap dari pengirim platform sampai domain ditandai terverifikasi.')
                    ->send();
            });
    }

    /**
     * Sends one email to the owner from the form's sender. Returns [sent, what to show].
     *
     * @param  array<string, mixed>  $data
     * @return array{0: bool, 1: string}
     */
    public static function sendTest(Tenant $tenant, array $data, string $to): array
    {
        $values = self::clean($data);

        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return [false, 'Akun Anda tidak punya alamat email.'];
        }

        if ($values['name'] === '') {
            return [false, 'Isi nama tampilan dulu.'];
        }

        // The verified mark is not needed for a test: the test is how the owner checks the domain before ticking it.
        if ($problem = AgencySenders::problem($tenant, $values['address'], true)) {
            return [false, $problem];
        }

        try {
            Mail::to($to)->send(new AgencySenderCheck($tenant->name, $values['name'], $values['address'], $values['reply_to'] ?: AgencySenders::replyTo($tenant, null)));
        } catch (TransportExceptionInterface $e) {
            return [false, "Ditolak layanan email: \"{$values['address']}\". Pesan server: ".Str::limit($e->getMessage(), 300)];
        }

        return [true, "Dikirim dari \"{$values['name']}\" <{$values['address']}> ke {$to}. Cek kotak masuk dan folder spam."];
    }

    /** @return array<string, mixed> */
    private static function defaults(Tenant $tenant): array
    {
        if ($sender = AgencySenders::of($tenant)) {
            return $sender->only(['name', 'address', 'reply_to', 'verified']);
        }

        $sub = Store::query()->withoutGlobalScopes()->where('tenant_id', $tenant->getKey())->value('subdomain') ?: $tenant->slug;
        $base = AgencySenders::baseDomain();

        return [
            'name' => $tenant->name,
            'address' => $base !== '' && filled($sub) ? 'pesanan@'.$sub.'.'.$base : null,
            'reply_to' => AgencySenders::replyTo($tenant, null),
            'verified' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, address: string, reply_to: ?string, verified: bool}
     */
    private static function clean(array $data): array
    {
        $name = trim(preg_replace('/[\r\n<>"]+/', ' ', (string) ($data['name'] ?? '')));
        $reply = mb_strtolower(trim((string) ($data['reply_to'] ?? '')));

        return [
            'name' => Str::limit($name, 100, ''),
            'address' => mb_strtolower(trim((string) ($data['address'] ?? ''))),
            'reply_to' => filter_var($reply, FILTER_VALIDATE_EMAIL) ? $reply : null,
            'verified' => (bool) ($data['verified'] ?? false),
        ];
    }
}
