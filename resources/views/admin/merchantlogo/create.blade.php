@extends('layouts.app')

@section('content')
<div class="container">
    <div class="row justify-content-center">
        <div class="col-md-8">
            <div class="card">
                <div class="card-header">Upload Merchant Logo</div>
                <div class="card-body">
                    <form method="POST" action="{{ route('dashboard.merchantlogo.store') }}" enctype="multipart/form-data">
                        @csrf
                        
                        <div class="form-group">
                            <label for="coupon_category">Coupon Category</label>
                            <select name="coupon_category" id="coupon_category" class="form-control @error('coupon_category') is-invalid @enderror" onchange="fetchMerchants()" required>
                                <option value="">Select Category</option>
                                <!-- Populated dynamically via JavaScript -->
                            </select>
                            @error('coupon_category')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="form-group">
                            <label for="merchant_id">Merchant</label>
                            <select name="merchant_id" id="merchant_id" class="form-control @error('merchant_id') is-invalid @enderror" disabled required>
                                <option value="">Select Merchant</option>
                                <!-- Populated dynamically via JavaScript -->
                            </select>
                            @error('merchant_id')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="form-group">
                            <label for="image">Logo Image</label>
                            <input type="file" name="image" id="image" class="form-control @error('image') is-invalid @enderror" accept="image/*" required>
                            @error('image')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        
                        <button type="submit" class="btn btn-primary">Upload Logo</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        fetchCategories();
    });

    function fetchCategories() {
        fetch('https://api.mambopay.net/api/v1/ussd/mtn/getdynamicoptions', {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
            },
            body: JSON.stringify({
                arguments: [
                    { key: { value: 'operation_name' }, value: { value: 'list_coupon_categories_via_app' } },
                    { key: { value: 'JOURNEY_CURRENT_STATUS' }, value: { value: 'PUBLISHED' } },
                    { key: { value: 'ACCOUNT_HOLDER_EMAIL' }, value: { value: '' } },
                ],
                languageCode: 'fr',
                sessionIdentifier: '38c32805-88e7-4d54-b183-e82afa1906b7',
                journeyIdentifier: '3cf37ed3-ff3a-4ba9-bf72-ce6dbda72417',
            }),
        })
        .then(response => response.json())
        .then(data => {
            const categorySelect = document.getElementById('coupon_category');
            categorySelect.innerHTML = '<option value="">Select Category</option>';
            data.argumentsList.forEach(item => {
                const option = document.createElement('option');
                option.value = item.arguments.find(arg => arg.key.value === 'coupon_id').value.value;
                option.text = item.arguments.find(arg => arg.key.value === 'coupon_name').value.value;
                categorySelect.appendChild(option);
            });
        })
        .catch(error => console.error('Error fetching categories:', error));
    }

    function fetchMerchants() {
        const categoryId = document.getElementById('coupon_category').value;
        const merchantSelect = document.getElementById('merchant_id');
        merchantSelect.innerHTML = '<option value="">Select Merchant</option>';
        merchantSelect.disabled = true;

        if (categoryId) {
            fetch('https://api.mambopay.net/api/v1/ussd/mtn/getdynamicoptions', {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({
                    arguments: [
                        { key: { value: 'operation_name' }, value: { value: 'list_merchants_by_category_via_app' } },
                        { key: { value: 'merchant_category_id' }, value: { value: categoryId } },
                        { key: { value: 'JOURNEY_CURRENT_STATUS' }, value: { value: 'PUBLISHED' } },
                        { key: { value: 'ACCOUNT_HOLDER_EMAIL' }, value: { value: '' } },
                    ],
                    languageCode: 'fr',
                    sessionIdentifier: '38c32805-88e7-4d54-b183-e82afa1906b7',
                    journeyIdentifier: '3cf37ed3-ff3a-4ba9-bf72-ce6dbda72417',
                }),
            })
            .then(response => response.json())
            .then(data => {
                merchantSelect.disabled = false;
                data.argumentsList.forEach(item => {
                    const option = document.createElement('option');
                    option.value = item.arguments.find(arg => arg.key.value === 'merchant_id').value.value;
                    option.text = item.arguments.find(arg => arg.key.value === 'merchant_name').value.value;
                    merchantSelect.appendChild(option);
                });
            })
            .catch(error => console.error('Error fetching merchants:', error));
        }
    }
</script>
@endsection