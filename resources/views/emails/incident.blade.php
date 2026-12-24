<!doctype html>
<html lang="en"><body style="background:#f4f4f5;color:#18181b;font:15px/1.6 Arial,sans-serif;padding:20px">
<div style="max-width:560px;margin:auto;border:1px solid #e4e4e7;border-radius:16px;background:white;overflow:hidden">
<div style="background:#18181b;color:white;padding:18px 24px"><strong>LaraOwl</strong> &nbsp; / &nbsp; {{ $project }}</div>
<div style="padding:24px;overflow-wrap:anywhere">
<h1 style="font-size:21px;line-height:1.35;margin:0">{{ $heading }}</h1>
<p style="white-space:pre-line">{{ $summary }}</p>
@if(count($metrics))
<table width="100%" style="font-size:14px;border-collapse:collapse">
@foreach($metrics as $label => $value)
<tr><th scope="row" align="left" style="padding:8px;border-top:1px solid #eee">{{ $label }}</th><td align="right" style="padding:8px;border-top:1px solid #eee">{{ $value }}</td></tr>
@endforeach
</table>
@endif
<p><a href="{{ $details }}" style="display:inline-block;background:#18181b;color:white;padding:10px 18px;border-radius:9px;text-decoration:none">Open in LaraOwl →</a></p>
</div></div></body></html>
