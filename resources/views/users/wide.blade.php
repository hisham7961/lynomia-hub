@extends('layouts.app')
@section('title', 'من يرى كل الشركات')
@section('content')
@include('partials.pagehead', ['icon' => '🏢', 'title' => 'من يرى كل الشركات', 'crumb' => 'المستخدمون', 'crumbUrl' => route('users.index'), 'back' => route('users.index'), 'backLabel' => 'المستخدمون',
    'sub' => 'كلُّ حسابٍ نشط ليس مالكاً ولا يحصره شيء. أكّده إن كان مقصوداً، أو احصره في شركاته.'])
<ul class="us-dir">
    @forelse ($people as $u)
        <li class="us-pass {{ $u->company_reach_ok_at ? 'in' : '' }}">
            <span class="us-av" aria-hidden="true">{{ mb_substr($u->name, 0, 1) }}</span>
            <div class="us-who"><b>{{ $u->name }}</b><span>{{ $u->role?->name ?? 'بلا دور' }}</span></div>
            <p class="us-wide">
                @if ($u->company_reach_at)
                    كُتبت يوم {{ $u->company_reach_at->format('Y-m-d') }}، وكتبها {{ $u->company_reach_by === null ? 'النظام' : ($names[$u->company_reach_by] ?? 'حساب محذوف') }}.
                @else
                    منذ {{ $u->created_at?->format('Y-m-d') ?? 'فُتح الحساب' }}: لم تُكتب له شركةٌ فرأى الكلّ، ولم يُسجَّل من قرّر ذلك.
                @endif
                @if ($u->company_reach_ok_at)<br><b>أكّده {{ $names[$u->company_reach_ok_by] ?? 'حساب محذوف' }} يوم {{ $u->company_reach_ok_at->format('Y-m-d') }}</b>@endif
            </p>
            <div class="us-wide">
                @unless ($u->company_reach_ok_at)
                    <form class="inline" method="POST" action="{{ route('users.wide.confirm', $u) }}">@csrf<button class="btn sm">نعم، يرى الكل</button></form>
                @endunless
                <a class="btn sm ghost" href="{{ route('users.edit', $u) }}">احصره في شركات</a>
            </div>
        </li>
    @empty
        <li class="us-empty"><p>لا أحد. كلُّ حسابٍ غير المالك محصورٌ في شركاتٍ بعينها.</p></li>
    @endforelse
</ul>
@endsection
