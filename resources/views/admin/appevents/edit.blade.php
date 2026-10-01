@extends('layouts.admin')

@section('content')
<div class="container">
    <h1>Edit Event</h1>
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
    <form action="{{ route('dashboard.appevents.update', $event) }}" method="POST" enctype="multipart/form-data" id="edit-event-form">
        @csrf
        @method('PUT')
        <div class="form-group">
            <label for="title">Title</label>
            <input type="text" name="title" id="title" class="form-control @error('title') is-invalid @enderror" value="{{ old('title', $event->title) }}" required>
            @error('title')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
        <div class="form-group">
            <label for="description">Description</label>
            <textarea name="description" id="description" class="form-control @error('description') is-invalid @enderror">{{ old('description', $event->description) }}</textarea>
            @error('description')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
        <div class="form-group">
            <label for="image">Image (Current: <img src="{{ asset($event->image_path) }}" width="50">)</label>
            <input type="file" name="image" id="image" class="form-control @error('image') is-invalid @enderror" accept="image/*">
            @error('image')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
        <div class="form-group">
            <label for="link">Link (Optional)</label>
            <input type="text" name="link" id="link" class="form-control @error('link') is-invalid @enderror" value="{{ old('link', $event->link) }}">
            @error('link')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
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
            <label for="merchant">Merchant</label>
            <select name="merchant" id="merchant" class="form-control @error('merchant') is-invalid @enderror" disabled required>
                <option value="">Select Merchant</option>
                <!-- Populated dynamically via JavaScript -->
            </select>
            @error('merchant')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
        <div class="form-group">
            <label for="coupon_validity">Coupon Validity</label>
            <input type="date" name="coupon_validity" id="coupon_validity" class="form-control @error('coupon_validity') is-invalid @enderror" value="{{ old('coupon_validity', json_decode($event->metadata, true)['coupon_validity'] ?? '') }}" required>
            @error('coupon_validity')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
        <div class="form-group">
            <label for="is_donation">
                <input type="checkbox" name="is_donation" id="is_donation" onchange="toggleDonation()" {{ old('is_donation', (json_decode($event->metadata, true)['donation'] ?? 'false') === 'true' ? 'checked' : '') }}> Donation
            </label>
        </div>
        <div class="form-group" id="beneficiary_phone_group" style="display: none;">
            <label for="beneficiary_phone">Beneficiary Phone Number</label>
            <input type="tel" name="beneficiary_phone" id="beneficiary_phone" class="form-control @error('beneficiary_phone') is-invalid @enderror" value="{{ old('beneficiary_phone', json_decode($event->metadata, true)['beneficiary_phone_number'] ?? '') }}" oninput="updateMetadata()" required>
            @error('beneficiary_phone')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
        <div class="form-group">
            <label for="original_amount">Original Amount</label>
            <input type="number" name="original_amount" id="original_amount" class="form-control @error('original_amount') is-invalid @enderror" value="{{ old('original_amount', json_decode($event->metadata, true)['original_amount'] ?? '') }}" oninput="calculateAmountToPay()" required>
            @error('original_amount')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
        <div class="form-group">
            <label for="discount_type">Discount Type</label>
            <select name="discount_type" id="discount_type" class="form-control" onchange="calculateAmountToPay()">
                <option value="percentage" {{ old('discount_type', json_decode($event->metadata, true)['discount_type'] ?? '') == 'percentage' ? 'selected' : '' }}>Percentage</option>
                <option value="amount" {{ old('discount_type', json_decode($event->metadata, true)['discount_type'] ?? '') == 'amount' ? 'selected' : '' }}>Fixed Amount</option>
            </select>
        </div>
        <div class="form-group">
            <label for="discount">Discount</label>
            <input type="number" name="discount" id="discount" class="form-control @error('discount') is-invalid @enderror" value="{{ old('discount', json_decode($event->metadata, true)['discount'] ?? '') }}" oninput="calculateAmountToPay()" required>
            @error('discount')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
        <div class="form-group">
            <label for="amount_to_pay">Amount to Pay</label>
            <input type="number" name="amount_to_pay" id="amount_to_pay" class="form-control" value="{{ old('amount_to_pay', json_decode($event->metadata, true)['amount_to_pay'] ?? '') }}" readonly>
        </div>
        <input type="hidden" name="metadata" id="metadata" value="{{ old('metadata', $event->metadata) }}">
        <div class="form-group">
            <label for="is_active">Active</label>
            <input type="checkbox" name="is_active" id="is_active" value="on" {{ old('is_active', $event->is_active) ? 'checked' : '' }}>
            @error('is_active')
                <div class="text-danger">{{ $message }}</div>
            @enderror
        </div>
        <button type="submit" class="btn btn-primary">Update Event</button>
    </form>
