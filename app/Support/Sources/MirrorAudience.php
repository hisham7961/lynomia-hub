<?php

namespace App\Support\Sources;

use App\Models\User;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Shown\Alerts;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Reconcile\ReviewWatch;
use App\Support\Insights\Strategy\Market\MarketWatch;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Insights\Strategy\PlanWatch;
use App\Support\Insights\Strategy\Presence\PresenceWatch;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Insights\Strategy\Worth\WorthWatch;
use App\Support\Law\EntityScope;
use App\Support\Law\LawWatch;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Metrics\Planning\Commitments;

/**
 * **من يقرأ ما كُتب عن أرقام المرآة؟** التنبيهُ والإشعارُ يحملان نصّاً من شاشةٍ لها بابُها، فيُقرآن بالباب نفسِه الآن
 * لا يومَ كُتبا. النطاقُ هنا اسمُ مجالِ التنبيه (`alert_instances.domain`) واسمُ الشاشة معاً.
 */
final class MirrorAudience
{
    public const DOMAINS = ['sales', 'supply', 'customers', 'books', PlanWatch::DOMAIN, 'cash_ahead', 'budget_ahead', Alerts::DOMAIN, ReviewWatch::DOMAIN, MarketWatch::DOMAIN, PresenceWatch::DOMAIN, WorthWatch::DOMAIN, LawWatch::TERMS, 'change_books', 'change_customers', 'change_sales', 'change_purchases'];

    /** شركاتُ Hub التي يقرأ فيها هذا المجالَ الآن @param list<string>|null $only @return list<string> */
    public static function companies(string $domain, ?User $u, ?array $only = null): array
    {
        return match ($domain) {
            'sales' => MirrorScope::hubCompanies($u, $only),
            'supply' => MirrorScope::areaCompanies('stock', $u, $only),
            'books' => MirrorScope::areaCompanies('books', $u, $only),
            'customers' => MirrorScope::seesCustomers($u) ? MirrorScope::hubCompanies($u, $only) : [],
            PlanWatch::DOMAIN => PlanAccess::companyIds($u, $only),   // لا مرآةَ وراءه: بابُه بابُ الخطة
            // النقدُ القادم يجمع رصيدَ البنوك والرواتبَ والتزاماتٍ في Hub: من نقصه واحدٌ منها لا يُقال له إنه يضيق
            'cash_ahead' => Books::seesCash($u) && Commitments::missingRights($u) === [] ? MirrorScope::areaCompanies('books', $u, $only) : [],
            'budget_ahead' => BudgetPlan::denied($u) === null ? MirrorScope::areaCompanies('books', $u, $only) : [],
            Alerts::DOMAIN => Keepers::readers($u, $only),   // وهذا بابُه بابُ «الموصلات»
            ReviewWatch::DOMAIN => FactScope::companies('selling', $u, $only),   // حقائقُ المصادر: بابُها `FactScope`
            MarketWatch::DOMAIN => SectionAccess::companyIds(SectionAccess::MARKET, $u, $only),
            PresenceWatch::DOMAIN => SectionAccess::companyIds(SectionAccess::PRESENCE, $u, $only),
            WorthWatch::DOMAIN => SectionAccess::companyIds(SectionAccess::VALUE, $u, $only),
            LawWatch::TERMS => EntityScope::privateCompanyIds($u, $only),   // ونهايةُ ولاية مديرٍ لمن يقرأ الخاصَّ من الملف القانوني
            // «ما تغيّر»: لكلِّ مجموعةٍ بابُ مصدرها. واسمُ العميل والمورّد في نصّها، فيلزم حقُّه
            'change_books' => MirrorScope::areaCompanies('books', $u, $only),
            'change_sales' => MirrorScope::hubCompanies($u, $only),
            'change_customers' => MirrorScope::seesCustomers($u) ? MirrorScope::hubCompanies($u, $only) : [],
            'change_purchases' => MirrorScope::seesVendors($u) && hub_field_mode($u, 'purchases', 'amount') !== 'hide' ? MirrorScope::areaCompanies('purchases', $u, $only) : [],
            default => throw new \InvalidArgumentException("مجالٌ غيرُ معروف: {$domain}"),
        };
    }
}
