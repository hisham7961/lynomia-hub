<?php

namespace App\Support\Metrics\Books\Choices;

use App\Models\Mirror\OdooCompany;
use App\Support\Metrics\Books\Books;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;

/** ما اختاره شخصٌ واعتمده ثانٍ. القراءةُ وحدَها: يكتبه `Insights\Books\Choices\ChoiceDesk` */
final class Confirmed
{
    public const TABLE = 'books_confirmed_choices';
    public const NONE = 'none';

    /** @param class-string<Subject> $subject */
    public static function on(string $subject, string $companyId): bool
    {
        return SchemaCache::hasTable(self::TABLE) && CompanyFeatures::onlyEnabled($subject::feature(), [$companyId]) !== [];
    }

    /**
     * المعتمدُ الساري: ما زال أودو يقول في صاحبه ما كان يقوله يومَ اختير.
     *
     * @param  class-string<Subject>  $subject
     * @return array<string, object> «شركةُ المصدر:الرقم في أودو» ⇒ صفُّه
     */
    public static function of(Books $b, string $subject): array
    {
        if (! self::on($subject, $b->companyId)) return [];
        $now = self::subjects($b, $subject);
        $out = [];
        foreach (self::rows($b, $subject, ['confirmed']) as $key => $said) {
            $r = $said[0];
            if (isset($now[$key]) && $subject::facts($now[$key]) === (string) $r->facts && in_array((string) $r->choice, $subject::allowed($now[$key]), true)) $out[$key] = $r;
        }

        return $out;
    }

    /** حساباتُ الدليل أو ضرائبُه كما هي في أودو الآن @param class-string<Subject> $subject @return array<string, object> */
    public static function subjects(Books $b, string $subject): array
    {
        if ($subject === AccountRoles::class) return $b->ledger->everyAccount();
        $out = [];
        foreach (DB::table('odoo_taxes')->whereIn('odoo_company_id', $b->ledger->sources->pluck('id')->all())->whereNull('removed_at')->orderBy('odoo_company_id')->orderBy('odoo_id')->get() as $t) $out["{$t->odoo_company_id}:{$t->odoo_id}"] = $t;

        return $out;
    }

    /**
     * كلُّ ما قيل، الأحدثُ أوّلاً.
     *
     * @param  class-string<Subject>  $subject
     * @param  list<string>  $states
     * @return array<string, list<object>>
     */
    public static function rows(Books $b, string $subject, array $states): array
    {
        $sources = [];
        foreach ($b->ledger->sources as $s) {
            /** @var OdooCompany $s */
            $sources[(string) $s->connection_id][] = (string) $s->id;
        }
        $known = self::subjects($b, $subject);
        $out = [];
        foreach ($sources === [] ? [] : DB::table(self::TABLE)->where('company_id', $b->companyId)->where('subject', $subject::key())->whereIn('connection_id', array_keys($sources))->whereIn('state', $states)
            ->orderByDesc('asked_at')->orderByDesc('id')->get() as $r) {
            // الحسابُ الواحدُ قد تتشاركه شركتان من الاتصال نفسِه: القولُ فيه يسري عليهما ما دامتا لهذه الشركة في Hub
            foreach ($sources[(string) $r->connection_id] as $id) if (isset($known["{$id}:{$r->subject_odoo_id}"])) $out["{$id}:{$r->subject_odoo_id}"][] = $r;
        }

        return $out;
    }
}
