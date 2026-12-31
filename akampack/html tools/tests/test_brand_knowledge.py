import json
import sys
import contextlib
import io
from types import SimpleNamespace
from unittest.mock import patch
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from brand_knowledge import build_brand_knowledge
import html_tools


class BrandKnowledgeTests(unittest.TestCase):
    def test_extracts_source_traced_candidates_without_approving_them(self):
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp)
            (out / "brand-docs-index.json").write_text(json.dumps([
                {"path": "company.md", "sha256": "doc-hash", "text": "# معرفی شرکت\n\nاین شرکت در سال ۱۴۰۰ تأسیس شده و فیلم بسته‌بندی تولید می‌کند."}
            ], ensure_ascii=False), encoding="utf-8")
            result = build_brand_knowledge(out)["knowledge"]
            self.assertGreaterEqual(result["summary"]["candidate_count"], 1)
            candidate = result["candidates"][0]
            self.assertTrue(candidate["source"]["path"].startswith("docs-brand/"))
            self.assertEqual(candidate["review_status"], "unverified_candidate")
            self.assertFalse(candidate["approval"])
            self.assertEqual(result["summary"]["approved_candidate_count"], 0)

    def test_flags_similar_numeric_statements_as_unresolved_conflicts(self):
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp)
            (out / "brand-docs-index.json").write_text(json.dumps([
                {"path": "capacity-a.md", "text": "ظرفیت تولید روزانه این مجموعه ۲۰ تن است."},
                {"path": "capacity-b.md", "text": "ظرفیت تولید روزانه این مجموعه ۳۰ تن است."},
            ], ensure_ascii=False), encoding="utf-8")
            result = build_brand_knowledge(out)["knowledge"]
            self.assertEqual(result["summary"]["conflict_count"], 1)
            self.assertEqual(result["conflicts"][0]["status"], "requires_human_resolution")
            self.assertIsNone(result["conflicts"][0]["resolution"])
            self.assertTrue(result["conflicts"][0]["blocking"])
            self.assertTrue(all(x["review_status"] == "conflicted_requires_review" for x in result["candidates"]))

    def test_same_numeric_value_is_not_a_conflict(self):
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp)
            (out / "brand-docs-index.json").write_text(json.dumps([
                {"path": "a.md", "text": "ضخامت محصول ۲۰ میکرون است."},
                {"path": "b.md", "text": "ضخامت محصول ۲۰ میکرون است."},
            ], ensure_ascii=False), encoding="utf-8")
            result = build_brand_knowledge(out)["knowledge"]
            self.assertEqual(result["summary"]["conflict_count"], 0)

    def test_cli_refreshes_docs_from_active_site_before_building(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            site = root / "brand"
            docs = site / "docs-brand"
            docs.mkdir(parents=True)
            (docs / "facts.md").write_text("ظرفیت تولید روزانه مجموعه ۲۰ تن است.", encoding="utf-8")
            workspace = root / "workspace"
            output = workspace / "output"
            output.mkdir(parents=True)
            with (patch.object(html_tools, "ensure_workspace"),
                  patch.object(html_tools, "workspace_root", return_value=workspace),
                  patch.object(html_tools, "active_project_config", return_value={"site_root": str(site)}),
                  contextlib.redirect_stdout(io.StringIO())):
                html_tools.brand_knowledge_command(SimpleNamespace())
            indexed = json.loads((output / "brand-docs-index.json").read_text(encoding="utf-8"))
            ledger = json.loads((output / "brand-knowledge.json").read_text(encoding="utf-8"))
            self.assertEqual(indexed[0]["path"], "facts.md")
            self.assertGreaterEqual(ledger["summary"]["candidate_count"], 1)

    def test_unreadable_docs_are_reported_and_images_are_not_sources(self):
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp)
            (out / "brand-docs-index.json").write_text(json.dumps([
                {"path": "large.pdf", "warning": "too large"},
                {"path": "photo.jpg", "text": "A photograph of the factory."},
            ]), encoding="utf-8")
            result = build_brand_knowledge(out)["knowledge"]
            self.assertEqual(result["summary"]["documents_unreadable_or_skipped"], 1)
            self.assertEqual(result["summary"]["candidate_count"], 0)
            self.assertEqual(result["summary"]["approved_candidate_count"], 0)

    def test_candidate_ids_are_unique_across_documents_and_conflicts_link_distinct_items(self):
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp)
            (out / "brand-docs-index.json").write_text(json.dumps([
                {"path": "capacity-a.md", "text": "ظرفیت تولید روزانه این مجموعه ۲۰ تن است."},
                {"path": "capacity-b.md", "text": "ظرفیت تولید روزانه این مجموعه ۳۰ تن است."},
            ], ensure_ascii=False), encoding="utf-8")
            result = build_brand_knowledge(out)["knowledge"]
            ids = [item["candidate_id"] for item in result["candidates"]]
            self.assertEqual(len(ids), len(set(ids)))
            self.assertEqual(result["conflicts"][0]["candidate_ids"], ["F0001", "F0002"])
            self.assertEqual(
                {item["candidate_id"] for item in result["candidates"] if item["review_status"] == "conflicted_requires_review"},
                {"F0001", "F0002"},
            )

    def test_source_line_numbers_remain_exact_for_multiple_sentences_and_newlines(self):
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp)
            text = (
                "این شرکت در سال ۱۴۰۰ تأسیس شده است. ظرفیت تولید روزانه مجموعه ۲۰ تن است.\\n"
                "ضخامت محصول ۳۰ میکرون است."
            )
            (out / "brand-docs-index.json").write_text(json.dumps([
                {"path": "facts.md", "text": text}
            ], ensure_ascii=False), encoding="utf-8")
            result = build_brand_knowledge(out)["knowledge"]
            self.assertEqual([item["source"]["line"] for item in result["candidates"]], [1, 1, 2])


if __name__ == "__main__":
    unittest.main()
