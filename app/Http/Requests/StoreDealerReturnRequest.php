<?php

namespace App\Http\Requests;

use App\Models\DealerReturn;
use App\Models\DealerReturnCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreDealerReturnRequest extends FormRequest
{
    /** @var array<string, array{label: string, type: string, mode: string}>|null */
    private ?array $fields = null;

    /** @var array<string, DealerReturnCategory>|null */
    private ?array $categories = null;

    private function category(): ?DealerReturnCategory
    {
        $code = $this->input('category');
        $this->categories ??= is_string($code) ? DealerReturnCategory::activeRoots($code) : [];

        return is_string($code) ? ($this->categories[$code] ?? null) : null;
    }

    private function subcategory(): ?DealerReturnCategory
    {
        return $this->category()?->activeChildren->firstWhere('code', '===', $this->input('subcategory'));
    }

    public function categoryLabel(): string
    {
        $label = $this->category()->label();

        return ($child = $this->subcategory()) ? $label.' / '.$child->label() : $label;
    }

    public function authorize(): bool
    {
        return ! $this->route('claim') || $this->route('claim')->status === 'revision';
    }

    /** @return array<string, array{label: string, type: string, mode: string}> */
    public function formFields(): array
    {
        if ($this->fields !== null) {
            return $this->fields;
        }

        if ($claim = $this->route('claim')) {
            return $this->fields = $claim->submissionFields();
        }

        $category = $this->category();
        if (! $category) {
            $defaults = (new DealerReturnCategory(['code' => '']))->formFields();

            return $this->fields = array_intersect_key($defaults, $this->allFiles());
        }

        $selected = $category->activeChildren->isEmpty() ? $category : $this->subcategory();

        return $this->fields = $selected?->formFields() ?? [];
    }

    /** @return list<string> */
    public function evidenceKeys(): array
    {
        return array_keys(array_filter($this->formFields(), fn (array $field): bool => in_array($field['type'], ['photo', 'video'], true)));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $claim = $this->route('claim');
        $rules = [
            'pic' => 'required|string|max:120',
            'phone' => ['required', 'string', 'regex:/^(?:\+62|62|0)8[0-9]{7,12}$/'],
        ];
        if (! $claim) {
            $subcategories = $this->category()?->activeChildren->pluck('code')->all() ?? [];
            $rules += [
                'dealer' => 'required|string|max:150',
                'category' => ['required', 'string', Rule::in(array_keys($this->categories))],
                'subcategory' => $subcategories ? ['required', 'string', Rule::in($subcategories)] : ['prohibited'],
            ];
        }

        $earliestPurchaseDate = $claim ? null : $this->category()?->earliestPurchaseDate();
        $fields = $this->formFields();
        foreach ($fields as $key => $field) {
            $file = in_array($field['type'], ['photo', 'video'], true);
            if ($claim && ! $file && $key !== 'complaint') {
                continue;
            }

            $constraints = match ($key) {
                'invoice', 'brand' => ['string', 'max:100'],
                'product' => ['string', 'max:150'],
                'complaint' => ['string', 'max:3000'],
                'imei' => ['string', 'digits:15', Rule::unique('dealer_returns', 'active_imei')],
                'purchased_at' => [
                    'date_format:Y-m-d',
                    'before_or_equal:today',
                    ...($earliestPurchaseDate ? ['after_or_equal:'.$earliestPurchaseDate] : []),
                ],
                'sold_at' => ['date_format:Y-m-d', 'before_or_equal:today', Rule::when(isset($fields['purchased_at']) && $this->filled('purchased_at'), 'after_or_equal:purchased_at')],
                default => match ($field['type']) {
                    'photo' => ['file', 'mimetypes:image/jpeg,image/png', 'max:5120'],
                    'video' => ['file', 'mimetypes:video/mp4,video/quicktime', 'max:102400'],
                    'date' => ['date_format:Y-m-d'],
                    'text' => ['string', 'max:255'],
                },
            };
            $required = $field['mode'] === 'required' && ! ($claim && $file);
            $rules[$key] = [$required ? 'required' : 'nullable', ...$constraints];
        }

        return $rules;
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $bytes = 0;
            foreach ($this->evidenceKeys() as $key) {
                $bytes += $this->file($key)?->getSize() ?? 0;
            }
            if ($bytes > 99 * 1024 * 1024) {
                $validator->errors()->add('evidence', 'Total berkas maksimal 99 MB.');
            }
        }];
    }

    public function attributes(): array
    {
        return ['phone' => 'WhatsApp', 'category' => 'kategori', 'subcategory' => 'subkategori'] + array_map(fn (array $field): string => $field['label'], $this->formFields());
    }

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'dealer.required' => 'Nama toko atau dealer wajib diisi.',
            'dealer.max' => 'Nama toko atau dealer maksimal 150 karakter.',
            'imei.digits' => 'IMEI harus 15 digit.',
            'imei.unique' => 'Retur untuk IMEI ini sudah diajukan. Silakan cek status pengajuan sebelumnya.',
            'subcategory.in' => 'Pilih subkategori yang sesuai dengan kategori retur.',
            'subcategory.prohibited' => 'Kategori ini tidak memiliki subkategori aktif.',
            'category.in' => 'Pilih kategori retur yang tersedia.',
            'date_format' => 'Format tanggal :attribute tidak sesuai.',
            'phone.regex' => 'Gunakan nomor WhatsApp Indonesia tanpa spasi.',
            'purchased_at.after_or_equal' => 'Pembelian sudah melewati batas '.DealerReturn::MAX_DAYS.' hari.',
            'before_or_equal' => ':attribute tidak boleh melebihi hari ini.',
            'sold_at.after_or_equal' => 'Tanggal penjualan tidak boleh sebelum pembelian.',
            'mimetypes' => 'Format berkas :attribute tidak sesuai.',
            'max.file' => 'Ukuran :attribute melebihi batas.',
        ];
    }
}
