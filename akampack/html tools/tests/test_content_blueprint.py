import json, sys, tempfile, unittest
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from content_blueprint import build_content_blueprint

class ContentBlueprintTests(unittest.TestCase):
 def test_quotes_source_excerpt_and_keeps_empty_draft_slots(self):
  with tempfile.TemporaryDirectory() as tmp:
   out=Path(tmp); pages=out/"pages"; pages.mkdir()
   (pages/"company.design-brief.json").write_text(json.dumps({"page":{"goal":"معرفی شرکت","audience":"مشتریان صنعتی","primary_action":"درخواست مشاوره"}}),encoding="utf-8")
   (pages/"company.page-architecture.json").write_text(json.dumps({"page":{"filename":"company.html","goal":"معرفی شرکت","audience":"مشتریان صنعتی","primary_action":"درخواست مشاوره"},"section_map":[{"id":"offer","role":"offer","purpose":"Explain the product and services.","priority":"required","content_inputs":["Product details"]}]}),encoding="utf-8")
   (out/"brand-docs-index.json").write_text(json.dumps([{"path":"products.md","text":"# محصولات\n\nاین شرکت فیلم بسته‌بندی صنعتی را برای مشتریان تولید می‌کند. ظرفیت و مشخصات فنی باید از سند رسمی تأیید شود."}]),encoding="utf-8")
   result=build_content_blueprint(out,"company.html")["blueprint"]; section=result["sections"][0]
   self.assertEqual(section["source_evidence"][0]["source_path"],"docs-brand/products.md")
   self.assertIn("فیلم بسته‌بندی صنعتی",section["source_evidence"][0]["excerpt"])
   self.assertEqual(section["draft_slots"][0]["text"],"")
   self.assertFalse(result["readiness"]["html_generation_authorized"])
   self.assertFalse(result["quality_checks"]["all_claims_have_source_paths"])
 def test_no_source_means_gap_not_fabrication(self):
  with tempfile.TemporaryDirectory() as tmp:
   out=Path(tmp); pages=out/"pages"; pages.mkdir()
   (pages/"p.design-brief.json").write_text(json.dumps({"page":{}}),encoding="utf-8")
   (pages/"p.page-architecture.json").write_text(json.dumps({"page":{},"section_map":[{"id":"proof","role":"proof","purpose":"Certifications","content_inputs":[]}]}),encoding="utf-8")
   (out/"brand-docs-index.json").write_text("[]",encoding="utf-8")
   result=build_content_blueprint(out,"p.html")["blueprint"]
   self.assertEqual(result["sections"][0]["evidence_status"],"no_relevant_source_excerpt_found")
   self.assertEqual(result["sections"][0]["source_evidence"],[])
if __name__=="__main__": unittest.main()
