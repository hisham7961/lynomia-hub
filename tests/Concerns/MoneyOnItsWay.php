<?php

namespace Tests\Concerns;

use App\Models\Company;
use App\Models\Connect\ConnectSource;
use App\Models\Fabric\ReconciliationCase;
use App\Models\Mirror\OdooCompany;
use App\Support\Fabric\Contracts\Covered;
use App\Support\Fabric\Contracts\TellsHowFarASourceGoes;
use App\Support\Fabric\Reconcile\Looked;
use App\Support\Fabric\Reconcile\Reconciling;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * طلباتٌ ودفعاتٌ وتحويلاتٌ وحركاتٌ لشركات `FabricWorld`، وما لا يتّفق منها. كلُّه مخترع.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Support/MoneyOnItsWay.php
 */
trait MoneyOnItsWay
{
    /** @param array<string, mixed> $as */
    protected function ordered(ConnectSource $source, string $key, string $total, string $day, array $as = [], ?string $seen = null): void
    {
        $this->sells($source, $key, $as + ['total' => $total, 'placed_at' => "{$day}T08:00:00Z", 'payment_state' => 'paid', 'pay_way' => 'card'], [], $seen ?? "{$day}T08:00:00Z");
    }

    /**
     * @param  list<array{0: string, 1: ?string, 2: string, 3?: string}>  $items  النوعُ، ولماذا، والمبلغُ، والرسم
     * @param  array<string, mixed>  $as
     */
    protected function paidOut(ConnectSource $source, string $key, string $amount, string $day, array $items = [], array $as = [], ?string $seen = null): void
    {
        $lines = array_map(static fn (array $one, int $at): array => ['key' => "i{$at}", 'kind' => $one[0], 'for_key' => $one[1], 'amount' => $one[2], 'currency' => 'KWD'] + (isset($one[3]) ? ['fee' => $one[3]] : []), $items, array_keys($items));
        $this->pays($source, $key, $day, $amount, $as, $lines, $seen);
    }

    /** كلُّ مصدرٍ قُرئ إلى هذه اللحظة، إلا نوعاً إلى يومٍ بعينه */
    protected function allWasRead(?string $upTo = null, string $what = ''): void
    {
        $this->app->instance(TellsHowFarASourceGoes::class, new class($upTo === null ? CarbonImmutable::now() : CarbonImmutable::parse($upTo), $what) implements TellsHowFarASourceGoes
        {
            public function __construct(private readonly CarbonImmutable $until, private readonly string $what) {}

            public function of(string $company, array $sources, string $dataset): array
            {
                $its = fn (string $source): Covered => new Covered($source, $dataset, Covered::WHOLE, null, in_array($this->what, ['', $dataset], true) ? $this->until : CarbonImmutable::now());

                return array_combine($sources, array_map($its, $sources));
            }
        });
    }

    /** مرآةُ أوامر أودو قُرئت كاملةً إلى هذه اللحظة */
    protected function booksWereRead(OdooCompany $books, string $until): void
    {
        foreach (['orders', 'order_lines'] as $entity) DB::table('odoo_sync_cursors')->insert(['id' => (string) Str::uuid(), 'connection_id' => $books->connection_id, 'entity' => $entity, 'complete_through_utc' => $until, 'first_completed_at' => '2026-05-01 00:00:00', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** ما هو واحدٌ أوّلاً، ثم ما لا يتّفق منه */
    protected function reconciled(string $from, string $to, ?Company $of = null): Looked
    {
        foreach (['order', 'transfer'] as $kind) $this->look($of ?? $this->ours, $kind);
        $days = [];
        for ($day = CarbonImmutable::parse($from); $day->lessThanOrEqualTo(CarbonImmutable::parse($to)); $day = $day->addDay()) $days[] = $day->toDateString();

        return $this->app->make(Reconciling::class)->on((string) ($of ?? $this->ours)->id, $days);
    }

    protected function caseOf(string $kind, string $key, ?Company $of = null): ?ReconciliationCase
    {
        return ReconciliationCase::query()->where('company_id', ($of ?? $this->ours)->id)->where('kind', $kind)->where('about_key', $key)->first();
    }

    /** باختصار: `payout_bank po-1 | 294 - none | explained: timing` @return list<string> */
    protected function cases(?string $kind = null, ?Company $of = null): array
    {
        return ReconciliationCase::query()->where('company_id', ($of ?? $this->ours)->id)->when($kind !== null, static fn ($q) => $q->where('kind', $kind))->orderBy('kind')->orderBy('about_key')->orderBy('currency')->get()
            ->map(static fn (ReconciliationCase $one): string => "{$one->kind} {$one->about_key} | " . ($one->expected === null ? '-' : self::inPlain($one->expected)) . ' - ' . ($one->observed === null ? 'none' : self::inPlain($one->observed)) . " | {$one->state}: {$one->reason}")->all();
    }

    /** @return list<string> ما جرى في حالة، بترتيبه */
    protected function steps(ReconciliationCase $case): array
    {
        return DB::table('reconciliation_steps')->where('company_id', $case->company_id)->where('reconciliation_case_id', $case->id)->orderBy('id')->pluck('what')->all();
    }

    protected static function inPlain(string|int|float $amount): string
    {
        $amount = self::amount($amount);

        return rtrim(rtrim($amount, '0'), '.');
    }
}
