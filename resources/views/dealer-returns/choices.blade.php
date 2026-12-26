@use('App\Support\DealerReturnForm')
@php($multiple = isset(DealerReturnForm::MULTIPLE[$name]))
<fieldset class="min-w-0">
    <legend @class(['sr-only' => $heading ?? false, 'mb-2 font-medium text-slate-800'])>
        {{ DealerReturnForm::LABELS[$name] }}
    </legend>
    <div @class(['grid gap-x-4 gap-y-1', 'sm:grid-cols-2' => ! in_array($name, ['unit_status', 'account_checks', 'included_items'], true), 'sm:grid-cols-3' => $name === 'included_items'])>
        @foreach (DealerReturnForm::MULTIPLE[$name] ?? DealerReturnForm::SINGLE[$name] as $option)
            <label class="return-option">
                <input type="{{ $multiple ? 'checkbox' : 'radio' }}" name="{{ $name }}{{ $multiple ? '[]' : '' }}"
                       value="{{ $option }}" @checked(in_array($option, (array) old($name), true))>
                <span>{{ $option }}</span>
            </label>
        @endforeach
    </div>
</fieldset>
