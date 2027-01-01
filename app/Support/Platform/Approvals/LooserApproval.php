<?php

namespace App\Support\Platform\Approvals;

use App\Support\Documents\ContractApprovals;
use App\Support\Platform\Settings;
use App\Support\Security\LooserSecurity;
use App\Support\Security\StepUp;

/**
 * **أيُّ تغييرٍ في الإعدادات يُضعف الاعتماد أو حمايةَ الحسابات (`LooserSecurity`)؟** قاعدةٌ واحدة: من يُضعفه يؤكّد هويّتَه، ومن يشدّده لا يُسأل. فمن جلس أمام
 * جلسةِ المالك وقد تُركت مفتوحة لا يطفئ السؤالَ ثم يعتمد ما يشاء.
 *
 * شاشةُ الإعدادات واستعادتُها واستيرادُها تنادي `confirm` بعد فحص الحق وقبل أن تكتب شيئاً، فلا يُحفظ نصفُ ما طُلب.
 * ثم يسأل الكاتبُ الواحد (`Settings::commit`)، فلا يفتح بابٌ يُضاف لاحقاً ما أُغلق هنا. وسطرُ الأوامر لا جلسةَ فيه
 * فلا يُسأل. وما يُحفظ يُكتب في التدقيق وتاريخِ الإعداد، ضعُف به الاعتمادُ أو اشتدّ.
 */
final class LooserApproval
{
    public const PURPOSE = 'action:settings:approval';

    /** مفاتيحُ «مفعَّل» يشتدّ بها الاعتماد: إطفاؤها إضعاف */
    private const GUARDS = ['approval.stepup', 'approval.makers_apart', 'approval.chain_ordered', 'approval.reopen_on_change'];

    /**
     * @param  array<string, mixed>  $map   المفتاح ⇐ القيمةُ المقصودة (null أو فارغ: عودةٌ إلى الافتراضيّ)
     * @param  ?array<string, mixed>  $keep  ما يعود إلى النموذج بعد التأكيد (`StepUp::demand`)
     */
    public static function confirm(array $map, ?array $keep = null): void
    {
        foreach ($map as $key => $to) {
            if (self::by((string) $key, $to)) {
                StepUp::demand(self::PURPOSE, $keep);

                return;
            }
        }
    }

    /** أيَضعُف الاعتمادُ أو الحمايةُ إن صارت قيمةُ المفتاح `$to`؟ */
    public static function by(string $key, mixed $to): bool
    {
        [$was, $now] = [self::inForce($key, Settings::rows()[$key] ?? null), self::inForce($key, $to)];

        return match (true) {
            in_array($key, self::GUARDS, true) => $was === '1' && $now !== '1',
            // وحدةٌ كان تعديلُها أو حذفُها يمرّ بالموافقات ولم يعد
            $key === 'approval.rules' => array_diff(self::guarded($was), self::guarded($now)) !== [],
            // تأكيدٌ واحدٌ يكفي ما يُعتمد في مدّةٍ أطول
            $key === 'security.stepup_minutes' => (int) $now > max(1, (int) $was),
            // فوق العتبة يُعتمد العرضُ قبل إرساله: رفعُها أو إطفاؤها (صفر) يُخرج منها ما كان فيها
            in_array($key, ['quotes.approve_amount', 'quotes.approve_discount'], true) => (float) $was > 0 && ((float) $now <= 0 || (float) $now > (float) $was),
            $key === 'quotes.margin_floor' => (float) $was > 0 && (float) $now < (float) $was,
            $key === 'contracts.approval_steps' => self::stageLost($was, $now),
            default => LooserSecurity::by($key, $was, $now),
        };
    }

    private static function inForce(string $key, mixed $v): string
    {
        $v = trim((string) Settings::flat($v));

        return $v !== '' ? $v : trim((string) Settings::flat(Settings::defaultOf($key)));
    }

    /** «وحدة:حرف» لكلِّ ما تحميه القاعدة، كما تقرؤها `hub_needs_approval` @return list<string> */
    private static function guarded(string $rules): array
    {
        $out = [];
        foreach (preg_split('/[\s,،]+/u', $rules, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $rule) {
            [$module, $ops] = array_pad(explode(':', $rule, 2), 2, 'ed');
            foreach (['e', 'd'] as $op) if (str_contains($ops, $op)) $out[] = "{$module}:{$op}";
        }

        return $out;
    }

    /** أسقطت من مراحل العقد مرحلة؟ تبقى إن بقي نوعُها ومعتمِدُها ولم ترتفع عتبتُها */
    private static function stageLost(string $was, string $now): bool
    {
        $left = ContractApprovals::read($now);
        foreach (ContractApprovals::read($was) as $old) {
            $same = array_filter($left, fn ($n) => $n['kind'] === $old['kind'] && $n['approver_id'] === $old['approver_id'] && $n['min_value'] <= $old['min_value']);
            if ($same === []) return true;
            unset($left[array_key_first($same)]);
        }

        return false;
    }
}
