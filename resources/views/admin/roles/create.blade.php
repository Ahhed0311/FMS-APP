@extends('layouts.admin')

@section('title', 'Add Role')

@section('content')
    <div class="page-header page-header-light">
        <div class="page-header-content header-elements-lg-inline">
            <div class="page-title d-flex">
                <h4><i class="icon-arrow-left52 mr-2"></i> <span class="font-weight-semibold">Add Role</span></h4>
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
        <div class="card">
            <div class="card-body">
                <form method="POST" action="{{ route('admin.roles.store') }}">
                    @csrf
                    @include('admin.roles._form')

                    <p class="text-muted">After saving, choose this role's permissions from the roles list.</p>

                    <div class="text-right">
                        <button type="submit" class="btn btn-primary"><i class="icon-check"></i> Save</button>
                        <a href="{{ route('admin.roles.index') }}" class="btn btn-warning">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection
