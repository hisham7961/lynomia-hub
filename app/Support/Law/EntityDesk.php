<?php

namespace App\Support\Law;

use App\Models\Company;
use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Models\LegalEntityFact;
use App\Models\LegalEntityGrant;
use App\Models\User;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\Facts\FactKey;
use App\Support\Law\Facts\FactShape;
use App\Support\Money\CurrencyCode;
use App\Support\Platform\Digits;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/{LegalEntityDirectory,Profile/IdentityRegister,Profile/IdentityConflicts,Profile/EntityOnADay}.php
 *
 * من هو الكيان: يُكتب، ويتغيّر من يوم، ويُصحَّح، ويُحلّ. لا يُحذف إلا مسودةً لم تُربط. وما تغيّر يُحفظ كما كان إلى ليلةِ تغيُّره.
 */
final class EntityDesk
{
    public const AUDIT = 'ملف كيان قانوني';

    /** ما يقوله الملفُّ عن الكيان ⇒ اسمُه على الشاشة. ومنه بصمةُ ما يُتحقَّق منه، وما يُحفظ قبل أن يتغيّر */
    public const SAYS = [
        'name_ar' => 'الاسم القانوني بالعربية', 'name_en' => 'الاسم القانوني بالإنجليزية', 'kind' => 'النوع', 'status' => 'الحال', 'country' => 'الدولة', 'place' => 'الإمارة أو المنطقة الحرّة', 'form' => 'الشكل القانوني',
        'registration_no' => 'رقم السجل التجاري', 'tax_no' => 'الرقم الضريبي', 'currency' => 'العملة', 'formed_on' => 'تاريخ التأسيس', 'dissolved_on' => 'تاريخ الحلّ',
    ];

    /** ما يُملأ من صفحة الشركة: العمودُ ⇒ عمودُها */
    private const FROM = ['name_ar' => 'name_ar', 'name_en' => 'name_en', 'form' => 'type', 'registration_no' => 'reg_no', 'tax_no' => 'tax_no', 'formed_on' => 'founded'];

    private const LONGEST = ['name_ar' => 200, 'name_en' => 200, 'place' => 120, 'form' => 60, 'registration_no' => 96, 'tax_no' => 96];

