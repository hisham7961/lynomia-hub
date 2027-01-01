<?php

namespace App\Support\Metrics\Books\Tax;

use App\Support\Metrics\Books\AccountBalance;
use App\Support\Metrics\Books\AccountKinds;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Ledger;
use App\Support\Metrics\Books\Window;
use App\Support\Metrics\Unavailable;
use Brick\Math\BigDecimal;

/**
 * **رصيدُ الضريبة لمن حُجبت عنه** (`fin.tax`) — قرارُ المالك: يُحجب في الدفاتر كما في المستندات.
 *
 * الأرصدةُ مجموعُها صفر، فمن رأى سائرَها جمعها فعرف المحجوب. فلا يُحذف سطرُ الضريبة وحدَه: تُجمع حساباتُ نوعه في سطرٍ
 * واحد، وتبقى المجاميعُ صحيحة. فإن لم يكن في النوع غيرُها حُجبت القائمة. وما لم يُقرأ اسمُ ضريبته بعدُ لا يُعرف حسابُه، فتُحجب.
 *
 * حسابُ الضريبة ما رُحّل إليه سطرُ ضريبة. وحساباتُ الإيراد والمصروف لا تُجمع: ضريبتُها فيها مخلوطةٌ لا رقمَ لها، وسطورُها تُغلق.
 */
final class HiddenTax
{
    /** @return array<string, array<int, true>>|null شركةُ المصدر ⇒ حساباتُ الضريبة. null = لا تُعرف بعد */
    private static function accounts(Books $b): ?array
    {
        return $b->once('hidden_tax', function () use ($b) {
            if (! RecordedTax::named($b)) return [null];
            $out = [];
            foreach ($b->ledger->sources as $s) {
                $out[(string) $s->id] = [];
                foreach (Ledger::posted($s)->whereNotNull('l.tax_odoo_id')->distinct()->orderBy('l.account_odoo_id')->pluck('l.account_odoo_id') as $id) $out[(string) $s->id][(int) $id] = true;
            }

            return [$out];
        })[0];
    }

    /** أنواعُ حسابات الضريبة في الميزانية @return array<string, true> */
    private static function kinds(Books $b): array
    {
        $out = [];
        foreach (self::accounts($b) ?? [] as $source => $ids) {
            foreach (array_keys($ids) as $id) {
                $kind = $b->ledger->account($source, $id ?: null)['kind'];
                if (! AccountKinds::isResult($kind)) $out[(string) $kind] = true;
            }
        }

        return $out;
    }

    /** أتُجمع حساباتُ هذا النوع لهذا القارئ لأن فيها ضريبةً محجوبة؟ وما دامت لا تُعرف فقد تكون في أيٍّ منها */
    public static function folds(Books $b, ?string $kind): bool
    {
        return ! $b->taxes && (self::accounts($b) === null || isset(self::kinds($b)[(string) $kind]));
    }

    /** نافذةُ قائمةِ أرصدة: تُحجب ما دامت حساباتُ الضريبة لا تُعرف */
    public static function window(Books $b, Window $w): Window
    {
        return $b->taxes || $w->stop !== null || self::accounts($b) !== null ? $w : self::stopped($w, 'لم يُعَد استيرادُ الدفتر بأسماء الضرائب بعد، فلا يُعرف حسابُها');
    }

    public static function stopped(Window $w, ?string $why = null): Window
    {
        return new Window(Unavailable::TAX_HIDDEN, $why, $w->range, $w->before, null, [], $w->through, $w->whole, $w->held);
    }

    /**
     * @param  list<AccountBalance>  $accounts
     * @param  bool  $columns  أتُعرض حركتُها أيضاً؟ عمودٌ لم يتحرّك فيه غيرُ الضريبة يقولها ولو كان لغيرها رصيد
     * @return list<AccountBalance>|null null = الضريبةُ وحدَها في نوعها فتُعرف من مجموعه
     */
    public static function fold(Books $b, array $accounts, bool $columns = false): ?array
    {
        if ($b->taxes || ($kinds = self::kinds($b)) === []) return $accounts;
        $tax = self::accounts($b) ?? [];
        $out = $sum = $beside = [];
        foreach ($accounts as $a) {
            $kind = (string) $a->kind;
            if (! isset($kinds[$kind])) {
                $out[] = $a;
                continue;
            }
            $sum[$kind] ??= [BigDecimal::zero(), BigDecimal::zero(), BigDecimal::zero()];
            foreach ([$a->opening, $a->debit, $a->credit] as $i => $v) $sum[$kind][$i] = $sum[$kind][$i]->plus($v);
            [$source, $id] = explode(':', $a->key, 2);
            $is = isset($tax[$source][(int) $id]);
            foreach ($columns ? [$a->closing(), $a->opening, $a->debit, $a->credit] : [$a->closing()] as $i => $v) if (! $v->isZero()) $beside[$kind][$i][$is ? 'tax' : 'other'] = true;
        }
        foreach ($sum as $kind => [$opening, $debit, $credit]) {
            foreach ($beside[$kind] ?? [] as $who) if (! isset($who['other'])) return null;
            $out[] = new AccountBalance("kind:{$kind}", '', null, AccountKinds::label($kind) . '، مجموعةً لأن فيها ضريبةً محجوبة', $kind === '' ? null : $kind, $opening, $debit, $credit);
        }

        return $out;
    }

    /** أحركةُ النقد من هذا النوع ضريبةٌ وحدَها؟ @param array<string, true> $others أنواعٌ تحرّك فيها غيرُ الضريبة */
    public static function alone(Books $b, string $kind, array $others): bool
    {
        if ($b->taxes || isset($others[$kind])) return false;
        // وما لا نعرف نوعَه يُجمع هناك في سطرٍ واحد بلا اسم
        foreach (array_keys(self::kinds($b)) as $k) if ((AccountKinds::known($k) ? $k : '') === $kind) return true;

        return false;
    }

    /** أفي حساباتٍ بلا موضعٍ حسابُ ضريبة؟ وما دامت لا تُعرف فقد يكون @param array<array-key, AccountBalance> $loose */
    public static function among(Books $b, array $loose): bool
    {
        if ($b->taxes || $loose === []) return false;
        if (($tax = self::accounts($b)) === null) return true;
        foreach ($loose as $a) {
            [$source, $id] = explode(':', $a->key, 2);
            if (isset($tax[$source][(int) $id])) return true;
        }

        return false;
    }

    public static function is(Books $b, string $source, ?int $account): bool
    {
        return ! $b->taxes && isset((self::accounts($b) ?? [])[$source][(int) $account]);
    }

    /**
     * سطورُ حسابٍ أو أقسامٍ: تُغلق إن كان فيها سطرُ ضريبة، أو كانت من نوعٍ جُمع.
     *
     * @param  list<string>|null  $kinds  أنواعُ القسم، و[''] لما لا موضعَ له
     */
    public static function closes(Books $b, ?string $account, ?array $kinds): bool
    {
        if ($b->taxes) return false;
        if (($tax = self::accounts($b)) === null) return true;
        $folded = self::kinds($b);
        if ($account !== null) {
            [$source, $id] = explode(':', $account, 2);

            return isset($tax[$source][(int) $id]) || isset($folded[(string) $b->ledger->account($source, (int) $id ?: null)['kind']]);
        }
        foreach ($tax as $source => $ids) {
            foreach (array_keys($ids) as $id) {
                $kind = $b->ledger->account($source, $id ?: null)['kind'];
                if (in_array(AccountKinds::known($kind) ? $kind : '', $kinds ?? [], true)) return true;
            }
        }

        return false;
    }
}