</div>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        let metadata = {};
        try {
            metadata = JSON.parse(@json($event->metadata));
        } catch (e) {
            console.error('Failed to parse metadata:', e);
            document.getElementById('api-error').style.display = 'block';
            document.getElementById('api-error').innerText = 'Error loading event data. Some fields may not be pre-filled.';
        }
        const currentCategoryId = metadata.coupon_category || '';
        const currentMerchantId = metadata.merchant_id || '';

        fetchCategories().then(() => {
            const categorySelect = document.getElementById('coupon_category');
            categorySelect.value = currentCategoryId || '';
            if (currentCategoryId) {
                fetchMerchants(currentCategoryId).then(() => {
                    const merchantSelect = document.getElementById('merchant');
                    merchantSelect.value = currentMerchantId || '';
                    toggleDonation(); // Initialize donation state
                    calculateAmountToPay();
                });
            } else {
                toggleDonation();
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
            console.log('Categories API response:', data);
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
                console.log('Merchants API response:', data);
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

    function toggleDonation() {
        const isDonation = document.getElementById('is_donation').checked;
        const originalAmount = document.getElementById('original_amount');
        const discountType = document.getElementById('discount_type');
        const discount = document.getElementById('discount');
        const amountToPay = document.getElementById('amount_to_pay');
        const linkInput = document.getElementById('link');
        const beneficiaryPhoneGroup = document.getElementById('beneficiary_phone_group');
        const beneficiaryPhone = document.getElementById('beneficiary_phone');

        if (isDonation) {
            originalAmount.disabled = true;
            originalAmount.removeAttribute('required');
            originalAmount.value = '';
            discountType.disabled = true;
            discountType.removeAttribute('required');
            discountType.value = 'percentage';
            discount.disabled = true;
            discount.removeAttribute('required');
            discount.value = '';
            amountToPay.disabled = true;
            amountToPay.value = '';
            linkInput.disabled = true;
            linkInput.value = '';
            beneficiaryPhoneGroup.style.display = 'block';
            beneficiaryPhone.setAttribute('required', 'required');
        } else {
            originalAmount.disabled = false;
            originalAmount.setAttribute('required', 'required');
            discountType.disabled = false;
            discountType.setAttribute('required', 'required');
            discount.disabled = false;
            discount.setAttribute('required', 'required');
            amountToPay.disabled = false;
            linkInput.disabled = false;
            linkInput.value = '';
            beneficiaryPhoneGroup.style.display = 'none';
            beneficiaryPhone.removeAttribute('required');
            beneficiaryPhone.value = '';
        }
        calculateAmountToPay();
    }

    function updateMetadata() {
        calculateAmountToPay();
    }

    function calculateAmountToPay() {
        const isDonation = document.getElementById('is_donation').checked;
        const originalAmount = parseFloat(document.getElementById('original_amount').value) || 0;
        const discountType = document.getElementById('discount_type').value;
        const discount = parseFloat(document.getElementById('discount').value) || 0;
        const beneficiaryPhone = document.getElementById('beneficiary_phone').value;
        let amountToPay = originalAmount;

        if (!isDonation) {
            if (discountType === 'percentage') {
                amountToPay = originalAmount * (1 - discount / 100);
            } else {
                amountToPay = originalAmount - discount;
            }
            document.getElementById('amount_to_pay').value = amountToPay.toFixed(2);
        } else {
            document.getElementById('amount_to_pay').value = '';
        }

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
            original_amount: isDonation ? 0 : originalAmount,
            discount: isDonation ? 0 : discount,
            discount_type: isDonation ? 'percentage' : discountType,
            amount_to_pay: isDonation ? '0.00' : amountToPay.toFixed(2),
            donation: isDonation ? 'true' : 'false',
            beneficiary_phone_number: isDonation ? beneficiaryPhone : ''
        };
        document.getElementById('metadata').value = JSON.stringify(metadata);
    }

    document.getElementById('edit-event-form').addEventListener('submit', function(event) {
        calculateAmountToPay();
        const formData = new FormData(this);
        console.log('Form data:', Object.fromEntries(formData));
    });
</script>
@endsection