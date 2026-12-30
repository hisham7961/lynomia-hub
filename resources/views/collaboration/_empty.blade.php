{{-- الحالةُ الفارغة (§22) — لا خيطَ مختار: ترحيبٌ يشرح المنتَجَ ويقود للفعل، لا فراغٌ صامت.
     كلُّ فعلٍ يفتح مساراً حقيقيّاً داخلَ المركز (لا وهمَ ميزةٍ) — فيفهم المبتدئُ الإمكاناتِ فوراً. --}}
<div class="cx-start">
    <h2>ابدأ من هنا</h2>
    <p class="tk-hint">مركزُ التواصلِ الموحّد: اختر محادثةً من القائمة لتقرأها هنا، أو ابدأ واحدة.</p>
    <div class="cx-emact">
        <a class="big h-aqua" href="{{ route('collab.center', ['new' => 'dm']) }}"><i aria-hidden="true">✉️</i><b>ابدأ رسالة</b><span>لزميلٍ واحد</span></a>
        <a class="big h-orchid" href="{{ route('collab.center', ['new' => 'group']) }}"><i aria-hidden="true">👥</i><b>أنشئ مجموعة</b><span>لعددٍ تختاره</span></a>
        <a class="big h-azure" href="{{ route('collab.center', ['new' => 'channel']) }}"><i aria-hidden="true">#</i><b>أنشئ قناة</b><span>لموضوعٍ يدوم</span></a>
    </div>
    <nav class="cx-also" aria-label="وجهاتٌ أخرى">
        <a href="{{ route('conversations.directory') }}">🧭 اكتشف القنوات</a>
        <a href="{{ route('collab.attention') }}">🔔 عرض الإشارات</a>
        <a href="{{ route('saved.index') }}">🔖 عرض المحفوظات</a>
        <a href="{{ route('search.messages') }}">🔎 بحثُ الرسائل</a>
    </nav>
</div>
