<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PrintJob extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'agent_code',
        'type',
        'voucher_code',
        'redeem_amount',
        'new_code',
        'new_amount',
        'message',
        'payload',
        'print_count',
    ];

    /**
     * Automatically cast JSON payload to an array.
     */
    protected $casts = [
        'payload' => 'array',
    ];

    /**
     * Scope to retrieve jobs for a specific agent.
     */
    public function scopeForAgent($query, $agentCode)
    {
        return $query->where('agent_code', $agentCode);
    }

    /**
     * Increment the print count.
     */
    public function incrementPrintCount()
    {
        $this->increment('print_count');
    }

}