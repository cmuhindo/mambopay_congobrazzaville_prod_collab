<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\Merchant;

class MerchantController extends Controller
{
    // Standard RESTful methods

    public function index()
    {
        return Merchant::all();
    }

    public function show($id)
    {
        $merchant = Merchant::find($id);

        if (!$merchant) {
            return response()->json(['message' => 'Merchant not found'], 404);
        }

        return response()->json($merchant);
    }

    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'merchant_name' => 'required|string',
            'msisdn' => 'required|string|unique:merchants,msisdn',
            'email' => 'nullable|email|unique:merchants,email',
            'address' => 'nullable|string',
            'category_id' => 'required|exists:voucher_categories,id',
            'account_number' => 'required|string',
        ]);

        $validatedData['status'] = 'active'; // Set default status
        $validatedData['category_name'] = 'Some Category'; // Set category name dynamically if needed

        $merchant = Merchant::create($validatedData);

        return response()->json($merchant, 201);
    }

    public function update(Request $request, $id)
    {
        $merchant = Merchant::find($id);
        if (!$merchant) {
            return response()->json(['message' => 'Merchant not found'], 404);
        }

        $validatedData = $request->validate([
            'merchant_name' => 'required|string',
            'msisdn' => 'required|string|unique:merchants,msisdn,' . $id,
            'email' => 'nullable|email|unique:merchants,email,' . $id,
            'address' => 'nullable|string',
            'category_id' => 'required|exists:voucher_categories,id',
            'account_number' => 'required|string',
            'status' => 'required|string',
        ]);

        $merchant->update($validatedData);
        return response()->json($merchant);
    }

    public function destroy($id)
    {
        $merchant = Merchant::find($id);
        if (!$merchant) {
            return response()->json(['message' => 'Merchant not found'], 404);
        }
        $merchant->delete();
        return response()->json(['message' => 'Merchant deleted']);
    }
}
