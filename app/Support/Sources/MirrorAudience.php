<?php

namespace App\Support\Sources;

use App\Models\User;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Insights\Strategy\PlanWatch;
use App\Support\Law\EntityScope;
use App\Support\Law\LawWatch;

/**
 * **من يقرأ ما كُتب عن أرقام المرآة؟** التنبيهُ والإشعارُ يحملان نصّاً من شاشةٍ لها بابُها، فيُقرآن بالباب نفسِه الآن
 * لا يومَ كُتبا. النطاقُ هنا اسمُ مجالِ التنبيه (`alert_instances.domain`) واسمُ الشاشة معاً.
 */
final class MirrorAudience
{
    public const DOMAINS = ['sales', 'supply', 'customers', 'books', PlanWatch::DOMAIN, LawWatch::TERMS];

    /** شركاتُ Hub التي يقرأ فيها هذا المجالَ الآن @param list<string>|null $only @return list<string> */
    public static function companies(string $domain, ?User $u, ?array $only = null): array
    {
        return match ($domain) {
            'sales' => MirrorScope::hubCompanies($u, $only),
            'supply' => MirrorScope::areaCompanies('stock', $u, $only),
            'books' => MirrorScope::areaCompanies('books', $u, $only),
            'customers' => MirrorScope::seesCustomers($u) ? MirrorScope::hubCompanies($u, $only) : [],
            PlanWatch::DOMAIN => PlanAccess::companyIds($u, $only),   // لا مرآةَ وراءه: بابُه بابُ الخطة
            LawWatch::TERMS => EntityScope::privateCompanyIds($u, $only),   // ونهايةُ ولاية مديرٍ لمن يقرأ الخاصَّ من الملف القانوني
            default => throw new \InvalidArgumentException("مجالٌ غيرُ معروف: {$domain}"),
        };
    }
}
