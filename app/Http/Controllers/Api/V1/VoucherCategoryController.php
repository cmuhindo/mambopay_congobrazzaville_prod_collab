<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\VoucherCategory;

class VoucherCategoryController extends Controller
{
    // Standard RESTful methods

    public function index()
    {
        return VoucherCategory::all();
    }

    public function show($id)
    {
        $voucherCategory = VoucherCategory::find($id);

        if (!$voucherCategory) {
            return response()->json(['message' => 'Voucher Category not found'], 404);
        }

        return response()->json($voucherCategory);
    }

    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'category_name' => 'required|string|unique:voucher_categories,category_name',
        ]);

        $validatedData['status'] = 'active'; // Set default status
        $voucherCategory = VoucherCategory::create($validatedData);

        return response()->json($voucherCategory, 201);
    }

    public function update(Request $request, $id)
    {
        $voucherCategory = VoucherCategory::find($id);
        if (!$voucherCategory) {
            return response()->json(['message' => 'Voucher Category not found'], 404);
        }

        $validatedData = $request->validate([
            'category_name' => 'required|string|unique:voucher_categories,category_name,' . $id,
            'status' => 'required|string',
        ]);

        $voucherCategory->update($validatedData);
        return response()->json($voucherCategory);
    }

    public function destroy($id)
    {
        $voucherCategory = VoucherCategory::find($id);
        if (!$voucherCategory) {
            return response()->json(['message' => 'Voucher Category not found'], 404);
        }
        $voucherCategory->delete();
        return response()->json(['message' => 'Voucher Category deleted']);
    }
}
