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
 def test_brand_knowledge_conflict_is_attached_to_matching_section(self):
  with tempfile.TemporaryDirectory() as tmp:
   out=Path(tmp); pages=out/"pages"; pages.mkdir()
   (pages/"capacity.design-brief.json").write_text(json.dumps({"page":{"goal":"ظرفیت تولید"}}),encoding="utf-8")
   (pages/"capacity.page-architecture.json").write_text(json.dumps({"page":{"filename":"capacity.html","goal":"ظرفیت تولید"},"section_map":[{"id":"offer","role":"offer","purpose":"ظرفیت تولید روزانه","content_inputs":[]}]}),encoding="utf-8")
   (out/"brand-docs-index.json").write_text("[]",encoding="utf-8")
   (out/"brand-knowledge.json").write_text(json.dumps({
    "status":"review_required",
    "candidates":[{"candidate_id":"F0001","text":"ظرفیت تولید روزانه این مجموعه ۲۰ تن است.","category":"capacity_or_output","source":{"path":"docs-brand/a.md","line":2},"review_status":"conflicted_requires_review","approval":False}],
    "conflicts":[{"conflict_id":"C0001","candidate_ids":["F0001","F0002"],"source_paths":["docs-brand/a.md","docs-brand/b.md"],"status":"requires_human_resolution","blocking":True}]
   },ensure_ascii=False),encoding="utf-8")
   result=build_content_blueprint(out,"capacity.html")["blueprint"]
   section=result["sections"][0]
   self.assertEqual(section["evidence_status"],"conflicts_require_human_resolution")
   self.assertEqual(section["knowledge_conflicts"][0]["conflict_id"],"C0001")
   self.assertFalse(section["knowledge_candidates"][0]["approval"])


 def test_resolved_conflict_is_not_a_page_blocker_and_approved_fact_is_carried(self):
  with tempfile.TemporaryDirectory() as tmp:
   out=Path(tmp); pages=out/"pages"; pages.mkdir()
   (pages/"p.design-brief.json").write_text(json.dumps({"page":{"goal":"Industrial film"}}),encoding="utf-8")
   (pages/"p.page-architecture.json").write_text(json.dumps({"page":{"filename":"p.html","goal":"Industrial film"},"section_map":[{"id":"offer","role":"offer","purpose":"industrial film thickness product specifications","content_inputs":[]}]}),encoding="utf-8")
   (out/"brand-docs-index.json").write_text("[]",encoding="utf-8")
   (out/"brand-knowledge.json").write_text(json.dumps({
    "status":"review_required",
    "candidates":[{"candidate_id":"F0001","text":"Industrial film thickness is 20 micron.","category":"product_specification","source":{"path":"docs-brand/a.md","line":2},"subject_context":["Products","Industrial film"],"scope_signals":[{"type":"operating_condition","explicit_terms":["industrial"]}],"review_status":"approved","approval":True}],
    "conflicts":[{"conflict_id":"C0001","candidate_ids":["F0001","F0002"],"source_paths":["docs-brand/a.md","docs-brand/b.md"],"status":"resolved","resolution":{"decision":"prefer_first"},"blocking":False}]
   }),encoding="utf-8")
   result=build_content_blueprint(out,"p.html")["blueprint"]
   section=result["sections"][0]
   self.assertEqual(section["evidence_status"],"source_excerpts_available_for_review")
   self.assertTrue(section["knowledge_candidates"][0]["approval"])
   self.assertEqual(section["knowledge_candidates"][0]["subject_context"],["Products","Industrial film"])
   self.assertFalse(section["knowledge_conflicts"][0]["blocking"])



 def test_product_claim_does_not_leak_to_unrelated_page_on_one_shared_word(self):
  with tempfile.TemporaryDirectory() as tmp:
   out=Path(tmp); pages=out/"pages"; pages.mkdir()
   (pages/"p.design-brief.json").write_text(json.dumps({"page":{"goal":"Industrial stretch film"}}),encoding="utf-8")
   (pages/"p.page-architecture.json").write_text(json.dumps({"page":{"filename":"p.html","goal":"Industrial stretch film"},"section_map":[{"id":"offer","role":"offer","purpose":"industrial film thickness and micron specification","content_inputs":[]}]}),encoding="utf-8")
   (out/"brand-docs-index.json").write_text("[]",encoding="utf-8")
   (out/"brand-knowledge.json").write_text(json.dumps({"candidates":[
    {"candidate_id":"F0001","text":"Agricultural silage wrap is 25 micron thick.","category":"product_specification","source":{"path":"docs-brand/silage.md","line":4},"subject_context":["Products","Silage wrap"],"scope_signals":[{"type":"application","explicit_terms":["agriculture"]}],"review_status":"approved","approval":True}
   ],"conflicts":[]}),encoding="utf-8")
   result=build_content_blueprint(out,"p.html")["blueprint"]
   self.assertEqual(result["sections"][0]["knowledge_candidates"],[])

 def test_product_candidate_requires_page_and_section_match_before_approval_is_carried(self):
  with tempfile.TemporaryDirectory() as tmp:
   out=Path(tmp); pages=out/"pages"; pages.mkdir()
   (pages/"p.design-brief.json").write_text(json.dumps({"page":{"goal":"Industrial film product"}}),encoding="utf-8")
   (pages/"p.page-architecture.json").write_text(json.dumps({"page":{"filename":"p.html","goal":"Industrial film product"},"section_map":[{"id":"offer","role":"offer","purpose":"industrial film thickness product specification","content_inputs":[]}]}),encoding="utf-8")
   (out/"brand-docs-index.json").write_text("[]",encoding="utf-8")
   (out/"brand-knowledge.json").write_text(json.dumps({"candidates":[
    {"candidate_id":"F0001","text":"Industrial film thickness is 20 micron.","category":"product_specification","source":{"path":"docs-brand/film.md","line":4},"subject_context":["Products","Industrial film"],"scope_signals":[],"review_status":"approved","approval":True}
   ],"conflicts":[]}),encoding="utf-8")
   result=build_content_blueprint(out,"p.html")["blueprint"]
   candidate=result["sections"][0]["knowledge_candidates"][0]
   self.assertEqual(candidate["relationship_status"],"strong_context_match")
   self.assertTrue(candidate["approval"])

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
