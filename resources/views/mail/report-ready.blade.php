<p>Dear patient,</p>
<p>Your laboratory report <strong>{{ $p->reportNo }}</strong> from {{ $p->labName }} is ready.</p>
@if ($p->mode === 'attachment')
<p>The report is attached to this e-mail as a PDF. Treat it as confidential.</p>
@endif
<p>You can also open or verify it securely here:<br><a href="{{ $p->link }}">{{ $p->link }}</a></p>
<p>{{ $p->pinHint }}</p>
<p>If you did not expect this message, please ignore it.</p>
<p>{{ $p->labName }}</p>
