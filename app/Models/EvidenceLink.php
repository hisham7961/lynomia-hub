<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** دليلٌ على سجلٍّ بمفتاح `(module, record_id)`: سجلٌّ في النظام أو صفحةٌ عامة أو قولٌ أو تقدير */
class EvidenceLink extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['seen_on' => 'date', 'valid_until' => 'date', 'withdrawn_at' => 'datetime', 'file_found' => 'boolean', 'file_checked_on' => 'date'];
}
