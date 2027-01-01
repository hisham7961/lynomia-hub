<?php

namespace App\Support\Platform\Outward;

use App\Models\OutwardDecision as Decision;
use App\Models\User;

/** ما يُقرأ من قرارات الإرسال: من قرّر، وماذا، وإلى أين */
final class OutwardBook
{
    private const ACTS = ['mail' => 'بريد', 'tg' => 'تلجرام', 'link' => 'رابط مشاركة', 'api' => 'أمرٌ لخدمةٍ خارجية', 'webhooks' => 'رابط صادر', 'flows' => 'مسار آلي', 'sign_requests' => 'طلب توقيع', 'outbox' => 'رسائل سابقة', 'alert_rules' => 'قاعدة تنبيه', 'portal' => 'بوّابة العميل'];

    /** وما كُتب نوعُه برمزه يُقال بكلامه */
    private const WHAT = ['account_activation' => 'تفعيل حساب', 'password_reset' => 'استعادة كلمة المرور', 'sign_reminder' => 'تذكيرٌ بالتوقيع', 'hub.ping' => 'اختبار الرابط', 'flow' => 'رسالة مسارٍ آلي', 'sign_otp' => 'رمز توقيع', 'sign_link' => 'رابط توقيع', 'sign_copy' => 'نسخة موقّعة', 'account_recovery' => 'استرداد حساب', 'ticket' => 'خبرُ تذكرة'];

    /** @return list<array{act: string, what: string, to: ?string, who: string, at: string}> */
    public static function last(int $n = 30): array
    {
        if (! Outward::ready()) return [];
        $rows = Decision::query()->orderByDesc('seq')->limit($n)->get();
        $names = User::withTrashed()->whereIn('id', $rows->pluck('actor_id')->filter()->unique()->all())->pluck('name', 'id');
        $out = [];
        foreach ($rows as $d) {
            $name = $d->actor_id === null ? null : ($names[$d->actor_id] ?? 'حسابٌ محذوف');
            $out[] = ['act' => self::ACTS[$d->act] ?? $d->act, 'what' => self::WHAT[$d->what] ?? $d->what, 'to' => $d->destination, 'at' => $d->decided_at->format('Y-m-d H:i'), 'who' => match ($d->basis) {
                Decision::STANDING => 'شغّله ' . ($name ?? 'من لا يُعرف'),
                Decision::SELF => $name === null ? 'طلبها زائر' : "طلبها {$name} لنفسه",
                Decision::SERVER => 'من الخادم نفسِه: مهمّةٌ مجدولة أو سطرُ أوامر',
                Decision::BEFORE => 'كان يعمل قبل هذا السجل، ولا يُعرف من شغّله',
                Decision::API => 'بمفتاح تكاملٍ لا يحمل اسماً',
                Decision::RESTORED => 'عاد من نسخةٍ احتياطية مُشغَّلاً',
                Decision::UNSEEN => 'لم يُسجَّل من وضعه',
                default => $name ?? 'من لا يُعرف',
            }];
        }

        return $out;
    }
}
