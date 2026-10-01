@extends('layouts.app')

@section('content')
<div class="container">
    <div class="row justify-content-center">
        <div class="col-md-8">
            <div class="card">
                <div class="card-header">Create Event</div>
                <div class="card-body">
                    <form method="POST" action="{{ route('dashboard.appevents.store') }}" enctype="multipart/form-data">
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
                            <input type="file" name="image" id="image" class="form-control @error('image') is-invalid @enderror" accept="image/*" required>
                            @error('image')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="form-group">
                            <label for="link">Link (Optional)</label>
                            <input type="text" name="link" id="link" class="form-control @error('link') is-invalid @enderror" value="{{ old('link') }}">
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
                            <input type="date" name="coupon_validity" id="coupon_validity" class="form-control @error('coupon_validity') is-invalid @enderror" value="{{ old('coupon_validity') }}" required>
                            @error('coupon_validity')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="form-group">
                            <label for="is_donation">
                                <input type="checkbox" name="is_donation" id="is_donation" onchange="toggleDonation()" {{ old('is_donation') ? 'checked' : '' }}> Donation
                            </label>
                        </div>
                        <div class="form-group" id="beneficiary_phone_group" style="display: none;">
                            <label for="beneficiary_phone">Beneficiary Phone Number</label>
                            <input type="tel" name="beneficiary_phone" id="beneficiary_phone" class="form-control @error('beneficiary_phone') is-invalid @enderror" value="{{ old('beneficiary_phone') }}" oninput="updateMetadata()" required>
                            @error('beneficiary_phone')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="form-group">
                            <label for="original_amount">Original Amount</label>
                            <input type="number" name="original_amount" id="original_amount" class="form-control @error('original_amount') is-invalid @enderror" value="{{ old('original_amount') }}" oninput="calculateAmountToPay()" required>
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
                            <input type="number" name="discount" id="discount" class="form-control @error('discount') is-invalid @enderror" value="{{ old('discount') }}" oninput="calculateAmountToPay()" required>
                            @error('discount')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="form-group">
                            <label for="amount_to_pay">Amount to Pay</label>
                            <input type="number" name="amount_to_pay" id="amount_to_pay" class="form-control" readonly>
                        </div>
                        <input type="hidden" name="metadata" id="metadata">
                        <button type="submit" class="btn btn-primary">Create Event</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        fetchCategories();
        toggleDonation(); // Initialize donation state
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

    function updateMetadata() {
        calculateAmountToPay();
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
</script>
@endsection