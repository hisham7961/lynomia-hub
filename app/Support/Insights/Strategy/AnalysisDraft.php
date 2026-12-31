<?php

namespace App\Support\Insights\Strategy;

use App\Models\Strategy\Plan;
use App\Models\Strategy\PlanVersion;
use App\Models\Strategy\Point;
use App\Models\User;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Auditor\AuditorAi;
use App\Support\Ai\FollowUp\FollowUp;
use App\Support\Ai\GovernedCompletion;
use App\Support\Ai\Privacy\Classification;
use App\Support\Ai\Privacy\Sensitivity;
use App\Support\Ai\Reports\ProjectReportDigest;
use App\Support\Ai\Routing\AiPurposes;
use App\Support\Ai\Verify\FigureCheck;
use App\Support\Insights\Decisions\Evidence;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Planning/{AnalysisDesk,AnalysisDrawn}.php
 *
 * مسودةُ تحليلٍ يكتبها الذكاء من سجلّاتٍ يقرؤها طالبُها في هذه الشركة. كلُّ بندٍ يذكر سجلَّه، وما لا يذكر سجلّاً
 * أُعطي له أو كتب رقماً ليس فيه يُسقَط. والباقي اقتراحٌ خارجَ الخطة حتى يقبله إنسانٌ بنداً بنداً.
 */
final class AnalysisDraft
{
    private const FEATURE = 'strategy_draft';

    /** سجلّاتٌ من كلِّ نوع */
    private const EACH = 15;

    private const MOST = 12;

    /** ما يُرسَل من كلِّ وحدة: لا مبلغَ ولا اسمَ شخص ولا نصَّ حرّاً سوى العنوان */
    private const SENDS = ['okrs' => ['title', 'status', 'progress', 'due'], 'projects' => ['name', 'status', 'progress', 'launchExp'], 'issues' => ['title', 'kind', 'severity', 'status', 'due']];

    private const SYSTEM = 'أنت تساعد في كتابة تحليلٍ لوضع شركة: قوةٌ وضعفٌ من داخلها، وفرصةٌ وتهديدٌ من خارجها. تتسلّم سجلّاتٍ لكلٍّ منها رمزٌ في `ref`. '
        . 'اكتب بنوداً تقولها هذه السجلّاتُ وحدَها، ولا تذكر سبباً لم تذكره، ولا رقماً ليس فيها، ولا شيئاً عن السوق ليس منها. وإن لم تكفِ لبندٍ فاتركه. '
        . 'الشكل: {"points": [{"place": "strength" أو "weakness" أو "opportunity" أو "threat"، "text": جملةٌ أو جملتان بعربيّةٍ واضحة، "refs": [رموزُ السجلّات التي تسنده]}]}. ثمانيةُ بنودٍ على الأكثر.';

    public static function enabled(): bool
    {
        return (string) setting('ai.strategy_draft', '0') === '1' && ProjectReportDigest::profile() !== null;
    }

    /** @return array{saved: int, dropped: int} */
    public static function write(User $u, Plan $p): array
    {
        abort_unless(PlanAccess::mayWrite($u, (string) $p->company_id), 403, 'كتابةُ الخطة لمن يعدّل الأهداف في هذه الشركة');
        self::refuse(! self::enabled(), 'مسودةُ التحليل بالذكاء مطفأة. يفعّلها المالكُ من الإعدادات.');
        self::refuse(PlanDesk::latest($p)->state !== 'draft', 'هذه النسخةُ مغلقة. افتح نسخةً جديدة لتغيّر فيها.');
        $records = self::records($u, (string) $p->company_id);
        self::refuse(count($records) < 3, 'السجلّاتُ التي تقرؤها في هذه الشركة أقلُّ من أن يُبنى عليها تحليل.');

        $profile = ProjectReportDigest::profile();
        self::refuse($profile === null, 'لا نموذجَ جاهزاً لكتابة المسودة.');
        $auth = GovernedCompletion::authorize($u, $profile, self::FEATURE, 'plan:' . $p->id . ':' . Str::uuid());
        self::refuse(! $auth['ok'], 'لا يُسمح لحسابك بهذا النداء الآن (' . ($auth['code'] ?: AskFailures::POLICY_DENIED) . ').');
        $gc = GovernedCompletion::open($profile, ['research_id' => (string) $p->id] + $auth['gov'], ['feature' => AiPurposes::DIGEST, 'max_calls' => 1, 'max_output' => 1500, 'in_tokens' => 4000])->forCompany((string) $p->company_id);
        $gc->carrying(Classification::highest(...array_map(fn (string $m) => Sensitivity::of($m, ...self::SENDS[$m]), array_keys(self::SENDS))));
        $res = FollowUp::call($gc, self::SYSTEM, ['records' => array_map(fn ($r) => $r['sent'], array_values($records))]);
        self::refuse(! $res['ok'], 'لم تصل مسودةٌ صالحة (' . ($res['code'] ?? '') . '). أعد المحاولة.');

        [$points, $dropped] = self::checked($res['json'], $records);
        PlanDesk::draft($u, $p, function (PlanVersion $v) use ($u, $p, $points) {
            foreach ($v->points()->where('suggested', true)->get() as $old) $old->delete();   // مسودةٌ جديدة تحلّ محلَّ ما لم يُحسم
            $pos = (int) $v->points()->max('pos');
            foreach ($points as $one) {
                $row = Point::query()->create(['version_id' => $v->id, 'key' => (string) Str::uuid(), 'pos' => ++$pos, 'kind' => 'swot', 'place' => $one['place'], 'text' => $one['text'], 'suggested' => true, 'by_ai' => true]);
                foreach ($one['refs'] as $r) Evidence::attach($u, PointEvidence::MODULE, PointEvidence::record((string) $row->key), ['role' => 'supports', 'kind' => 'record', 'link' => route('m.show', [$r['module'], $r['id']])], (string) $p->company_id);
            }
            PlanDesk::log($p, 'مسودة تحليل من الذكاء: ' . count($points));
        });

        return ['saved' => count($points), 'dropped' => $dropped];
    }

