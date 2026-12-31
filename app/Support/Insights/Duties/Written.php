<?php

namespace App\Support\Insights\Duties;

use App\Models\Policy;
use App\Models\PolicyAck;
use App\Models\User;
use App\Models\WrittenVersion;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/{Written/*,Procedures/Writing}.php
 *
 * **نسخُ إجراء العمل وخطّة الاستمرارية** فوق سجلّ «السياسات»: مسودةٌ ⇒ بانتظار الاعتماد ⇒ نافذة ⇒ حلّت محلَّها نسخة.
 * من كتب حرفاً في النسخة لا يعتمدها، إلا المالكَ باستثناءٍ مسجَّل. والاعتمادُ يكتب نصَّ السياسة ورقمَها، فيعمل إقرارُ
 * القراءة القائم (`hub_ack_reset`) كما هو، والرقمُ لم يُستعمل من قبل فلا يصير إقرارٌ على نصٍّ قديم إقراراً على الجديد.
 *
 * وتعديلُ النصّ أو الرقم أو السريان من أيّ بابٍ آخر يُردّ (`guard`، من `Policy::save`)، ولو كانت «سارية» قبل التفعيل بلا
 * نسخةٍ معتمدة: تُعرض «لم تُعتمد بشخصين بعد» حتى تُكتب لها نسخة.
 */
final class Written
{
    public const PROCEDURE = 'إجراء عمل';

    public const PLAN = 'خطة استمرارية';

    /** التصنيفُ ⇒ القدرةُ التي تحكمه */
    public const KINDS = [self::PROCEDURE => DutyBook::FEATURE, self::PLAN => 'continuity.plans'];

    public const STATES = ['draft' => 'مسودة', 'waiting' => 'بانتظار الاعتماد', 'in_force' => 'نافذة', 'replaced' => 'حلّت محلَّها نسخة أحدث'];

    public const AUDIT_ACTION = 'نسخة مكتوبة';

    private const IN_FORCE = 'سارية';

    /** ما كُتب «سارية» ولا نسخةَ معتمدةً وراءه */
    public const CLAIMED = 'لم تُعتمد بشخصين بعد';

    /** ما لا يكتبه إلا الاعتماد */
    private const FIXED = ['body', 'ver', 'eff_date', 'cat', 'company_id'];

    /** الاعتمادُ وحدَه يكتب النصَّ والسريان */
    private static bool $approving = false;

    public static function governed(Policy $p): bool
    {
        foreach (array_filter([(string) $p->cat, (string) $p->getOriginal('cat')]) as $cat) {
            foreach (array_filter([$p->company_id, $p->getOriginal('company_id')]) as $company) {
                if (isset(self::KINDS[$cat]) && CompanyFeatures::on(self::KINDS[$cat], (string) $company)) return true;
            }
        }

        return false;
    }

    /** من بابِ الحفظ العامّ: النصُّ والرقمُ والسريانُ لا تتغيّر إلا باعتماد نسخة */
    public static function guard(Policy $p): void
    {
        if (self::$approving || ! $p->isDirty([...self::FIXED, 'status']) || ! self::governed($p)) return;
        $no = fn (string $k, string $says) => throw ValidationException::withMessages([$k => $says]);
        $has = $p->exists && self::versions($p)->isNotEmpty();
        $was = $p->exists && (string) $p->getOriginal('status') === self::IN_FORCE;
        $touched = array_values(array_intersect(self::FIXED, array_keys($p->getDirty())));
        if ($has && $touched !== []) $no($touched[0], 'لهذا السجلّ نسخٌ معتمَدة. اكتب نسخةً جديدةً من صفحته ليعتمدها شخصٌ آخر.');
        if ($was && $touched !== []) $no($touched[0], '«' . $p->cat . '» مكتوبٌ «سارية». نصُّه ورقمُه يتغيّران بنسخةٍ جديدةٍ من صفحته يعتمدها شخصٌ آخر.');
        if (! $p->isDirty('status')) return;
        $live = $has && self::inForce($p) !== null;
        if ((string) $p->status === self::IN_FORCE && ! $live) $no('status', '«' . $p->cat . '» يسري باعتماد نسخةٍ من شخصٍ غير كاتبها، من صفحة السجلّ.');
        if ($was && $live && ! self::mayStop(auth()->user())) $no('status', 'إيقافُ ما اعتُمد لمن يملك صلاحيةَ الاعتماد.');
    }

    /** من لا يعتمد لا يحذف المعتمد */
    public static function guardDelete(Policy $p): void
    {
        if (auth()->user() === null || ! self::governed($p) || self::inForce($p) === null || self::mayStop(auth()->user())) return;

        throw ValidationException::withMessages(['status' => 'له نسخةٌ معتمدةٌ نافذة. يحذفه من يملك صلاحيةَ الاعتماد.']);
    }

    /** سجلّاتٌ نصُّها أو رقمُها غيرُ نسختها المعتمدة: لا يقع من بابٍ في Hub، ويقع من نسخةٍ احتياطيةٍ تُستعاد @return list<string> عناوينُها */
    public static function drifted(): array
    {
        $out = [];
        foreach (WrittenVersion::where('module', Policy::MODULE)->where('state', 'in_force')->orderBy('id')->lazy(100) as $v) {
            $p = Policy::query()->find($v->record_id);
            if ($p !== null && self::governed($p) && ((string) $p->body !== (string) $v->body || (string) $p->ver !== $v->number . '.0')) $out[] = (string) $p->title;
        }

        return $out;
    }

    private static function mayStop(?User $u): bool
    {
        return $u !== null && (hub_can($u, 'policies', 'approve') || hub_approver($u));
    }

    /** مكتوبةٌ «سارية» بلا نسخةٍ معتمدة، من هذه السجلّات @param iterable<Policy> $rows @return array<string, true> */
    public static function claimed(iterable $rows): array
    {
        $ids = [];
        foreach ($rows as $p) if ((string) $p->status === self::IN_FORCE && self::governed($p)) $ids[(string) $p->getKey()] = true;

        return $ids === [] ? [] : array_diff_key($ids, array_flip(WrittenVersion::where('module', Policy::MODULE)->whereIn('record_id', array_keys($ids))->where('state', 'in_force')->pluck('record_id')->map('strval')->all()));
    }

    /** رقمٌ لم يحمله نصٌّ سابق: لا نسخةٌ هنا، ولا ما كُتب في السجلّ، ولا ما أقرّ به أحد @param \Illuminate\Support\Collection<int, WrittenVersion> $all */
    private static function nextNumber(Policy $p, $all): int
    {
        $used = PolicyAck::withTrashed()->where(fn ($q) => $q->where('record_id', $p->getKey())->orWhere('policy_id', $p->getKey()))->whereNotNull('ver')->distinct()->pluck('ver')->map('strval')->all();
        // رقمُ سجلٍّ لم يُكتب له نصٌّ ولم يسرِ لم يقرأه أحد
        if (filled($p->ver) && (filled($p->body) || (string) $p->status === self::IN_FORCE)) $used[] = (string) $p->ver;
        $top = (int) $all->max('number');
        foreach ($used as $v) if (preg_match('/\d+/', $v, $m) === 1 && strlen($m[0]) <= 3) $top = max($top, (int) $m[0]);

        return $top + 1;
    }

    /** @return \Illuminate\Support\Collection<int, WrittenVersion> الأحدثُ أوّلاً */
    public static function versions(Policy $p)
    {
        return WrittenVersion::where('module', Policy::MODULE)->where('record_id', $p->getKey())->orderByDesc('number')->orderBy('id')->get();
    }

    public static function newest(Policy $p): ?WrittenVersion
    {
        return WrittenVersion::where('module', Policy::MODULE)->where('record_id', $p->getKey())->orderByDesc('number')->orderBy('id')->first();
    }

    public static function inForce(Policy $p): ?WrittenVersion
    {
        return self::versions($p)->firstWhere('state', 'in_force');
    }

    public static function mayWrite(?User $u, Policy $p): bool
    {
        return $u !== null && self::governed($p) && hub_can($u, 'policies', 'e') && hub_field_mode($u, 'policies', 'body') === ''
            && hub_scope(Policy::query(), 'policies', $u)->whereKey($p->getKey())->exists();
    }

    public static function mayApprove(?User $u, Policy $p, WrittenVersion $v): bool
    {
        return $u !== null && $v->state === 'waiting' && TwoPeople::isPerson($u) && ! hub_is_client($u) && self::governed($p)
            && (hub_can($u, 'policies', 'approve') || hub_approver($u)) && hub_can($u, 'policies', 'v') && hub_field_mode($u, 'policies', 'body') !== 'hide'
            && hub_scope(Policy::query(), 'policies', $u)->whereKey($p->getKey())->exists()
            && (! self::wrote($u, $v) || hub_is_owner($u));
    }

    /** ما يمنع من يقرّر من **اعتمادها**: حسابُه وحسابُ من كتبها لشخصٍ واحد. وله أن يعيدها إلى كاتبها */
    public static function whyNotApprove(User $u, WrittenVersion $v): ?string
    {
        return ($one = TwoPeople::oneOf($u, self::writers($v))) === null ? null : ApprovalWords::of($one);
    }

    public static function wrote(User $u, WrittenVersion $v): bool
    {
        return in_array((string) $u->id, self::writers($v), true);
    }

    /** @return list<string> */
    private static function writers(WrittenVersion $v): array
    {
        return array_values(array_map('strval', array_filter([...(array) $v->writers, $v->sent_by])));
    }

    /**
     * يكتب المسودةَ القائمةَ أو يبدأ نسخةً جديدة. وتعديلُ ما ينتظر الاعتماد يعيده مسودة.
     *
     * @param  array{body: string, changed?: ?string, facts?: array<string, mixed>, seen?: ?string}  $in
     */
    public static function write(User $u, Policy $p, array $in): WrittenVersion
    {
        abort_unless(self::mayWrite($u, $p), 403, 'كتابةُ النسخ لمن يملك تعديلَ السياسات');

        return DB::transaction(function () use ($u, $p, $in) {
            self::lock($p);
            $all = self::versions($p);
            $open = $all->first(fn (WrittenVersion $v) => in_array($v->state, ['draft', 'waiting'], true));
            $row = ['body' => $in['body'], 'changed' => filled($in['changed'] ?? null) ? mb_substr(trim((string) $in['changed']), 0, 500) : null, 'state' => 'draft'];
            if (array_key_exists('facts', $in)) $row['facts'] = $in['facts'];
            if ($open !== null) {
                self::sameAs($open, $in['seen'] ?? null);
                $open->update($row + ['writers' => array_values(array_unique([...(array) $open->writers, (string) $u->id])), 'sent_by' => null, 'sent_at' => null]);
            } else {
                $open = WrittenVersion::create($row + ['module' => Policy::MODULE, 'record_id' => (string) $p->getKey(), 'company_id' => $p->company_id,
                    'number' => self::nextNumber($p->refresh(), $all), 'writers' => [(string) $u->id]]);
            }
            self::audit($p, 'كتابة', $open);

            return $open->refresh();
        });
    }

    public static function send(User $u, Policy $p): WrittenVersion
    {
        abort_unless(self::mayWrite($u, $p), 403);

        return DB::transaction(function () use ($u, $p) {
            self::lock($p);
            $v = self::versions($p)->firstWhere('state', 'draft') ?? abort(422, 'لا مسودةَ تُرسل');
            if (($lacks = self::lacks($p, $v)) !== []) throw ValidationException::withMessages(['version' => implode(' ', $lacks)]);
            $v->update(['state' => 'waiting', 'sent_by' => $u->id, 'sent_at' => now(), 'returned_why' => null]);
            self::audit($p, 'إرسال للاعتماد', $v);

            return $v;
        });
    }

    public static function approve(User $u, Policy $p, ?string $seen): WrittenVersion
    {
        return DB::transaction(function () use ($u, $p, $seen) {
            self::lock($p);
            $all = self::versions($p);
            $v = $all->firstWhere('state', 'waiting') ?? abort(422, 'لا نسخةَ تنتظر الاعتماد');
            abort_unless(self::mayApprove($u, $p, $v), 403, self::wrote($u, $v) ? 'كاتبُ النسخة لا يعتمدها. يعتمدها شخصٌ آخر أو المالك.' : 'اعتمادُ النسخ يحتاج صلاحيةَ الاعتماد');
            abort_if(($no = self::whyNotApprove($u, $v)) !== null, 403, (string) $no);
            self::sameAs($v, $seen);
            foreach ($all->where('state', 'in_force') as $old) $old->update(['state' => 'replaced']);
            $own = self::wrote($u, $v);
            $v->update(['state' => 'in_force', 'approved_by' => $u->id, 'approved_at' => now(), 'owner_exception' => $own]);
            self::$approving = true;
            try {
                $p->refresh()->update(['body' => $v->body, 'ver' => $v->number . '.0', 'status' => self::IN_FORCE, 'eff_date' => today()]);
            } finally {
                self::$approving = false;
            }
            self::audit($p, 'اعتماد', $v);
            if ($own) hub_audit(TwoPeople::AUDIT_OWNER_SELF, 'policies', (string) $p->getKey(), (string) $p->title, ['reason' => 'اعتمد المالكُ نسخةً كتبها', 'after' => ['version' => $v->number]]);

            return $v;
        });
    }

    public static function giveBack(User $u, Policy $p, string $why): WrittenVersion
    {
        return DB::transaction(function () use ($u, $p, $why) {
            self::lock($p);
            $v = self::versions($p)->firstWhere('state', 'waiting') ?? abort(422, 'لا نسخةَ تنتظر الاعتماد');
            abort_unless(self::mayApprove($u, $p, $v), 403);
            $v->update(['state' => 'draft', 'returned_why' => mb_substr(trim($why), 0, 500), 'sent_by' => null, 'sent_at' => null]);
            self::audit($p, 'إعادة للكاتب', $v);

            return $v;
        });
    }

    /** ما ينقص النسخةَ قبل إرسالها @return list<string> */
    public static function lacks(Policy $p, WrittenVersion $v): array
    {
        $f = (array) $v->facts;

        return array_values(array_filter([
            blank($v->body) ? 'اكتب النصّ.' : null,
            $p->cat === self::PLAN && blank($f['covers'] ?? null) ? 'اكتب ما الذي تغطّيه الخطّة.' : null,
            $p->cat === self::PLAN && ($f['rto_hours'] ?? null) === null ? 'اكتب زمنَ التعافي المستهدف.' : null,
            $p->cat === self::PLAN && ($f['every_days'] ?? null) === null ? 'اكتب كلَّ كم يومٍ تُتمرَّن.' : null,
        ]));
    }

    private static function lock(Policy $p): void
    {
        DB::table('policies')->where('id', $p->getKey())->lockForUpdate()->value('id');
    }

    private static function sameAs(WrittenVersion $v, ?string $seen): void
    {
        if ($seen === null || ! hash_equals($v->seen(), $seen)) throw ValidationException::withMessages(['version' => 'تغيّرت النسخةُ بعد أن فتحتَ الصفحة. أعد فتحَها واقرأ ما تغيّر.']);
    }

    private static function audit(Policy $p, string $what, WrittenVersion $v): void
    {
        hub_audit(self::AUDIT_ACTION, 'policies', (string) $p->getKey(), "{$what}: {$p->title}", ['after' => ['version' => $v->number, 'state' => $v->state]]);
    }
}
