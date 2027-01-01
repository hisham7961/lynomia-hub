<?php

namespace App\Support\Platform\Approvals;

use App\Models\Approval;
use App\Models\Attachment;
use App\Models\HubNotification;
use App\Models\SignRequest;
use App\Models\User;
use App\Support\Access\CompanyAuthority;
use App\Support\Platform\ApprovalResult;
use App\Support\Platform\ApprovalService;
use App\Support\Platform\BusinessDate;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Approvals/{ApprovalGate,ApprovalAuthority}.php
 *
 * **عمرُ الطلب:** ينتهي في موعده، ويسحبه صاحبُه، ويحلّ محلَّه أحدثُ منه، ويُسترجع قرارٌ لم يُبنَ عليه شيء.
 *
 * ما أُغلق بلا قرار لا يُكتب في `decided_at`: لا أحدَ حسمه، فلا يدخل في عدِّ من حسم ولا في زمن الحسم.
 * والطلبُ الذي سبق الهجرة بلا بصمة: لا ينتهي ولا يُستبدل، وما حُسم قبلها يبقى كما حُسم.
 */
final class ApprovalLife
{
    public const WITHDRAWN = 'withdrawn';

    public const SUPERSEDED = 'superseded';

    public const EXPIRED = 'expired';

    /** ما تكتبه الشاشةُ مكان «ملغى» */
    public const CLOSED = [self::WITHDRAWN => 'سُحب', self::SUPERSEDED => 'حلّ محلَّه أحدث', self::EXPIRED => 'انتهت مهلتُه'];

    /** نوعُ إشعار اليوم الأخير */
    public const LAST_DAY = 'approval_due';

    private const CANCELLED = 'ملغى';

    private const PENDING = 'معلّق';

    /** أيّامُ بقاء الطلب بلا حسم — صفرٌ: لا ينتهي */
    public static function days(): int
    {
        return max(0, (int) setting('approval.expire_days', 0));
    }

    /** موعدُ الطلب إن كانت المهلةُ مفعَّلة. وإطفاؤها يوقف ما خُتم بها من قبل، فلا يسقط بها ولا يُعرض موعدُه */
    public static function deadline(Approval $a): ?Carbon
    {
        return self::days() ? $a->expires_at : null;
    }

    private static function due(): ?Carbon
    {
        return self::days() ? BusinessDate::now()->addDays(self::days())->endOfDay()->startOfSecond() : null;
    }

    // ── ما يُختم مع الكتابة (من `Approval::booted`) ──

    public static function stamp(Approval $a): void
    {
        if (! $a->isPending() || ! SchemaCache::hasColumn('approvals', 'payload_digest')) return;
        $a->payload_digest = ApprovalContent::digest($a);
        $a->expires_at ??= self::due();
    }

    /** تعديلُ المحتوى: المعلّقُ تُعاد بصمتُه، والمحسومُ يبقى على قراره إلا أن تأمر المنشأةُ بغير ذلك */
    public static function watch(Approval $a): void
    {
        $a->contentWas = null;
        $route = $a->isDirty(['chain', 'approver_id']);
        if (! $route && ! $a->isDirty(ApprovalContent::COLUMNS) || ! SchemaCache::hasColumn('approvals', 'payload_digest')) return;
        $was = (new Approval)->setRawAttributes($a->getRawOriginal());
        $changed = ApprovalContent::digest($was) !== ($now = ApprovalContent::digest($a));
        if ($was->isPending() && $route) ApprovalChain::guardRoute($a, $was);
        if ($was->isPending() && ($route || $changed)) ApprovalChain::restart($a, $changed);
        if (! $changed) return;

        $a->contentWas = (string) $was->status;
        if ($was->isPending() && $a->payload_digest !== null) $a->payload_digest = $now;
        if (self::reopens($was) && ! $a->isDirty('decided_at')) {
            self::toPending($a);
            ApprovalChain::restart($a, true);
        }
    }

    /** أيعيده تغيُّرُ محتواه إلى الانتظار؟ طلبُ عملٍ محسومٌ ببصمته، وبإعداد */
    private static function reopens(Approval $a): bool
    {
        return $a->decided_at !== null && $a->decided_digest !== null && ! $a->mod && (string) setting('approval.reopen_on_change', '0') === '1';
    }

