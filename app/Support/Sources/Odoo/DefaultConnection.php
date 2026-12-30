<?php

namespace App\Support\Sources\Odoo;

use App\Models\OdooConnection;
use App\Support\Ops\Odoo;

/**
 * **الاتصالُ الافتراضيّ في المرآة.** بياناتُه في الإعدادات (`odoo.*`) ولا صفَّ له، والمستوردُ يُنسب إلى صفّ.
 *
 * فيُنشأ له صفٌّ واحدٌ حين يفعل المالكُ عليه شيئاً (اختبارٌ أو تفاصيلُ أو اكتشافُ شركات)، قبل أوّل استيراد. فيه
 * الرابطُ والقاعدةُ والمستخدم للعرض والمقابلة، **ولا مفتاحَ فيه**: العميلُ يقرأ الأربعةَ من الإعدادات وقتَ النداء.
 * وبطاقاتُ اليوم لا تراه: معرّفُ الاتصال فيها ونبضتُه بقيا `default`.
 */
final class DefaultConnection
{
    public const NAME = 'الاتصال الافتراضي';

    /** تبدّل خادمُه من الإعدادات فخرج ما استُورد منه */
    public const AUDIT_MOVED = 'تبديل خادم اتصال أودو الافتراضي';

    /** صفُّه، ويُنشأ إن اكتملت بياناتُه في الإعدادات. null = قبل الهجرة، أو لا اتصالَ مضبوطاً */
    public static function adopt(): ?OdooConnection
    {
        if (! OdooConnection::extended()) return null;
        $now = self::now();
        $row = OdooConnection::adopted();
        // لا يعطّله زرٌّ في هذه النسخة: عطّلته شاشةُ نسخةٍ سابقة رأته خادماً كغيره
        if ($row !== null && ! $row->active) $row->forceFill(['active' => true])->save();
        if ($row !== null || in_array('', $now, true)) return $row;

        // وحذفته تلك الشاشة: يُرفع وسمُه فيصير اتصالاً محذوفاً كغيره، تُعرض بقيّتُه لتُمسح
        OdooConnection::onlyTrashed()->where('adopted_from', OdooConnection::FROM_SETTINGS)->update(['adopted_from' => null]);

        // بلا حراسة التعبئة: تحفظ أعمدةَ الجدول كما رأتها أوّلَ مرّة، فعمليّةٌ بدأت قبل الهجرة تُسقط الوسمَ بصمت
        return OdooConnection::unguarded(fn () => OdooConnection::query()->createOrFirst(['adopted_from' => OdooConnection::FROM_SETTINGS], ['name' => self::NAME, 'active' => true] + $now));
    }

    /**
     * صار في الإعدادات (أو سيصير) خادمٌ أو قاعدةٌ غيرُ ما استُورد منه؟ وإعداداتٌ فُرّغت ليست خادماً آخر.
     *
     * @param  array{url: string, db: string}|null  $to  ما سيُكتب، وnull = ما فيها الآن
     */
    public static function moved(OdooConnection $row, ?array $to = null): bool
    {
        $to ??= self::now();

        return $to['url'] !== '' && $to['db'] !== '' && (! OdooAddress::same($to['url'], (string) $row->url) || $to['db'] !== $row->db);
    }

    /** أهذا صفُّه، وإعداداتُه ناقصةٌ أو فُرّغت؟ كالمعطّل: لا يُنادى ولا يُستورد منه، وما استُورد محفوظ */
    public static function stopped(OdooConnection $c): bool
    {
        return $c->fromSettings() && Odoo::for(null)->incomplete();
    }

    /** آخرُ رابطٍ عُرف له: ما في الإعدادات، فإن فُرّغت فما بقي على صفّه */
    public static function lastUrl(): string
    {
        return Odoo::for(null)->host() ?: (string) OdooConnection::adopted()?->url;
    }

    /** الصفُّ ببيانات الإعدادات الآن، بلا حفظ: ما قيل عن القديم لا يقال عن الجديد */
    public static function fresh(OdooConnection $row): OdooConnection
    {
        return $row->fill(self::now() + ConnectionHealth::BLANK + ['last_ok_at' => null, 'last_version' => null]);
    }

    /**
     * يُستدعى بعد حفظ الإعدادات من أيِّ باب. وخادمٌ تبدّل يُخرج ما استُورد من القديم؛ فإن كان استيرادٌ جارياً
     * فأوّلُ ما تفعله التشغيلةُ التالية ({@see MirrorSync::run()}).
     *
     * وإعداداتٌ فُرّغت توقّفٌ لا خادمٌ آخر: يبقى على الصفّ آخرُ ما عُرف من هويّته، ويبقى إذنُ وجهته، فمن أعادها كما
     * كانت عاد كلُّ شيءٍ كما كان.
     *
     * @param  list<string>  $changed  ما كُتب من `odoo.*`
     */
    public static function follow(array $changed = []): void
    {
        $row = OdooConnection::adopted();
        if ($row !== null && in_array('odoo.key', $changed, true)) {
            // ما قيل عن المفتاح السابق لا يقال عن الجديد: تاريخُ انتهائه وتذكيرُه وما يملكه
            $row->forceFill(['key_ends_on' => null] + ConnectionHealth::BLANK)->save();
            KeyLife::settle($row);
        }
        $now = self::now();
        if ($now['url'] === '' || $now['db'] === '') return;

        PrivateRoute::dropUnless('default', Odoo::for(null)->host());
        if ($row === null) return;
        $had = self::moved($row) && ConnectionData::any($row->id);
        if (! $had) self::fresh($row)->save();
        elseif (MirrorSync::moveSource(self::fresh($row))) self::noteMoved();
    }

    public static function noteMoved(): void
    {
        hub_audit(self::AUDIT_MOVED, 'settings', null, self::NAME, ['company_id' => null, 'after' => ['mirror' => 'retired']]);
    }

    /** لماذا لا يُحفظ هذا الرابطُ في الإعدادات؟ (يسأله الكاتبُ الواحد `Settings` عن كلِّ باب) */
    public static function refuses(string $url): ?string
    {
        return OdooAddress::whyNotSave('default', $url, self::lastUrl());
    }

    /** @return array{url: string, db: string, username: string} بعرض أعمدتها */
    private static function now(): array
    {
        $o = Odoo::for(null);

        return ['url' => (string) hub_fit($o->host(), 300), 'db' => (string) hub_fit($o->database(), 120), 'username' => (string) hub_fit($o->account(), 200)];
    }
}
