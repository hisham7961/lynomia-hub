{{-- من أين الرقم: التعريفُ والمصدرُ وحداثتُه. --}}
<section class="sl-src" aria-labelledby="dfr-src"><h3 id="dfr-src">من أين هذه الأرقام</h3>
    <dl>@foreach ($of as $s)<div><dt>{{ $s['label'] }}</dt><dd>{{ $s['definition'] }}</dd></div>@endforeach
        <div><dt>المصدر</dt><dd>القيودُ المرحّلة كما استُوردت من أودو للقراءة. لا يدخل فيها قيدٌ مسجَّلٌ في Hub ولا مستندٌ من مستنداته.</dd></div>
        <div><dt>اكتمل الاستيراد حتى</dt><dd>@if ($of[0]['complete_through'])<time datetime="{{ $of[0]['complete_through'] }}"><bdi dir="ltr">{{ \Carbon\CarbonImmutable::parse($of[0]['complete_through'])->format('Y-m-d H:i') }}</bdi></time>@else لم يكتمل بعد @endif</dd></div></dl>
</section>