    /**
     * مرفقٌ أُضيف إلى طلبٍ معلّقٍ أو حُذف منه أو استُعيد: تغيّر ما يُعتمد، فتُعاد بصمتُه وتبدأ سلسلتُه من أوّلها.
     * والمحسومُ يبقى على قراره وتقول صفحتُه إنّ محتواه تغيّر، إلا أن يُحذف ما قرأه من حسمه والمنشأةُ تعيد ما تغيّر
     * (وما يُضاف بعد القرار، كإيصال الصرف، لا يعيده). وما سبق الهجرةَ بلا بصمةٍ كما كان.
     */
    public static function papers(Attachment $f, bool $gone = false): void
    {
        if ($f->module !== 'approvals' || ! SchemaCache::hasColumn('approvals', 'payload_digest')) return;
        DB::transaction(function () use ($f, $gone) {
            if (! $a = Approval::lockForUpdate()->find($f->record_id)) return;
            $was = (string) $a->status;
            if ($gone && self::reopens($a) && $f->created_at !== null && $f->created_at->lessThanOrEqualTo($a->decided_at)) self::toPending($a);
            elseif ($a->isPending() && $a->payload_digest !== null) $a->payload_digest = ApprovalContent::digest($a);
            if (! $a->isDirty()) return;
            ApprovalChain::restart($a, true);
            $a->save();
            self::told($a, $was, $gone ? 'حُذف منه مرفق' : 'أُضيف إليه مرفق');
        });
    }

    public static function watched(Approval $a): void
    {
        self::amended($a);
        ApprovalChain::restarted($a, self::whoever());
    }

    private static function amended(Approval $a): void
    {
        if ($a->contentWas === null) return;
        [$was, $a->contentWas] = [$a->contentWas, null];
        self::told($a, $was);
    }

    /** سطرُ التغيير في السيرة، ومن عاد طلبُه إلى الانتظار يُقال له ولمن كان يحسمه */
    private static function told(Approval $a, string $was, ?string $what = null): void
    {
        ApprovalEvents::log($a, ApprovalEvents::AMENDED, self::whoever(), ['from' => $was, 'note' => $what]);
        if ($a->isPending() && $was !== (string) $a->status) {
            ApprovalEvents::log($a, ApprovalEvents::REOPENED, self::whoever(), ['from' => $was]);
            foreach (array_unique(array_filter([$a->requester(), ApprovalChain::ordered($a) ? null : $a->approver_id])) as $uid) {
                if ($uid !== auth()->id()) hub_notify($uid, 'approval', 'عاد إلى الانتظار لتغيّر محتواه بعد حسمه: ' . $a->title, 'approvals', $a->id);
            }
        }
    }

    /**
     * ما قدّمه هذا الشخصُ ولم يُحسم — الأحدثُ أوّلاً.
     *
     * @return Builder<Approval>
     */
    public static function mine(User $u, ?int $limit = null): Builder
    {
        return Approval::query()->pending()->requestedBy((string) $u->id)->orderByDesc('created_at')->orderByDesc('id')
            ->when($limit, fn (Builder $q, int $n) => $q->limit($n));
    }

    // ── الانتهاء ──

    /**
     * ما تُفتح لهذا الشخص صفحتُه: صاحبُ الطلب المقيَّدُ بشركةٍ يتابعه من بوّابته ولا تُفتح له صفحةُ طلبٍ بلا شركة.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public static function opens(User $u, array $ids): array
    {
        if ($ids === [] || ! hub_can($u, 'approvals', 'v')) return [];

        return array_map('strval', hub_scope(Approval::query(), 'approvals', $u)->whereKey($ids)->pluck('id')->all());
    }

    /** يُسقط من قوائم «ينتظر قرارك» ما فات موعدُه ولم تُغلقه الجولةُ بعد */
    public static function alive(mixed $q): void
    {
        if (self::days() && SchemaCache::hasColumn('approvals', 'expires_at')) $q->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>=', now()));
    }

