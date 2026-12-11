<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Return to Urban</title>
    <style>
        body{font-family:Arial,sans-serif;background:#f7f7f9;color:#171923;margin:0;min-height:100vh;display:grid;place-items:center}
        main{background:#fff;max-width:520px;margin:24px;padding:28px;border-radius:16px;box-shadow:0 8px 28px #18233a18}
        p{line-height:1.55;color:#555}
        code{overflow-wrap:anywhere}
    </style>
</head>
<body>
<main>
    <h1>Payment page closed</h1>
    <p>Return to the Urban app and check your payment status. The app will verify the result directly with Meezan Bank before updating your order or balance.</p>
    @if($merchantOrderNumber)
        <p>Payment reference: <code>{{ $merchantOrderNumber }}</code></p>
    @endif
</main>
</body>
</html>
