<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\Company;

/** أيُّ شركةٍ يسأل عنها؟ واحدةٌ له تُقرأ، وأكثرُ منها أو اسمٌ غريبٌ تعود بالقائمة بلا أرقام */
final readonly class CompanyPick
{
    private function __construct(public string $id, public string $name, public ?AskToolResult $ask)
    {
    }

    /** @param list<string> $allowed ما يقرؤه السائلُ الآن */
    public static function of(array $allowed, mixed $asked): self
    {
        $companies = Company::query()->whereIn('id', $allowed)->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')
            ->mapWithKeys(fn ($name, $id) => [(string) $id => trim((string) $name)])->all();
        $asked = trim((string) $asked);
        $picked = $asked === '' ? $companies : array_filter($companies, fn (string $name, int|string $id) => $asked === (string) $id || mb_strtolower($asked) === mb_strtolower($name), ARRAY_FILTER_USE_BOTH);
        if (count($picked) === 1) return new self((string) array_key_first($picked), (string) reset($picked), null);

        return new self('', '', AskToolResult::ok(array_map(fn (string $name, int|string $id) => ['company' => $name, 'company_id' => (string) $id], $companies, array_keys($companies)), [], [],
            'لم تُقرأ أرقام: ' . ($asked === '' ? 'للقارئ أكثرُ من شركة' : 'لا شركةَ واحدةً بهذا الاسم في نطاقِه') . '. أعِد النداءَ بـ`company` من القائمة، أو اسأله أيَّها يريد.',
            false, ['companies' => array_map('strval', array_keys($companies))]));
    }
}