    public static function expired(Approval $a): bool
    {
        return $a->isPending() && ($at = self::deadline($a)) !== null && now()->greaterThan($at);
    }

    /** يُغلق المنتهيَ ويُخبر صاحبَه مرّةً — يُنادى والصفُّ مقفول */
    public static function expire(Approval $a): void
    {
        self::close($a, self::EXPIRED, null, null);
        if ($to = $a->requester()) {
            hub_notify($to, 'approval', 'انتهت مهلةُ طلبك ولم يُحسم: ' . $a->title . ' — قدّمه من جديد إن بقي مطلوباً', 'approvals', $a->id);
        }
    }

    /** ما فات موعدُه — من الجولة اليوميّة. والحسمُ لا ينتظرها: يفحص الموعدَ بنفسه */
    public static function expireDue(bool $dry = false): int
    {
        if (! SchemaCache::hasColumn('approvals', 'expires_at')) return 0;
        if (! self::days()) {
            // مطفأة: يُرفع الموعدُ عمّا خُتم به، وإلا أسقطت عودتُها دفعةً واحدةً كلَّ ما فات موعدُه وهي مطفأة
            if (! $dry) Approval::withTrashed()->pending()->whereNotNull('expires_at')->toBase()->update(['expires_at' => null]);

            return 0;
        }
        $ids = Approval::query()->pending()->whereNotNull('expires_at')->where('expires_at', '<', now())->orderBy('id')->pluck('id');
        if ($dry) return $ids->count();

        $n = 0;
        foreach ($ids as $id) {
            DB::transaction(function () use ($id, &$n) {
                $a = Approval::lockForUpdate()->find($id);
                if ($a && self::expired($a)) { self::expire($a); $n++; }
            });
        }

        return $n;
    }

    /** يومُه الأخير: يُذكَّر من ينتظر قرارَهم مرّةً واحدة */
    public static function lastDay(bool $dry = false): int
    {
        if (! self::days() || ! SchemaCache::hasColumn('approvals', 'expires_at')) return 0;
        $n = 0;
        foreach (Approval::query()->pending()->whereBetween('expires_at', [now(), BusinessDate::now()->endOfDay()])->orderBy('id')->pluck('id') as $id) {
            if (! $a = Approval::query()->find($id)) continue;
            // لكلِّ شخصٍ مرّةً لكلِّ مهلة (ومن أُعيد طلبُه يوماً يُذكَّر بمهلته الجديدة): من انضمّ إلى المنتظَرين بعد أوّل تذكيرٍ، ومن انقطع التذكيرُ قبله، يصله
            $told = HubNotification::query()->where('kind', self::LAST_DAY)->where('record_id', $id)->where('created_at', '>=', BusinessDate::now()->startOfDay())->pluck('user_id')->map(fn ($x) => (string) $x)->all();
            $left = array_values(array_diff(self::waitedOn($a), $told));
            if ($left === [] && $told !== []) continue;
            $n++;
            foreach ($dry ? [] : $left as $uid) {
                hub_notify($uid, self::LAST_DAY, 'طلبٌ ينتظر قرارك تنتهي مهلتُه اليوم: ' . $a->title, 'approvals', $a->id, ['repeat_key' => self::LAST_DAY . ':' . $a->id . ':' . $a->expires_at?->toDateString()]);
            }
        }

        return $n;
    }

    /** من يُنتظر قرارُهم في هذا الطلب — من الأشخاص الذين يبلغونه فعلاً @return list<string> */
    private static function waitedOn(Approval $a): array
    {
        if (ApprovalChain::ordered($a)) return ApprovalChain::waited($a);
        $ids = array_map('strval', $a->mod ? hub_approvers_for((string) $a->mod, $a->record_id) : array_intersect(hub_approvers(), self::named($a)));

        return array_values(array_filter($ids, fn (string $id) => ! TwoPeople::isOwn(User::query()->find($id), $a)));
    }

    /** @return list<string> */
    private static function named(Approval $a): array
    {
        return array_values(array_filter(array_map('strval', [$a->approver_id, ...(array) $a->chain])));
    }

