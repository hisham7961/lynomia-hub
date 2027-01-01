<?php

namespace App\Support\Group;

use App\Support\Metrics\Books\AccountKinds;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Consolidation/AccountClass.php
 *
 * بنودُ قوائم المجموعة: أنواعُ حسابات أودو كما هي، وما تزيده المجموعة، وثلاثةٌ تُحسب هنا. ولا ينتقل حسابٌ من الميزانية
 * إلى الدخل ولا منهما إلى حقوق الملكيّة: سعرُ ترجمته يتبع موضعَه.
 */
final class GroupLines
{
    public const PRIOR = 'prior_results';

    public const TRANSLATION = 'translation';

    public const ROUNDING = 'rounding';

    /** ما يُحسب ولا يُكتب فيه حساب */
    public const MADE = [self::PRIOR => 'نتائجُ ما قبل الفترة', self::TRANSLATION => 'فروقُ ترجمة العملة', self::ROUNDING => 'فرقُ تقريبٍ في الترجمة'];

    public const PLACES = ['assets' => 'الأصول', 'liabilities' => 'الالتزامات', 'equity' => 'حقوق الملكيّة', 'income' => 'الإيرادات', 'cost_of_sales' => 'تكلفة المبيعات', 'operating_expenses' => 'المصروفات'];

    /** ما تنتقل بينه الحساباتُ من المواضع */
    private const FAMILY = ['assets' => 'balance', 'liabilities' => 'balance', 'equity' => 'equity', 'income' => 'result', 'cost_of_sales' => 'result', 'operating_expenses' => 'result'];

    /** @var array<string, array{key: string, label: string, place: string}> */
    private array $all = [];

    /** @param list<array{key: string, label: string, place: string}> $own @param array<string, string> $accounts */
    public function __construct(array $own = [], private readonly array $accounts = [])
    {
        foreach (array_keys(self::PLACES) as $place) {
            foreach (AccountKinds::in($place) as $kind) $this->all[$kind] = ['key' => $kind, 'label' => AccountKinds::label($kind), 'place' => $place];
            foreach ($own as $l) if ($l['place'] === $place) $this->all[$l['key']] = $l;
            if ($place === 'equity') foreach (self::MADE as $k => $label) $this->all[$k] = ['key' => $k, 'label' => $label, 'place' => 'equity'];
        }
    }

    /** @return array<string, array{key: string, label: string, place: string}> بترتيب طباعتها */
    public function all(): array
    {
        return $this->all;
    }

    /** ما يُكتب فيه قيدٌ أو حساب @return array<string, array{key: string, label: string, place: string}> */
    public function open(): array
    {
        return array_diff_key($this->all, [self::TRANSLATION => 1, self::ROUNDING => 1]);
    }

    public function place(string $line): ?string
    {
        return $this->all[$line]['place'] ?? null;
    }

    /** بندُ حساب: ما قالته المجموعة، وإلا فنوعُه في أودو. null = لا يُعرف */
    public function of(string $account, ?string $kind): ?string
    {
        $said = $this->accounts[$account] ?? null;
        if ($said !== null && isset($this->all[$said]) && self::fits($kind, $this->all[$said]['place'])) return $said;

        return $said === null && isset($this->all[(string) $kind]) ? (string) $kind : null;
    }

    /** أيصحّ هذا الموضعُ لحسابٍ من هذا النوع؟ وما لا نوعَ له يوضع حيث يقول الإنسان */
    public static function fits(?string $kind, string $place): bool
    {
        $from = self::FAMILY[AccountKinds::place($kind)] ?? null;

        return isset(self::FAMILY[$place]) && ($from === null || $from === self::FAMILY[$place]);
    }

    public static function isResult(?string $place): bool
    {
        return (self::FAMILY[$place ?? ''] ?? '') === 'result';
    }

    public static function isBalance(?string $place): bool
    {
        return (self::FAMILY[$place ?? ''] ?? '') === 'balance';
    }
}
