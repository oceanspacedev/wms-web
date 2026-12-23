@if ($hasDropdown())
    {!! $group->toEmbeddedHtml() !!}
@else
    <div class="allocation-decisions flex items-center gap-1">
        @foreach (['approve', 'changeQty', 'reject'] as $name)
            @php
                $action = clone $getFlatActions()[$name];
            @endphp

            @if ($action->isVisible())
                {{ $action->iconButton()->color('gray')->tooltip($action->getLabel())->extraAttributes(['data-decision' => $name]) }}
            @endif
        @endforeach
    </div>
@endif