    // ── السحبُ والاستبدال ──

    public static function withdraw(string $id, User $by, ?string $note = null): ApprovalResult
    {
        return self::attempt($id, $by, function (Approval $a) use ($by, $note) {
            if (! TwoPeople::isOwn($by, $a)) return self::no(ApprovalService::FORBIDDEN, 403, 'not_yours');
            if ($no = self::notOpen($a)) return $no;
            self::close($a, self::WITHDRAWN, $by, $note);

            return ApprovalResult::ok(ApprovalService::WITHDRAWN, $a, false, 'سُحب الطلب ولن يُنفَّذ');
        });
    }

    /**
     * الطلبُ الأحدثُ على السجل نفسِه والعملية نفسِها يحلّ محلَّ ما سبقه لصاحبه وهو معلّق.
     * يُنادى داخل معاملة التقديم بعد قفل السجل الهدف، فتقديمان متزامنان لا يتركان معلَّقين.
     */
    public static function supersede(Approval $new, User $by): ?Approval
    {
        if (! SchemaCache::hasColumn('approvals', 'payload_digest')) return null;
        // المعرّفاتُ أوّلاً ثم القفلُ بالمفتاح: قفلُ نتيجةِ بحثٍ يقفل ما مرّ به، فيتعطّل تقديمان على سجلّين مختلفين
        $ids = Approval::query()->pending()->where('mod', $new->mod)->where('record_id', $new->record_id)->where('op', $new->op)
            ->requestedBy((string) $by->id)->whereNotNull('payload_digest')->whereKeyNot($new->id)->orderBy('created_at')->orderBy('id')->pluck('id');
        $last = null;
        foreach ($ids as $id) {
            $a = Approval::lockForUpdate()->find($id);
            if (! $a?->isPending()) continue;
            $a->superseded_by = $new->id;
            self::close($a, self::SUPERSEDED, $by, null);
            $last = $a;
        }

        return $last;
    }

    /** يُطوى بلا قرار لأن سجلَّه تغيّر أو ذهب: يناديه مكتبُ السجلّ وهو يمسك قفلَه @param self::SUPERSEDED|self::WITHDRAWN $as */
    public static function fold(Approval $a, string $as, string $why): void
    {
        if ($a->isPending()) self::close($a, $as, self::whoever(), $why);
    }

    // ── استرجاعُ القرار ──

    public static function takeBack(string $id, User $by, ?string $reason): ApprovalResult
    {
        return self::attempt($id, $by, function (Approval $a) use ($by, $reason) {
            if ($no = self::whyNotTakenBack($a, $by)) return self::no(ApprovalService::NOT_REVERSIBLE, in_array($no, ['not_yours_to_take_back', 'not_active'], true) ? 403 : 422, $no);
            if (mb_strlen($why = trim((string) $reason)) < 3) return self::no(ApprovalService::NOT_REVERSIBLE, 422, 'reason_required');

            // في المتتابع يُسترجع آخرُ ما أُخذ وحدَه: خطوةٌ لم يوافق من بعدها، أو القرارُ الأخير
            [$was, $step, $turn] = [(string) $a->status, $a->isPending(), ApprovalChain::turn($a)];
            if (! $step) self::toPending($a);
            if ($step || $was === 'معتمد') ApprovalChain::giveBack($a);
            $a->save();
            ApprovalEvents::log($a, ApprovalEvents::TAKEN_BACK, $by, ['from' => $was, 'note' => $why] + (ApprovalChain::ordered($a) ? ['step' => ApprovalChain::step($a)] : []));
            // خطوةٌ: يُقال لمن كان الدورُ عنده. وقرارٌ: لصاحب الطلب
            $to = $step ? $turn : $a->requester();
            if ($told = $to && $to !== (string) $by->id) {
                hub_notify($to, 'approval', ($step ? 'استُرجعت الموافقةُ السابقةُ لدورك، فعاد الدورُ إلى صاحبها: ' : 'استُرجع القرارُ في طلبك وعاد إلى الانتظار: ') . $a->title . ' — السبب: ' . $why, 'approvals', $a->id);
            }
            if (ApprovalChain::turn($a) !== (string) $by->id) ApprovalChain::call($a, $by);

            return ApprovalResult::ok(ApprovalService::TAKEN_BACK, $a, false, $step ? 'استُرجعت الموافقة وعاد الدورُ إلى صاحب خطوتها' : 'استُرجع القرار وعاد الطلبُ إلى الانتظار' . ($told ? '، وأُبلغ صاحبُه' : ''));
        });
    }

