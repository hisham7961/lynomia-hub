<?php

namespace App\Support\Insights\Commerce;

use App\Models\Company;
use App\Models\User;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorAudience;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\RemovedSource;
use Illuminate\Support\Facades\DB;

/**
 * **راصدُ حالاتٍ في شركة** — لكلِّ حالةٍ (صنفٍ أو عميل) تنبيهٌ واحد، وللشركة كلِّها اقتراحُ مهمّةٍ واحد.
 *
 * على مثال `SalesWatch`: المجهولُ لا يُنبّه ولا يُشفي (مصدرٌ متوقّفٌ يُبقي ما كان)، والزوالُ يُغلق، والإطفاءُ يُغلق كلَّ
 * مفتوحٍ ويسحب الاقتراح. والمفتوحُ معاً `MAX_OPEN` على الأكثر، الأهمُّ أوّلاً، والبقيّةُ في الشاشة: مئةُ جرسٍ لا يقرؤها أحد.
 * فإن امتلأت الخاناتُ وظهر أهمُّ أُغلق الأدنى رتبةً له، فلا يُسكت صغيرٌ قديمٌ خبراً أكبر.
 */
abstract class CaseWatch
{
    public const MAX_OPEN = 10;

    /** عودةُ الحالة خلال أسبوعٍ وقوعٌ واحد */
    private const REOPEN_MINUTES = 7 * 1440;

    abstract public function feature(): string;

    /** مجالُ التنبيه وشاشتُه وحقُّه (`MirrorAudience`) */
    abstract public function domain(): string;

    /** نوعُ الاقتراح في `ProposalService::KINDS` */
    abstract public function kind(): string;

    /** وحدةُ Hub التي يتبعها التنبيه */
    abstract public function module(): string;

    /** ما يلزمه غيرُ القدرة: مصدرٌ مربوطٌ ومجالٌ مفعَّل */
    abstract protected function linked(string $companyId): bool;

    /**
     * @return array{raise: array<string, array<string, mixed>>, hold: list<string>, still: list<string>}|null
     *     `raise` ما يُنبَّه عليه بترتيب أهمّيّته، و`hold` ما يُبقي تنبيهاً قائماً، ومنه ما في `raise`، بترتيب الأهمّيّة نفسِه.
     *     و`still` كلُّ ما لم يتعافَ وإن خرج من التنبيه. null = الأرقامُ غيرُ معلومةٍ اليوم
     */
    abstract protected function cases(string $companyId): ?array;

    /** @return array{outcome: string, open: int, raised: int, closed: int} outcome: off · unknown · ok · unavailable */
    public function check(string $companyId): array
    {
        $open = $this->open($companyId);
        if (Company::query()->find($companyId) === null || ! $this->watched($companyId)) {
            $why = RemovedSource::note($companyId);
            foreach (array_keys($open) as $key) AlertEngine::settle($this->key($companyId, $key), $why);
            if ($this->followUp() !== null) ProposalService::withdrawAction($this->kind(), $companyId);

            return ['outcome' => 'off', 'open' => 0, 'raised' => 0, 'closed' => count($open)];
        }
        if (($c = $this->cases($companyId)) === null) return ['outcome' => 'unknown', 'open' => count($open), 'raised' => 0, 'closed' => 0];

        $closed = $raised = 0;
        $hold = array_flip($c['hold']);
        foreach (array_keys($open) as $key) {
            if (isset($hold[$key])) continue;
            AlertEngine::settle($this->key($companyId, $key));
            unset($open[$key]);
            $closed++;
        }
        $readers = $this->readers($companyId);
        foreach ($c['raise'] as $key => $f) {
            if (! isset($open[$key]) && count($open) >= self::MAX_OPEN) {
                $least = array_key_last(array_intersect_key($hold, $open));   // `$hold` بالأهمّيّة، فآخرُ مفتوحٍ فيه أدناها
                if ($least === null || $hold[$least] < $hold[$key]) break;
                AlertEngine::settle($this->key($companyId, (string) $least));
                unset($open[$least]);
                $closed++;
            }
            $told = AlertEngine::raise($this->key($companyId, $key), $f + ['module' => $this->module(), 'company_id' => $companyId, 'severity' => 'high', 'domain' => $this->domain(),
                'recipients' => $readers, 'reopen_after_min' => self::REOPEN_MINUTES]);
            if ($told['outcome'] === 'unavailable') return ['outcome' => 'unavailable', 'open' => 0, 'raised' => 0, 'closed' => $closed];
            if ($told['outcome'] !== 'updated') $raised++;
            $open[$key] = true;
        }
        $follow = $this->followUp();
        $follow?->recovered($companyId, $c['still']);
        $follow?->propose($companyId);

        return ['outcome' => 'ok', 'open' => count($open), 'raised' => $raised, 'closed' => $closed];
    }

