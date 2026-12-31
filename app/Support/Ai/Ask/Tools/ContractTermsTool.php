<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\Attachment;
use App\Models\Contract;
use App\Models\ContractTerm;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Documents\DocumentPolicy;
use App\Support\Law\Terms\TermCheck;
use App\Support\Law\Terms\TermDesk;
use App\Support\Law\Terms\TermInvoices;
use App\Support\Law\Terms\TermScope;

/**
 * **«كم بقي من دفعات هذا العقد؟»** (C-037) — البنودُ كما كُتبت من ورقة العقد، ومن تحقّق منها، وما وقع: ما فُوتر وما تأخّر.
 *
 * لا يُرسَل نصُّ الورقة، وما أُخذ من ورقةٍ سريةٍ مهنياً لا يُقرأ هنا ولو كان له أن يفتحها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Tools/Definitions/EnterpriseTermsTool.php
 */
final class ContractTermsTool implements AskTool
{
    /** عقودٌ تُعرض ليُختار منها */
    private const LISTED = 25;

    public function key(): string
    {
        return 'hub_contract_terms';
    }

    public function modules(): array
    {
        return ['contracts'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (TermScope::companies($u) === []) return null;

        return ['description' => 'ما يقوله العقدُ وما وقع: سعرُه ودفعاتُه بمواعيدها ومهلةُ سداده، وما فُوتر من كلِّ دفعة، وما تأخّر أو خالف العقد. **استعملها لكلِّ سؤالٍ عن دفعات عقدٍ أو شروطه أو هل فُوتر.** ليست رأياً قانونيّاً.',
            'properties' => ['contract' => ['type' => 'string', 'description' => 'عنوانُ العقد أو جزءٌ منه؛ وبلا عنوانٍ تعود العقودُ التي كُتبت بنودُها']]];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        if (hub_field_mode($u, 'contracts', 'title') === 'hide') return AskToolResult::unavailable('عنوانُ العقود محجوبٌ عنك');
        $ask = trim((string) ($args['contract'] ?? ''));
        $q = hub_scope(Contract::query(), 'contracts', $u)->whereIn('company_id', array_keys(TermScope::companies($u)))->whereIn('id', ContractTerm::query()->select('contract_id'));
        if ($ask !== '') $q->where('title', 'like', '%' . addcslashes($ask, '%_\\') . '%');
        /** @var array<string, Contract> $all */
        $all = $q->orderByDesc('created_at')->orderBy('id')->limit(200)->get()->keyBy('id')->all();
        [$terms, $held] = self::open($u, array_keys($all));
        $all = array_intersect_key($all, $terms);
        $same = array_filter($all, fn (Contract $c) => $ask !== '' && hub_ar_norm((string) $c->title) === hub_ar_norm($ask));
        $one = count($all) === 1 ? reset($all) : (count($same) === 1 ? reset($same) : null);
        $kept = $held !== [] ? 'وبنودٌ أُخذت من ورقةٍ سريةٍ مهنياً لا تُقرأ هنا، بل في صفحة العقد: قل ذلك.' : null;
        if ($one !== null && $ask !== '') return self::one($u, $one, $terms[(string) $one->id], isset($held[(string) $one->id]) ? $kept : null, isset($held[(string) $one->id]));

        $found = TermCheck::all($u, array_values($all), $terms);
        foreach ($found as $id => $x) $found[$id] = self::whole($x, isset($held[$id]));
        $rows = $refs = [];
        foreach (array_slice($all, 0, self::LISTED, true) as $id => $c) {
            $rows[] = ['contract' => (string) $c->title, 'terms' => count($terms[$id]), 'waiting_for_check' => $found[$id]['waiting'], 'found' => implode('؛ ', array_map(fn (array $f) => TermCheck::FINDINGS[$f['key']], $found[$id]['findings'])) ?: null, 'not_known' => count($found[$id]['gaps'])];
            $refs[] = 'contracts:' . $id;
        }

        return AskToolResult::ok($rows, [new MeasuredValue('عقودٌ كُتبت بنودُها', (string) count($all), 'count', null, route('terms.index'), 'ممّا يقرؤه السائل' . ($ask === '' ? '' : ' وفي عنوانه ما سأل عنه'), null, null)], $refs,
            implode(' ', array_filter([$rows === [] ? 'لا عقدَ كُتبت بنودُه بهذا: قل إن البنودَ لم تُكتب، لا إنه لا شروطَ له.' : 'أعِد النداءَ بـ`contract` لترى بنودَ واحدٍ منها.', count($all) > count($rows) ? 'والقائمةُ جزءٌ.' : null, $kept])),
            count($all) > count($rows), self::seen($u, $terms));
    }

    /** @param list<array{term: ContractTerm, file: Attachment}> $terms */
    private static function one(User $u, Contract $c, array $terms, ?string $kept, bool $isHeld): AskToolResult
    {
        $x = self::whole(TermCheck::of($u, $c, $terms), $isHeld);
        $link = route('terms.show', $c->id);
        $rows = $measured = [];
        foreach ($terms as ['term' => $t, 'file' => $a]) {
            $rows[] = ['term' => (string) $t->label, 'kind' => TermDesk::KINDS[$t->kind] ?? $t->kind, 'state' => TermDesk::STATES[$t->state] ?? $t->state, 'amount' => $t->amount === null ? null : TermCheck::money((string) $t->amount, (string) $t->currency),
                'tax' => $t->amount === null ? null : (TermDesk::TAX[$t->tax] ?? 'لا يقول العقدُ أتدخل الضريبة'), 'due' => $t->due_on?->toDateString(), 'days' => $t->days, 'invoiced' => $x['facts'][(string) $t->id]['invoiced'] ?? null, 'from_file' => (string) $a->original_name, 'page' => $t->page];
            if ($t->state === 'verified' && $t->amount !== null) $measured[] = new MeasuredValue((string) $t->label, (string) $t->amount, 'currency', (string) $t->currency, $link, 'كما في ورقة العقد، وتحقّق منه شخصٌ ثانٍ', null, null);
        }
        foreach ($x['findings'] as $f) if ($f['difference'] !== null && $f['currency'] !== null) $measured[] = new MeasuredValue(TermCheck::FINDINGS[$f['key']] . ': ' . $f['say'], (string) $f['difference'], 'currency', (string) $f['currency'], $link, 'الفرقُ بين ما في العقد وما وقع', null, null);

        return AskToolResult::ok(array_slice($rows, 0, AskPolicy::MAX_ROWS_PER_TOOL), $measured, ['contracts:' . $c->id], implode(' ', array_filter(["العقد: {$c->title}.",
            $x['findings'] === [] ? 'لم يُوجد ما يخالف العقدَ ممّا يُقابَل.' : 'ما وُجد: ' . implode('؛ ', array_column($x['findings'], 'say')) . '.', $x['gaps'] === [] ? null : 'وما لا يُعرف: ' . implode('؛ ', array_column($x['gaps'], 'say')) . '. قله ولا تخمّنه.',
            'ما `state` فيه «ينتظر» لم يتحقّق منه شخصٌ ثانٍ: قل ذلك. ولا تفسّر العقدَ قانونيّاً.', $kept])), count($rows) > AskPolicy::MAX_ROWS_PER_TOOL, self::seen($u, [(string) $c->id => $terms]));
    }

    /**
     * ما أُبقي من بنود العقد يجعل مجموعَ الدفعات ناقصاً: لا يُقال إنه غيرُ السعر، بل إنه لا يُعرف.
     *
     * @template T of array{findings: list<array<string, mixed>>, gaps: list<array{term: ?string, say: string}>}
     *
     * @param  T  $x
     * @return T
     */
    private static function whole(array $x, bool $isHeld): array
    {
        $rest = array_values(array_filter($x['findings'], fn (array $f) => ! $isHeld || $f['key'] !== 'parts'));
        if (count($rest) < count($x['findings'])) $x['gaps'][] = ['term' => null, 'say' => 'أتساوي الدفعاتُ السعر: من بنود العقد ما لا يُقرأ هنا'];
        $x['findings'] = $rest;

        return $x;
    }

    /** @param list<string> $ids @return array{0: array<string, list<array{term: ContractTerm, file: Attachment}>>, 1: array<string, true>} ما يفتح ورقتَه، والعقودُ التي أُبقيت منها بنودٌ من ورقةٍ سرية */
    private static function open(User $u, array $ids): array
    {
        $out = $held = [];
        foreach (TermScope::terms($u, array_map('strval', $ids)) as $id => $terms) {
            $plain = array_values(array_filter($terms, fn (array $t) => DocumentPolicy::mayLeave($t['file'])));
            if (count($plain) < count($terms)) $held[(string) $id] = true;
            if ($plain !== []) $out[$id] = $plain;
        }

        return [$out, $held];
    }

    /** @param array<string, list<array{term: ContractTerm, file: Attachment}>> $terms @return array<string, mixed> */
    private static function seen(User $u, array $terms): array
    {
        return ['terms' => array_map(fn (array $all) => array_map(fn (array $t) => (string) $t['term']->id, $all), $terms), 'invoices' => TermInvoices::reads($u), 'duties' => TermCheck::readsDuties($u)];
    }

    /** الأوراقُ نفسُها يفتحها الآن، والفواتيرُ والالتزاماتُ التي قوبلت بها يقرؤها */
    public function stillVisible(User $u, array $seen): bool
    {
        if (($seen['invoices'] ?? true) && ! TermInvoices::reads($u)) return false;
        if (($seen['duties'] ?? true) && ! TermCheck::readsDuties($u)) return false;
        $then = (array) ($seen['terms'] ?? []);
        if ($then === []) return true;
        [$now] = self::open($u, array_map('strval', array_keys($then)));
        foreach ($then as $id => $terms) if (array_diff((array) $terms, array_map(fn (array $t) => (string) $t['term']->id, $now[$id] ?? [])) !== []) return false;

        return array_filter(array_keys($then), fn ($id) => TermScope::contract($u, (string) $id) === null) === [];
    }
}
