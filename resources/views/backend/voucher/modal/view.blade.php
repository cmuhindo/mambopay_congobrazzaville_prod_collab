<div class="modal-header">
    <h5 class="modal-title">{{ View ?? _lang('Merchant Details') }}</h5>
    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
        <span aria-hidden="true">&times;</span>
    </button>
</div>

<div class="modal-body">
    @if($merchant)
        <table class="table table-bordered">
            <tr>
                <td width="30%">{{ _lang('Name') }}</td>
                <td>{{ $merchant->merchant_name ?? '-' }}</td>
            </tr>
            <tr>
                <td>{{ _lang('Phone Number') }}</td>
                <td>{{ $merchant->msisdn ?? '-' }}</td>
            </tr>
            <tr>
                <td>{{ _lang('Email') }}</td>
                <td>{{ $merchant->email ?? '-' }}</td>
            </tr>
            <tr>
                <td>{{ _lang('Address') }}</td>
                <td>{{ $merchant->address ?? '-' }}</td>
            </tr>
            <tr>
                <td>{{ _lang('Category') }}</td>
                <td>{{ $merchant->category_name ?? '-' }}</td>
            </tr>
            <tr>
                <td>{{ _lang('Created At') }}</td>
                <td>
                    @if($merchant->created_at)
                        {{ date('d M, Y H:i', strtotime($merchant->created_at)) }}
                    @else
                        -
                    @endif
                </td>
            </tr>
        </table>
    @else
        <div class="alert alert-danger">
            {{ _lang('Merchant not found') }}
        </div>
    @endif
</div>