import binascii
import json
import struct
import sys
import tempfile
import unittest
import zlib
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from pixel_diff import compare_pngs
from browser_regression import compare_browser_audits


def _png(width, height, pixel):
    rows = b"".join(b"\x00" + b"".join(bytes(pixel(x, y)) for x in range(width)) for y in range(height))
    ihdr = struct.pack(">IIBBBBB", width, height, 8, 6, 0, 0, 0)
    def chunk(kind, data):
        return struct.pack(">I", len(data)) + kind + data + struct.pack(">I", binascii.crc32(kind + data) & 0xffffffff)
    return b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", ihdr) + chunk(b"IDAT", zlib.compress(rows)) + chunk(b"IEND", b"")


class PixelDiffTests(unittest.TestCase):
    def test_identical_pngs_have_zero_pixel_change(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            data = _png(8, 6, lambda x, y: (20, 40, 60, 255))
            a, b = root / "a.png", root / "b.png"
            a.write_bytes(data); b.write_bytes(data)
            result = compare_pngs(a, b)
        self.assertEqual(result["status"], "compared")
        self.assertEqual(result["changed_pixels"], 0)
        self.assertEqual(result["mean_absolute_channel_delta"], 0)

    def test_pixel_change_is_measured_without_claiming_regression(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            a, b = root / "before.png", root / "after.png"
            a.write_bytes(_png(8, 8, lambda x, y: (0, 0, 0, 255)))
            b.write_bytes(_png(8, 8, lambda x, y: (255, 255, 255, 255) if x == 0 and y == 0 else (0, 0, 0, 255)))
            heatmap = root / "heatmap.png"
            region = {
                "tag": "section", "id": "hero", "classes": ["hero", "intro"],
                "text": "Welcome", "documentRect": {"x": 0, "y": 0, "width": 4, "height": 4},
                "cssEvidence": {"matchedRules": [{
                    "selector": ".hero", "source": "page-new.css", "context": ["@media (max-width: 600px)"],
                    "declarations": [{"property": "padding", "value": "12px", "important": False}]
                }]}
            }
            result = compare_pngs(a, b, heatmap_path=heatmap, before_regions=[region], after_regions=[region])
            self.assertTrue(heatmap.is_file())
            self.assertTrue(heatmap.read_bytes().startswith(b"\x89PNG\r\n\x1a\n"))
        self.assertEqual(result["status"], "compared")
        self.assertGreater(result["changed_percent"], 0)
        self.assertGreater(result["strong_changed_percent"], 0)
        self.assertIn("human review", result["interpretation"])
        attribution = result["region_attribution"]["after"]
        self.assertEqual(attribution[0]["element"], "section#hero")
        self.assertEqual(attribution[0]["matched_css_rules"][0]["selector"], ".hero")
        self.assertEqual(attribution[0]["css_evidence_status"], "matched_rules_available")

    def test_dimension_mismatch_is_not_pixel_compared(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            a, b = root / "a.png", root / "b.png"
            a.write_bytes(_png(4, 4, lambda x, y: (0, 0, 0, 255)))
            b.write_bytes(_png(5, 4, lambda x, y: (0, 0, 0, 255)))
            result = compare_pngs(a, b)
        self.assertEqual(result["status"], "dimension_mismatch")

    def test_unsupported_file_is_reported_without_crashing(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp); a = root / "bad.png"; b = root / "missing.png"
            a.write_bytes(b"not a png")
            result = compare_pngs(a, b)
        self.assertEqual(result["status"], "unavailable")

    def test_browser_report_marks_pixel_changes_for_review_only(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp); before = root / "before.png"; after = root / "after.png"
            before.write_bytes(_png(8, 8, lambda x, y: (0, 0, 0, 255)))
            after.write_bytes(_png(8, 8, lambda x, y: (255, 255, 255, 255)))
            def report(image):
                return {"page": "demo.html", "snapshots": [{
                    "name": "mobile", "viewport": {"width": 8, "height": 8},
                    "snapshot": {"horizontalOverflow": False, "sections": [], "visualRegions": [{
                        "tag": "main", "id": "main-content", "classes": ["content"],
                        "text": "Main", "documentRect": {"x": 0, "y": 0, "width": 8, "height": 8},
                        "cssEvidence": {"matchedRules": [{"selector": "#main-content", "source": "main-new.css",
                            "context": [], "declarations": [{"property": "width", "value": "100%", "important": False}]}]}
                    }]},
                    "screenshot": str(image), "page_errors": [], "console_errors": [], "failed_requests": []
                }]}
            old, new = root / "old.json", root / "new.json"
            old.write_text(json.dumps(report(before))); new.write_text(json.dumps(report(after)))
            result = compare_browser_audits(old, new, root / "reports")
            row = result["viewports"][0]
            heatmap_exists = Path(row["pixel_diff"]["heatmap_path"]).is_file()
            gallery_exists = Path(result["gallery_path"]).is_file()
        self.assertEqual(row["pixel_diff"]["status"], "compared")
        self.assertEqual(row["pixel_diff"]["region_attribution"]["after"][0]["element"], "main#main-content")
        self.assertEqual(row["pixel_diff"]["region_attribution"]["after"][0]["matched_css_rules"][0]["selector"], "#main-content")
        self.assertTrue(heatmap_exists)
        self.assertTrue(gallery_exists)
        self.assertEqual(row["status"], "changed_needs_review")
        self.assertFalse(result["approval"]["regression_free"])
        self.assertFalse(result["approval"]["production_ready"])


if __name__ == "__main__":
    unittest.main()
