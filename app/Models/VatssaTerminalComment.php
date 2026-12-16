<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * VATSSA: a preset comment for the VATSIM terminal (SSA-VT-001 and on). Retired ones stay,
 * so old log entries still show their text.
 */
class VatssaTerminalComment extends Model
{
    protected $table = 'vatssa_terminal_comments';

    protected $primaryKey = 'code';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['code', 'label', 'text', 'active', 'updated_by'];

    protected $casts = ['active' => 'boolean'];
}
