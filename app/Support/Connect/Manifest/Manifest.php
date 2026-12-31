<?php

namespace App\Support\Connect\Manifest;

use App\Support\Connect\Contracts\Refused;
use Illuminate\Support\Arr;
use InvalidArgumentException;

/**
 * موصلٌ كبيانات، يُقرأ مرّة. ولا يصير بياناً إلا ما لا تجد فيه {@see ManifestCheck} عيباً، فمن يحمله لا يسأل ثانية.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Manifest/Manifest.php
 */
final readonly class Manifest
{
    /** يُكتب لـ`gives.token` حيث لا يقف الحقُّ في الجواب: ما يضعه الجوابُ يعود كما جاء. */
    public const COOKIES = 'cookies';

    /**
     * @param  array{en: string, ar: string}  $names
     * @param  list<string>  $hosts
     * @param  array<string, array<string, mixed>>  $settings  بالمفتاح
     * @param  array<string, mixed>  $auth
     * @param  array<string, mixed>  $limits
     * @param  array<string, mixed>  $errors
     * @param  array<string, Reads>  $datasets
     * @param  array<string, Asked>  $asks  كلُّ سؤالٍ يسمّيه، بالمفتاح الذي يحمله النداء
     * @param  array<string, mixed>  $told  كما كُتب
     */
    private function __construct(
        public string $key,
        public int $version,
        public array $names,
        public string $area,
        public array $hosts,
        public array $settings,
        public array $auth,
        public array $limits,
        public array $errors,
        public array $datasets,
        public array $asks,
        public array $told,
    ) {}

    /** @param  array<string, mixed>  $told */
    public static function of(array $told): self
    {
        $problems = ManifestCheck::problems($told);

        if ($problems !== []) {
            throw new InvalidArgumentException('The manifest '.(is_string($told['key'] ?? null) ? $told['key'] : '?').' is not one: '.$problems[0]['at'].' '.$problems[0]['why'].'.');
        }

        $datasets = array_combine(array_keys($told['datasets']), array_map(Reads::read(...), array_keys($told['datasets']), array_values($told['datasets'])));

        return new self(
            $told['key'], $told['version'], $told['names'], $told['area'], array_values($told['hosts']),
            array_column($told['settings'] ?? [], null, 'key'), $told['auth'], (array) ($told['limits'] ?? []), (array) ($told['errors'] ?? []),
            $datasets, self::asksOf($told, $datasets), $told,
        );
    }

    /**
     * @param  array<string, mixed>  $told
     * @param  array<string, Reads>  $datasets
     * @return array<string, Asked>
     */
    private static function asksOf(array $told, array $datasets): array
    {
        $asks = ['probe' => Asked::read('probe', $told['probe'], $told['probe'])];

        if (isset($told['auth']['granted'])) {
            $asks['granted'] = Asked::read('granted', $told['auth']['granted'], $told['auth']['granted']);
        }

        if (isset($told['sources']['list'])) {
            $asks['sources'] = Asked::read('sources', $told['sources']['list']['ask'], $told['sources']['list']);
        }

        // بعضُهم لا يقول عن متجره عملتَه ومنطقتَه إلا بسؤالٍ ثانٍ
        if (isset($told['sources']['one']['ask'])) {
            $key = $told['sources']['one']['key'];
            $asks['source'] = Asked::read('source', $told['sources']['one']['ask'], is_string($key) ? ['must' => [$key]] : []);
        }

        foreach ($datasets as $key => $reads) {
            $asks[$key] = $reads->ask;

            if ($reads->one !== null) {
                $asks["{$key}.one"] = $reads->one;
            }

            foreach ($reads->then as $name => $one) {
                $asks["{$key}.{$name}"] = $one['ask'];
            }

            foreach ($reads->beside as $name => $one) {
                $asks["{$key}.{$name}"] = $one['ask'];
            }

            foreach ($reads->parts as $part) {
                $asks[$part->ask->of] = $part->ask;
            }

            if ($reads->made !== null) {
                $asks[$reads->made->asks->of] = $reads->made->asks;
                $asks[$reads->made->waits->of] = $reads->made->waits;
            }

            foreach ((array) ($told['datasets'][$key]['report']['asks'] ?? []) as $name => $one) {
                $asks["{$key}.{$name}"] = Asked::read("{$key}.{$name}", (array) $one, (array) $one);
            }
        }

        return $asks;
    }

    public function ask(string $of): Asked
    {
        return $this->asks[$of] ?? throw new Refused(Refused::NOT_ASKED, 'question_not_named');
    }

    /**
     * هل يثبت الجوابُ أيُّ حسابٍ هو المصدر: رقمُه يقف في الجواب، أو في المسار الذي سُئل حيث يُرفض حقٌّ آخر. وإلا فالرقمُ ما
     * كتبه شخص، وأيُّ حقٍّ يجيب تحته.
     */
    public function tellsWhoseItIs(): bool
    {
        $sources = $this->told['sources'];
        $key = ($sources['one'] ?? $sources['list'])['key'];

        return isset($sources['list']['under']) ? false : is_string($key) || (isset($key['setting']) && isset($sources['one']) && str_contains((string) ($sources['one']['ask'] ?? $this->told['probe'])['path'], '{'.$key['setting'].'}'));
    }

    public function dataset(string $key): Reads
    {
        return $this->datasets[$key] ?? throw new Refused(Refused::NOT_ASKED, 'dataset_not_named');
    }

    /**
     * مضيفو حسابٍ واحد.
     *
     * @param  array<string, string>  $settings
     * @return array<string, string> الاسمُ كما يُسأل، بحسب ما يكتبه البيان
     */
    public function hostsFor(array $settings): array
    {
        $hosts = [];

        foreach ($this->hosts as $written) {
            $own = self::ownHost($written);
            $region = self::regionOf($written);
            $hosts[$written] = match (true) {
                $own !== null => strtolower($settings[$own] ?? ''),
                // اسمٌ يحمله البيانُ نفسُه وحده.
                $region !== null => in_array($settings[$region] ?? null, (array) ($this->settings[$region]['one_of'] ?? []), true) ? $settings[$region] : throw new Refused(Refused::NOT_ASKED, 'setting_unfit'),
                default => Blanks::host($written, $settings),
            };
        }

        return $hosts;
    }

    /** الإعدادُ الذي يحمل اسماً كاملاً لنظامٍ يشغّله أصحابُه، أو null. */
    public static function ownHost(string $written): ?string
    {
        return preg_match('/^\{own:([a-z][a-z0-9_]*)\}$/D', $written, $met) === 1 ? $met[1] : null;
    }

    /** الإعدادُ الذي يختار واحداً من الأسماء الكاملة في البيان، أو null. */
    public static function regionOf(string $written): ?string
    {
        return preg_match('/^\{([a-z][a-z0-9_]*)\}$/D', $written, $met) === 1 ? $met[1] : null;
    }

    /** @return list<string> الأسرارُ التي يعطيها شخص */
    public function secrets(): array
    {
        return array_values(array_column((array) ($this->auth['secrets'] ?? []), 'key'));
    }

    /** ممَّ صُنع، في رقمٍ واحد: رقمٌ آخرُ بيانٌ آخر. */
    public function digest(): string
    {
        return hash('sha256', (string) json_encode($this->told, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function whyRetired(): ?string
    {
        $retired = $this->told['retired'] ?? null;

        return $retired === null ? null : (string) (is_array($retired) ? $retired['en'] : $retired);
    }

    /** الموصلُ الذي تقول حساباتُه الشيءَ نفسَه، حيث تقاعد هذا وله بديل. */
    public function leadsTo(): ?string
    {
        return $this->told['retired']['to'] ?? null;
    }

    /** هل مفتاحُ مصدرٍ هو لشيءٍ واحدٍ عند المزوّد أيّاً كان السائل. null = لم يُقل، فلا يُعدّ اثنان واحداً ولا اثنين بلا شخص. */
    public function isOneEverywhere(): ?bool
    {
        return $this->told['sources']['is_one_everywhere'] ?? null;
    }

    /**
     * ما يقوله عن كلفة سؤالٍ واحد: كلمات، وسعرُه حيث يعرفه الموصل.
     *
     * @return array{en: string, ar: string, each?: array{amount: string, currency: string}}|null null حيث السؤالُ بلا كلفة
     */
    public function costsOf(string $question): ?array
    {
        return $this->told['datasets'][explode('.', $question)[0]]['costs'] ?? $this->told['costs'] ?? null;
    }

    /** @return array{en: string, ar: string, each?: array{amount: string, currency: string}}|null أيُّ شيءٍ فيه له كلفة */
    public function costs(): ?array
    {
        return $this->told['costs'] ?? Arr::first(array_column($this->told['datasets'], 'costs'), static fn (mixed $one): bool => $one !== null);
    }
}
