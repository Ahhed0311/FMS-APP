@extends('layouts.admin')

@section('title', 'Add User')

@section('content')
    <div class="page-header page-header-light">
        <div class="page-header-content header-elements-lg-inline">
            <div class="page-title d-flex">
                <h4><i class="icon-arrow-left52 mr-2"></i> <span class="font-weight-semibold">Add User</span></h4>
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
        <div class="card">
            <div class="card-body">
                <form method="POST" action="{{ route('users.store') }}">
                    @csrf
                    @isset($draftId)
                        <input type="hidden" name="draft_id" value="{{ $draftId }}">
                    @endisset

                    @include('admin.users._form')

                    <div class="text-right">
                        <button type="submit" name="save_draft" value="1" class="btn btn-secondary">
                            <i class="icon-save"></i> Draft
                        </button>
                        <button type="submit" class="btn btn-primary">
                            <i class="icon-check"></i> Save
                        </button>
                        <a href="{{ route('users.index') }}" class="btn btn-warning">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection
