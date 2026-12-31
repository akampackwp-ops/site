import json, sys, tempfile, unittest
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from build_authorization import create_approval_template, validate_build_authorization, REQUIRED_REVIEWS


class BuildAuthorizationTests(unittest.TestCase):
    def fixture(self, root):
        pages = root / "pages"
        pages.mkdir()
        spec = root / "about-spec.json"
        spec.write_text('{"title":"About","sections":[]}', encoding="utf-8")
        quality = pages / "about.quality-review.json"
        quality.write_text(json.dumps({
            "page": "about.html",
            "status": "heuristic_review_requires_human_editor",
            "summary": {"errors": 0, "warnings": 1}
        }), encoding="utf-8")
        return spec, quality

    def test_template_is_unapproved_and_requires_every_human_review(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            spec, quality = self.fixture(root)
            result = create_approval_template(root, "about.html", spec)
            approval_path = Path(result["approval_template"])
            approval = json.loads(approval_path.read_text(encoding="utf-8"))
            self.assertFalse(result["human_approval_granted"])
            self.assertTrue(all(value is False for value in approval["human_review"].values()))
            with self.assertRaises(SystemExit):
                validate_build_authorization(root, "about.html", spec, approval_path)

    def test_explicit_hash_bound_human_reviews_authorize_exact_artifacts(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            spec, quality = self.fixture(root)
            result = create_approval_template(root, "about.html", spec)
            approval_path = Path(result["approval_template"])
            approval = json.loads(approval_path.read_text(encoding="utf-8"))
            approval["human_review"] = {key: True for key in REQUIRED_REVIEWS}
            approval["reviewer"] = "Content and design review"
            approval_path.write_text(json.dumps(approval), encoding="utf-8")
            verified = validate_build_authorization(root, "about.html", spec, approval_path)
            self.assertTrue(verified["authorized"])
            self.assertEqual(verified["reviewer"], "Content and design review")

    def test_spec_or_quality_change_invalidates_approval(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            spec, quality = self.fixture(root)
            result = create_approval_template(root, "about.html", spec)
            approval_path = Path(result["approval_template"])
            approval = json.loads(approval_path.read_text(encoding="utf-8"))
            approval["human_review"] = {key: True for key in REQUIRED_REVIEWS}
            approval["reviewer"] = "Reviewer"
            approval_path.write_text(json.dumps(approval), encoding="utf-8")
            spec.write_text('{"title":"Changed","sections":[]}', encoding="utf-8")
            with self.assertRaisesRegex(SystemExit, "specification changed"):
                validate_build_authorization(root, "about.html", spec, approval_path)


    def test_brand_source_change_invalidates_human_approval(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            spec, quality = self.fixture(root)
            site = root / "site"
            docs = site / "docs-brand"
            docs.mkdir(parents=True)
            source = docs / "facts.md"
            source.write_text("Capacity: 20 units.", encoding="utf-8")
            spec.write_text(json.dumps({
                "title": "About",
                "claims": [{"text": "Capacity: 20 units.", "sources": ["facts.md"]}]
            }), encoding="utf-8")
            result = create_approval_template(root, "about.html", spec, site_root=site)
            approval_path = Path(result["approval_template"])
            approval = json.loads(approval_path.read_text(encoding="utf-8"))
            approval["human_review"] = {key: True for key in REQUIRED_REVIEWS}
            approval["reviewer"] = "Reviewer"
            approval_path.write_text(json.dumps(approval), encoding="utf-8")
            source.write_text("Capacity: 30 units.", encoding="utf-8")
            with self.assertRaisesRegex(SystemExit, "docs-brand sources changed"):
                validate_build_authorization(root, "about.html", spec, approval_path, site)

    def test_quality_errors_block_even_if_all_human_flags_are_true(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            spec, quality = self.fixture(root)
            result = create_approval_template(root, "about.html", spec)
            approval_path = Path(result["approval_template"])
            approval = json.loads(approval_path.read_text(encoding="utf-8"))
            approval["human_review"] = {key: True for key in REQUIRED_REVIEWS}
            approval["reviewer"] = "Reviewer"
            approval_path.write_text(json.dumps(approval), encoding="utf-8")
            report = json.loads(quality.read_text(encoding="utf-8"))
            report["summary"]["errors"] = 1
            quality.write_text(json.dumps(report), encoding="utf-8")
            with self.assertRaisesRegex(SystemExit, "quality review has errors"):
                validate_build_authorization(root, "about.html", spec, approval_path)


if __name__ == "__main__":
    unittest.main()
