// Eigenes Stück für Browser ohne eigenes HLS: hls.js in der kleinen Fassung (ohne Untertitel, Tonspurwahl und DRM).
// player.js lädt es bei Bedarf und findet die Klasse unter window.RadioPlayerHls.
import Hls from 'hls.js/light'

window.RadioPlayerHls = Hls as unknown as NonNullable<Window['RadioPlayerHls']>
