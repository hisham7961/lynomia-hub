<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Web\AccountKindsController;
use App\Http\Controllers\Web\BooksAuditController;
use App\Http\Controllers\Web\ClosingController;
use App\Http\Controllers\Web\CompanyChangesController;
use App\Http\Controllers\Web\CompanyCustomersController;
use App\Models\User;
use App\Support\Collaboration\NotificationLink;
use App\Support\Insights\Books\Audit\AuditCatalogue;
use App\Support\Insights\Books\Audit\BooksFindings;
use App\Support\Insights\Books\Audit\FindingDecision;
use App\Support\Finance\Closing\ClosingBalances;
use App\Support\Finance\Closing\Closings;
use App\Support\Finance\Rates\RateBook;
use App\Support\Insights\Books\Kinds\AccountSorting;
use App\Support\Insights\Changes\ChangeCatalogue;
use App\Support\Insights\Changes\ChangeFollowUp;
use App\Support\Insights\Changes\ChangeScreen;
use App\Support\Insights\Changes\PaymentLimit;
use App\Support\Insights\Changes\SupplierPrice;
use App\Support\Insights\Sales\SalesFollowUp;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Kinds\GivenKinds;
use App\Support\Metrics\Books\Kinds\KindList;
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

    /** `GET ops/exchange-rates` — السعرُ الذي يحكم يوماً بيومه ومن نشره. الإدخالُ من الويب */
    public function exchangeRates(Request $r): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        if (RateBook::denied($r->user()) !== null) return Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك');
        $day = SalesScreen::word($r->query(), 'day') ?: now()->toDateString();
        if (RateBook::day($day) === null) return Api::error(Api::VALIDATION_FAILED, 422, 'اليومُ بصيغة YYYY-MM-DD ولا يتجاوز اليوم');

        return $this->ok(['day' => $day, 'rates' => RateBook::latest($day)]);
    }

    public const STEPUP_CLOSING = 'action:entries:closing';

    /** `GET ops/closing` — حتى متى أُقفلت دفاترُ الشركة، وما ينتظر، وما يملكه القارئ */
    public function closing(Request $r): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        $all = Closings::companies($r->user());
        if ($all === []) return Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك');
        $pick = SalesScreen::word($r->query(), 'company') ?: (string) array_key_first($all);
        if (! isset($all[$pick])) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'لا شيءَ بهذه الاختيارات');
        $s = Closings::state($r->user(), $pick);
        $on = fn (array $x) => ['asked_at' => self::iso($x['asked_at']), 'decided_at' => self::iso($x['decided_at']), 'reopened_at' => self::iso($x['reopened_at'])] + $x;

        return $this->ok(['company' => $pick, 'companies' => self::keyed($all), 'closed_through' => $s['through'], 'waiting' => $s['waiting'] === null ? null : $on($s['waiting']), 'can' => $s['can'], 'why' => $s['why'], 'suggest' => $s['suggest'],
            'history' => array_map($on, $s['history']), 'step_up_purpose' => self::STEPUP_CLOSING]);
    }

    /** `GET ops/closing/{id}/balances` — الأرصدةُ التي أُقفلت عليها الفترة وما تبدّل منها في أودو */
    public function closingBalances(Request $r, string $id): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        $all = Closings::companies($r->user());
        if ($all === []) return Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك');
        $company = ClosingController::ownerOf($all, $id);
        $p = $company === null ? null : ClosingBalances::page($r->user(), $company, $id);
        if ($p === null) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود');

        return $this->ok(['company' => $company, 'taken_at' => self::iso($p['taken_at'])] + array_diff_key($p, ['kept' => 1]));
    }

    /** `POST ops/closing` — طلبُ إقفالٍ أو اعتمادُه أو رفضُه أو سحبُه أو إعادةُ الفتح */
    public function actClosing(Request $r): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        $in = $r->validate(ClosingController::rules());
        $no = Closings::refusal($r->user(), $in['company'], $in['do']);
        if ($no !== null) return $no['code'] === 'missing' ? Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود') : Api::error(Api::FORBIDDEN, 403, $no['why']);
        if (Closings::DOES[$in['do']] && ($stop = $this->requireStepUp($r, self::STEPUP_CLOSING))) return $stop;

        return $this->idempotent($r, function () use ($r, $in): Response {
            $res = Closings::act($r->user(), $in['company'], $in['do'], $in);

            return match (true) {
                $res['ok'] => $this->ok(['state' => $res['code'], 'closed_through' => \App\Support\Finance\JournalPosting::closedThrough($in['company'])]),
                in_array($res['code'], ['forbidden', 'second'], true) => Api::error(Api::FORBIDDEN, 403, (string) $res['why']),
                in_array($res['code'], ['changed', 'open'], true) => Api::error(Api::CONFLICT, 409, (string) $res['why']),
                default => Api::error(Api::VALIDATION_FAILED, 422, (string) $res['why']),
            };
        });
    }

    /** `GET ops/books/kinds` — حساباتُ الإيراد أو المصروف (`side`): ما صُنّفت به، وما يُقترح ودليلُه */
    public function kinds(Request $r): Response
    {
        [$deny, $all] = $this->sorter($r);
        if ($deny) return $deny;
        $pick = SalesScreen::word($r->query(), 'company') ?: (string) array_key_first($all);
        $side = SalesScreen::word($r->query(), 'side') ?: 'expense';
        if (! isset($all[$pick], KindList::SIDES[$side])) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'لا شيءَ بهذه الاختيارات');
        $b = Books::for($r->user(), $pick);
        $a = AccountSorting::accounts($r->user(), $b, $side);

        return $this->ok(['company' => $pick, 'companies' => self::keyed($all), 'side' => $side, 'kinds' => self::keyed(KindList::names($side)), 'may' => AccountSorting::maySort($r->user()), 'currency' => $a['stop'] === null ? $b->currency : null,
            'reason' => $a['stop'], 'period' => $a['period'], 'waiting' => $a['stop'] === null ? $a['waiting'] : null, 'notes' => $a['notes'],
            'items' => array_map(fn (array $x) => ['at' => $x['at'] === null ? null : self::iso(\Carbon\CarbonImmutable::parse((string) $x['at'])), 'seen' => $x['by'] === GivenKinds::GIVEN ? $x['kind'] : ''] + $x, $a['rows'])]);
    }

    /** `POST ops/books/kinds` — نوعُ حسابٍ كما يقوله إنسان. و`kind` فارغٌ يمحو ما قيل */
    public function giveKind(Request $r): Response
    {
        [$deny] = $this->sorter($r);
        if ($deny) return $deny;

        return $this->idempotent($r, function () use ($r): Response {
            $in = $r->validate(AccountKindsController::RULES);
            $res = AccountSorting::give($r->user(), $in['company'], $in['account'], $in['kind'] ?? null, $in['note'] ?? null, $in['seen'] ?? null);

            return match ($res['code']) {
                'saved', 'same' => $this->ok(['account' => $in['account'], 'kind' => ($in['kind'] ?? null) ?: null]),
                'missing' => Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود'),
                'forbidden' => Api::error(Api::FORBIDDEN, 403, (string) $res['why']),
                'changed' => Api::error(Api::CONFLICT, 409, (string) $res['why']),
                default => Api::error(Api::VALIDATION_FAILED, 422, (string) $res['why']),
            };
        });
    }

    /** @return array{0: ?Response, 1: array<string, string>} */
    private function sorter(Request $r): array
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return [$deny, []];
        if (MirrorScope::deniedArea(Books::AREA, $r->user()) !== null || ($all = AccountSorting::companies($r->user())) === []) return [Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك'), []];

        return [null, $all];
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

    /** `GET ops/changes` — ما تغيّر في شركةٍ واحدة: الملاحظاتُ وما نُظر فيه وما حُجب، ومهمّةُ كلِّ مجموعة */
    public function changes(Request $r): Response
    {
        [$deny, $all] = $this->changer($r);
        if ($deny) return $deny;
        $u = $r->user();
        $pick = SalesScreen::word($r->query(), 'company') ?: (string) array_key_first($all);
        if (! isset($all[$pick])) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'لا شيءَ بهذه الاختيارات');
        $s = ChangeScreen::read($u, $pick);
        $groups = [];
        foreach ($s['groups'] as $key => $g) {
            $groups[] = ['key' => $key, 'label' => $g['label'], 'items' => array_map(fn (array $i) => ['changes' => array_map($this->change(...), $i['changes'])] + $i, $g['items']),
                'followup' => MobileOperationsController::followUpShape(ChangeFollowUp::for($key)->state($u, $pick), $pick)];
        }

        return $this->ok(['company' => $pick, 'companies' => self::keyed($all), 'says' => $s['says'], 'count' => $s['count'], 'groups' => $groups, 'hidden' => $s['hidden'],
            'plan' => array_map(fn (array $p) => ['open' => self::screen($p['open'])] + array_diff_key($p, ['needs' => 1]), $s['plan']), 'payment_limit' => isset($s['groups']['books']) ? PaymentLimit::told($pick) : null]);
    }

    /** `GET ops/changes/one` — ملاحظةٌ واحدةٌ كما تُحسب الآن، وبنودُ الشراء وراءها إن كانت عن مورّد */
    public function changeOne(Request $r): Response
    {
        [$deny] = $this->changer($r);
        if ($deny) return $deny;
        $w = fn (string $k) => SalesScreen::word($r->query(), $k);
        $one = ChangeCatalogue::known($w('what')) ? ChangeScreen::one($r->user(), $w('company'), $w('what'), $w('of')) : null;
        if ($one === null) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'لا شيءَ بهذه الاختيارات');
        $behind = $one['change'] === null ? null : SupplierPrice::behind($r->user(), $w('company'), $one['change'], max(1, min(100_000, $r->integer('page', 1))));

        return $this->ok(['item' => ['changes' => []] + $one['item'], 'change' => $one['change'] === null ? null : $this->change($one['change']),
            'behind' => $behind === null ? null : ['items' => $behind->items(), 'count' => $behind->total(), 'page' => $behind->currentPage(), 'pages' => $behind->lastPage()]]);
    }

    /** `POST ops/changes/followup` — مهمّةُ مراجعةٍ واحدةٌ لمجموعةٍ (`what`) بقرار إنسان */
    public function changesFollowUp(Request $r): Response
    {
        return $this->reviewed($r, false);
    }

    /** `POST ops/changes/followup/reject` — رفضُ الاقتراح بسببه */
    public function changesFollowUpReject(Request $r): Response
    {
        return $this->reviewed($r, true);
    }

    private function reviewed(Request $r, bool $reject): Response
    {
        [$deny] = $this->changer($r);
        if ($deny) return $deny;

        return $this->idempotent($r, function () use ($r, $reject): Response {
            $u = $r->user();
            $d = CompanyChangesController::decided($r, $reject ? CompanyCustomersController::REJECT : CompanyCustomersController::RULES);
            $f = ChangeFollowUp::for($d['what']);
            $res = $reject ? $f->reject($u, $d['company'], $d['reason']) : $f->open($u, $d['company'], $d);
            if (! $res['ok']) {
                return $f->mayDecide($u, $d['company']) ? Api::error(Api::VALIDATION_FAILED, 422, ($reject ? 'لم يُرفض: ' : 'لم تُنشأ المهمّة: ') . $res['why']) : Api::error(Api::FORBIDDEN, 403, (string) $res['why']);
            }

            return $reject ? $this->ok(['rejected' => true])
                : $this->ok(['created' => $res['created']] + MobileOperationsController::followUpShape($f->state($u, $d['company']), $d['company']), $res['created'] ? 201 : 200);
        });
    }

    /** @return array{0: ?Response, 1: array<string, string>} */
    private function changer(Request $r): array
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return [$deny, []];
        if (($all = ChangeScreen::companies($r->user())) === []) return [Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك'), []];

        return [null, $all];
    }

    /** ملاحظةٌ بلا روابط ويب: `open` اسمُ الشاشة وما تُفتح به @param array<string, mixed> $c @return array<string, mixed> */
    private function change(array $c): array
    {
        unset($c['link']);

        return ['open' => $c['open'] === null ? null : self::screen($c['open'])] + $c;
    }

    /** @return array{name: string, params: array<string, string>}|null */
    private static function screen(string $path): ?array
    {
        if (parse_url($path, PHP_URL_PATH) === parse_url(route('companysales.evidence'), PHP_URL_PATH)) {
            parse_str((string) parse_url($path, PHP_URL_QUERY), $q);

            return ['name' => 'sales_evidence', 'params' => array_filter($q, 'is_string')];
        }

        return NotificationLink::screenOf($path);
    }

    /** أيُعلَن القسمُ في `ops/overview`؟ @return array{sources: bool, books_audit: bool, books_kinds: bool, books_choices: bool, closing: bool, exchange_rates: bool, changes: bool} */
    public static function access(?User $u): array
    {
        return ['sources' => MirrorScope::denied($u) === null && SourceQuality::companies($u) !== [], 'books_audit' => $u !== null && BooksFindings::companies($u) !== [], 'exchange_rates' => RateBook::denied($u) === null, 'closing' => $u !== null && Closings::companies($u) !== [], 'books_kinds' => $u !== null && AccountSorting::companies($u) !== [], 'books_choices' => $u !== null && \App\Support\Insights\Books\Choices\ChoiceDesk::open($u) !== [], 'changes' => ChangeScreen::companies($u) !== []];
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
