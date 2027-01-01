<?php

namespace App\Support\Group;

use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\Facts\Ownership;
use App\Support\Platform\CompanyFeatures;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Consolidation/Working/Owners.php
 *
 * **كم تملك الأمُّ من كلِّ عضوٍ في يوم**، من سجلِّ ملّاك الكيانات وحدَه: مباشرةً، وعبر أعضاءٍ آخرين. لا تُكتب هنا نسبة.
 * وما لم يكتمل سجلُّه أو التبس فنسبتُه مجهولةٌ بسببها، لا صفرٌ ولا مئة.
 */
final class Interests
{
    /** @var array<string, array{entity: ?LegalEntity, why: ?string}> */
    private array $entities = [];

    /** @var array<string, array{held: array<string, string>, why: ?string}> */
    private array $registers = [];

    /** @param list<string> $companies والأمُّ منها */
    public function __construct(private readonly string $head, private readonly array $companies, private readonly string $day)
    {
        $links = LegalEntityCompany::query()->whereIn('company_id', $companies)->where('state', 'verified')->orderBy('company_id')->orderBy('id')->get()->keyBy('company_id');
        $rows = LegalEntity::query()->whereIn('id', $links->pluck('legal_entity_id')->all())->orderBy('id')->get()->keyBy('id');
        $on = CompanyFeatures::onlyEnabled(EntityScope::FEATURE, $companies);
        foreach ($companies as $c) {
            $e = isset($links[$c]) ? ($rows[$links[$c]->legal_entity_id] ?? null) : null;
            $this->entities[$c] = match (true) {
                ! in_array($c, $on, true) => ['entity' => null, 'why' => 'ملفُّها القانونيُّ غيرُ مفعَّل'],
                $e === null => ['entity' => null, 'why' => 'لم تُربط بكيانها القانونيّ ربطاً متحقَّقاً'],
                default => ['entity' => $e, 'why' => null],
            };
        }
    }

    /**
     * @return array<string, array{percent: ?string, why: ?string}> الشركةُ ⇒ نسبةُ الأمِّ فيها من مئة
     */
    public function all(): array
    {
        $out = [];
        foreach ($this->companies as $c) $out[$c] = $this->of($c);

        return $out;
    }

    /**
     * نسبةُ الأمِّ في كلِّ عضوٍ على طول فترة: تُقطع يومَ تتغيّر (الأصل: Working/DayByDay)، فلا تُحسب نسبةُ آخر يومٍ على ما كُسب قبلها.
     *
     * @param  list<string>  $companies
     * @param  array<string, string>  $starts  الشركةُ ⇒ أوّلُ يومٍ لها في الفترة
     * @return array<string, list<array{from: string, to: string, percent: ?string, why: ?string}>> بترتيب الأيّام، وما تساوى منها قطعةٌ واحدة
     */
    public static function over(string $head, array $companies, array $starts, string $from, string $to): array
    {
        $days = [$from, ...array_values($starts), ...(new self($head, $companies, $to))->turns($from, $to)];
        $days = array_values(array_unique(array_filter($days, fn (string $d) => $d >= $from && $d <= $to)));
        sort($days);
        $out = array_fill_keys($companies, []);
        foreach ($days as $n => $day) {
            // المجموعةُ كما كانت ذلك اليوم: ما يملكه من لم يدخلها بعدُ لغير المسيطرين
            $then = array_values(array_filter($companies, fn (string $c) => $day >= ($starts[$c] ?? $from)));
            $until = isset($days[$n + 1]) ? CarbonImmutable::parse($days[$n + 1], 'UTC')->subDay()->toDateString() : $to;
            foreach ((new self($head, $then, $day))->all() as $c => $i) {
                $last = count($out[$c]) - 1;
                if ($last >= 0 && $out[$c][$last]['percent'] === $i['percent'] && $out[$c][$last]['why'] === $i['why']) $out[$c][$last]['to'] = $until;
                else $out[$c][] = ['from' => $day, 'to' => $until] + $i;
            }
        }

        return $out;
    }

    /** الأيّامُ التي يتبدّل فيها سجلُّ ملّاكٍ بعد `$from` وحتى `$to` @return list<string> */
    private function turns(string $from, string $to): array
    {
        $out = [];
        foreach ($this->entities as $x) {
            if ($x['entity'] === null) continue;
            foreach (FactBook::about($x['entity'])->stated()->where('fact_key', 'shareholder')->whereDate('effective_from', '<=', $to)->where(fn ($w) => $w->whereNull('effective_to')->orWhereDate('effective_to', '>=', $from))->orderBy('id')->get() as $f) {
                $out[] = $f->from();
                if ($f->to() !== null) $out[] = CarbonImmutable::parse($f->to(), 'UTC')->addDay()->toDateString();
            }
        }

        return array_values(array_filter($out, fn (string $d) => $d > $from && $d <= $to));
    }

