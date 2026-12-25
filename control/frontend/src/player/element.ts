import { StreamPlayer } from './audio'
import { readableOn } from './contrast'
import { Feed } from './feed'
import { icons } from './icons'
import { Meter } from './meter'
import { t } from './strings'
import { css } from './styles'
import type { NowPlayingData, PlaybackState, PlayerConfig, PlayerForm, Show, StreamInfo, Track } from './types'

const TEMPLATE = `
<div class="rp" part="player">
  <div class="panel">
    <div class="tint" aria-hidden="true"></div>
    <div class="station-head"><img class="shead-logo" alt="" hidden><strong class="sname"></strong></div>
    <div class="art" aria-hidden="true"><img class="cover" alt="" hidden><img class="logo" alt="" hidden><span class="mono"></span></div>
    <div class="meta">
      <span class="eyebrow"><span class="dot"></span><span class="ey"></span></span>
      <span class="show"></span>
      <span class="title" aria-live="polite"></span>
      <span class="artist"></span>
      <span class="status" role="status"></span>
    </div>
    <canvas class="meter" role="img"></canvas>
    <div class="controls">
      <button class="play" type="button"></button>
      <span class="label"></span>
      <div class="volume"><button class="icon-btn mute" type="button"></button><input class="vol" type="range" min="0" max="100" step="1"></div>
      <span class="listeners"></span>
      <button class="icon-btn open-popup" type="button"></button>
      <button class="icon-btn collapse" type="button"></button>
    </div>
    <div class="failed"><span class="failed-text"></span><button class="retry" type="button"></button></div>
    <div class="hist-wrap"><h3></h3><ol class="history"></ol></div>
  </div>
</div>`

const FLOATING: PlayerForm[] = ['capsule', 'bar']

/** `<radio-player data-player="<id>">`: der Player eines Senders, alles im Shadow DOM. */
export class RadioPlayer extends HTMLElement {
  /** Adresse, von der die Player-Datei geladen wurde; dort liegen Einstellungen und Titel. */
  static base = typeof location !== 'undefined' ? location.origin : ''
  static observedAttributes = ['data-form']

  private shadow: ShadowRoot
  private cfg: PlayerConfig | null = null
  private data: NowPlayingData | null = null
  private stream: StreamPlayer | null = null
  private meter: Meter | null = null
  private feed: Feed | null = null
  private audio: HTMLAudioElement
  private dark: MediaQueryList | null = null
  private collapsed = false
  private muted = false
  private lastVolume = 0.8
  private readonly el: <T extends Element>(selector: string) => T

  constructor() {
    super()
    this.shadow = this.attachShadow({ mode: 'open' })
    this.shadow.innerHTML = `<style>${css}</style>${TEMPLATE}`
    this.el = <T extends Element>(selector: string): T => this.shadow.querySelector(selector) as T
    this.audio = new Audio()
    this.wire()
  }

  /** Einstellungen direkt setzen (Baukasten, Vorschau). */
  set config(config: PlayerConfig) {
    this.teardown()
    this.cfg = config
    this.setup()
  }

  get config(): PlayerConfig | null {
    return this.cfg
  }

  /** Titeldaten direkt setzen (Vorschau ohne Abfrage). */
  set nowPlaying(data: NowPlayingData) {
    this.data = data
    this.renderTrack()
  }

  get state(): PlaybackState {
    return this.stream?.state ?? 'idle'
  }

  connectedCallback(): void {
    if (this.cfg) { this.feed?.start(); return }
    const id = this.dataset.player
    if (id) void this.load(id)
  }

  disconnectedCallback(): void {
    this.feed?.stop()
    this.stream?.stop()
  }

  attributeChangedCallback(): void {
    if (this.cfg) this.applyLook()
  }

  private async load(id: string): Promise<void> {
    try {
      const response = await fetch(`${RadioPlayer.base}/player/${encodeURIComponent(id)}.json`, { credentials: 'omit' })
      if (!response.ok) throw new Error(String(response.status))
      this.config = (await response.json()) as PlayerConfig
    } catch {
      this.renderMissing()
    }
  }

  private form(): PlayerForm {
    const forced = this.dataset.form as PlayerForm | undefined
    return forced && ['bar', 'capsule', 'card', 'button', 'popup'].includes(forced) ? forced : (this.cfg?.options.form ?? 'capsule')
  }

