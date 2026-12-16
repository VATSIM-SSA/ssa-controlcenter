<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * VATSSA: one thing done in the VATSIM terminal while a profile was open. Types are in
 * VatssaTerminal::ACTIONS.
 */
class VatssaTerminalAction extends Model
{
    protected $table = 'vatssa_terminal_actions';

    protected $fillable = ['query_id', 'type', 'from_value', 'to_value', 'comment_code', 'comment_text', 'fast_track', 'requested_by', 'note'];

    protected $casts = ['fast_track' => 'boolean'];

    public function terminalQuery(): BelongsTo
    {
        return $this->belongsTo(VatssaTerminalQuery::class, 'query_id');
    }

    public function comment(): BelongsTo
    {
        return $this->belongsTo(VatssaTerminalComment::class, 'comment_code', 'code');
    }
}
