<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class USSDSession extends Model
{
    use HasFactory;

    protected $table = 'ussd_sessions';

    protected $fillable = [
        'msisdn',
        'language_code',
        'session_identifier',
        'journey_identifier',
        'request',
        'response',
    ];
}
