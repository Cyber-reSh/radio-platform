//! Zerlegt eine Stille-Datei in ihre Frames (MP3 oder AAC im ADTS-Rahmen) samt Dauer je Frame. Der Speiser
//! sendet ganze Frames im Takt ihrer Dauer; so bleibt die Ausweich-Quelle in Echtzeit und jeder Wechsel
//! beginnt an einer Frame-Grenze.

use std::fmt;
use std::time::Duration;

/// So viele Frames braucht eine Datei mindestens, damit sie als Schleife taugt.
pub const MIN_FRAMES: usize = 8;

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub enum Codec {
    Mp3,
    Aac,
}

impl Codec {
    /// Codec zum Inhaltstyp eines Mounts; `None` für Typen, die der Speiser nicht zerlegen kann.
    pub fn from_content_type(content_type: &str) -> Option<Self> {
        match content_type {
            "audio/mpeg" => Some(Self::Mp3),
            "audio/aac" | "audio/aacp" => Some(Self::Aac),
            _ => None,
        }
    }

    fn label(self) -> &'static str {
        match self {
            Self::Mp3 => "MP3",
            Self::Aac => "AAC",
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
struct Frame {
    start: usize,
    end: usize,
    nanos: u64,
}

#[derive(Debug, PartialEq, Eq)]
pub struct FrameError(pub String);

impl fmt::Display for FrameError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.0)
    }
}

impl std::error::Error for FrameError {}

#[derive(Debug)]
pub struct Track {
    data: Vec<u8>,
    frames: Vec<Frame>,
    nanos: u64,
}

impl Track {
    pub fn parse(codec: Codec, data: Vec<u8>) -> Result<Self, FrameError> {
        let header: fn(&[u8]) -> Option<Header> = match codec {
            Codec::Mp3 => mp3_header,
            Codec::Aac => adts_header,
        };
        let start = first_frame(&data, header).ok_or_else(|| {
            FrameError(format!(
                "Die Datei enthält keine zwei aufeinanderfolgenden {}-Frames.",
                codec.label()
            ))
        })?;
        let mut frames = Vec::new();
        let mut rate = None;
        let mut at = start;
        while let Some(info) = header(&data[at..]) {
            // Ein Wechsel der Abtastrate mitten in der Datei wäre ein anderer Strom; dort endet die Schleife.
            if *rate.get_or_insert(info.rate) != info.rate || at + info.len > data.len() {
                break;
            }
            frames.push(Frame {
                start: at,
                end: at + info.len,
                nanos: u64::from(info.samples) * 1_000_000_000 / u64::from(info.rate),
            });
            at += info.len;
        }
        if frames.len() < MIN_FRAMES {
            return Err(FrameError(format!(
                "Die Datei enthält nur {} vollständige {}-Frames, gebraucht werden mindestens {MIN_FRAMES}.",
                frames.len(),
                codec.label()
            )));
        }
        let nanos = frames.iter().map(|f| f.nanos).sum();
        Ok(Self {
            data,
            frames,
            nanos,
        })
    }

    pub fn frame_count(&self) -> usize {
        self.frames.len()
    }

    pub fn duration(&self) -> Duration {
        Duration::from_nanos(self.nanos)
    }

    /// Bytes aller Frames, ohne Kopf (ID3) und Rest der Datei.
    pub fn audio_bytes(&self) -> usize {
        self.frames.iter().map(|f| f.end - f.start).sum()
    }

    /// Bytes und Dauer in Nanosekunden des Frames `index`.
    pub fn frame(&self, index: usize) -> (&[u8], u64) {
        let frame = self.frames[index];
        (&self.data[frame.start..frame.end], frame.nanos)
    }
}

struct Header {
    len: usize,
    samples: u32,
    rate: u32,
}

/// Erster Frame, dem direkt ein zweiter folgt. Ein ID3v2-Kopf am Anfang wird übersprungen; zufällige
/// Sync-Muster in anderen Daten bestehen die Probe mit dem zweiten Frame nicht.
fn first_frame(data: &[u8], header: fn(&[u8]) -> Option<Header>) -> Option<usize> {
    let from = id3v2_len(data).min(data.len());
    (from..data.len()).find(|&at| {
        header(&data[at..]).is_some_and(|first| {
            data.len() > at + first.len && header(&data[at + first.len..]).is_some()
        })
    })
}

/// Länge eines ID3v2-Kopfs am Dateianfang (ffmpeg schreibt ihn vor MP3), sonst 0.
fn id3v2_len(data: &[u8]) -> usize {
    if data.len() < 10 || &data[..3] != b"ID3" || data[6..10].iter().any(|b| b & 0x80 != 0) {
        return 0;
    }
    let size = data[6..10]
        .iter()
        .fold(0usize, |size, b| (size << 7) | usize::from(*b));
    let footer = if data[5] & 0x10 != 0 { 10 } else { 0 };
    10 + size + footer
}

