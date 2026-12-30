{{-- سطرٌ ممّا تغيّر في حساب. المتغيّرات: $one --}}
<li><time>{{ \App\Support\Connect\Shown\Clock::at($one['at']) }}</time><span>{{ $one['said'] }}@if ($one['why'])<small>{{ $one['why'] }}</small>@endif</span><small>{{ $one['by'] ?? 'تلقائياً' }}</small></li>
