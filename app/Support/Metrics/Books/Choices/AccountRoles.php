<?php

namespace App\Support\Metrics\Books\Choices;

use App\Support\Metrics\Books\AccountKinds;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Tax\HiddenTax;
use App\Support\Metrics\Unavailable;

/**
 * **حساباتُ المالك والقروض** — نوعُ الحساب في أودو لا يقول إن «التزاماً متداولاً» قرضٌ أو جاري شريك، فتدخل حركتُه التشغيلَ في
 * «حركة النقد». يقول محاسبٌ دورَه ويعتمده شخصٌ ثانٍ، فتنتقل إلى قسمها. والمجاميعُ لا تتبدّل.
 *
 * ولا يُقترح دورٌ من اسم الحساب. وما لا يبدّل رقماً هنا لم يُنقل: فوائدُ القروض، والإيرادُ المؤجَّل، وتقييمُ المخزون، ومجمعُ الإهلاك.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Business/AccountRoles.php
 */
final class AccountRoles implements Subject
{
    public const FEATURE = 'books.account_roles';

    /** الدورُ ⇒ [اسمُه، ما يدخل فيه، قسمُه في حركة النقد، أنواعُ الحسابات التي قد تحمله] */
    private const ROLES = [
        'owner_capital' => ['رأس مال الملّاك', 'ما دفعه الملّاكُ رأسَ مالٍ للشركة', 'financing', ['equity']],
        'owner_current' => ['الحساب الجاري لمالكٍ أو شريك', 'ما بين الشركة وأحد ملّاكها من مبالغَ متبادلةٍ في التعامل اليوميّ', 'financing', ['asset_current', 'asset_non_current', 'liability_current', 'liability_non_current', 'equity']],
        'owner_drawings' => ['مسحوبات المالك', 'ما سحبه المالكُ لاستعماله الخاصّ', 'financing', ['asset_current', 'asset_non_current', 'equity']],
        'dividends' => ['توزيعات الأرباح', 'أرباحٌ وُزّعت، أو أُعلن توزيعُها ولم تُدفع بعد', 'financing', ['liability_current', 'liability_non_current', 'equity', 'equity_retained']],
        'loan_received' => ['قرضٌ علينا', 'ما على الشركة لبنكٍ أو لمُقرضٍ آخر', 'financing', ['liability_current', 'liability_non_current', 'liability_credit_card']],
        'loan_given' => ['قرضٌ منحناه', 'ما أقرضته الشركةُ لموظفٍ أو لمنشأةٍ أخرى', 'investing', ['asset_current', 'asset_non_current']],
    ];

    public static function key(): string
    {
        return 'role';
    }

    public static function feature(): string
    {
        return self::FEATURE;
    }

    public static function names(): array
    {
        return array_map(fn (array $r) => $r[0], self::ROLES);
    }

    /** @return array<string, string> */
    public static function meanings(): array
    {
        return array_map(fn (array $r) => $r[1] . '. وحركتُه مع النقد في «' . AccountKinds::CASH_FLOW[$r[2]] . '»', self::ROLES);
    }

    public static function facts(object $row): string
    {
        return (string) ($row->kind ?? '');
    }

    public static function allowed(object $row): array
    {
        return array_keys(array_filter(self::ROLES, fn (array $r) => in_array((string) ($row->kind ?? ''), $r[3], true)));
    }

    /** @return array{0: string, 1: string} قسمُ الدور في حركة النقد واسمُه فيها */
    public static function cashFlow(string $role): array
    {
        return [self::ROLES[$role][2], self::ROLES[$role][0]];
    }

    /**
     * أتُعرض لهذا القارئ حساباتُ هذا الدور؟ رابطٌ أرسله غيرُه، أو فُتح بعد أن أُوقفت القدرةُ أو سقط الاعتماد، لا يُجاب بصفر.
     *
     * @return array{code: ?string, why: ?string, some: bool} `some` = منها ما حُجب عنه
     */
    public static function shown(Books $b, string $role): array
    {
        $is = fn (string $x) => $x === $role;
        $sure = array_filter(array_map(fn (object $r) => (string) $r->choice, Confirmed::of($b, self::class)), $is);
        $mine = array_filter(self::of($b), $is);

        return ['some' => count($mine) < count($sure)] + match (true) {
            ! Confirmed::on(self::class, $b->companyId) => ['code' => Unavailable::LINK_STALE, 'why' => 'أُوقف فصلُ حسابات المالك والقروض لهذه الشركة'],
            $sure === [] => ['code' => Unavailable::LINK_STALE, 'why' => 'لا حسابَ معتمداً له هذا الدورُ اليوم: استُبدل، أو تبدّل نوعُه في أودو'],
            $mine === [] => ['code' => Unavailable::TAX_HIDDEN, 'why' => null],
            default => ['code' => null, 'why' => null],
        };
    }

    /**
     * الأدوارُ المعتمدةُ التي تُفصل بها حركةُ النقد. ومن حُجبت عنه الضريبة لا يُفصل له حسابٌ من نوعٍ فيه حسابُ ضريبة: ما يبقى من
     * النوع بعد الفصل يقولها.
     *
     * @return array<string, string> «شركةُ المصدر:رقم الحساب» ⇒ الدور
     */
    public static function of(Books $b): array
    {
        return $b->once('account_roles', fn () => array_filter(array_map(fn (object $r) => (string) $r->choice, Confirmed::of($b, self::class)),
            fn (string $role, string $key) => isset(self::ROLES[$role]) && ! HiddenTax::folds($b, $b->ledger->kindOf($key)), ARRAY_FILTER_USE_BOTH));
    }
}
