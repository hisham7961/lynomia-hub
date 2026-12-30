<?php

namespace Tests\Support\HiddenFields;

use App\Models\Role;
use App\Models\User;

/** قارئٌ يملك الوحداتِ كلَّها ومحجوبٌ عنه ما نسمّيه — وغيرُ ذلك يراه */
trait MasksReader
{
    /**
     * @param array<string, list<string>|string> $hide الوحدة ⇒ حقولُها المحجوبة (`*` كلُّها)
     * @param list<string> $flags راياتُ الدور
     * @param array<string, mixed> $more قيمُ الحساب والدور: `matrix` تُدمج فوق المصفوفة الكاملة
     */
    protected function reader(array $hide = [], array $flags = [], array $more = []): User
    {
        $all = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 0, 'exp' => 1, 'fieldsec' => 1];
        $keys = fn (string $m, $k) => $k === '*' ? array_column(hub_mod($m)['fields'], 'key') : (array) $k;
        $rules = [];
        foreach ($hide as $m => $k) $rules[$m] = array_fill_keys($keys($m, $k), $more['mode'] ?? 'hide');
        $role = Role::create(['name' => 'قارئ', 'scope' => 'all', 'flags' => array_fill_keys($flags, 1), 'field_rules' => $rules,
            'matrix' => ($more['matrix'] ?? []) + collect(array_keys(hub_modules()))->mapWithKeys(fn ($m) => [$m => $all])->all()]);

        return User::create(array_diff_key($more, ['matrix' => 1, 'mode' => 1]) + ['name' => 'قارئ', 'email' => uniqid('r') . '@t.local', 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    /** متنُ الصفحة بلا بصماتها، بعين قارئٍ حُجب عنه هذا */
    protected function seenBy(User $u, string $url): string
    {
        \Illuminate\Support\Facades\Cache::flush();
        $r = $this->actingAs($u)->get($url);
        $this->assertSame(200, $r->getStatusCode(), $url);

        return self::withoutOpaqueIds($r->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $r->streamedContent() : (string) $r->getContent());
    }

    /** ما لا يظهر وما يظهر — والرسالةُ تدلّ على موضعه بلا طباعة الصفحة كلِّها @param list<string> $gone @param list<string> $there */
    protected function assertShows(string $html, array $gone, array $there = [], string $why = ''): void
    {
        foreach ($gone as $v) {
            $at = mb_strpos($html, $v);
            $this->assertFalse($at, "$why ظهر المحجوب «{$v}»: " . ($at === false ? '' : preg_replace('/\s+/', ' ', strip_tags(mb_substr($html, max(0, $at - 160), 260)))));
        }
        foreach ($there as $v) $this->assertTrue(str_contains($html, $v), "$why غاب «{$v}»");
    }
}
