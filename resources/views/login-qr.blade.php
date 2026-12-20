<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Scan this code from the app</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
            background: #f4f5f7; color: #1f2933; font-family: -apple-system, "Segoe UI", Roboto, Arial, sans-serif; }
        main { max-width: 360px; margin: 24px; padding: 32px 24px; background: #fff; border-radius: 12px; text-align: center; }
        h1 { margin: 0 0 8px; font-size: 20px; }
        p { margin: 0; line-height: 1.6; color: #52606d; }
        [dir=rtl] { margin-top: 24px; padding-top: 24px; border-top: 1px solid #e4e7eb; }
        a { display: block; margin-top: 12px; padding: 12px; border-radius: 8px; background: #1f2933; color: #fff; text-decoration: none; }
        nav { margin-top: 24px; }
    </style>
</head>
<body>
<main>
    <section>
        <h1>Scan this code from the app</h1>
        <p>This code signs a device in to a branch. Open the app on that device and scan the code from its login screen.</p>
    </section>
    <section dir="rtl" lang="ar">
        <h1>امسح هذا الرمز من التطبيق</h1>
        <p>يُستخدم هذا الرمز لتسجيل دخول جهاز إلى الفرع. افتح التطبيق على الجهاز وامسح الرمز من شاشة تسجيل الدخول.</p>
    </section>
    @if(config('login_qr.ios_store_url') || config('login_qr.android_store_url'))
        <nav>
            @if(config('login_qr.ios_store_url'))
                <a href="{{ config('login_qr.ios_store_url') }}">App Store</a>
            @endif
            @if(config('login_qr.android_store_url'))
                <a href="{{ config('login_qr.android_store_url') }}">Google Play</a>
            @endif
        </nav>
    @endif
</main>
</body>
</html>
