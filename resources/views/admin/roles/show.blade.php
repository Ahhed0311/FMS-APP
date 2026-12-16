@extends('layouts.admin')

@section('title', 'Role Detail')

@section('content')
    <div class="page-header page-header-light">
        <div class="page-header-content header-elements-lg-inline">
            <div class="page-title d-flex">
                <h4><i class="icon-arrow-left52 mr-2"></i> <span class="font-weight-semibold">Role: {{ $role->name }}</span></h4>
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

        <div class="card">
            <div class="card-body">
                <div class="row">
                    <div class="col-md-3">
                        <strong>Role Name</strong>
                        <p>
                            {{ $role->name }}
                            @if ($role->isSystem())
                                <span class="badge badge-light ml-1">Built-in</span>
                            @endif
                        </p>
                    </div>
                    <div class="col-md-6">
                        <strong>Description</strong>
                        <p>{{ $role->description ?: 'No description provided.' }}</p>
                    </div>
                    <div class="col-md-3">
                        <strong>Users</strong>
                        <p>
                            <a href="{{ route('users.index', ['role_id' => $role->id, 'status' => 'all']) }}">
                                {{ $role->users_count }} {{ Str::plural('user', $role->users_count) }}
                            </a>
                        </p>
                    </div>
                </div>

                <div class="text-right">
                    <a href="{{ route('admin.roles.index') }}" class="btn btn-secondary">Back</a>
                    <a href="{{ route('admin.roles.edit', $role) }}" class="btn btn-warning"><i class="icon-pencil7 mr-1"></i> Edit</a>
                    @if (auth()->user()->hasPermission('role_permissions'))
                        <a href="{{ route('admin.role-permissions.edit', $role) }}" class="btn btn-primary"><i class="icon-key mr-1"></i> Manage Permissions</a>
                    @endif
                    @include('admin.roles._delete_button', ['class' => 'btn'])
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <h5 class="mb-0">What this role can open</h5>
            </div>
            <div class="card-body">
                @forelse ($modules as $module)
                    <div class="mb-3">
                        <strong>{{ $module->name }}</strong>
                        <div>
                            @foreach ($module->grantedChildren as $sub)
                                <span class="badge badge-primary mr-1 mb-1">{{ $sub->name }}</span>
                            @endforeach
                        </div>
                    </div>
                @empty
                    <p class="text-muted mb-0">
                        This role has no permissions yet.
                        @if (auth()->user()->hasPermission('role_permissions'))
                            <a href="{{ route('admin.role-permissions.edit', $role) }}">Set them now</a>.
                        @endif
                    </p>
                @endforelse
            </div>
        </div>
    </div>
@endsection
