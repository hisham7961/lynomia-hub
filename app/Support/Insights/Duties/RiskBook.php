<?php

namespace App\Support\Insights\Duties;

use App\Support\Platform\Modules\FieldMask;
use App\Models\Issue;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Risk/{RiskVocabulary,RiskMoney}.php
 *
 * **مخاطرُ شركةٍ من سجلّ «المشاكل والمخاطر» نفسِه**، بدرجته القائمة (`hub_risk_score`: الاحتمالُ في الأثر). والتعرّضُ مبلغٌ
 * بعملته حين يُعرف، وإلا فغيرُ معروف. لا يُجمع مبلغان بعملتين، ولا يُرتَّب خطرٌ بمبلغٍ لا يُقارن.
 */
final class RiskBook
{
    /** درجةٌ لا تُترك بلا ضابطٍ مكتوب */
    private const HIGH = 12;

    /** لمن حُجبت عنه الحالة، على كلِّ خطرٍ سواءً: السكوتُ في المغلق والنطقُ في المفتوح كان يقولها */
    public const DARK = 'حالتُه محجوبةٌ عنك: قد يكون مغلقاً، وقد يكون تأخّر';

    /** ولمن حُجب عنه موعدُ المراجعة، على المفتوح وحدَه: المغلقُ لا يتأخّر */
    public const NO_REVIEW = 'موعدُ مراجعته محجوبٌ عنك، وقد يكون فات';

    /** @return list<array<string, mixed>> المفتوحةُ بلا قارئ، الأعلى درجةً أوّلاً */
    public static function forCompany(string $companyId): array
    {
        return self::rows(DB::table('issues')->whereNull('deleted_at'), $companyId, null);
    }

    /** @return list<array<string, mixed>> */
    public static function forReader(User $u, string $companyId): array
    {
        if (! self::reads($u, $companyId)) return [];

        return self::rows(hub_scope(DB::table('issues')->whereNull('deleted_at'), 'issues', $u), $companyId, $u);
    }

    /** خطرٌ واحدٌ كما يراه هذا القارئ، ولو أُغلق: إغلاقُه لا يُخفي ما كُتب فيه @return array<string, mixed>|null */
    public static function one(User $u, string $companyId, string $id): ?array
    {
        if (! self::reads($u, $companyId)) return null;
        $r = self::rows(hub_scope(DB::table('issues')->whereNull('deleted_at'), 'issues', $u)->where('id', $id), $companyId, $u, true)[0] ?? null;
        if ($r !== null && $r['closed'] && self::closedBare($u, $companyId, $id) !== []) $r['needs'] = 'مغلقٌ بلا دليلٍ قائم. أسنِد دليلَه أو أعد فتحَه';

        return $r;
    }

    /**
     * مغلقٌ ولا دليلَ قائماً على زواله: أُغلق قبل التفعيل، أو سقط دليلُه بعد إغلاقه، أو عاد من نسخةٍ احتياطية. تُقال ولا
     * تُفتح من نفسها. وبلا قارئٍ لاستعادة النسخ.
     *
     * @return list<array{id: string, title: string}>
     */
    public static function closedBare(?User $u, string $companyId, ?string $only = null): array
    {
        if ($u !== null && (! self::reads($u, $companyId) || hub_field_mode($u, 'issues', 'status') === 'hide')) return [];
        $q = self::of($u === null ? Issue::query() : hub_scope(Issue::query(), 'issues', $u), $companyId)->whereIn('status', RiskClosure::CLOSED)->when($only !== null, fn ($w) => $w->whereKey($only))->orderBy('title')->orderBy('id');
        $rows = $q->get(['id', 'title', 'meta']);
        $proofs = Proof::of('issues', $rows->pluck('id')->map('strval')->all());
        $hide = $u !== null && hub_field_mode($u, 'issues', 'title') === 'hide';
        $out = [];
        foreach ($rows as $i) {
            /** @var Issue $i */
            $since = RiskClosure::reopened($i);
            if (array_filter($proofs[(string) $i->id], fn (array $p) => $p['stands'] && ($since === null || $p['added'] > $since)) !== []) continue;
            $out[] = ['id' => (string) $i->id, 'title' => $hide ? 'خطرٌ عنوانُه محجوبٌ عنك' : (string) $i->title];
        }

        return $out;
    }

