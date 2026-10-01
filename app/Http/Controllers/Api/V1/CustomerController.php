<?php


namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\USSDSession;
use Illuminate\Support\Facades\Validator; // Add this line

class CustomerController extends Controller
{
    // Standard RESTful methods

    public function index()
    {
        return Customer::all();
    }

    public function show($id)
    {
        $customer = Customer::find($id);

        if (!$customer) {
            return response()->json(['message' => 'Customer not found'], 404);
        }

        return response()->json($customer);
    }

    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'msisdn' => 'required|string|unique:customers,msisdn',
            'customer_name' => 'nullable|string',
        ]);

        $validatedData['status'] = 'active';
        $validatedData['registration_date'] = now();

        $customer = Customer::create($validatedData);
        return response()->json($customer, 201);
    }

    public function update(Request $request, $id)
    {
        $customer = Customer::find($id);
        if (!$customer) {
            return response()->json(['message' => 'Customer not found'], 404);
        }
        $customer->update($request->all());
        return response()->json($customer);
    }

    public function destroy($id)
    {
        $customer = Customer::find($id);
        if (!$customer) {
            return response()->json(['message' => 'Customer not found'], 404);
        }
        $customer->delete();
        return response()->json(['message' => 'Customer deleted']);
    }

    



}
