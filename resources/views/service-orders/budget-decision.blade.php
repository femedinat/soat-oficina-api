<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }} · {{ config('app.name') }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #f4f5f7; color: #1f2933; font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        main { width: min(92vw, 440px); background: #fff; border-radius: 12px; padding: 32px; box-shadow: 0 2px 12px rgba(0, 0, 0, .08); }
        h1 { margin: 0 0 12px; font-size: 1.35rem; }
        p { margin: 0 0 24px; color: #52606d; word-break: break-word; }
        button { width: 100%; border: 0; border-radius: 8px; padding: 12px 16px; font-size: 1rem; font-weight: 600; color: #fff; background: #1f7a4d; cursor: pointer; }
        button.danger { background: #b42318; }
        small { display: block; margin-top: 16px; color: #7b8794; }
    </style>
</head>
<body>
<main>
    <h1>{{ $title }}</h1>
    <p>{{ $message }}</p>
    @if ($form !== null)
        <form method="POST" action="{{ $form['action'] }}">
            <button type="submit" @class(['danger' => $form['danger']])>{{ $form['label'] }}</button>
        </form>
        <small>{{ config('app.name') }}: a decisão só é registrada ao clicar no botão.</small>
    @endif
</main>
</body>
</html>