const MP3_BITRATES_V1: [u32; 15] = [
    0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320,
];
const MP3_BITRATES_V2: [u32; 15] = [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160];

/// Kopf eines MPEG-Audio-Frames der Schicht III (MPEG 1, 2 und 2.5).
fn mp3_header(data: &[u8]) -> Option<Header> {
    if data.len() < 4 || data[0] != 0xFF || data[1] & 0xE0 != 0xE0 {
        return None;
    }
    let version = (data[1] >> 3) & 0b11;
    let layer = (data[1] >> 1) & 0b11;
    let bitrate_index = usize::from(data[2] >> 4);
    let rate_index = usize::from((data[2] >> 2) & 0b11);
    let padding = usize::from((data[2] >> 1) & 1);
    if version == 0b01
        || layer != 0b01
        || bitrate_index == 0
        || bitrate_index == 15
        || rate_index == 3
    {
        return None;
    }
    let mpeg1 = version == 0b11;
    let rate = [44_100u32, 48_000, 32_000][rate_index]
        >> match version {
            0b11 => 0,
            0b10 => 1,
            _ => 2,
        };
    let bitrate = if mpeg1 {
        MP3_BITRATES_V1
    } else {
        MP3_BITRATES_V2
    }[bitrate_index];
    let samples = if mpeg1 { 1152 } else { 576 };
    let len = (samples / 8 * bitrate * 1000 / rate) as usize + padding;
    Some(Header { len, samples, rate })
}

const ADTS_RATES: [u32; 13] = [
    96_000, 88_200, 64_000, 48_000, 44_100, 32_000, 24_000, 22_050, 16_000, 12_000, 11_025, 8_000,
    7_350,
];

/// Kopf eines ADTS-Frames. Bei HE-AAC nennt er die Abtastrate des Kerns; 1024 Abtastwerte je Block ergeben
/// damit die richtige Dauer.
fn adts_header(data: &[u8]) -> Option<Header> {
    if data.len() < 7 || data[0] != 0xFF || data[1] & 0xF6 != 0xF0 {
        return None;
    }
    let rate = *ADTS_RATES.get(usize::from((data[2] >> 2) & 0x0F))?;
    let len = (usize::from(data[3] & 0b11) << 11)
        | (usize::from(data[4]) << 3)
        | usize::from(data[5] >> 5);
    let blocks = u32::from(data[6] & 0b11) + 1;
    let header_len = if data[1] & 1 == 1 { 7 } else { 9 };
    if len < header_len {
        return None;
    }
    Some(Header {
        len,
        samples: 1024 * blocks,
        rate,
    })
}

/// Bausteine für Tests: gültige Frames mit beliebigem Inhalt.
#[cfg(test)]
pub mod sample {
    /// MPEG-1-Schicht-III-Frame, 128 kbit/s, 44,1 kHz, 417 Byte (ohne Füllbyte).
    pub fn mp3_frame() -> Vec<u8> {
        let mut frame = vec![0u8; 417];
        frame[..4].copy_from_slice(&[0xFF, 0xFB, 0x90, 0x64]);
        frame
    }

    /// ADTS-Frame mit einem Block; `rate_index` 4 steht für 44,1 kHz, 7 für 22,05 kHz.
    pub fn adts_frame(rate_index: u8, len: usize) -> Vec<u8> {
        let mut frame = vec![0u8; len];
        frame[0] = 0xFF;
        frame[1] = 0xF1;
        frame[2] = 0x40 | (rate_index << 2);
        frame[3] = 0x80 | ((len >> 11) as u8 & 0b11);
        frame[4] = (len >> 3) as u8;
        frame[5] = ((len & 0b111) as u8) << 5 | 0x1F;
        frame[6] = 0xFC;
        frame
    }
}

#[cfg(test)]
mod tests {
    use super::sample::{adts_frame, mp3_frame};
    use super::*;

    fn repeat(frame: &[u8], count: usize) -> Vec<u8> {
        frame.repeat(count)
    }

    #[test]
    fn mp3_frames_have_length_and_duration_from_the_header() {
        let track = Track::parse(Codec::Mp3, repeat(&mp3_frame(), 20)).unwrap();
        assert_eq!(track.frame_count(), 20);
        assert_eq!(track.audio_bytes(), 20 * 417);
        let (bytes, nanos) = track.frame(0);
        assert_eq!(bytes.len(), 417);
        // 1152 Abtastwerte bei 44,1 kHz.
        assert_eq!(nanos, 26_122_448);
        assert_eq!(track.duration(), Duration::from_nanos(20 * 26_122_448));
    }

