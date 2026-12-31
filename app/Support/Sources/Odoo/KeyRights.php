<?php

namespace App\Support\Sources\Odoo;

use App\Models\OdooConnection;
use App\Support\Ops\Odoo;

/**
 * **أيملك هذا المفتاحُ أن يكتب في أودو؟** — سؤالٌ لأودو نفسِه عن كلِّ نموذجٍ يقرؤه النظام، ولا يكتب شيئاً.
 *
 * النظامُ لا يكتب أيّاً كان المفتاح ({@see MethodAllowlist}). لكنّ المفتاحَ يفعل كلَّ ما يفعله صاحبُه: من وصل إليه
 * كتب به. فالجوابُ تحذيرٌ في شاشة الاتصال وفي مركز الأمن، ولا يوقف شيئاً.
 *
 * و«لم يُجب» ليس «للقراءة فقط»: لا يُقال ذلك إلا بعد جوابٍ عن كلِّ نموذجٍ وكلِّ عملية. وما عُرف كاملاً من قبلُ لا
 * يمحوه سؤالٌ انقطع.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Odoo/ReadOnlyRights.php و Providers/LiveOdooProvider.php (checkAccessRights)
 */
final class KeyRights
{
    public const READ_ONLY = 'read_only';
    public const MAY_WRITE = 'may_write';
    public const UNANSWERED = 'unanswered';

    private const CHANGES = ['write' => 'تعديل', 'create' => 'إنشاء', 'unlink' => 'حذف'];

    /** ثوانٍ لزرّ الاختبار: ما بقي تسأله المهمّةُ اليوميّة */
    public const NOW_SECONDS = 8;

    /** @return string READ_ONLY · MAY_WRITE · UNANSWERED — ويُكتب على صفّ الاتصال */
    public static function ask(OdooConnection $c, int $seconds = self::NOW_SECONDS): string
    {
        $until = microtime(true) + $seconds;
        $odoo = Odoo::for($c)->patient(5);
        $models = self::models();
        $may = [];
        $open = false;
        $how = null;
        // التعديلُ على كلِّ النماذج أوّلاً: إن نفد الوقتُ عُرف الأهمُّ عن أكثرها
        foreach (array_keys(self::CHANGES) as $change) {
            foreach (array_keys($models) as $model) {
                try {
                    if (microtime(true) >= $until) throw new OdooFailure(OdooFailure::TRANSPORT, 'نفد الوقت');
                    $answer = self::one($odoo, $model, $change, $how);
                } catch (OdooFailure $e) {
                    $open = true;
                    if ($e->stopsTheConnection()) break 2;
                    continue;
                }
                if ($answer === null) unset($models[$model]);   // غيرُ مثبّتٍ في تلك القاعدة: لا شيءَ يُكتب فيه
                elseif ($answer) $may[$model][] = $change;
            }
        }
        $found = $may !== [] ? self::MAY_WRITE : ($open || $models === [] ? self::UNANSWERED : self::READ_ONLY);
        $stands = $found === self::UNANSWERED && in_array($c->rights, [self::READ_ONLY, self::MAY_WRITE], true);
        if (! $stands && OdooConnection::extended()) $c->forceFill(['rights' => $found, 'rights_found' => $may ?: null, 'rights_at' => now()])->save();

        return $found;
    }

    /**
     * جوابُ أودو عن عمليّةٍ واحدة. ‏`has_access` من الإصدار 18، وقبله `check_access_rights`، ومن عُرف سؤالُه لا يُسأل بالآخر.
     *
     * @param  ?string  $how  الطريقةُ التي أجابت
     * @return ?bool null = النموذجُ غيرُ مثبّت
     *
     * @throws OdooFailure لم يُجب
     */
    private static function one(Odoo $odoo, string $model, string $change, ?string &$how): ?bool
    {
        $asks = ['has_access' => [[], $change], 'check_access_rights' => [$change, false]];
        $why = null;
        foreach ($how === null ? $asks : [$how => $asks[$how]] as $method => $args) {
            try {
                $said = $odoo->call($model, $method, $args);
            } catch (OdooFailure $e) {
                if ($e->kind === OdooFailure::MISSING_MODEL) return null;
                if ($e->stopsTheConnection()) throw $e;
                $why = $e;
                continue;
            }
            // صريحٌ أو لا شيء: ردٌّ من نوعٍ آخر ليس «لا يملك»
            if (! is_bool($said)) continue;
            $how = $method;

            return $said;
        }
        throw $why ?? new OdooFailure(OdooFailure::NOT_ODOO, 'لم يصل جوابٌ عن صلاحيات المفتاح');
    }

    /** كلُّ نموذجٍ يقرؤه المستورد @return array<string, string> النموذجُ ⇒ اسمُه */
    private static function models(): array
    {
        $out = [];
        foreach (ReadModels::SPECS as $s) $out[$s['model']] ??= $s['label'];

        return $out;
    }

    /** ما يُعرض عن مفتاح هذا الاتصال، أو null إن لم يُسأل عنه @return array{tone: string, text: string}|null */
    public static function says(OdooConnection $c): ?array
    {
        if ($c->rights === null) return null;
        $when = $c->rights_at?->diffForHumans();

        return match ($c->rights) {
            self::MAY_WRITE => ['tone' => 'wn', 'text' => 'مفتاحُه يملك الكتابةَ في أودو: ' . self::found($c) . '. النظامُ لا يكتب به، لكنّ من وصل إليه يكتب. أنشئ في أودو مستخدماً للقراءة وحدَها وضع مفتاحَه هنا.'],
            self::READ_ONLY => ['tone' => 'ok', 'text' => 'مفتاحُه للقراءة وحدَها على ما يقرؤه النظام، بجواب أودو ' . $when],
            default => ['tone' => 'wn', 'text' => 'لم يُجب أودو عمّا يملكه هذا المفتاح، فلا يُقال إنه للقراءة وحدَها'],
        };
    }

    /** أوّلُ أربعةٍ ممّا يملكه، وعددُ الباقي */
    private static function found(OdooConnection $c): string
    {
        $names = self::models();
        $found = $c->rights_found ?? [];
        $say = [];
        foreach (array_intersect_key($names, $found) as $model => $label) $say[] = $label . ' (' . implode('، ', array_intersect_key(self::CHANGES, array_flip($found[$model]))) . ')';
        $more = count($say) - 4;

        return implode('، ', array_slice($say, 0, 4)) . ($more > 0 ? '، وغيرُها: ' . $more : '');
    }
}
