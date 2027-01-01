<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Support\Insights\Strategy\Market\RivalBook;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Money\Money;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** ما تشترك فيه أقسامُ السوق والحضور والقيمة على الجوال: بابُ القسم، والشركةُ المختارة. والقراءةُ بقارئ الشاشة نفسِه */
abstract class MobileSectionController extends MobileWorkflowController
{
    protected const SECTION = SectionAccess::MARKET;

    /** ٤٠٣ لمن لا يقرأ القسمَ في أيٍّ من شركاته. وحسابُ العميل ردّه `MobilePortalGuard` قبل هذا بـ٤٠٤ */
    protected function reader(Request $r): User
    {
        $this->tagMobile($r);
        /** @var User $u */
        $u = $r->user();
        abort_if(SectionAccess::companyIds(static::SECTION, $u) === [], 403, 'هذا القسم خارج صلاحيتك');

        return $u;
    }

    /** ما يُعلن في `ops/overview`: القسمُ مفعَّلٌ في إحدى شركاته ويقرؤه @return array<string, bool> */
    public static function access(?User $u): array
    {
        return array_map(fn (string $feature) => $u !== null && SectionAccess::companyIds($feature, $u) !== [], ['market' => SectionAccess::MARKET, 'presence' => SectionAccess::PRESENCE, 'value' => SectionAccess::VALUE, 'capital' => SectionAccess::GROUP]);
    }

    /** @return array{companies: list<array{key: string, label: string}>, company: string} */
    protected function chosen(Request $r, User $u): array
    {
        $all = SectionAccess::companies(static::SECTION, $u);
        abort_if($all === [], 403, 'هذا القسم خارج صلاحيتك');
        $asked = hub_str($r->input('company'));
        abort_if($asked !== '' && ! isset($all[$asked]), 404, 'هذه الشركة خارج ما يظهر لحسابك');

        return ['companies' => self::pairs($all), 'company' => $asked !== '' ? $asked : (string) array_key_first($all)];
    }

    /**
     * ما يقرؤه هذا الحساب، أو ٤٠٤ بكلمةٍ واحدة لما غاب ولما مُنع
     *
     * @template T
     *
     * @param  callable(): T  $find
     * @return T
     */
    protected function found(callable $find): mixed
    {
        try {
            return $find();
        } catch (NotFoundHttpException) {
            abort(404, 'غير موجود أو خارج ما يظهر لحسابك');
        }
    }

    /** ما تعلنه المواصفةُ وحدَه: مفتاحٌ يُزاد في قارئ الشاشة لا يخرج إلى الهاتف من نفسه @param array<string, mixed> $row @return array<string, mixed> */
    protected static function only(array $row, string ...$keys): array
    {
        return array_intersect_key($row, array_flip($keys));
    }

    /** @param array<int|string, string> $all @return list<array{key: string, label: string}> */
    protected static function pairs(array $all): array
    {
        return array_map(fn ($k, string $n) => ['key' => (string) $k, 'label' => $n], array_keys($all), array_values($all));
    }

    /** المالُ نصٌّ عشريٌّ بعملته، ومعه كما يُقرأ @return array{amount: string, currency: string, said: string}|null */
    protected static function money(?Money $m): ?array
    {
        return $m === null ? null : ['amount' => $m->toString(), 'currency' => $m->currency, 'said' => RivalBook::money($m)];
    }
}
