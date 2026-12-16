@extends('layouts.admin')

@section('title', 'User Detail')

@section('content')
    <div class="page-header page-header-light">
        <div class="page-header-content header-elements-lg-inline">
            <div class="page-title d-flex">
                <h4><i class="icon-arrow-left52 mr-2"></i> <span class="font-weight-semibold">User Detail</span></h4>
                <a href="#" class="header-elements-toggle text-body d-lg-none"><i class="icon-more"></i></a>
            </div>
            <div class="header-elements d-none">
                <div class="d-flex justify-content-center">
                    <a href="{{ route('users.index') }}" class="btn btn-primary">
                        <span>View Users <i class="icon-list ml-2"></i></span>
                    </a>
                </div>
            </div>
        </div>
    </div>

    <div class="content">
        @include('partials.flash')

        @php
            $details = [
                'Serial No'    => $user->serial_no,
                'Full Name'    => $user->name,
                'Email'        => $user->email,
                'Phone'        => $user->phone,
                'Role'         => $user->role?->name,
                'Stations'     => $user->isStationMaster() ? $user->stations->pluck('area')->join(', ') : null,
                'Designation'  => $user->designation?->designation,
                'Full Address' => $user->address,
            ];
            // Stations only mean something for a Station Master.
            if (! $user->isStationMaster()) {
                unset($details['Stations']);
            } elseif ($details['Stations'] === '') {
                $details['Stations'] = 'No station assigned';
            }
        @endphp

        <div class="card">
            <div class="card-body">
                <div class="row">
                    @foreach ($details as $label => $detail)
                        <div class="col-md-3 text-center">
                            <div class="card p-2">
                                <h5 class="m-0">{{ $label }}</h5>
                                <p class="mb-0">{{ $detail ?: '—' }}</p>
                            </div>
                        </div>
                    @endforeach

                    <div class="col-md-3 text-center">
                        <div class="card p-2">
                            <h5 class="m-0">Status</h5>
                            <p class="mb-0">
                                @if ($user->is_active)
                                    <span class="badge badge-success">Active</span>
                                @else
                                    <span class="badge badge-secondary">Inactive</span>
                                @endif
                            </p>
                        </div>
                    </div>
                </div>

                <div class="text-right">
                    <a href="{{ route('users.edit', $user) }}" class="btn btn-warning">Edit</a>
                    <a href="{{ route('users.index') }}" class="btn btn-secondary">Back</a>
                    @unless ($user->is(auth()->user()))
                        @include('admin.users._status_button', ['class' => 'btn'])
                    @endunless
                </div>
            </div>
        </div>
    </div>
@endsection
