<?php

namespace App\Filament\Resources\Leads;

use App\Filament\Pages\ImportLeads;
use App\Filament\Resources\Leads\Pages\CreateLead;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Schemas\LeadForm;
use App\Filament\Resources\Leads\Tables\LeadsTable;
use App\Models\Lead;
use App\Support\CurrentTenant;
use App\Support\LeadSearch;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class LeadResource extends Resource
{
    protected static ?string $model = Lead::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?string $modelLabel = 'lead';

    protected static ?string $pluralModelLabel = 'lead';

    protected static ?string $navigationLabel = 'Lead';

    protected static ?int $navigationSort = 2;

    /** Sidebar group (App\Providers\Filament\AppPanelProvider::navigationGroups). */
    protected static string|\UnitEnum|null $navigationGroup = 'Penjualan';

    protected static ?string $recordTitleAttribute = 'name';

    /** "Lead" stays lit on Impor lead, which is opened from a button on the list. */
    public static function getNavigationItemActiveRoutePattern(): string|array
    {
        return [parent::getNavigationItemActiveRoutePattern(), ImportLeads::getRouteName()];
    }

    public static function form(Schema $schema): Schema
    {
        return LeadForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return LeadsTable::configure($table);
    }

    /**
     * Agents only ever see the leads they own.
     */
    public static function getEloquentQuery(): Builder
    {
        return static::onlyVisibleLeads(parent::getEloquentQuery());
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return static::onlyVisibleLeads(parent::getRecordRouteBindingEloquentQuery())
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    public static function onlyVisibleLeads(Builder $query): Builder
    {
        $user = auth()->user();
        $role = app(CurrentTenant::class)->roleOf($user);

        return $query->when(
            ! ($role?->seesAllLeads() ?? false),
            fn (Builder $q) => $q->where('owner_id', $user?->getKey()),
        );
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'phone', 'email'];
    }

    /** Name, email or phone typed any way (0812..., +62 812-...), as on the Pipeline and the Lead list. */
    protected static function applyGlobalSearchAttributeConstraints(Builder $query, string $search): void
    {
        LeadSearch::apply($query, $search, ['name' => 'leads.name', 'email' => 'leads.email', 'phone' => 'leads.phone']);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLeads::route('/'),
            'create' => CreateLead::route('/create'),
            'edit' => EditLead::route('/{record}/edit'),
        ];
    }
}
