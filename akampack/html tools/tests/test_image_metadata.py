import struct
import tempfile
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parents[1]
import sys
sys.path.insert(0, str(HERE))
from image_metadata import image_metadata


class ImageMetadataTests(unittest.TestCase):
    def test_png_dimensions_and_aspect(self):
        payload = b"\x89PNG\r\n\x1a\n" + b"\x00\x00\x00\x0dIHDR" + struct.pack(">II", 1600, 900) + b"\x08\x06\x00\x00\x00"
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "reference.png"
            path.write_bytes(payload)
            data = image_metadata(path)
        self.assertEqual(data["width"], 1600)
        self.assertEqual(data["height"], 900)
        self.assertEqual(data["orientation"], "landscape")
        self.assertEqual(data["aspect_ratio"], 1.7778)

    def test_gif_dimensions(self):
        payload = b"GIF89a" + struct.pack("<HH", 640, 480) + b"\x00" * 4
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "sample.gif"
            path.write_bytes(payload)
            data = image_metadata(path)
        self.assertEqual((data["width"], data["height"]), (640, 480))


if __name__ == "__main__":
    unittest.main()
