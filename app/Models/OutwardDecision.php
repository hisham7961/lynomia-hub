<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * قرارُ إنسانٍ سبق شيئاً خرج من النظام: يُكتب ولا يُعدَّل. ما خرج به يشير إليه (`outbox.outward_id` و`webhook_deliveries.outward_id`).
 *
 * @property int $id
 * @property string $act
 * @property string $basis
 * @property string $what
 * @property ?string $actor_id
 * @property ?string $subject_type
 * @property ?string $subject_id
 * @property ?string $destination
 * @property ?string $digest
 * @property ?string $request_id
 * @property Carbon $decided_at
 */
class OutwardDecision extends Model
{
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

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['decided_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('قرارُ الإرسال يُكتب ولا يُعدَّل'));
        static::deleting(fn () => throw new \LogicException('قرارُ الإرسال لا يُحذف'));
    }
}
