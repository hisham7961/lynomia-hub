<?php

namespace App\Support\Metrics;

/**
 * لماذا لا رقم؟ رمزٌ ثابتٌ للآلة ونصٌّ للناس — فالمجهولُ لا يُعرض صفراً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Analytics/Support/Unavailable.php (ما يخصّ المبيعات)
 */
final class Unavailable
{
    public const NOT_PERMITTED = 'not_permitted';
    public const NO_SOURCE = 'no_source';
    public const SOURCE_REMOVED = 'source_removed';
    public const NEVER_SYNCED = 'never_synced';
    public const BEFORE_COVERAGE = 'before_coverage';
    public const SOURCE_BEHIND = 'source_behind';
    public const MISSING_EXCHANGE_RATE = 'missing_exchange_rate';
    public const CURRENCY_UNKNOWN = 'currency_unknown';
    public const DIMENSION_NOT_AVAILABLE = 'dimension_not_available';
    // الدفاتر (`Metrics\Books`)
    public const NO_BOOKS = 'no_books';
    public const MIXED_BOOKS = 'mixed_books';
    public const NOT_INSTALLED = 'not_installed';
    public const NO_COST = 'no_cost_posted';
    public const CASH_HIDDEN = 'cash_hidden';
    public const TAX_HIDDEN = 'tax_hidden';
    public const CUSTOMERS_HIDDEN = 'customers_hidden';
    public const NO_SUPPLY = 'no_supply';
    /** رابطُ سطورٍ كُتب حين كان الرقمُ يُفصل هكذا، ولم يعد */
    public const LINK_STALE = 'link_stale';
    // أسبابُ حجب النسبة وحدها (الرقمان معلومان)
    public const NO_ACTIVITY = 'no_activity';
    public const NEW_ACTIVITY = 'new_activity';
    public const NEGATIVE_BASE = 'negative_base';

    private const TEXT = [
        self::NOT_PERMITTED => 'لا تملك صلاحيةَ هذا الرقم',
        self::NO_SOURCE => 'لا مصدرَ مبيعاتٍ مربوطاً ومفعَّلاً لهذه الشركة ضمن ما تراه',
        self::SOURCE_REMOVED => 'المصدرُ حُذف: لم تعد هذه الشركةُ مربوطةً باتصال أودو الذي جاءت منه أرقامُها، فالرقمُ مجهولٌ لا صفر',
        self::NEVER_SYNCED => 'لم يكتمل أوّلُ استيرادٍ من المصدر بعد، فالرقمُ مجهولٌ لا صفر',
        self::BEFORE_COVERAGE => 'الفترةُ تبدأ قبل أوّلِ يومٍ مستورد',
        self::SOURCE_BEHIND => 'لم يُستورد شيءٌ من أيّام هذه الفترة كاملاً بعد',
        self::MISSING_EXCHANGE_RATE => 'مبالغُ بعملةٍ أخرى بلا سعرِ صرفٍ صالحٍ ليومها',
        self::CURRENCY_UNKNOWN => 'عملةُ الشركة في المصدر غيرُ معروفة',
        self::DIMENSION_NOT_AVAILABLE => 'القناةُ مسجَّلةٌ على الأوامر لا على الفواتير',
        self::NO_BOOKS => 'لا دفاترَ مستوردةً ومفعَّلةً لهذه الشركة ضمن ما تراه',
        self::MIXED_BOOKS => 'دفاترُ هذه الشركة ممسوكةٌ بأكثرَ من عملة، فلا تُجمع',
        self::NOT_INSTALLED => 'غيرُ مثبّتٍ في المصدر، فالرقمُ مجهولٌ لا صفر',
        self::NO_COST => 'لا تكلفةَ مبيعاتٍ مرحّلةً في هذه الفترة، فلا يُحسب ربحٌ إجماليّ',
        self::CASH_HIDDEN => 'محجوب: رصيدُ البنوك لا يظهر لحسابك، ولا ما يُستخرج منه',
        self::TAX_HIDDEN => 'محجوب: الضريبةُ لا تظهر لحسابك، ولا ما تُستخرج منه',
        self::CUSTOMERS_HIDDEN => 'أسماءُ العملاء محجوبةٌ عن حسابك، فلا تفصيلَ بها',
        self::NO_SUPPLY => 'لا مخزونَ مستورداً ومفعَّلاً لهذه الشركة ضمن ما تراه',
        self::LINK_STALE => 'ما وراء هذا الرابط لا يُعرض الآن، فالرقمُ مجهولٌ لا صفر',
        self::NO_ACTIVITY => 'لا مبيعاتَ في الفترتين',
        self::NEW_ACTIVITY => 'لا مبيعاتَ في الفترة السابقة، فلا نسبة',
        self::NEGATIVE_BASE => 'رقمُ الفترة السابقة سالب، فالنسبةُ منه تضلّل',
    ];

    public static function text(string $code, ?string $detail = null): string
    {
        return (self::TEXT[$code] ?? $code) . ($detail ? '. ' . $detail : '');
    }
}
