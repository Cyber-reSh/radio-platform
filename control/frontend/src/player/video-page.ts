// Seite mit dem Bild eines Senders (/player/video auf seiner Hörer-Adresse). Die Seite nennt in data-Attributen die
// Hauptliste, das Stück mit hls.js und die Pause bis zum nächsten Versuch; hier steht der Ablauf: nachfragen, ob der
// Sender überträgt, das Bild starten und nach einem Abbruch von selbst wieder nachfragen. Solange das Bild läuft,
// prüft die Seite im Abstand der Pause, ob es weiterläuft: Ein stehendes Bild beginnt wieder mit der Nachfrage.
// Bricht ein Bild ab, bevor es einmal weitergelaufen ist, wartet die Seite die Pause ab, bevor sie es neu startet.
// Das Bild spielt hls.js; nur Browser der genannten Hersteller (Vorgabe Apple) spielen mit ihrem eigenen HLS.
import { HLS_ERROR, HLS_MEDIA_ERROR, NATIVE_HLS_TYPE, loadHlsLibrary } from './hls'
import type { HlsErrorData, HlsLike, HlsStatic } from './hls'

export const OFFLINE_TEXT = 'Der Sender überträgt gerade kein Bild. Die Seite fragt von selbst wieder nach.'
export const LOAD_ERROR_TEXT = 'Das Bild lässt sich gerade nicht laden. Prüfe deine Internetverbindung; die Seite versucht es von selbst wieder.'
export const RESTART_TEXT = 'Das Bild ließ sich gerade nicht starten. Die Seite versucht es von selbst wieder.'
export const UNSUPPORTED_TEXT = 'Dieser Browser kann das Bild nicht abspielen. Öffne die Seite in einem aktuellen Browser.'
/** Pause bis zum nächsten Versuch, wenn die Seite keine brauchbare nennt. */
export const DEFAULT_RETRY_SECONDS = 15
/** Hersteller, deren Browser mit eigenem HLS spielen, wenn die Seite keine Liste nennt. */
export const DEFAULT_NATIVE_VENDORS = ['Apple']
const RETRY_MIN_SECONDS = 5
const RETRY_MAX_SECONDS = 300

export interface VideoPageConfig {
  source: string
  hlsScript: string
  hlsIntegrity: string
  retrySeconds: number
  /** Browser, deren Herstellerangabe einen dieser Einträge enthält, spielen mit ihrem eigenen HLS. */
  nativeVendors: string[]
}

export interface VideoPageDeps {
  fetch: (url: string) => Promise<{ ok: boolean; status: number }>
  library: (config: VideoPageConfig) => Promise<HlsStatic>
  later: (run: () => void, seconds: number) => unknown
  cancel: (handle: unknown) => void
  every: (run: () => void, seconds: number) => unknown
  cancelEvery: (handle: unknown) => void
  /** Herstellerangabe des Browsers (navigator.vendor). */
  vendor: () => string
}

/** Liest die Angaben der Seite; null, wenn die Hauptliste fehlt. */
export function readConfig(stage: HTMLElement): VideoPageConfig | null {
  const source = stage.dataset.source ?? ''
  if (!source) return null
  const retry = Number(stage.dataset.retrySeconds)
  const vendors = stage.dataset.nativeVendors
  return {
    source,
    hlsScript: stage.dataset.hlsScript ?? '',
    hlsIntegrity: stage.dataset.hlsIntegrity ?? '',
    retrySeconds: Number.isInteger(retry) && retry >= RETRY_MIN_SECONDS && retry <= RETRY_MAX_SECONDS ? retry : DEFAULT_RETRY_SECONDS,
    nativeVendors: vendors === undefined ? DEFAULT_NATIVE_VENDORS : vendors.split('|').filter((entry) => entry !== ''),
  }
}

const browserDeps: VideoPageDeps = {
  fetch: (url) => fetch(url, { cache: 'no-store' }),
  library: (config) => loadHlsLibrary({ url: config.source, script_url: config.hlsScript, script_integrity: config.hlsIntegrity, max_errors: 0 }),
  later: (run, seconds) => window.setTimeout(run, seconds * 1000),
  cancel: (handle) => window.clearTimeout(handle as number),
  every: (run, seconds) => window.setInterval(run, seconds * 1000),
  cancelEvery: (handle) => window.clearInterval(handle as number),
  vendor: () => navigator.vendor ?? '',
}

/**
 * Startet die Seite: Solange der Sender kein Bild schickt, steht der Grund da, und die Seite fragt nach der Pause
 * erneut. Läuft das Bild und bricht ab, beginnt sie wieder mit der Nachfrage. Gibt eine Funktion zum Anhalten zurück.
 */
