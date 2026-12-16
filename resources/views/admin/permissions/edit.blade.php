@extends('layouts.admin')

@section('title', 'Role Permissions')

@section('content')
    <div class="page-header page-header-light">
        <div class="page-header-content header-elements-lg-inline">
            <div class="page-title d-flex">
                <h4><i class="icon-arrow-left52 mr-2"></i> <span class="font-weight-semibold">Permissions: {{ $role->name }}</span></h4>
                <a href="#" class="header-elements-toggle text-body d-lg-none"><i class="icon-more"></i></a>
            </div>
            <div class="header-elements d-none">
                <div class="d-flex justify-content-center">
                    <a href="{{ route('admin.roles.index') }}" class="btn btn-primary">
                        <span>View Roles <i class="icon-list ml-2"></i></span>
                    </a>
                </div>
            </div>
        </div>
    </div>

    <div class="content">
        @include('partials.flash')

        <form id="permissions-form" action="{{ route('admin.role-permissions.update', $role) }}" method="POST">
            @csrf
            @method('PUT')

            {{-- Toolbar: switch role, bulk select, running total. --}}
            <div class="card">
                <div class="card-body d-md-flex align-items-center">
                    <div class="d-flex align-items-center mr-md-4 mb-2 mb-md-0">
                        <strong class="mr-2 text-nowrap">Role</strong>
                        <select id="role-switch" class="custom-select" style="min-width: 220px;">
                            @foreach ($roles as $item)
                                <option value="{{ route('admin.role-permissions.edit', $item) }}" @selected($item->id === $role->id)>
                                    {{ $item->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-2 mb-md-0">
                        <button type="button" class="btn btn-light btn-sm" id="select-all">Select all</button>
                        <button type="button" class="btn btn-light btn-sm" id="clear-all">Clear all</button>
                    </div>
                    <div class="ml-md-auto text-muted">
                        <span id="total-count">0</span> of <span id="total-max">0</span> sub-modules selected
                    </div>
                </div>
            </div>

            @error('permissions')
                <div class="alert alert-danger">{{ $message }}</div>
            @enderror
            @error('permissions.*')
                <div class="alert alert-danger">{{ $message }}</div>
            @enderror

            {{-- One card per module; the header box selects every sub-module in it. --}}
            <div class="row">
                @foreach ($modules as $module)
                    <div class="col-md-6 col-xl-4">
                        <div class="card perm-module" data-module="{{ $module->id }}">
                            <div class="card-header d-flex align-items-center py-2">
                                <div class="custom-control custom-checkbox">
                                    <input type="checkbox" class="custom-control-input module-toggle" id="module-{{ $module->id }}">
                                    <label class="custom-control-label font-weight-semibold" for="module-{{ $module->id }}">
                                        {{ $module->name }}
                                    </label>
                                </div>
                                <span class="badge badge-light ml-auto module-count">0/0</span>
                            </div>
                            <div class="card-body py-2">
                                @foreach ($module->children as $sub)
                                    @php
                                        $pid = $sub->permission->id;
                                        $isLocked = in_array($pid, $locked);
                                    @endphp
                                    <div class="custom-control custom-checkbox my-1">
                                        <input type="checkbox" class="custom-control-input perm-box"
                                            id="perm-{{ $pid }}" name="permissions[]" value="{{ $pid }}"
                                            @checked($isLocked || in_array($pid, old('permissions', $granted)))
                                            @disabled($isLocked)>
                                        <label class="custom-control-label" for="perm-{{ $pid }}">
                                            {{ $sub->name }}
                                            @if ($isLocked)
                                                <i class="icon-lock2 text-muted ml-1" style="font-size: 12px;"
                                                    title="Always on for this role"></i>
                                                <small class="text-muted">always on</small>
                                            @endif
                                        </label>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>

            {{-- Stays in view while scrolling a long list. --}}
            <div class="card perm-savebar">
                <div class="card-body py-2 d-flex align-items-center">
                    <span class="text-muted" id="dirty-note" style="display:none;">
                        <i class="icon-pencil7 mr-1"></i> You have unsaved changes
                    </span>
                    <div class="ml-auto">
                        <a href="{{ route('admin.roles.index') }}" class="btn btn-warning">Cancel</a>
                        <button type="submit" class="btn btn-primary"><i class="icon-check mr-1"></i> Save Permissions</button>
                    </div>
                </div>
            </div>
        </form>
    </div>

    <style>
        .perm-module .card-header { background: #f8f9fa; }
        /* The theme draws the "some selected" dash white on white; give it a fill. */
        .perm-module .custom-control-input:indeterminate ~ .custom-control-label::before {
            border-color: #2196f3;
            background-color: #2196f3;
        }
        .perm-savebar { position: sticky; bottom: 0; z-index: 10; box-shadow: 0 -2px 6px rgba(0, 0, 0, .08); }
    </style>

    <script>
        $(function() {
            const $form = $('#permissions-form');
            const $boxes = $form.find('.perm-box');
            const editable = () => $boxes.filter(':not(:disabled)');
            const initial = $boxes.serialize();
            let submitting = false;

            function refresh() {
                $form.find('.perm-module').each(function() {
                    const $subs = $(this).find('.perm-box');
                    const on = $subs.filter(':checked').length;
                    const $toggle = $(this).find('.module-toggle');

                    $toggle.prop('checked', on === $subs.length);
                    $toggle.prop('indeterminate', on > 0 && on < $subs.length);
                    // A module made only of locked boxes cannot be changed.
                    $toggle.prop('disabled', $subs.filter(':not(:disabled)').length === 0);
                    $(this).find('.module-count').text(on + '/' + $subs.length)
                        .toggleClass('badge-primary', on > 0).toggleClass('badge-light', on === 0);
                });

                $('#total-count').text($boxes.filter(':checked').length);
                $('#total-max').text($boxes.length);
                $('#dirty-note').toggle($boxes.serialize() !== initial);
            }

            $form.on('change', '.module-toggle', function() {
                $(this).closest('.perm-module').find('.perm-box:not(:disabled)').prop('checked', this.checked);
                refresh();
            });
            $form.on('change', '.perm-box', refresh);
            $('#select-all').on('click', () => { editable().prop('checked', true); refresh(); });
            $('#clear-all').on('click', () => { editable().prop('checked', false); refresh(); });

            $('#role-switch').on('change', function() { window.location = this.value; });

            $form.on('submit', () => { submitting = true; });
            window.addEventListener('beforeunload', function(e) {
                if (!submitting && $boxes.serialize() !== initial) {
                    e.preventDefault();
                    e.returnValue = '';
                }
            });

            refresh();
        });
    </script>
@endsection
