import json
import tempfile
import unittest
from pathlib import Path
import sys

HERE = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(HERE))
from visual_profile import ensure_review_template, build_visual_profile


class VisualProfileTests(unittest.TestCase):
    def test_template_preserves_existing_human_annotations(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            index = root / "visual-input-index.json"
            review = root / "visual-review.json"
            index.write_text(json.dumps({"items": [
                {"kind": "references", "path": "a.webp"},
                {"kind": "brand_images", "path": "factory.jpg"},
            ]}), encoding="utf-8")
            review.write_text(json.dumps({"entries": {
                "references:a.webp": {"rating": 5, "composition": ["asymmetric"], "notes": "good"},
            }}), encoding="utf-8")
            result = ensure_review_template(index, review)
            entry = result["entries"]["references:a.webp"]
            self.assertEqual(entry["rating"], 5)
            self.assertEqual(entry["composition"], ["asymmetric"])
            self.assertEqual(entry["notes"], "good")
            review.write_text(json.dumps({"entries": {
                "references:a.webp": {
                    "rating": 5, "composition": ["asymmetric"],
                    "pixel_analysis": {"average_luminance": 123.4},
                    "spatial_analysis": {"grid_size": 4}
                }
            }}), encoding="utf-8")
            preserved = ensure_review_template(index, review)["entries"]["references:a.webp"]
            self.assertEqual(preserved["pixel_analysis"]["average_luminance"], 123.4)
            self.assertEqual(preserved["spatial_analysis"]["grid_size"], 4)
            self.assertEqual(preserved["vision_analysis_text"], "")
            self.assertIn("brand_images:factory.jpg", result["entries"])

    def test_vision_analysis_is_separated_by_reference_and_brand_asset(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            review = root / "visual-review.json"
            reference_json = json.dumps({
                "observations": ["editorial composition"],
                "composition": ["asymmetric framing"],
                "palette": ["cool neutral"],
                "lighting": ["soft side light"],
                "typography": ["large sans-serif"],
                "mood": ["calm"],
                "uncertainties": ["exact camera unknown"]
            })
            brand_json = json.dumps({
                "observations": ["palletized product rolls"],
                "materials_and_surfaces": ["glossy film"],
                "possible_page_uses": ["product detail"],
                "uncertainties": ["material grade not identifiable"]
            })
            review.write_text(json.dumps({"entries": {
                "references:hero.webp": {"kind": "references", "rating": 5, "vision_analysis_text": reference_json},
                "references:unliked.webp": {"kind": "references", "rating": 2, "vision_analysis_text": reference_json},
                "brand_images:rolls.jpg": {"kind": "brand_images", "rating": 5, "vision_analysis_text": brand_json},
                "brand_images:invalid.jpg": {"kind": "brand_images", "vision_analysis_text": "not JSON"}
            }}), encoding="utf-8")
            profile = build_visual_profile(review, root / "profile.json", root / "profile.md")
            vision = profile["multimodal_vision_profile"]
            traits = vision["reference_traits_from_positive_examples"]
            self.assertEqual(traits["composition"][0]["value"], "asymmetric framing")
            self.assertEqual(vision["positive_reference_examples_with_vision"], ["references:hero.webp"])
            self.assertEqual(vision["brand_image_count_with_vision"], 1)
            self.assertEqual(vision["brand_visual_assets"][0]["possible_page_uses"], ["product detail"])
            self.assertIn("not verified brand", vision["trust_boundary"])
            self.assertIn("Multimodal vision synthesis", (root / "profile.md").read_text(encoding="utf-8"))

    def test_profile_uses_only_positive_human_annotations(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            review = root / "visual-review.json"
            review.write_text(json.dumps({"entries": {
                f"references:{i}.webp": {
                    "kind": "references", "rating": 5, "composition": ["asymmetric"],
                    "palette": ["muted"], "avoid": ["heavy shadows"]
                } for i in range(3)
            } | {
                "references:negative.webp": {
                    "kind": "references", "rating": 1, "composition": ["centered"],
                    "avoid": ["heavy shadows"]
                },
                "brand_images:plant.jpg": {
                    "kind": "brand_images", "rating": 5, "composition": ["asymmetric"]
                },
                "references:unrated.webp": {
                    "kind": "references", "composition": ["unrated-only"]
                }
            }}), encoding="utf-8")
            profile = build_visual_profile(review, root / "profile.json", root / "profile.md")
            self.assertEqual(profile["confidence"], "early_pattern")
            self.assertEqual(profile["preferred_traits"][ "composition"][0]["value"], "asymmetric")
            self.assertNotIn("unrated-only", [x["value"] for x in profile["preferred_traits"]["composition"]])
            self.assertEqual(profile["negative_examples"], ["references:negative.webp"])
            self.assertEqual(profile["brand_image_annotations"], 1)
            self.assertTrue((root / "profile.md").is_file())


if __name__ == "__main__":
    unittest.main()
