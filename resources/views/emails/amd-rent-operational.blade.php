<!doctype html>
<html lang="it">
<head><meta charset="utf-8"><title>{{ $heading }}</title></head>
<body style="margin:0;padding:24px;background:#f1f5f9;font-family:Arial,sans-serif;color:#142d46;">
    <div style="max-width:560px;margin:0 auto;padding:24px;background:#fff;border:1px solid #d5e0ea;border-radius:8px;">
        <p style="font-size:15px;font-weight:bold;color:#185790;margin:0 0 16px;">AMD Rent</p>
        <h1 style="font-size:25px;line-height:1.2;margin:0 0 16px;">{{ $heading }}</h1>
        <p style="line-height:1.55;">{{ $copy }}</p>
        <dl style="margin:20px 0;padding:14px;background:#f1f5f9;">
            @foreach($details as $label => $value)
                <dt style="font-size:13px;font-weight:bold;">{{ $label }}</dt>
                <dd style="margin:3px 0 10px;">{{ $value }}</dd>
            @endforeach
        </dl>
        @if($url)
            <p style="margin:22px 0 4px;"><a href="{{ $url }}" style="display:inline-block;background:#185790;padding:12px 18px;border-radius:5px;color:#fff;text-decoration:none;font-weight:bold;">{{ $action }}</a></p>
        @endif
    </div>
</body>
</html>
