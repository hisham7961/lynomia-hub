<?php

namespace App\Models\Strategy;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** مشروعُ المبادرة: مربوطٌ من القائم، أو يُطلب إنشاؤه فيعتمده آخر. صفٌّ واحد للمبادرة في كلِّ نسخها */
class InitiativeProject extends Model
{
    use HasUuid;

    protected $table = 'strategic_initiative_projects';

    protected $guarded = ['id'];

    protected $casts = ['decided_at' => 'datetime'];
}
