<?php

namespace App\Support\Sources\Odoo;

use App\Models\OdooConnection;
use App\Models\User;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\Counted;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **متى ينتهي مفتاحُ أودو؟** — تاريخٌ يكتبه المالكُ إن أراد (أودو لا يقوله لمن يقرأ)، وتذكيرٌ واحدٌ قبله.
 *
 * التنبيهُ واحدٌ لكلِّ اتصالٍ وتاريخ، يبلغ كلَّ مالكٍ مرّةً، ويبقى مفتوحاً في مركز التنبيهات حتى يُبدَّل المفتاحُ
 * أو تاريخُه. ولا يُوقَف الاتصالُ عند التاريخ: أودو وحدَه يعرف هل انتهى.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Odoo/{KeyLife,OdooKeyReminders}.php (أربعةُ تذكيراتٍ صارت واحداً)
 */
final class KeyLife
{
    public const DAYS_BEFORE = 14;
    public const LONGEST_YEARS = 10;

    /** ما بقي منه هذا أو أقلّ شدّتُه عالية */
    private const NEAR_DAYS = 3;

    private const PREFIX = 'odoo.key_ends:';

    /** الأيّامُ الباقية، والسالبُ مضى، وnull = لم يُكتب تاريخ */
    public static function left(OdooConnection $c): ?int
    {
        if ($c->key_ends_on === null) return null;
        $tz = (string) config('app.timezone');

        return (int) round(CarbonImmutable::today($tz)->diffInDays(CarbonImmutable::parse($c->key_ends_on->toDateString(), $tz), false));
    }

    /** ما يُعرض في بطاقة الاتصال @return array{tone: string, text: string}|null */
    public static function says(OdooConnection $c): ?array
    {
        $left = self::left($c);
        if ($left === null) return null;
        $on = $c->key_ends_on?->toDateString();

        return match (true) {
            $left < 0 => ['tone' => 'bad', 'text' => 'انتهى مفتاحُه في ' . $on . ' كما كُتب هنا. ولّد غيرَه في أودو واكتبه مع تاريخه الجديد.'],
            $left === 0 => ['tone' => 'bad', 'text' => 'ينتهي مفتاحُه اليوم (' . $on . ')'],
            default => ['tone' => $left <= self::DAYS_BEFORE ? 'wn' : 'g', 'text' => 'ينتهي مفتاحُه في ' . $on . '، بعد ' . Counted::of($left, 'day')],
        };
    }

    /** يرفع ما اقترب، ويُغلق ما تبدّل تاريخُه أو ذهب اتصالُه @return int ما هو مفتوحٌ الآن */
    public static function remind(): int
    {
        $due = [];
        $rows = OdooConnection::extended() ? OdooConnection::query()->where('active', true)->whereNotNull('key_ends_on')->orderBy('name')->orderBy('id')->get() : [];
        foreach ($rows as $c) {
            /** @var OdooConnection $c */
            if (($left = (int) self::left($c)) > self::DAYS_BEFORE) continue;
            $on = $c->key_ends_on?->toDateString();
            AlertEngine::raise($due[] = self::PREFIX . $c->routeId() . ':' . $on, [
                'title' => ($left < 0 ? 'انتهى' : 'ينتهي') . ' مفتاحُ أودو «' . $c->name . '» في ' . $on,
                'body' => 'ولّد مفتاحاً جديداً من حساب مستخدم القراءة في أودو، واكتبه في شاشة خوادم أودو مع تاريخ انتهائه. حين ينتهي القديمُ يقف الاستيرادُ وتقف بطاقاتُ أودو.',
                'severity' => $left <= self::NEAR_DAYS ? 'high' : 'medium', 'domain' => SourceCheck::DOMAIN, 'subject' => $c->name,
                'link' => route('integrations.odoo', absolute: false), 'recipients' => self::owners(),
            ]);
        }
        self::close(self::PREFIX, $due);

        return count($due);
    }

    /** يُغلق ما فُتح لهذا الاتصال بتاريخٍ لم يعد تاريخَ مفتاحه، ساعةَ تبدّله لا في المهمّة التالية */
    public static function settle(OdooConnection $c): void
    {
        self::close(self::PREFIX . $c->routeId() . ':', [self::PREFIX . $c->routeId() . ':' . $c->key_ends_on?->toDateString()]);
    }

    /** @param list<string> $but */
    private static function close(string $prefix, array $but): void
    {
        $open = DB::table('alert_instances')->whereNull('rule_id')->where('domain', SourceCheck::DOMAIN)->where('status', '!=', 'resolved')->orderBy('id')->pluck('dedup_key')->all();
        foreach ($open as $key) {
            if (str_starts_with((string) $key, $prefix) && ! in_array($key, $but, true)) AlertEngine::settle((string) $key);
        }
    }

    /** من يملك الاتصالات @return list<string> */
    private static function owners(): array
    {
        return User::query()->where('status', User::STATUS_ACTIVE)->whereHas('role', fn ($q) => $q->where('is_owner', true))->orderBy('id')->pluck('id')->map('strval')->all();
    }
}
