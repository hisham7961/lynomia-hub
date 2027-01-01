<?php

namespace App\Support\Law\Terms;

use App\Models\Attachment;
use App\Models\Contract;
use App\Models\ContractTerm;
use App\Models\User;
use App\Support\Documents\Privilege;
use App\Support\Money\CurrencyCode;

/** ما تعرضه شاشتا بنود العقود، في الويب والجوال: قارئٌ واحد */
final class TermScreen
{
    public const PER_PAGE = 25;

    /**
     * عقودُ الشركة التي كُتبت لها بنودٌ يراها هذا الحساب، وما وُجد في كلٍّ منها.
     *
     * @return array{rows: list<array<string, mixed>>, count: int, page: int, pages: int}
     */
    public static function contracts(User $u, string $company, int $page = 1): array
    {
        $ids = hub_scope(Contract::query(), 'contracts', $u)->where('company_id', $company)->whereIn('id', ContractTerm::query()->select('contract_id'))->orderByDesc('created_at')->orderBy('id')->pluck('id')->map('strval')->all();
        // يُسأل عن البنود قبل العدّ: العددُ نفسُه لا يدلّ على ورقةٍ لا يراها
        $terms = TermScope::terms($u, $ids);
        $ids = array_values(array_filter($ids, fn (string $id) => isset($terms[$id])));
        $pages = max(1, (int) ceil(count($ids) / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $now = array_slice($ids, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $all = Contract::query()->tap(fn ($q) => $q->whereIn('id', $now))->get()->keyBy('id')->all();
        $found = TermCheck::all($u, array_map(fn (string $id) => $all[$id], $now), $terms);
        $rows = [];
        foreach ($now as $id) {
            $x = $found[$id];
            $rows[] = self::head($u, $all[$id]) + ['terms' => count(array_filter($terms[$id], fn (array $t) => $t['term']->state === 'verified')), 'waiting' => $x['waiting'], 'gaps' => count($x['gaps']), 'findings' => array_map(self::said(...), $x['findings'])];
        }

        return ['rows' => $rows, 'count' => count($ids), 'page' => $page, 'pages' => $pages];
    }

    /** @return array<string, mixed> */
    public static function contract(User $u, Contract $c): array
    {
        $terms = TermScope::terms($u, [(string) $c->id])[(string) $c->id] ?? [];
        // المقطعُ من نصّ الورقة: قراءتُه فتحٌ لها
        foreach ($terms as $t) Privilege::opened($t['file']);
        $seen = array_fill_keys(array_map(fn (array $t) => (string) $t['term']->id, $terms), true);
        $x = TermCheck::of($u, $c, $terms);
        $who = User::withTrashed()->whereIn('id', array_values(array_unique(array_filter(array_merge(...array_map(fn (array $t) => [$t['term']->written_by, $t['term']->decided_by, $t['term']->closed_by], $terms ?: [['term' => new ContractTerm]]))))))->pluck('name', 'id')->all();
        $may = TermScope::mayWrite($u, (string) $c->company_id);
        $link = $may && TermInvoices::mayLink($u);
        $offered = $link ? TermInvoices::offered($u, $c) : [];

        return ['contract' => self::head($u, $c), 'terms' => array_map(fn (array $t) => ['replaces' => isset($seen[(string) $t['term']->replaces_id]) ? $t['term']->replaces_id : null] + self::term($u, (string) $c->company_id, $t['term'], $t['file'], $who, $x['facts'][(string) $t['term']->id] ?? null), $terms),
            'findings' => array_map(self::said(...), $x['findings']), 'gaps' => $x['gaps'], 'links' => $x['links'], 'side' => TermInvoices::word($u, $c), 'reads_invoices' => TermInvoices::reads($u), 'may' => $may, 'may_link' => $link,
            'files' => $may ? array_values(array_map(fn (Attachment $a) => ['id' => (string) $a->id, 'name' => (string) $a->original_name], TermScope::papers($u, $c))) : [], 'offered' => array_map(TermCheck::doc(...), $offered)];
    }

    /** @return array{id: string, title: string, party: ?string, company: string} */
    private static function head(User $u, Contract $c): array
    {
        $see = fn (string $f) => hub_field_mode($u, 'contracts', $f) !== 'hide';

        return ['id' => (string) $c->id, 'title' => $see('title') ? (string) $c->title : 'عقد', 'party' => $see('party') ? $c->party : null, 'company' => (string) $c->company_id];
    }

    /** @param array<string, mixed> $f @return array<string, mixed> الملاحظةُ ومبالغُها كما تُقرأ */
    private static function said(array $f): array
    {
        $say = fn (?string $n) => $n === null || $f['currency'] === null ? null : TermCheck::money($n, (string) $f['currency']);

        return $f + ['label' => TermCheck::FINDINGS[$f['key']], 'expected_text' => $say($f['expected']), 'actual_text' => $say($f['actual']), 'difference_text' => $say($f['difference'])];
    }

    /** @param array<string, string> $who @param ?array<string, mixed> $facts @return array<string, mixed> */
    private static function term(User $u, string $company, ContractTerm $t, Attachment $a, array $who, ?array $facts): array
    {
        $name = fn (?string $id) => $id === null ? null : ($who[$id] ?? 'حسابٌ حُذف');
        $says = ['amount' => 'المبلغ', 'days' => 'عددُ الأيام', 'due_on' => 'التاريخ'];
        $waits = $t->state === 'waiting';

        return ['id' => (string) $t->id, 'kind' => $t->kind, 'kind_label' => TermDesk::KINDS[$t->kind] ?? $t->kind, 'label' => $t->label, 'state' => $t->state, 'state_label' => TermDesk::STATES[$t->state] ?? $t->state,
            'amount' => $t->amount, 'currency' => $t->currency, 'amount_text' => $t->amount === null ? null : TermCheck::money((string) $t->amount, (string) $t->currency), 'currency_label' => $t->currency === null ? null : CurrencyCode::label($t->currency),
            'tax' => $t->tax, 'tax_label' => $t->amount === null ? null : (TermDesk::TAX[$t->tax] ?? 'لا يقول العقدُ أتدخل الضريبة'), 'due_on' => $t->due_on?->toDateString(), 'days' => $t->days, 'quote' => $t->quote, 'page' => $t->page, 'is_matched' => $t->is_matched,
            'file' => ['id' => (string) $a->id, 'name' => (string) $a->original_name, 'is_whole' => ! $a->trashed() && (string) $a->checksum === (string) $t->file_sum],
            'lacks' => array_map(fn (string $k) => $says[$k], Passage::lacks((string) $t->quote, $t->amount === null ? null : (string) $t->amount, $t->days, $t->due_on?->toDateString())),
            'written_by' => $name($t->written_by), 'decided_by' => $name($t->decided_by), 'closed_by' => $name($t->closed_by), 'closed_reason' => $t->closed_reason, 'written_at' => $t->created_at?->toIso8601String(),
            'invoiced' => $facts['invoiced'] ?? null, 'invoices' => $facts['count'] ?? null, 'may_verify' => $waits && TermDesk::whyNotVerify($u, $t, $company) === null, 'why' => $waits ? TermDesk::whyNotVerify($u, $t, $company) : null];
    }
}
