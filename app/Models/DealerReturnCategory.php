<?php

namespace App\Models;

use Database\Factories\DealerReturnCategoryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DealerReturnCategory extends Model
{
    /** @use HasFactory<DealerReturnCategoryFactory> */
    use HasFactory;

    public const MODES = ['required' => 'Wajib', 'optional' => 'Opsional', 'hidden' => 'Sembunyikan'];

    public const TYPES = ['text' => 'Teks', 'date' => 'Tanggal', 'photo' => 'Foto', 'video' => 'Video'];

    public const UNIT_FIELDS = [
        'invoice' => 'Nomor faktur',
        'purchased_at' => 'Tanggal pembelian',
        'brand' => 'Merek',
        'product' => 'Tipe, warna, dan kapasitas',
        'imei' => 'IMEI utama',
        'sold_at' => 'Tanggal penjualan ke konsumen',
        'complaint' => 'Kronologi kendala',
    ];

    protected $fillable = ['code', 'name', 'description', 'is_active', 'allows_service', 'parent_id', 'modes', 'extras'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'allows_service' => 'boolean', 'modes' => 'array', 'extras' => 'array'];
    }

    /** @return array<string, string> */
    public static function defaultModes(string $code): array
    {
        $modes = array_fill_keys(array_keys(self::UNIT_FIELDS + DealerReturn::PHOTOS + DealerReturn::VIDEOS), 'required');
        if ($code === 'FRESH') {
            $required = ['invoice', 'purchased_at', 'brand', 'product', 'imei', 'receipt', 'label'];

            return array_fill_keys($required, 'required') + array_fill_keys(array_keys($modes), 'hidden');
        }

        $modes['sold_at'] = $code === 'DAP' ? 'required' : 'hidden';
        foreach (DealerReturn::CONDITIONAL as $key => $categories) {
            if (! in_array($code, $categories, true)) {
                $modes[$key] = 'optional';
            }
        }

        return $modes;
    }

    /** @return array<string, array{label: string, type: string, mode: string}> */
    public function formFields(): array
    {
        $fields = [];
        $modes = ($this->modes ?? []) + self::defaultModes($this->code);
        foreach (self::UNIT_FIELDS + DealerReturn::PHOTOS + DealerReturn::VIDEOS as $key => $label) {
            $type = match (true) {
                isset(DealerReturn::PHOTOS[$key]) => 'photo',
                isset(DealerReturn::VIDEOS[$key]) => 'video',
                in_array($key, ['purchased_at', 'sold_at'], true) => 'date',
                default => 'text',
            };
            $fields[$key] = ['label' => $label, 'type' => $type, 'mode' => $modes[$key]];
        }

        foreach ($this->extras ?? [] as $extra) {
            $key = 'extra_'.substr(hash('sha256', $this->code.'|'.$extra['type'].'|'.$extra['label']), 0, 16);
            $fields[$key] = $extra;
        }

        return array_filter($fields, fn (array $field): bool => $field['mode'] !== 'hidden');
    }

    public function earliestPurchaseDate(): ?string
    {
        return $this->code === 'FRESH' ? null : today()->subDays(DealerReturn::MAX_DAYS)->toDateString();
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('id');
    }

    public function activeChildren(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->where('is_active', true)->orderBy('id');
    }

    public function dealerReturnsCount(): int
    {
        return DealerReturn::query()
            ->where(fn (Builder $query): Builder => $query
                ->where('category', $this->code)
                ->orWhere('subcategory', $this->code))
            ->count();
    }

    public function label(): string
    {
        return $this->code.' · '.$this->name;
    }

    /** @return array<string, self> */
    public static function activeRoots(?string $code = null): array
    {
        return static::query()->whereNull('parent_id')->where('is_active', true)
            ->when($code !== null, fn (Builder $query): Builder => $query->where('code', $code))
            ->with('activeChildren')->orderBy('id')->get()->keyBy('code')->all();
    }
}
