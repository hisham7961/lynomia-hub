<?php

namespace App\Support\Fabric\Authority;

use Illuminate\Support\Facades\DB;

/**
 * من يُسمع أوّلاً حيث يذكر مصدران الشيءَ نفسَه: من اعتمده المالكُ في ذلك اليوم بترتيبه، وإلا من فعل قبل من نقل عنه.
 * الأصغرُ أسبق.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/FirstHand.php
 */
final class Places
{
    private const NOT_DECIDED = 1000;

    /** @var array<string, array{parts: list<Speaks>, kinds: array<string, string>}> */
    private array $known = [];

    public function __construct(private readonly Authorities $authorities) {}

    /** ما قُرّر بين تشغيلٍ وآخر: يُسأل عنه من جديد */
    public function afresh(): void
    {
        $this->known = [];
    }

    public function of(string $company, string $fact, string $source, string $day): int
    {
        ['parts' => $parts, 'kinds' => $kinds] = $this->known["{$company} {$fact}"] ??= [
            'parts' => $this->authorities->over($company, $fact),
            'kinds' => DB::table('connect_sources')->where('company_id', $company)->orderBy('id')->pluck('kind', 'id')->map('strval')->all(),
        ];
        foreach ($parts as $part) {
            if (! $part->holdsOn($day)) continue;
            $place = array_search($source, $part->sources, true);
            if ($place !== false) return (int) $place;
        }

        return self::NOT_DECIDED + Facts::rank($kinds[$source] ?? '');
    }
}
