<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\PurchaseOrderResource;
use App\Http\Resources\Api\V1\TrackingOrderResource;
use App\Models\Correction;
use App\Models\PurchaseOrder;
use App\Models\TrackingOrder;
use App\Services\Corrections\CorrectionRefused;
use App\Services\Corrections\CorrectionService;
use App\Support\CorrectionField;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

#[Group('Perbaikan', 'Pencatat memperbaiki SJ atau penerimaan PO-nya sendiri; kolom penting menunggu jalur persetujuan.', 5)]
class CorrectionApiController extends Controller
{
    /**
     * Pesan validasi untuk orang di lapangan.
     *
     * @var array<string, string>
     */
    private const MESSAGES = [
        'required' => ':attribute tidak boleh dikosongkan.',
        'required_with' => ':attribute wajib dikirim bersama PO yang dipilih.',
        'uuid' => ':attribute harus berupa UUID.',
        'string' => ':attribute harus berupa teks.',
        'numeric' => ':attribute harus berupa angka.',
        'integer' => ':attribute harus berupa bilangan bulat.',
        'min' => ':attribute minimal :min.',
        'max' => ':attribute terlalu panjang atau terlalu besar (maksimal :max).',
        'date' => ':attribute harus berupa tanggal.',
        'in' => ':attribute tidak dikenal.',
        'exists' => ':attribute tidak dikenal atau sudah tidak aktif.',
        'image' => ':attribute harus berupa gambar.',
        'mimes' => ':attribute harus berformat :values.',
    ];