  private setup(): void {
    const cfg = this.cfg
    if (!cfg) return
    const o = cfg.options
    const primary = (o.stream ? cfg.streams[o.stream] : null) ?? null
    const fallback = o.fallback_stream ? (cfg.streams[o.fallback_stream] ?? null) : null
    this.stream = new StreamPlayer(this.audio, this.withSite(primary), this.withSite(fallback), cfg.timing.retry_delays, (state) => this.renderState(state), cfg.timing.decode_retries ?? 0, o.hls && cfg.hls ? { ...cfg.hls, url: this.siteUrl(cfg.hls.url) } : null)
    const reduced = typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches
    this.meter = o.meter === 'off' ? null : new Meter(this.el<HTMLCanvasElement>('.meter'), o.meter, cfg.timing.meter_probe_ms, cfg.levels_url, cfg.timing.levels_poll_ms, () => this.dropAnalysis(), () => this.meterColor(), reduced)
    const stored = Number(safeStorage()?.getItem(this.volumeKey()) ?? NaN)
    this.lastVolume = Number.isFinite(stored) ? Math.min(1, Math.max(0, stored)) : o.volume / 100
    this.audio.volume = this.lastVolume
    this.el<HTMLInputElement>('.vol').value = String(Math.round(this.lastVolume * 100))
    if (o.theme === 'auto' && typeof matchMedia === 'function') {
      this.dark = matchMedia('(prefers-color-scheme: dark)')
      this.dark.addEventListener('change', this.onScheme)
    }
    this.applyLook()
    this.renderTrack()
    this.renderState('idle')
    // Erst nach dem Einhängen hat die Zeichenfläche eine Größe.
    requestAnimationFrame(() => this.meter?.idle())
    // Vorschau im Baukasten (data-preview) zeigt Beispieltitel und fragt nichts ab.
    if (this.form() !== 'button' && this.isConnected && !this.hasAttribute('data-preview')) {
      this.feed = new Feed(cfg.now_playing_url, cfg.timing.poll_seconds, (data) => { this.data = data; this.renderTrack() })
      this.feed.start()
    }
  }

  /** Webseite für die Statistik: die einbettende Seite; im eigenen Fenster die, die es geöffnet hat. */
  private site(): string {
    return this.form() === 'popup' ? (new URLSearchParams(location.search).get('site') ?? '') : location.hostname
  }

  private withSite(stream: StreamInfo | null): StreamInfo | null {
    return stream && { ...stream, url: this.siteUrl(stream.url) }
  }

  private siteUrl(address: string): string {
    const site = this.site()
    if (site === '') return address
    const url = new URL(address)
    url.searchParams.set('site', site)
    return url.toString()
  }

  private teardown(): void {
    this.feed?.stop()
    this.stream?.stop()
    this.meter?.stop()
    this.dark?.removeEventListener('change', this.onScheme)
    this.feed = null
    this.meter = null
  }

  private onScheme = (): void => this.applyLook()

  private volumeKey(): string {
    return `radio-player:${this.cfg?.id ?? 'default'}:volume`
  }

  /** Klanganalyse geht nicht: der Ton läuft über ein frisches Audio-Element ohne Analyse weiter. */
  private dropAnalysis(): void {
    const fresh = new Audio()
    fresh.volume = this.audio.volume
    fresh.muted = this.audio.muted
    this.audio = fresh
    this.stream?.replaceAudio(fresh)
  }

  private applyLook(): void {
    const cfg = this.cfg
    if (!cfg) return
    const o = cfg.options
    const root = this.el<HTMLElement>('.rp')
    const form = this.form()
    root.dataset.style = o.style
    root.dataset.form = form
    root.dataset.cover = o.cover ? 'on' : 'off'
    root.dataset.meter = o.meter
    root.dataset.history = o.history && (form === 'card' || form === 'popup') ? 'on' : 'off'
    const accent = o.accent
    root.style.setProperty('--rp-accent', accent)
    root.style.setProperty('--rp-on-accent', readableOn(accent))
    root.style.setProperty('--rp-offset', `${o.offset}px`)
    let theme: 'light' | 'dark' = o.theme === 'auto' ? (this.dark?.matches === false ? 'light' : 'dark') : o.theme
    if (o.background) {
      root.dataset.customBg = ''
      const onBg = readableOn(o.background)
      root.style.setProperty('--rp-bg', o.background)
      root.style.setProperty('--rp-on-bg', onBg)
      theme = onBg === '#ffffff' ? 'dark' : 'light'
    } else {
      delete root.dataset.customBg
    }
    if (o.style === 'station') theme = readableOn(accent) === '#ffffff' ? 'dark' : 'light'
    root.dataset.theme = theme

    // Schwebende Formen liegen fest über der Seite, in der gewählten Ecke.
    const floating = FLOATING.includes(form) && !this.hasAttribute('data-inline')
    this.toggleAttribute('data-floating', floating)
    const s = this.style
    for (const side of ['top', 'right', 'bottom', 'left', 'transform'] as const) s.removeProperty(side)
    if (floating) {
      const [v, h] = o.corner.split('-') as ['top' | 'bottom', 'left' | 'right' | 'center']
      const off = form === 'bar' ? '0px' : `${o.offset}px`
      s.setProperty(v, off)
      if (form === 'bar') { s.setProperty('left', '0px') }
      else if (h === 'center') { s.setProperty('left', '50%'); s.setProperty('transform', 'translateX(-50%)') }
      else s.setProperty(h, off)
    }
    this.el<HTMLElement>('.label').textContent = o.button_text
    this.renderTrack()
  }

