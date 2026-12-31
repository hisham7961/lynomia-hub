<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Web\BooksAuditController;
use App\Support\Insights\Books\Audit\AuditCatalogue;
use App\Support\Insights\Books\Audit\BooksFindings;
use App\Support\Insights\Books\Audit\FindingDecision;
use App\Support\Insights\Sales\SalesFollowUp;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Books\Books;
use App\Support\Platform\Api;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\SourceMonths;
use App\Support\Sources\SourceQuality;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** ما أُضيف للماليّة على الجوال: قارئُ شاشة الويب وبابُها نفسُهما */
class MobileFinanceController extends MobileWorkflowController
{
    /** `GET ops/sources` — ما اكتمل من أودو وما ينقص وهل يطابقه، لشركةٍ واحدة */
    public function sources(Request $r): Response
    {
        return $this->source($r, fn (string $id) => ['parts' => array_map(fn (array $p) => ['through' => self::iso($p['through']), 'check' => array_map(fn (array $c) => ['at' => self::iso($c['at'])] + $c, $p['check'] ?? []), 'open' => $p['open'] ?? null] + $p,
            SourceQuality::rows($r->user(), $id))]);
    }

    /** `GET ops/sources/months` — رقمٌ واحدٌ شهراً شهراً: ما في أودو وما عندنا والفرق */
    public function sourceMonths(Request $r): Response
    {
        return $this->source($r, function (string $id) use ($r) {
            $figures = SourceMonths::figures($r->user(), $id);
            $figure = is_string($f = $r->query('figure')) && $f !== '' ? $f : (string) array_key_first($figures);
            $m = SourceMonths::of($r->user(), $id, $figure);

            return $m === null ? null : ['figures' => self::keyed($figures), 'figure' => $figure, 'label' => $m['label'], 'now' => $m['now'], 'money' => $m['money'], 'off' => $m['off'],
                'rows' => array_map(fn (array $x) => ['records' => ['source' => $x['records'][0], 'mirror' => $x['records'][1]], 'at' => self::iso($x['at'])] + $x, $m['rows'])];
        });
    }

    /** `GET ops/books/audit` — ملاحظاتُ التدقيق وما فُحص وما لم يُفحص، لشركةٍ واحدة */
    public function audit(Request $r): Response
    {
        [$deny, $all] = $this->auditor($r);
        if ($deny) return $deny;
        $w = fn (string $k) => SalesScreen::word($r->query(), $k);
        $pick = $w('company') ?: (string) array_key_first($all);
        [$state, $check] = [$w('state') ?: 'waiting', $w('check') ?: null];
        if (! isset($all[$pick], BooksFindings::STATES[$state]) || ($check !== null && ! AuditCatalogue::known($check))) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'لا شيءَ بهذه الاختيارات');
        $b = Books::for($r->user(), $pick);
        $rows = BooksFindings::page($b, $r->user(), $state, $check, max(1, min(100_000, $r->integer('page', 1))));

        return $this->ok(['company' => $pick, 'companies' => self::keyed($all), 'state' => $state, 'states' => self::keyed(BooksFindings::STATES), 'counts' => BooksFindings::counts($b), 'names' => $b->names,
            'items' => array_map($this->finding(...), $rows->items()), 'count' => $rows->total(), 'page' => $rows->currentPage(), 'pages' => $rows->lastPage(),
            'checks' => array_map(fn (array $c) => ['years' => array_map(fn (array $y) => ['at' => self::iso($y['at'])] + $y, $c['years'])] + $c, BooksFindings::checks($b)), 'hidden' => BooksFindings::hidden($b)]);
    }

    /** `GET ops/books/audit/{id}` — ملاحظةٌ بمستندها وما قيل فيها */
    public function auditFinding(Request $r, string $id): Response
    {
        [$deny] = $this->auditor($r);
        if ($deny) return $deny;
        $one = BooksFindings::one($r->user(), $id);

        return $one === null ? Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود') : $this->ok($this->findingShape($r, $one));
    }

    /** `POST ops/books/audit/{id}/decision` — قرارُ الإنسان فيها، على ما رآه (`seen`) */
    public function decideFinding(Request $r, string $id): Response
    {
        [$deny] = $this->auditor($r);
        if ($deny) return $deny;

        return $this->idempotent($r, function () use ($r, $id): Response {
            $res = FindingDecision::decide($r->user(), $id, $r->validate(BooksAuditController::rules(), BooksAuditController::messages()));
            if (! $res['ok']) {
                return match ($res['code']) {
                    'missing' => Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود'),
                    'forbidden' => Api::error(Api::FORBIDDEN, 403, (string) $res['why']),
                    'changed' => Api::error(Api::CONFLICT, 409, (string) $res['why']),
                    default => Api::error(Api::VALIDATION_FAILED, 422, (string) $res['why']),
                };
            }

            return $this->ok($this->findingShape($r, (array) BooksFindings::one($r->user(), $id)));
        });
    }

    /** @return array{0: ?Response, 1: array<string, string>} */
    private function auditor(Request $r): array
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return [$deny, []];
        if (MirrorScope::deniedArea(Books::AREA, $r->user()) !== null || ($all = BooksFindings::companies($r->user())) === []) return [Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك'), []];

        return [null, $all];
    }

    /** @param array<string, mixed> $one @return array<string, mixed> */
    private function findingShape(Request $r, array $one): array
    {
        $may = $one['why'] === null;
        $task = $may && FindingDecision::mayOpenTask($r->user());

        return ['finding' => $this->finding($one['finding']), 'document' => array_diff_key($one['document'], ['url' => 1, 'link' => 1]), 'may_decide' => $may, 'why' => $one['why'], 'may_open_task' => $task && ! ($one['finding']['task']['open'] ?? false),
            'decisions' => self::keyed(array_map(fn (array $w) => $w[0], FindingDecision::WHAT)), 'people' => $task ? self::keyed(SalesFollowUp::assignable($one['books']->companyId)) : []];
    }

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private function finding(array $f): array
    {
        if ($f['decision'] !== null) $f['decision']['at'] = self::iso($f['decision']['at']);

        return ['first_seen' => self::iso($f['first_seen']), 'gone_at' => self::iso($f['gone_at']), 'back_at' => self::iso($f['back_at'])] + $f;
    }

    /** @param callable(string): ?array<string, mixed> $answer null = ليس لهذا القارئ */
    private function source(Request $r, callable $answer): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        if (MirrorScope::denied($r->user()) !== null || ($all = SourceQuality::companies($r->user())) === []) return Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك');
        $pick = is_string($c = $r->query('company')) && $c !== '' ? $c : (string) array_key_first($all);
        $data = isset($all[$pick]) ? $answer($pick) : null;

        return $data === null ? Api::error(Api::RESOURCE_NOT_FOUND, 404, 'لا شيءَ بهذه الاختيارات') : $this->ok($data + ['company' => $pick, 'companies' => self::keyed($all)]);
    }

    /** @param array<string, string> $of @return list<array{key: string, label: string}> */
    private static function keyed(array $of): array
    {
        return array_map(fn ($k, string $n) => ['key' => (string) $k, 'label' => $n], array_keys($of), array_values($of));
    }
}
