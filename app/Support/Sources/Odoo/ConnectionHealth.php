<?php

namespace App\Support\Sources\Odoo;

use App\Models\OdooConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * **حالُ الاتصال على صفّه**: آخرُ قراءةٍ نجحت، وآخرُ عطلٍ يخصّ الاتصالَ كلَّه بنوعه وسببه ووقته.
 *
 * يكتبه العميلُ نفسُه عند كلِّ نداء، فلا يعتمد على أن يضغط أحدٌ زرَّ الاختبار. ولا يُعاد كتابةُ الحال نفسِه قبل خمس
 * دقائق، وتبدّلُه يُكتب فوراً. ورفضُ نموذجٍ بعينه ليس عطلَ اتصال: لا يغيّر الحال.
 */
final class ConnectionHealth
{
    public const OK = 'ok';
    public const FAILING = 'failing';

    private const QUIET_SECONDS = 300;

    /** ما يُصفَّر حين تتبدّل بياناتُ الدخول: ما قيل عن الاتصال القديم لا يقال عن الجديد */
    public const BLANK = ['health' => null, 'failed_at' => null, 'failed_kind' => null, 'failed_why' => null, 'rights' => null, 'rights_found' => null, 'rights_at' => null];

    /** @param string $throttle مفتاحٌ يحمل بصمةَ بيانات الدخول: تبديلُها يبدأ حالاً جديداً */
    public static function note(string $connectionId, string $throttle, ?OdooFailure $e = null): void
    {
        if ($e !== null && ! $e->isOfTheConnection() || ! OdooConnection::extended()) return;
        $state = $e === null ? self::OK : $e->kind . '|' . sha1($e->getMessage());
        if (Cache::get($throttle) === $state) return;
        Cache::put($throttle, $state, self::QUIET_SECONDS);

        try {
            // المعطّلُ والمحذوفُ لا يُنادَيان: رفضُهما قرارٌ لا عطل
            DB::table('odoo_connections')->where(...($connectionId === 'default' ? ['adopted_from', OdooConnection::FROM_SETTINGS] : ['id', $connectionId]))
                ->where('active', true)->whereNull('deleted_at')->update($e === null
                ? ['health' => self::OK, 'last_ok_at' => now()]
                : ['health' => self::FAILING, 'failed_at' => now(), 'failed_kind' => $e->kind, 'failed_why' => hub_fit($e->getMessage(), 300)]);
        } catch (\Illuminate\Database\QueryException) {
            // أثرٌ جانبيّ: تعذُّرُ كتابته لا يُسقط قراءةً نجحت ولا يستر عطلَها
        }
    }
}