  private meterColor(): string {
    const o = this.cfg?.options
    if (!o) return '#ffffff'
    if (o.style === 'console') return o.accent
    if (o.style === 'station') return readableOn(o.accent)
    return getComputedStyle(this.el<HTMLElement>('.rp')).getPropertyValue('--rp-text').trim() || '#ffffff'
  }

  private wire(): void {
    this.el<HTMLButtonElement>('.play').addEventListener('click', () => this.onPlay())
    this.el<HTMLButtonElement>('.retry').addEventListener('click', () => { this.stream?.toggle(); this.meter?.start() })
    this.el<HTMLButtonElement>('.open-popup').addEventListener('click', () => this.openPopup())
    this.el<HTMLButtonElement>('.collapse').addEventListener('click', () => this.setCollapsed(true))
    this.el<HTMLElement>('.art').addEventListener('click', () => { if (this.collapsed) this.setCollapsed(false) })
    this.el<HTMLElement>('.panel').addEventListener('click', (e) => {
      if (this.form() === 'button' && !(e.target as Element).closest('.play')) this.openPopup()
    })
    this.el<HTMLButtonElement>('.mute').addEventListener('click', () => this.setMuted(!this.muted))
    this.el<HTMLInputElement>('.vol').addEventListener('input', (e) => this.setVolume(Number((e.target as HTMLInputElement).value) / 100))
    this.shadow.addEventListener('keydown', (e) => this.onKey(e as KeyboardEvent))
    this.el<HTMLImageElement>('.cover').addEventListener('load', (e) => (e.target as HTMLElement).setAttribute('data-loaded', ''))
    this.el<HTMLImageElement>('.cover').addEventListener('error', (e) => { (e.target as HTMLElement).hidden = true; this.renderArt(true) })
  }

  private onKey(e: KeyboardEvent): void {
    const target = e.composedPath()[0] as HTMLElement | undefined
    if (target?.classList.contains('vol')) return
    if (e.key === 'ArrowUp' || e.key === 'ArrowDown') {
      e.preventDefault()
      this.setVolume(this.audio.volume + (e.key === 'ArrowUp' ? 0.05 : -0.05))
    } else if (e.key === 'm' || e.key === 'M') {
      this.setMuted(!this.muted)
    } else if (e.key === ' ' && target?.tagName !== 'BUTTON') {
      e.preventDefault()
      this.onPlay()
    }
  }

  private onPlay(): void {
    if (!this.cfg) return
    if (this.form() === 'button') { this.openPopup(); return }
    if (this.state === 'idle' || this.state === 'failed') {
      this.meter?.attach(this.audio)
      this.stream?.toggle()
      this.meter?.start()
    } else {
      this.stream?.stop()
      this.meter?.stop()
    }
  }

  private openPopup(): void {
    if (!this.cfg) return
    this.stream?.stop()
    const url = this.siteUrl(this.cfg.popup_url)
    const win = window.open(url, `radio-player-${this.cfg.id}`, 'popup,width=400,height=720')
    if (!win) location.href = url
  }

  private setCollapsed(on: boolean): void {
    this.collapsed = on
    this.el<HTMLElement>('.rp').toggleAttribute('data-collapsed', on)
    this.el<HTMLElement>('.art').setAttribute('aria-hidden', on ? 'false' : 'true')
    this.el<HTMLElement>('.art').setAttribute('role', on ? 'button' : 'presentation')
    this.el<HTMLElement>('.art').setAttribute('aria-label', on ? t.expand : '')
    this.el<HTMLElement>('.art').tabIndex = on ? 0 : -1
  }

