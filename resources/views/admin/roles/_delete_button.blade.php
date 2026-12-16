{{--
    Delete button for $role, or the reason it can't be deleted.
    $class: "btn" for a button, "dropdown-item" inside a menu.
--}}
@php
    $blockedBy = $role->isSystem()
        ? 'Built-in role: cannot be deleted'
        : (($role->users_count ?? $role->users()->count()) > 0 ? 'Has users: cannot be deleted' : null);
@endphp

@if ($blockedBy)
    @if ($class === 'dropdown-item')
        <span class="dropdown-item text-muted disabled"><i class="icon-lock2"></i> {{ $blockedBy }}</span>
    @endif
@else
    <form action="{{ route('admin.roles.destroy', $role) }}" method="POST" style="display:inline-block;"
        onsubmit="return confirm({{ Js::from('Delete the role ' . $role->name . '? This cannot be undone.') }});">
        @csrf
        @method('DELETE')
        @if ($class === 'btn')
            <button class="btn btn-danger"><i class="icon-trash mr-1"></i> Delete</button>
        @else
            <button class="dropdown-item text-danger"><i class="icon-trash"></i> Delete</button>
        @endif
    </form>
@endif
