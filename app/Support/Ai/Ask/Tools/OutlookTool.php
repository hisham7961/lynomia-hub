<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Insights\Planning\Outlook;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Metrics\Planning\Commitments;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;

/**
 * ما تشترك فيه أدواتُ «إلى أين نتجه». كلُّ رقمٍ متوقَّعٍ اسمُه يبدأ بـ«متوقَّع» وتعريفُه أساسُه، فلا يُقال كأنه حصل. وجوابٌ محفوظٌ لا يُفتح
 * لمن سُحب منه حقٌّ في مكوّنٍ من مكوّناته.
 */
abstract class OutlookTool implements AskTool
{
    protected const COMPANY = ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة'];
    protected const BASES = ['type' => 'string', 'enum' => [Basis::SALES, Basis::INCOME, Basis::EXPENSE, Basis::PROFIT], 'description' => 'المبيعات المؤكدة (وهي الافتراض)، أو إيراد الدفاتر، أو مصروفها، أو ربحها'];

    /** قاعدةُ القول، مع كلِّ جواب */
    protected const SAY = 'قل «نتوقع» لكلِّ رقمٍ اسمُه «متوقَّع»، ومعه مداه وأساسُه، ولا تجمعه مع ما حصل كأنه حصل.';

    public function modules(): array
    {
        return ['fin'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        return static::companies($u) === [] ? null : $this->describe();
    }

    public function run(User $u, array $args): AskToolResult
    {
        $companies = static::companies($u);
        $asked = trim((string) ($args['company'] ?? ''));
        $picked = $asked === '' ? $companies : array_filter($companies, fn (string $name, int|string $id) => $asked === (string) $id || mb_strtolower($asked) === mb_strtolower(trim($name)), ARRAY_FILTER_USE_BOTH);
        if (count($picked) !== 1) {
            return AskToolResult::ok(array_map(fn (string $name, int|string $id) => ['company' => $name, 'company_id' => (string) $id], $companies, array_keys($companies)), [], [],
                'لم تُقرأ أرقام: ' . ($asked === '' ? 'للقارئ أكثرُ من شركة' : 'لا شركةَ واحدةً بهذا الاسم في نطاقِه') . '. أعِد النداءَ بـ`company` من القائمة، أو اسأله أيَّها يريد.',
                false, ['companies' => array_map('strval', array_keys($companies)), 'needs' => []]);
        }
        $id = (string) array_key_first($picked);
        $o = Outlook::read($u, $id, ['basis' => $args['basis'] ?? ''] + $args);

        return $o === null ? AskToolResult::unavailable('هذا الرقمُ خارج ما يراه السائل') : $this->read($o, trim($picked[$id]));
    }

    public function check(array $args): ?string
    {
        return null;
    }

    /** `needs`: ما كُتب في الجواب — books · cash · budgets */
    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));
        if ($ids === [] || array_diff($ids, array_map('strval', array_keys(static::companies($u)))) !== []) return false;
        foreach ((array) ($seen['needs'] ?? ['?']) as $need) {
            $ok = match ($need) {
                'sales' => array_diff($ids, MirrorScope::hubCompanies($u, $ids)) === [],
                'books' => array_diff($ids, MirrorScope::areaCompanies(Books::AREA, $u, $ids)) === [],
                'cash' => Books::seesCash($u) && Commitments::missingRights($u) === [] && array_diff($ids, MirrorScope::areaCompanies(Books::AREA, $u, $ids)) === [],
                'budgets' => BudgetPlan::denied($u) === null && array_diff($ids, CompanyFeatures::onlyEnabled(Outlook::BUDGETS, $ids)) === [],
                default => false,
            };
            if (! $ok) return false;
        }

        return true;
    }

    /** @return array<string, string> */
    protected static function companies(User $u): array
    {
        $all = Outlook::companies($u);

        return array_intersect_key($all, array_flip(CompanyFeatures::onlyEnabled(Outlook::FORECAST, array_map('strval', array_keys($all)))));
    }

    /** @return array{description: string, properties: array<string, array<string, mixed>>} */
    abstract protected function describe(): array;

    /** @param array<string, mixed> $o من `Outlook::read` */
    abstract protected function read(array $o, string $company): AskToolResult;

    /** @param array<string, mixed> $o @param array<string, mixed> $q */
    protected static function link(array $o, array $q = []): string
    {
        return route('companyoutlook.index', ['company' => $o['company'], 'basis' => $o['basis']] + $q, false);
    }

    /** @param array<string, mixed> $o @return list<string> */
    protected static function reachNeeds(array $o): array
    {
        return [Basis::isBooks($o['basis']) ? 'books' : 'sales', ...($o['reach']['budget'] ? ['budgets'] : [])];
    }

    /** بساعته حيث تُعرف: بها وحدَها يُعرف تأخّرُ المصدر (`FigureAge`) @param array<string, mixed> $r */
    protected static function through(array $r): string
    {
        return (string) ($r['complete_through'] ?? $r['as_of']);
    }

    /** @param list<string> $words */
    protected static function note(array $words): string
    {
        return implode(' ', array_map(fn (string $w) => rtrim($w, '.') . '.', array_values(array_unique(array_filter($words)))));
    }
}