  private setVolume(value: number): void {
    const v = Math.round(Math.min(1, Math.max(0, value)) * 100) / 100
    this.audio.volume = v
    this.lastVolume = v
    this.el<HTMLInputElement>('.vol').value = String(Math.round(v * 100))
    safeStorage()?.setItem(this.volumeKey(), String(v))
    if (v > 0 && this.muted) this.setMuted(false)
  }

  private setMuted(on: boolean): void {
    this.muted = on
    this.audio.muted = on
    const button = this.el<HTMLButtonElement>('.mute')
    button.innerHTML = on ? icons.muted : icons.volume
    button.setAttribute('aria-label', on ? t.unmute : t.mute)
    button.title = on ? t.unmute : t.mute
  }

  private renderState(state: PlaybackState): void {
    const root = this.el<HTMLElement>('.rp')
    root.dataset.state = state
    const play = this.el<HTMLButtonElement>('.play')
    const busy = state === 'loading' || state === 'retrying'
    play.innerHTML = state === 'playing' ? icons.pause : busy ? icons.loading : icons.play
    const label = this.form() === 'button' ? (this.cfg?.options.button_text ?? t.play) : state === 'playing' || busy ? t.pause : t.play
    play.setAttribute('aria-label', label)
    play.title = label
    this.el<HTMLElement>('.status').textContent = state === 'loading' ? t.loading : state === 'retrying' ? t.retrying : ''
    this.el<HTMLElement>('.failed-text').textContent = t.failed
    this.el<HTMLElement>('.retry').textContent = t.retry
    this.setMuted(this.muted)
    for (const [cls, text, icon] of [['.open-popup', t.popup, icons.popup], ['.collapse', t.collapse, icons.collapse]] as const) {
      const b = this.el<HTMLButtonElement>(cls)
      b.innerHTML = icon
      b.setAttribute('aria-label', text)
      b.title = text
    }
    this.el<HTMLInputElement>('.vol').setAttribute('aria-label', t.volume)
    this.el<HTMLElement>('.meter').setAttribute('aria-label', t.meter)
    if (state === 'retrying') this.meter?.fallBackToServer()
    if (state !== 'playing' && state !== 'loading') this.meter?.stop()
    if ('mediaSession' in navigator) navigator.mediaSession.playbackState = state === 'playing' ? 'playing' : state === 'idle' ? 'none' : 'paused'
    this.dispatchEvent(new CustomEvent('radio-player:state', { detail: { state }, bubbles: true, composed: true }))
  }

  private stationName(): string {
    return this.data?.station.name ?? this.cfg?.station.name ?? ''
  }

  private renderTrack(): void {
    if (!this.cfg) return
    const o = this.cfg.options
    const track = this.data?.track ?? null
    const name = this.stationName()
    // Karte und Fenster haben Platz für eine eigene Zeile; in Kapsel und Leiste steht die Sendung neben „Live“.
    const show = this.runningShow()
    const ownLine = !!show && ['card', 'popup'].includes(this.form())
    this.el<HTMLElement>('.ey').textContent = `${t.live} · ${show && !ownLine ? show.name : name}`
    this.el<HTMLElement>('.show').textContent = show && ownLine ? t.show(show.name, clock(show.end)) : ''
    this.el<HTMLElement>('.title').textContent = track?.title || name
    this.el<HTMLElement>('.artist').textContent = track ? (track.artist ?? '') : (this.form() === 'popup' ? '' : t.nowPlaying(name))
    this.el<HTMLElement>('.sname').textContent = name
    const headLogo = this.el<HTMLImageElement>('.shead-logo')
    const logoUrl = this.data?.station.logo_url ?? this.cfg.station.logo_url
    headLogo.hidden = !logoUrl
    if (logoUrl) headLogo.src = logoUrl
    const listeners = this.data?.listeners
    this.el<HTMLElement>('.listeners').textContent = o.listeners && typeof listeners === 'number' ? t.listeners(listeners) : ''
    this.renderArt(false)
    this.renderHistory()
    this.updateMediaSession(track)
  }

  private runningShow(): Show | null {
    const show = this.data?.show
    return this.cfg?.options.show !== false && typeof show?.name === 'string' && typeof show.end === 'string' ? show : null
  }