    /** مفتاحُ السبب الذي يمنع استرجاعَ القرار، أو null إن جاز */
    public static function whyNotTakenBack(Approval $a, User $by): ?string
    {
        if ($a->closed_as) return 'closed';
        $step = $a->isPending() && ApprovalChain::ordered($a) ? ApprovalChain::lastBy($a) : null;     // خطوةٌ لم يوافق من بعدها أحد
        if ($step === null && ($a->isPending() || ! in_array($a->status, ['معتمد', 'مرفوض'], true))) return 'not_decided';
        if (self::expired($a)) return 'expired';
        if (! TwoPeople::isPerson($by)) return 'not_active';
        $mine = ($step ?? (string) $a->decided_by) === (string) $by->id && CompanyAuthority::approves($by, $a) && ! TwoPeople::blocks($by, $a)
            && hub_scope(DB::table('approvals')->where('id', $a->id), 'approvals', $by)->exists();
        if (! $mine && ! hub_is_owner($by)) return 'not_yours_to_take_back';
        if ($a->mod) return $a->status === 'معتمد' ? 'was_executed' : 'was_refused';
        if ($step === null && $a->decided_digest === null) return 'decided_before';     // لا سطرَ له في السيرة: إعادتُه تمحو من حسمه ومتى
        if (SignRequest::query()->where('link_module', 'approvals')->where('link_id', $a->id)->where('status', 'وُقّع')->exists()) return 'signed';
        if ($a->decided_at && Attachment::query()->where('module', 'approvals')->where('record_id', $a->id)->where('created_at', '>', $a->decided_at)->exists()) return 'papers_after';

        return null;
    }

    // ── الداخل ──

    /** صاحبُ الجلسة إن وُجد؛ والعملُ المجدولُ بلا صاحب */
    public static function whoever(): ?User
    {
        $u = auth()->user();

        return $u instanceof User ? $u : null;
    }

    /** تحت القفل، والمرفوضُ يُكتب في سيرة الطلب */
    private static function attempt(string $id, User $by, \Closure $do): ApprovalResult
    {
        $r = DB::transaction(fn () => $do(Approval::lockForUpdate()->findOrFail($id)));
        if ($r->status >= 400) ApprovalEvents::refused($id, $by, $r->reason);

        return $r;
    }

    private static function notOpen(Approval $a): ?ApprovalResult
    {
        if (self::expired($a)) { self::expire($a); return self::no(ApprovalService::EXPIRED, 422, 'expired'); }

        return $a->isPending() ? null : self::no(ApprovalService::ALREADY_DECIDED, 422, $a->closed_as ? 'closed' : 'already_decided');
    }

    private static function close(Approval $a, string $as, ?User $by, ?string $note): void
    {
        $was = (string) $a->status;
        $a->forceFill(['status' => self::CANCELLED, 'closed_as' => $as, 'closed_at' => now(), 'closed_by' => $by?->id,
            'closed_note' => filled($note) ? mb_substr(trim((string) $note), 0, 500) : null])->save();
        ApprovalEvents::log($a, $as, $by, ['from' => $was, 'note' => $note] + ($by ? [] : ['surface' => 'system']));
    }

    private static function toPending(Approval $a): void
    {
        $a->forceFill(['status' => self::PENDING, 'decided_by' => null, 'decided_at' => null, 'decision_note' => null, 'decided_digest' => null,
            'payload_digest' => ApprovalContent::digest($a), 'expires_at' => self::due()]);
    }

    private static function no(string $code, int $status, string $reason): ApprovalResult
    {
        return ApprovalResult::fail($code, $status, ApprovalWords::of($reason), $reason);
    }
}
