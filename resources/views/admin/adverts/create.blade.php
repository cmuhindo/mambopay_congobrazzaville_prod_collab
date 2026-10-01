@extends('layouts.app')

@section('content')
<div class="container">
    <div class="row justify-content-center">
        <div class="col-md-8">
            <div class="card">
                <div class="card-header">Create Advert</div>
                <div class="card-body">
                    <form method="POST" action="{{ route('dashboard.appadverts.store') }}" enctype="multipart/form-data">
                        @csrf
                        <div class="form-group">
                            <label for="title">Title</label>
                            <input type="text" name="title" id="title" class="form-control @error('title') is-invalid @enderror" value="{{ old('title') }}" required>
                            @error('title')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="form-group">
                            <label for="image">Image</label>
                            <input type="file" name="image" id="image" class="form-control @error('image') is-invalid @enderror" accept="image/*">
                            @error('image')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="form-group">
                            <label for="link">Link (Optional)</label>
                            <input type="url" name="link" id="link" class="form-control @error('link') is-invalid @enderror" value="{{ old('link') }}">
                            @error('link')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="form-group">
                            <label for="coupon_category">Coupon Category</label>
                            <select name="coupon_category" id="coupon_category" class="form-control @error('coupon_category') is-invalid @enderror" onchange="fetchMerchants()">
                                <option value="">Select Category</option>
                                <!-- Populated dynamically via JavaScript -->
                            </select>
                            @error('coupon_category')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="form-group">
                            <label for="merchant">Merchant</label>
                            <select name="merchant" id="merchant" class="form-control @error('merchant') is-invalid @enderror" disabled>
                                <option value="">Select Merchant</option>
                                <!-- Populated dynamically via JavaScript -->
                            </select>
                            @error('merchant')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="form-group">
                            <label for="coupon_validity">Coupon Validity</label>
                            <input type="date" name="coupon_validity" id="coupon_validity" class="form-control @error('coupon_validity') is-invalid @enderror" value="{{ old('coupon_validity') }}">
                            @error('coupon_validity')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="form-group">
                            <label for="original_amount">Original Amount</label>
                            <input type="number" name="original_amount" id="original_amount" class="form-control @error('original_amount') is-invalid @enderror" value="{{ old('original_amount') }}" oninput="calculateAmountToPay()">
                            @error('original_amount')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="form-group">
                            <label for="discount_type">Discount Type</label>
                            <select name="discount_type" id="discount_type" class="form-control" onchange="calculateAmountToPay()">
                                <option value="percentage">Percentage</option>
                                <option value="amount">Fixed Amount</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="discount">Discount</label>
                            <input type="number" name="discount" id="discount" class="form-control @error('discount') is-invalid @enderror" value="{{ old('discount') }}" oninput="calculateAmountToPay()">
                            @error('discount')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="form-group">
                            <label for="amount_to_pay">Amount to Pay</label>
                            <input type="number" name="amount_to_pay" id="amount_to_pay" class="form-control" readonly>
                        </div>
                        <input type="hidden" name="metadata" id="metadata">
                        <button type="submit" class="btn btn-primary">Create Advert</button>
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
        const merchantSelect = document.getElementById('merchant');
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
                        { key: { value: 'operation_name' }, value: { value: 'list_merchants_by_category' } },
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

    function calculateAmountToPay() {
        const originalAmount = parseFloat(document.getElementById('original_amount').value) || 0;
        const discountType = document.getElementById('discount_type').value;
        const discount = parseFloat(document.getElementById('discount').value) || 0;
        let amountToPay = originalAmount;

        if (discountType === 'percentage') {
            amountToPay = originalAmount * (1 - discount / 100);
        } else {
            amountToPay = originalAmount - discount;
        }

        document.getElementById('amount_to_pay').value = amountToPay.toFixed(2);

        // Get selected category and merchant names
        const categorySelect = document.getElementById('coupon_category');
        const merchantSelect = document.getElementById('merchant');
        const couponCategoryName = categorySelect.options[categorySelect.selectedIndex]?.text || '';
        const merchantName = merchantSelect.options[merchantSelect.selectedIndex]?.text || '';

        // Update metadata JSON
        const metadata = {
            coupon_category: document.getElementById('coupon_category').value,
            coupon_category_name: couponCategoryName,
            merchant_id: document.getElementById('merchant').value,
            merchant_name: merchantName,
            coupon_validity: document.getElementById('coupon_validity').value,
            original_amount: originalAmount,
            discount: discount,
            discount_type: discountType,
            amount_to_pay: amountToPay.toFixed(2),
        };
        document.getElementById('metadata').value = JSON.stringify(metadata);
    }
</script>
@endsection