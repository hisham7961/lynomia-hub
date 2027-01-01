<?php

namespace Tests\Feature\Advisers;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * نوعُ الحساب يُسأل عنه في `User` وحدَه (`team`، `clientAccounts`، `notAdvisers`، `isClientAccount`، `isAdviser`) أو بـ`hub_is_client`.
 * من كتب «ليس عميلاً» بيده عدّ المستشارَ موظفاً، وفتح له بابه.
 */
class AccountKindsTest extends TestCase
{
    private const BY_HAND = '~where\w*\(\s*\[?\s*[\'"](?:users\.)?account_type[\'"]|->account_type\s*\)?\s*(?:[!=]==?|\?\?)|[!=]==?\s*\$?\w+->account_type|(?:in_array|match)\s*\(\s*\$\w+->account_type~';

    public function test_لا_يقارن_أحد_نوع_الحساب_بيده(): void
    {
        $found = [];
        foreach (['app', 'routes', 'resources/views'] as $dir) foreach (File::allFiles(base_path($dir)) as $f) {
            $at = $dir . '/' . str_replace('\\', '/', $f->getRelativePathname());
            // تعريفُ النوع نفسُه، وحارسُه عند الحفظ
            if ($f->getExtension() !== 'php' || in_array($at, ['app/Models/User.php', 'app/Support/Law/Advisers/AdviserAccount.php'], true)) continue;
            $src = str_ends_with($at, '.blade.php') ? (string) preg_replace('~\{\{--.*?--\}\}~s', '', $f->getContents()) : php_strip_whitespace($f->getPathname());
            if (preg_match_all(self::BY_HAND, $src, $m)) $found[$at] = $m[0];
        }
        $this->assertSame([], $found);
    }

    public function test_الماسح_يرى_ما_يجب_أن_يراه(): void
    {
        foreach (["->where('account_type', '!=', 'client')", "->whereNotIn('users.account_type', ['client'])", "\$u->account_type !== 'client'", "'client' === \$u->account_type", "in_array(\$u->account_type, ['client'])"] as $bad) $this->assertSame(1, preg_match(self::BY_HAND, $bad), $bad);
        foreach (["\$u->account_type = 'internal'", "'accountType' => \$u->account_type,", "->get(['id', 'account_type'])"] as $fine) $this->assertSame(0, preg_match(self::BY_HAND, $fine), $fine);
    }
}
