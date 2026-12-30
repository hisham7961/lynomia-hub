<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** نسخةٌ من إجراءِ عملٍ أو خطّةِ استمرارية. المعتمدةُ لا تُعدَّل ولا تُحذف (`Written`) */
class WrittenVersion extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['facts' => 'array', 'writers' => 'array', 'sent_at' => 'datetime', 'approved_at' => 'datetime', 'owner_exception' => 'boolean', 'number' => 'integer'];

    /** ما اعتُمد يبقى كما اعتُمد: لا يتغيّر فيه إلا أن تحلّ محلَّه نسخة */
    protected static function booted(): void
    {
        $fixed = fn (self $v) => $v->exists && in_array($v->getOriginal('state'), ['in_force', 'replaced'], true);
        static::updating(function (self $v) use ($fixed) {
            if ($fixed($v) && array_diff(array_keys($v->getDirty()), ['state', 'updated_at']) !== []) throw new \LogicException('نسخةٌ معتمدةٌ لا تُعدَّل');
        });
        static::deleting(function (self $v) use ($fixed) {
            if ($fixed($v)) throw new \LogicException('نسخةٌ معتمدةٌ لا تُحذف');
        });
    }

    /** بصمةُ ما يقرؤه الكاتبُ والمعتمِد: من حفظ أو اعتمد غيرَ ما رآه رُدّ */
    public function seen(): string
    {
        $f = (array) $this->facts;
        ksort($f);

        return hash('sha256', $this->number . "\n" . $this->body . "\n" . json_encode($f, JSON_UNESCAPED_UNICODE));
    }
}
