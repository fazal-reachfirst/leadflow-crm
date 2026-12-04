{{--
    Shown when a tab was left open on another workspace (milestone-3-plan §6.4).
    Livewire displays this response in its overlay; nothing was saved.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Workspace changed') }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #F1F5F9; color: #0f172a; font-family: ui-sans-serif, system-ui, sans-serif; }
        .card { max-width: 26rem; margin: 1rem; padding: 1.5rem; background: #fff; border: 1px solid #e2e8f0; border-radius: 0.75rem; text-align: center; }
        h1 { font-size: 1.125rem; margin: 0 0 0.5rem; }
        p { color: #475569; margin: 0 0 1.25rem; line-height: 1.5; }
        button { background: #2563EB; color: #fff; border: 0; border-radius: 0.5rem; padding: 0.6rem 1.1rem; font-weight: 600; cursor: pointer; }
    </style>
</head>
<body>
    <div class="card" data-test="stale-workspace">
        <h1>{{ __('You switched workspace in another tab') }}</h1>
        <p>{{ __('This page still belongs to your previous workspace, so nothing was saved. Reload it to continue in the workspace you are using now.') }}</p>
        <button type="button" onclick="window.top.location.reload()">{{ __('Reload this page') }}</button>
    </div>
</body>
</html>
