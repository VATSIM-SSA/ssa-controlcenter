<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * VATSSA: one VATSIM terminal profile opened. Reasons, decisions and actions are in
 * VatssaTerminal. Only verdicts are stored, never what the terminal showed.
 */
class VatssaTerminalQuery extends Model
{
    protected $table = 'vatssa_terminal_queries';

    protected $fillable = [
        'cid', 'member_name', 'reason', 'reason_other', 'opened_in_error', 'opened_in_error_reason', 'decision', 'deny_reason', 'deny_other',
        'check_disciplinary', 'check_email', 'requirements',
        'previous_region', 'previous_division', 'previous_subdivision', 'email_sent_at', 'notes', 'opened_by', 'opened_at', 'source', 'import_key',
    ];

    protected $casts = [
        'opened_in_error' => 'boolean',
        'opened_at' => 'datetime',
        'email_sent_at' => 'datetime',
        'requirements' => 'array',
    ];

    public function actions(): HasMany
    {
        return $this->hasMany(VatssaTerminalAction::class, 'query_id');
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cid');
    }
}