    #[test]
    fn mp3_padding_bit_adds_one_byte() {
        let mut padded = mp3_frame();
        padded[2] |= 0b10;
        padded.push(0);
        let mut data = repeat(&mp3_frame(), 5);
        data.extend_from_slice(&padded);
        data.extend_from_slice(&repeat(&mp3_frame(), 5));
        let track = Track::parse(Codec::Mp3, data).unwrap();
        assert_eq!(track.frame_count(), 11);
        assert_eq!(track.frame(5).0.len(), 418);
        assert_eq!(track.frame(6).0.len(), 417);
    }

    #[test]
    fn mpeg2_layer3_frames_are_half_as_long() {
        // MPEG 2, Schicht III, 64 kbit/s, 22,05 kHz: 576 Abtastwerte, 208 Byte.
        let mut frame = vec![0u8; 208];
        frame[..4].copy_from_slice(&[0xFF, 0xF3, 0x80, 0x64]);
        let track = Track::parse(Codec::Mp3, repeat(&frame, 10)).unwrap();
        assert_eq!(track.frame_count(), 10);
        assert_eq!(track.frame(0).1, 26_122_448);
    }

    #[test]
    fn id3v2_header_and_trailing_bytes_are_left_out() {
        // ID3v2.4 mit 300 Byte Inhalt; im Inhalt steht ein Sync-Muster, das kein Frame ist.
        let mut data = vec![b'I', b'D', b'3', 4, 0, 0, 0, 0, 0x02, 0x2C];
        let mut tag = vec![0u8; 300];
        tag[10..14].copy_from_slice(&[0xFF, 0xFB, 0x90, 0x64]);
        data.extend_from_slice(&tag);
        data.extend_from_slice(&repeat(&mp3_frame(), 12));
        data.extend_from_slice(b"TAG ein alter ID3v1-Block am Ende");
        let track = Track::parse(Codec::Mp3, data).unwrap();
        assert_eq!(track.frame_count(), 12);
        assert_eq!(&track.frame(0).0[..4], &[0xFF, 0xFB, 0x90, 0x64]);
        assert_eq!(track.audio_bytes(), 12 * 417);
    }

    #[test]
    fn incomplete_last_frame_is_dropped() {
        let mut data = repeat(&mp3_frame(), 9);
        data.extend_from_slice(&mp3_frame()[..200]);
        let track = Track::parse(Codec::Mp3, data).unwrap();
        assert_eq!(track.frame_count(), 9);
    }

    #[test]
    fn adts_frames_use_the_core_sample_rate() {
        let lc = Track::parse(Codec::Aac, repeat(&adts_frame(4, 371), 30)).unwrap();
        assert_eq!(lc.frame_count(), 30);
        assert_eq!(lc.frame(0).0.len(), 371);
        // 1024 Abtastwerte bei 44,1 kHz.
        assert_eq!(lc.frame(0).1, 23_219_954);

        // HE-AAC: Der Kopf nennt 22,05 kHz, ein Frame dauert doppelt so lang.
        let he = Track::parse(Codec::Aac, repeat(&adts_frame(7, 279), 30)).unwrap();
        assert_eq!(he.frame(0).1, 46_439_909);
    }

    #[test]
    fn adts_length_spans_all_thirteen_bits() {
        let track = Track::parse(Codec::Aac, repeat(&adts_frame(4, 2500), 8)).unwrap();
        assert_eq!(track.frame(7).0.len(), 2500);
    }

    #[test]
    fn a_change_of_sample_rate_ends_the_loop() {
        let mut data = repeat(&adts_frame(4, 100), 10);
        data.extend_from_slice(&repeat(&adts_frame(7, 100), 10));
        let track = Track::parse(Codec::Aac, data).unwrap();
        assert_eq!(track.frame_count(), 10);
    }

    #[test]
    fn files_without_enough_frames_are_rejected_with_a_reason() {
        let err = Track::parse(Codec::Mp3, repeat(&mp3_frame(), MIN_FRAMES - 1)).unwrap_err();
        assert_eq!(
            err.to_string(),
            "Die Datei enthält nur 7 vollständige MP3-Frames, gebraucht werden mindestens 8."
        );
        let err = Track::parse(Codec::Aac, vec![0u8; 4096]).unwrap_err();
        assert_eq!(
            err.to_string(),
            "Die Datei enthält keine zwei aufeinanderfolgenden AAC-Frames."
        );
        // MP3-Daten sind kein ADTS: Der falsche Codec fällt auf.
        assert!(Track::parse(Codec::Aac, repeat(&mp3_frame(), 20)).is_err());
        assert!(Track::parse(Codec::Mp3, Vec::new()).is_err());
    }

    #[test]
    fn content_types_map_to_codecs() {
        assert_eq!(Codec::from_content_type("audio/mpeg"), Some(Codec::Mp3));
        assert_eq!(Codec::from_content_type("audio/aac"), Some(Codec::Aac));
        assert_eq!(Codec::from_content_type("audio/aacp"), Some(Codec::Aac));
        assert_eq!(Codec::from_content_type("audio/ogg"), None);
    }
}
