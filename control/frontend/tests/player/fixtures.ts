import type { NowPlayingData, PlayerConfig, PlayerOptions } from '../../src/player/types'

export function config(options: Partial<PlayerOptions> = {}): PlayerConfig {
  return {
    id: '0190a0b0-0000-7000-8000-000000000001',
    version: '0.9.0',
    base_url: 'https://visador.out.radio.test',
    popup_url: 'https://visador.out.radio.test/player/0190a0b0-0000-7000-8000-000000000001',
    now_playing_url: 'https://visador.out.radio.test/now-playing.json?player=0190a0b0-0000-7000-8000-000000000001',
    levels_url: 'https://visador.out.radio.test/now-playing/levels.json',
    station: { name: 'Visador Radio', logo_url: null },
    options: {
      style: 'glass', form: 'card', corner: 'bottom-right', offset: 16, theme: 'dark', accent: '#ff375f', background: null,
      logo: true, cover: true, meter: 'level', history: true, history_length: 5, listeners: false, volume: 80,
      stream: 'aac-high', fallback_stream: 'mp3', button_text: 'Live hören', host: null, show: true, hls: false, ...options,
    },
    streams: {
      'aac-high': { url: 'https://visador.out.radio.test/aac-high?src=hlsports', type: 'audio/aac' },
      mp3: { url: 'https://visador.out.radio.test/mp3?src=hlsports', type: 'audio/mpeg' },
    },
    timing: { poll_seconds: 10, retry_delays: [1, 2], meter_probe_ms: 1500, levels_poll_ms: 500 },
  }
}

export const playing: NowPlayingData = {
  station: { name: 'Visador Radio', color: null, logo_url: null },
  live: true,
  track: { artist: 'Fleetwood Mac', title: 'Dreams', cover_url: 'https://img.example/dreams.jpg', started_at: '2026-12-19T21:04:00+01:00' },
  history: [{ artist: 'The Weeknd', title: 'Blinding Lights', cover_url: null, started_at: '2026-12-19T20:56:00+01:00' }],
  listeners: 1284,
}
