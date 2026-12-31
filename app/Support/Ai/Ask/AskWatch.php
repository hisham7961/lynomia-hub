<?php

namespace App\Support\Ai\Ask;

use App\Models\User;
use App\Support\Access\CompanyGrants;

/**
 * **ما يوقف سؤالاً في وسطه** (C-016 وC-017): مهلتُه الكلّيّة، وتغيُّرُ حقِّ صاحبه.
 *
 * يُسأل قبل كلِّ دورةٍ وبعدها. والحقُّ يُقرأ من القاعدة لا من هويّة الطلب المحمّلة: دورٌ عُدّل أو حسابٌ أُوقف
 * والنموذجُ يفكّر لا يظهر فيها. وما قُرئ قبل التغيير لا يُجاب منه: يقف السؤالُ كلُّه ولا يُصفّى بعضُه.
 */
final class AskWatch
{
    /** أقلُّ ما تبدأ به دورة. ومن سبقته دوراتٌ أبطأُ فمتوسّطُها */
    public const LEAST = 5.0;

    private const RIGHTS = ['role_id', 'status', 'account_type', 'companies', 'clients', 'expires_at'];

    private readonly float $began;

    /** متى تنتهي المهلة، ثوانيَ — يحملها سياقُ الحوكمة إلى النداء نفسِه (`GovernedCompletion`) */
    public readonly float $until;

    private readonly ?string $rights;

    private int $rounds = 0;

    public function __construct(private readonly User $user, int $seconds)
    {
        $this->began = self::now();
        $this->until = $this->began + $seconds;
        $this->rights = $this->rights();
    }

    public static function now(): float
    {
        return now()->getPreciseTimestamp(3) / 1000;
    }

    /** أتكفي بقيّةُ المهلة لدورةٍ أخرى؟ تُسأل قبلها، فتُعدّ */
    public function hasTime(): bool
    {
        $now = self::now();
        $need = max(self::LEAST, $this->rounds === 0 ? 0.0 : ($now - $this->began) / $this->rounds);
        $this->rounds++;

        return $this->until - $now >= $need;
    }

    /** أهو صاحبُ الحقِّ نفسِه الذي بدأ السؤال؟ */
    public function sameReader(): bool
    {
        return $this->rights() === $this->rights;
    }

    /** ما يحدّد ما يقرؤه، من القاعدة الآن. وهويّةٌ في الذاكرة لا صفَّ لها فلا يُقارن لها شيء */
    private function rights(): ?string
    {
        if (! $this->user->exists) return null;
        CompanyGrants::forget();
        $u = User::query()->with('role')->find($this->user->getKey());
        if ($u === null) return 'gone';
        $role = array_diff_key($u->role?->getAttributes() ?? [], ['name' => 1, 'created_at' => 1, 'updated_at' => 1]);

        return hash('sha256', serialize([array_intersect_key($u->getAttributes(), array_flip(self::RIGHTS)), $role, hub_company_ids($u)]));
    }
}