    /** @param array<string, mixed> $in */
    public static function create(User $by, array $in, ?Company $for = null): LegalEntity
    {
        abort_unless(EntityScope::mayCreate($by), 403, 'بدءُ ملفِّ كيانٍ لحامل إذن الكتابة فيه');
        $v = self::checked($by, $in, null);
        self::alike($by, $v, null, (bool) ($in['another'] ?? false));

        return DB::transaction(function () use ($by, $v, $in, $for) {
            self::unique($v, null);
            $e = new LegalEntity($v + ['notes' => self::notes($in), 'created_by' => $by->id]);
            if (hub_has_col('legal_entities', 'meta')) $e->meta = ['identity' => self::print($e)];
            $e->save();
            // لا شركةَ متحقَّقةً تفتحه بعد، فيصله كاتبُه باسمه. وتنتهي منحتُه حين تفتحه شركتُه
            if (! hub_is_owner($by)) LegalEntityGrant::create(['legal_entity_id' => $e->id, 'user_id' => $by->id, 'kind' => 'creator', 'areas' => array_keys(LegalEntityGrant::AREAS), 'purpose' => 'بدأ هذا الملفَّ', 'starts_on' => today()]);
            LawLog::write(self::AUDIT, $e, 'بدء الملفّ');
            if ($for !== null) LinkDesk::propose($by, $e, (string) $for->id, 'بدأ الملفُّ من بيانات هذه الشركة.', false);

            return $e;
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $in
     * @param  ?string  $from  اليومُ الذي تغيّر فيه، أو null لخطأ كتابةٍ يُصحَّح
     */
    public static function update(User $by, LegalEntity $e, array $in, ?string $from, ?string $reason): LegalEntity
    {
        abort_unless(EntityScope::mayWrite($by, $e), 403, 'كتابةُ الملفِّ القانونيّ لحامل إذنها');

        return DB::transaction(function () use ($by, $e, $in, $from, $reason) {
            $e = LegalEntity::whereKey($e->id)->lockForUpdate()->firstOrFail();
            $was = self::said($e);
            $known = self::isKnown($e);
            $v = self::checked($by, $in, $e);
            $e->fill($v + ['notes' => array_key_exists('notes', $in) ? self::notes($in) : $e->notes]);
            $moved = array_keys(array_diff_assoc(array_map('strval', self::said($e)), array_map('strval', $was)));
            if ($moved === []) {
                $e->save();

                return $e;
            }
            self::unique($v, (string) $e->id);
            self::alike($by, $v, $e, (bool) ($in['another'] ?? false) || array_intersect(['name_ar', 'name_en', 'country'], $moved) === []);
            $isDraft = $was['status'] === 'draft';
            self::refuse(! $isDraft && $e->status === 'draft', 'status', 'خرج الملفُّ من المسودة، فلا يعود إليها.');
            if (! $isDraft) $from === null ? self::refuse(mb_strlen(trim((string) $reason)) < 5, 'reason', 'اكتب ما الخطأ الذي تصحّحه.') : self::keep($by, $e, $was, $from);
            // ومن كتب هويّتَه لا يتحقّق وحدَه من أنها هويّةُ الشركة (`Hands::onLink`)
            if (hub_has_col('legal_entities', 'meta')) {
                TwoPeople::stamp($e, 'prepared_by', $by, add: true);
                // وما كان لا يُعرف كاتبُه يبقى كذلك: كُتب بعضُه الآن لا كلُّه
                if ($known) $e->meta = ['identity' => self::print($e)] + (array) $e->meta;
            }
            $e->save();
            LawLog::write(self::AUDIT, $e, ($isDraft ? 'كتابة: ' : ($from === null ? 'تصحيح: ' : "تغيير من {$from}: ")) . implode('، ', array_map(fn ($f) => self::SAYS[$f], $moved)), $isDraft || $from !== null ? [] : ['reason' => hub_fit($reason, 300)]);

            return $e;
        }, 3);
    }

    /** المسودةُ التي لم تُربط بشركةٍ تُحذف بما فيها */
    public static function discard(User $by, LegalEntity $e): void
    {
        abort_unless(EntityScope::mayWrite($by, $e), 403, 'كتابةُ الملفِّ القانونيّ لحامل إذنها');
        DB::transaction(function () use ($e) {
            $e = LegalEntity::whereKey($e->id)->lockForUpdate()->firstOrFail();
            self::refuse(! $e->isDisposable(), 'entity', 'لا يُحذف كيانٌ رُبط بشركةٍ أو خرج من المسودة. غيّر حالَه إلى «منحلّ» إن حُلّ.');
            LawLog::write(self::AUDIT, $e, 'حذفُ مسودةٍ لم تُربط');
            foreach ([LegalEntityCompany::class, LegalEntityGrant::class, LegalEntityFact::class] as $rows) DB::table((new $rows)->getTable())->where('legal_entity_id', $e->id)->delete();
            $e->delete();
        });
    }

    // ── القراءة ──

    /** @return array<string, ?string> */
    public static function said(LegalEntity $e): array
    {
        $out = [];
        foreach (array_keys(self::SAYS) as $f) $out[$f] = in_array($f, ['formed_on', 'dissolved_on'], true) ? $e->$f?->toDateString() : ($e->$f === null ? null : (string) $e->$f);

        return $out;
    }

    /** أيُعرف من كتب هويّتَه كما هي الآن؟ ما كُتب قبل أن يُحفظ كاتبُه، أو أعادته نسخةٌ احتياطيّة، لا يُعرف */
    public static function isKnown(LegalEntity $e): bool
    {
        return $e->created_by !== null && hash_equals((string) ($e->meta['identity'] ?? ''), self::print($e));
    }

    /** بصمةُ ما يُقابَل بهويّة الشركة، ساعةَ كتبه من نعرفه */
    private static function print(LegalEntity $e): string
    {
        return hash('sha256', (string) json_encode(array_values(array_diff_key(self::said($e), array_flip(['kind', 'status', 'currency', 'dissolved_on'])))));
    }

    /** الكيانُ كما كان في يوم. نسخةٌ للقراءة، فلا يُحفظ اسمٌ قديمٌ فوق القائم */
    public static function on(LegalEntity $e, string $day): LegalEntity
    {
        $kept = FactBook::about($e)->where('fact_key', FactKey::WAS)->whereDate('effective_to', '>=', $day)->orderBy('effective_to')->orderBy('id')->get()->get(0);
        if ($kept === null) return $e;
        $then = $e->replicate();
        $then->id = $e->id;

        return $then->forceFill($kept->said() + array_fill_keys(array_keys(self::SAYS), null));
    }

    /** قيمةُ حقلٍ كما تُقرأ */
    public static function say(string $f, ?string $x): string
    {
        return $x === null ? '' : match ($f) {
            'kind' => LegalEntity::KINDS[$x] ?? $x,
            'status' => LegalEntity::STATUSES[$x] ?? $x,
            'country' => Countries::name($x) ?? $x,
            'currency' => CurrencyCode::label($x),
            default => $x,
        };
    }

    /** ما يُبدأ به الملفُّ من صفحة الشركة، ممّا يقرؤه هذا الحساب @return array<string, string> */
    public static function fromCompany(?User $u, Company $c): array
    {
        $out = array_filter(self::ofCompany($c), fn ($x) => $x !== null);

        return array_diff_key($out, array_flip(EntityScope::hidden($u)));
    }

    /**
     * ما اختلف بين الملفّ وصفحة الشركة. يُعرض ولا يُصحَّح: قد يكون أحدُهما قديماً، وقد يكون خطأً.
     *
     * @return array<string, array{0: string, 1: string}> الحقلُ ⇒ في الملفّ، وفي صفحة الشركة
     */
    public static function differences(?User $u, LegalEntity $e, Company $c): array
    {
        $out = [];
        [$here, $there] = [self::said($e), self::ofCompany($c)];
        foreach (array_diff(array_keys($there), EntityScope::hidden($u)) as $f) {
            if ($there[$f] !== null && $here[$f] !== null && self::plain($there[$f]) !== self::plain($here[$f])) $out[$f] = [self::say($f, $here[$f]), self::say($f, $there[$f])];
        }

        return $out;
    }

    /** @return array<string, ?string> */
    private static function ofCompany(Company $c): array
    {
        $out = ['country' => Countries::code((string) $c->getAttribute('country')), 'currency' => CurrencyCode::iso((string) $c->getAttribute('currency'))];
        foreach (self::FROM as $f => $col) {
            $x = $c->getAttribute($col);
            $x = $x instanceof \DateTimeInterface ? $x->format('Y-m-d') : trim(hub_str($x));
            if ($f === 'formed_on') $x = FactShape::isDay(substr($x, 0, 10)) ? substr($x, 0, 10) : '';
            $out[$f] = $x === '' ? null : $x;
        }

        return $out;
    }

    // ── ما يُحكم به ──

    /** @param array<string, mixed> $in @return array<string, ?string> */
    private static function checked(User $by, array $in, ?LegalEntity $e): array
    {
        $wrong = [];
        // ما حُجب عن دوره في صفحة الشركة لا يكتبه هنا ولا يمحوه
        $hidden = EntityScope::hidden($by);
        $v = $e === null ? array_fill_keys(array_keys(self::SAYS), null) : self::said($e);
        foreach (array_keys(self::SAYS) as $f) {
            if (! array_key_exists($f, $in) || in_array($f, $hidden, true)) continue;
            $x = trim(hub_str($in[$f]));
            $v[$f] = $x === '' ? null : (in_array($f, ['registration_no', 'tax_no', 'formed_on', 'dissolved_on'], true) ? Digits::latin($x) : $x);
            if (isset(self::LONGEST[$f]) && mb_strlen($x) > self::LONGEST[$f]) $wrong[$f] = '«' . self::SAYS[$f] . '»: حتى ' . self::LONGEST[$f] . ' حرفاً.';
        }
        $v['kind'] ??= 'registered';
        $v['status'] ??= 'draft';
        if ($v['currency'] !== null) $v['currency'] = preg_match('/^[A-Z]{3}$/D', (string) CurrencyCode::iso($v['currency'])) === 1 ? CurrencyCode::iso($v['currency']) : '';
        $wrong += array_filter([
            'name_ar' => $v['name_ar'] === null && $v['name_en'] === null ? 'اكتب الاسمَ القانونيّ بالعربية أو بالإنجليزية.' : null,
            'country' => isset(Countries::NAMES[(string) $v['country']]) ? null : 'اختر الدولة.',
            'kind' => isset(LegalEntity::KINDS[$v['kind']]) ? null : 'اختر من القائمة.',
            'status' => isset(LegalEntity::STATUSES[$v['status']]) ? null : 'اختر من القائمة.',
            'currency' => $v['currency'] === '' ? 'رمزُ العملة بثلاثة أحرف، مثل KWD.' : null,
            'formed_on' => $v['formed_on'] !== null && (! FactShape::isDay($v['formed_on']) || $v['formed_on'] > today()->toDateString()) ? 'اكتب يوماً صحيحاً مضى.' : null,
            'dissolved_on' => $v['dissolved_on'] !== null && (! FactShape::isDay($v['dissolved_on']) || $v['dissolved_on'] > today()->toDateString()) ? 'اكتب يوماً صحيحاً مضى. وما لم يتمّ حلُّه «تحت التصفية».' : null,
        ]);
        if ($v['kind'] === 'planned') {
            foreach (['registration_no', 'tax_no', 'formed_on', 'dissolved_on'] as $f) if ($v[$f] !== null) $wrong[$f] ??= 'المخطَّطُ له لا رقمَ له ولا تاريخ. إن سُجِّل فغيّر نوعَه إلى «مسجَّل».';
            $v['status'] = 'draft';
        }
        if (($v['status'] === 'dissolved') !== ($v['dissolved_on'] !== null)) $wrong['dissolved_on'] ??= 'تاريخُ الحلّ يُكتب مع الحال «منحلّ»، ولا يُكتب أحدُهما وحدَه.';
        if ($v['formed_on'] !== null && $v['dissolved_on'] !== null && $v['dissolved_on'] < $v['formed_on']) $wrong['dissolved_on'] ??= 'الحلُّ قبل التأسيس.';
        if ($wrong !== []) throw ValidationException::withMessages($wrong);

        return $v;
    }

    /** رقمُ السجل لكيانٍ واحدٍ في الدولة، إلا أن يختلف المكانُ المنظِّم. يُسأل عن الكيانات كلِّها، ولا يُسمّى من يحمله @param array<string, ?string> $v */
    private static function unique(array $v, ?string $except): void
    {
        if ($v['registration_no'] === null) return;
        $same = LegalEntity::where('country', $v['country'])->where('registration_no', $v['registration_no'])->when($except !== null, fn ($q) => $q->whereKeyNot($except))->orderBy('id')->lockForUpdate()->get(['id', 'place']);
        self::refuse($same->contains(fn (LegalEntity $x) => self::plain($x->place) === self::plain($v['place'])), 'registration_no', 'هذا الرقمُ مسجَّلٌ لكيانٍ آخر عندنا في الدولة نفسِها. إن كان هو نفسَه فاطلب من المالك الوصولَ إليه.');
    }

    /** كيانٌ يصله الكاتبُ بالاسم نفسِه في الدولة نفسِها: يُسأل قبل أن يُكتب مرّتين @param array<string, ?string> $v */
    private static function alike(User $by, array $v, ?LegalEntity $e, bool $another): void
    {
        $names = array_filter(array_map(self::plain(...), [$v['name_ar'], $v['name_en']]));
        if ($another || array_intersect(['name_ar', 'name_en'], EntityScope::hidden($by)) !== []) return;
        $same = EntityScope::query($by)->where('country', $v['country'])->when($e !== null, fn ($q) => $q->whereKeyNot($e?->id))->orderBy('id')->get()
            ->first(fn (LegalEntity $x) => array_intersect($names, array_filter(array_map(self::plain(...), [$x->name_ar, $x->name_en]))) !== []);
        self::refuse($same !== null, 'another', 'عندنا كيانٌ بهذا الاسم في الدولة نفسِها: «' . $same?->name() . '». إن كان غيرَه فعلّم «كيانٌ آخر» واحفظ.');
    }

    /** يُحفظ ما كان إلى الليلة التي قبل التغيير. ولا يُكتب تغييرٌ قبل آخر تغييرٍ مسجَّل @param array<string, ?string> $was */
    private static function keep(User $by, LegalEntity $e, array $was, string $from): void
    {
        self::refuse(! FactShape::isDay($from) || $from > today()->toDateString(), 'from', 'اكتب اليومَ الذي تغيّر فيه، ولا يكون قادماً.');
        $began = FactBook::about($e)->where('fact_key', FactKey::WAS)->max('effective_to');
        $began = $began === null ? $was['formed_on'] : today()->parse($began)->addDay()->toDateString();
        self::refuse($began !== null && $from < $began, 'from', $began === $was['formed_on'] ? 'التغييرُ قبل يوم التأسيس.' : 'آخرُ تغييرٍ مسجَّلٍ من ' . $began . '. اكتب هذا اليومَ أو ما بعده.');
        // تغييران من اليوم نفسِه تغييرٌ واحد: ما قبلهما محفوظ
        if ($began === $from) return;
        FactBook::insert($e, FactKey::WAS, array_filter($was, fn ($x) => $x !== null), $began ?? FactBook::before($from), FactBook::before($from), ['provenance' => 'observed', 'created_by' => $by->id]);
    }

    /** كما يُقارن: حروفٌ وأرقامٌ بلا مسافةٍ ولا فاصلة */
    private static function plain(?string $x): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(Digits::latin((string) $x))) ?? '';
    }

    /** @param array<string, mixed> $in */
    private static function notes(array $in): ?string
    {
        return hub_fit(trim(hub_str($in['notes'] ?? null)) ?: null, 5000);
    }

    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
