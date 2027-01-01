<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Insights\Books\Audit\AuditAnswer;
use App\Support\Insights\Books\Audit\AuditCatalogue;
use App\Support\Insights\Books\Audit\BooksFindings;
use App\Support\Metrics\Books\Books;
use App\Support\Money\CurrencyCode;

/** **«ما الذي لا يستقيم في الدفاتر؟»** — ملاحظاتُ التدقيق التي تنتظر قراراً، وما لم يُفحص بسببه. لا يقرّر ولا يصحّح */
final class BooksFindingsTool implements AskTool
{
    public function key(): string
    {
        return 'hub_books_findings';
    }

    public function modules(): array
    {
        return ['fin', 'entries', 'accounts2'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (BooksFindings::companies($u) === []) return null;
        $checks = array_map(fn (array $c) => $c['title'], AuditCatalogue::ALL);

        return ['description' => 'ملاحظاتُ تدقيق الدفاتر المستوردة من أودو: قيودٌ وفواتيرُ ودفعاتٌ لا يوافق بعضُها بعضاً وتنتظر قراراً، وما لم يُفحص ولماذا. **استعملها لكلِّ سؤالٍ عن أخطاء الدفاتر أو ما يحتاج مراجعةً قبل الإقفال.** بلا `check` تقرأ الفحوصَ كلَّها.',
            'properties' => ['company' => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة'],
                'check' => ['type' => 'string', 'enum' => array_keys($checks), 'description' => implode(' · ', array_map(fn ($k, $n) => "{$k}: {$n}", array_keys($checks), $checks))]]];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $c = CompanyPick::of(array_map('strval', array_keys(BooksFindings::companies($u))), $args['company'] ?? '');
        if ($c->ask !== null) return $c->ask;
        $b = Books::for($u, $c->id);
        $check = isset($args['check']) ? (string) $args['check'] : null;
        $checks = array_filter(BooksFindings::checks($b), fn (array $k) => $check === null || $k['key'] === $check);
        if ($checks === []) return AskToolResult::unavailable('هذا الفحصُ محجوبٌ عن هذا القارئ');
        $page = BooksFindings::page($b, $u, 'waiting', $check, 1, AskPolicy::MAX_ROWS_PER_TOOL);
        if (array_filter($checks, fn (array $k) => $k['years'] !== []) === []) return AskToolResult::unavailable('لم تُفحص دفاترُ هذه الشركة بعد');

        $source = route('companybooks.audit', array_filter(['company' => $c->id, 'check' => $check]), false);
        $at = max(array_map(fn (array $k) => max(['', ...array_column($k['years'], 'at')]), $checks));
        $n = fn (string $label, int $v, string $means) => new MeasuredValue('تدقيق الدفاتر — ' . $label, (string) $v, 'count', null, $source, $means, null, $at);
        $measured = [$n('ما ينتظر قراراً', $page->total(), 'ملاحظاتٌ قائمةٌ لم يقرّر فيها أحد')];
        foreach ($checks as $k) if ($k['waiting'] > 0 && $check === null) $measured[] = $n($k['title'], $k['waiting'], $k['rule']);
        $rows = array_map(fn (array $f) => ['id' => $f['id'], 'check' => $f['title'], 'importance' => $f['severity_label'], 'what' => $f['condition'], 'record' => $f['reference'], 'day' => $f['day'],
            'amount' => $f['amount'], 'currency' => $f['currency'], 'party' => $f['party'], 'sure' => $f['sure'], 'in_hub' => route('companybooks.finding', $f['id'], false)], $page->items());
        foreach ($page->items() as $f) {
            if ($f['amount'] !== null && CurrencyCode::iso($f['currency']) !== null) $measured[] = new MeasuredValue($f['title'] . ' — ' . $f['reference'], $f['amount'], 'currency', $f['currency'], route('companybooks.finding', $f['id'], false), $f['condition'], $f['day'] === null ? null : ['from' => $f['day'], 'to' => $f['day']], $at);
        }
        $unread = [];
        foreach ($checks as $k) {
            $why = array_filter($k['years'], fn (array $y) => $y['status'] === AuditAnswer::NOT_CHECKED && ! in_array($y['code'], [AuditAnswer::NOTHING, 'before'], true));
            if ($why !== []) $unread[] = $k['title'] . ' (' . reset($why)['said'] . ')';
        }

        return AskToolResult::ok($rows, $measured, [], implode(' ', array_filter(["الشركة: {$c->name}.", $unread === [] ? null : 'لم يُفحص: ' . implode('، ', $unread) . '.',
            ($hidden = BooksFindings::hidden($b)) === [] || $check !== null ? null : 'محجوبٌ عن هذا القارئ: ' . implode('، ', $hidden) . '.', $b->names ? null : 'لا أسماءَ أطرافٍ لهذا القارئ.', $b->taxes ? null : 'إجماليُّ المستند محجوبٌ عن هذا القارئ مع ضريبته.',
            'ما `sure` فيه false قد يكون صحيحاً: قل «يستحقّ نظرة» لا «خطأ». ولا تقترح قيداً ولا تقل إنّ شيئاً صُحّح: التصحيحُ في أودو والقرارُ لإنسان.'])),
            $page->total() > count($rows), ['companies' => [$c->id], 'names' => $b->names, 'cash' => $b->cash, 'cost' => $b->costs, 'tax' => $b->taxes]);
    }

    /** الشركاتُ نفسُها، وأسماءُ الأطراف ورصيدُ البنوك ما زالا يُقرآن له إن كانا في الجواب */
    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));
        if ($ids === [] || array_diff($ids, array_map('strval', array_keys(BooksFindings::companies($u)))) !== []) return false;

        return (($seen['names'] ?? false) === false || Books::for($u, $ids[0])->names) && (($seen['cash'] ?? false) === false || Books::seesCash($u)) && (($seen['cost'] ?? false) === false || Books::for($u, $ids[0])->costs) && (($seen['tax'] ?? true) === false || Books::seesTax($u));
    }
}
