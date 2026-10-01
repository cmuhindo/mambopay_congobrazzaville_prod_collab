<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\Voucher;

class VoucherController extends Controller
{
    // Standard RESTful methods

    public function index()
    {
        return Voucher::all();
    }

    public function show($id)
    {
        $voucher = Voucher::find($id);

        if (!$voucher) {
            return response()->json(['message' => 'Voucher not found'], 404);
        }

        return response()->json($voucher);
    }

    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'voucher_name' => 'required|string',
            'category_id' => 'required|exists:voucher_categories,id',
        ]);

        $validatedData['status'] = 'active'; // Set default status

        $voucher = Voucher::create($validatedData);

        return response()->json($voucher, 201);
    }

    public function update(Request $request, $id)
    {
        $voucher = Voucher::find($id);
        if (!$voucher) {
            return response()->json(['message' => 'Voucher not found'], 404);
        }

        $validatedData = $request->validate([
            'voucher_name' => 'required|string',
            'category_id' => 'required|exists:voucher_categories,id',
            'status' => 'required|string',
        ]);

        $voucher->update($validatedData);
        return response()->json($voucher);
    }

    public function destroy($id)
    {
        $voucher = Voucher::find($id);
        if (!$voucher) {
            return response()->json(['message' => 'Voucher not found'], 404);
        }
        $voucher->delete();
        return response()->json(['message' => 'Voucher deleted']);
    }
}
