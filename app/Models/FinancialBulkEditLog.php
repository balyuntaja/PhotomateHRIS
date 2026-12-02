<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinancialBulkEditLog extends Model
{
    use HasFactory;

    protected $table = 'financial_bulk_edit_logs';

    public $timestamps = false;

    protected $fillable = [
        'batch_uuid',
        'user_id',
        'user_name',
        'transaction_count',
        'transaction_ids',
        'changed_fields',
        'before_data',
        'after_data',
        'created_at',
    ];

    protected $casts = [
        'transaction_count' => 'integer',
        'transaction_ids' => 'array',
        'changed_fields' => 'array',
        'before_data' => 'array',
        'after_data' => 'array',
        'created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(Karyawan::class, 'user_id', 'karyawan_id');
    }
}
