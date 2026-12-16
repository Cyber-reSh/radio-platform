#!/usr/bin/env python3
"""Sendet eine MP3-Datei im Takt der Bitrate per Shoutcast-v1-Protokoll (Passwort auf Port + 1) an einen Encoder."""
import argparse
import os
import socket
import sys
import time

parser = argparse.ArgumentParser()
parser.add_argument("host")
parser.add_argument("port", type=int, help="Port des Shoutcast-Quellzugangs (Harbor-Port + 1)")
parser.add_argument("password")
parser.add_argument("file")
parser.add_argument("--bitrate", type=int, default=112)
parser.add_argument("--seconds", type=int, default=60)
parser.add_argument("--glitch-file", help="Datei, deren erste Bytes einmal mitten in den Strom gehen")
parser.add_argument("--glitch-trigger", help="Sobald diese Datei existiert, geht die Störung einmal raus")
parser.add_argument("--glitch-bytes", type=int, default=1500)
args = parser.parse_args()


def connect():
    """Verbindet sich wie ein Sendeprogramm: bis zu 30 Versuche im Sekundentakt, dann Passwort und ICY-Kopf."""
    for attempt in range(30):
        try:
            sock = socket.create_connection((args.host, args.port), timeout=10)
            break
        except OSError:
            time.sleep(1)
    else:
        sys.exit("shout_source: Encoder nicht erreichbar")
    sock.sendall(args.password.encode() + b"\r\n")
    answer = sock.recv(256)
    if not answer.startswith(b"OK"):
        sys.exit("shout_source: Passwort abgelehnt: %r" % answer)
    sock.sendall(b"icy-name:Shoutcast-Testquelle\r\nicy-genre:Test\r\nicy-pub:0\r\nicy-br:%d\r\ncontent-type:audio/mpeg\r\n\r\n" % args.bitrate)
    return sock


data = open(args.file, "rb").read()
rate = args.bitrate * 1000 // 8
chunk = rate // 10
end = time.monotonic() + args.seconds
pos = 0
glitch_sent = False
while time.monotonic() < end:
    # Bricht der Encoder die Verbindung ab (etwa beim Neustart), verbindet sich die Quelle neu wie ein Sendeprogramm.
    sock = connect()
    start = time.monotonic()
    sent = 0
    try:
        while time.monotonic() < end:
            if args.glitch_trigger and not glitch_sent and os.path.exists(args.glitch_trigger):
                sock.sendall(open(args.glitch_file, "rb").read()[:args.glitch_bytes])
                glitch_sent = True
                print("shout_source: Störung gesendet", flush=True)
            piece = data[pos:pos + chunk]
            if len(piece) < chunk:
                piece += data[:chunk - len(piece)]
            pos = (pos + chunk) % len(data)
            sock.sendall(piece)
            sent += len(piece)
            delay = start + sent / rate - time.monotonic()
            if delay > 0:
                time.sleep(delay)
    except OSError as e:
        print("shout_source: Verbindung verloren (%s), verbinde neu" % e, flush=True)
        time.sleep(1)
    finally:
        sock.close()
