<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * VATSSA: one email CC sent. The body is kept only for training emails to the student.
 */
class VatssaEmailLog extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $table = 'vatssa_email_log';

    protected $fillable = ['user_id', 'training_id', 'to_address', 'subject', 'body', 'source', 'category', 'sent_at'];

    protected $casts = ['sent_at' => 'datetime'];
}
