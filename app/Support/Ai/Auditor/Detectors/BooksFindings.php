<?php

namespace App\Support\Ai\Auditor\Detectors;

use App\Models\AiFinding;
use App\Models\User;
use App\Support\Ai\Auditor\Detector;
use App\Support\Insights\Books\BooksWatch;
use App\Support\Metrics\Books\Books;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\DB;

/**
 * **ما رصده راصدُ الدفاتر، ملاحظةً عند المدقّق** (C-034) — فتصل «اسأل» (`hub_findings`) كبقيّة ملاحظاته.
 *
 * لا يعيد الحساب: يقرأ تنبيهاتِ `BooksWatch` القائمة، فما بقي هناك بقي هنا، وما أُغلق أُغلق. والمجهولُ يُبقيها هناك على حالها.
 * والنصُّ نصُّ التنبيه: بلا مبالغ ولا أسماء أطراف. ولا يراها إلا من يقرأ دفاترَ تلك الشركة (`seenBy`)، والماليةُ شرطُها.
 */
final class BooksFindings implements Detector
{
    public const KEY = 'books';

    private bool $complete = true;

    public function key(): string
    {
        return self::KEY;
    }

    public function source(): string
    {
        return 'rule';
    }

    public function label(): string
    {
        return 'ملاحظةٌ على الدفاتر';
    }

    public function complete(): bool
    {
        return $this->complete;
    }

    public function detect(User $auditor): array
    {
        // قبل هجرة التنبيهات لا يُعرف شيء، فلا يُغلق شيء
        $this->complete = hub_has_col('alert_instances', 'episode');
        if (! $this->complete) return [];

        $out = [];
        foreach (DB::table('alert_instances')->whereNull('rule_id')->where('domain', BooksWatch::DOMAIN)->where('status', '!=', 'resolved')->whereNotNull('company_id')
            ->orderBy('id')->get(['dedup_key', 'company_id', 'title', 'body', 'severity', 'module', 'shown_fields', 'link', 'episode']) as $a) {
            $company = (string) $a->company_id;
            $module = (string) ($a->module ?: 'entries');
            $out[] = [
                'severity' => in_array($a->severity, ['high', 'critical'], true) ? 'high' : 'medium',
                'subject_module' => 'companies', 'subject_id' => $company, 'company_id' => $company,
                'evidence' => [['module' => 'companies', 'id' => $company]],
                'fields' => ['fin' => ['total', 'amount'], $module => array_values(array_filter(explode(',', (string) $a->shown_fields)))],
                'summary' => (string) $a->title, 'suggestion' => (string) $a->body,
                'draft' => ['link' => $a->link],
                'input' => [$a->dedup_key, $a->episode, $a->title],
                'identity' => [(string) $a->dedup_key],
            ];
        }

        return $out;
    }

    /** أيقرأ دفاترَ هذه الشركة الآن (والماليةُ أوّلُ شروطها)، ووحدةَ الملاحظة وما كُتب منها؟ */
    public static function seenBy(User $u, AiFinding $f): bool
    {
        if (MirrorScope::areaCompanies(Books::AREA, $u, [(string) $f->company_id]) === []) return false;
        foreach ((array) $f->fields as $module => $keys) {
            if (! hub_can($u, (string) $module, 'v')) return false;
            foreach ((array) $keys as $k) if (hub_field_mode($u, (string) $module, (string) $k) === 'hide') return false;
        }

        return true;
    }
}
