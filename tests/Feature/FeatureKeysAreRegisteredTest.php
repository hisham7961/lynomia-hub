<?php

namespace Tests\Feature;

use App\Support\Insights\Commerce\CaseWatch;
use App\Support\Insights\Duties\Written;
use App\Support\Platform\FeatureRegistry;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\TestCase;

/**
 * كلُّ مفتاح قدرةٍ يُسأل عنه في الكود مسجَّلٌ في `config/hub_features.php`.
 *
 * مفتاحٌ مكتوبٌ خطأً لا يُسقط شيئاً: `hub_capability` يعدّه «متاحاً» فلا يعمل زرُّ إطفائه، و`CompanyFeatures` يعدّه «مغلقاً»
 * فلا تفتح الشاشةُ لأحد. فالخطأُ يُكشف هنا، والمفتاحُ الذي يُحسب وقتَ التشغيل يُذكر مصدرُه في `dynamic()`.
 */
class FeatureKeysAreRegisteredTest extends TestCase
{
    /** النداءُ ⇒ أيُّ وسائطه المفتاح */
    private const CALLS = [
        '/\bhub_capability\(\s*([^,()]+?(?:\(\))?)\s*[,)]/',
        '/\bCompanyFeatures::(?:on|onlyEnabled|board)\(\s*([^,()]+?(?:\(\))?)\s*[,)]/',
        '/\bCompanyFeatures::set\([^,]+,\s*([^,]+?)\s*,/',
        '/\bFeatureRegistry::(?:available|status|entry)\(\s*([^,()]+?(?:\(\))?)\s*[,)]/',
    ];

    /** ما يُحسب وقتَ التشغيل ⇒ كلُّ ما قد يكون @return array<string, list<string>> */
    private static function dynamic(): array
    {
        $areas = array_values(array_filter(array_column(MirrorScope::AREAS, 'feature')));
        $watches = [];
        foreach (File::allFiles(app_path('Support/Insights/Commerce')) as $f) {
            $class = 'App\\Support\\Insights\\Commerce\\' . $f->getFilenameWithoutExtension();
            if (is_subclass_of($class, CaseWatch::class) && ! (new ReflectionClass($class))->isAbstract()) {
                $watches[] = (string) (new ReflectionClass($class))->getMethod('feature')->invoke(app($class));
            }
        }

        return [
            "self::AREAS[\$area]['feature']" => $areas,
            "MirrorScope::AREAS[\$area]['feature']" => $areas,
            'self::KINDS[$cat]' => array_values(Written::KINDS),
            '$this->feature()' => $watches,
            '$d->feature' => array_values(array_filter(array_column((new \ReflectionMethod(\App\Support\Reports\ReportCatalogue::class, 'runnable'))->invoke(null), 'feature'))),
        ];
    }

    public function test_كلُّ_مفتاحٍ_في_الكود_مسجَّل(): void
    {
        [$known, $dynamic, $bad, $seen] = [FeatureRegistry::keys(), self::dynamic(), [], 0];
        foreach ([app_path(), resource_path('views'), base_path('routes'), config_path()] as $dir) {
            foreach (File::allFiles($dir) as $file) {
                if ($file->getExtension() !== 'php') continue;
                foreach (self::asked($file->getContents()) as $arg) {
                    $seen++;
                    $keys = self::literal($arg) ?? self::constant($file->getContents(), $arg) ?? $dynamic[$arg] ?? null;
                    if ($keys === null && preg_match('/^\$\w+$/', $arg)) continue;   // وسيطٌ يمرّ من مُنادٍ يفحصه هذا الاختبارُ نفسُه
                    if ($keys === null) $bad[] = "{$file->getRelativePathname()}: «{$arg}» لا يُعرف مصدرُه، فاذكره في dynamic()";
                    foreach (array_diff((array) $keys, $known) as $k) $bad[] = "{$file->getRelativePathname()}: «{$k}» ليس في config/hub_features.php";
                }
            }
        }
        $this->assertGreaterThan(60, $seen, 'الفاحصُ لم يجد النداءات');
        $this->assertNotSame([], $dynamic['$this->feature()']);
        $this->assertSame([], array_values(array_unique($bad)));
    }

    /** الفاحصُ نفسُه يرى ما وُضع ليراه */
    #[DataProvider('planted')]
    public function test_المفتاحُ_الخطأ_يُرى(string $code, array $keys): void
    {
        $this->assertSame($keys, array_merge(...array_map(fn ($a) => self::literal($a) ?? self::constant("<?php\nuse App\\Support\\Sources\\MirrorScope;\n" . $code, $a) ?? [], self::asked($code))));
    }

    public static function planted(): array
    {
        return [
            'نصّ' => ["if (hub_capability('ai.asistant')) return;", ['ai.asistant']],
            'ثابت' => ['CompanyFeatures::on(MirrorScope::FEATURE, $c)', [MirrorScope::FEATURE]],
            'فتحٌ لشركة' => ["CompanyFeatures::set(\$u, 'sorces.odoo', \$c, true, 'سبب')", ['sorces.odoo']],
            'في سطرين' => ["CompanyFeatures::onlyEnabled(\n    'law.entites',\n    \$ids)", ['law.entites']],
        ];
    }

    /** @return list<string> وسيطُ المفتاح في كلِّ نداء */
    private static function asked(string $src): array
    {
        $out = [];
        foreach (self::CALLS as $re) {
            preg_match_all($re, (string) preg_replace('~^\s*(\*|//|/\*).*$~m', '', $src), $m);
            foreach ($m[1] as $a) if (! preg_match('/^(string|\?string)\s/', $a)) $out[] = trim($a);
        }

        return $out;
    }

    /** @return ?list<string> */
    private static function literal(string $arg): ?array
    {
        return preg_match("/^'([^'\$]+)'$/", $arg, $m) ? [$m[1]] : null;
    }

    /** @return ?list<string> ثابتُ صنفٍ، بأيّ اسمٍ كُتب */
    private static function constant(string $src, string $arg): ?array
    {
        if (! preg_match('/^(\\\\?[A-Za-z_\\\\]+)::([A-Z_]+)$/', $arg, $m)) return null;
        preg_match('/^namespace\s+([^;]+);/m', $src, $ns);
        preg_match('/^(?:abstract |final |readonly )*class\s+(\w+)/m', $src, $own);
        preg_match('/^use\s+([\\\\\w]+\\\\' . preg_quote($m[1], '/') . ');/m', $src, $use);
        $class = match (true) {
            in_array($m[1], ['self', 'static'], true) => ($ns[1] ?? '') . '\\' . ($own[1] ?? ''),
            str_contains($m[1], '\\') => ltrim($m[1], '\\'),
            default => $use[1] ?? (($ns[1] ?? '') . '\\' . $m[1]),
        };

        return defined("{$class}::{$m[2]}") ? [(string) constant("{$class}::{$m[2]}")] : null;
    }
}
