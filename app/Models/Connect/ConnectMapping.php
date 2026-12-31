<?php

namespace App\Models\Connect;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * نسخةٌ واحدةٌ ممّا تعنيه أعمدةُ جدول، كما أكّدها شخص. والملفُّ التالي بالأعمدة نفسِها يُقرأ بها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectMapping.php
 *
 * @property int $id
 * @property string $company_id
 * @property string $shape
 * @property ?string $live
 * @property int $version
 * @property string $name
 * @property string $kind
 * @property string $dataset
 * @property string $headings_digest
 * @property array<string, mixed> $body
 * @property string $confirmed_by
 * @property \Illuminate\Support\Carbon $confirmed_at
 * @property ?string $ended_by
 * @property ?\Illuminate\Support\Carbon $ended_at
 * @property-read ?User $confirmedBy
 * @property-read ?User $endedBy
 */
class ConnectMapping extends Model
{
    protected $table = 'connect_mappings';

    protected $guarded = ['id'];

    protected $casts = ['version' => 'integer', 'body' => 'array', 'confirmed_at' => 'datetime', 'ended_at' => 'datetime'];

    /** @return BelongsTo<User, $this> */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by');
    }
}
