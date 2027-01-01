<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Web\WorthController;
use App\Models\Strategy\Improvement;
use App\Models\User;
use App\Support\Insights\Strategy\Flow\FlowBook;
use App\Support\Insights\Strategy\Flow\OrderFlows;
use App\Support\Insights\Strategy\Flow\Stays;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Insights\Strategy\Worth\Stage;
use App\Support\Insights\Strategy\Worth\WorthBook;
use App\Support\Insights\Strategy\Worth\WorthDesk;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** قيمةُ التحسينات وأين يقف العمل على الجوال: قراءةٌ بقارئ الشاشة نفسِه، وتصديقُ قيمةٍ قيست. وما عدا ذلك يُكتب في الويب */
class MobileWorthController extends MobileSectionController
{
    protected const SECTION = SectionAccess::VALUE;

    /** غرضُ تأكيد الهوية لتصديق القيمة */
    public const STEPUP_ATTEST = 'action:okrs:attest_value';

    /** `GET ops/strategy/value?company=` */
    public function improvements(Request $r): Response
    {
        $u = $this->reader($r);
        $at = $this->chosen($r, $u);
        $all = WorthBook::all($u, $at['company']);

        return $this->ok($at + ['groups' => array_map(fn (string $k) => ['stage' => $k, 'label' => Stage::NAMES[$k], 'count' => $all['counts'][$k], 'items' => array_map(self::row(...), $all['groups'][$k])], array_keys($all['groups'])), 'more' => $all['more']]);
    }

    /** `GET ops/strategy/value/{id}` */
    public function improvement(Request $r, string $id): Response
    {
        $u = $this->reader($r);

        return $this->ok(self::whole($u, $this->found(fn () => WorthBook::one($u, $id))));
    }

    /** `POST ops/strategy/value/{id}/attest` — الحقُّ أولاً، ثم تأكيدُ الهوية، ثم ما كُتب */
    public function attest(Request $r, string $id): Response
    {
        $u = $this->reader($r);
        $i = $this->found(fn () => WorthBook::one($u, $id));
        $bar = WorthDesk::bar($u, $i);
        abort_if($bar !== null, 403, (string) $bar);
        if ($stop = $this->requireStepUp($r, self::STEPUP_ATTEST)) return $stop;

        return $this->idempotent($r, function () use ($r, $u, $i): Response {
            $in = WorthController::typed($r, WorthController::rules('attest'));
            WorthDesk::attest($u, $i, $in, $in['seen']);

            return $this->ok(self::whole($u, $i->refresh()), 201);
        });
    }

    /** `GET ops/strategy/processes?company=&days=` */
    public function processes(Request $r): Response
    {
        $u = $this->reader($r);
        $at = $this->chosen($r, $u);
        $days = self::days($r);

        return $this->ok($at + self::window($days) + ['reads' => FlowBook::open($u, $at['company']) !== [], 'items' => array_map(self::process(...), FlowBook::all($u, $at['company'], $days)), 'orders' => OrderFlows::of($u, $at['company'])]);
    }

    /** `GET ops/strategy/processes/{module}?company=&days=` */
    public function flow(Request $r, string $module): Response
    {
        $u = $this->reader($r);
        $at = $this->chosen($r, $u);
        $days = self::days($r);

        return $this->ok($at + self::window($days) + self::process($this->found(fn () => FlowBook::one($u, $at['company'], $module, $days))));
    }

    private static function days(Request $r): int
    {
        $days = (int) hub_str($r->query('days'));

        return isset(FlowBook::DAYS[$days]) ? $days : 90;
    }

    /** @return array{days: int, periods: list<array{key: string, label: string}>} */
    private static function window(int $days): array
    {
        return ['days' => $days, 'periods' => self::pairs(FlowBook::DAYS)];
    }

    /** @param array<string, mixed> $i من `WorthBook` @return array<string, mixed> */
    private static function row(array $i): array
    {
        return self::only($i, 'id', 'company_id', 'name', 'stage', 'stage_label', 'said', 'module', 'record_id', 'kind', 'record', 'numbers', 'gauge', 'days', 'done_on', 'from', 'to', 'expected', 'measured', 'attested', 'yours');
    }

    /** @return array<string, mixed> */
    private static function whole(User $u, Improvement $i): array
    {
        $p = WorthBook::page($u, $i);
        $waits = $p['stage'] === 'measured';
        $may = $waits && $p['bar'] === null;

        return self::row($p) + self::only($p, 'base', 'by', 'on', 'values', 'blocked', 'near', 'meanwhile_more') + ['meanwhile' => array_map(fn (array $c) => self::only($c, 'name', 'on'), $p['meanwhile']),
            'attest' => ['may' => $may, 'why_not' => $waits ? $p['bar'] : null, 'most' => $may ? $p['most'] : null, 'unit' => $may ? $p['unit'] : null, 'seen' => $may ? $p['seen'] : null]];
    }

    /** @param array<string, mixed> $p من `FlowBook::one` @return array<string, mixed> */
    private static function process(array $p): array
    {
        $took = fn (array $s) => ['count' => $s['count'], 'median' => self::span($s['median']), 'mean' => self::span($s['mean']), 'was' => self::span($s['was']), 'was_count' => $s['was_count']];

        return self::only($p, 'module', 'name', 'standing', 'late', 'now', 'where', 'passed', 'back', 'unmeasured') + ['whole' => $took($p['whole']),
            'stages' => array_map(fn (array $s) => self::only($s, 'name', 'others', 'standing', 'share', 'limit', 'late', 'kept', 'said') + ['oldest' => self::span($s['oldest'])] + $took($s), $p['stages']),
            'oldest' => array_map(fn (array $o) => self::only($o, 'id', 'title', 'stage', 'late') + ['age' => self::span($o['age'])], $p['oldest'])];
    }

    /** مدةٌ بالثواني ومعها كما تُقرأ @return array{seconds: int, said: string}|null */
    private static function span(?int $seconds): ?array
    {
        return $seconds === null ? null : ['seconds' => $seconds, 'said' => Stays::said($seconds)];
    }
}
