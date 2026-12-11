<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * VATSSA: a message for the staff alerts channel. The Discord bot claims and posts it.
 */
class VatssaStaffAlert extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'vatssa_staff_alerts';

    protected $fillable = ['kind', 'message', 'payload', 'state', 'lease_until', 'attempts', 'detail', 'sent_at'];

    protected $casts = ['payload' => 'array', 'lease_until' => 'datetime', 'sent_at' => 'datetime'];
}
