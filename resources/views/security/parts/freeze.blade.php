{{-- ثلاثُ فراملَ مستقلّة: كلُّ رافعةٍ تشدّ واحدةً وحدَها، والمشدودةُ تنزل وتحمرّ --}}
<section class="se-brakes" aria-labelledby="se-br">
    <h3 id="se-br">مكابح الطوارئ</h3>
    <div>
        <form method="POST" action="{{ route('security.lockdown') }}" class="{{ $lockdown ? 'on' : '' }}"
              data-confirm="{{ $lockdown ? 'رفع قفل الطوارئ وإعادة الوصول للجميع؟' : 'تفعيل قفل الطوارئ؟ كل الجلسات غير المالكة ستُعلّق فوراً!' }}">
            @csrf
            <button type="submit"><i aria-hidden="true"></i><b>{{ $lockdown ? 'رفع قفل الطوارئ (مفعّل الآن!)' : 'قفل طوارئ' }}</b><small>يُخرج الجميع إلا المالكين</small></button>
        </form>
        @foreach ([['exports', 'تصدير البيانات', $freezeExports], ['tokens', 'سكّ مفاتيح API', $freezeTokens]] as [$fk, $flabel, $fon])
            <form method="POST" action="{{ route('security.freeze', $fk) }}" class="{{ $fon ? 'on' : '' }}"
                  data-confirm="{{ $fon ? 'رفعُ تجميد ' . $flabel . '؟ سيُعاد تفعيلُه — قد يُطلب تأكيدُ الهوية.' : 'تجميدُ ' . $flabel . ' فوراً؟' }}">
                @csrf
                <button type="submit"><i aria-hidden="true"></i><b>{{ $fon ? 'رفع تجميد ' . $flabel . ' (مجمَّد الآن!)' : 'تجميد ' . $flabel }}</b><small>{{ $fon ? 'يُصَدّ بالرمز ٤٢٣ حتى يُرفع من هنا' : 'يعمل الآن' }}</small></button>
            </form>
        @endforeach
    </div>
    <p>الشدُّ فوريّ، والرفعُ يتطلّب تأكيدَ الهوية، وكلاهما في التدقيق.</p>
</section>
