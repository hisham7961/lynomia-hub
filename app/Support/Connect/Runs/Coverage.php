<?php

namespace App\Support\Connect\Runs;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectRefused;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\TellsWhatWasBrought;
use App\Support\Fabric\Contracts\Covered;
use App\Support\Fabric\Contracts\TellsHowFarASourceGoes;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection;

/**
 * إلى أين يبلغ مصدرٌ في نوع. من الذي قُرئ كاملاً لا غير: جوابٌ جاء ليس كلَّ شيء، وقراءةٌ انقطعت تترك فراغاً يُقال.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/Coverage.php
 */
final readonly class Coverage implements TellsHowFarASourceGoes
{
    public function __construct(private Its $its, private ?TellsWhatWasBrought $files = null) {}

    public function of(string $company, array $sources, string $dataset): array
    {
        $its = ConnectSource::query()->where('company_id', $company)->whereKey($sources)->get()->keyBy('id');
        $accounts = $this->its->accounts($its);
        [$brought, $read] = $its->partition(static fn (ConnectSource $one): bool => $accounts[$one->connect_account_id]?->origin === ConnectAccount::FILE);
        $streams = ConnectStream::query()->where('company_id', $company)->whereIn('connect_source_id', $read->keys())->where('dataset', $dataset)->get()->keyBy('id');
        $told = [];
        foreach ($this->ofStreams($accounts, $its, $streams) as $one) $told[$one->source] = $one;
        if ($brought->isNotEmpty()) $told += $this->files?->of($company, array_values($brought->modelKeys()), $dataset) ?? $brought->map(static fn (ConnectSource $one): Covered => new Covered((string) $one->id, $dataset, Covered::UNTOLD))->all();

        // ما لم يختره أحد، وما ليس لهذه الشركة
        $all = [];
        foreach ($sources as $one) $all[$one] = $told[$one] ?? new Covered($one, $dataset, Covered::NOT_READ);

        return $all;
    }

    /**
     * لمن يحمل المصادرَ وأنواعَها من قبل: ما يصحّ على مصدرٍ كلِّه يُسأل مرّة.
     *
     * @param  Collection<string, ConnectAccount>  $accounts  بمعرّفها
     * @param  Collection<string, ConnectSource>  $sources  بمعرّفها
     * @param  Collection<int, ConnectStream>  $streams  برقمها
     * @param  ?Closure(ConnectAccount, string): ?string  $halts  من {@see Its::halts()}
     * @return array<int, Covered> برقم النوع
     */
    public function ofStreams(Collection $accounts, Collection $sources, Collection $streams, ?Closure $halts = null): array
    {
        if ($streams->isEmpty()) return [];
        $halts ??= $this->its->halts(array_values(array_unique([...$sources->pluck('company_id')->map(strval(...)), ...$sources->pluck('held_by')->map(strval(...))])));
        $aside = $this->aside($streams);
        $told = [];

        foreach ($streams->groupBy('connect_source_id') as $id => $its) {
            [$source, $account] = [$sources[$id], $accounts[$sources[$id]->connect_account_id]];
            $halted = $this->its->whyNot($source, $account, $halts);
            foreach ($its as $stream) $told[$stream->id] = $this->read($source, $account, $stream, $halted, $aside["{$id}:{$stream->dataset}"] ?? 0);
        }

        return $told;
    }

    /** @param  ?string  $halted  لماذا لا يُقرأ من مصدره شيءٌ الآن */
    private function read(ConnectSource $source, ConnectAccount $account, ConnectStream $stream, ?string $halted, int $aside): Covered
    {
        $covers = Covers::read($stream->covers);
        $to = $covers->ends();
        $holes = $covers->holes($this->wantedFrom($source, $account, $stream));
        $halted = $stream->is_on ? $halted : 'turned_off';

        return new Covered(
            (string) $source->id, $stream->dataset,
            match (true) {
                $halted !== null => Covered::HALTED,
                $covers->isEmpty() => Covered::NEVER,
                in_array($stream->state, [ConnectStream::PARTIAL, ConnectStream::FAILING, ConnectStream::STANDS], true) => Covered::PARTIAL,
                Rhythm::isLate($stream, $to) => Covered::LATE,
                $holes !== [] => Covered::HOLES,
                default => Covered::WHOLE,
            },
            $covers->begins(), $to, $holes, $stream->asked_at, $stream->whole_at, $stream->told_at,
            $to === null ? null : max(0, CarbonImmutable::now()->getTimestamp() - $to->getTimestamp()), $aside, $stream->every_minutes, $halted ?? $stream->why,
        );
    }

    /** ما اختاره شخصٌ وحدَه ينقص قبل أوّل يوم: إلى أين يعود المزوّدُ يتقدّم مع كلِّ يوم */
    private function wantedFrom(ConnectSource $source, ConnectAccount $account, ConnectStream $stream): ?CarbonImmutable
    {
        try {
            return $stream->from_day === null ? null : Rhythm::wantedFrom($stream, $this->its->reads($account, $stream->dataset), $source);
        } catch (Refused) {
            return null;
        }
    }

    /**
     * @param  Collection<int, ConnectStream>  $streams
     * @return array<string, int> بالمصدر والنوع
     */
    private function aside(Collection $streams): array
    {
        return ConnectRefused::query()->whereIn('connect_source_id', $streams->pluck('connect_source_id')->unique())->where('state', ConnectRefused::OPEN)->groupBy('connect_source_id', 'dataset')
            ->selectRaw('connect_source_id, dataset, count(*) as many')->toBase()->get()->mapWithKeys(static fn (object $one): array => ["{$one->connect_source_id}:{$one->dataset}" => (int) $one->many])->all();
    }
}
