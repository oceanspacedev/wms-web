<?php

namespace App\Filament\Resources\Corrections\Pages;

use App\Filament\Resources\Corrections\CorrectionResource;
use App\Models\Correction;
use App\Models\User;
use App\Services\Corrections\CorrectionApprovers;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListCorrections extends ListRecords
{
    protected static string $resource = CorrectionResource::class;

    protected ?string $subheading = 'Perbaikan SJ dan penerimaan PO dari pencatatnya. Bandingkan nilai lama dan baru, lalu setujui atau tolak.';

    /**
     * Bawaan: yang sedang menjadi giliran orang ini. Super admin juga bisa melihat semua yang menunggu.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $user = auth()->user();
        $approvers = app(CorrectionApprovers::class);
        $turnIds = $user instanceof User ? $approvers->turnIds($user) : [];

        $tabs = [
            'giliran_saya' => Tab::make('Giliran saya')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereKey($turnIds))
                ->badge(count($turnIds))
                ->badgeColor('warning'),
        ];

        if ($user instanceof User && $approvers->isSuperAdmin($user)) {
            $tabs['semua_menunggu'] = Tab::make('Semua yang menunggu')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', Correction::STATUS_PENDING))
                ->badge(fn (): int => Correction::query()->pending()->count())
                ->badgeColor('gray');
        }

        $tabs['sudah_diputuskan'] = Tab::make('Sudah diputuskan')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', '!=', Correction::STATUS_PENDING));

        return $tabs;
    }
}
