<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * VATSSA: the division list as it stood on one day (CID and rating only). Taken on the 1st
 * and 15th from the nightly pull; see VatssaRosterChanges.
 */
class VatssaRosterSnapshot extends Model
{
    protected $table = 'vatssa_roster_snapshots';

    protected $fillable = ['taken_at', 'pulled_at', 'member_count'];

    protected $casts = ['taken_at' => 'datetime', 'pulled_at' => 'datetime'];
}
