<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\User;
use App\Support\Fabric\Contracts\Reference;
use App\Support\Fabric\FactScope;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * **كم بيع؟ جوابٌ واحد**: الطلبُ وأمرُه في أودو ودفعتُه وتحويلُها بيعٌ واحدٌ لا أربعة. قيمتُه قيمةُ الطلب الذي يُعدّ عنه،
 * وكلُّ كلمةٍ أخرى بجانبه تقول ما هي، ولا تُجمع كلمتان. وما ينتظر جواباً ليس منه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/OneSale.php (بلا الفاتورة: المرآةُ لا تربط فاتورةً بأمرها)
 */
final class OneSale
{
    public function __construct(private readonly Sales $sales, private readonly Payments $payments, private readonly PaidOut $out) {}

    /**
     * null = لا طلبَ قائماً بهذا المفتاح، أو لا يراه هذا القارئ، أو كان تجربة.
     *
     * @return ?array{day: string, first: array{source: string, name: string, key: string, number: string}, others: list<array{source: string, name: string, key: string, number: string}>, words: list<array<string, mixed>>}
     */
    public function of(string $company, Reference $order, User $reader): ?array
    {
        if ($order->source() === null || FactScope::companies('selling', $reader, [$company]) === []) return null;
        $sale = $this->sales->of($company, ["{$order->origin}|{$order->key}"])[0] ?? null;
        if ($sale === null) return null;
        $names = DB::table('connect_sources')->where('company_id', $company)->pluck('name', 'id')->map('strval')->all();
        $name = static fn (stdClass $one): string => $names[(string) $one->connect_source_id] ?? 'مصدر محذوف';
        $which = static fn (stdClass $one): array => ['source' => (string) $one->connect_source_id, 'name' => $name($one), 'key' => (string) $one->key, 'number' => (string) ($one->number ?? $one->key)];
        $words = ['ordered' => Word::of(Word::TOLD, [[(string) $sale->first->currency, (string) $sale->first->total]], [$name($sale->first)]), 'booked' => $this->booked($company, $sale, $reader)];
        $hasPayments = FactScope::companies('payments', $reader, [$company]) !== [];
        $paid = $hasPayments ? $this->payments->of($company, [$sale])[$sale->ref()] : null;
        $words += $paid === null
            ? ['paid' => new Word(Word::HIDDEN), 'given_back' => new Word(Word::HIDDEN), 'paid_out' => new Word(Word::HIDDEN)]
            : ['paid' => self::paid($paid, $name), 'given_back' => self::back($paid, $name), 'paid_out' => FactScope::companies('bank', $reader, [$company]) === [] ? new Word(Word::HIDDEN) : $this->out->of($company, $paid, $names)];

        return ['day' => $sale->day(), 'first' => $which($sale->first), 'others' => array_values(array_map($which, array_filter($sale->orders, static fn (stdClass $one): bool => Sale::refOf($one) !== $sale->ref()))),
            'words' => array_map(static fn (string $id): array => $words[$id]->told($id), array_keys(Word::LABELS))];
    }

    /** المؤكَّدُ من أوامره، ممّا يقرؤه هذا القارئُ من المرآة */
    private function booked(string $company, Sale $sale, User $reader): Word
    {
        $sees = MirrorScope::sources($reader, [$company])->pluck('connection_id')->map('strval')->all();
        if ($sees === []) return new Word(Word::HIDDEN);
        $its = array_values(array_filter($sale->books, static fn (stdClass $one): bool => in_array((string) $one->connection_id, $sees, true) && in_array($one->state, OrderAndBooks::BOOKED, true)));

        return Word::of(Word::TOLD, array_map(static fn (stdClass $one): array => [$one->currency_code, $one->amount_total === null ? null : (string) $one->amount_total], $its), array_map(static fn (stdClass $one): string => 'أودو · ' . $one->name, $its));
    }

    /** @param \Closure(stdClass): string $name */
    private static function paid(Paid $paid, \Closure $name): Word
    {
        $its = array_values(array_filter($paid->heard, static fn (stdClass $one): bool => $one->state !== 'authorised'));

        return Word::of(Word::TOLD, array_map(static fn (stdClass $one): array => [(string) $one->currency, Paid::amountIn($one, (string) $one->currency)], $its), array_values(array_unique(array_map($name, $its))));
    }

    /** @param \Closure(stdClass): string $name */
    private static function back(Paid $paid, \Closure $name): Word
    {
        $amounts = [];
        foreach (array_unique([...array_column($paid->heard, 'currency'), ...array_column($paid->refunds, 'currency')]) as $currency) {
            $back = $paid->givenBack((string) $currency);
            if ($back->isGreaterThan(BigDecimal::zero())) $amounts[] = [(string) $currency, $back];
        }

        return Word::of(Word::TOLD, $amounts, $amounts === [] ? [] : array_values(array_unique(array_map($name, $paid->refunds !== [] ? $paid->refunds : $paid->heard))));
    }
}