    #[Endpoint(
        title: 'Perbaiki surat jalan',
        description: 'Multipart. request_id (uuid) wajib: dikirim ulang dijawab dengan hasil pertama. reason wajib (5 sampai 500 huruf). Kolom yang dikirim = nilai yang diinginkan, kosong = dikosongkan, tidak dikirim = tetap: no_sj, badan_usaha_id, nama_dealer, alamat_dealer, jumlah_value_nota, tanggal_nota, tanggal_pengiriman, nama_penerima, notes, foto_nota_sj, foto_penerima. 200 dengan `data` TrackingOrderResource beserta `correction`; 409 bila masih ada yang menunggu persetujuan; 422 `record` bila belum ada yang diubah.',
    )]
    public function storeForTrackingOrder(Request $request, TrackingOrder $trackingOrder, CorrectionService $service): JsonResponse
    {
        return $this->store($request, $trackingOrder, $service);
    }

    #[Endpoint(
        title: 'Perbaiki penerimaan purchase order',
        description: 'Multipart, aturan sama dengan perbaikan surat jalan. Kolom: no_do, nama_supplier, tanggal_do, tanggal_datang, qty_unit, qty_koli, status_penerimaan, keterangan_barang, catatan_gudang, nama_kurir_ekspedisi, no_resi, nama_gudang, alamat_gudang, no_po (bila belum memilih PO SCM Arsip), foto_do, foto_resi, foto_penerimaan. arsip_program_id bersama no_po mengganti PO SCM Arsip; arsip_program_id kosong melepasnya dan nomor PO yang diketik tetap. Keduanya ditolak bila penerimaan punya beberapa PO.',
    )]
    public function storeForPurchaseOrder(Request $request, PurchaseOrder $purchaseOrder, CorrectionService $service): JsonResponse
    {
        return $this->store($request, $purchaseOrder, $service);
    }

    #[Endpoint(
        title: 'Batalkan perbaikan',
        description: 'Pengaju membatalkan perbaikannya yang masih menunggu persetujuan. 200 dengan datanya beserta `correction`; 404 bila bukan perbaikannya; 409 bila sudah diputuskan.',
    )]
    public function cancel(Request $request, Correction $correction, CorrectionService $service): JsonResponse
    {
        try {
            $correction = $service->cancel($correction, $request->user());
        } catch (CorrectionRefused $refused) {
            return $this->refused($refused);
        }

        $record = $correction->correctable;
        abort_if($record === null, 404);

        return $this->answer($record, 'Perbaikan dibatalkan.', $request);
    }

    private function store(Request $request, TrackingOrder|PurchaseOrder $record, CorrectionService $service): JsonResponse
    {
        abort_unless($record->isVisibleTo($request->user()), 404);

        $fields = array_filter($record::correctionFields(), fn (CorrectionField $field): bool => ! $field->panelOnly && $field->type !== CorrectionField::ARSIP_PO);
        $rules = array_map(fn (CorrectionField $field): array => $field->validationRules(), $fields);
        $rules['request_id'] = ['required', 'uuid'];

        if ($record instanceof PurchaseOrder) {
            $rules['arsip_program_id'] = ['sometimes', 'nullable', 'string', 'max:100'];
            $rules['no_po'] = ['required_with:arsip_program_id', 'nullable', 'string', 'max:100'];
        }

        $request->validate($rules, self::MESSAGES, [
            ...array_map(fn (CorrectionField $field): string => $field->label, $fields),
            'arsip_program_id' => 'PO SCM Arsip',
        ]);

        $wanted = [];

        foreach (array_keys($fields) as $name) {
            if ($request->hasFile($name)) {
                $wanted[$name] = $request->file($name);
            } elseif ($request->exists($name)) {
                $wanted[$name] = $request->input($name);
            }
        }

        if ($record instanceof PurchaseOrder) {
            $wanted = $this->withArsipChoice($request, $record, $wanted);
        }

        try {
            $correction = $service->submit($record, $request->user(), Correction::CHANNEL_APP, $request->input('reason'), $wanted, $request->input('request_id'));
        } catch (CorrectionRefused $refused) {
            return $this->refused($refused);
        }

        return $this->answer($record, $correction->status === Correction::STATUS_APPLIED ? 'Perbaikan tersimpan.' : 'Perbaikan dikirim. Menunggu persetujuan.', $request);
    }

    /**
     * PO SCM Arsip dipilih dengan arsip_program_id dan nomornya. arsip_program_id kosong melepas PO yang dipilih
     * dan nomor PO yang diketik tetap. Nomor PO penerimaan yang sudah punya PO SCM Arsip mengikuti pilihan itu,
     * jadi tidak bisa diganti sendiri.
     *
     * @param  array<string, mixed>  $wanted
     * @return array<string, mixed>
     */
    private function withArsipChoice(Request $request, PurchaseOrder $order, array $wanted): array
    {
        $linkCount = $order->arsipLinks()->count();

        if ($request->exists('arsip_program_id')) {
            if ($linkCount > 1) {
                throw ValidationException::withMessages(['arsip_program_id' => 'Penerimaan ini punya beberapa PO. Ganti PO-nya lewat panel WMS.']);
            }

            if ($request->filled('arsip_program_id')) {
                unset($wanted['no_po']);
                $wanted['arsip_program_id'] = [['program_id' => (string) $request->input('arsip_program_id'), 'no_po' => $request->input('no_po')]];
            } else {
                $wanted['arsip_program_id'] = [];
            }
        } elseif (array_key_exists('no_po', $wanted) && $linkCount > 0) {
            throw ValidationException::withMessages(['no_po' => 'Nomor PO mengikuti PO yang dipilih di SCM Arsip. Kirim arsip_program_id untuk menggantinya.']);
        }

        return $wanted;
    }

    private function answer(TrackingOrder|PurchaseOrder $record, string $message, Request $request): JsonResponse
    {
        $record->refresh();

        $resource = $record instanceof TrackingOrder
            ? new TrackingOrderResource($record->load(['depo', 'badanUsaha']))
            : new PurchaseOrderResource($record);

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $resource->withCorrection($request->user()),
        ]);
    }

    /**
     * 422 per kolom seperti validasi lain, 409 dan 403 dengan pesan saja, 404 bila datanya tidak terlihat.
     */
    private function refused(CorrectionRefused $refused): JsonResponse
    {
        abort_if($refused->status === 404, 404);

        if ($refused->status === 422) {
            throw ValidationException::withMessages([$refused->field ?? 'record' => $refused->getMessage()]);
        }

        return response()->json(['message' => $refused->getMessage()], $refused->status);
    }
}
