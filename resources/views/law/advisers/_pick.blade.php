{{-- أوراقُ الموضوع يُختار منها: ما يقرؤه المسلِّمُ وحدَه. واسمُ الورقة عنده يُكتب هنا، فاسمُ الملف قد يقول أكثر ممّا يلزم --}}
@php $was = (array) old('papers', []); @endphp
@forelse ($papers as $id => $p)@php $o = (array) ($was[$id] ?? []); @endphp<div class="av-p" role="group" aria-label="{{ $p['name'] }}">
    <label class="chk"><input type="checkbox" name="papers[{{ $id }}][give]" value="1" @checked(! empty($o['give']))> <bdi>{{ $p['name'] }}</bdi>@if ($p['is_privileged']) <span class="bdg wn">سريةٌ مهنياً</span>@endif</label>
    <div class="av-in"><label>اسمُها عنده<input class="inp" name="papers[{{ $id }}][label]" maxlength="200" value="{{ hub_str($o['label'] ?? null) }}" placeholder="كاسم الملف"></label>
        @if ($p['is_privileged'])<label>لماذا تُسلَّم إليه؟<input class="inp" name="papers[{{ $id }}][reason]" maxlength="300" value="{{ hub_str($o['reason'] ?? null) }}"></label>@endif
        <label class="chk"><input type="checkbox" name="papers[{{ $id }}][download]" value="1" @checked(! empty($o['download']))> يُنزّلها أيضاً</label>@if ($p['needs_download'])<small>لا تُعرض في الصفحة، فلا تُسلَّم إلا بالتنزيل.</small>@endif</div></div>
@empty<p class="wq-nil">لا ورقةَ على هذا الموضوع تملك تسليمَها. أرفِق الورقةَ عليه أولاً.</p>@endforelse
@if ($papers)<p class="wq-nil">لا تظهر هنا ورقةٌ لا يسلّمها حسابُك.</p>@endif
