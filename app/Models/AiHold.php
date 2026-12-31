<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * **إيقافُ عملٍ رقميّ**: لموظفٍ رقميٍّ واحد، أو لمكتب، أو لشركة، أو للكل. قائمٌ ما دام `lifted_at` فارغاً، ويبقى صفُّه بعد رفعه.
 *
 * @property string $id
 * @property string $scope
 * @property ?string $company_id
 * @property ?string $deployment_id
 * @property ?string $office_id
 * @property string $why
 * @property ?string $placed_by
 * @property ?\Illuminate\Support\Carbon $placed_at
 * @property ?\Illuminate\Support\Carbon $lifted_at
 */
class AiHold extends Model
{
    use HasUuid;

    protected $table = 'ai_holds';

    protected $guarded = ['id'];

    protected $casts = ['placed_at' => 'datetime', 'lifted_at' => 'datetime'];
}
