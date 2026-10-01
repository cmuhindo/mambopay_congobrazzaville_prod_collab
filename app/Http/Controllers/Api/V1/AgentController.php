<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\Agent;

class AgentController extends Controller
{
    // Standard RESTful methods

    public function index()
    {
        return Agent::all();
    }

    public function show($id)
    {
        $agent = Agent::find($id);

        if (!$agent) {
            return response()->json(['message' => 'Agent not found'], 404);
        }

        return response()->json($agent);
    }

    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'agent_name' => 'required|string',
            'merchant_id' => 'required|exists:merchants,id',
            'merchant_name' => 'required|string',
            'msisdn' => 'required|string|unique:agents,msisdn',
            'status' => 'required|string',
        ]);

        $agent = Agent::create($validatedData);
        return response()->json($agent, 201);
    }

    public function update(Request $request, $id)
    {
        $agent = Agent::find($id);
        if (!$agent) {
            return response()->json(['message' => 'Agent not found'], 404);
        }

        $validatedData = $request->validate([
            'agent_name' => 'sometimes|required|string',
            'merchant_id' => 'sometimes|required|exists:merchants,id',
            'merchant_name' => 'sometimes|required|string',
            'msisdn' => 'sometimes|required|string|unique:agents,msisdn,' . $id,
            'status' => 'sometimes|required|string',
        ]);

        $agent->update($validatedData);
        return response()->json($agent);
    }

    public function destroy($id)
    {
        $agent = Agent::find($id);
        if (!$agent) {
            return response()->json(['message' => 'Agent not found'], 404);
        }

        $agent->delete();
        return response()->json(['message' => 'Agent deleted']);
    }
}
