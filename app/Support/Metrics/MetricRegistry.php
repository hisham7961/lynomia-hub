<?php

namespace App\Support\Metrics;

/**
 * سجلُّ المؤشّرات: الاسمُ والتعريفُ في موضعٍ واحد تقرؤه الشاشةُ والتنبيهُ والذكاءُ والجوال.
 * مؤشّرٌ جديد = سطرٌ هنا واستعلامُه في `SalesFacts` (أو قارئِ مصدره).
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/MetricRegistry.php (`revenue` و`invoiced_total`)
 */
final class MetricRegistry
{
    public const CONFIRMED = 'sales.confirmed';
    public const INVOICED = 'sales.invoiced';

    /** @return array<string, MetricDefinition> */
    public static function all(): array
    {
        static $all = null;

        return $all ??= [
            self::CONFIRMED => new MetricDefinition(self::CONFIRMED, 'المبيعات المؤكدة',
                'مجموعُ بنود أوامر البيع المؤكّدة قبل الضريبة، بيوم الأمر. لا تُطرح منه المرتجعات.',
                'money', true, ['orders'], 'fin', ['product', 'channel', 'customer'], 'أوامر البيع'),
            self::INVOICED => new MetricDefinition(self::INVOICED, 'صافي المبيعات المفوترة',
                'الفواتيرُ المرحّلة ناقصَ المرتجعات قبل الضريبة، بتاريخ الفاتورة، بلا إيصالات البيع.',
                'money', true, ['invoices'], 'fin', ['product', 'customer'], 'الفواتير والمرتجعات'),
        ];
    }

    public static function has(string $key): bool
    {
        return isset(self::all()[$key]);
    }

    public static function get(string $key): MetricDefinition
    {
        return self::all()[$key] ?? throw new \InvalidArgumentException("مؤشّرٌ غيرُ مسجَّل: {$key}");
    }
}
