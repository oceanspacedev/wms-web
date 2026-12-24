<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\NotaVerificationStatsWidget;
use App\Services\NotaOcr\NotaExtractionException;
use App\Services\NotaOcr\NotaExtractor;
use App\Services\NotaOcr\NotaOcrSettings;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

/**
 * Pengaturan AI untuk verifikasi nota surat jalan: satu provider aktif (provider, model, API key),
 * lalu mode Mati / Manual / Otomatis. Bot Telegram memakai setelan sendiri (services.ai di .env).
 *
 * @property-read Schema $form
 */
class NotaOcrSettingsPage extends Page
{
    use HasPageShield;

    protected static ?string $slug = 'pengaturan-ai';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static \UnitEnum|string|null $navigationGroup = 'Pengaturan';

    protected static ?string $navigationLabel = 'AI';

    protected static ?string $title = 'Pengaturan AI';

    protected static ?int $navigationSort = 1;

    protected Width|string|null $maxContentWidth = Width::FourExtraLarge;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill($this->currentState());
    }

    protected function getHeaderWidgets(): array
    {
        return [NotaVerificationStatsWidget::class];
    }

    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Provider AI')
                    ->description('Provider AI untuk verifikasi surat jalan terhadap foto nota.')
                    ->icon(Heroicon::OutlinedCpuChip)
                    ->columns(2)
                    ->schema([
                        ToggleButtons::make('provider')
                            ->label('Provider')
                            ->options(array_map(fn (array $provider): string => $provider['label'], NotaOcrSettings::PROVIDERS))
                            ->inline()
                            ->required()
                            ->live()
                            // Ganti provider: model ikut model tersimpan provider itu, isian key dikosongkan
                            ->afterStateUpdated(function (?string $state, Set $set): void {
                                $set('model', app(NotaOcrSettings::class)->model($state));
                                $set('api_key', null);
                            })
                            ->columnSpanFull(),
                        TextInput::make('model')
                            ->label('Model')
                            ->required()
                            ->datalist(fn (Get $get): array => NotaOcrSettings::PROVIDERS[$get('provider')]['models'] ?? [])
                            ->helperText(fn (Get $get): ?string => NotaOcrSettings::PROVIDERS[$get('provider')]['note'] ?? null),
                        TextInput::make('api_key')
                            ->label('API key')
                            ->password()
                            ->revealable()
                            ->autocomplete('off')
                            ->placeholder(fn (Get $get): string => app(NotaOcrSettings::class)->maskedApiKey($get('provider')) ?? 'Belum diisi')
                            ->helperText('Kosongkan bila tidak diganti.')
                            ->suffixAction(
                                Action::make('forgetKey')
                                    ->icon(Heroicon::Trash)
                                    ->color('danger')
                                    ->tooltip('Hapus key')
                                    ->requiresConfirmation()
                                    ->visible(fn (Get $get): bool => app(NotaOcrSettings::class)->apiKeySource($get('provider')) === 'panel')
                                    ->action(function (Get $get): void {
                                        app(NotaOcrSettings::class)->forgetApiKey((string) $get('provider'));
                                        Notification::make()->success()->title('Key dihapus')->send();
                                    }),
                            ),
                        Select::make('claude_effort')
                            ->label('Ketelitian')
                            ->options(['low' => 'Cepat (paling hemat)', 'medium' => 'Seimbang', 'high' => 'Teliti'])
                            ->selectablePlaceholder(false)
                            ->visible(fn (Get $get): bool => $get('provider') === NotaOcrSettings::PROVIDER_CLAUDE),
                    ]),

                Section::make('Verifikasi Nota Surat Jalan')
                    ->description('Membaca ulang foto nota untuk memperbaiki isian kurir.')
                    ->icon(Heroicon::OutlinedDocumentMagnifyingGlass)
                    ->schema([
                        ToggleButtons::make('mode')
                            ->label('Mode')
                            ->options([NotaOcrSettings::MODE_OFF => 'Mati', NotaOcrSettings::MODE_MANUAL => 'Manual', NotaOcrSettings::MODE_AUTO => 'Otomatis'])
                            ->icons([NotaOcrSettings::MODE_OFF => Heroicon::OutlinedPause, NotaOcrSettings::MODE_MANUAL => Heroicon::OutlinedCursorArrowRays, NotaOcrSettings::MODE_AUTO => Heroicon::OutlinedClock])
                            ->colors([NotaOcrSettings::MODE_OFF => 'gray', NotaOcrSettings::MODE_MANUAL => 'primary', NotaOcrSettings::MODE_AUTO => 'success'])
                            ->inline()
                            ->required()
                            ->live()
                            ->helperText(fn (Get $get): string => match ($get('mode')) {
                                NotaOcrSettings::MODE_OFF => 'Tombol Verifikasi Nota disembunyikan, tidak ada token terpakai.',
                                NotaOcrSettings::MODE_AUTO => 'Tombol tetap ada, dan surat jalan yang belum dibaca diproses terjadwal.',
                                default => 'AI hanya jalan saat tombol Verifikasi Nota diklik.',
                            }),
                        Grid::make(3)
                            ->visible(fn (Get $get): bool => $get('mode') === NotaOcrSettings::MODE_AUTO)
                            ->schema([
                                TextInput::make('batch_size')
                                    ->label('SJ per putaran')
                                    ->numeric()
                                    ->minValue(1)
                                    ->maxValue(50)
                                    ->required(),
                                Select::make('interval_minutes')
                                    ->label('Setiap')
                                    ->options([5 => '5 menit', 10 => '10 menit', 15 => '15 menit', 30 => '30 menit', 60 => '1 jam', 180 => '3 jam', 360 => '6 jam', 1440 => '1 hari'])
                                    ->selectablePlaceholder(false)
                                    ->required(),
                                TextInput::make('max_failed_attempts')
                                    ->label('Coba ulang')
                                    ->helperText('Untuk foto yang gagal diproses tanpa hasil bacaan. AI yang menolak atau tidak bisa dihubungi tidak dihitung: putaran berhenti dan SJ tetap antre.')
                                    ->numeric()
                                    ->minValue(1)
                                    ->maxValue(10)
                                    ->required(),
                            ]),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')
                            ->label('Simpan')
                            ->submit('save')
                            ->keyBindings(['mod+s']),
                    ])->key('form-actions'),
                ]),
        ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $settings = app(NotaOcrSettings::class);
        $provider = $data['provider'];

        $before = [$settings->provider(), $settings->model($provider), $settings->apiKey($provider)];

        $settings->save([
            'mode' => $data['mode'],
            'provider' => $provider,
            "{$provider}_model" => $data['model'],
            "{$provider}_api_key" => $data['api_key'] ?? null,
            'claude_effort' => $data['claude_effort'] ?? null,
            'batch_size' => $data['batch_size'] ?? null,
            'interval_minutes' => $data['interval_minutes'] ?? null,
            'max_failed_attempts' => $data['max_failed_attempts'] ?? null,
        ]);

        $this->form->fill($this->currentState());

        $providerChanged = $before !== [$settings->provider(), $settings->model(), $settings->apiKey()];
        $this->notifySaved($settings, $data['mode'], $providerChanged);
    }

    /**
     * @return array<string, mixed>
     */
    private function currentState(): array
    {
        $settings = app(NotaOcrSettings::class);

        return [
            'provider' => $settings->provider(),
            'model' => $settings->model(),
            'api_key' => null,
            'claude_effort' => $settings->claudeEffort(),
            'mode' => $settings->mode(),
            'batch_size' => $settings->batchSize(),
            'interval_minutes' => $settings->intervalMinutes(),
            'max_failed_attempts' => $settings->maxFailedAttempts(),
        ];
    }

    /**
     * Cek koneksi hanya bila provider, model, atau key berubah (cek ini tidak memakai token).
     */
    private function notifySaved(NotaOcrSettings $settings, string $mode, bool $providerChanged): void
    {
        if (! $settings->isConfigured()) {
            Notification::make()
                ->title('Tersimpan, API key belum diisi')
                ->body($mode !== NotaOcrSettings::MODE_OFF ? 'Verifikasi nota belum bisa jalan sampai API key diisi.' : null)
                ->warning()
                ->send();

            return;
        }

        if (! $providerChanged) {
            Notification::make()->title('Tersimpan')->success()->send();

            return;
        }

        try {
            app(NotaExtractor::class)->testConnection();
            Notification::make()->title('Tersimpan')->body('Terhubung ke '.$settings->providerLabel().'.')->success()->send();
        } catch (NotaExtractionException $exception) {
            Notification::make()
                ->title('Tersimpan, tapi gagal terhubung')
                ->body(str($exception->getMessage())->limit(200))
                ->danger()
                ->persistent()
                ->send();
        }
    }
}
