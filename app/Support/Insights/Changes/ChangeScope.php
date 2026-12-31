<?php

namespace App\Support\Insights\Changes;

use App\Models\Company;
use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\DateRange;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** شركةٌ واحدةٌ وبأيِّ حقٍّ تُقرأ: قارئٌ من الشاشة، أو العملُ المجدولُ بلا مستخدم. والفتراتُ أشهرٌ كاملةٌ انقضت */
final class ChangeScope
{
    /** يُحكم على الشهر بعد هذا من نهايته: قيودُ آخره (الرواتبُ والإهلاكُ والتكلفة) تُرحَّل بعده بأيّام */
    public const SETTLES_IN_DAYS = 5;

    private ?Books $books = null;

    private function __construct(public readonly string $companyId, private readonly ?User $user)
    {
    }

    public static function scheduled(string $companyId): self
    {
        return new self($companyId, null);
    }

    public static function for(User $u, string $companyId): self
    {
        return new self($companyId, $u);
    }

    public function books(): Books
    {
        return $this->books ??= $this->user === null ? Books::forCompany($this->companyId) : Books::for($this->user, $this->companyId);
    }

    /** @return Collection<int, OdooCompany> */
    public function sales(): Collection
    {
        return $this->user === null ? MirrorScope::forCompany($this->companyId) : MirrorScope::sources($this->user, [$this->companyId]);
    }

    /** @return Collection<int, OdooCompany> */
    public function purchases(): Collection
    {
        return $this->user === null ? MirrorScope::areaForCompany('purchases', $this->companyId) : MirrorScope::areaSources('purchases', $this->user, [$this->companyId]);
    }

    public function name(): string
    {
        $c = Company::query()->find($this->companyId);

        return trim((string) ($c?->name_ar ?: $c?->name_en));
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('app.timezone'))->startOfDay();
    }

    /** آخرُ شهرٍ انقضى واستقرّت قيودُه */
    public static function settledMonth(): DateRange
    {
        $m = self::today()->subDays(self::SETTLES_IN_DAYS)->startOfMonth()->subMonthNoOverflow();

        return DateRange::of($m->toDateString(), $m->endOfMonth()->toDateString(), 'month');
    }

    /** آخرُ ثلاثة أشهرٍ كاملة، والثلاثةُ التي قبلها @return array{0: DateRange, 1: DateRange} */
    public static function threeMonths(): array
    {
        $m = self::today()->startOfMonth();
        $of = fn (int $back) => DateRange::of($m->subMonthsNoOverflow($back)->toDateString(), $m->subMonthsNoOverflow($back - 3)->subDay()->toDateString(), 'days');

        return [$of(3), $of(6)];
    }
}
