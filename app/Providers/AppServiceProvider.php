<?php

namespace App\Providers;

use App\Filament\Resources\CsaShipments\Pages\ListCsaShipments;
use App\Filament\Resources\CsaShipments\Tables\DataPengirimanTable;
use App\Models\Correction;
use App\Models\PurchaseOrder;
use App\Models\TrackingOrder;
use App\Services\DealerAliasRegistry;
use App\Services\NotaOcr\ClaudeNotaExtractor;
use App\Services\NotaOcr\GeminiNotaExtractor;
use App\Services\NotaOcr\NotaExtractor;
use App\Services\NotaOcr\NotaOcrSettings;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\Columns\Column;
use Filament\Tables\View\TablesRenderHook;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Per request / per job queue: alias yang diubah di proses lain terbaca lagi dari cache
        $this->app->scoped(DealerAliasRegistry::class);

        // Pembaca foto nota: satu provider AI sesuai Pengaturan > AI, dibuat ulang tiap dipakai supaya ikut setelan terbaru
        $this->app->bind(NotaExtractor::class, function ($app): NotaExtractor {
            $settings = $app->make(NotaOcrSettings::class);

            return match ($settings->provider()) {
                NotaOcrSettings::PROVIDER_GEMINI => new GeminiNotaExtractor(
                    apiKey: $settings->apiKey(NotaOcrSettings::PROVIDER_GEMINI),
                    model: $settings->model(NotaOcrSettings::PROVIDER_GEMINI),
                ),
                default => new ClaudeNotaExtractor(
                    apiKey: $settings->apiKey(NotaOcrSettings::PROVIDER_CLAUDE),
                    model: $settings->model(NotaOcrSettings::PROVIDER_CLAUDE),
                    effort: $settings->claudeEffort(),
                ),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Riwayat perbaikan menyimpan jenis data sebagai nama pendek, bukan nama kelas
        Relation::morphMap([
            Correction::TYPE_TRACKING_ORDER => TrackingOrder::class,
            Correction::TYPE_PURCHASE_ORDER => PurchaseOrder::class,
        ]);

        RateLimiter::for('api-login', function (Request $request): Limit {
            $login = Str::lower($request->string('login')->toString().'|'.$request->string('whatsapp_number')->toString());

            return Limit::perMinute(5)->by(Str::transliterate($login.'|'.$request->ip()));
        });

        Gate::define('viewLogViewer', function ($user = null): bool {
            return (bool) (
                $user?->hasRole('super_admin')
                || $user?->can('ViewLogViewer')
                || $user?->can('view_log_viewer')
                || $user?->can('View:LogViewer')
            );
        });

        Gate::define('viewApiDocs', function ($user = null): bool {
            return (bool) (
                app()->environment('local', 'testing')
                || $user?->hasRole('super_admin')
                || $user?->can('ViewApiDocs')
                || $user?->can('view_api_docs')
                || $user?->can('View:ApiDocs')
                || $user?->can('ViewScramble')
                || $user?->can('view_scramble')
            );
        });

        FilamentView::registerRenderHook(
            TablesRenderHook::HEADER_CELL,
            function (array $data): string {
                $column = $data['column'] ?? null;
                $isReordering = (bool) ($data['isReordering'] ?? false);

                if ($isReordering || ! $column instanceof Column || $column->getName() !== 'tujuan_dealer') {
                    return '';
                }

                $livewire = $column->getLivewire();
                $activeValues = array_values(array_filter(
                    (array) data_get($livewire, 'tableFilters.tujuan_dealer.values', []),
                    fn ($value): bool => filled($value),
                ));

                return view('filament.csa-shipments.dealer-header-cell', [
                    'column' => $column,
                    'livewire' => $livewire,
                    'activeValues' => $activeValues,
                    'initialOptions' => array_values(DataPengirimanTable::dealerOptions()),
                ])->render();
            },
            scopes: ListCsaShipments::class,
        );
    }
}
