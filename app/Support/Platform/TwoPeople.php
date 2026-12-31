<?php

namespace App\Support\Platform;

use App\Models\User;
use App\Support\Access\AccountHands;
use App\Support\Access\CompanyAuthority;
use Illuminate\Database\Eloquent\Model;

/**
 * **من طلب لا يحسم** — قاعدةُ الشخصين لكلّ اعتماد: طلباتُ الموافقة، وأوامرُ الشراء، والمسيّرات.
 *
 * صاحبُ الطلب من طلبه أو أدخله أو أرسله للاعتماد أو أعدّ أرقامَه. والمالكُ وحدَه يحسم طلبَ نفسه
 * (منشأةٌ بشخصٍ واحدٍ لا تتوقّف)، ويُسجَّل ذلك في التدقيق استثناءً باسمه لا اعتماداً عاديّاً.
 *
 * **وحسابان يدخل بهما شخصٌ واحدٌ ليسا شخصين** (`oneOf`): من وضع كلمةَ مرور غيره يعرفها حتى يبدّلها صاحبُها،
 * ومن كتب بريدَه يصله رابطُ كلمةٍ جديدة، ومن دخل حسابين فهو صاحبُهما (`AccountHands`). ومن فتح الحساب، حيث تطلب المنشأةُ ذلك.
 * وهذا يمنع الاعتمادَ وحدَه: الرفضُ لا يُجيز شيئاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/TwoPeople.php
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

    /** من طلبه أو أدخله أو أرسله أو أعدّ أرقامَه @return list<string> */
    public static function authors(object $row): array
    {
        $meta = $row->meta ?? null;
        $meta = is_string($meta) ? (json_decode($meta, true) ?: []) : (array) $meta;

        return array_values(array_unique(array_map('strval', array_filter([$row->requested_by ?? null, $row->created_by ?? null, $meta['submitted_by'] ?? null,
            ...(array) ($meta['prepared_by'] ?? [])]))));
    }

    /** أهو صاحبُ هذا الطلب؟ */
    public static function isOwn(?User $u, object $row): bool
    {
        return $u !== null && in_array((string) $u->id, self::authors($row), true);
    }

    /** ما يمنعه من **اعتماد** هذا: أنه صاحبُه، أو أن حسابَه وحسابَ صاحبه لشخصٍ واحد. والجملةُ تقول من يعتمده @param array<string, User>|null $people */
    public static function whyNot(?User $u, object $row, ?array $people = null): ?string
    {
        return self::blocks($u, $row) ? self::WHY : (($k = self::oneOf($u, $row, $people)) === null ? null : Approvals\ApprovalWords::of($k));
    }

    /**
     * أحسابُه وحسابُ صاحب الطلب لشخصٍ واحد؟ مفتاحُ السبب من `ApprovalWords`، أو null. والمالكُ مستثنى.
     *
     * @param  object|list<string>  $row  صفُّ الطلب، أو أصحابُه
     * @param  array<string, User>|null  $people  من `AccountHands::people`، لمن يسأل عن قائمةٍ كاملة
     */
    public static function oneOf(?User $u, object|array $row, ?array $people = null): ?string
    {
        return $u === null || hub_is_owner($u) ? null : self::samePerson($u, is_array($row) ? $row : self::authors($row), $people);
    }

    /**
     * والسؤالُ نفسُه بلا استثناء المالك، لما لا يعتمده صاحبُه ولو كان المالك. ومن يدخل الحسابَ يقوله `AccountHands`:
     * فإن دخل الحسابين واحدٌ، هو أحدُهما أو ثالثٌ غيرُهما، فليسا شخصين.
     * ومن فتح مالكُ النظام حسابَه شخصٌ ثانٍ: المالكُ يفتح أكثرَ الحسابات.
     *
     * ومن فتح الحسابَ يُسأل عنه حيث يطلبه الإعداد (`approval.makers_apart`). و`$makers` يسأل عنه دائماً، ومعه من فتح
     * حسابَ من فتحه: لما يُسلِّم حساباً، فلا يُترك لإعدادٍ يخصّ الاعتماد (`Recoveries`).
     *
     * @param  list<string>  $others
     * @param  array<string, User>|null  $people
     */
    public static function samePerson(User $u, array $others, ?array $people = null, bool $makers = false): ?string
    {
        $me = (string) $u->id;
        $others = array_values(array_unique(array_diff(array_map('strval', $others), [$me])));
        if ($others === [] || ! hub_has_col('users', 'password_set_by')) return null;
        $people ??= AccountHands::people([...$others, $me], $makers);
        $made = $makers || (string) setting('approval.makers_apart', '0') === '1';
        [$mine, $in, $found] = [$people[$me] ?? null, AccountHands::of($me, $people, $makers), []];
        foreach ($others as $id) {
            if (($o = $people[$id] ?? null) === null) continue;
            $found += array_filter([
                'they_made_your_account' => $made && ! $o->role?->is_owner && $mine?->made_by === $id,
                'you_made_their_account' => $made && ! $mine?->role?->is_owner && $o->made_by === $me,
                'they_set_your_password' => $mine?->password_set_by === $id,
                'you_set_their_password' => $o->password_set_by === $me,
                'they_wrote_your_address' => $mine !== null && in_array($id, AccountHands::byMail($mine), true),
                'you_wrote_their_address' => in_array($me, AccountHands::byMail($o), true),
                'one_hand' => array_intersect($in, AccountHands::of($id, $people, $makers)) !== [],
            ]);
        }

        return array_values(array_intersect(self::ONE, array_keys($found)))[0] ?? null;
    }

    /** بترتيب ما يُقال: ما لا يتغيّر قبل ما يتغيّر، والأقربُ قبل الأبعد */
    private const ONE = ['they_made_your_account', 'you_made_their_account', 'they_set_your_password', 'you_set_their_password',
        'they_wrote_your_address', 'you_wrote_their_address', 'one_hand'];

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

        return (CompanyAuthority::may($u, $module, 'approve', $row) || hub_approver($u)) && $row->exists && self::whyNot($u, $row) === null
            && ! $row->isDirty(self::SUBSTANCE[$module] ?? ['id']);   // ولا يكتب المبلغَ ويعتمده في حفظةٍ واحدة
    }

    /** قيدُ الاستثناء حين يحسم المالكُ طلبَ نفسه — بعد نجاح الحسم @param list<string> $hands ومن أعدّ ما حُسم غيرُ من كُتب على السجلّ */
    public static function recordOwner(User $u, string $module, Model $row, string $decision, array $hands = []): void
    {
        $own = self::isOwn($u, $row);
        if (! hub_is_owner($u) || ! $own && ! in_array((string) $u->id, $hands, true)) return;
        hub_audit(self::AUDIT_OWNER_SELF, $module, (string) $row->getKey(),
            (string) ($row->getAttribute('title') ?? $row->getAttribute('doc_no') ?? $row->getAttribute('name')),
            ['reason' => ($own ? 'مقدّمُ الطلب' : 'من أعدّ ما حُسم') . ' هو من حسمه — مسموحٌ للمالك وحدَه', 'after' => ['decision' => $decision]]);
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
