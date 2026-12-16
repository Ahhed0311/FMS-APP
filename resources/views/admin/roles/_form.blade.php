{{-- Fields shared by the create and edit role forms. $role is set when editing. --}}
@php $role = $role ?? null; @endphp

<div class="form-group">
    <strong>Role Name <span class="text-danger">*</span></strong>
    <input type="text" name="name" class="form-control" maxlength="255"
        placeholder="e.g. Fleet Supervisor" value="{{ old('name', $role?->name) }}" required>
    @error('name')
        <label class="text-danger">{{ $message }}</label>
    @enderror
    @if ($role?->isSystem())
        <small class="text-muted d-block">
            Built-in role: you can rename it, but it cannot be deleted. The app still recognises it by its key
            <code>{{ $role->slug }}</code>.
        </small>
    @endif
</div>

<div class="form-group">
    <strong>Description</strong>
    <textarea name="description" class="form-control" rows="3" maxlength="255"
        placeholder="What this role is for">{{ old('description', $role?->description) }}</textarea>
    @error('description')
        <label class="text-danger">{{ $message }}</label>
    @enderror
</div>
