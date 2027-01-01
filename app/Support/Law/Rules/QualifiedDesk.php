<?php

namespace App\Support\Law\Rules;

use App\Models\LawPack;
use App\Models\LawQualified;
use App\Models\LawRule;
use App\Models\LawRuleVersion;
use App\Models\User;
use App\Support\Law\Countries;
use App\Support\Law\Facts\FactShape;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\Digits;
use App\Support\Platform\TwoPeople;
use App\Support\Security\StepUp;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/QualifiedReviewers.php — من يراجع قواعدَ دولة: يسجّله غيرُه، برقم ترخيصه ومدّته */
final class QualifiedDesk
{
    public const AUDIT = 'مؤهَّل لمراجعة القواعد القانونية';

    /** @param array<string, mixed> $in */
    public static function record(User $by, array $in): LawQualified
    {
        abort_unless(RuleScope::approves($by), 403, 'يسجّل المؤهَّلين حاملُ إذن اعتماد القواعد');
        $s = fn (string $f, int $max) => hub_fit(trim(hub_str($in[$f] ?? null)) ?: null, $max);
        $day = fn (string $f) => trim(Digits::latin(hub_str($in[$f] ?? null)));
        $country = hub_str($in['country'] ?? null);
        [$title, $body, $no, $from, $to] = [$s('title', 120), $s('body', 200), $s('licence_no', 96), $day('from') ?: today()->toDateString(), $day('until')];
        $who = self::candidates($by)->firstWhere('id', hub_str($in['user'] ?? null));
        self::refuse(! isset(Countries::NAMES[$country]), 'country', 'اختر الدولة.');
        self::refuse($title === null, 'title', 'اكتب صفتَه، مثل: محامٍ مرخَّص.');
        self::refuse($body === null, 'body', 'اكتب الجهةَ التي رخّصته.');
        self::refuse($no === null, 'licence_no', 'اكتب رقمَ ترخيصه.');
        self::refuse(! FactShape::isDay($from) || ($to !== '' && (! FactShape::isDay($to) || $to < $from || $to < today()->toDateString())), 'until', 'اكتب مدّةً صحيحةً لم تنتهِ.');
        if ($who === null) throw ValidationException::withMessages(['user' => 'اختر شخصاً يقرأ القواعد. ولا يسجّل أحدٌ نفسَه.']);
        $one = TwoPeople::samePerson($by, [(string) $who->id]);
        self::refuse($one !== null, 'user', $one === null ? '' : ApprovalWords::of($one));

        return DB::transaction(function () use ($by, $who, $country, $title, $body, $no, $from, $to) {
            User::whereKey($who->id)->lockForUpdate()->value('id');
            self::refuse(LawQualified::whereNull('revoked_at')->where('country', $country)->where('user_id', $who->id)->where(fn ($w) => $w->whereNull('ends_on')->orWhereDate('ends_on', '>=', $from))->exists(), 'user', 'له تأهيلٌ مسجَّلٌ في هذه الدولة. اسحبه أولاً إن تغيّر.');
            StepUp::demand('action:law:qualify');
            $q = LawQualified::create(['user_id' => $who->id, 'country' => $country, 'title' => $title, 'body' => $body, 'licence_no' => $no, 'starts_on' => $from, 'ends_on' => $to ?: null, 'recorded_by' => $by->id]);
            hub_audit(self::AUDIT, null, null, "تسجيل {$who->name} لقواعد {$country}");

            return $q;
        });
    }

    /** ما وقّعه وما زال معتمداً يبقى يُقرأ، ويحتاج نظرَ مؤهَّلٍ غيرِه */
    public static function revoke(User $by, string $id, string $reason): LawQualified
    {
        abort_unless(RuleScope::approves($by), 403, 'يسحب التأهيلَ حاملُ إذن اعتماد القواعد');
        self::refuse(mb_strlen(trim($reason)) < 5, 'reason', 'اكتب السبب.');
        $q = LawQualified::findOrFail($id);
        $pack = LawPack::where('country', $q->country)->orderBy('id')->get()->get(0);
        $do = function () use ($by, $q, $reason, $pack) {
            $q = LawQualified::whereKey($q->id)->lockForUpdate()->firstOrFail();
            self::refuse($q->revoked_at !== null, 'reason', 'سُحب من قبل.');
            $q->update(['revoked_at' => now(), 'revoked_by' => $by->id, 'revoked_reason' => hub_fit(trim($reason), 500)]);
            if ($pack !== null) foreach (LawRuleVersion::query()->with('rule.pack')->where('state', 'active')->where('qualified_id', $q->id)->where(fn ($w) => $w->whereIn('rule_id', LawRule::where('pack_id', $pack->id)->select('id')))->oldest('id')->get() as $v) RuleDesk::flag($v, 'سُحب تأهيلُ من وقّعها.');
            hub_audit(self::AUDIT, null, null, 'سحب تأهيل ' . User::withTrashed()->whereKey($q->user_id)->value('name') . " لقواعد {$q->country}", ['reason' => hub_fit($reason, 300)]);

            return $q;
        };

        return $pack === null ? DB::transaction($do) : RuleDesk::locked($pack, $do);
    }

    /** من يُسجَّل: حسابٌ قائمٌ يقرأ القواعد، غيرُ من يسجّله @return Collection<int, User> */
    public static function candidates(User $by): Collection
    {
        return User::query()->with('role')->where('status', User::STATUS_ACTIVE)->whereKeyNot($by->id)->oldest('name')->oldest('id')->get()->filter(fn (User $u) => RuleScope::reads($u))->values()->toBase();
    }

    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
