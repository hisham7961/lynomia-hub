@extends('layouts.app')
@section('title', $name)
@section('content')
@php
    use App\Models\LegalEntity;
    use App\Support\Law\{Countries, EntityScope};
    $hid = EntityScope::hidden(auth()->user());
    $say = array_filter([$e->kind === 'planned' ? LegalEntity::KINDS['planned'] : LegalEntity::STATUSES[$e->status], in_array('form', $hid, true) ? null : $e->form, in_array('country', $hid, true) ? null : Countries::name($e->country), $e->place]);
@endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🏛️</span><div><h2>{{ $name }}</h2><p>{{ implode('، ', $say) }}</p></div><div class="spacer"></div>@if ($mayWrite)<a class="btn" href="{{ route('law.edit', $e->id) }}">عدّله</a>@endif</div>
<nav class="tabs" aria-label="أقسام ملف الكيان">@foreach ($tabs as $k => $x)<a class="tab {{ $k === $tab ? 'on' : '' }}" @if ($k === $tab) aria-current="page" @endif href="{{ route('law.entity', [$e->id] + ($k === 'file' ? [] : ['tab' => $k])) }}">{{ $x }}</a>@endforeach @if ($rules)<a class="tab" href="{{ route('law.rules.entity', $e->id) }}">القواعد</a>@endif</nav>
@include('law._' . $tab)
@if ($tab === 'file')@include('law.advisers._on', ['a' => \App\Support\Law\Advisers\AdviserPage::on(auth()->user(), 'entity', (string) $e->id)])@endif
@endsection
