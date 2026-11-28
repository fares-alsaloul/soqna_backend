{{--
    Product landing page and link preview (P12b, D-10, D-11, D-39).
    Every value is escaped with {{ }}. Only public content: image, name, unified price, short description, store name.
    Look and wording follow the TEMPORARY P04 proposal (D-44).
--}}
<!DOCTYPE html>
<html lang="{{ $page['locale'] }}" dir="{{ $page['dir'] }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $page['title'] }} | {{ $page['site_name'] }}</title>
    <meta name="description" content="{{ $page['description'] }}">

    <meta property="og:site_name" content="{{ $page['site_name'] }}">
    <meta property="og:type" content="{{ $page['available'] ? 'product' : 'website' }}">
    <meta property="og:title" content="{{ $page['title'] }}">
    <meta property="og:description" content="{{ $page['description'] }}">
    <meta property="og:url" content="{{ $page['url'] }}">
    <meta property="og:locale" content="{{ $page['og_locale'] }}">
    @if ($page['image'])
        <meta property="og:image" content="{{ $page['image']['url'] }}">
        <meta property="og:image:secure_url" content="{{ $page['image']['url'] }}">
        <meta property="og:image:type" content="{{ $page['image']['type'] }}">
        <meta property="og:image:width" content="{{ $page['image']['width'] }}">
        <meta property="og:image:height" content="{{ $page['image']['height'] }}">
        <meta property="og:image:alt" content="{{ $page['image']['alt'] }}">
    @endif
    @if ($page['available'] && $page['price'])
        <meta property="product:price:amount" content="{{ $page['price']['amount'] }}">
        <meta property="product:price:currency" content="{{ $page['price']['currency'] }}">
    @endif

    <meta name="twitter:card" content="{{ $page['image'] ? 'summary_large_image' : 'summary' }}">
    <meta name="twitter:title" content="{{ $page['title'] }}">
    <meta name="twitter:description" content="{{ $page['description'] }}">
    @if ($page['image'])
        <meta name="twitter:image" content="{{ $page['image']['url'] }}">
        <meta name="twitter:image:alt" content="{{ $page['image']['alt'] }}">
    @endif
    <link rel="canonical" href="{{ $page['url'] }}">

    <style>
        :root {
            --bg: #FBF8F3; --surface: #FFFFFF; --surface-alt: #F3EEE6; --border: #DED6CA;
            --text: #1F1B16; --muted: #5E564C; --primary: #0E5E58; --on-primary: #FFFFFF;
            --primary-soft: #E1F0EE; --accent: #9A5C12; --accent-soft: #FBEEDB;
            --radius: 16px;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0; background: var(--bg); color: var(--text);
            font-family: "IBM Plex Sans Arabic", "Segoe UI", Tahoma, system-ui, -apple-system, sans-serif;
            line-height: 1.6;
        }
        main { max-width: 560px; margin: 0 auto; padding: 16px; }
        header { display: flex; align-items: center; gap: 8px; padding: 8px 0 16px; font-weight: 700; color: var(--primary); }
        .card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); overflow: hidden; }
        .media { aspect-ratio: 1200 / 630; background: var(--surface-alt); display: block; width: 100%; height: auto; object-fit: cover; }
        .body { padding: 16px; }
        h1 { font-size: 1.35rem; margin: 0 0 8px; }
        .price { font-size: 1.25rem; font-weight: 700; color: var(--primary); margin: 0 0 12px; }
        .price s { font-size: 1rem; font-weight: 400; color: #6b7280; margin-inline-start: 8px; }
        .price .off { display: inline-block; font-size: .8rem; font-weight: 700; color: #fff; background: #b42318; border-radius: 999px; padding: 2px 8px; margin-inline-start: 8px; }
        .summary { color: var(--muted); margin: 0 0 16px; overflow-wrap: anywhere; }
        .actions { display: grid; gap: 8px; }
        .btn {
            display: block; text-align: center; text-decoration: none; padding: 12px 16px; border-radius: 12px;
            font-weight: 700; border: 1px solid var(--border); color: var(--text); background: var(--surface);
            min-height: 48px;
        }
        .btn-primary { background: var(--primary); color: var(--on-primary); border-color: var(--primary); }
        .code { margin-top: 16px; padding: 16px; border-radius: 12px; background: var(--accent-soft); }
        .code-title { font-weight: 700; margin: 0 0 4px; }
        .code-row { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .code-value { font-size: 1.4rem; font-weight: 700; letter-spacing: 2px; direction: ltr; unicode-bidi: isolate; color: var(--accent); }
        .code-help { color: var(--muted); font-size: .9rem; margin: 8px 0 0; }
        .note { color: var(--muted); font-size: .85rem; text-align: center; margin: 16px 0 0; }
        button.btn { cursor: pointer; font: inherit; }
        .sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
        :focus-visible { outline: 3px solid var(--accent); outline-offset: 2px; }
    </style>
</head>
<body>
<main>
    <header>{{ $page['site_name'] }}</header>

    <article class="card">
        @if ($page['image'])
            <img class="media" src="{{ $page['image']['url'] }}" alt="{{ $page['image']['alt'] }}" width="1200" height="630">
        @endif
        <div class="body">
            <h1>{{ $page['title'] }}</h1>
            @if ($page['available'])
                @if ($page['price_label'] !== '')
                    <p class="price"><span class="sr">{{ __('link_preview.price') }}: </span>{{ $page['price_label'] }}@if (($page['compare_at_label'] ?? '') !== '')<s><span class="sr">{{ __('link_preview.was') }}: </span>{{ $page['compare_at_label'] }}</s><span class="off">-{{ $page['discount_percent'] }}%</span>@endif</p>
                @endif
                @if (($page['summary'] ?? '') !== '')
                    <p class="summary">{{ $page['summary'] }}</p>
                @endif
            @else
                <p class="summary">{{ $page['description'] }}</p>
            @endif

            <div class="actions">
                <a class="btn btn-primary" href="{{ $page['url'] }}">{{ __('link_preview.open_in_app') }}</a>
                @if ($page['stores']['play'])
                    <a class="btn" id="store-play" href="{{ $page['stores']['play'] }}" rel="noopener">{{ __('link_preview.get_on_play') }}</a>
                @endif
                @if ($page['stores']['app_store'])
                    <a class="btn" id="store-ios" href="{{ $page['stores']['app_store'] }}" rel="noopener">{{ __('link_preview.get_on_app_store') }}</a>
                @endif
            </div>

            @if ($page['short_code'])
                <section class="code" aria-labelledby="code-title">
                    <p class="code-title" id="code-title">{{ __('link_preview.code_title') }}</p>
                    <div class="code-row">
                        <span class="code-value" id="code-value">{{ $page['short_code'] }}</span>
                        <button type="button" class="btn" id="copy-code" data-copied="{{ __('link_preview.copied') }}">{{ __('link_preview.copy_code') }}</button>
                    </div>
                    <p class="code-help">{{ __('link_preview.code_help') }}</p>
                </section>
            @endif
        </div>
    </article>

    <p class="note">{{ __('link_preview.no_web_purchase') }}</p>
</main>
@if ($page['short_code'])
    <script>
        (function () {
            var button = document.getElementById('copy-code');
            var code = document.getElementById('code-value').textContent.trim();
            button.addEventListener('click', function () {
                var done = function () { button.textContent = button.getAttribute('data-copied'); };
                if (navigator.clipboard) { navigator.clipboard.writeText(code).then(done); }
                else { var r = document.createRange(); r.selectNode(document.getElementById('code-value')); getSelection().removeAllRanges(); getSelection().addRange(r); document.execCommand('copy'); done(); }
            });
        })();
    </script>
@endif
</body>
</html>
