<?php

namespace App\Jobs;

use App\Services\StockAllocationService;
use App\Services\StockAllocationWorkbook;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class PrepareStockAllocationWorkbook implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(
        public string $path,
        public ?int $companyId,
        public string $key,
    ) {}

    public function handle(StockAllocationWorkbook $workbook, StockAllocationService $service): void
    {
        if (! Cache::has($this->key.':status')) {
            return;
        }

        Cache::put($this->key.':status', ['processing' => true], 660);
        if (! is_file($this->path)) {
            throw new RuntimeException('File sementara tidak tersedia. Pilih ulang file Excel.');
        }

        $result = $workbook->read($this->path, $this->companyId);
        if ($result['reports'] === []) {
            $result['dos'] = $service->read($this->path);
        }

        if (! Cache::put($this->key, $result, 3600)) {
            throw new RuntimeException('Hasil pembacaan Excel tidak dapat disimpan.');
        }
        Cache::put($this->key.':status', ['ready' => true], 3600);
    }

    public function failed(?Throwable $exception): void
    {
        $message = $exception && $exception::class === RuntimeException::class
            ? $exception->getMessage()
            : 'Gagal membaca Excel. Periksa format file dan coba lagi.';
        Cache::put($this->key.':status', ['error' => $message], 900);
    }
}
