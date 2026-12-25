<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $heading }}</title>
</head>
<body style="margin:0;padding:0;background:#f4f4f5;color:#18181b;font:15px/1.6 Arial,sans-serif">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;table-layout:fixed;background:#f4f4f5">
    <tr><td align="center" style="padding:28px 12px">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;max-width:560px;table-layout:fixed;border:1px solid #e4e4e7;border-spacing:0;border-radius:16px;background:#ffffff">
            <tr>
                <td align="left" bgcolor="#18181b" style="padding:18px 24px;border-radius:15px 15px 0 0;color:#ffffff;font:15px/1.5 Arial,sans-serif;overflow-wrap:anywhere;word-break:break-word">
                    <strong>LaraOwl</strong>@if(filled($section ?? null)) &nbsp; / &nbsp; {{ $section }}@endif
                </td>
            </tr>
            <tr>
                <td align="left" style="padding:24px;color:#18181b;font:15px/1.6 Arial,sans-serif;overflow-wrap:anywhere;word-break:break-word">
                    <h1 style="margin:0;color:#18181b;font:bold 21px/1.35 Arial,sans-serif">{{ $heading }}</h1>
                    @foreach($introLines as $line)
                        <p style="margin:14px 0 0;color:#27272a;font:15px/1.6 Arial,sans-serif;white-space:pre-line">{{ $line }}</p>
                    @endforeach
                    @if(!empty($metrics))
                        <table width="100%" cellpadding="0" cellspacing="0" style="width:100%;table-layout:fixed;border-collapse:collapse;margin-top:18px;color:#18181b;font:14px/1.5 Arial,sans-serif">
                            @foreach($metrics as $label => $value)
                                <tr>
                                    <th scope="row" align="left" style="width:40%;padding:8px;border-top:1px solid #eee">{{ $label }}</th>
                                    <td align="right" style="padding:8px;border-top:1px solid #eee">{{ $value }}</td>
                                </tr>
                            @endforeach
                        </table>
                    @endif
                    @if(!empty($stackTrace))
                        <pre style="margin:16px 0 0;padding:14px;background:#f4f4f5;border-radius:9px;white-space:pre-wrap;word-break:break-all;font:12px/1.6 monospace">{{ $stackTrace }}</pre>
                    @endif
                    @isset($actionText, $actionUrl)
                        <table role="presentation" cellpadding="0" cellspacing="0" style="max-width:100%;margin-top:22px">
                            <tr><td bgcolor="#18181b" style="border-radius:9px;text-align:center">
                                <a href="{{ $actionUrl }}" style="display:block;padding:11px 18px;color:#ffffff;font:bold 14px/1.5 Arial,sans-serif;text-decoration:none">{{ $actionText }}</a>
                            </td></tr>
                        </table>
                    @endisset
                    @foreach($outroLines ?? [] as $line)
                        <p style="margin:16px 0 0;color:#52525b;font:14px/1.6 Arial,sans-serif">{{ $line }}</p>
                    @endforeach
                    @if(!empty($salutation))
                        <p style="margin:16px 0 0;color:#52525b;font:14px/1.6 Arial,sans-serif">{{ $salutation }}</p>
                    @endif
                    @if(!empty($displayableActionUrl))
                        <p style="padding-top:16px;margin:20px 0 0;border-top:1px solid #e4e4e7;color:#71717a;font:12px/1.6 Arial,sans-serif">
                            {{ __('If the button doesn’t work, copy this link into your browser.') }}<br>
                            <a href="{{ $actionUrl }}" style="color:#52525b;text-decoration:underline;word-break:break-all">{{ $displayableActionUrl }}</a>
                        </p>
                    @endif
                </td>
            </tr>
        </table>
        <p style="margin:22px 0 0;color:#71717a;text-align:center;font:13px/1.6 Arial,sans-serif">@include('emails.copyright')</p>
    </td></tr>
</table>
</body>
</html>
