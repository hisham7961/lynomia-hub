<?php

namespace App\Support\Research\Rules;

use App\Models\User;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * **مفتاحٌ واحدٌ يوقف كلَّ قراءةٍ من خارج Hub.** يُسأل من القاعدة قبل كلِّ طلبٍ وبين قفزتَي الصفحة الواحدة (`Door`)، بلا خبيئة:
 * مفتاحٌ يعمل بعد عشر دقائق ليس مفتاحاً. ولا يُمحى حين يُرفع.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Research/Rules/KillSwitch.php
 */
final class ReadingStop
{
    public const TABLE = 'outside_stops';

    public const AUDIT_STOP = 'إيقاف القراءة من الإنترنت';

    public const AUDIT_GO = 'إعادة القراءة من الإنترنت';

    /**
     * يُقرأ من القاعدة كلَّ مرّة، وقد يتغيّر بين سؤالين
     *
     * @phpstan-impure
     */
    public static function on(): bool
    {
        return SchemaCache::hasTable(self::TABLE) && DB::table(self::TABLE)->whereNull('lifted_at')->exists();
    }

    /** @return ?object{id: string, why: string, placed_by: ?string, placed_at: ?string} الإيقافُ القائم */
    public static function standing(): ?object
    {
        return SchemaCache::hasTable(self::TABLE) ? DB::table(self::TABLE)->whereNull('lifted_at')->orderBy('placed_at')->orderBy('id')->first(['id', 'why', 'placed_by', 'placed_at']) : null;
    }

    public static function mayTurn(User $u): bool
    {
        return hub_is_owner($u) && ! hub_is_client($u) && TwoPeople::isPerson($u);
    }

    public static function ready(): bool
    {
        return SchemaCache::hasTable(self::TABLE);
    }

    public static function stop(User $by, string $why): void
    {
        abort_unless(self::mayTurn($by), 403);
        abort_unless(self::ready(), 404);
        if (self::on()) return;   // ضغطتان: إيقافٌ واحد
        DB::table(self::TABLE)->insert(['id' => (string) Str::uuid(), 'why' => mb_substr($why, 0, 300), 'placed_by' => $by->id, 'placed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        hub_audit(self::AUDIT_STOP, null, null, 'كل ما يُقرأ من خارج Hub', ['reason' => mb_substr($why, 0, 300)]);
    }

    /** يرفع كلَّ إيقافٍ قائم: قد يكون اثنان ضغطا معاً */
    public static function go(User $by): void
    {
        abort_unless(self::mayTurn($by), 403);
        abort_unless(self::ready(), 404);
        $n = DB::table(self::TABLE)->whereNull('lifted_at')->update(['lifted_at' => now(), 'lifted_by' => $by->id, 'updated_at' => now()]);
        if ($n > 0) hub_audit(self::AUDIT_GO, null, null, 'كل ما يُقرأ من خارج Hub');
    }
}