    /** اقتراحُ المهمّة الذي يتبع هذا الراصد، أو null لما لا تُقترح له مهمّة */
    protected function followUp(): ?CaseFollowUp
    {
        return CaseFollowUp::of($this);
    }

    public function watched(string $companyId): bool
    {
        return CompanyFeatures::on($this->feature(), $companyId) && $this->linked($companyId);
    }

    /** المفعَّلةُ، وما أُطفئ وبقي له تنبيهٌ مفتوح @return list<string> */
    public function companies(?string $only = null): array
    {
        $open = $this->alerts()->whereNotNull('company_id')->when($only !== null, fn ($q) => $q->where('company_id', $only))->orderBy('id')->pluck('company_id')->map('strval')->all();

        return array_values(array_unique([...CompanyFeatures::onlyEnabled($this->feature(), $only === null ? null : [$only]), ...$open]));
    }

    /** الحالاتُ المفتوحة: مفتاحُها ⇒ وقوعُها (`id:episode`) ومنذ متى @return array<string, array{episode: string, since: string}> */
    public function open(string $companyId): array
    {
        $out = [];
        $prefix = $this->key($companyId, '');
        foreach ($this->alerts()->where('company_id', $companyId)->orderBy('id')->get(['id', 'episode', 'first_at', 'dedup_key']) as $r) {
            $out[substr((string) $r->dedup_key, strlen($prefix))] = ['episode' => $r->id . ':' . $r->episode, 'since' => (string) $r->first_at];
        }

        return $out;
    }

    /** أرقامُ صفوف التنبيه لهذه الحالات، مفتوحةً أو مغلقة: صفٌّ واحدٌ للحالة مهما تكرّر وقوعُها @param list<string> $cases @return list<string> */
    public function idsOf(string $companyId, array $cases): array
    {
        $out = [];
        foreach (array_chunk($cases, 500) as $some) {
            array_push($out, ...DB::table('alert_instances')->whereIn('dedup_key', array_map(fn (string $k) => $this->key($companyId, $k), $some))->orderBy('id')->pluck('id')->map('strval')->all());
        }

        return $out;
    }

    private function alerts(): \Illuminate\Database\Query\Builder
    {
        return DB::table('alert_instances')->whereNull('rule_id')->where('domain', $this->domain())->where('status', '!=', 'resolved');
    }

    public function key(string $companyId, string $case): string
    {
        return $this->domain() . ':' . $companyId . ':' . $case;
    }

    /** من يقرأ هذه الشاشةَ الآن @return list<string> */
    protected function readers(string $companyId): array
    {
        $ids = [];
        foreach (User::with('role')->where('status', User::STATUS_ACTIVE)->orderBy('id')->get() as $u) {
            /** @var User $u */
            if (MirrorAudience::companies($this->domain(), $u, [$companyId]) !== []) $ids[] = (string) $u->id;
        }

        return $ids;
    }

    protected static function mirrored(string $companyId): bool
    {
        return MirrorScope::forCompany($companyId)->isNotEmpty();
    }
}
