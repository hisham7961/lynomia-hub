<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * D-016: كلُّ دورٍ قائمٍ يجمع بين الشركات اليوم، فتُكتب له الرايةُ صراحةً. لا يتغيّر شيءٌ على أحدٍ حتى يسحبها المالك من
 * دور، والدورُ الجديدُ لا يحملها حتى تُختار له. وغيابُها يُقرأ «يجمع» (`OneCompany`)، فالرجوعُ يحذف المكتوبَ هنا وحدَه.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->each(fn (array $flags): array => $flags + ['combine' => 1]);
    }

    /** ما سحبه المالكُ (`0`) يبقى مكتوباً: كودٌ أقدم لا يقرؤه، وكودٌ يعود إليه يجد قرارَه */
    public function down(): void
    {
        $this->each(fn (array $flags): array => (int) ($flags['combine'] ?? 0) === 1 ? array_diff_key($flags, ['combine' => 1]) : $flags);
    }

    /** @param Closure(array<string, mixed>): array<string, mixed> $as */
    private function each(Closure $as): void
    {
        if (! Schema::hasTable('roles')) return;
        foreach (DB::table('roles')->where('is_owner', false)->orderBy('id')->get(['id', 'flags']) as $role) {
            $flags = json_decode((string) ($role->flags ?? '[]'), true);
            $flags = is_array($flags) ? $flags : [];
            if (($now = $as($flags)) !== $flags) DB::table('roles')->where('id', $role->id)->update(['flags' => json_encode((object) $now, JSON_UNESCAPED_UNICODE)]);
        }
    }
};
