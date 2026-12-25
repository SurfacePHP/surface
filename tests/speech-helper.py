#!/usr/bin/python3
"""Substitute a file and an event for both external processes. No recording or playback."""
import os
from pathlib import Path
import signal
import sys

signal.alarm(12)
home = Path(os.environ["SURFACE_DATA_DIR"])
assert (home / "probe").exists() and os.environ["PATH"] == str(home / "bin")
op = (home / "mode").read_text()
tool = Path(sys.argv[0]).name
args = sys.argv[1:]
if tool == "ffmpeg":
    assert args[:-1] == ["-v", "error", "-f", "pulse", "-i", "default", "-t", "30", "-ac", "1", "-ar", "16000"]
    path = Path(args[-1])
    assert path.parent.parent == home and path.parent.stat().st_mode & 0o777 == 0o700
    path.write_bytes(b"fixture")
    (home / "pid").write_text(str(os.getpid()))
    if op in ("close", "kill"):
        signal.pause()
    assert sys.stdin.readline() == "q\n"
elif tool == "whisper-cli":
    path = Path(args[3])
    assert args == ["-m", str(home / "model"), "-f", str(path), "-l", "en", "-otxt", "-of", str(path.parent / "result")]
    assert path.parent.parent == home and path.read_bytes() == b"fixture"
    with (home / "calls").open("a") as f:
        print(op, file=f)
    if op == "failure":
        sys.exit(1)
    assert op == "retry"
    (path.parent / "result.txt").write_text(" Fixture Ω\n")
else:
    raise RuntimeError("Unknown fixture name")
