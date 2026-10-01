@extends('layouts.admin')

@section('content')
<div class="container">
    <h1>Edit Advert</h1>
    @if ($errors->any())
        <div class="alert alert-danger">
            <ul>
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif
    @if (session('error'))
        <div class="alert alert-danger">
            {{ session('error') }}
        </div>
    @endif
    @if (session('success'))
        <div class="alert alert-success">
            {{ session('success') }}
        </div>
    @endif
    <div id="api-error" class="alert alert-danger" style="display: none;"></div>
    <form action="{{ route('dashboard.appadverts.update', $advert) }}" method="POST" enctype="multipart/form-data" id="edit-advert-form">
        @csrf
        <input type="hidden" name="_method" value="PUT">
        <div class="form-group">
            <label for="title">Title</label>
            <input type="text" name="title" id="title" class="form-control @error('title') is-invalid @enderror" value="{{ old('title', $advert->title) }}" required>
            @error('title')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
        <div class="form-group">
            <label for="description">Description</label>
            <textarea name="description" id="description" class="form-control @error('description') is-invalid @enderror">{{ old('description', $advert->description) }}</textarea>
            @error('description')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
        <div class="form-group">
            <label for="image">Image (Current: <img src="{{ asset($advert->image_path) }}" width="50">)</label>
            <input type="file" name="image" id="image" class="form-control @error('image') is-invalid @enderror" accept="image/*">
            @error('image')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
        <div class="form-group">
            <label for="link">Link (Optional)</label>
            <input type="url" name="link" id="link" class="form-control @error('link') is-invalid @enderror" value="{{ old('link', $advert->link) }}">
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
            <input type="date" name="coupon_validity" id="coupon_validity" class="form-control @error('coupon_validity') is-invalid @enderror" value="{{ old('coupon_validity', json_decode($advert->metadata, true)['coupon_validity'] ?? '') }}" required>
            @error('coupon_validity')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
        <div class="form-group">
            <label for="original_amount">Original Amount</label>
            <input type="number" name="original_amount" id="original_amount" class="form-control @error('original_amount') is-invalid @enderror" value="{{ old('original_amount', json_decode($advert->metadata, true)['original_amount'] ?? '') }}" oninput="calculateAmountToPay()" required>
            @error('original_amount')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
        <div class="form-group">
            <label for="discount_type">Discount Type</label>
            <select name="discount_type" id="discount_type" class="form-control" onchange="calculateAmountToPay()">
                <option value="percentage" {{ old('discount_type', json_decode($advert->metadata, true)['discount_type'] ?? '') == 'percentage' ? 'selected' : '' }}>Percentage</option>
                <option value="amount" {{ old('discount_type', json_decode($advert->metadata, true)['discount_type'] ?? '') == 'amount' ? 'selected' : '' }}>Fixed Amount</option>
            </select>
        </div>
        <div class="form-group">
            <label for="discount">Discount</label>
            <input type="number" name="discount" id="discount" class="form-control @error('discount') is-invalid @enderror" value="{{ old('discount', json_decode($advert->metadata, true)['discount'] ?? '') }}" oninput="calculateAmountToPay()" required>
            @error('discount')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
        <div class="form-group">
            <label for="amount_to_pay">Amount to Pay</label>
            <input type="number" name="amount_to_pay" id="amount_to_pay" class="form-control" value="{{ old('amount_to_pay', json_decode($advert->metadata, true)['amount_to_pay'] ?? '') }}" readonly>
        </div>
        <input type="hidden" name="metadata" id="metadata" value="{{ old('metadata', $advert->metadata) }}">
        <div class="form-group">
            <label for="is_active">Active</label>
            <input type="checkbox" name="is_active" id="is_active" value="on" {{ old('is_active', $advert->is_active) ? 'checked' : '' }}>
            @error('is_active')
                <div class="text-danger">{{ $message }}</div>
            @enderror
        </div>
        <button type="submit" class="btn btn-primary">Update Advert</button>
    </form>
