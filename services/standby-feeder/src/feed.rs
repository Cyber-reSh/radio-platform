//! Takt einer Ausweich-Quelle: gibt die Frames einer Stille-Datei in der Geschwindigkeit ab, in der sie
//! abgespielt werden, und beginnt am Ende wieder von vorn.

use crate::frames::Track;
use std::time::Duration;

#[derive(Debug, Default)]
pub struct Pacer {
    next: usize,
    sent_nanos: u64,
}

impl Pacer {
    pub fn new() -> Self {
        Self::default()
    }

    /// Hängt alle Frames an `out`, die `elapsed` nach dem Start fällig sind, und liefert ihre Zahl. Gesendet
    /// wird `lead` voraus, damit Icecast über kurze Pausen des Speisers hinweg Ton hat. Liegt der Speiser mehr
    /// als `max_lag` zurück (der Prozess stand still), setzt er neu auf und holt die Lücke nicht nach.
    pub fn due(
        &mut self,
        track: &Track,
        elapsed: Duration,
        lead: Duration,
        max_lag: Duration,
        out: &mut Vec<u8>,
    ) -> usize {
        let now = nanos(elapsed);
        let target = now.saturating_add(nanos(lead));
        if target.saturating_sub(self.sent_nanos) > nanos(lead).saturating_add(nanos(max_lag)) {
            self.sent_nanos = now;
        }
        let mut count = 0;
        while self.sent_nanos < target {
            let (bytes, frame_nanos) = track.frame(self.next);
            out.extend_from_slice(bytes);
            self.sent_nanos += frame_nanos;
            self.next = (self.next + 1) % track.frame_count();
            count += 1;
        }
        count
    }
}

fn nanos(duration: Duration) -> u64 {
    u64::try_from(duration.as_nanos()).unwrap_or(u64::MAX)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::frames::sample::{adts_frame, mp3_frame};
    use crate::frames::Codec;

    const LEAD: Duration = Duration::from_millis(300);
    const MAX_LAG: Duration = Duration::from_secs(2);
    const MP3_FRAME_NANOS: u64 = 26_122_448;

    fn mp3_track(frames: usize) -> Track {
        Track::parse(Codec::Mp3, mp3_frame().repeat(frames)).unwrap()
    }

    #[test]
    fn the_first_call_sends_the_lead() {
        let track = mp3_track(40);
        let mut pacer = Pacer::new();
        let mut out = Vec::new();
        // 300 ms Vorlauf: Der zwölfte Frame überschreitet die Marke (11 Frames sind 287 ms).
        assert_eq!(
            pacer.due(&track, Duration::ZERO, LEAD, MAX_LAG, &mut out),
            12
        );
        assert_eq!(out.len(), 12 * 417);
        out.clear();
        assert_eq!(
            pacer.due(&track, Duration::ZERO, LEAD, MAX_LAG, &mut out),
            0
        );
        assert!(out.is_empty());
    }

    #[test]
    fn ten_seconds_send_ten_seconds_of_audio() {
        let track = mp3_track(40);
        let mut pacer = Pacer::new();
        let mut out = Vec::new();
        let mut frames = 0;
        for tick in 0..=200u64 {
            frames += pacer.due(
                &track,
                Duration::from_millis(tick * 50),
                LEAD,
                MAX_LAG,
                &mut out,
            );
        }
        let sent = frames as u64 * MP3_FRAME_NANOS;
        let target = 10_300_000_000u64;
        assert!(sent >= target, "{sent}");
        assert!(sent < target + MP3_FRAME_NANOS, "{sent}");
        assert_eq!(out.len(), frames * 417);
        // 128 kbit/s: 16 000 Byte je Sekunde, hier über 10,3 s.
        assert!((164_000..=165_500).contains(&out.len()), "{}", out.len());
    }

    #[test]
    fn other_lead_values_change_the_first_burst() {
        let track = mp3_track(40);
        let mut out = Vec::new();
        assert_eq!(
            Pacer::new().due(&track, Duration::ZERO, Duration::ZERO, MAX_LAG, &mut out),
            0
        );
        assert_eq!(
            Pacer::new().due(
                &track,
                Duration::ZERO,
                Duration::from_secs(1),
                MAX_LAG,
                &mut out
            ),
            39
        );
    }

    #[test]
    fn the_loop_starts_again_after_the_last_frame() {
        let mut data = Vec::new();
        for index in 0..8u8 {
            let mut frame = adts_frame(4, 64);
            frame[10] = index;
            data.extend_from_slice(&frame);
        }
        let track = Track::parse(Codec::Aac, data).unwrap();
        let mut pacer = Pacer::new();
        let mut out = Vec::new();
        // 20 Frames von je 23,2 ms sind bei 450 ms fällig.
        let count = pacer.due(
            &track,
            Duration::from_millis(450),
            Duration::ZERO,
            MAX_LAG,
            &mut out,
        );
        assert_eq!(count, 20);
        let order: Vec<u8> = out.chunks(64).map(|frame| frame[10]).collect();
        assert_eq!(
            order,
            [0, 1, 2, 3, 4, 5, 6, 7, 0, 1, 2, 3, 4, 5, 6, 7, 0, 1, 2, 3]
        );
    }

    #[test]
    fn a_stall_is_not_caught_up() {
        let track = mp3_track(40);
        let mut pacer = Pacer::new();
        let mut out = Vec::new();
        pacer.due(&track, Duration::from_secs(1), LEAD, MAX_LAG, &mut out);
        out.clear();
        // Der Prozess stand 30 s still: Es folgt nur der Vorlauf, keine 30 s Ton auf einmal.
        let count = pacer.due(&track, Duration::from_secs(31), LEAD, MAX_LAG, &mut out);
        assert_eq!(count, 12);

        // Unter der Schwelle holt der Speiser auf: 1,5 s Rückstand sind 58 Frames.
        let mut pacer = Pacer::new();
        pacer.due(&track, Duration::from_secs(1), LEAD, MAX_LAG, &mut out);
        let count = pacer.due(&track, Duration::from_millis(2500), LEAD, MAX_LAG, &mut out);
        assert_eq!(count, 58);
        // Eine andere Schwelle ändert das Verhalten: Mit 1 s gilt derselbe Rückstand als Stillstand.
        let mut pacer = Pacer::new();
        pacer.due(
            &track,
            Duration::from_secs(1),
            LEAD,
            Duration::from_secs(1),
            &mut out,
        );
        let count = pacer.due(
            &track,
            Duration::from_millis(2500),
            LEAD,
            Duration::from_secs(1),
            &mut out,
        );
        assert_eq!(count, 12);
    }
}
