<?php

namespace App\Support\Assets;

use App\Models\Website;
use App\Support\Platform\WebHost;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * **لا موقعان لنطاقٍ واحد.** يُفحص عند الكتابة من كلِّ باب (النموذج والاستيراد والـAPI والجوال) لأن الحارسَ على النموذج
 * نفسِه. وما كان مكرَّراً قبله يبقى ويُعدَّل كما كان، ويُعرض في «الحضور الرقمي» ليدمجه إنسان.
 */
final class SiteHosts
{
    /**
     * قبل كلِّ حفظ. النطاقُ يُحسب من الرابط دائماً ولا يُؤخذ مما أُرسل. ويُردّ من يكتب نطاقاً له سجلّ. وما كتبه أمرٌ
     * مجدولٌ أو بذرةٌ لا يُردّ: يبقى بلا مفتاحٍ ويُعرض مكرَّراً. وكذلك سجلٌّ يُستعاد من السلة: الاستعادةُ لا تُمنع.
     */
    public static function keep(Website $w): void
    {
        // الشيفرةُ تصل قبل هجرتها: يُحفظ الموقعُ كما كان، و`fill` تحسب نطاقَه بعدها
        if (! hub_has_col('websites', 'host_key')) return;
        $site = WebHost::site($w->url);
        $w->setAttribute('site_host', $site ?? '');
        if ($site === null || $w->trashed()) {
            $w->setAttribute('host_key', null);

            return;
        }
        self::fill();
        $other = self::others($site, $w)->first(['id', 'name']);
        if ($other === null) {
            self::free($site);
            $w->setAttribute('host_key', $site);

            return;
        }
        $new = ! $w->exists || WebHost::site($w->getOriginal('url')) !== $site;
        if ($new && auth()->check()) throw self::taken($site, (string) $other->id);
        $w->setAttribute('host_key', ! $new && $w->getOriginal('host_key') === $site ? $site : null);
    }

    /** سبقه نموذجٌ آخر بين الفحص والكتابة: الرسالةُ نفسُها لا خطأُ قاعدة */
    public static function taken(string $site, ?string $otherId = null): ValidationException
    {
        $host = WebHost::shown($site);
        $otherId ??= Website::query()->where('host_key', $site)->value('id');
        $seen = $otherId === null ? null : hub_read('websites')?->where('id', $otherId)->value('name');

        return ValidationException::withMessages(['url' => $seen !== null && hub_field_mode(auth()->user(), 'websites', 'name') !== 'hide'
            ? "«{$host}» مسجَّلٌ من قبل باسم «{$seen}». عدّل ذلك السجلَّ بدل سجلٍّ ثانٍ للموقع نفسِه."
            : "«{$host}» مسجَّلٌ من قبل في سجلٍّ لا تراه. اسأل من يدير المواقع عنه."]);
    }

    /** السجلاتُ الأخرى للنطاق نفسِه، الأقدمُ أولاً @return \Illuminate\Database\Eloquent\Builder<Website> */
    private static function others(string $site, Website $but): \Illuminate\Database\Eloquent\Builder
    {
        $q = Website::query()->where('site_host', $site);
        if ($but->exists) $q->where('id', '!=', $but->getKey());

        $q->orderBy('created_at')->orderBy('id');

        return $q;
    }

    /**
     * يحسب نطاقَ ما كُتب بلا نموذج (بذرةٌ أو كتابةٌ خام). لا يرفع نسخةَ السجل ولا يكتب في التدقيق: لم يتغيّر فيه شيءٌ
     * كتبه إنسان
     */
    public static function fill(): void
    {
        if (! Schema::hasColumn('websites', 'host_key')) return;
        foreach (DB::table('websites')->whereNull('site_host')->orderBy('created_at')->orderBy('id')->get(['id', 'url', 'deleted_at']) as $r) {
            $site = WebHost::site($r->url);
            DB::table('websites')->where('id', $r->id)->update(['site_host' => $site ?? '']);
            if ($site === null || $r->deleted_at !== null) continue;
            if (DB::table('websites')->where('site_host', $site)->whereNull('deleted_at')->where('id', '!=', $r->id)->exists()) continue;
            self::free($site);
            DB::table('websites')->where('id', $r->id)->update(['host_key' => $site]);
        }
    }

    /** مفتاحٌ بقي على سجلٍّ في السلة لا يمنع موقعاً جديداً */
    private static function free(string $site): void
    {
        DB::table('websites')->where('host_key', $site)->whereNotNull('deleted_at')->update(['host_key' => null]);
    }
}
