<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Kurs USD→IDR satu bulan (YYYY-MM) untuk tampilan rupiah. */
class ChatbotFxRate extends Model
{
    protected $table = 'chatbot_fx_rates';

    protected $guarded = [];

    protected $casts = [
        'usd_to_idr' => 'decimal:4',
    ];
}
