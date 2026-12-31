<?php

namespace App\Services;

use App\Models\BadanUsaha;
use App\Models\WarehouseMapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use UnexpectedValueException;

class StockAllocationRegions
{
    public function __construct(private CsaExcelParserService $parser) {}

    public function forAllocation(string $code, string $name, ?WarehouseMapping $mapping, bool $directTransfer): ?string
    {
        $region = strtoupper(trim((string) $mapping?->region));
        if ($code === '' || $code === '-' || $mapping?->is_active === false || in_array($region, StockAllocationService::EXCLUDED_REGIONS, true)) {
            return null;
        }

        if (! $directTransfer) {
            return $region !== '' ? $region : null;
        }

        if (str_starts_with($code, '#') || strtoupper(trim((string) $mapping?->target_sheet)) === 'RETUR'
            || preg_match('/\b(RETUR|REFUND|AKTIVA|VIRTUAL|TRANSIT|DEMO UNIT|KLAIM KONSUMEN)\b/i', $code.' '.$name.' '.$mapping?->csa_name)
            || in_array($code, ['RETSYS', 'RF', 'GBARET', 'GRSUP', 'GTRETUR', 'GTRSUP', 'GMRSUP', 'GLDU', 'GVIR', 'GMVIR'], true)) {
            return null;
        }

        return $region !== '' ? $region : 'TANPA REGION';
    }

    /**
     * @param  array<string, array{name: string, companies: array<int, int>}>  $warehouses
     * @return array{rows: array<string, array<string, mixed>>, regions: list<string>, companies: list<string>}
     */
    public function preview(array $warehouses): array
    {
        $companies = BadanUsaha::query()->pluck('kode', 'id');
        $mappings = WarehouseMapping::query()->get();
        $byCode = $mappings->keyBy(fn (WarehouseMapping $mapping): string => strtoupper(trim($mapping->csa_code)));
        $regions = $mappings->pluck('region')->filter()->map(fn (string $region): string => strtoupper(trim($region)))
            ->merge([StockAllocationService::HUB_REGION, ...StockAllocationService::EXCLUDED_REGIONS])
            ->unique()->sort()->values()->all();
        $rows = [];
        $companyCodes = [];
        ksort($warehouses, SORT_NATURAL);

        foreach ($warehouses as $code => $warehouse) {
            $code = (string) $code;
            $mapping = $byCode->get($code);
            if ($mapping?->is_active && filled($mapping->region)) {
                continue;
            }

            $labels = $companies->only($warehouse['companies'])->values()->all();
            $companyCodes = array_merge($companyCodes, $labels);
            $name = $mapping?->csa_name ?: $warehouse['name'];
            $reason = match (true) {
                $mapping && ! $mapping->is_active => 'Nonaktif di Master Gudang',
                $mapping && ! Gate::allows('update', $mapping) => 'Perlu izin ubah Master Gudang',
                ! $mapping && ! Gate::allows('create', WarehouseMapping::class) => 'Perlu izin tambah Master Gudang',
                default => null,
            };
            $rows['w'.bin2hex($code)] = [
                'code' => $code,
                'name' => $name,
                'companies' => $labels,
                'branch' => $mapping?->target_sheet ?? $this->parser->guessTargetSheet($name, $code),
                'new' => $mapping === null,
                'reason' => $reason,
            ];
        }

        return ['rows' => $rows, 'regions' => $regions, 'companies' => array_values(array_unique($companyCodes))];
    }

    /**
     * @param  array<string, array{name: string, companies: array<int, int>}>  $warehouses
     * @param  array<string, string>  $choices
     */
    public function save(array $warehouses, array $choices): void
    {
        $preview = $this->preview($warehouses);
        DB::transaction(function () use ($preview, $choices): void {
            foreach ($choices as $key => $region) {
                $row = $preview['rows'][$key] ?? null;
                if (! $row || $row['reason'] || ! in_array($region, $preview['regions'], true)) {
                    throw new UnexpectedValueException('Pilihan gudang atau region tidak berlaku. Periksa kembali Master Gudang dan hak akses Anda.');
                }
                $mapping = WarehouseMapping::query()->where('csa_code', $row['code'])->lockForUpdate()->first();
                if ($mapping) {
                    Gate::authorize('update', $mapping);
                    if (! $mapping->is_active || filled($mapping->region)) {
                        throw new UnexpectedValueException("Pemetaan {$row['code']} sudah berubah. Periksa kembali Master Gudang.");
                    }
                    $mapping->update(['region' => $region]);
                } else {
                    Gate::authorize('create', WarehouseMapping::class);
                    WarehouseMapping::create([
                        'csa_code' => $row['code'],
                        'csa_name' => $row['name'] ?: null,
                        'target_sheet' => $row['branch'],
                        'region' => $region,
                        'is_active' => true,
                    ]);
                }
            }
        });
    }
}
