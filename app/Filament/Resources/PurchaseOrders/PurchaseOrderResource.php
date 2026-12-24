<?php

namespace App\Filament\Resources\PurchaseOrders;

use App\Filament\Resources\Corrections\RelationManagers\CorrectionHistoryRelationManager;
use App\Filament\Resources\PurchaseOrders\Pages\CreatePurchaseOrder;
use App\Filament\Resources\PurchaseOrders\Pages\EditPurchaseOrder;
use App\Filament\Resources\PurchaseOrders\Pages\ListPurchaseOrders;
use App\Filament\Resources\PurchaseOrders\Pages\ViewPurchaseOrder;
use App\Filament\Resources\PurchaseOrders\Schemas\PurchaseOrderForm;
use App\Filament\Resources\PurchaseOrders\Schemas\PurchaseOrderInfolist;
use App\Filament\Resources\PurchaseOrders\Tables\PurchaseOrdersTable;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\MediaUrl;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PurchaseOrderResource extends Resource
{
    protected static ?string $model = PurchaseOrder::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static \UnitEnum|string|null $navigationGroup = 'Tracking Order';

    protected static ?string $navigationLabel = 'Purchase Order';

    protected static ?string $modelLabel = 'Purchase Order';

    protected static ?string $pluralModelLabel = 'Purchase Orders';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return PurchaseOrderForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return PurchaseOrderInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PurchaseOrdersTable::configure($table);
    }

    /**
     * @return array<string, array{label: string, url: ?string}>
     */
    public static function photos(PurchaseOrder $record): array
    {
        $photos = [];

        foreach (PurchaseOrder::PHOTO_FIELDS as $field => $label) {
            $photos[$field] = [
                'label' => $label,
                'url' => MediaUrl::for(self::availablePhoto($record->getAttribute($field))),
            ];
        }

        return $photos;
    }

    private static function availablePhoto(?string $path): ?string
    {
        if (blank($path) || Str::startsWith($path, ['http://', 'https://'])) {
            return $path;
        }

        $disk = config('filament.default_filesystem_disk');
        if (config("filesystems.disks.{$disk}.driver") === 'local' && Storage::disk($disk)->missing($path)) {
            return null;
        }

        return $path;
    }

    public static function getRelations(): array
    {
        return [
            CorrectionHistoryRelationManager::class,
        ];
    }

    /**
     * Sama dengan API mobile: selain super admin hanya melihat data yang dicatat akunnya sendiri.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = auth()->user();

        return $user instanceof User ? $query->visibleTo($user) : $query->whereRaw('1 = 0');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPurchaseOrders::route('/'),
            'create' => CreatePurchaseOrder::route('/create'),
            'view' => ViewPurchaseOrder::route('/{record}'),
            'edit' => EditPurchaseOrder::route('/{record}/edit'),
        ];
    }
}
