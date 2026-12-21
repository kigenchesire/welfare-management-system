<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SmsLog extends Model
{
    protected $fillable = ['member_id', 'phone', 'message', 'units', 'category', 'status', 'attempts', 'provider', 'provider_message_id', 'response', 'sent_by'];

    protected $casts = ['units' => 'integer', 'attempts' => 'integer'];

    public function member() { return $this->belongsTo(Member::class)->withTrashed(); }
}
