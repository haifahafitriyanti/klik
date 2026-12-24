<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"  @class(['dark' => ($appearance ?? 'system') == 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script>
            (function() {
                const appearance = '{{ $appearance ?? "system" }}';

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }
            })();
        </script>

        {{-- Inline style to set the HTML background color based on our theme in app.css --}}
        <style>
            html {
                background-color: oklch(1 0 0);
            }

            html.dark {
                background-color: oklch(0.145 0 0);
            }
        </style>

        <link rel="icon" type="image/png" href="/favicon-light.png?v=2" media="(prefers-color-scheme: light)">
        <link rel="icon" type="image/png" href="/favicon-dark.png?v=2" media="(prefers-color-scheme: dark)">
        <link rel="icon" type="image/png" href="/favicon.png?v=2" id="adaptive-favicon">
        <link rel="apple-touch-icon" href="/favicon-light.png?v=2">
        <script>
            (function() {
                const mq = window.matchMedia('(prefers-color-scheme: dark)');
                const updateFavicon = (isDark) => {
                    const link = document.getElementById('adaptive-favicon');
                    if (link) {
                        link.href = isDark ? '/favicon-dark.png?v=2' : '/favicon-light.png?v=2';
                    }
                };
                updateFavicon(mq.matches);
                if (typeof mq.addEventListener === 'function') {
                    mq.addEventListener('change', (e) => updateFavicon(e.matches));
                }
            })();
        </script>

        @fonts
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&family=Poppins:wght@600;700;800&display=swap" rel="stylesheet">

        @vite(['resources/css/app.css', 'resources/js/app.ts', "resources/js/pages/{$page['component']}.vue"])
        <x-inertia::head>
            <title>{{ config('app.name', 'Laravel') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
