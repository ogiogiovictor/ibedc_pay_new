@php
    $authLabels = [
        'app'  => ['App headers', 'auth-app'],
        'user' => ['User token', 'auth-user'],
        'none' => ['Public', 'auth-none'],
    ];
    $total = collect($sections)->sum(fn ($s) => count($s['endpoints']));

    $curl = function (array $e) use ($baseUrl) {
        $url = $baseUrl . $e['path'];
        $lines = ["curl -X {$e['method']} '{$url}'"];
        if (in_array($e['auth'], ['app', 'user'])) {
            $lines[] = "  -H 'appsecret: <APP_SECRET>'";
            $lines[] = "  -H 'apptoken: <APP_TOKEN>'";
        }
        if ($e['auth'] === 'user') {
            $lines[] = "  -H 'Authorization: Bearer <USER_TOKEN>'";
        }
        $lines[] = "  -H 'Accept: application/json'";
        $body = array_filter($e['body'] ?? [], fn ($p) => $p[0] !== '…');
        if ($body) {
            if (!empty($e['multipart'])) {
                foreach ($body as $p) {
                    $name = str_replace('.*.', '[0][', $p[0]);
                    $name = str_contains($p[0], '.*.') ? $name . ']' : $name;
                    if ($p[1] === 'array') continue;
                    $lines[] = $p[1] === 'file'
                        ? "  -F '{$name}=@/path/to/file.jpg'"
                        : "  -F '{$name}=...'";
                }
            } else {
                $json = [];
                foreach ($body as $p) {
                    if ($p[1] === 'array' || str_contains($p[0], '.*.')) continue;
                    $json[$p[0]] = match (true) {
                        str_contains($p[1], 'integer') => 0,
                        $p[1] === 'boolean' => true,
                        default => '...',
                    };
                }
                $nested = array_filter($body, fn ($p) => str_contains($p[0], '.*.'));
                if ($nested) {
                    $root = explode('.', array_values($nested)[0][0])[0];
                    $item = [];
                    foreach ($nested as $p) {
                        $item[substr($p[0], strlen($root) + 3)] = $p[1] === 'integer' ? 0 : '...';
                    }
                    $json[$root] = [$item];
                }
                $lines[] = "  -H 'Content-Type: application/json'";
                $lines[] = "  -d '" . json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "'";
            }
        }
        return implode(" \\\n", $lines);
    };
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>IBEDC Pay API documentation</title>
    <link rel="shortcut icon" href="{{ asset('template/images/favicon.png') }}">
    <style>
        :root {
            --bg: #f6f7f9; --panel: #fff; --ink: #1b1f24; --muted: #5b6470; --line: #e3e6ea;
            --accent: #0b5cad; --code-bg: #0f1720; --code-ink: #e6edf3;
            --get: #0a7d4f; --post: #0b5cad; --put: #9a6700; --delete: #b42318;
        }
        * { box-sizing: border-box; }
        html { scroll-behavior: smooth; scroll-padding-top: 16px; }
        body { margin: 0; font: 15px/1.55 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--ink); background: var(--bg); }
        code, pre, .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 13px; }
        a { color: var(--accent); }

        .layout { display: grid; grid-template-columns: 280px minmax(0, 1fr); min-height: 100vh; }
        aside { position: sticky; top: 0; height: 100vh; overflow-y: auto; background: var(--panel); border-right: 1px solid var(--line); padding: 20px 16px; }
        aside h1 { font-size: 16px; margin: 0 0 2px; }
        aside .sub { color: var(--muted); font-size: 13px; margin-bottom: 14px; }
        #search { width: 100%; padding: 8px 10px; border: 1px solid var(--line); border-radius: 6px; font: inherit; margin-bottom: 14px; }
        aside nav a { display: block; padding: 5px 8px; border-radius: 5px; color: var(--ink); text-decoration: none; font-size: 14px; }
        aside nav a:hover { background: var(--bg); }
        aside nav .group { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: var(--muted); margin: 14px 8px 4px; }
        aside nav .count { float: right; color: var(--muted); font-size: 12px; }
        aside .back { display: inline-block; margin-top: 18px; font-size: 13px; }

        main { padding: 32px 40px 80px; max-width: 1100px; }
        main > header h2 { font-size: 26px; margin: 0 0 6px; }
        .lead { color: var(--muted); margin: 0 0 24px; max-width: 70ch; }

        .card { background: var(--panel); border: 1px solid var(--line); border-radius: 8px; padding: 20px 22px; margin-bottom: 18px; }
        .card h3 { margin: 0 0 10px; font-size: 17px; }
        .card p { margin: 0 0 10px; }

        section.group-section { margin-top: 36px; }
        section.group-section > h2 { font-size: 20px; margin: 0 0 4px; }
        section.group-section > .src { color: var(--muted); font-size: 13px; margin: 0 0 6px; }
        section.group-section > .intro { margin: 0 0 14px; max-width: 75ch; }

        .ep { background: var(--panel); border: 1px solid var(--line); border-radius: 8px; margin-bottom: 12px; }
        .ep > summary { list-style: none; cursor: pointer; padding: 12px 16px; display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
        .ep > summary::-webkit-details-marker { display: none; }
        .ep[open] > summary { border-bottom: 1px solid var(--line); }
        .ep .path { font-weight: 600; word-break: break-all; }
        .ep .sum { color: var(--muted); font-size: 14px; flex-basis: 100%; }
        .ep .body { padding: 14px 16px 16px; }

        .m { display: inline-block; min-width: 56px; text-align: center; font: 700 12px/1 ui-monospace, monospace; padding: 5px 7px; border-radius: 4px; color: #fff; }
        .m-GET { background: var(--get); } .m-POST { background: var(--post); } .m-PUT, .m-PATCH { background: var(--put); } .m-DELETE { background: var(--delete); }
        .badge { font-size: 12px; padding: 2px 8px; border-radius: 999px; border: 1px solid; white-space: nowrap; }
        .auth-app { color: #6b4e00; border-color: #e7c766; background: #fff8e1; }
        .auth-user { color: #0b4a8a; border-color: #9cc3ec; background: #eaf3fc; }
        .auth-none { color: #5b6470; border-color: #d0d5db; background: #f3f4f6; }
        .badge.mp { color: #5a2d82; border-color: #cdb2e6; background: #f5effb; }

        table { width: 100%; border-collapse: collapse; margin: 6px 0 14px; font-size: 14px; }
        th, td { text-align: left; padding: 7px 10px; border-bottom: 1px solid var(--line); vertical-align: top; }
        th { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); font-weight: 600; }
        td.name { font-family: ui-monospace, monospace; font-size: 13px; white-space: nowrap; }
        td.type { color: var(--muted); font-family: ui-monospace, monospace; font-size: 12.5px; white-space: nowrap; }
        .req { color: var(--delete); font-size: 12px; font-weight: 600; }
        .opt { color: var(--muted); font-size: 12px; }
        h4 { margin: 14px 0 4px; font-size: 13px; text-transform: uppercase; letter-spacing: .05em; color: var(--muted); }
        h4:first-child { margin-top: 0; }

        .code { position: relative; }
        pre { background: var(--code-bg); color: var(--code-ink); padding: 14px 16px; border-radius: 6px; overflow-x: auto; margin: 6px 0 0; line-height: 1.5; }
        .copy { position: absolute; top: 8px; right: 8px; font: 12px system-ui, sans-serif; background: #273341; color: #e6edf3; border: 0; border-radius: 4px; padding: 4px 9px; cursor: pointer; }
        .copy:hover { background: #34455a; }
        .note { background: #fffbea; border-left: 3px solid #e7c766; padding: 8px 12px; border-radius: 4px; font-size: 14px; margin-top: 12px; }
        .hidden { display: none !important; }
        #empty { color: var(--muted); }

        @media (max-width: 860px) {
            .layout { grid-template-columns: 1fr; }
            aside { position: static; height: auto; border-right: 0; border-bottom: 1px solid var(--line); }
            main { padding: 24px 18px 60px; }
        }
        /* Download menu */
        .toolbar { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
        .dl { position: relative; }
        .dl-btn { display: inline-flex; align-items: center; gap: 8px; background: var(--accent); color: #fff; border: 0; border-radius: 6px; padding: 9px 14px; font: 600 14px system-ui, sans-serif; cursor: pointer; }
        .dl-btn:hover { background: #094a8c; }
        .dl-menu { position: absolute; right: 0; top: calc(100% + 6px); z-index: 10; min-width: 270px; background: var(--panel); border: 1px solid var(--line); border-radius: 8px; box-shadow: 0 8px 24px rgba(0,0,0,.12); padding: 6px; }
        .dl-menu button { display: block; width: 100%; text-align: left; background: none; border: 0; border-radius: 5px; padding: 9px 10px; font: 14px system-ui, sans-serif; color: var(--ink); cursor: pointer; }
        .dl-menu button:hover { background: var(--bg); }
        .dl-menu button small { display: block; color: var(--muted); font-size: 12px; margin-top: 2px; }
        .dl-menu hr { border: 0; border-top: 1px solid var(--line); margin: 6px 4px; }
        .dl-menu .hint { color: var(--muted); font-size: 12px; padding: 6px 10px 4px; }
        aside .dl-side { margin-top: 16px; width: 100%; justify-content: center; }
        .print-header { display: none; }

        @media print {
            @page { size: A4; margin: 14mm 12mm; }
            body { background: #fff; font-size: 11.5pt; }
            aside, .copy, .dl, #search, #empty, .no-print { display: none !important; }
            .layout { display: block; }
            main { padding: 0; max-width: none; }
            .print-header { display: block; border-bottom: 2px solid var(--ink); padding-bottom: 8px; margin-bottom: 16px; }
            .print-header h1 { margin: 0; font-size: 20pt; }
            .print-header div { color: var(--muted); font-size: 10pt; }
            main > header.toolbar { display: none; }
            .card, .ep { border-color: #ccc; }
            .ep > summary, tr, pre, .note, .card > table { break-inside: avoid; }
            h4 { break-after: avoid; }
            .ep > summary { border-bottom: 1px solid #ccc; }
            section.group-section { break-before: auto; }
            section.group-section > h2, section.group-section > .src, section.group-section > .intro { break-after: avoid; }
            pre { background: #f4f5f7 !important; color: #111 !important; border: 1px solid #ddd; white-space: pre-wrap; overflow-wrap: anywhere; }
            .m { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .badge { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            a { color: inherit; text-decoration: none; }
            body.print-compact .ep pre, body.print-compact .ep h4.ex { display: none; }
        }
    </style>
</head>
<body>
<div class="layout">
    <aside>
        <h1>IBEDC Pay API</h1>
        <div class="sub">{{ $total }} endpoints</div>
        <input id="search" type="search" placeholder="Filter endpoints…" autocomplete="off">
        <nav>
            <a href="#getting-started">Getting started</a>
            @foreach (collect($sections)->groupBy('file') as $file => $group)
                <div class="group">{{ $file === 'routes/api.php' ? 'Customer app' : 'New account creation' }}</div>
                @foreach ($group as $s)
                    <a href="#{{ $s['id'] }}" data-nav="{{ $s['id'] }}">{{ $s['title'] }} <span class="count">{{ count($s['endpoints']) }}</span></a>
                @endforeach
            @endforeach
        </nav>
        <button type="button" class="dl-btn dl-side" data-pdf="all">⬇ Download PDF</button>
        <a class="back" href="{{ url('/dashboard') }}">← Back to admin</a>
    </aside>

    <main>
        <div class="print-header">
            <h1>IBEDC Pay API documentation</h1>
            <div>Base URL: {{ $baseUrl }} · {{ $total }} endpoints · Generated {{ now()->format('j M Y, H:i') }} <span id="print-scope"></span></div>
        </div>

        <header class="toolbar">
            <div>
                <h2>IBEDC Pay API documentation</h2>
                <p class="lead">Reference for the customer app API (<code>routes/api.php</code>) and the New Account Creation API (<code>routes/account.php</code>).</p>
            </div>
            <div class="dl">
                <button type="button" class="dl-btn" id="dl-toggle" aria-haspopup="true" aria-expanded="false">⬇ Download PDF ▾</button>
                <div class="dl-menu" id="dl-menu" role="menu" hidden>
                    <button type="button" role="menuitem" data-pdf="all">All endpoints<small>Everything, with cURL examples</small></button>
                    <button type="button" role="menuitem" data-pdf="compact">All endpoints, compact<small>Parameters only, no cURL examples</small></button>
                    <button type="button" role="menuitem" data-pdf="api">Customer app only<small>routes/api.php</small></button>
                    <button type="button" role="menuitem" data-pdf="account">New account creation only<small>routes/account.php</small></button>
                    <button type="button" role="menuitem" data-pdf="filtered">Current filter results<small>Only endpoints matching the search box</small></button>
                    <hr>
                    <div class="hint">In the print dialog, set the destination to <strong>Save as PDF</strong>.</div>
                </div>
            </div>
        </header>

        <div id="getting-started">
            <div class="card">
                <h3>Base URL</h3>
                <div class="code"><pre class="mono">{{ $baseUrl }}</pre></div>
                <p style="margin-top:10px">Every path on this page is relative to this base URL. Send <code>Accept: application/json</code> on every request so validation errors come back as JSON.</p>
            </div>

            <div class="card">
                <h3>Authentication</h3>
                <p>Endpoints use one of three levels, shown as a badge on each endpoint:</p>
                <table>
                    <thead><tr><th style="width:150px">Badge</th><th>What to send</th></tr></thead>
                    <tbody>
                    <tr>
                        <td><span class="badge auth-app">App headers</span></td>
                        <td><code>appsecret</code> and <code>apptoken</code> headers. IBEDC issues these to each client application. Requests without them get <code>403</code>, and invalid or inactive credentials get <code>402</code>.</td>
                    </tr>
                    <tr>
                        <td><span class="badge auth-user">User token</span></td>
                        <td>The app headers <em>plus</em> <code>Authorization: Bearer &lt;token&gt;</code>. Get the token from <code>payload.token</code> of a login endpoint (<a href="#auth">Authentication</a>). Missing or expired tokens get <code>401</code>.</td>
                    </tr>
                    <tr>
                        <td><span class="badge auth-none">Public</span></td>
                        <td>No credentials required.</td>
                    </tr>
                    </tbody>
                </table>
                <p>Keep <code>appsecret</code> and <code>apptoken</code> out of source control and public client bundles where possible.</p>
            </div>

            <div class="card">
                <h3>Response format</h3>
                <p>Most endpoints return this envelope. Endpoints that return something else say so in their notes.</p>
                <div class="code"><pre class="mono">{
  "success": true,
  "message": "Human-readable message",
  "payload": { }
}</pre></div>
                <p style="margin-top:12px">Validation failures return <code>422</code> with Laravel's standard error body:</p>
                <div class="code"><pre class="mono">{
  "message": "The email field is required.",
  "errors": { "email": ["The email field is required."] }
}</pre></div>
                <p style="margin-top:12px">Errors from the app-header check use <code>{ "status", "message", "success": false }</code> with HTTP status <code>400</code>. The real reason is in the <code>status</code> field (403 or 402).</p>
            </div>

            <div class="card">
                <h3>Uploads and arrays</h3>
                <p>Endpoints tagged <span class="badge mp">multipart</span> take files. Send them as <code>multipart/form-data</code>. Array fields shown as <code>uploads.*.house_no</code> are sent as <code>uploads[0][house_no]</code>, <code>uploads[1][house_no]</code>, and so on, or as a JSON array of objects for JSON requests.</p>
            </div>
        </div>

        @foreach ($sections as $s)
            <section class="group-section" id="{{ $s['id'] }}" data-section data-file="{{ $s['file'] === 'routes/api.php' ? 'api' : 'account' }}">
                <h2>{{ $s['title'] }}</h2>
                <div class="src">{{ $s['file'] }}</div>
                @isset($s['intro'])<p class="intro">{{ $s['intro'] }}</p>@endisset

                @foreach ($s['endpoints'] as $e)
                    @php [$authText, $authClass] = $authLabels[$e['auth']]; @endphp
                    <details class="ep" data-ep data-search="{{ strtolower($e['method'].' '.$e['path'].' '.$e['summary'].' '.collect($e['body'] ?? [])->pluck(0)->implode(' ')) }}">
                        <summary>
                            <span class="m m-{{ $e['method'] }}">{{ $e['method'] }}</span>
                            <span class="path mono">{{ $e['path'] }}</span>
                            <span class="badge {{ $authClass }}">{{ $authText }}</span>
                            @if (!empty($e['multipart']))<span class="badge mp">multipart</span>@endif
                            <span class="sum">{{ $e['summary'] }}</span>
                        </summary>
                        <div class="body">
                            @foreach (['path_params' => 'Path parameters', 'query' => 'Query parameters', 'body' => 'Body parameters'] as $key => $label)
                                @if (!empty($e[$key]))
                                    <h4>{{ $label }}</h4>
                                    <table>
                                        <thead><tr><th>Name</th><th>Type</th><th></th><th>Description</th></tr></thead>
                                        <tbody>
                                        @foreach ($e[$key] as [$name, $type, $required, $desc])
                                            <tr>
                                                <td class="name">{{ $name }}</td>
                                                <td class="type">{{ $type }}</td>
                                                <td>@if ($name !== '…')<span class="{{ $required ? 'req' : 'opt' }}">{{ $required ? 'required' : 'optional' }}</span>@endif</td>
                                                <td>{{ $desc }}</td>
                                            </tr>
                                        @endforeach
                                        </tbody>
                                    </table>
                                @endif
                            @endforeach

                            @if (empty($e['path_params']) && empty($e['query']) && empty($e['body']) && empty($e['notes']))
                                <p class="opt" style="margin:0 0 10px">No parameters.</p>
                            @endif

                            <h4 class="ex">Example request</h4>
                            <div class="code">
                                <button class="copy" type="button">Copy</button>
                                <pre class="mono">{{ $curl($e) }}</pre>
                            </div>

                            @isset($e['response'])
                                <h4 class="ex" style="margin-top:14px">Example response</h4>
                                <div class="code"><pre class="mono">{{ $e['response'] }}</pre></div>
                            @endisset

                            @isset($e['notes'])<div class="note">{{ $e['notes'] }}</div>@endisset
                        </div>
                    </details>
                @endforeach
            </section>
        @endforeach

        <p id="empty" class="hidden">No endpoints match your filter.</p>
    </main>
</div>

<script>
    document.querySelectorAll('.copy').forEach(btn => {
        btn.addEventListener('click', () => {
            const text = btn.nextElementSibling.innerText;
            navigator.clipboard.writeText(text).then(() => {
                btn.textContent = 'Copied';
                setTimeout(() => btn.textContent = 'Copy', 1500);
            });
        });
    });

    const search = document.getElementById('search');
    search.addEventListener('input', () => {
        const q = search.value.trim().toLowerCase();
        let any = false;
        document.querySelectorAll('[data-section]').forEach(sec => {
            let visible = 0;
            sec.querySelectorAll('[data-ep]').forEach(ep => {
                const hit = !q || ep.dataset.search.includes(q);
                ep.classList.toggle('hidden', !hit);
                if (hit) visible++;
            });
            sec.classList.toggle('hidden', visible === 0);
            const nav = document.querySelector(`[data-nav="${sec.id}"]`);
            if (nav) nav.classList.toggle('hidden', visible === 0);
            if (visible) any = true;
        });
        document.getElementById('getting-started').classList.toggle('hidden', !!q);
        document.getElementById('empty').classList.toggle('hidden', any);
    });

    // ---- Download as PDF ----------------------------------------------------
    // Builds a print layout (all endpoints expanded, chosen scope only) and opens
    // the browser's print dialog, where "Save as PDF" produces the file. The
    // document title becomes the suggested PDF file name.
    const dlToggle = document.getElementById('dl-toggle');
    const dlMenu = document.getElementById('dl-menu');
    const setMenu = open => { dlMenu.hidden = !open; dlToggle.setAttribute('aria-expanded', open); };
    dlToggle.addEventListener('click', e => { e.stopPropagation(); setMenu(dlMenu.hidden); });
    document.addEventListener('click', e => { if (!dlMenu.contains(e.target)) setMenu(false); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') setMenu(false); });

    const scopes = {
        all:      { label: '',                               file: 'IBEDC-Pay-API-Documentation' },
        compact:  { label: '· Compact',                      file: 'IBEDC-Pay-API-Documentation-Compact' },
        api:      { label: '· Customer app (routes/api.php)', file: 'IBEDC-Pay-API-Customer-App' },
        account:  { label: '· New account creation (routes/account.php)', file: 'IBEDC-Pay-API-New-Account-Creation' },
        filtered: { label: '',                               file: 'IBEDC-Pay-API-Filtered' },
    };

    let restore = null;

    function downloadPdf(scope) {
        setMenu(false);
        const q = search.value.trim();
        if (scope === 'filtered' && !q) { search.focus(); alert('Type in the filter box first, then choose "Current filter results".'); return; }

        const eps = [...document.querySelectorAll('[data-ep]')];
        const sections = [...document.querySelectorAll('[data-section]')];
        const gs = document.getElementById('getting-started');
        const state = {
            title: document.title,
            open: eps.map(ep => ep.open),
            epHidden: eps.map(ep => ep.classList.contains('hidden')),
            secHidden: sections.map(s => s.classList.contains('hidden')),
            gsHidden: gs.classList.contains('hidden'),
        };

        if (scope !== 'filtered') {
            eps.forEach(ep => ep.classList.remove('hidden'));
            sections.forEach(sec => sec.classList.toggle('hidden', (scope === 'api' || scope === 'account') && sec.dataset.file !== scope));
            gs.classList.remove('hidden');
        }
        eps.forEach(ep => ep.open = true);
        document.body.classList.toggle('print-compact', scope === 'compact');
        document.getElementById('print-scope').textContent =
            scope === 'filtered' ? `· Filter: “${q}”` : scopes[scope].label;
        document.title = scopes[scope].file + '-' + new Date().toISOString().slice(0, 10);

        restore = () => {
            document.title = state.title;
            eps.forEach((ep, i) => { ep.open = state.open[i]; ep.classList.toggle('hidden', state.epHidden[i]); });
            sections.forEach((s, i) => s.classList.toggle('hidden', state.secHidden[i]));
            gs.classList.toggle('hidden', state.gsHidden);
            document.body.classList.remove('print-compact');
            document.getElementById('print-scope').textContent = '';
            restore = null;
        };

        // Let the layout update before the print dialog captures the page.
        setTimeout(() => window.print(), 50);
    }

    window.addEventListener('afterprint', () => restore && restore());
    document.querySelectorAll('[data-pdf]').forEach(btn =>
        btn.addEventListener('click', () => downloadPdf(btn.dataset.pdf)));

    // Ctrl/Cmd+P without the menu still prints everything expanded.
    window.addEventListener('beforeprint', () => {
        if (!restore) {
            const eps = [...document.querySelectorAll('[data-ep]')];
            const open = eps.map(ep => ep.open);
            eps.forEach(ep => ep.open = true);
            restore = () => { eps.forEach((ep, i) => ep.open = open[i]); restore = null; };
        }
    });

    // Open an endpoint when the URL hash points into its section.
    if (location.hash) {
        const first = document.querySelector(location.hash + ' [data-ep]');
        if (first) first.open = true;
    }
</script>
</body>
</html>
