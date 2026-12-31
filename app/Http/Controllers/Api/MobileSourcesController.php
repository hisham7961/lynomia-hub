<?php

namespace App\Http\Controllers\Api;

use App\Models\Fabric\FabricEntity;
use App\Models\Fabric\ReconciliationCase;
use App\Models\User;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Figures\OneRecord;
use App\Support\Fabric\Figures\Ordered;
use App\Support\Fabric\Figures\StoreSales;
use App\Support\Fabric\Identity\Desk;
use App\Support\Fabric\Reconcile\CaseDesk;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Platform\Api;
use DateTimeInterface;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ما قالته المصادرُ الخارجيّةُ على الجوال: المطلوبُ في المتاجر وسجلّاتُه، وما ينتظر قراراً بين المصادر.
 * قراءةٌ بقارئ الشاشة وبابها نفسِهما، والقرارُ على الويب حيث يُرى الدليلُ كلُّه.
 */
class MobileSourcesController extends MobileWorkflowController
{
    /** ما يلزم من يقرّر وحدَه، وما هو للرسم في الصفحة، ومفتاحُ الربط الداخليّ */
    private const NOT_SENT = ['seen' => true, 'lock' => true, 'may_decide' => true, 'may_accept' => true, 'may_reopen' => true, 'bars' => true, 'ref' => true];

    /** `GET ops/store-sales?company=&period=&from=&to=&source=&page=` */
    public function storeSales(Request $r, StoreSales $sales): Response
    {
        [$deny, $companies, $company] = $this->open($r, 'stores');
        if ($deny) return $deny;
        $frame = ['companies' => self::pairs($companies), 'periods' => self::pairs(SalesScreen::PERIODS)];
        if ($company === '') return $this->ok($frame + ['filters' => null, 'filter_error' => null, 'figure' => null, 'items' => [], 'count' => 0, 'page' => 1, 'pages' => 1]);
        $pick = StoreSales::filters($r->query(), $companies, $company);
        $told = $pick === null ? null : $sales->of($r->user(), $pick['f']['company'], $pick['f']['from'], $pick['f']['to'], $pick['f']['source'], max(1, $r->integer('page', 1)));
        if ($pick === null || $told === null) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'لا متجر بهذا المعرّف في الشركة');

