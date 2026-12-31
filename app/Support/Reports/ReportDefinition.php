<?php

namespace App\Support\Reports;

/**
 * تقريرٌ في الكتالوج: سؤالُه ومصدرُه وحقُّه ومرشّحاتُه. تعريفٌ لا حسابٌ ثانٍ — الرقمُ من محرّك شاشته.
 *
 * `area` مجالُ مصدره (`sales` · `books` · `stock`)، و`null` شاشةٌ قائمةٌ تُفتح كما هي ولا تُشغَّل من هنا.
 */
final readonly class ReportDefinition
{
    /**
     * @param  list<string>  $filters  ما يقبله من: company · period · compare · by · state
     * @param  list<string>  $words  ما قد يكتبه من يبحث عنه
     */
    public function __construct(
        public string $key,
        public string $title,
        public string $question,
        public string $source,
        public string $group,
        public string $route,
        public ?string $area = null,
        public array $filters = [],
        public ?string $module = null,   // وحدةُ إذن التصدير
        public array $words = [],
        public bool $cash = false,       // يُستخرج منه رصيدُ البنوك
        public bool $names = false,      // لا معنى له بلا أسماء العملاء
        public bool $atDay = false,      // رصيدٌ في نهاية يوم، لا حركةُ فترة
        public ?string $feature = null,  // قدرةٌ فوق مجال مصدره: لا يظهر إلا لشركةٍ فُعّلت لها
    ) {
    }

    public function runs(): bool
    {
        return $this->area !== null;
    }

    public function takes(string $filter): bool
    {
        return in_array($filter, $this->filters, true);
    }

    /** @param array<string, string> $f */
    public function url(array $f = [], bool $absolute = true): string
    {
        return $this->runs() ? route('reportcenter.show', ['key' => $this->key] + $f, $absolute) : route($this->route, [], $absolute);
    }
}
