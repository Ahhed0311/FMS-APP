{{--
    Fields shared by the create and edit forms.
    Expects $roles and $designation; $user when editing; $draftData when a draft is open.
--}}
@php
    $user = $user ?? null;
    $draftData = $draftData ?? [];
    $value = fn (string $field, $current = null) => old($field, $draftData[$field] ?? $current);
@endphp

<div class="row">
    <div class="col-md-3">
        <div class="form-group">
            <strong>Serial No</strong>
            <input type="text" class="form-control" value="{{ $user->serial_no ?? $serial_no }}" readonly>
        </div>
    </div>

    <div class="col-md-3">
        <div class="form-group">
            <strong>Full Name <span class="text-danger">*</span></strong>
            <input type="text" name="full_name" class="form-control" maxlength="255"
                value="{{ $value('full_name', $user?->name) }}">
            @error('full_name')
                <label class="text-danger">{{ $message }}</label>
            @enderror
        </div>
    </div>

    <div class="col-md-3">
        <div class="form-group">
            <strong>Email <span class="text-danger">*</span></strong>
            <input type="email" name="email" class="form-control" maxlength="255"
                value="{{ $value('email', $user?->email) }}">
            @error('email')
                <label class="text-danger">{{ $message }}</label>
            @enderror
        </div>
    </div>

    <div class="col-md-3">
        <div class="form-group">
            <strong>Phone <span class="text-danger">*</span></strong>
            <input type="text" name="phone" id="phone" class="form-control"
                value="{{ $value('phone', $user?->phone) }}">
            @error('phone')
                <label class="text-danger">{{ $message }}</label>
            @enderror
        </div>
    </div>
</div>

<div class="row">
    <div class="col-md-3">
        <div class="form-group">
            <strong>Role <span class="text-danger">*</span></strong>
            @php $isSelf = $user && $user->is(auth()->user()); @endphp
            <select class="custom-select" name="role_id" @disabled($isSelf)>
                <option value="">Select Role</option>
                @foreach ($roles as $role)
                    <option value="{{ $role->id }}" @selected($value('role_id', $user?->role_id) == $role->id)>
                        {{ $role->name }}
                    </option>
                @endforeach
            </select>
            @if ($isSelf)
                {{-- A disabled select is not submitted, so send the current role. --}}
                <input type="hidden" name="role_id" value="{{ $user->role_id }}">
                <small class="text-muted">You cannot change your own role.</small>
            @endif
            @error('role_id')
                <label class="text-danger">{{ $message }}</label>
            @enderror
        </div>
    </div>

    <div class="col-md-3">
        <div class="form-group">
            <strong>Designation <span class="text-danger">*</span></strong>
            <select class="custom-select" name="designation_id">
                <option value="">Select Designation</option>
                @foreach ($designation as $item)
                    <option value="{{ $item->id }}" @selected($value('designation_id', $user?->designation_id) == $item->id)>
                        {{ $item->designation }}
                    </option>
                @endforeach
            </select>
            @error('designation_id')
                <label class="text-danger">{{ $message }}</label>
            @enderror
        </div>
    </div>

    <div class="col-md-6">
        <div class="form-group">
            <strong>Full Address <span class="text-danger">*</span></strong>
            <input type="text" name="address" class="form-control" maxlength="255"
                value="{{ $value('address', $user?->address) }}">
            @error('address')
                <label class="text-danger">{{ $message }}</label>
            @enderror
        </div>
    </div>
</div>

{{-- Stations: only for the Station Master role, who can then only mark attendance for these stations. --}}
@php
    $selectedStationIds = collect(old('station_ids', $draftData['station_ids'] ?? ($user?->stations?->pluck('id')->all() ?? [])))
        ->map(fn ($id) => (int) $id)->all();
@endphp
<div class="row" id="station-field" data-station-master-role="{{ $stationMasterRoleId ?? '' }}"
    style="{{ $stationMasterRoleId && (int) $value('role_id', $user?->role_id) === $stationMasterRoleId ? '' : 'display:none;' }}">
    <div class="col-md-12">
        <div class="form-group">
            <strong>Stations <span class="text-danger">*</span></strong>
            <small class="text-muted">(a Station Master can only see and mark attendance for these stations)</small>
            <select name="station_ids[]" id="station_ids" class="form-control" multiple>
                @foreach ($stations as $station)
                    <option value="{{ $station->id }}" @selected(in_array($station->id, $selectedStationIds, true))>
                        {{ $station->area }}
                    </option>
                @endforeach
            </select>
            @error('station_ids')
                <label class="text-danger">{{ $message }}</label>
            @enderror
            @error('station_ids.*')
                <label class="text-danger">{{ $message }}</label>
            @enderror
        </div>
    </div>
</div>

<div class="row">
    <div class="col-md-3">
        <div class="form-group">
            <strong>
                Password
                @if ($user)
                    <small class="text-muted">(leave blank to keep the current one)</small>
                @else
                    <span class="text-danger">*</span>
                @endif
            </strong>
            <input type="password" name="password" class="form-control" autocomplete="new-password">
            @error('password')
                <label class="text-danger">{{ $message }}</label>
            @enderror
        </div>
    </div>

    <div class="col-md-3">
        <div class="form-group">
            <strong>Confirm Password</strong>
            <input type="password" name="password_confirmation" class="form-control" autocomplete="new-password">
        </div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/jquery.inputmask/5.0.8/jquery.inputmask.min.js"></script>
<script>
    $(document).ready(function() {
        $('#phone').inputmask("0399-9999999");

        // Stations only apply to the Station Master role.
        var $stationField = $('#station-field');
        var stationMasterRole = String($stationField.data('station-master-role') || '');
        if ($.fn.select2) {
            $('#station_ids').select2({ placeholder: 'Select stations', width: '100%' });
        }
        $('select[name="role_id"]').on('change', function() {
            var isStationMaster = stationMasterRole !== '' && String($(this).val()) === stationMasterRole;
            $stationField.toggle(isStationMaster);
            if (!isStationMaster) {
                $('#station_ids').val(null).trigger('change');
            }
        });
    });
</script>
