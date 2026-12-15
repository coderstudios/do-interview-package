<!doctype html>
<html lang="en-GB">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>@yield('title', 'Practice interview')</title>
{{-- A plain page that works by itself. A host publishes these views (tag do-interview-views) to put them in its own design. --}}
<style>
:root { color-scheme: light dark; --page: #f9f9f7; --surface: #fcfcfb; --surface-2: #f2f1ee; --ink: #0b0b0b; --ink-2: #52514e; --muted: #898781; --ring: rgba(11,11,11,.09); --accent: #2a78d6; --bad: #c62828; }
@media (prefers-color-scheme: dark) { :root { --page: #0d0d0d; --surface: #1a1a19; --surface-2: #232321; --ink: #f0efec; --ink-2: #c3c2b7; --muted: #898781; --ring: rgba(255,255,255,.08); --accent: #3987e5; --bad: #ef6b6b; } }
* { box-sizing: border-box; }
[hidden] { display: none !important; }
body { margin: 0; background: var(--page); color: var(--ink); font: 16px/1.55 system-ui, -apple-system, "Segoe UI", sans-serif; padding: 24px 16px 48px; }
main { max-width: 760px; margin: 0 auto; display: grid; gap: 16px; }
h1 { font-size: 22px; margin: 0; letter-spacing: -0.01em; }
h2 { font-size: 13px; text-transform: uppercase; letter-spacing: .06em; color: var(--muted); margin: 0 0 10px; }
h3 { font-size: 16px; margin: 0 0 8px; }
p { margin: 0 0 10px; } p:last-child { margin-bottom: 0; }
.card { background: var(--surface); border-radius: 12px; box-shadow: inset 0 0 0 1px var(--ring); padding: 18px 20px; }
.sub, .note { color: var(--ink-2); margin: 4px 0 0; }
.note { font-size: 14px; }
.answer + .answer { margin-top: 20px; padding-top: 20px; border-top: 1px solid var(--ring); }
blockquote { margin: 0 0 10px; padding: 8px 14px; border-left: 3px solid var(--accent); background: var(--surface-2); border-radius: 0 8px 8px 0; }
.scores { display: flex; flex-wrap: wrap; gap: 8px; list-style: none; padding: 0; margin: 0 0 10px; }
.scores li { background: var(--surface-2); border-radius: 999px; padding: 4px 12px; font-size: 14px; }
.scores b { font-variant-numeric: tabular-nums; }
.label { font-weight: 600; }
.facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin: 0 0 10px; }
.facts dt { font-size: 12px; color: var(--muted); } .facts dd { margin: 2px 0 0; font-weight: 600; }
ol, ul.plain, ul.sources { margin: 0; padding-left: 22px; } ol li + li { margin-top: 6px; }
ul.sources { margin-top: 10px; } ul.sources li { overflow-wrap: anywhere; } ul.sources li + li { margin-top: 4px; }
.stronger { white-space: pre-line; }
.transcript { display: grid; gap: 10px; }
.turn { padding: 10px 12px; border-radius: 10px; background: var(--surface-2); }
.turn.user { background: color-mix(in srgb, var(--accent) 12%, var(--surface)); }
.turn b { display: block; font-size: 12px; color: var(--muted); font-weight: 600; margin-bottom: 2px; }
.waiting { display: flex; align-items: center; gap: 12px; }
.spinner { width: 18px; height: 18px; border-radius: 50%; border: 3px solid var(--ring); border-top-color: var(--accent); animation: spin 1s linear infinite; flex: none; }
@keyframes spin { to { transform: rotate(360deg); } }
@media (prefers-reduced-motion: reduce) { .spinner { animation: none; } }
form { display: grid; gap: 16px; }
label, legend { font-weight: 600; display: block; margin: 0 0 4px; }
.field + .field { margin-top: 16px; }
.help { color: var(--ink-2); font-size: 14px; margin: 0 0 6px; font-weight: 400; }
input[type=text], select, textarea { width: 100%; font: inherit; color: var(--ink); background: var(--page); border: 0; border-radius: 10px; box-shadow: inset 0 0 0 1px var(--ring); padding: 10px 12px; }
input[type=text]:focus, select:focus, textarea:focus { outline: 2px solid var(--accent); outline-offset: 1px; }
textarea { min-height: 160px; resize: vertical; }
input[type=file] { width: 100%; font: inherit; color: var(--ink); background: var(--page); border-radius: 10px; box-shadow: inset 0 0 0 1px var(--ring); padding: 8px; }
input[type=file]:focus-visible { outline: 2px solid var(--accent); outline-offset: 1px; }
input[type=file]::file-selector-button { font: inherit; font-weight: 600; color: var(--ink); background: var(--surface-2); border: 0; border-radius: 8px; box-shadow: inset 0 0 0 1px var(--ring); padding: 8px 14px; margin-right: 12px; cursor: pointer; }
.count { color: var(--muted); font-size: 13px; text-align: right; margin: 4px 0 0; font-variant-numeric: tabular-nums; }
.count.over { color: var(--bad); font-weight: 600; }
.check { display: grid; grid-template-columns: auto 1fr; gap: 10px; align-items: start; font-weight: 400; }
.check input { width: 20px; height: 20px; margin: 2px 0 0; }
.error { color: var(--bad); font-size: 14px; font-weight: 600; margin: 6px 0 0; }
.errors { box-shadow: inset 0 0 0 2px var(--bad); }
button, a.button { font: inherit; border: 0; border-radius: 10px; padding: 12px 20px; cursor: pointer; font-weight: 600; background: var(--accent); color: #fff; text-decoration: none; display: inline-block; }
button.quiet { background: var(--surface-2); color: var(--ink); box-shadow: inset 0 0 0 1px var(--ring); }
button.danger { background: var(--bad); }
form.inline { display: block; margin: 12px 0 0; }
details.delete { margin: 14px 0 0; }
details.delete summary { cursor: pointer; color: var(--bad); font-weight: 600; padding: 6px 0; }
details.delete p { margin: 8px 0 0; }
a { color: var(--accent); }
.powered-by { color: var(--muted); font-size: 13px; text-align: center; margin: 8px 0 0; } .powered-by a { color: inherit; }
</style>
@stack('styles')
</head>
<body>
@yield('content')
@stack('scripts')
</body>
</html>