    /**
     * مخاطرُ الشركة: من السجلّ وإلا من مشروعه، كما يقرأ `RecordCompany`
     *
     * @template Q of Builder|\Illuminate\Database\Eloquent\Builder<Issue>
     * @param  Q  $q
     * @return Q
     */
    private static function of($q, string $companyId)
    {
        return $q->where('kind', RiskClosure::RISK)->where(fn ($w) => $w->where('company_id', $companyId)->orWhere(fn ($n) => $n->whereNull('company_id')
            ->whereIn('project_id', DB::table('projects')->select('id')->where('company_id', $companyId))));
    }

    public static function reads(User $u, string $companyId): bool
    {
        return hub_can($u, 'issues', 'v') && self::companies($u, [$companyId]) !== [];
    }

    /** @param list<string>|null $only @return list<string> */
    public static function companies(?User $u, ?array $only = null): array
    {
        // القسمُ كلُّه من «النوع»: وجودُ سجلٍّ فيه يقوله. ومن حُجبت عنه الحالةُ يقرأ المفتوحَ والمغلقَ معاً (`rows`)، فلا يقولها وجودٌ ولا غياب
        if ($u === null || hub_is_client($u) || ! hub_can($u, 'issues', 'v') || FieldMask::hidden('issues', 'kind', $u)) return [];
        $mine = hub_company_ids($u);

        return \App\Support\Platform\CompanyFeatures::onlyEnabled(DutyBook::FEATURE, $only === null ? $mine : ($mine === null ? $only : array_values(array_intersect($only, $mine))));
    }

