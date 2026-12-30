<?php

namespace App\Support\Platform;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * **من طلب لا يحسم** — قاعدةُ الشخصين لكلّ اعتماد: طلباتُ الموافقة، وأوامرُ الشراء، والمسيّرات.
 *
 * صاحبُ الطلب من طلبه أو أدخله أو أرسله للاعتماد أو أعدّ أرقامَه. والمالكُ وحدَه يحسم طلبَ نفسه
 * (منشأةٌ بشخصٍ واحدٍ لا تتوقّف)، ويُسجَّل ذلك في التدقيق استثناءً باسمه لا اعتماداً عاديّاً.
 */
final class TwoPeople
{
    public const AUDIT_OWNER_SELF = 'استثناء المالك: حسم طلب نفسه';

    public const WHY = 'لا يحسم أحدٌ طلبَه — يحسمه معتمِدٌ آخر أو مالكُ النظام';

    /** حالاتٌ تعني أنّ القرار وقع — لتمييز «من مسودةٍ إلى معتمد» عن «من معتمدٍ إلى مُرسَل» */
    public const PAST_DECISION = [
        'purchases' => ['معتمد', 'أُرسل للمورد', 'مستلم', 'مرتجع'],
        'payroll'   => ['معتمد', 'مدفوع'],
    ];

    /** ما يُعتمَد في أمر الشراء: من يكتب واحداً منها بعد إنشائه صار ممّن أعدّوه، فلا يعتمده */
    public const SUBSTANCE = ['purchases' => ['amount', 'currency', 'supplier_id', 'items']];

    /** أهو صاحبُ هذا الطلب؟ */
    public static function isOwn(?User $u, object $row): bool
    {
        if (! $u) return false;
        $meta = $row->meta ?? null;
        $meta = is_string($meta) ? (json_decode($meta, true) ?: []) : (array) $meta;
        $authors = [$row->requested_by ?? null, $row->created_by ?? null, $meta['submitted_by'] ?? null,
            ...(array) ($meta['prepared_by'] ?? [])];

        return in_array((string) $u->id, array_map('strval', array_filter($authors)), true);
    }

    /** أيُمنع من الحسم لأنّه صاحبُه؟ — المالكُ مستثنى */
    public static function blocks(?User $u, object $row): bool
    {
        return self::isOwn($u, $row) && ! hub_is_owner($u);
    }

    /** يُخرج من استعلامِ `approvals` ما طلبه هذا الشخصُ نفسُه — فلا يُعرض عليه ما يُردّ عنه */
    public static function exclude($q, ?User $u)
    {
        if (! $u || hub_is_owner($u)) return $q;
        foreach (['requested_by', 'created_by'] as $col) {
            $q->where(fn ($w) => $w->whereNull($col)->orWhere($col, '!=', $u->id));
        }

        return $q;
    }

    /** الحسمُ لإنسانٍ له حسابٌ نشط — لا لهويّةٍ مصنوعةٍ في الذاكرة (هويّاتُ خدمات الذكاء لا تُحفظ) */
    public static function isPerson(User $u): bool
    {
        return $u->exists && $u->status === User::STATUS_ACTIVE;
    }

    /** يُثبت على السجلّ من أرسله أو أعدّه — ومنه يُعرف صاحبُه عند الحسم */
    public static function stamp(Model $row, string $key, ?User $u, bool $add = false): void
    {
        if (! $u) return;
        $meta = (array) $row->getAttribute('meta');
        $meta[$key] = $add ? array_values(array_unique([...(array) ($meta[$key] ?? []), (string) $u->id])) : (string) $u->id;
        $row->setAttribute('meta', $meta);
    }

    /**
     * أهذه الكتابةُ قرارٌ يملكه؟ — لأبواب الكتابة العامّة (النموذج والكانبان والجملة والاستيراد) التي
     * كانت تكتب «معتمد» بيد من لا يعتمد. ما بعد القرار (إرسالٌ واستلامٌ وصرف) ليس قراراً.
     */
    public static function mayWriteDecided(string $module, User $u, Model $row): bool
    {
        if (in_array((string) $row->getOriginal('status'), self::PAST_DECISION[$module] ?? [], true)) return true;
        if (hub_is_owner($u)) return true;

        return (hub_can($u, $module, 'approve') || hub_approver($u)) && $row->exists && ! self::isOwn($u, $row)
            && ! $row->isDirty(self::SUBSTANCE[$module] ?? ['id']);   // ولا يكتب المبلغَ ويعتمده في حفظةٍ واحدة
    }

    /** قيدُ الاستثناء حين يحسم المالكُ طلبَ نفسه — بعد نجاح الحسم */
    public static function recordOwner(User $u, string $module, Model $row, string $decision): void
    {
        if (! hub_is_owner($u) || ! self::isOwn($u, $row)) return;
        hub_audit(self::AUDIT_OWNER_SELF, $module, (string) $row->getKey(),
            (string) ($row->getAttribute('title') ?? $row->getAttribute('doc_no') ?? $row->getAttribute('name')),
            ['reason' => 'مقدّمُ الطلب هو من حسمه — مسموحٌ للمالك وحدَه', 'after' => ['decision' => $decision]]);
    }

    /** يُسجَّل الاستثناءُ من أيّ بابٍ كُتب منه القرار — يُربط من `booted()` للنموذج */
    public static function watch(string $class, string $module): void
    {
        if ($substance = self::SUBSTANCE[$module] ?? []) {
            $class::updating(function (Model $row) use ($module, $substance) {
                $u = auth()->user();
                if (! $u instanceof User || ! $row->isDirty($substance)) return;
                if (in_array((string) $row->getOriginal('status'), self::PAST_DECISION[$module], true)) return;   // القرارُ وقع
                self::stamp($row, 'prepared_by', $u, add: true);
            });
        }
        $class::updated(function (Model $row) use ($module) {
            $u = auth()->user();
            $past = self::PAST_DECISION[$module];
            if (! $u instanceof User || ! $row->wasChanged('status')) return;
            if (! in_array((string) $row->getAttribute('status'), $past, true)
                || in_array((string) $row->getOriginal('status'), $past, true)) return;
            self::recordOwner($u, $module, $row, (string) $row->getAttribute('status'));
        });
    }
}
