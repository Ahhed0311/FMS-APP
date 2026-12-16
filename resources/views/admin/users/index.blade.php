@extends('layouts.admin')

@section('title', 'Users List')

@section('content')
    <div class="page-header page-header-light">
        <div class="page-header-content header-elements-lg-inline">
            <div class="page-title d-flex">
                <h4><i class="icon-arrow-left52 mr-2"></i> <span class="font-weight-semibold">Users List</span></h4>
                <a href="#" class="header-elements-toggle text-body d-lg-none"><i class="icon-more"></i></a>
            </div>
            <div class="header-elements d-none">
                <div class="d-flex justify-content-center">
                    <a href="{{ route('users.create') }}" class="btn btn-primary">
                        <span>Add User <i class="icon-plus3 ml-2"></i></span>
                    </a>
                </div>
            </div>
        </div>
    </div>

    <div class="content">
        @include('partials.flash')

        {{-- Filters: a plain GET form, so a filtered list can be bookmarked. --}}
        <div class="card">
            <div class="card-body">
                <form method="GET" action="{{ route('users.index') }}" class="row align-items-end">
                    <div class="col-md-3">
                        <div class="form-group mb-md-0">
                            <strong>Role</strong>
                            <select name="role_id" class="custom-select" onchange="this.form.submit()">
                                <option value="">All roles</option>
                                @foreach ($roles as $role)
                                    <option value="{{ $role->id }}" @selected($roleId == $role->id)>{{ $role->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group mb-md-0">
                            <strong>Status</strong>
                            <select name="status" class="custom-select" onchange="this.form.submit()">
                                <option value="active" @selected($status === 'active')>Active</option>
                                <option value="inactive" @selected($status === 'inactive')>Inactive</option>
                                <option value="all" @selected($status === 'all')>All</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-3">
                        @if ($roleId || $status !== 'active')
                            <a href="{{ route('users.index') }}" class="btn btn-light">Clear filters</a>
                        @endif
                    </div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <table class="table datatable-users">
                    <thead>
                        <tr>
                            <th>Serial No</th>
                            <th>Full Name</th>
                            <th>Email</th>
                            <th>Phone</th>
                            <th>Role</th>
                            <th>Designation</th>
                            <th>Status</th>
                            <th class="text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($users as $user)
                            @php $isSelf = $user->is(auth()->user()); @endphp
                            <tr>
                                <td>{{ $user->serial_no }}</td>
                                <td>
                                    {{ $user->name }}
                                    @if ($isSelf)
                                        <span class="badge badge-info ml-1">You</span>
                                    @endif
                                </td>
                                <td>{{ $user->email }}</td>
                                <td>{{ $user->phone }}</td>
                                <td>
                                    {{ $user->role?->name ?? '—' }}
                                    @if ($user->isStationMaster())
                                        <div class="text-muted small">
                                            {{ $user->stations->pluck('area')->join(', ') ?: 'No station assigned' }}
                                        </div>
                                    @endif
                                </td>
                                <td>{{ $user->designation?->designation ?? '—' }}</td>
                                <td>
                                    @if ($user->is_active)
                                        <span class="badge badge-success">Active</span>
                                    @else
                                        <span class="badge badge-secondary">Inactive</span>
                                    @endif
                                </td>
                                <td class="text-center">
                                    <div class="list-icons">
                                        <div class="dropdown">
                                            <a href="#" class="list-icons-item" data-toggle="dropdown">
                                                <i class="icon-menu9"></i>
                                            </a>
                                            <div class="dropdown-menu dropdown-menu-right">
                                                <a href="{{ route('users.show', $user) }}" class="dropdown-item">
                                                    <i class="icon-eye"></i> View Details
                                                </a>
                                                <a href="{{ route('users.edit', $user) }}" class="dropdown-item">
                                                    <i class="icon-pencil7"></i> Edit
                                                </a>
                                                @unless ($isSelf)
                                                    @include('admin.users._status_button', ['class' => 'dropdown-item'])
                                                @endunless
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
            // Same look as the other list pages.
            $.extend($.fn.dataTableExt.oStdClasses, { sLengthSelect: 'custom-select' });

            // Built-in search box covers name, email, phone, role and designation.
            $('.datatable-users').DataTable({
                autoWidth: false,
                dom: '<"datatable-header"fl><"datatable-scroll-wrap"t><"datatable-footer"ip>',
                order: [[1, 'asc']],
                columnDefs: [{ orderable: false, targets: -1 }],
                language: {
                    search: '<span>Search:</span> _INPUT_',
                    searchPlaceholder: 'Name, email, phone...',
                    lengthMenu: '<span>Show:</span> _MENU_',
                    paginate: { first: 'First', last: 'Last', next: '&rarr;', previous: '&larr;' }
                }
            });
        });
    </script>
@endsection