    /**
     * المفتوحةُ وحدَها، إلا سجلّاً يُسأل عنه بعينه. ومن حُجبت عنه الحالةُ يقرأ القائمةَ كلَّها: غيابُ خطرٍ منها كان يقول إنه أُغلق
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(Builder $q, string $companyId, ?User $u, bool $closed = false): array
    {
        $dark = $u !== null && hub_field_mode($u, 'issues', 'status') === 'hide';
        $rows = self::of($q, $companyId)->when(! $closed && ! $dark, fn ($n) => $n->where(fn ($w) => $w->whereNull('status')->orWhereNotIn('status', RiskClosure::CLOSED)))->orderBy('id')->get();
        $hide = fn (string $f) => $u !== null && hub_field_mode($u, 'issues', $f) === 'hide';
        $out = [];
        foreach ($rows as $r) {
            $score = $hide('likelihood') || $hide('severity') ? null : hub_risk_score($r->likelihood, $r->severity);
            $amount = self::exposure($r);
            $seen = ! $hide('exposure');
            $review = filled($r->review_on) && ! $hide('reviewOn') ? substr((string) $r->review_on, 0, 10) : null;
            $noControls = ! $hide('controls') && blank($r->controls);
            // المغلقُ لا يُطلب له شيءٌ من هذا، ولا يتأخّر
            $shut = in_array((string) $r->status, RiskClosure::CLOSED, true);
            $unseen = ! $shut && $hide('reviewOn');
            $out[] = ['key' => 'issues:' . $r->id, 'module' => 'issues', 'id' => (string) $r->id, 'title' => $hide('title') ? 'خطرٌ عنوانُه محجوبٌ عنك' : (string) $r->title,
                'score' => $score['score'] ?? null, 'score_hidden' => $hide('likelihood') || $hide('severity'), 'band' => $score['band'] ?? null, 'tone' => $score['tone'] ?? '',
                'likelihood' => $hide('likelihood') ? null : $r->likelihood, 'severity' => $hide('severity') ? null : $r->severity,
                'amount' => $seen ? $amount['amount'] : null, 'currency' => $seen && ! $hide('exposureCur') ? $amount['currency'] : null, 'amount_why' => $seen ? $amount['why'] : 'محجوبٌ عنك',
                'basis' => $hide('exposureBasis') ? null : ($r->exposure_basis ?: null), 'controls' => $hide('controls') ? null : ($r->controls ?: null),
                'owner_id' => $hide('assigneeId') ? null : ($r->assignee_id ?: null), 'owner_hidden' => $hide('assigneeId'), 'review_on' => $review, 'closed' => $dark ? null : $shut,
                'needs' => match (true) {
                    $dark, $shut => null,
                    $review !== null && $review < today()->toDateString() => 'فات موعدُ مراجعته في ' . $review,
                    $score === null => $hide('likelihood') || $hide('severity') ? null : 'لم يُقيَّم: ينقصه الاحتمالُ أو الأثر',
                    $score['score'] >= self::HIGH && $noControls => 'درجتُه عاليةٌ ولا ضابطَ مكتوباً له',
                    $score['score'] >= self::HIGH && blank($r->assignee_id) && ! $hide('assigneeId') => 'درجتُه عاليةٌ ولا مسؤولَ عنه',
                    $review === null && ! $hide('reviewOn') => 'لا موعدَ لمراجعته',
                    default => null,
                },
                // `null` = لا يُعرف لهذا القارئ، وسببُه في `hidden_note`
                'late' => $dark || $unseen ? null : ! $shut && $review !== null && $review < today()->toDateString(),
                'hidden_note' => $dark ? self::DARK : ($unseen ? self::NO_REVIEW : null)];
            $x = array_key_last($out);
            // ما يُنبَّه عليه ويُسمّى في «هذا الأسبوع» ويُعدّ في المهمّة: تعريفٌ واحد. ولا يُسمّى خطرٌ لمن حُجبت عنه حالتُه
            $out[$x]['urgent'] = $out[$x]['late'] === true || ((int) $out[$x]['score'] >= self::HIGH && $out[$x]['needs'] !== null);
        }
        usort($out, fn (array $a, array $b) => [-(int) $a['score'], $a['score'] === null, $a['review_on'] ?? '9999', $a['id']] <=> [-(int) $b['score'], $b['score'] === null, $b['review_on'] ?? '9999', $b['id']]);

        return $out;
    }

    /** @return array{amount: ?string, currency: ?string, why: ?string} */
    public static function exposure(object $r): array
    {
        if (! filled($r->exposure ?? null)) return ['amount' => null, 'currency' => null, 'why' => 'غير معروف'];
        if (blank($r->exposure_cur ?? null)) return ['amount' => null, 'currency' => null, 'why' => 'مبلغٌ بلا عملة'];

        return ['amount' => (string) BigDecimal::of((string) $r->exposure)->toScale(3, \Brick\Math\RoundingMode::HALF_UP), 'currency' => (string) $r->exposure_cur, 'why' => null];
    }

    /** ما يُقال مع المجموع لمن لا يعرف أيَّها أُغلق @param list<array<string, mixed>> $rows */
    public static function totalsNote(array $rows): ?string
    {
        return ($rows[0]['hidden_note'] ?? null) === self::DARK ? 'فيه ما قد يكون أُغلق: حالةُ المخاطر محجوبةٌ عنك' : null;
    }

    /** مجموعُ المعروف لكلِّ عملةٍ وحدَها، وعددُ ما لا يُعرف @param list<array<string, mixed>> $rows @return array{known: array<string, string>, unknown: int} */
    public static function totals(array $rows): array
    {
        $known = [];
        foreach ($rows as $r) {
            if ($r['amount'] === null || $r['currency'] === null) continue;
            $known[$r['currency']] = (string) BigDecimal::of($known[$r['currency']] ?? '0')->plus($r['amount'])->toScale(3);
        }
        ksort($known);

        return ['known' => $known, 'unknown' => count(array_filter($rows, fn (array $r) => $r['amount'] === null || $r['currency'] === null))];
    }
}
