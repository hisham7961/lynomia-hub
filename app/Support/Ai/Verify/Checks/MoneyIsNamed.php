<?php

namespace App\Support\Ai\Verify\Checks;

use App\Support\Ai\Verify\FigureCheck;
use App\Support\Money\CurrencyCode;

/**
 * كلُّ مبلغٍ معه عملتُه. والمبلغُ يُعرف ممّا قُرئ لا من شكله: رقمٌ لم يُقَس إلا بعملة. وتكفي عملةٌ واحدةٌ في السطر، أو في السطر الذي فوق قائمته.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Quality/Checks/MoneyIsNamed.php
 */
final class MoneyIsNamed implements Check
{
    /** أعمدةٌ عشريّةٌ بجنب عملةٍ وليست مالاً، في نتائج الأدوات المسجّلة. وصفوفُ الوحدات يقول سجلُّها أيُّ حقلٍ مال */
    private const NOT_MONEY = '/percent|share|rate|days|count|score|quantity|qty|hours|(?:^|_)(?:id|no|code|year)$/i';

    public function look(Made $made): ?array
    {
        $known = self::known($made->readings);
        $bare = $above = [];
        foreach (preg_split('/\R+/u', $made->text) ?: [] as $line) {
            $item = preg_match('/^\s*(?:[-*•▪–|]|\d{1,2}[.)])/u', $line) === 1;
            $named = FigureCheck::currenciesNamed($line);
            // رأسُ الجدول يُسمّي عملةَ ما تحته كسطر العنوان
            if (! $item || (str_contains($line, '|') && preg_match('/\d/u', $line) !== 1)) $above = $item ? [...$above, ...$named] : $named;
            $bare += $known->withoutCurrency($line, [...$named, ...$above]);
        }
        if ($bare === []) return null;
        $some = CheckList::some(array_map(fn ($n, array $in) => $n . ' (' . implode(' أو ', array_map(CurrencyCode::label(...), $in)) . ')', array_map(strval(...), array_keys($bare)), $bare), 4);

        return ['tell' => 'في مسودتك مبالغ بلا عملة: ' . $some . '. اكتب العملة مع كل مبلغ.', 'note' => 'مبالغ كُتبت بلا عملتها: ' . $some . '.'];
    }

    /** @param list<array<string, mixed>> $readings */
    private static function known(array $readings): FigureCheck
    {
        $known = new FigureCheck;
        foreach ($readings as $r) {
            $rows = (array) ($r['rows'] ?? []);
            $known->measured(isset($r['count']) ? (int) $r['count'] : count($rows));
            foreach ((array) ($r['measured'] ?? []) as $m) $known->measured((string) ($m['value'] ?? ''), is_string($m['currency'] ?? null) ? $m['currency'] : null);
            if (is_string($r['note'] ?? null)) $known->measuredIn($r['note']);
            $money = self::moneyOf($r);
            foreach ($rows as $row) {
                $code = is_string($row['currency'] ?? null) && preg_match('/^[A-Z]{3}$/', $row['currency']) === 1 ? $row['currency'] : null;
                foreach ((array) $row as $k => $v) {
                    // المالُ في Hub نصٌّ عشريّ، والعددُ عدد
                    if (is_int($v) || is_float($v)) $known->measured($v);
                    elseif (is_string($v)) is_numeric($v) ? $known->measured($v, ($money === null ? preg_match(self::NOT_MONEY, (string) $k) !== 1 : in_array($k, $money, true)) ? $code : null) : $known->measuredIn($v);
                }
            }
        }

        return $known;
    }

    /**
     * حقولُ المال في صفوف وحدة: هاتفُ الشركة ومدةُ العقد وأنويةُ الخادم أرقامٌ بجنب عملةٍ وليست مالاً. و`null`: نتيجةُ أداةٍ لا صفوفُ وحدة
     *
     * @param  array<string, mixed>  $r
     * @return list<string>|null
     */
    private static function moneyOf(array $r): ?array
    {
        if (isset($r['measured']) || ! is_string($r['module'] ?? null)) return null;

        return array_column(array_filter((array) (hub_mod($r['module'])['fields'] ?? []), fn (array $f) => (bool) ($f['money'] ?? false)), 'key');
    }
}
