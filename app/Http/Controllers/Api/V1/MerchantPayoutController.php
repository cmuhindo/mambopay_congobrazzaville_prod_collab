<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\MerchantPayout;

class MerchantPayoutController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        return response()->json(MerchantPayout::all());
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'amount' => 'required|numeric|min:0',
            'payment_method' => 'required|string',
            'txn_id' => 'required|string|unique:merchant_payouts,txn_id',
            'status' => 'required|string',
        ]);

        $payout = MerchantPayout::create($validatedData);
        return response()->json($payout, 201);
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        $payout = MerchantPayout::find($id);

        if (!$payout) {
            return response()->json(['message' => 'Payout not found'], 404);
        }

        return response()->json($payout);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        $payout = MerchantPayout::find($id);

        if (!$payout) {
            return response()->json(['message' => 'Payout not found'], 404);
        }

        $validatedData = $request->validate([
            'amount' => 'nullable|numeric|min:0',
            'payment_method' => 'nullable|string',
            'txn_id' => 'nullable|string|unique:merchant_payouts,txn_id,' . $id,
            'status' => 'nullable|string',
        ]);

        $payout->update($validatedData);
        return response()->json($payout);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        $payout = MerchantPayout::find($id);

        if (!$payout) {
            return response()->json(['message' => 'Payout not found'], 404);
        }

        $payout->delete();
        return response()->json(['message' => 'Payout deleted']);
    }
}
