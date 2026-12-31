<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Insights\Books\BooksScreen;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use Brick\Math\BigDecimal;

/** **«كم ربحنا في الدفاتر؟»** — قائمةُ الدخل ومقابلُها، والحساباتُ الأكثرُ تغيّراً. كلُّ رقمٍ من `Statements::profit`، وهو رقمُ الشاشة */
final class BooksProfitTool extends BooksTool
{
    private const PERIODS = ['month', 'last_month', 'days30', 'quarter', 'year'];

    /** تحت سقف صفوف الأداة */
    private const ACCOUNTS = 12;

    private const NOTE = 'الصفوفُ حساباتٌ رتّبها مقدارُ تغيّرها، وليست كلَّ الحسابات. والتغيّرُ في حسابٍ يقول أين وقع لا لماذا: '
        . 'السببُ خارجَ الدفتر فرضيّةٌ تُسمّى فرضيّة، بلا أرقام. وسمِّ الرقمَ «الربح في الدفاتر» لا «الأرباح».';

    public function key(): string
    {
        return 'hub_books_profit';
    }

    protected function describe(): array
    {
        return [
            'description' => 'الربحُ في دفاتر شركةٍ كما رُحّلت في أودو: الإيرادُ والتكلفةُ والمصروفاتُ والربح، مقابلَ فترةٍ مماثلة، والحساباتُ الأكثرُ تغيّراً. '
                . '**استعملها لكلِّ سؤالٍ عن الربح أو الخسارة أو المصروفات في الدفاتر، ولـ«إيراد الشهر مقارنةً بالسابق»: المجموعان وفرقُهما محسوبان.** بلا فترةٍ تقرأ الشهرَ الماضي كاملاً. و`year` هي السنةُ الماليّة حتى أمس.',
            'properties' => ['period' => ['type' => 'string', 'enum' => self::PERIODS], 'from' => ['type' => 'string', 'description' => 'YYYY-MM-DD — ومعه `to`، بدلَ `period`'], 'to' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                'comparison' => ['type' => 'string', 'enum' => array_keys(DateRange::MODES)], 'company' => self::COMPANY],
        ];
    }

    public function check(array $args): ?string
    {
        if (isset($args['from']) !== isset($args['to'])) return '`from` و`to` معاً أو لا هذا ولا ذاك';
        if (! isset($args['from'])) return null;
        if (isset($args['period'])) return 'إمّا `period` وإمّا `from` و`to`';
        if (($bad = self::badDay($args['from'], 'from') ?? self::badDay($args['to'], 'to')) !== null) return $bad;

        return $args['from'] > $args['to'] ? '`from` بعد `to`' : self::refused($args['from'], $args['to']);
    }

    /** ما ترفضه الشاشةُ من فترةٍ ترفضه الأداة، ولا تجيب عن فترةٍ غيرِها. والشركةُ لا تدخل هذا الفحص */
    private static function refused(string $from, string $to): ?string
    {
        return BooksScreen::filters(['period' => 'custom', 'from' => $from, 'to' => $to], ['' => ''])['bad'] ?? null;
    }

