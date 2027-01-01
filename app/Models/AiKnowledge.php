<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * **مقالٌ اعتُمد ليقرأه الموظفون الرقميون في شركةٍ أو مكتبٍ منها، وإلى متى.** يكتبه `App\Support\Ai\Workforce\OfficeKnowledge` وحدَه.
 *
 * @property string $id
 * @property string $company_id
 * @property ?string $office_id
 * @property string $article_id
 * @property string $digest
 * @property ?string $approved_by
 * @property ?\Illuminate\Support\Carbon $approved_at
 * @property \Illuminate\Support\Carbon $expires_on
 * @property ?\Illuminate\Support\Carbon $withdrawn_at
 * @property-read ?KbArticle $article
 * @property-read ?AiOffice $office
 */
class AiKnowledge extends Model
{
    use HasUuid;

    protected $table = 'ai_knowledge';

    protected $guarded = ['id'];

    protected $casts = ['approved_at' => 'datetime', 'expires_on' => 'date', 'withdrawn_at' => 'datetime'];

    public function article(): BelongsTo
    {
        return $this->belongsTo(KbArticle::class, 'article_id');
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(AiOffice::class, 'office_id');
    }
}
