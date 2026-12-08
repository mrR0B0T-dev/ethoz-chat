<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Angka satu tenant pada bulan yang ditutup, beserta strukturnya saat itu. */
class ChatbotUsagePeriodLine extends Model
{
    protected $table = 'chatbot_usage_period_lines';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'parent_id' => 'integer',
        'calls' => 'integer',
        'subtree_calls' => 'integer',
        'questions' => 'integer',
        'subtree_questions' => 'integer',
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'cache_write_tokens' => 'integer',
        'cache_read_tokens' => 'integer',
    ];
}