    protected function read(Books $b, string $company, array $args): AskToolResult
    {
        $pick = BooksScreen::filters(['company' => $b->companyId, 'compare' => $args['comparison'] ?? DateRange::PREVIOUS, 'period' => isset($args['from']) ? 'custom' : ($args['period'] ?? 'last_month'),
            'from' => $args['from'] ?? '', 'to' => $args['to'] ?? ''], [$b->companyId => $company]);
        if ($pick === null) return AskToolResult::unavailable('الرقمُ غيرُ متاح');
        if ($pick['bad'] !== null) return AskToolResult::unavailable('لم تُقرأ أرقام: ' . $pick['bad']);
        $p = Statements::profit($b, $pick['range'], $pick['f']['compare']);
        if (! isset($p['figures'])) return AskToolResult::unavailable((string) ($p['reason'] ?? 'الرقمُ غيرُ متاح'));

        $rows = [];
        foreach ($p['lines'] as $l) {
            if ($l['level'] !== 'account' || $l['amounts'] === null) continue;
            [$now, $was] = [$l['amounts']['amount'], $l['amounts']['previous']];
            $rows[] = ['account' => trim(($l['code'] ?? '') . ' ' . $l['label']), 'current' => $now, 'previous' => $was, 'delta' => $now === null || $was === null ? null : $b->text(BigDecimal::of($now)->minus($was)), 'currency' => $p['currency']];
        }
        $size = fn (array $r) => BigDecimal::of($r['delta'] ?? $r['current'] ?? '0')->abs();
        usort($rows, fn ($x, $y) => $size($y)->compareTo($size($x)) ?: $x['account'] <=> $y['account']);

        // بتاريخَيها لا باسمها: «الشهر الماضي» يفتح شهراً آخرَ حين يُفتح الجوابُ المحفوظُ بعد شهرين
        $source = route('companybooks.index', ['company' => $b->companyId, 'period' => 'custom', 'from' => $p['period']['from'], 'to' => $p['period']['to'], 'span' => $pick['range']->kind, 'compare' => $pick['f']['compare']], false);

        return AskToolResult::ok(array_slice($rows, 0, self::ACCOUNTS), $this->measured($p, $source), [],
            self::note($company, $p, $p['comparison_reason'] === null ? '' : 'المقارنةُ غيرُ متاحة: ' . $p['comparison_reason'] . '. فلا تقل زاد ولا نقص.', (string) ($p['figures']['pct_reason'] ?? ''), self::NOTE),
            count($rows) > self::ACCOUNTS, ['companies' => [$b->companyId], 'names' => false, 'tax' => $b->taxes]);
    }

    /** حسابُ ضريبةٍ بلا موضعٍ يظهر فيه لمن يراها */
    public function stillVisible(User $u, array $seen): bool
    {
        return parent::stillVisible($u, $seen) && (($seen['tax'] ?? true) === false || Books::seesTax($u));
    }

    /** بمنازل العملة. وطرفٌ مجهولٌ لا فرقَ له */
    private static function minus(?string $now, ?string $before): ?string
    {
        return $now === null || $before === null ? null : (string) BigDecimal::of($now)->minus($before);
    }

    /** @param array<string, mixed> $p @return list<MeasuredValue> */
    private function measured(array $p, string $source): array
    {
        $f = $p['figures'];
        $now = ['from' => (string) $p['period']['from'], 'to' => (string) $p['period']['to']];
        $before = ['from' => (string) $p['comparison']['from'], 'to' => (string) $p['comparison']['to']];
        $asOf = (string) ($p['complete_through'] ?? 'غيرُ معلوم');
        $out = [];
        $add = function (string $label, ?string $v, string $means, array $period, string $unit = 'currency') use (&$out, $p, $source, $asOf) {
            if ($v !== null) $out[] = new MeasuredValue($label, $v, $unit, $unit === 'currency' ? (string) $p['currency'] : null, $source, $means, $period, $asOf);
        };
        $add('الربح في الدفاتر', $f['net'], (string) $p['definition'], $now);
        $add('الربح في الدفاتر — الفترةُ المقابلة', $f['previous']['net'] ?? null, (string) $p['definition'], $before);
        $add('الفرقُ في الربح', $f['delta'], 'الفترةُ المسؤولُ عنها ناقص المقابلة', $now);
        $add('نسبةُ تغيّر الربح', $f['pct'], 'الفرقُ على الفترة المقابلة', $now, 'percent');
        foreach (['income' => 'إيراد الدفاتر', 'cost_of_sales' => 'تكلفة المبيعات', 'expenses' => 'المصروفات', 'gross' => 'الربح الإجماليّ'] as $k => $label) {
            $add($label, $f[$k], $k === 'gross' ? 'إيرادُ الدفاتر ناقص تكلفة المبيعات' : 'صافي حركة حسابات هذا القسم في الفترة', $now);
            $add('الفرقُ في ' . $label, self::minus($f[$k], $f['previous'][$k] ?? null), 'الفترةُ المسؤولُ عنها ناقص المقابلة', $now);
            $add($label . ' — الفترةُ المقابلة', $f['previous'][$k] ?? null, $k === 'gross' ? 'إيرادُ الدفاتر ناقص تكلفة المبيعات' : 'صافي حركة حسابات هذا القسم في الفترة', $before);
        }

        return $out;
    }
}
