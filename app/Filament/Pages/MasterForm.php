<?php

namespace App\Filament\Pages;

use App\Models\AppSetting;
use App\Models\DealerReturnCategory;
use App\Support\DealerReturnForm;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/** @property-read Schema $form */
class MasterForm extends Page
{
    protected string $view = 'filament.pages.master-form';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = 'Retur';

    protected static ?string $title = 'Master Form';

    protected static ?int $navigationSort = 5;

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('ViewAny:DealerReturnCategory') && auth()->user()->can('Update:DealerReturnCategory');
    }

    public function mount(): void
    {
        $this->form->fill(DealerReturnForm::settings());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('openForm')->label('Lihat formulir aktif')->url(route('returns.create'))->openUrlInNewTab()->color('gray'),
            Action::make('publish')->label('Simpan perubahan')->action('save'),
        ];
    }

    public function form(Schema $schema): Schema
    {
        $groups = [];
        $defaults = DealerReturnForm::defaults();
        foreach (DealerReturnForm::GROUP_SLUGS as $slug => $title) {
            $keys = DealerReturnForm::GROUPS[$title];
            $inputs = [];
            foreach ($keys as $key) {
                $fixed = in_array($key, DealerReturnForm::FIXED, true);
                $hasChoices = in_array($defaults[$key]['type'], ['select', 'multiple'], true);

                $inputs[] = TextInput::make("fields.{$key}.label")
                    ->label($defaults[$key]['label'])->required()->maxLength(80)->columnSpan(2);

                $modeSelect = Select::make("fields.{$key}.mode")->label('Pengisian')
                    ->options(DealerReturnCategory::MODES)->required()->disabled($fixed);

                if (! $fixed) {
                    $modeSelect->live()->suffixAction(
                        Action::make("toggle_{$key}")
                            ->icon(fn (Get $get): Heroicon => $get("fields.{$key}.mode") === 'hidden'
                                ? Heroicon::OutlinedArrowUturnLeft
                                : Heroicon::OutlinedTrash)
                            ->color(fn (Get $get): string => $get("fields.{$key}.mode") === 'hidden' ? 'success' : 'danger')
                            ->tooltip(fn (Get $get): string => $get("fields.{$key}.mode") === 'hidden'
                                ? 'Tampilkan kembali di formulir'
                                : 'Hapus dari formulir')
                            ->action(fn (Get $get, Set $set) => $set(
                                "fields.{$key}.mode",
                                $get("fields.{$key}.mode") === 'hidden' ? 'optional' : 'hidden',
                            )),
                    );
                }

                $inputs[] = $modeSelect;

                if ($hasChoices) {
                    $inputs[] = Textarea::make("fields.{$key}.options")
                        ->label('Pilihan '.$defaults[$key]['label'])
                        ->helperText('Satu pilihan per baris. Tambah, ubah, atau hapus baris sesuai kebutuhan.')
                        ->visible(fn (Get $get): bool => $get("fields.{$key}.mode") !== 'hidden')
                        ->required()
                        ->maxLength(1000)
                        ->rows(3)
                        ->columnSpanFull();
                }
            }

            $isAttachments = $slug === 'attachments';
            $inputs[] = $this->extraRepeater(
                "group_extras.{$slug}",
                $isAttachments ? 'Lampiran tambahan' : 'Kolom tambahan '.$title,
                $isAttachments ? 'Tambah lampiran' : 'Tambah kolom',
                $isAttachments ? DealerReturnForm::FILE_EXTRA_TYPES : DealerReturnForm::TEXT_EXTRA_TYPES,
                $isAttachments ? 'photo' : 'text',
            )->columnSpanFull();

            $groups[] = Section::make($title)->columns(['sm' => 3])->schema($inputs)->collapsed()
                ->description($isAttachments
                    ? 'Atur lampiran bawaan atau tambah/hapus lampiran baru. Jika foto dan video kerusakan sama-sama opsional, dealer tetap harus memilih salah satu.'
                    : 'Ubah label, atur pengisian, hapus kolom opsional, atau tambah kolom baru di bagian ini. Kolom utama tetap wajib.');
        }

        return $schema->statePath('data')->components([
            Section::make('Formulir pengajuan retur')
                ->description('Perubahan berlaku untuk pengajuan baru. Format cetak Word dan PDF tetap mengikuti formulir resmi.')
                ->schema([
                    TextInput::make('title')->label('Judul formulir')->required()->maxLength(120),
                    Textarea::make('description')->label('Petunjuk untuk dealer')->rows(2)->required()->maxLength(500),
                ]),
            ...$groups,
            Section::make('Pertanyaan tambahan')
                ->description('Geser untuk mengubah urutan. Foto dan video muncul di bagian Lampiran. Jawaban tersimpan di detail pengajuan.')
                ->collapsed()
                ->schema([
                    $this->extraRepeater('extras', null, 'Tambah pertanyaan', DealerReturnForm::EXTRA_TYPES, 'text')
                        ->hiddenLabel()
                        ->maxItems(15),
                ]),
        ]);
    }

    /**
     * @param  array<string, string>  $types
     */
    private function extraRepeater(string $name, ?string $label, string $addLabel, array $types, string $defaultType): Repeater
    {
        $repeater = Repeater::make($name)
            ->defaultItems(0)
            ->maxItems(10)
            ->addActionLabel($addLabel)
            ->collapsible()
            ->columns(['sm' => 2])
            ->itemLabel(fn (array $state): string => $state['label'] ?? 'Kolom baru')
            ->schema([
                TextInput::make('label')->label('Nama kolom / pertanyaan')->required()->maxLength(80)->live(onBlur: true)->columnSpanFull(),
                Select::make('type')->label('Jenis jawaban')->options($types)->default($defaultType)->live()->required(),
                Select::make('mode')->label('Pengisian')->options(DealerReturnCategory::MODES)->default('optional')->required(),
                Textarea::make('options')->label('Pilihan jawaban')->helperText('Tulis satu pilihan per baris, minimal dua pilihan berbeda.')
                    ->visible(fn (Get $get): bool => in_array($get('type'), ['select', 'multiple'], true))
                    ->required()->maxLength(500)->rows(4)->columnSpanFull(),
            ]);

        if ($label !== null) {
            $repeater->label($label);
        }

        return $repeater;
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        $data = $this->form->getState();
        $fields = [];
        foreach (DealerReturnForm::defaults() as $key => $default) {
            $mode = in_array($key, DealerReturnForm::FIXED, true) ? 'required' : ($data['fields'][$key]['mode'] ?? $default['mode']);
            $field = [
                'label' => trim((string) ($data['fields'][$key]['label'] ?? $default['label'])),
                'mode' => $mode,
            ];

            if (in_array($default['type'], ['select', 'multiple'], true)) {
                $rawOptions = (string) ($data['fields'][$key]['options'] ?? $default['options'] ?? '');
                $options = DealerReturnForm::options($rawOptions);
                if ($mode !== 'hidden' && (count($options) < 2 || count(array_unique($options)) !== count($options))) {
                    throw ValidationException::withMessages(["data.fields.{$key}.options" => 'Setiap pilihan harus berbeda. Masukkan minimal dua pilihan untuk '.$field['label'].'.']);
                }
                $field['options'] = $options !== [] ? implode("\n", $options) : ($default['options'] ?? '');
            }

            $fields[$key] = $field;
        }

        $normalizeExtras = function (array $items, string $errorKey): array {
            $normalized = [];
            foreach ($items as $item) {
                $question = Arr::only($item, ['label', 'mode', 'type']);
                $question['label'] = trim((string) $question['label']);
                if (in_array($question['type'], ['select', 'multiple'], true)) {
                    $options = DealerReturnForm::options((string) ($item['options'] ?? ''));
                    if (count($options) < 2 || count(array_unique($options)) !== count($options)) {
                        throw ValidationException::withMessages([$errorKey => 'Setiap pilihan harus berbeda. Masukkan minimal dua pilihan untuk '.$question['label'].'.']);
                    }
                    $question['options'] = implode("\n", $options);
                }
                $normalized[] = $question;
            }

            return $normalized;
        };

        $groupExtras = [];
        $allExtras = [];
        foreach (array_keys(DealerReturnForm::GROUP_SLUGS) as $slug) {
            $groupExtras[$slug] = $normalizeExtras($data['group_extras'][$slug] ?? [], "data.group_extras.{$slug}");
            $allExtras = [...$allExtras, ...$groupExtras[$slug]];
        }

        $extras = $normalizeExtras($data['extras'] ?? [], 'data.extras');
        $allExtras = [...$allExtras, ...$extras];

        $visibleBuiltIn = array_filter($fields, fn (array $field): bool => $field['mode'] !== 'hidden');
        $labels = array_map('mb_strtolower', array_column([...$visibleBuiltIn, ...$allExtras], 'label'));
        if (count($labels) !== count(array_unique($labels))) {
            throw ValidationException::withMessages(['data.extras' => 'Gunakan nama yang berbeda untuk setiap pertanyaan dan kolom.']);
        }

        AppSetting::setValue(DealerReturnForm::SETTING, json_encode([
            'title' => $data['title'],
            'description' => $data['description'],
            'fields' => $fields,
            'group_extras' => $groupExtras,
            'extras' => $extras,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $this->form->fill(DealerReturnForm::settings());
        Notification::make()->success()->title('Formulir dealer diperbarui')->send();
    }
}