  private renderArt(coverFailed: boolean): void {
    if (!this.cfg) return
    const o = this.cfg.options
    const track = this.data?.track ?? null
    const cover = this.el<HTMLImageElement>('.cover')
    const logo = this.el<HTMLImageElement>('.logo')
    const mono = this.el<HTMLElement>('.mono')
    const root = this.el<HTMLElement>('.rp')
    const coverUrl = o.cover && !coverFailed ? (track?.cover_url ?? null) : null
    const logoUrl = this.data?.station.logo_url ?? this.cfg.station.logo_url
    if (coverUrl) {
      if (cover.getAttribute('src') !== coverUrl) { cover.removeAttribute('data-loaded'); cover.src = coverUrl }
      cover.hidden = false
      root.style.setProperty('--rp-cover', `url("${coverUrl.replace(/["\\\n\r]/g, encodeURIComponent)}")`)
    } else {
      cover.hidden = true
      root.style.removeProperty('--rp-cover')
    }
    const showLogo = !coverUrl && o.logo && !!logoUrl
    logo.hidden = !showLogo
    if (showLogo && logoUrl) logo.src = logoUrl
    mono.textContent = !coverUrl && !showLogo ? initials(this.stationName()) : ''
  }

  private renderHistory(): void {
    const list = this.el<HTMLOListElement>('.history')
    const wrap = this.el<HTMLElement>('.hist-wrap')
    const items = (this.data?.history ?? []).slice(0, this.cfg?.options.history_length ?? 5)
    wrap.hidden = items.length === 0
    this.el<HTMLElement>('.hist-wrap h3').textContent = t.history
    list.replaceChildren(...items.map((item) => this.historyItem(item)))
  }

  private historyItem(item: Track): HTMLLIElement {
    const li = document.createElement('li')
    const art = document.createElement('span')
    art.className = 'hart'
    if (this.cfg?.options.cover && item.cover_url) {
      const img = document.createElement('img')
      img.alt = ''
      img.loading = 'lazy'
      img.src = item.cover_url
      art.append(img)
    }
    const text = document.createElement('span')
    const title = document.createElement('span')
    title.className = 'ht'
    title.textContent = item.title
    const meta = document.createElement('span')
    meta.className = 'ha'
    const time = document.createElement('time')
    time.dateTime = item.started_at
    time.textContent = clock(item.started_at)
    meta.append(time, document.createTextNode(item.artist ? ` · ${item.artist}` : ''))
    text.append(title, document.createElement('br'), meta)
    li.append(art, text)
    return li
  }

  private updateMediaSession(track: Track | null): void {
    if (!('mediaSession' in navigator) || typeof MediaMetadata === 'undefined') return
    const name = this.stationName()
    const artwork = track?.cover_url && this.cfg?.options.cover ? [{ src: track.cover_url, sizes: '600x600' }] : this.cfg?.station.logo_url ? [{ src: this.cfg.station.logo_url }] : []
    navigator.mediaSession.metadata = new MediaMetadata({ title: track?.title || name, artist: track?.artist ?? '', album: name, artwork })
    navigator.mediaSession.setActionHandler('play', () => { if (this.state === 'idle' || this.state === 'failed') this.onPlay() })
    navigator.mediaSession.setActionHandler('pause', () => { if (this.state !== 'idle') this.onPlay() })
    navigator.mediaSession.setActionHandler('stop', () => { this.stream?.stop() })
  }

  /** Player gibt es nicht (mehr): ein schlichter Link auf die Hörer-Adresse. */
  private renderMissing(): void {
    this.shadow.innerHTML = `<style>${css}</style><p class="rp" data-theme="light" style="font-size:14px;margin:0"><a class="missing"></a> <span class="hint"></span></p>`
    const link = this.shadow.querySelector('a') as HTMLAnchorElement
    link.textContent = t.missing
    link.href = RadioPlayer.base
    link.rel = 'noopener'
    ;(this.shadow.querySelector('.hint') as HTMLElement).textContent = t.missingHint
  }
}

/** Uhrzeit in der Zeitzone des Hörers. */
function clock(iso: string): string {
  return new Date(iso).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })
}

function initials(name: string): string {
  const words = name.replace(/[^\p{L}\p{N} ]/gu, ' ').split(/\s+/).filter(Boolean)
  return words.slice(0, 2).map((w) => w[0]?.toUpperCase() ?? '').join('') || '♪'
}

function safeStorage(): Storage | null {
  try {
    return typeof localStorage === 'undefined' ? null : localStorage
  } catch {
    return null
  }
}
