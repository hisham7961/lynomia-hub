{{-- رسمُ جهازٍ من وصفه: هاتفٌ أو حاسوب، وشاشتُه حالتُه — $ua النصّ، $st: live|idle|off|ok|wait --}}
<span class="se-dev {{ $st ?? 'idle' }} {{ preg_match('/iPhone|Android|Mobile|iPad|iOS/i', (string) ($ua ?? '')) ? 'ph' : '' }}" aria-hidden="true"><i></i></span>
