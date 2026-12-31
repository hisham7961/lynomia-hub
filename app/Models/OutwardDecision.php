<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * قرارٌ سبق شيئاً خرج من النظام، أو من أين جاء ما خرج إن لم يُعرف له إنسان: يُكتب ولا يُعدَّل ولا يُقلَّم بمدّة (كسجلّ التدقيق). ما خرج به يشير إليه (`outbox.outward_id` و`webhook_deliveries.outward_id`).
 *
 * @property int $seq
 * @property string $id
 * @property string $act
 * @property string $basis
 * @property string $what
 * @property ?string $actor_id
 * @property ?string $subject_type
 * @property ?string $subject_id
 * @property ?string $destination
 * @property ?string $digest
 * @property ?list<string> $reach
 * @property ?string $request_id
 * @property Carbon $decided_at
 */
class OutwardDecision extends Model
{
    use HasUuid;

    /** ضغطها شخصٌ بنفسه */
    public const PERSON = 'person';

    /** شغّلها شخصٌ فتعمل حتى يوقفها أو تتغيّر */
    public const STANDING = 'standing';

    /** طلبها صاحبُ الحساب لنفسه قبل دخوله */
    public const SELF = 'self';

    /** من سطر أوامر الخادم، بلا اسم */
    public const SERVER = 'server';

    /** كانت تعمل قبل أن يُسجَّل من شغّلها */
    public const BEFORE = 'before';

    /** بمفتاح تكاملٍ لا يحمل اسمَ شخص */
    public const API = 'api';

    /** عاد من نسخةٍ احتياطية مُشغَّلاً كما كان فيها */
    public const RESTORED = 'restored';

    /** وُجد يعمل أو في الصفّ ولم يُسجَّل من وضعه: بذرٌ أو استيرادٌ أو نسخةٌ أقدمُ من البرنامج */
    public const UNSEEN = 'unseen';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['decided_at' => 'datetime', 'reach' => 'array'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('قرارُ الإرسال يُكتب ولا يُعدَّل'));
        static::deleting(fn () => throw new \LogicException('قرارُ الإرسال لا يُحذف'));
    }

    /** أقُرّر الإرسالُ إلى هذه الوجهة؟ */
    public function reaches(string $print): bool
    {
        return $this->reach === null || in_array($print, $this->reach, true);
    }
}
