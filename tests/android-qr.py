#!/usr/bin/env python3
"""Produce an independently decodable camera input for the Android scan case."""
import argparse
import hashlib
from pathlib import Path
import subprocess as sp


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("image", type=Path)
    image = parser.parse_args().image
    if image.exists() or image.is_symlink() or image.suffix != ".png":
        parser.error("Supply a new PNG path")
    expected = b"SurfacePHP-fixture-123"
    qr = sp.check_output(["qrencode", "-s", "12", "-m", "5", "-t", "PNG", "-o", "-"], input=expected)
    frame = sp.check_output(["magick", "png:-", "-gravity", "center", "-background", "white",
                             "-extent", "720x720", "-gravity", "west", "-extent", "1280x720", "PNG24:-"], input=qr)
    if sp.check_output(["zbarimg", "--quiet", "--raw", "-"], input=frame, stderr=sp.DEVNULL).strip() != expected:
        raise RuntimeError("Wrong QR data")
    with image.open("xb") as target:
        target.write(frame)
    print(expected.decode(), hashlib.sha256(frame).hexdigest())


if __name__ == "__main__":
    main()
