/**
 * Gestaltung im Shadow DOM. Drei Stile (Glas, Konsole, Senderfarbe) in fünf Formen. Farben kommen als Variablen:
 * --rp-accent, --rp-on-accent, --rp-surface, --rp-text, --rp-cover.
 */
export const css = `
:host { all: initial; display: block; font-family: ui-sans-serif, -apple-system, "SF Pro Text", "Segoe UI Variable Text", "Segoe UI", system-ui, sans-serif; -webkit-font-smoothing: antialiased; }
:host([data-floating]) { position: fixed; z-index: 2147483000; inset: auto; }
*, *::before, *::after { box-sizing: border-box; }
button { font: inherit; color: inherit; background: none; border: 0; padding: 0; margin: 0; cursor: pointer; }
button:focus-visible, input:focus-visible, a:focus-visible { outline: 2px solid var(--rp-focus); outline-offset: 2px; }
svg { display: block; width: 100%; height: 100%; fill: currentColor; }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }

.rp { position: relative; color: var(--rp-text); --rp-focus: var(--rp-accent); line-height: 1.25; }
.rp[data-theme="dark"] { --rp-muted: color-mix(in srgb, var(--rp-text) 64%, transparent); --rp-line: rgba(255,255,255,.14); }
.rp[data-theme="light"] { --rp-muted: color-mix(in srgb, var(--rp-text) 62%, transparent); --rp-line: rgba(0,0,0,.1); }

/* Flächen der Stile */
.rp[data-style="glass"] { --rp-surface: rgba(28,28,30,.74); --rp-text: #fff; --rp-surface-solid: #1c1c1e; }
.rp[data-style="glass"][data-theme="light"] { --rp-surface: rgba(250,250,252,.78); --rp-text: #111114; --rp-surface-solid: #ffffff; }
.rp[data-style="console"] { --rp-surface: #1c1d20; --rp-text: #ecebe7; }
.rp[data-style="console"][data-theme="light"] { --rp-surface: #f1f0ec; --rp-text: #1a1a1c; }
.rp[data-style="station"] { --rp-surface: var(--rp-accent); --rp-text: var(--rp-on-accent); --rp-focus: var(--rp-on-accent); }
.rp[data-custom-bg] { --rp-surface: var(--rp-bg) !important; --rp-text: var(--rp-on-bg) !important; --rp-surface-solid: var(--rp-bg) !important; }

.panel { position: relative; overflow: hidden; background: var(--rp-surface); isolation: isolate; }
.rp[data-style="glass"] .panel { -webkit-backdrop-filter: blur(24px) saturate(1.7); backdrop-filter: blur(24px) saturate(1.7); box-shadow: 0 18px 50px rgba(0,0,0,.28), inset 0 0 0 .5px rgba(255,255,255,.18); }
.rp[data-style="glass"][data-theme="light"] .panel { box-shadow: 0 18px 50px rgba(0,0,0,.16), inset 0 0 0 .5px rgba(0,0,0,.08); }
.rp[data-style="console"] .panel { box-shadow: 0 1px 0 rgba(255,255,255,.04) inset, 0 12px 32px rgba(0,0,0,.25); }
.rp[data-style="station"] .panel { box-shadow: 0 14px 36px color-mix(in srgb, var(--rp-accent) 45%, transparent); }
/* Glas: das Cover färbt die Fläche weich ein. */
.tint { position: absolute; inset: -40%; z-index: -1; background: var(--rp-cover, none) center / cover; filter: blur(42px) saturate(1.6); opacity: .55; transition: opacity .6s ease; }
.rp[data-style="glass"][data-theme="light"] .tint { opacity: .32; }
.rp:not([data-style="glass"]) .tint, .rp[data-cover="off"] .tint { display: none; }

/* Bausteine */
.art { flex: none; position: relative; overflow: hidden; background: color-mix(in srgb, var(--rp-accent) 85%, #000); }
.art img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; opacity: 0; transition: opacity .4s ease; }
.art img[data-loaded] { opacity: 1; }
.art .mono { position: absolute; inset: 0; display: grid; place-items: center; font-weight: 700; color: var(--rp-on-accent); letter-spacing: .02em; }
.art .logo { position: absolute; inset: 12%; width: 76%; height: 76%; object-fit: contain; }
.rp[data-style="station"] .art { background: color-mix(in srgb, var(--rp-on-accent) 16%, transparent); }
.meta { min-width: 0; flex: 1; display: grid; gap: 1px; }
.eyebrow { display: flex; align-items: center; gap: 6px; font-size: 11px; font-weight: 600; color: var(--rp-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.dot { width: 6px; height: 6px; border-radius: 50%; background: var(--rp-accent); flex: none; }
.rp[data-style="station"] .dot { background: var(--rp-on-accent); }
.rp[data-state="playing"] .dot { animation: pulse 2.4s ease-in-out infinite; }
.title { font-size: 15px; font-weight: 650; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; letter-spacing: -.005em; }
.show { font-size: 13px; color: var(--rp-muted); }
.show:empty { display: none; }
.artist { font-size: 13px; color: var(--rp-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.play { flex: none; width: 44px; height: 44px; border-radius: 50%; display: grid; place-items: center; background: var(--rp-text); color: var(--rp-surface-solid); transition: transform .15s ease; }
.play:active { transform: scale(.94); }
.play .icon { width: 18px; height: 18px; }
.rp[data-style="console"] .play { border-radius: 10px; background: var(--rp-accent); color: var(--rp-on-accent); }
.rp[data-style="station"] .play { background: var(--rp-on-accent); color: var(--rp-accent); }
.spin { animation: spin 1s linear infinite; }
.icon-btn { flex: none; width: 32px; height: 32px; border-radius: 50%; display: grid; place-items: center; color: var(--rp-muted); }
.icon-btn:hover { color: var(--rp-text); background: var(--rp-line); }
.icon-btn .icon { width: 16px; height: 16px; }
.meter { display: block; height: 22px; width: 64px; flex: none; }
.rp[data-meter="off"] .meter { display: none; }
.status { font-size: 12px; color: var(--rp-muted); }
.status:empty { display: none; }
.failed { display: none; gap: 10px; align-items: center; font-size: 13px; }
.rp[data-state="failed"] .failed { display: flex; }
.failed button { font-weight: 600; text-decoration: underline; text-underline-offset: 2px; }
.volume { display: flex; align-items: center; gap: 8px; flex: 1; min-width: 0; }
.volume input { flex: 1; min-width: 60px; accent-color: var(--rp-accent); height: 24px; background: transparent; }
.rp[data-style="station"] .volume input { accent-color: var(--rp-on-accent); }
.history { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; }
.history li { display: grid; grid-template-columns: 40px 1fr; gap: 10px; align-items: center; font-size: 13px; }
.history .hart { width: 40px; height: 40px; border-radius: 8px; position: relative; overflow: hidden; background: var(--rp-line); }
.history .hart img { width: 100%; height: 100%; object-fit: cover; display: block; }
.history .ht { font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.history .ha { color: var(--rp-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.history time { font-variant-numeric: tabular-nums; color: var(--rp-muted); font-size: 12px; }
.hist-wrap h3 { margin: 0 0 10px; font-size: 12px; font-weight: 600; color: var(--rp-muted); }
.rp[data-history="off"] .hist-wrap, .hist-wrap[hidden] { display: none; }
.listeners { font-size: 12px; color: var(--rp-muted); font-variant-numeric: tabular-nums; }
.listeners:empty { display: none; }

/* Bedienleiste */
.controls { display: flex; align-items: center; gap: 6px; flex: none; }
.rp[data-form="bar"] .controls { flex: 0 1 auto; gap: 10px; }

/* Kapsel: schwebend in einer Ecke */
.rp[data-form="capsule"] .panel { display: flex; align-items: center; gap: 12px; padding: 8px 10px 8px 8px; border-radius: 20px; width: min(360px, calc(100vw - 2 * var(--rp-offset))); }
.rp[data-form="capsule"] .art { width: 52px; height: 52px; border-radius: 12px; }
.rp[data-form="capsule"] .volume, .rp[data-form="capsule"] .hist-wrap, .rp[data-form="capsule"] .open-popup, .rp[data-form="capsule"] .listeners { display: none; }
.rp[data-form="capsule"] .failed { position: absolute; inset: 0; justify-content: center; padding: 0 16px; background: var(--rp-surface); text-align: center; }

/* Leiste: ganze Breite oben oder unten */
.rp[data-form="bar"] .panel { display: flex; align-items: center; gap: 14px; padding: 8px 16px 8px 8px; min-height: 64px; width: 100vw; border-radius: 0; }
.rp[data-form="bar"] .art { width: 48px; height: 48px; border-radius: 10px; }
.rp[data-form="bar"] .meter { width: 120px; height: 28px; }
.rp[data-form="bar"] .volume { flex: 0 1 160px; }
.rp[data-form="bar"] .hist-wrap { display: none; }
.rp[data-form="bar"] .failed { position: absolute; inset: 0; justify-content: center; background: var(--rp-surface); }
/* Eingebettet (Baukasten, data-inline): so breit wie der Platz. */
:host([data-inline]) .rp[data-form="bar"] .panel { width: 100%; }
@media (max-width: 640px) { .rp[data-form="bar"] .volume, .rp[data-form="bar"] .meter, .rp[data-form="bar"] .listeners { display: none; } }

/* Karte: fest in der Seite */
.rp[data-form="card"] .panel { display: grid; gap: 16px; padding: 18px; border-radius: 22px; max-width: 380px; }
.rp[data-form="card"] .art { width: 100%; aspect-ratio: 1; border-radius: 14px; box-shadow: 0 16px 36px rgba(0,0,0,.3); }
.rp[data-form="card"][data-cover="off"] .art { aspect-ratio: auto; height: 96px; box-shadow: none; }
.rp[data-form="card"] .title { font-size: 20px; white-space: normal; }
.rp[data-form="card"] .artist { font-size: 15px; white-space: normal; }
.rp[data-form="card"] .controls { display: flex; align-items: center; gap: 14px; }
.rp[data-form="card"] .play { width: 52px; height: 52px; }
.rp[data-form="card"] .meter { width: 100%; height: 34px; }
.rp[data-form="card"] .collapse { display: none; }

/* Popup: eigene Seite */
.rp[data-form="popup"] { min-height: 100vh; }
.rp[data-form="popup"] .panel { min-height: 100vh; display: grid; align-content: start; gap: 20px; padding: 24px 22px 28px; border-radius: 0; box-shadow: none; }
.rp[data-form="popup"] .tint { opacity: .7; }
.rp[data-form="popup"] .art { width: min(100%, 420px); aspect-ratio: 1; border-radius: 18px; margin: 0 auto; box-shadow: 0 24px 60px rgba(0,0,0,.4); }
.rp[data-form="popup"][data-cover="off"] .art { aspect-ratio: auto; height: 120px; box-shadow: none; }
.rp[data-form="popup"] .title { font-size: 24px; white-space: normal; letter-spacing: -.01em; }
.rp[data-form="popup"] .artist { font-size: 17px; white-space: normal; }
.rp[data-form="popup"] .show { font-size: 15px; }
.rp[data-form="popup"] .controls { display: flex; align-items: center; gap: 16px; }
.rp[data-form="popup"] .play { width: 60px; height: 60px; }
.rp[data-form="popup"] .play .icon { width: 22px; height: 22px; }
.rp[data-form="popup"] .meter { width: 100%; height: 48px; }
.rp[data-form="popup"] .collapse, .rp[data-form="popup"] .open-popup { display: none; }
.station-head { display: none; align-items: center; gap: 12px; }
.rp[data-form="popup"] .station-head { display: flex; }
.station-head img { width: 40px; height: 40px; border-radius: 10px; object-fit: contain; background: var(--rp-line); }
.station-head strong { font-size: 15px; }

/* Knopf: öffnet das Popup */
.rp[data-form="button"] .panel { display: inline-flex; align-items: center; gap: 10px; padding: 6px 18px 6px 6px; border-radius: 999px; }
.rp[data-form="button"] .play { width: 36px; height: 36px; }
.rp[data-form="button"] .play .icon { width: 14px; height: 14px; }
.rp[data-form="button"] .label { font-size: 15px; font-weight: 650; }
.rp[data-form="button"] .art, .rp[data-form="button"] .meta, .rp[data-form="button"] .listeners, .rp[data-form="button"] .meter, .rp[data-form="button"] .volume, .rp[data-form="button"] .hist-wrap, .rp[data-form="button"] .collapse, .rp[data-form="button"] .open-popup, .rp[data-form="button"] .failed { display: none; }
.label { display: none; }
.rp[data-form="button"] .label { display: inline; }

/* Eingeklappt: nur Cover oder Logo mit Knopf */
.rp[data-collapsed] .panel { width: auto; padding: 6px; gap: 0; border-radius: 18px; }
.rp[data-collapsed] .meta, .rp[data-collapsed] .meter, .rp[data-collapsed] .volume, .rp[data-collapsed] .open-popup, .rp[data-collapsed] .listeners, .rp[data-collapsed] .play { display: none; }
.rp[data-collapsed] .art { cursor: pointer; }
.rp[data-collapsed][data-form="bar"] .panel { width: auto; border-radius: 0 16px 0 0; }

@keyframes pulse { 50% { opacity: .35; } }
@keyframes spin { to { transform: rotate(360deg); } }
@media (prefers-reduced-motion: reduce) {
  .rp *, .rp *::before { animation: none !important; transition: none !important; }
}
`
