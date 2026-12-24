@use('App\Services\Reports\Pdf\Text')
@foreach (($s['notes'] ?? []) as $n)
    @if (! empty($n['table']))
        <!--keep:block-->
        <div class="note">@if (! empty($n['label']))<span class="nl">{!! Text::e($n['label']) !!} :</span>@endif @if (! empty($n['body'])) {!! Text::nl2br($n['body']) !!}@endif</div>
        <table class="notes-tbl">
            @if (! empty($n['table']['head']))<thead><tr>@foreach ($n['table']['head'] as $h)<th>{!! Text::e($h) !!}</th>@endforeach</tr></thead>@endif
            <tbody>@foreach ($n['table']['rows'] as $row)<tr>@foreach ($row as $cell)<td>{!! Text::e($cell) !!}</td>@endforeach</tr>@endforeach</tbody>
        </table>
    @elseif (Text::mostlyUrdu($n['body']) && preg_match('/[A-Za-z0-9()]/', (string) $n['body']))
        {{-- Urdu with English words in it: the line is ordered from the right, otherwise the English part jumps to the wrong end --}}
        <table class="note" style="width:100%"><tr>@if (! empty($n['label']))<td class="nl" style="width:{{ min(45, 4 + 1.9 * mb_strlen((string) $n['label'])) }}mm; font-size:8.5pt; padding-top:1.6mm">{!! Text::e($n['label']) !!} :</td>@endif<td dir="rtl" style="text-align:right; font-size:8.5pt; padding-top:1.6mm">{!! Text::rtlLines($n['body']) !!}</td></tr></table>
    @else
        <div class="note">@if (! empty($n['label']))<span class="nl">{!! Text::e($n['label']) !!} :</span> @endif{!! Text::nl2br($n['body']) !!}</div>
    @endif
@endforeach
