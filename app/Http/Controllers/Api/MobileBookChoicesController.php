<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Web\BookChoicesController;
use App\Support\Insights\Books\Choices\ChoiceDesk;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Books\Books;
use App\Support\Platform\Api;
use App\Support\Sources\MirrorScope;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** أنواعُ الضرائب وحساباتُ المالك والقروض على الجوال: قارئُ شاشة الويب وبابُها نفسُهما */
class MobileBookChoicesController extends MobileWorkflowController
{
    public const STEPUP = 'action:entries:books_choice';

    /** `GET ops/books/choices?of=tax|role` */
    public function choices(Request $r): Response
    {
        [$deny, $open] = $this->opened($r);
        if ($deny) return $deny;
        $of = SalesScreen::word($r->query(), 'of') ?: $open[0];
        $all = ChoiceDesk::companies($r->user(), $of);
        $pick = SalesScreen::word($r->query(), 'company') ?: (string) array_key_first($all);
        if (! isset($all[$pick])) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'لا شيءَ بهذه الاختيارات');
        $b = Books::for($r->user(), $pick);
        $s = ChoiceDesk::state($r->user(), $b, $of);
        $said = $s['stop'] === null ? BookChoicesController::recorded($b, $of) : ['period' => null, 'recorded' => [], 'kinds' => []];

        return $this->ok(['company' => $pick, 'companies' => self::listed($all), 'of' => $of, 'sections' => self::listed(array_intersect_key(ChoiceDesk::TITLES, array_flip($open))), 'choices' => self::listed($s['choices']), 'currency' => $s['stop'] === null ? $b->currency : null,
            'reason' => $s['stop'], 'can' => $s['can'], 'waiting' => $s['waiting'], 'unsaid' => $s['unsaid'], 'period' => $said['period'], 'totals' => array_map(fn (string $k, string $v) => ['label' => $k, 'amount' => $v], array_keys($said['kinds']), $said['kinds']),
            'accounts' => $s['rest'], 'step_up_purpose' => self::STEPUP,
            'items' => array_map(function (array $x) use ($said) {
                $c = $x['choice'] === null ? null : $x['confirmed'];

                return array_intersect_key($x, array_flip(['key', 'code', 'name', 'facts', 'allowed', 'choice', 'lapsed'])) + ['choice_label' => $x['choice'] === null ? null : $x['choice_label'], 'by' => $c['by'] ?? null, 'second' => $c['second'] ?? null, 'confirmed_at' => self::iso($c['second_at'] ?? null), 'note' => $c['note'] ?? null,
                    'asked' => $x['asked'] === null ? null : ['at' => self::iso($x['asked']['at'])] + array_intersect_key($x['asked'], array_flip(['id', 'choice', 'label', 'by', 'note', 'why', 'confirm', 'refuse', 'withdraw'])), 'recorded' => $said['recorded'][$x['key']] ?? null];
            }, $s['rows'])]);
    }

    /** `POST ops/books/choices` — اقتراحٌ أو اعتمادُه أو رفضُه أو سحبُه */
    public function actChoice(Request $r): Response
    {
        [$deny] = $this->opened($r);
        if ($deny) return $deny;
        $in = $r->validate(BookChoicesController::rules());
        $no = ChoiceDesk::refusal($r->user(), $in['company'], $in['of'], $in['do']);
        if ($no !== null) return $no['code'] === 'missing' ? Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود') : Api::error(Api::FORBIDDEN, 403, $no['why']);
        if (ChoiceDesk::DOES[$in['do']] && ($stop = $this->requireStepUp($r, self::STEPUP))) return $stop;

        return $this->idempotent($r, function () use ($r, $in): Response {
            $res = ChoiceDesk::act($r->user(), $in['company'], $in['of'], $in['do'], $in);

            return match (true) {
                $res['ok'] => $this->ok(['state' => $res['code']]),
                $res['code'] === 'missing' => Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود'),
                in_array($res['code'], ['forbidden', 'second'], true) => Api::error(Api::FORBIDDEN, 403, (string) $res['why']),
                in_array($res['code'], ['changed', 'open', 'moved', 'same'], true) => Api::error(Api::CONFLICT, 409, (string) $res['why']),
                default => Api::error(Api::VALIDATION_FAILED, 422, (string) $res['why']),
            };
        });
    }

    /** @return array{0: ?Response, 1: list<string>} */
    private function opened(Request $r): array
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return [$deny, []];
        if (MirrorScope::deniedArea(Books::AREA, $r->user()) !== null || ($open = ChoiceDesk::open($r->user())) === []) return [Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك'), []];

        return [null, $open];
    }

    /** @param array<array-key, string> $of @return list<array{key: string, label: string}> */
    private static function listed(array $of): array
    {
        return array_map(fn ($k, string $v) => ['key' => (string) $k, 'label' => $v], array_keys($of), $of);
    }
}
