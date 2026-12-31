import tempfile
import unittest
from pathlib import Path
import sys

HERE = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(HERE))
from visual_catalog import build_visual_catalog


def fake_metadata(path):
    return {"format": path.suffix.lstrip("."), "width": 1200, "height": 800,
            "aspect_ratio": 1.5, "orientation": "landscape"}


class VisualCatalogTests(unittest.TestCase):
    def test_catalog_separates_references_and_brand_images(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "references").mkdir()
            (root / "images").mkdir()
            (root / "references" / "layout one.webp").write_bytes(b"ref")
            (root / "images" / "product.png").write_bytes(b"brand")
            result = build_visual_catalog(root, fake_metadata)
            self.assertEqual(result["reference_count"], 1)
            self.assertEqual(result["brand_image_count"], 1)
            self.assertEqual(result["items"][0]["kind"], "references")
            self.assertEqual(result["items"][0]["href"], "../references/layout%20one.webp")
            self.assertEqual(result["items"][1]["kind"], "brand_images")
            page = (root / "output" / "visual-catalog.html").read_text(encoding="utf-8")
            self.assertIn("Visual references", page)
            self.assertIn("Actual brand and company images", page)
            self.assertIn("layout%20one.webp", page)
            self.assertTrue((root / "output" / "visual-catalog.css").is_file())
            self.assertTrue((root / "output" / "visual-review.html").is_file())
            self.assertTrue((root / "output" / "visual-review.css").is_file())
            self.assertTrue((root / "output" / "visual-review.js").is_file())
            review_page = (root / "output" / "visual-review.html").read_text(encoding="utf-8")
            self.assertIn("visual-data", review_page)
            self.assertIn("visual-review.js", review_page)
            script = (root / "output" / "visual-review.js").read_text(encoding="utf-8")
            self.assertIn("pixelAnalysis", script)
            self.assertIn("average_luminance", script)
            self.assertIn("dominant_color_buckets", script)
            self.assertIn("spatial_analysis", script)
            self.assertIn("edge_density_spread", script)
            self.assertIn("spatial-grid", script)
            self.assertIn("not subject or whitespace detection", script)
            self.assertIn("image_load_error", script)
            self.assertIn("Image unavailable: check the file path", script)
            self.assertIn("Copy AI vision prompt", script)
            self.assertIn("possible_page_uses", script)
            self.assertIn("Do not infer company names, product specifications", script)
            self.assertIn("vision_analysis_text", script)
            self.assertTrue((root / "output" / "visual-input-index.json").is_file())

    def test_empty_folders_create_usable_catalog(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "references").mkdir()
            (root / "images").mkdir()
            result = build_visual_catalog(root, fake_metadata)
            self.assertEqual(result["items"], [])
            page = (root / "output" / "visual-catalog.html").read_text(encoding="utf-8")
            self.assertIn("No image files found", page)


if __name__ == "__main__":
    unittest.main()
