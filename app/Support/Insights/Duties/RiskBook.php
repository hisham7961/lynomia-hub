<?php

namespace App\Support\Insights\Duties;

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

    public static function reads(User $u, string $companyId): bool
    {
        return hub_can($u, 'issues', 'v') && self::companies($u, [$companyId]) !== [];
    }

    /** @param list<string>|null $only @return list<string> */
    public static function companies(?User $u, ?array $only = null): array
    {
        if ($u === null || hub_is_client($u) || ! hub_can($u, 'issues', 'v')) return [];
        $mine = hub_company_ids($u);

        return \App\Support\Platform\CompanyFeatures::onlyEnabled(DutyBook::FEATURE, $only === null ? $mine : ($mine === null ? $only : array_values(array_intersect($only, $mine))));
    }

    /** @return list<array<string, mixed>> */
    private static function rows(Builder $q, string $companyId, ?User $u): array
    {
        // الشركةُ من السجلّ وإلا من مشروعه، كما يقرأ `RecordCompany`
        $rows = $q->where('kind', RiskClosure::RISK)->where(fn ($w) => $w->whereNull('status')->orWhereNotIn('status', RiskClosure::CLOSED))
            ->where(fn ($w) => $w->where('company_id', $companyId)->orWhere(fn ($n) => $n->whereNull('company_id')
                ->whereIn('project_id', DB::table('projects')->select('id')->where('company_id', $companyId))))->orderBy('id')->get();
        $hide = fn (string $f) => $u !== null && hub_field_mode($u, 'issues', $f) === 'hide';
        $out = [];
        foreach ($rows as $r) {
            $score = $hide('likelihood') || $hide('severity') ? null : hub_risk_score($r->likelihood, $r->severity);
            $amount = self::exposure($r);
            $seen = ! $hide('exposure');
            $review = filled($r->review_on) && ! $hide('reviewOn') ? substr((string) $r->review_on, 0, 10) : null;
            $noControls = ! $hide('controls') && blank($r->controls);
            $out[] = ['key' => 'issues:' . $r->id, 'module' => 'issues', 'id' => (string) $r->id, 'title' => $hide('title') ? 'خطرٌ عنوانُه محجوبٌ عنك' : (string) $r->title,
                'score' => $score['score'] ?? null, 'band' => $score['band'] ?? null, 'tone' => $score['tone'] ?? '',
                'likelihood' => $hide('likelihood') ? null : $r->likelihood, 'severity' => $hide('severity') ? null : $r->severity,
                'amount' => $seen ? $amount['amount'] : null, 'currency' => $seen && ! $hide('exposureCur') ? $amount['currency'] : null, 'amount_why' => $seen ? $amount['why'] : 'محجوبٌ عنك',
                'basis' => $hide('exposureBasis') ? null : ($r->exposure_basis ?: null), 'controls' => $hide('controls') ? null : ($r->controls ?: null),
                'owner_id' => $hide('assigneeId') ? null : ($r->assignee_id ?: null), 'review_on' => $review,
                'needs' => match (true) {
                    $review !== null && $review < today()->toDateString() => 'فات موعدُ مراجعته في ' . $review,
                    $score === null => $hide('likelihood') || $hide('severity') ? null : 'لم يُقيَّم: ينقصه الاحتمالُ أو الأثر',
                    $score['score'] >= self::HIGH && $noControls => 'درجتُه عاليةٌ ولا ضابطَ مكتوباً له',
                    $score['score'] >= self::HIGH && blank($r->assignee_id) && ! $hide('assigneeId') => 'درجتُه عاليةٌ ولا مسؤولَ عنه',
                    $review === null && ! $hide('reviewOn') => 'لا موعدَ لمراجعته',
                    default => null,
                },
                'late' => $review !== null && $review < today()->toDateString()];
            $x = array_key_last($out);
            // ما يُنبَّه عليه ويُسمّى في «هذا الأسبوع» ويُعدّ في المهمّة: تعريفٌ واحد
            $out[$x]['urgent'] = $out[$x]['late'] || ((int) $out[$x]['score'] >= self::HIGH && $out[$x]['needs'] !== null);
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
