// Die kleine Fassung von hls.js bringt keine eigenen Typen mit; sie hat dieselbe Klasse wie die große.
declare module 'hls.js/light' {
  import Hls from 'hls.js'
  export default Hls
}
