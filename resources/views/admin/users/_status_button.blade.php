{{-- Activate / Deactivate button for $user. $class: "btn" for a button, "dropdown-item" inside a menu. --}}
@php
    $active = (bool) $user->is_active;
    $question = ($active ? 'Deactivate ' : 'Activate ') . $user->name . '?'
        . ($active ? ' They will no longer be able to log in.' : '');
@endphp
<form action="{{ route('users.toggle-status', $user) }}" method="POST" style="display:inline-block;"
    onsubmit="return confirm({{ Js::from($question) }});">
    @csrf
    @method('PATCH')
    @if ($class === 'btn')
        <button class="btn {{ $active ? 'btn-danger' : 'btn-success' }}">{{ $active ? 'Deactivate' : 'Activate' }}</button>
    @else
        <button class="dropdown-item {{ $active ? 'text-danger' : 'text-success' }}">
            <i class="{{ $active ? 'icon-blocked' : 'icon-checkmark-circle' }}"></i> {{ $active ? 'Deactivate' : 'Activate' }}
        </button>
    @endif
</form>
