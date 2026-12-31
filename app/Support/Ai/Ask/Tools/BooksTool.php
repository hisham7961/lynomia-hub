<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Insights\Books\BooksScreen;
use App\Support\Metrics\Books\Books;
use App\Support\Platform\BusinessDate;
use App\Support\Sources\MirrorScope;

/** ما تشترك فيه أدواتُ الدفاتر: بابُها، واختيارُ الشركة، وإعادةُ فحص الحقّ عند فتح جوابٍ محفوظ */
abstract class BooksTool implements AskTool
{
    protected const COMPANY = ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة'];

    public function modules(): array
    {
        return ['fin', 'entries', 'accounts2'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        return MirrorScope::areaCompanies(Books::AREA, $u) === [] ? null : $this->describe();
    }

    public function run(User $u, array $args): AskToolResult
    {
        $companies = BooksScreen::companies($u);
        $asked = trim((string) ($args['company'] ?? ''));
        $picked = $asked === '' ? $companies : array_filter($companies, fn (string $name, int|string $id) => $asked === (string) $id || mb_strtolower($asked) === mb_strtolower(trim($name)), ARRAY_FILTER_USE_BOTH);
        if (count($picked) !== 1) {
            return AskToolResult::ok(array_map(fn (string $name, int|string $id) => ['company' => $name, 'company_id' => (string) $id], $companies, array_keys($companies)), [], [],
                'لم تُقرأ أرقام: ' . ($asked === '' ? 'للقارئ أكثرُ من شركة' : 'لا شركةَ واحدةً بهذا الاسم في نطاقِه') . '. أعِد النداءَ بـ`company` من القائمة، أو اسأله أيَّها يريد.',
                false, ['companies' => array_map('strval', array_keys($companies)), 'names' => false, 'tax' => false]);
        }
        $id = (string) array_key_first($picked);

        return $this->read(Books::for($u, $id), $picked[$id], $args);
    }

    /** الشركاتُ نفسُها، ومن حُجبت عنه أسماءُ العملاء لا يفتح جواباً فيه أسماؤهم */
    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));

        return $ids !== [] && array_diff($ids, MirrorScope::areaCompanies(Books::AREA, $u)) === []
            && (($seen['names'] ?? true) === false || MirrorScope::seesCustomers($u));
    }

    /** @return array{description: string, properties: array<string, array<string, mixed>>} */
    abstract protected function describe(): array;

    /** @param array<string, mixed> $args */
    abstract protected function read(Books $b, string $company, array $args): AskToolResult;

    protected static function badDay(string $day, string $name): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return "تاريخٌ غيرُ صالحٍ في {$name} — YYYY-MM-DD";

        return $day > BusinessDate::today() ? "`{$name}` في المستقبل" : null;
    }

    /** ما يُقال مع كلِّ جواب: الشركةُ والتعريفُ وما لا يتوازن وما ينقص @param array<string, mixed> $a */
    protected static function note(string $company, array $a, string ...$more): string
    {
        return implode(' ', array_filter(['الشركة: ' . trim($company) . '.', 'التعريف: ' . $a['definition'] . '.', ...array_column((array) ($a['gaps'] ?? []), 'text'), ...array_map('strval', (array) $a['notes']), ...$more]));
    }
}
