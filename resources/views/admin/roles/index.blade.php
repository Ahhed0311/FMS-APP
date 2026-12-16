@extends('layouts.admin')

@section('title', 'Roles List')

@section('content')
    <div class="page-header page-header-light">
        <div class="page-header-content header-elements-lg-inline">
            <div class="page-title d-flex">
                <h4><i class="icon-arrow-left52 mr-2"></i> <span class="font-weight-semibold">Roles List</span></h4>
                <a href="#" class="header-elements-toggle text-body d-lg-none"><i class="icon-more"></i></a>
            </div>
            <div class="header-elements d-none">
                <div class="d-flex justify-content-center">
                    <a href="{{ route('admin.roles.create') }}" class="btn btn-primary">
                        <span>Add Role <i class="icon-plus3 ml-2"></i></span>
                    </a>
                </div>
            </div>
        </div>
    </div>

    <div class="content">
        @include('partials.flash')

        <div class="card">
            <div class="card-body">
                <table class="table datatable-roles">
                    <thead>
                        <tr>
                            <th>Role</th>
                            <th>Description</th>
                            <th class="text-center">Users</th>
                            <th class="text-center">Permissions</th>
                            <th>Last Updated</th>
                            <th class="text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($roles as $role)
                            <tr>
                                <td>
                                    {{ $role->name }}
                                    @if ($role->isSystem())
                                        <span class="badge badge-light ml-1" title="Built-in role, cannot be deleted">Built-in</span>
                                    @endif
                                </td>
                                <td>{{ $role->description ?: '—' }}</td>
                                <td class="text-center">
                                    {{-- Opens the users list filtered to this role. --}}
                                    <a href="{{ route('users.index', ['role_id' => $role->id, 'status' => 'all']) }}">{{ $role->users_count }}</a>
                                </td>
                                <td class="text-center">{{ $role->permissions_count }}</td>
                                <td data-order="{{ $role->updated_at?->timestamp }}">{{ $role->updated_at?->format('d M Y, h:i A') ?? '—' }}</td>
                                <td class="text-center">
                                    <div class="list-icons">
                                        <div class="dropdown">
                                            <a href="#" class="list-icons-item" data-toggle="dropdown">
                                                <i class="icon-menu9"></i>
                                            </a>
                                            <div class="dropdown-menu dropdown-menu-right">
                                                <a href="{{ route('admin.roles.show', $role) }}" class="dropdown-item">
                                                    <i class="icon-eye"></i> View Details
                                                </a>
                                                <a href="{{ route('admin.roles.edit', $role) }}" class="dropdown-item">
                                                    <i class="icon-pencil7"></i> Edit
                                                </a>
                                                @if (auth()->user()->hasPermission('role_permissions'))
                                                <a href="{{ route('admin.role-permissions.edit', $role) }}" class="dropdown-item">
                                                    <i class="icon-key"></i> Manage Permissions
                                                </a>
                                                @endif
                                                <div class="dropdown-divider"></div>
                                                @include('admin.roles._delete_button', ['class' => 'dropdown-item'])
                                            </div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <script src="{{ asset('assets/js/plugins/tables/datatables/datatables.min.js') }}"></script>
    <script>
        $(document).ready(function() {
            $.extend($.fn.dataTableExt.oStdClasses, { sLengthSelect: 'custom-select' });

            $('.datatable-roles').DataTable({
                autoWidth: false,
                dom: '<"datatable-header"fl><"datatable-scroll-wrap"t><"datatable-footer"ip>',
                order: [[0, 'asc']],
                columnDefs: [{ orderable: false, targets: -1 }],
                language: {
                    search: '<span>Search:</span> _INPUT_',
                    searchPlaceholder: 'Role or description...',
                    lengthMenu: '<span>Show:</span> _MENU_',
                    paginate: { first: 'First', last: 'Last', next: '&rarr;', previous: '&larr;' }
                }
            });
        });
    </script>
@endsection
