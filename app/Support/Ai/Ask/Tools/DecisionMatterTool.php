<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\Decision;
use App\Models\DecisionOption;
use App\Models\User;
use App\Support\Insights\Decisions\Criteria;
use App\Support\Insights\Decisions\DecisionCase;
use App\Support\Insights\Decisions\Evidence;
use Illuminate\Database\Eloquent\Model;

/** قضيةُ القرار كما كُتبت: خياراتُها وما قيل عن كلٍّ منها، ودليلُها ممّا يراه. لا يكتب فيها ولا يختار */
final class DecisionMatterTool extends MatterTool
{
    public const KEY = 'hub_decision_case';

    public function key(): string
    {
        return self::KEY;
    }

    protected function module(): string
    {
        return 'decisions';
    }

    protected function about(): string
    {
        return 'القرارُ المعروض عليك: خياراتُه وما كُتب عن كلٍّ منها ودليلُه. رأيُك فيه استشاريّ، والاختيارُ لإنسان.';
    }

    protected function find(User $u, string $id): ?Model
    {
        // خياراتُ القضية تعليلٌ للقرار: من حُجب عنه سببُه لا تُقرأ له
        return hub_can($u, 'decisions', 'v') && hub_field_mode($u, 'decisions', 'reason') !== 'hide' && hub_field_mode($u, 'decisions', 'title') !== 'hide'
            ? hub_scope(Decision::query(), 'decisions', $u)->where('id', $id)->first() : null;
    }

    protected function read(User $u, Model $row): array
    {
        $r = DecisionCase::current((string) $row->getKey());
        $said = fn (string $k, ?string $v) => $v === null ? null : Criteria::STATED[$k][$v][1] ?? null;
        $rows = [array_filter(['decision' => self::text($row->getAttribute('title')), 'reason' => self::text($row->getAttribute('reason')), 'currency' => $r?->currency, 'cash_available' => $r?->cash_available,
            'measured_by' => $r?->measure, 'unit' => $r?->measure_unit, 'now' => $r?->before_value, 'expected' => $r?->expected_value], fn ($v) => $v !== null && $v !== '')];
        $names = [];
        foreach ($r === null ? [] : $r->options as $o) {
            /** @var DecisionOption $o */
            $names[(string) $o->id] = $o->name;
            $rows[] = array_filter(['option' => $o->name, 'about' => self::text($o->note), 'expected_net_12_months' => $o->gain, 'net_in_bad_case' => $o->worst, 'cash_needed' => $o->cash_need, 'law' => $said('law', $o->law), 'goals' => $said('goals', $o->goals),
                'ability' => $said('ability', $o->ability), 'market' => $said('reaction', $o->reaction), 'worst_risk' => self::text($o->risk)], fn ($v) => $v !== null && $v !== '');
        }
        $ev = Evidence::read($u, 'decisions', (string) $row->getKey());
        foreach ($ev['rows']->take(20) as $e) {
            $rows[] = array_filter(['evidence' => Evidence::ROLES[$e['role']] ?? $e['role'], 'kind' => Evidence::KINDS[$e['kind']] ?? 'ملف', 'about_option' => $names[(string) $e['option']] ?? null, 'record' => $e['label'], 'field' => $e['figure']['label'] ?? null, 'value' => $e['figure']['value'] ?? null,
                'says' => self::text($e['statement']), 'seen_on' => $e['seen_on']?->toDateString(), 'no_longer_holds' => $e['stale']], fn ($v) => $v !== null && $v !== '');
        }

        return ['rows' => $rows, 'note' => 'أرقامُ الخيارات تقديراتٌ كتبها من درس القرار، ولم تُقَس.' . ($ev['withheld'] || $ev['rows']->count() > 20 ? ' وله دليلٌ لا يظهر لك هنا، فلا تقل إنه بلا دليل.' : ''), 'seen' => ['evidence' => self::marks($ev['rows']->take(20))]];
    }

    /** ومن يقرأ الرأيَ يرى كلَّ دليلٍ بُني عليه كما قُرئ */
    public function stillVisible(User $u, array $seen): bool
    {
        $id = (string) ($seen['id'] ?? '');
        if ($this->find($u, $id) === null) return false;
        $was = array_filter((array) ($seen['evidence'] ?? []), 'is_string');

        return $was === [] || array_diff_assoc($was, self::marks(Evidence::read($u, 'decisions', $id)['rows'])) === [];
    }

    /** @param iterable<array<string, mixed>> $rows @return array<string, string> */
    private static function marks(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $e) $out[(string) $e['id']] = md5((string) json_encode([$e['label'], $e['figure'], $e['statement']], JSON_UNESCAPED_UNICODE));

        return $out;
    }
}