    /** الكياناتُ التي قُرئ سجلُّها: من لا يرى الخاصَّ فيها كلِّها لا يرى النِّسب @return list<string> */
    public function entityIds(): array
    {
        return array_values(array_unique(array_filter(array_map(fn (array $e) => $e['entity']?->id, $this->entities))));
    }

    /** @return array{percent: ?string, why: ?string} */
    private function of(string $company): array
    {
        if ($company === $this->head) return ['percent' => '100', 'why' => null];
        $head = $this->entities[$this->head];
        if ($head['entity'] === null) return ['percent' => null, 'why' => 'الشركةُ الأمّ: ' . $head['why']];
        $e = $this->entities[$company];
        if ($e['entity'] === null) return ['percent' => null, 'why' => $e['why']];
        $r = $this->reaches((string) $e['entity']->id, []);

        return is_string($r) ? ['percent' => null, 'why' => $r] : ['percent' => (string) $r->strippedOfTrailingZeros(), 'why' => null];
    }

    /** نسبةُ الأمِّ في كيان: ما تملكه، وما يملكه كيانُ عضوٍ آخرَ بقدر ما تملك فيه @param list<string> $path @return BigDecimal|string أو لماذا لا تُعرف */
    private function reaches(string $entity, array $path): BigDecimal|string
    {
        $head = (string) $this->entities[$this->head]['entity']?->id;
        if ($entity === $head) return BigDecimal::of(100);
        if (in_array($entity, $path, true)) return 'شركتان في المجموعة تملك كلٌّ منهما في الأخرى، فالنسبةُ لا تُحسب من السجلّ وحده';
        $r = $this->register($entity);
        if ($r['why'] !== null) return $r['why'];
        $sum = BigDecimal::zero();
        foreach ($r['held'] as $holder => $share) {
            $up = $this->reaches((string) $holder, [...$path, $entity]);
            if (is_string($up)) return $up;
            $sum = $sum->plus(BigDecimal::of($share)->multipliedBy($up)->dividedByExact(100));
        }

        return $sum;
    }

    /** ما يملكه كياناتُ المجموعة في هذا الكيان ذلك اليوم @return array{held: array<string, string>, why: ?string} */
    private function register(string $entity): array
    {
        if (isset($this->registers[$entity])) return $this->registers[$entity];
        $e = collect($this->entities)->pluck('entity')->filter()->firstWhere('id', $entity);
        $no = fn (string $why) => $this->registers[$entity] = ['held' => [], 'why' => $why];
        if ($e === null) return $no('كيانٌ خارج المجموعة');
        $o = Ownership::of(FactBook::on($e, $this->day, true)->where('fact_key', 'shareholder')->values());
        if ($o['state'] !== 'complete') return $no('سجلُّ ملّاكها في ' . $this->day . ': ' . Ownership::STATES[$o['state']]);
        if (count($o['classes']) > 1) return $no('لها أكثرُ من فئة حصص، ونصيبُ كلِّ فئةٍ من الربح لا يقوله السجلّ');
        $mine = collect($this->entities)->pluck('entity')->filter()->keyBy('id');
        $held = [];
        foreach ($o['classes'][0]['holders'] as $h) {
            $said = $h->said();
            $id = (string) ($said['holder_entity_id'] ?? '');
            if ($id !== '' && isset($mine[$id])) {
                $held[$id] = (string) BigDecimal::of($held[$id] ?? '0')->plus(Ownership::share($h));
            } elseif ($id === '' && $mine->contains(fn (LegalEntity $m) => self::isNamed((string) ($said['name'] ?? ''), $m))) {
                return $no('في سجلِّ ملّاكها اسمُ شركةٍ من المجموعة لم يُربط بكيانها');   // وإلا عُدّ نصيبُها لغير المسيطرين
            }
        }

        return $this->registers[$entity] = ['held' => $held, 'why' => null];
    }

    private static function isNamed(string $name, LegalEntity $e): bool
    {
        $name = Names::plain($name);

        return $name !== '' && in_array($name, array_filter([Names::plain((string) $e->name_ar), Names::plain((string) $e->name_en)]), true);
    }
}
