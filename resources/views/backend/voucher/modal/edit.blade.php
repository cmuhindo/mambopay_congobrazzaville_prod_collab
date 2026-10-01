<div class="modal-header">
    <h5 class="modal-title">EDIT</h5>
    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
        <span aria-hidden="true">&times;</span>
    </button>
</div>

<form action="{{ route('merchants.update', $merchant->id) }}" method="post" class="validate" autocomplete="off">
    @csrf
    @method('PUT')
    
    <div class="modal-body">
        <div class="form-group">
            <label>{{ _lang('Merchant Name') }} <span class="text-danger">*</span></label>
            <input type="text" class="form-control" name="merchant_name" value="{{ $merchant->merchant_name }}" required>
        </div>
        
        <div class="form-group">
            <label>{{ _lang('Phone Number') }} <span class="text-danger">*</span></label>
            <input type="text" class="form-control" name="msisdn" value="{{ $merchant->msisdn }}" required>
        </div>
        
        <div class="form-group">
            <label>{{ _lang('Email') }}</label>
            <input type="email" class="form-control" name="email" value="{{ $merchant->email }}">
        </div>
        
        <div class="form-group">
            <label>{{ _lang('Address') }} <span class="text-danger">*</span></label>
            <textarea class="form-control" name="address" required>{{ $merchant->address }}</textarea>
        </div>
        
        <div class="form-group">
            <label>{{ _lang('Category') }} <span class="text-danger">*</span></label>
            <select class="form-control" name="category_id" required>
                <!-- Update with actual categories if available -->
                <option value="1" {{ $merchant->category_id == 1 ? 'selected' : '' }}>N/A</option>
            </select>
        </div>
    </div>
    
    <div class="modal-footer">
        <button type="submit" class="btn btn-primary">{{ _lang('Update') }}</button>
    </div>
</form>