</div>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        // Safely parse metadata with fallback
        let metadata = {};
        try {
            metadata = JSON.parse(@json($advert->metadata));
        } catch (e) {
            console.error('Failed to parse metadata:', e);
            document.getElementById('api-error').style.display = 'block';
            document.getElementById('api-error').innerText = 'Error loading advert data. Some fields may not be pre-filled.';
        }
        const currentCategoryId = metadata.coupon_category || '';
        const currentMerchantId = metadata.merchant_id || '';

        // Initialize categories
        fetchCategories().then(() => {
            // Pre-select category if available
            const categorySelect = document.getElementById('coupon_category');
            categorySelect.value = currentCategoryId || '';
            // Fetch merchants for the database category
            if (currentCategoryId) {
                fetchMerchants(currentCategoryId).then(() => {
                    const merchantSelect = document.getElementById('merchant');
                    merchantSelect.value = currentMerchantId || '';
                    calculateAmountToPay();
                });
            } else {
                calculateAmountToPay();
            }
        });
    });

    function fetchCategories() {
        const categorySelect = document.getElementById('coupon_category');
        categorySelect.innerHTML = '<option value="">Loading Categories...</option>';
        return fetch('https://api.mambopay.net/api/v1/ussd/mtn/getdynamicoptions', {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                // Add Authorization header if required, e.g.:
                // 'Authorization': 'Bearer YOUR_TOKEN_HERE'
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
        .then(response => {
            if (!response.ok) {
                throw new Error(`HTTP error! Status: ${response.status}`);
            }
            return response.json();
        })
        .then(data => {
            console.log('Categories API response:', data); // Debug response
            categorySelect.innerHTML = '<option value="">Select Category</option>';
            if (data.argumentsList && Array.isArray(data.argumentsList)) {
                data.argumentsList.forEach(item => {
                    const couponId = item.arguments.find(arg => arg.key.value === 'coupon_id')?.value.value;
                    const couponName = item.arguments.find(arg => arg.key.value === 'coupon_name')?.value.value;
                    if (couponId && couponName) {
                        const option = document.createElement('option');
                        option.value = couponId;
                        option.text = couponName;
                        categorySelect.appendChild(option);
                    }
                });
            } else {
                throw new Error('Invalid API response structure');
            }
        })
        .catch(error => {
            console.error('Error fetching categories:', error);
            categorySelect.innerHTML = '<option value="">Select Category</option>';
            document.getElementById('api-error').style.display = 'block';
            document.getElementById('api-error').innerText = 'Failed to load categories. Please try again.';
        });
    }

    function fetchMerchants(categoryIdOverride = null) {
        const categoryId = categoryIdOverride || document.getElementById('coupon_category').value;
        const merchantSelect = document.getElementById('merchant');
        merchantSelect.innerHTML = '<option value="">Select Merchant</option>';
        merchantSelect.disabled = true;

        if (categoryId) {
            merchantSelect.innerHTML = '<option value="">Loading Merchants...</option>';
            return fetch('https://api.mambopay.net/api/v1/ussd/mtn/getdynamicoptions', {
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
            .then(response => {
                if (!response.ok) {
                    throw new Error(`HTTP error! Status: ${response.status}`);
                }
                return response.json();
            })
            .then(data => {
                console.log('Merchants API response:', data); // Debug response
                merchantSelect.innerHTML = '<option value="">Select Merchant</option>';
                merchantSelect.disabled = false;
                if (data.argumentsList && Array.isArray(data.argumentsList)) {
                    data.argumentsList.forEach(item => {
                        const merchantId = item.arguments.find(arg => arg.key.value === 'merchant_id')?.value.value;
                        const merchantName = item.arguments.find(arg => arg.key.value === 'merchant_name')?.value.value;
                        if (merchantId && merchantName) {
                            const option = document.createElement('option');
                            option.value = merchantId;
                            option.text = merchantName;
                            merchantSelect.appendChild(option);
                        }
                    });
                } else {
                    throw new Error('Invalid API response structure');
                }
            })
            .catch(error => {
                console.error('Error fetching merchants:', error);
                merchantSelect.innerHTML = '<option value="">Select Merchant</option>';
                merchantSelect.disabled = true;
                document.getElementById('api-error').style.display = 'block';
                document.getElementById('api-error').innerText = 'Failed to load merchants. Please select a category.';
            });
        }
        return Promise.resolve();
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

        const categorySelect = document.getElementById('coupon_category');
        const merchantSelect = document.getElementById('merchant');
        const couponCategoryName = categorySelect.options[categorySelect.selectedIndex]?.text || '';
        const merchantName = merchantSelect.options[merchantSelect.selectedIndex]?.text || '';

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

    document.getElementById('edit-advert-form').addEventListener('submit', function(event) {
        calculateAmountToPay();
        const formData = new FormData(this);
        console.log('Form data:', Object.fromEntries(formData));
    });
</script>
@endsection