    /** يقبله إنسانٌ فيصير من التحليل، ويبقى مكتوباً أنه بدأ من الذكاء */
    public static function accept(User $u, Plan $p, string $key): void
    {
        PlanDesk::draft($u, $p, function (PlanVersion $v) use ($u, $p, $key) {
            /** @var Point $one */
            $one = $v->points()->where('key', $key)->where('suggested', true)->firstOrFail();
            $one->update(['suggested' => false, 'accepted_by' => $u->id]);
            PlanDesk::log($p, 'قبول بند تحليل من الذكاء');
        });
    }

    /** @return array<string, array{module: string, id: string, sent: array<string, mixed>}> */
    private static function records(User $u, string $companyId): array
    {
        $out = [];
        foreach (self::SENDS as $module => $keys) {
            $q = hub_read($module, $u);
            if ($q === null) continue;
            $fields = collect(hub_mod($module)['fields'])->whereIn('key', $keys)->filter(fn ($f) => hub_field_mode($u, $module, $f['key']) !== 'hide');
            if (! $fields->contains('key', (string) hub_mod($module)['display'])) continue;
            foreach ($q->where('company_id', $companyId)->orderByDesc('updated_at')->orderBy('id')->limit(self::EACH)->get(['id', ...$fields->pluck('col')]) as $row) {
                $ref = 'R' . (count($out) + 1);
                $sent = ['ref' => $ref, 'kind' => hub_mod($module)['label']];
                foreach ($fields as $f) if (filled($row->{$f['col']})) $sent[$f['label']] = $f['type'] === 'num' ? PlanStanding::plain($row->{$f['col']}) : FollowUp::clip(substr((string) $row->{$f['col']}, 0, $f['type'] === 'date' ? 10 : 2000), 200);
                $out[$ref] = ['module' => $module, 'id' => (string) $row->id, 'sent' => $sent];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $json
     * @param  array<string, array{module: string, id: string, sent: array<string, mixed>}>  $records
     * @return array{0: list<array{place: string, text: string, refs: list<array{module: string, id: string}>}>, 1: int}
     */
    private static function checked(array $json, array $records): array
    {
        $said = is_array($json['points'] ?? null) ? array_values($json['points']) : [];
        $out = [];
        foreach (array_slice($said, 0, self::MOST) as $x) {
            $text = is_array($x) ? AuditorAi::str($x['text'] ?? '', 500) : '';
            $place = is_array($x) && is_string($x['place'] ?? null) ? $x['place'] : '';
            $refs = is_array($x) && is_array($x['refs'] ?? null) ? array_values(array_unique(array_filter($x['refs'], 'is_string'))) : [];
            if ($text === '' || ! isset(PlanDesk::PLACES['swot'][$place]) || $refs === [] || array_diff($refs, array_keys($records))) continue;
            $check = new FigureCheck();
            foreach ($refs as $r) $check->measuredIn(implode(' . ', array_map('strval', $records[$r]['sent'])));
            $check->measured(count($refs));
            if ($check->unmatched($text) !== []) continue;
            $out[] = ['place' => $place, 'text' => $text, 'refs' => array_map(fn ($r) => ['module' => $records[$r]['module'], 'id' => $records[$r]['id']], array_slice($refs, 0, 5))];
        }

        return [$out, count($said) - count($out)];
    }

    private static function refuse(bool $when, string $why): void
    {
        if ($when) throw ValidationException::withMessages(['plan' => $why]);
    }
}