export function startVideoPage(stage: HTMLElement, deps: VideoPageDeps = browserDeps): () => void {
  const video = stage.querySelector('video')
  const status = stage.querySelector<HTMLElement>('[role="status"]')
  const config = readConfig(stage)
  if (!video || !status || !config) return () => {}
  let hls: HlsLike | null = null
  let timer: unknown = null
  let check: unknown = null
  // Wahr, bis die Prüfung das Bild seit dem letzten Start einmal hat weiterlaufen sehen.
  let fresh = true
  let stopped = false

  const show = (text: string | null): void => {
    status.textContent = text ?? ''
    status.hidden = text === null
    video.hidden = text !== null
  }
  const release = (): void => {
    deps.cancelEvery(check)
    check = null
    hls?.destroy()
    hls = null
    // Erst load() gibt die alte Adresse frei: Ohne es spielt ein Browser mit eigenem HLS sie im Hintergrund weiter und
    // fragt ihre Liste ab, auch während die Seite sagt, dass der Sender nicht überträgt.
    if (video.hasAttribute('src')) {
      video.removeAttribute('src')
      video.load()
    }
  }
  const retry = (text: string): void => {
    release()
    show(text)
    if (stopped) return
    deps.cancel(timer)
    timer = deps.later(() => void probe(), config.retrySeconds)
  }
  // Browser mit eigenem HLS melden das Ende einer Übertragung nicht, und auch hls.js kann hängen bleiben: Steht das
  // Bild bei zwei Prüfungen an derselben Stelle, obwohl es laufen soll, beginnt die Seite wieder mit der Nachfrage.
  const watch = (): void => {
    let seen: number | null = null
    deps.cancelEvery(check)
    check = deps.every(() => {
      if (!video.paused && !video.ended && video.currentTime === seen) {
        void probe(true)
        return
      }
      if (seen !== null && video.currentTime !== seen) fresh = false
      seen = video.currentTime
    }, config.retrySeconds)
  }
  const playNative = (): void => {
    video.src = config.source
    void video.play().catch(() => {})
    watch()
  }
  // Safari spielt HLS selbst am besten. Chrome kann es seit Version 142 auch, meldet aber das Ende einer Übertragung
  // nicht und bricht bei einer frischen Liste mit zwei Segmenten ab; dort und überall sonst spielt hls.js, wenn es
  // läuft. Das HLS des Browsers bleibt der Weg für alle, bei denen hls.js fehlt.
  const play = async (): Promise<void> => {
    fresh = true
    show(null)
    const native = video.canPlayType(NATIVE_HLS_TYPE) !== ''
    const vendor = deps.vendor()
    if (native && config.nativeVendors.some((entry) => vendor.includes(entry))) {
      playNative()
      return
    }
    let Library: HlsStatic | null = null
    try {
      Library = await deps.library(config)
    } catch {
      if (!native) {
        retry(LOAD_ERROR_TEXT)
        return
      }
    }
    if (stopped) return
    if (!Library?.isSupported()) {
      if (native) {
        playNative()
        return
      }
      release()
      show(UNSUPPORTED_TEXT)
      return
    }
    // Ohne Metadaten-Spur: hls.js lädt für sie eine data:-Adresse, die die Seite nicht freigibt. Das Bild braucht sie nicht.
    hls = new Library({ enableID3MetadataCues: false, enableEmsgMetadataCues: false, enableDateRangeMetadataCues: false })
    hls.on(HLS_ERROR, (_event: string, data: HlsErrorData) => {
      if (!data.fatal) return
      // Ein Fehler im Bild lässt sich oft im laufenden Betrieb beheben; alles andere beginnt mit der Nachfrage neu.
      if (data.type === HLS_MEDIA_ERROR) hls?.recoverMediaError()
      else void probe(true)
    })
    hls.loadSource(config.source)
    hls.attachMedia(video)
    void video.play().catch(() => {})
    watch()
  }
  // `aborted` heißt: Ein Bild brach ab oder blieb stehen. Lief es seit seinem Start noch nie weiter, obwohl der Sender
  // überträgt, startet es erst nach der Pause neu. Sonst begänne die Seite mehrmals je Sekunde von vorn, solange der
  // Fehler anhält (gemessen mit dem HLS von Chrome an einer frischen Liste mit zwei Segmenten).
  async function probe(aborted = false): Promise<void> {
    if (stopped) return
    const paced = aborted && fresh
    release()
    let answer: { ok: boolean; status: number }
    try {
      answer = await deps.fetch(config!.source)
    } catch {
      retry(LOAD_ERROR_TEXT)
      return
    }
    if (stopped) return
    if (!answer.ok) retry(answer.status === 404 ? OFFLINE_TEXT : LOAD_ERROR_TEXT)
    else if (paced) retry(RESTART_TEXT)
    else await play()
  }

  // Safari und iOS spielen HLS selbst und melden einen Abbruch am Element.
  video.addEventListener('error', () => {
    if (!hls && video.hasAttribute('src')) void probe(true)
  })
  void probe()

  return () => {
    stopped = true
    deps.cancel(timer)
    release()
  }
}

const stage = typeof document === 'undefined' ? null : document.getElementById('stage')
if (stage) startVideoPage(stage)
