<!doctype html>
<html lang="en"><body>
@if ($image->drawn())
<img src="{{ $message->embedData($image->png, 'chart.png', 'image/png') }}"
     width="{{ $image->width }}" height="{{ $image->height }}" alt="{{ $image->alt }}">
@endif
<table><tr><th>Period</th><th>Harvest</th><th>Target</th></tr>
@foreach ($rows as $row)
<tr>@foreach ($row as $value)<td>{{ $value === null ? 'Missing' : $value }}</td>@endforeach</tr>
@endforeach
</table>
</body></html>
