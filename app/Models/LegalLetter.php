<?php

namespace App\Models;

use App\Support\Law\LetterRules;
use App\Traits\Auditable;
use App\Traits\HasUuid;
use App\Traits\HasVersions;
use App\Traits\Searchable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Models/LegalCorrespondence.php
 *
 * كتابٌ من جهةٍ رسمية أو إليها. ما لا يصحّ فيه يُردّ هنا، فيسري على النموذج والاستيراد والجوال والموافقة معاً
 */
class LegalLetter extends Model
{
    use Auditable, HasUuid, HasVersions, Searchable, SoftDeletes;

    protected $table = 'legal_letters';

    public const MODULE = 'letters';

    public const DISPLAY = 'title';

    public const IN = 'واردة';

    public const OUT = 'صادرة';

    public const DRAFT = 'مسودة';

    public const SENT = 'مرسلة';

    public const RECEIVED = 'مستلمة';

    public const CLOSED = 'مغلقة';

    protected $guarded = ['id', 'version', 'created_by'];

    protected $casts = [
        'letter_on' => 'date', 'handed_on' => 'date', 'reply_by' => 'date',
        'tags' => 'array', 'custom' => 'array', 'meta' => 'array', 'archived' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $l) {
            LetterRules::check($l);
        });
        static::deleting(function (self $l) {
            if (! $l->isForceDeleting()) LetterRules::mayDelete($l);
        });
    }

    /** محطّاتُ هذه المراسلة: حالةٌ لا تصحّ لاتجاهها لا تُعرض زرّاً يُردّ دائماً @return list<string>|null */
    public function statusChoices(): ?array
    {
        return LetterRules::STATES[(string) $this->direction] ?? null;
    }

    /**
     * ما رُدَّ عليه منها بكتابٍ أُرسل أو وصل. والمسودةُ ليست ردّاً.
     *
     * @param  list<string>  $ids
     * @return array<string, true>
     */
    public static function answered(array $ids): array
    {
        return $ids === [] ? [] : array_fill_keys(self::whereIn('answers_id', $ids)->whereNotNull('handed_on')->orderBy('id')->pluck('answers_id')->map('strval')->all(), true);
    }
}