        return $this->ok($frame + self::plain(['filters' => $pick['f'], 'filter_error' => $pick['bad'],
            'figure' => array_intersect_key($told, array_flip(['company', 'from', 'to', 'source', 'definition', 'total', 'voices', 'missing', 'unsure', 'lacks'])),
            'items' => $told['records'], 'count' => $told['all'], 'page' => $told['page'], 'pages' => $told['pages']]));
    }

    /** `GET ops/source-review/questions?company=&kind=&page=` */
    public function questions(Request $r, Desk $desk): Response
    {
        [$deny, $companies, $company] = $this->open($r, 'review');
        if ($deny) return $deny;
        [$frame, $asked] = self::frame($r->user(), $companies, $company);
        $kind = SalesScreen::word($r->query(), 'kind');
        if (! isset($asked[$kind])) $kind = '';
        $its = $asked === [] ? ['all' => 0, 'page' => 1, 'pages' => 1, 'rows' => []] : $desk->questions($r->user(), $company, $kind === '' ? null : $kind, max(1, $r->integer('page', 1)));

        return $this->ok($frame + ['filters' => ['kind' => $kind], 'kinds' => self::counted(array_intersect_key(FabricEntity::KINDS, $asked), $asked)] + self::page($its));
    }

    /** `GET ops/source-review/cases?company=&kind=&show=&page=` */
    public function cases(Request $r, CaseDesk $desk): Response
    {
        [$deny, $companies, $company] = $this->open($r, 'review');
        if ($deny) return $deny;
        [$frame, , $counts] = self::frame($r->user(), $companies, $company);
        [$kind, $show] = [SalesScreen::word($r->query(), 'kind'), SalesScreen::word($r->query(), 'show')];
        if (! isset($counts['by'][$kind])) $kind = '';
        if (! isset(CaseDesk::SHOWS[$show])) $show = 'waiting';
        $its = $counts['by'] === [] ? ['all' => 0, 'page' => 1, 'pages' => 1, 'rows' => []] : $desk->list($r->user(), $company, $kind === '' ? null : $kind, $show, max(1, $r->integer('page', 1)));

        return $this->ok($frame + ['filters' => ['kind' => $kind, 'show' => $show], 'shows' => self::counted(CaseDesk::SHOWS, $counts), 'kinds' => self::counted(array_intersect_key(ReconciliationCase::KINDS, $counts['by']), $counts['by'])] + self::page($its));
    }

    /** `GET ops/source-review/cases/{id}?page=` */
    public function case(Request $r, CaseDesk $desk, string $id): Response
    {
        [$deny] = $this->open($r);
        if ($deny) return $deny;
        $u = $r->user();
        $company = preg_match('/^\d{1,18}$/', $id) === 1 ? CaseDesk::companyOf($u, (int) $id) : null;
        $case = $company === null ? null : $desk->one($u, $company, (int) $id, max(1, $r->integer('page', 1)));
        if ($case === null) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'لا حالة بهذا الرقم فيما يظهر لحسابك');

        return $this->ok(['company' => $company, 'may_decide' => $case['may_accept'] || $case['may_reopen'], 'case' => self::plain($case)]);
    }

    /** `GET ops/source-review/record?dataset=&source=&key=&page=` */
    public function record(Request $r, OneRecord $records): Response
    {
        [$deny] = $this->open($r);
        if ($deny) return $deny;
        $in = $r->query();
        $its = $records->of($r->user(), SalesScreen::word($in, 'dataset'), SalesScreen::word($in, 'source'), SalesScreen::word($in, 'key'), max(1, $r->integer('page', 1)));

        return $its === null ? Api::error(Api::RESOURCE_NOT_FOUND, 404, 'لا سجل بهذا المفتاح فيما يظهر لحسابك')
            : $this->ok(self::plain(['items' => $its['states'], 'count' => $its['all']] + array_diff_key($its, ['states' => true, 'all' => true])));
    }

    /** أيُعلَن القسمُ في `ops/overview`؟ @return array{store_sales: bool, source_review: bool} */
    public static function access(?User $u): array
    {
        return ['store_sales' => Ordered::companies($u) !== [], 'source_review' => FactScope::companies('selling', $u) !== []];
    }

    /**
     * من لا يقرأ هذا المجال يُمنع، ومن يقرؤه ولا مصدرَ في شركاته يرى قائمةً فارغة: نقصٌ في المصدر لا في الحقّ.
     *
     * @param  string  $of  `stores` لشركاتٍ لها متجر، و`review` لأوّلِ شركةٍ فيها ما ينتظر، وفارغاً لا تُختار شركة
     * @return array{0: ?Response, 1: array<string, string>, 2: string} الردُّ إن مُنع، والشركاتُ، والمختارة
     */
    private function open(Request $r, string $of = ''): array
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return [$deny, [], ''];
        $u = $r->user();
        if (FactScope::denied('selling', $u) !== null) return [Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك'), [], ''];
        $companies = $of === 'stores' ? StoreSales::companies($u) : StoreSales::named(FactScope::companies('selling', $u));
        $asked = SalesScreen::word($r->query(), 'company');
        if ($asked !== '' && ! isset($companies[$asked])) return [Api::error(Api::RESOURCE_NOT_FOUND, 404, 'هذه الشركة خارج ما يظهر لحسابك'), [], ''];

        $ids = array_map('strval', array_keys($companies));

        return [null, $companies, $asked !== '' ? $asked : match ($of) {
            'stores' => $ids[0] ?? '',
            'review' => CaseDesk::whereItWaits($u, $ids),
            default => '',
        }];
    }

    /**
     * ما يسبق كلَّ قائمةٍ في المراجعة، وعدُّ ما ينتظر من كلِّ نوع.
     *
     * @param  array<string, string>  $companies
     * @return array{0: array<string, mixed>, 1: array<string, int>, 2: array{waiting: int, unsure: int, explained: int, by: array<string, int>}}
     */
    private static function frame(User $u, array $companies, string $company): array
    {
        $asked = $company === '' ? [] : Desk::counts($u, $company);
        $counts = $company === '' ? ['waiting' => 0, 'unsure' => 0, 'explained' => 0, 'by' => []] : CaseDesk::counts($u, $company);

        return [['companies' => self::pairs($companies), 'company' => $company === '' ? null : $company, 'may_decide' => $company !== '' && Desk::mayDecide($u, $company),
            'waiting' => ['questions' => array_sum($asked), 'cases' => $counts['waiting']]], $asked, $counts];
    }

    /** @param array{all: int, page: int, pages: int, rows: list<array<string, mixed>>} $its @return array<string, mixed> */
    private static function page(array $its): array
    {
        return ['items' => self::plain($its['rows']), 'count' => $its['all'], 'page' => $its['page'], 'pages' => $its['pages']];
    }

    /** بلا ما في `NOT_SENT`، والأوقاتُ ISO 8601 @param array<array-key, mixed> $its @return array<array-key, mixed> */
    private static function plain(array $its): array
    {
        $plain = [];
        foreach ($its as $key => $one) {
            if (is_string($key) && isset(self::NOT_SENT[$key])) continue;
            $plain[$key] = $one instanceof DateTimeInterface ? self::iso($one) : (is_array($one) ? self::plain($one) : $one);
        }

        return $plain;
    }

    /** @param array<string, string> $of @return list<array{key: string, label: string}> */
    private static function pairs(array $of): array
    {
        return array_map(static fn ($key, string $label): array => ['key' => (string) $key, 'label' => $label], array_keys($of), $of);
    }

    /** @param array<string, string> $of @param array<string, mixed> $counts @return list<array{key: string, label: string, count: ?int}> والمغلقُ لا يُعدّ: `null` */
    private static function counted(array $of, array $counts): array
    {
        return array_map(static fn (string $key, string $label): array => ['key' => $key, 'label' => $label, 'count' => isset($counts[$key]) ? (int) $counts[$key] : null], array_keys($of), $of);
    }
}
