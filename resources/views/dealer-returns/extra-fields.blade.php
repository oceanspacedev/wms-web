@php($inGrid = (bool) ($inGrid ?? false))
@foreach ($items as $key => $question)
    @if (isset($question['options']))
        <div @class(['sm:col-span-2' => $inGrid])>
            @include('dealer-returns.choices', ['name' => $key])
        </div>
    @else
        <label @class(['font-medium wrap-anywhere', 'sm:col-span-2' => $inGrid && $question['type'] === 'textarea'])>
            {{ $question['label'] }} @if ($required($key))<span class="text-red-600">*</span>@endif
            @if ($question['type'] === 'textarea')
                <textarea name="{{ $key }}" @required($required($key)) rows="3" maxlength="3000">{{ $oldValue($key) }}</textarea>
            @else
                <input name="{{ $key }}" type="{{ $question['type'] === 'date' ? 'date' : 'text' }}" @required($required($key)) maxlength="255" value="{{ $oldValue($key) }}">
            @endif
        </label>
    @endif
@endforeach
