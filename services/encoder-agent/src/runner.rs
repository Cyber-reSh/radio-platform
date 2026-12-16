//! Echte Liquidsoap-Prozesse. Ausgaben landen zeilenweise mit dem Namen des Senders davor im Protokoll des Agents.

use crate::agent::{Exit, ProcessRunner, RunningProcess};
use crate::sound;
use std::io::{self, BufRead, BufReader, Read};
use std::path::{Path, PathBuf};
use std::process::{Child, Command, Stdio};
use std::thread;
use std::time::Duration;
#[cfg(unix)]
use std::time::Instant;

pub struct LiquidsoapRunner {
    pub bin: PathBuf,
    pub events_url: String,
    pub stop_timeout: Duration,
    pub socket_timeout: Duration,
}

impl ProcessRunner for LiquidsoapRunner {
    fn spawn(&self, station: &str, script: &Path) -> io::Result<Box<dyn RunningProcess>> {
        // Ein Socket vom letzten Lauf ließe den neuen Prozess nicht binden.
        let socket = sound::socket_path(script);
        let _ = std::fs::remove_file(&socket);
        let mut child = Command::new(&self.bin)
            .arg(script)
            .env("CONTROL_EVENTS_URL", &self.events_url)
            .env("ENCODER_CONTROL_SOCKET", &socket)
            .env("ENCODER_SOUND_FILE", sound::sound_path(script))
            .stdin(Stdio::null())
            .stdout(Stdio::piped())
            .stderr(Stdio::piped())
            .spawn()?;
        if let Some(out) = child.stdout.take() {
            forward(station.to_owned(), out);
        }
        if let Some(err) = child.stderr.take() {
            forward(station.to_owned(), err);
        }
        Ok(Box::new(LiquidsoapProcess {
            child,
            stop_timeout: self.stop_timeout,
        }))
    }

    fn command(&self, socket: &Path, line: &str) -> io::Result<String> {
        sound::send(socket, line, self.socket_timeout)
    }
}

fn forward(station: String, stream: impl Read + Send + 'static) {
    thread::spawn(move || {
        let mut reader = BufReader::new(stream);
        let mut line = Vec::new();
        while reader.read_until(b'\n', &mut line).unwrap_or(0) > 0 {
            let text = String::from_utf8_lossy(&line);
            println!("[{station}] {}", text.trim_end());
            line.clear();
        }
    });
}

pub struct LiquidsoapProcess {
    child: Child,
    stop_timeout: Duration,
}

impl RunningProcess for LiquidsoapProcess {
    fn try_wait(&mut self) -> io::Result<Option<Exit>> {
        Ok(self.child.try_wait()?.map(|status| {
            #[cfg(unix)]
            let signal = std::os::unix::process::ExitStatusExt::signal(&status);
            #[cfg(not(unix))]
            let signal = None;
            Exit {
                code: status.code(),
                signal,
            }
        }))
    }

    fn stop(&mut self) -> io::Result<()> {
        if self.child.try_wait()?.is_some() {
            return Ok(());
        }
        #[cfg(unix)]
        {
            // Erst höflich (SIGTERM), damit Liquidsoap die Verbindungen zu Icecast sauber schließt.
            let pid = self.child.id() as libc::pid_t;
            // SAFETY: kill mit der PID des eigenen Kindprozesses hat keine Speicherwirkung.
            unsafe {
                libc::kill(pid, libc::SIGTERM);
            }
            let deadline = Instant::now() + self.stop_timeout;
            while Instant::now() < deadline {
                if self.child.try_wait()?.is_some() {
                    return Ok(());
                }
                thread::sleep(Duration::from_millis(100));
            }
        }
        self.child.kill()?;
        self.child.wait().map(|_| ())
    }
}

impl Drop for LiquidsoapProcess {
    fn drop(&mut self) {
        let _ = self.stop();
    }
}
