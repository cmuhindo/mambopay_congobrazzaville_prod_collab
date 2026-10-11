<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Support\PermissionRegistry;

class MerchantController extends Controller
{

    public function uploadLogo(Request $request, $id)
    {
        $user = $request->user();

        if (! PermissionRegistry::has($user, 'merchants.update')) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $request->validate([
            'image' => 'required|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
        ]);

        $merchant = Merchant::find($id);

        if (!$merchant) {
            return response()->json(['message' => 'Merchant not found'], 404);
        }

        $directory = public_path('assets/logos');

        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            return response()->json(['message' => 'Logo directory unavailable'], 500);
        }

        $image = $request->file('image');
        $filename = uniqid('merchant_', true) . '.' . $image->extension();

        $image->move($directory, $filename);

        $merchant->logo_url = 'assets/logos/' . $filename;
        $merchant->save();

        return response()->json([
            'message' => 'Merchant logo uploaded successfully',
            'merchant' => $merchant->fresh(),
        ]);
    }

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
