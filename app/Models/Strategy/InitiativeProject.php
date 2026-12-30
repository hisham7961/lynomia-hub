<?php

namespace App\Models\Strategy;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * مشروعُ المبادرة: مربوطٌ من القائم، أو يُطلب إنشاؤه فيعتمده آخر. صفٌّ واحد للمبادرة في كلِّ نسخها
 *
 * @property string $id
 * @property string $plan_id
 * @property string $initiative_key
 * @property ?string $project_id
 * @property string $state
 * @property string $asked_by
 * @property ?string $decided_by
 * @property ?\Illuminate\Support\Carbon $decided_at
 * @property ?string $note
 * @property ?string $idea_was حالُ الفكرة قبل أن يكتب فيها هذا الربطُ مشروعَها
 */
class InitiativeProject extends Model
{
    use HasUuid;

    protected $table = 'strategic_initiative_projects';

    protected $guarded = ['id'];

    protected $casts = ['decided_at' => 'datetime'];
}
