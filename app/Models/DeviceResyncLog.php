<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeviceResyncLog extends Model
{
    protected $fillable = [
        'user_id',
        'registered_person_id',
        'card_no',
        'photo_source',
        'old_person_image',
        'new_person_image',
        'status',
        'step',
        'message',
        'responses',
        'processed_by',
    ];

    protected $casts = [
        'responses' => 'array',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
