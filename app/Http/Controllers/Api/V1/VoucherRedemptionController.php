<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\VoucherRedemption;

class VoucherRedemptionController extends Controller
{
    // Standard RESTful methods

    public function index()
    {
        return VoucherRedemption::all();
    }

    public function show($id)
    {
        $voucherRedemption = VoucherRedemption::find($id);

        if (!$voucherRedemption) {
            return response()->json(['message' => 'Voucher Redemption not found'], 404);
        }

        return response()->json($voucherRedemption);
    }

    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'voucher_name' => 'required|string',
            'voucher_id' => 'required|exists:vouchers,id',
            'voucher_code' => 'required|string|unique:voucher_redemptions,voucher_code',
            'amount' => 'required|numeric',
            'merchant_name' => 'required|string',
            'merchant_id' => 'required|exists:merchants,id',
            'agent_name' => 'required|string',
            'agent_msisdn' => 'required|string|exists:agents,msisdn',
            'txn_id' => 'required|string',
            'ext_id' => 'nullable|string|unique:voucher_redemptions,ext_id',
        ]);

        $validatedData['status'] = 'active'; // Set default status

        $voucherRedemption = VoucherRedemption::create($validatedData);

        return response()->json($voucherRedemption, 201);
    }

    public function update(Request $request, $id)
    {
        $voucherRedemption = VoucherRedemption::find($id);
        if (!$voucherRedemption) {
            return response()->json(['message' => 'Voucher Redemption not found'], 404);
        }

        $validatedData = $request->validate([
            'voucher_name' => 'required|string',
            'voucher_id' => 'required|exists:vouchers,id',
            'voucher_code' => 'required|string|unique:voucher_redemptions,voucher_code,'.$id,
            'amount' => 'required|numeric',
            'merchant_name' => 'required|string',
            'merchant_id' => 'required|exists:merchants,id',
            'agent_name' => 'required|string',
            'agent_msisdn' => 'required|string|exists:agents,msisdn',
            'txn_id' => 'required|string',
            'ext_id' => 'nullable|string|unique:voucher_redemptions,ext_id,'.$id,
            'status' => 'required|string',
        ]);

        $voucherRedemption->update($validatedData);
        return response()->json($voucherRedemption);
    }

    public function destroy($id)
    {
        $voucherRedemption = VoucherRedemption::find($id);
        if (!$voucherRedemption) {
            return response()->json(['message' => 'Voucher Redemption not found'], 404);
        }
        $voucherRedemption->delete();
        return response()->json(['message' => 'Voucher Redemption deleted']);
    }
}
