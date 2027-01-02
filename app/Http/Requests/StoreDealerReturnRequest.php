<?php

namespace App\Http\Requests;

use App\Models\AppSetting;
use App\Models\DealerReturn;
use App\Models\DealerReturnCategory;
use App\Support\DealerReturnForm;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreDealerReturnRequest extends FormRequest
{
    /** @var array<string, array{label: string, type: string, mode: string, options?: list<string>}>|null */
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

    public function categoryLabel(): ?string
    {
        if (! $this->has('category')) {
            return null;
        }

        $label = $this->category()->label();

        return ($child = $this->subcategory()) ? $label.' / '.$child->label() : $label;
    }

    public function authorize(): bool
    {
        return ! $this->route('claim') || $this->route('claim')->status === 'revision';
    }

    /** @return array<string, array{label: string, type: string, mode: string, options?: list<string>}> */
    public function formFields(): array
    {
        if ($this->fields !== null) {
            return $this->fields;
        }

        if ($claim = $this->route('claim')) {
            return $this->fields = $claim->submissionFields();
        }

        if (! $this->has('category')) {
            return $this->fields = DealerReturnForm::fields();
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
    private function dealerFormRules(): array
    {
        $fields = $this->formFields();
        $hasDamage = isset($fields['complaint']) && $this->input('category') !== 'FRESH';
        $rules = [
            'reported_dealer_code' => 'nullable|string|max:100',
            'address' => 'nullable|string|max:500',
            'city' => 'nullable|string|max:100',
            'sales_name' => 'nullable|string|max:120',
            'service_location' => 'exclude_unless:serviced,Pernah|required|string|max:255',
            'declaration' => 'accepted',
        ];
        if (isset($fields['product'])) {
            $rules += [
                'color' => 'nullable|string|max:100',
                'memory' => 'nullable|string|max:100',
                'serial_number' => 'nullable|string|max:100',
            ];
        }
        if (isset($fields['imei'])) {
            $rules['imei_2'] = 'nullable|string|digits:15|different:imei';
        }
        if ($this->input('category') !== 'FRESH') {
            $rules['activated_at'] = 'nullable|date_format:Y-m-d|before_or_equal:today';
        }
        if ($hasDamage) {
            $rules['damage_discovered_at'] = 'nullable|date_format:Y-m-d|before_or_equal:today';
            if (in_array('Lainnya', $this->array('damage_types'), true)) {
                $rules['other_damage'] = 'required|string|max:255';
            }
        }
        foreach (DealerReturnForm::SINGLE as $key => $options) {
            $allowed = $fields[$key]['options'] ?? $options;
            $rules[$key] = ['nullable', 'string', Rule::in($allowed)];
        }
        foreach (DealerReturnForm::MULTIPLE as $key => $options) {
            if ($key === 'damage_types' && ! $hasDamage) {
                continue;
            }
            $allowed = $fields[$key]['options'] ?? $options;
            $rules[$key] = ['array', 'list', 'max:'.count($allowed)];
            $rules[$key.'.*'] = ['required', 'string', 'distinct', Rule::in($allowed)];
        }

        if (! $this->has('category')) {
            foreach (DealerReturnForm::defaults() as $key => $default) {
                if (! isset($fields[$key])) {
                    unset($rules[$key], $rules[$key.'.*']);
                } elseif (isset($rules[$key]) && $fields[$key]['mode'] === 'required') {
                    $constraints = is_array($rules[$key]) ? $rules[$key] : explode('|', $rules[$key]);
                    $rules[$key] = ['required', ...array_filter($constraints, fn (mixed $rule): bool => $rule !== 'nullable')];
                }
            }
            if (! isset($fields['serviced'])) {
                unset($rules['service_location']);
            }
            if (! isset($fields['damage_types'])) {
                unset($rules['other_damage']);
            }
        }

        return $rules;
    }

    /** @return array<string, string|list<string>> */
    public function additionalData(): array
    {
        $keys = array_keys(DealerReturnForm::LABELS);
        foreach ($this->formFields() as $key => $field) {
            if (str_starts_with($key, 'extra_') && ! in_array($field['type'], ['photo', 'video'], true)) {
                $keys[] = $key;
            }
        }

        $answers = $this->safe()->only($keys);
        $answers['declaration'] = DealerReturnForm::DECLARATION;

        return array_filter($answers, filled(...));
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
            $rules['dealer'] = 'required|string|max:150';
            $rules += $this->dealerFormRules();
            if ($this->has('category')) {
                if (AppSetting::getValue(DealerReturnForm::SETTING) !== null) {
                    $rules['category'] = ['missing'];

                    return $rules;
                }
                $subcategories = $this->category()?->activeChildren->pluck('code')->all() ?? [];
                $rules['category'] = ['required', 'string', Rule::in(array_keys($this->categories))];
                $rules['subcategory'] = $subcategories ? ['required', 'string', Rule::in($subcategories)] : ['prohibited'];
            } else {
                $rules['subcategory'] = 'prohibited';
            }
        }

        $earliestPurchaseDate = match (true) {
            $claim !== null => null,
            $this->has('category') => $this->category()?->earliestPurchaseDate(),
            default => today()->subDays(DealerReturn::MAX_DAYS)->toDateString(),
        };
        $fields = $this->formFields();
        foreach ($fields as $key => $field) {
            if (isset($rules[$key])) {
                continue;
            }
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
                    'textarea' => ['string', 'max:3000'],
                    'select' => ['string', Rule::in($field['options'])],
                    'multiple' => ['array', 'list', 'max:'.count($field['options'])],
                },
            };
            $required = $field['mode'] === 'required' && ! ($claim && $file);
            $rules[$key] = [$required ? 'required' : 'nullable', ...$constraints];
            if ($field['type'] === 'multiple') {
                $rules[$key.'.*'] = ['required', 'string', 'distinct', Rule::in($field['options'])];
            }
        }

        if (! $claim && ! $this->has('category') && isset($fields['damage'], $fields['issue'])
            && $fields['damage']['mode'] === 'optional' && $fields['issue']['mode'] === 'optional') {
            $rules['damage'][] = 'required_without:issue';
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
        $labels = ['phone' => 'WhatsApp', 'category' => 'kategori', 'subcategory' => 'subkategori'] + DealerReturnForm::LABELS;
        foreach (array_keys(DealerReturnForm::MULTIPLE) as $key) {
            $labels[$key.'.*'] = $labels[$key];
        }

        foreach ($this->formFields() as $key => $field) {
            $labels[$key] = $field['label'];
            if ($field['type'] === 'multiple') {
                $labels[$key.'.*'] = $field['label'];
            }
        }

        return $labels;
    }

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'dealer.required' => 'Nama toko atau dealer wajib diisi.',
            'dealer.max' => 'Nama toko atau dealer maksimal 150 karakter.',
            'imei.digits' => 'IMEI harus 15 digit.',
            'imei_2.digits' => 'IMEI 2 harus 15 digit.',
            'imei_2.different' => 'IMEI 2 harus berbeda dari IMEI 1.',
            'declaration.accepted' => 'Setujui pernyataan dealer sebelum mengirim pengajuan.',
            'damage.required_without' => 'Lampirkan foto atau video kerusakan.',
            'in' => 'Pilihan :attribute tidak sesuai.',
            'distinct' => 'Pilihan :attribute tidak boleh berulang.',
            'array' => 'Pilihan :attribute tidak sesuai.',
            'list' => 'Pilihan :attribute tidak sesuai.',
            'max.string' => ':attribute maksimal :max karakter.',
            'imei.unique' => 'Retur untuk IMEI ini sudah diajukan. Silakan cek status pengajuan sebelumnya.',
            'subcategory.in' => 'Pilih subkategori yang sesuai dengan kategori retur.',
            'subcategory.prohibited' => 'Kategori ini tidak memiliki subkategori aktif.',
            'category.in' => 'Pilih kategori retur yang tersedia.',
            'category.missing' => 'Formulir sudah diperbarui. Muat ulang halaman pengajuan retur.',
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
