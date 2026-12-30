<?php

namespace App\Support\Connect\Manifest;

/**
 * ما يقوله البيانُ عن الرسائل التي يرسلها مزوّد: كيف تُوقَّع، وأيُّ رقمٍ ونوعٍ تحمل، وأيُّ صفٍّ من أيِّ نوعٍ تعني.
 *
 * الاسمُ الذي فيه شرطةٌ رأس، وكلُّ ما عداه موضعٌ في المتن. ولا يُصدَّق إلا ما وُقّع، فما يقف في رأسٍ بجانب التوقيع يقرّر
 * على الأكثر ما يُقرأ ثانيةً من المصدر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Manifest/Messages.php
 */
final readonly class Messages
{
    public const OURS = 'ours';

    public const THEIRS = 'theirs';

    /**
     * @param  string  $kind  `hmac_sha256` أو `hmac_sha512` أو `hmac_sha1` أو `token`: السرُّ نفسُه في الرأس
     * @param  string  $before  ما يقف قبل التوقيع في رأسه
     * @param  ?array{moment: ?string, mark: string}  $parts  حيث الرأسُ قائمةٌ مثل `t=…,v1=…`: الأسماءُ فيها
     * @param  bool  $isTheMomentSigned  هل يشمل التوقيعُ اللحظةَ أيضاً
     * @param  ?string  $moment  الرأسُ الذي فيه لحظةُ الإرسال
     * @param  string  $once  رقمُها عند المزوّد
     * @param  string  $of  أيُّ نوعٍ من الرسائل هي
     * @param  array<string, array{dataset: string, key: string, row: string}>  $means  بكلمة المزوّد
     * @param  ?string  $source
     * @param  ?string  $host
     * @param  bool  $takes
     * @param  string  $secret
     * @param  array{en: string, ar: string}  $how
     */
    private function __construct(
        public string $kind,
        public string $header,
        public string $before,
        public ?array $parts,
        public bool $isTheMomentSigned,
        public string $as,
        public ?string $moment,
        public int $within,
        public string $once,
        public string $of,
        public array $means,
        public ?string $source,
        public ?string $host,
        public bool $takes,
        public string $secret,
        public array $how,
    ) {}

    /** @param  array<string, string>  $settings  للحساب الذي هذه رسائلُه */
    public static function of(Manifest $manifest, array $settings = []): ?self
    {
        $told = $manifest->told['messages'] ?? null;

        if ($told === null) {
            return null;
        }

        $signed = $told['signed'];

        return new self(
            $signed['kind'], $signed['header'], $signed['before'] ?? '', isset($signed['parts']) ? ['moment' => $signed['parts']['moment'] ?? null, 'mark' => $signed['parts']['mark']] : null,
            ($signed['over'] ?? 'body') === 't.body', $signed['as'] ?? 'hex', $signed['moment'] ?? null, (int) ($signed['within_minutes'] ?? 5) * 60,
            $told['once'], $told['kind'], array_map(static fn (array $one): array => ['dataset' => $one[0], 'key' => $one[1], 'row' => $one[2] ?? ''], $told['means'] ?? []),
            ((array) ($told['source'] ?? null))[0] ?? null, is_array($told['source'] ?? null) && $settings !== [] ? Blanks::host($told['source'][1], $settings) : null, (bool) ($told['takes'] ?? false), $told['secrets'] ?? self::OURS, $told['how'],
        );
    }

    public static function isAHeader(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9]+(-[A-Za-z0-9]+)+$/D', $name) === 1;
    }

    /** هل تقول متى أُرسلت. */
    public function tellsAMoment(): bool
    {
        return $this->moment !== null || ($this->parts['moment'] ?? null) !== null;
    }
}
