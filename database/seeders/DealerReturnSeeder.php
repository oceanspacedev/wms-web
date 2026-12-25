<?php

namespace Database\Seeders;

use App\Models\DealerReturn;
use App\Models\Depo;
use App\Models\ServiceCenter;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class DealerReturnSeeder extends Seeder
{
    private const FLOW = ['pending', 'approved', 'shipped', 'received', 'processing', 'resolved', 'returning', 'completed'];

    public function run(): void
    {
        $samples = [
            'pending' => ['Sinar Ponsel', 'DOA', 'Xiaomi', 'Redmi Note 14', 'Unit tidak menyala sejak pertama dibuka.'],
            'revision' => ['Pelangi Seluler', 'FISIK', 'OPPO', 'Reno13', 'Bodi penyok di dekat tombol volume.'],
            'rejected' => ['Mitra Gadget', 'DAP', 'vivo', 'V40', 'Layar berkedip saat diuji konsumen.'],
            'service' => ['Maju Cell', 'DAP', 'OPPO', 'A60', 'Kamera tidak bisa fokus saat digunakan.'],
            'approved' => ['Cahaya Mobile', 'FISIK', 'Samsung', 'Galaxy A36', 'Kaca kamera retak saat dikeluarkan dari dus.'],
            'awaiting_inspection' => ['Tunas Cell', 'DOA', 'Xiaomi', 'Redmi 14C', 'Unit tidak bisa menyala.'],
            'shipped' => ['Bintang Cell', 'DOA', 'Infinix', 'Note 50', 'Unit berhenti di logo saat pertama dinyalakan.'],
            'received' => ['Sentra Ponsel', 'DAP', 'realme', '13 Pro', 'Mikrofon tidak berfungsi saat menelepon.'],
            'processing' => ['Prima Seluler', 'DOA', 'Xiaomi', 'POCO X7', 'Baterai tidak dapat diisi sejak dus dibuka.'],
            'resolved' => ['Surya Gadget', 'DAP', 'OPPO', 'A5 Pro', 'Layar sentuh tidak merespons saat aktivasi.'],
            'returning' => ['Jaya Mobile', 'DAP', 'Samsung', 'Galaxy A56', 'Suara speaker pecah pada volume rendah.'],
            'completed' => ['Mega Ponsel', 'DOA', 'vivo', 'Y29', 'Unit mati total saat dibuka di toko.'],
        ];

        DB::transaction(function () use ($samples): void {
            $depo = Depo::query()->oldest('id')->first();

            foreach (array_reverse($samples, true) as $status => [$dealer, $category, $brand, $product, $complaint]) {
                $invoice = 'DUMMY-RETUR-'.strtoupper($status);
                $existing = DealerReturn::query()->where('invoice', $invoice)->lockForUpdate()->first();
                if ($existing) {
                    if ($existing->dealer === 'Dummy · '.$dealer) {
                        $this->attachEvidence($existing);
                    }

                    continue;
                }

                if ($status === 'service') {
                    $this->call(ServiceCenterSeeder::class);
                    $center = ServiceCenter::where('name', ServiceCenterSeeder::DEMO_NAME)->firstOrFail();
                }

                $steps = match ($status) {
                    'revision', 'rejected', 'service' => ['pending', $status],
                    'awaiting_inspection' => ['pending', 'approved', $status],
                    default => array_slice(self::FLOW, 0, array_search($status, self::FLOW, true) + 1),
                };
                $created = now()->subHours(count($steps) * 12);
                $destination = in_array('approved', $steps, true) ? $depo : null;
                $resolution = match ($status) {
                    'resolved' => 'refund',
                    'returning' => 'repair',
                    'completed' => 'replacement',
                    default => null,
                };
                $history = [];
                foreach ($steps as $index => $step) {
                    $history[] = [
                        'status' => $step,
                        'at' => $created->copy()->addHours($index * 12)->format('d/m/Y H:i'),
                        'by' => in_array($step, ['pending', 'shipped'], true) ? 'Dummy · '.$dealer : 'Admin Demo',
                        'user_id' => null,
                        'note' => match ($step) {
                            'revision' => 'Mohon unggah ulang foto detail bagian yang penyok.',
                            'service' => 'Bawa nota pembelian dan kartu garansi saat berkunjung.',
                            'rejected' => 'IMEI pada faktur berbeda dari label dus. Ajukan ulang dengan faktur yang sesuai.',
                            'approved' => 'Sertakan dus dan seluruh aksesori saat mengirim unit.',
                            'received' => 'IMEI cocok dan kelengkapan unit sudah diperiksa.',
                            'processing' => 'Teknisi sedang menguji keluhan dealer.',
                            'resolved' => match ($resolution) {
                                'refund' => 'Kerusakan layar terkonfirmasi. Pengembalian dana disetujui.',
                                'repair' => 'Speaker sudah diganti dan lulus uji suara.',
                                'replacement' => 'Unit mati total. Unit pengganti sudah disiapkan.',
                            },
                            'completed' => 'Dealer telah menerima unit pengganti beserta aksesori.',
                            default => null,
                        },
                    ];
                }

                $claim = DealerReturn::factory()->create([
                    'dealer' => 'Dummy · '.$dealer, 'dealer_code' => null,
                    'depo_id' => $destination?->id, 'depo_name' => $destination?->label(),
                    'pic' => 'Rani Demo', 'phone' => '628000', 'invoice' => $invoice,
                    'brand' => $brand, 'product' => $product, 'category' => $category, 'complaint' => $complaint,
                    'purchased_at' => $created->copy()->subDays(7),
                    'sold_at' => $category === 'DAP' ? $created->copy()->subDay() : null,
                    'status' => $status, 'history' => $history, 'resolution' => $resolution,
                    'service_center' => $status === 'service' ? $center->contact() : null,
                    'inbound_carrier' => in_array('shipped', $steps, true) ? 'JNE' : null,
                    'inbound_tracking_number' => in_array('shipped', $steps, true) ? 'IN-'.$invoice : null,
                    'outbound_carrier' => in_array('returning', $steps, true) ? 'J&T' : null,
                    'outbound_tracking_number' => in_array('returning', $steps, true) ? 'OUT-'.$invoice : null,
                    'created_at' => $created, 'updated_at' => now()->subHours(12),
                ]);
                $this->attachEvidence($claim);
            }
        });
    }

    private function attachEvidence(DealerReturn $claim): void
    {
        $disk = Storage::disk('local');
        $evidence = $claim->evidence ?? [];
        $directory = 'dealer-returns/demo/'.$claim->id;

        foreach (array_keys(DealerReturn::PHOTOS + DealerReturn::VIDEOS) as $key) {
            if (isset(DealerReturn::CONDITIONAL[$key]) && ! in_array($claim->category, DealerReturn::CONDITIONAL[$key], true)) {
                continue;
            }

            $filename = $key.(isset(DealerReturn::PHOTOS[$key]) ? '.jpg' : '.mp4');
            $path = $directory.'/'.$filename;
            if (isset($evidence[$key]) && $evidence[$key] !== $path) {
                continue;
            }

            if (! $disk->exists($path) && ! $disk->putFileAs($directory, __DIR__.'/fixtures/dealer-returns/'.$filename, $filename)) {
                throw new RuntimeException("Gagal menyimpan bukti dummy {$filename}.");
            }
            $evidence[$key] = $path;
        }

        if ($evidence !== $claim->evidence) {
            $claim->evidence = $evidence;
            DealerReturn::withoutTimestamps(fn (): bool => $claim->save());
        }
    }
}
