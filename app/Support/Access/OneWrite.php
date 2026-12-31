<?php

namespace App\Support\Access;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;
use WeakMap;

/**
 * **معاملةٌ تلفّ طلباً كاملاً، ولا تُعمي ما فيه عمّا يكتبه غيرُه.**
 *
 * معاملةُ InnoDB تقرأ افتراضاً صورةً واحدةً من أوّل قراءةٍ فيها. فكلُّ «قرأ، فتصادم، فقرأ ثانيةً» داخلها يعيد ما قرأه أوّلاً:
 * الرقمُ التالي هو الرقمُ المأخوذ نفسُه كلَّ محاولة، ومن سبق إلى النطاق لا يُرى. وهذه الحلقاتُ كُتبت لطلبٍ بلا معاملة.
 * فهذه المعاملةُ وحدَها `READ COMMITTED`: كلُّ قراءةٍ ترى ما أُودع قبلها، كما لو لم تكن معاملة. ولا قراءةَ قافلةٌ عند إعادة
 * الترقيم: هي في MySQL تقفل الفجوةَ بعد آخر رقم، فيتعاطل اثنان يرقّمان معاً. و SQLite كاتبُها واحدٌ فلا صورةَ تتأخّر.
 *
 * وخرقُ الفريد يردّ جملتَه وحدَها، فتبقى المعاملةُ صالحةً على المحرّكات كلِّها. أمّا التعاطلُ فيُلغيها كلَّها: يُعاد الطلبُ من
 * أوّله، فلا شيءَ منه بقي، وما طال يُقال لصاحبه. وتعاطلٌ ابتلعه أثرٌ جانبيٌّ (مسارُ عمل) لا يمضي ما بعده كأنّ شيئاً لم يكن.
 */
final class OneWrite
{
    public const BUSY = 'سبقك تعديلٌ آخر في اللحظة نفسِها، فلم يُحفظ شيء. أعد المحاولة.';

    private const TRIES = 3;

    /** @var WeakMap<Connection, bool>|null اتّصالاتٌ تُراقَب، وأيُّها داخل معاملته الآن */
    private static ?WeakMap $watched = null;

    /** @var list<array{0: string, 1: string}>|null ملفّاتٌ رُفعت في المعاملة القائمة ولم تُودَع بعد. و`null` خارجَها */
    private static ?array $stored = null;

    /** متى بدأ الطلبُ المُعاد، أوّلَ مرّة */
    private static ?CarbonInterface $began = null;

    /**
     * @template T
     *
     * @param  \Closure(): T  $act
     * @return T
     */
    public static function run(\Closure $act): mixed
    {
        [$was, self::$began] = [self::$began, self::$began ?? now()];
        try {
            for ($try = 1; ; $try++) {
                try {
                    return self::seeing($act);
                } catch (Throwable $e) {
                    // داخل معاملةٍ أوسع: أوسعُها هي التي تُعيد
                    if (DB::transactionLevel() > 0 || ! self::undone($e)) throw $e;
                    if ($try < self::TRIES && self::deadlocked($e)) {
                        usleep(random_int(10, 60) * 1000 * $try);
                        continue;
                    }
                    report($e);
                    abort_if(request()->expectsJson() || request()->is('api/*'), 409, self::BUSY);
                    throw new HttpResponseException(back()->withInput()->with('err', self::BUSY));
                }
            }
        } finally {
            self::$began = $was;
        }
    }

    /** اللحظةُ التي يُقاس بها تأكيدُ الهويّة: بدايةُ الطلب، فلا يُسأل صاحبُه ثانيةً لأنّ نافذتَه انقضت وهو يُعاد */
    public static function began(): CarbonInterface
    {
        return self::$began ?? now();
    }

    /** ملفٌّ رُفع في الطلب: إن أُلغيت معاملتُه مُحي معها، فلا يبقى ما لا سجلَّ يشير إليه. وخارجَها لا شيء */
    public static function stored(string|false $path, string $disk = 'local'): string|false
    {
        if (self::$stored !== null && is_string($path)) self::$stored[] = [$disk, $path];

        return $path;
    }

    /** لحلقةٍ تنسب كلَّ عطلٍ إلى سجلِّه: أذهب ما قبله معه؟ */
    public static function tookAll(Throwable $e): bool
    {
        return DB::transactionLevel() > 0 && self::undone($e);
    }

    private static function undone(Throwable $e): bool
    {
        return app(ConcurrencyErrorDetector::class)->causedByConcurrencyError($e);
    }

    private static function deadlocked(Throwable $e): bool
    {
        return ! str_contains($e->getMessage(), 'Lock wait timeout');      // انتظر أصلاً ما يكفي
    }

    /**
     * المعاملةُ نفسُها بلا إعادة: لما لا يُعاد من أوّله (ملفُّ استيراد).
     *
     * @template T
     *
     * @param  \Closure(): T  $act
     * @return T
     */
    public static function seeing(\Closure $act): mixed
    {
        $was = self::$stored;
        self::$stored ??= [];
        $before = count(self::$stored);
        try {
            return self::reading(function () use ($act) {
                // تُسجَّل قبل غيرها فتسبقها: ما أُودع لا يُمحى وإن سقط ما يلي الإيداع
                DB::afterCommit(function (): void { self::$stored = []; });

                return $act();
            });
        } catch (Throwable $e) {
            foreach (array_splice(self::$stored, $before) as [$disk, $path]) rescue(fn () => Storage::disk($disk)->delete($path));
            throw $e;
        } finally {
            if ($was === null) self::$stored = null;
        }
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $act
     * @return T
     */
    private static function reading(\Closure $act): mixed
    {
        $db = DB::connection();
        if ($db->transactionLevel() > 0 || $db->getDriverName() !== 'mysql') return $db->transaction($act);
        self::watch($db);
        $db->getPdo()->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');      // للتالية وحدَها
        self::$watched[$db] = true;
        try {
            return $db->transaction(function () use ($db, $act) {
                try {
                    $did = $act();
                    $db->getPdo()->exec('DO 0');      // حالُ المعاملة لا يُعرف إلا من جملةٍ نجحت بعد التعاطل
                } catch (Throwable $e) {
                    throw self::undone($e) || $db->getPdo()->inTransaction() ? $e : self::swallowed($e);
                }

                return $db->getPdo()->inTransaction() ? $did : throw self::swallowed();
            });
        } finally {
            self::$watched[$db] = false;
        }
    }

    /** بعد تعاطلٍ ابتُلع يُكتب ما يلي بلا معاملة: يُوقف عند أوّل جملةٍ يُعرف فيها */
    private static function watch(Connection $db): void
    {
        self::$watched ??= new WeakMap;
        if (isset(self::$watched[$db])) return;
        self::$watched[$db] = false;
        $db->beforeExecuting(function ($sql, $bindings, Connection $on): void {
            if ((self::$watched[$on] ?? false) && $on->transactionLevel() > 0 && ! $on->getPdo()->inTransaction()) throw self::swallowed();
        });
    }

    private static function swallowed(?Throwable $was = null): DeadlockException
    {
        return new DeadlockException('Deadlock found when trying to get lock; the transaction is gone', 0, $was);
    }
}
