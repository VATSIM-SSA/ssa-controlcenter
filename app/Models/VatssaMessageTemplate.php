<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * VATSSA: the editable text of one email. Placeholders are written {name}.
 */
class VatssaMessageTemplate extends Model
{
    use HasFactory;

    protected $table = 'vatssa_message_templates';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'subject', 'body', 'updated_by'];
}
