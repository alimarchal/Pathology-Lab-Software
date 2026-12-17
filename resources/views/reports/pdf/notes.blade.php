@use('App\Services\Reports\Pdf\Text')
@foreach (($s['notes'] ?? []) as $n)
    @if (! empty($n['table']))
        <div class="note">@if (! empty($n['label']))<span class="nl">{!! Text::e($n['label']) !!} :</span>@endif @if (! empty($n['body'])) {!! Text::nl2br($n['body']) !!}@endif</div>
        <table class="notes-tbl">
            @if (! empty($n['table']['head']))<thead><tr>@foreach ($n['table']['head'] as $h)<th>{!! Text::e($h) !!}</th>@endforeach</tr></thead>@endif
            <tbody>@foreach ($n['table']['rows'] as $row)<tr>@foreach ($row as $cell)<td>{!! Text::e($cell) !!}</td>@endforeach</tr>@endforeach</tbody>
        </table>
    @else
        <div class="note">@if (! empty($n['label']))<span class="nl">{!! Text::e($n['label']) !!} :</span> @endif{!! Text::nl2br($n['body']) !!}</div>
    @endif
@endforeach
