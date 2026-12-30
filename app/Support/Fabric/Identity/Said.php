<?php

namespace App\Support\Fabric\Identity;

/** ما يقوله مفتاحٌ واحدٌ عن نفسه الآن، عند مصدرٍ أو في مرآة أودو */
final class Said
{
    public readonly string $ref;

    /** القرارُ بشأنه يبقى ما بقي هذا كما هو. المبلغُ والسعرُ ليسا منه: يتغيّران والشيءُ هو */
    public readonly string $mark;

    /** الشيءُ الذي يقوم عليه، والرابطُ الذي يقول ذلك، وما كان يقوله يومَها */
    public ?int $thing = null;

    public ?int $link = null;

    public ?string $was = null;

    /**
     * @param  string  $origin  `source:<مصدر>` أو `odoo:<اتصال>`
     * @param  ?string  $code  رقمُ الطلب، أو رمزُ الصنف
     * @param  ?string  $other  رقمُ الطلب عند السوق الذي جاء منه، أو الباركود
     * @param  ?string  $article  رقمُ الصنف الجامع لأشكاله
     * @param  ?string  $words  كلامُ البنك عن حركة: يُقارَن به هنا، ولا يُكتب ولا يُعرض ولا يدخل البصمة
     */
    public function __construct(
        public readonly string $origin,
        public readonly string $key,
        public readonly ?string $name = null,
        public readonly ?string $plain = null,
        public readonly ?string $code = null,
        public readonly ?string $other = null,
        public readonly ?string $article = null,
        public readonly ?string $amount = null,
        public readonly ?string $currency = null,
        public readonly ?string $day = null,
        #[\SensitiveParameter]
        public readonly ?string $words = null,
    ) {
        $this->ref = "{$origin}|{$key}";
        $this->mark = md5(($code ?? '-') . '|' . ($other ?? '-') . '|' . ($plain ?? '-'));
    }

    public function source(): ?string
    {
        return self::sourceOf($this->origin);
    }

    public static function sourceOf(string $origin): ?string
    {
        return str_starts_with($origin, 'source:') ? substr($origin, 7) : null;
    }

    /** @return array{0: string, 1: string} الأصلُ والمفتاح */
    public static function parts(string $ref): array
    {
        $at = (int) strpos($ref, '|');

        return [substr($ref, 0, $at), substr($ref, $at + 1)];
    }
}
