import json, sys, tempfile, unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from writing_packet import build_writing_packet

class WritingPacketTests(unittest.TestCase):
 def test_compiles_source_ids_and_blocks_unverified_claims(self):
  with tempfile.TemporaryDirectory() as tmp:
   out=Path(tmp); pages=out/"pages"; pages.mkdir()
   (pages/"p.design-brief.json").write_text(json.dumps({"page":{"goal":"Explain","audience":"buyers"}}),encoding="utf-8")
   (pages/"p.page-architecture.json").write_text(json.dumps({"page":{"goal":"Explain","audience":"buyers"},"section_map":[{"id":"offer"}]}),encoding="utf-8")
   (pages/"p.content-blueprint.json").write_text(json.dumps({"sections":[{"section_id":"offer","role":"offer","purpose":"Explain offer","priority":"required","source_evidence":[{"source_path":"docs-brand/a.md","excerpt":"A reviewed-looking but unapproved excerpt."}]}]}),encoding="utf-8")
   packet=build_writing_packet(out,"p.html")["packet"]
   section=packet["sections"][0]
   self.assertEqual(section["evidence"][0]["source_id"],"S001")
   self.assertEqual(section["evidence"][0]["review_status"],"unverified_excerpt")
   self.assertFalse(packet["approval"]["html_generation_authorized"])
   self.assertEqual(section["visual_length_budget"]["status"],"not_estimated")
 def test_packet_surfaces_unresolved_brand_knowledge_conflicts(self):
  with tempfile.TemporaryDirectory() as tmp:
   out=Path(tmp); pages=out/"pages"; pages.mkdir()
   (pages/"p.design-brief.json").write_text(json.dumps({"page":{"goal":"Explain","audience":"buyers"}}),encoding="utf-8")
   (pages/"p.page-architecture.json").write_text(json.dumps({"page":{"goal":"Explain","audience":"buyers"},"section_map":[{"id":"offer"}]}),encoding="utf-8")
   (pages/"p.content-blueprint.json").write_text(json.dumps({"sections":[{"section_id":"offer","role":"offer","purpose":"Explain offer","priority":"required","source_evidence":[]}]}),encoding="utf-8")
   (out/"brand-knowledge.json").write_text(json.dumps({"status":"review_required","summary":{"candidate_count":4,"conflict_count":1},"conflicts":[{"conflict_id":"C0001","status":"requires_human_resolution"}]}),encoding="utf-8")
   packet=build_writing_packet(out,"p.html")["packet"]
   self.assertEqual(packet["brand_knowledge_review"]["potential_conflict_count"],1)
   self.assertEqual(packet["brand_knowledge_review"]["conflicts"][0]["conflict_id"],"C0001")
   self.assertFalse(packet["approval"]["conflicts_resolved"])
   self.assertFalse(packet["approval"]["html_generation_authorized"])


 def test_resolved_conflicts_are_not_active_writing_blockers(self):
  with tempfile.TemporaryDirectory() as tmp:
   out=Path(tmp); pages=out/"pages"; pages.mkdir()
   (pages/"p.design-brief.json").write_text(json.dumps({"page":{"goal":"Explain","audience":"buyers"}}),encoding="utf-8")
   (pages/"p.page-architecture.json").write_text(json.dumps({"page":{"goal":"Explain","audience":"buyers"},"section_map":[{"id":"offer"}]}),encoding="utf-8")
   (pages/"p.content-blueprint.json").write_text(json.dumps({"sections":[{"section_id":"offer","role":"offer","purpose":"Explain offer","priority":"required","source_evidence":[]}]}),encoding="utf-8")
   (out/"brand-knowledge.json").write_text(json.dumps({"status":"review_required","summary":{"candidate_count":2,"conflict_count":1},"conflicts":[{"conflict_id":"C0001","status":"resolved","blocking":False}]}),encoding="utf-8")
   packet=build_writing_packet(out,"p.html")["packet"]
   self.assertEqual(packet["brand_knowledge_review"]["conflicts"],[])
   self.assertTrue(packet["approval"]["conflicts_resolved"])


 def test_scoped_brand_candidates_are_carried_with_publish_use_status(self):
  with tempfile.TemporaryDirectory() as tmp:
   out=Path(tmp); pages=out/"pages"; pages.mkdir()
   (pages/"p.design-brief.json").write_text(json.dumps({"page":{"goal":"Explain","audience":"buyers"}}),encoding="utf-8")
   (pages/"p.page-architecture.json").write_text(json.dumps({"page":{"goal":"Explain","audience":"buyers"},"section_map":[{"id":"offer"}]}),encoding="utf-8")
   (pages/"p.content-blueprint.json").write_text(json.dumps({"sections":[{
    "section_id":"offer","role":"offer","purpose":"Product offer","priority":"required","source_evidence":[],
    "knowledge_candidates":[
     {"candidate_id":"F0001","text":"Industrial film thickness is 20 micron.","category":"product_specification","source":{"path":"docs-brand/film.md","line":8},"subject_context":["Products","Industrial film"],"scope_signals":[],"relationship_status":"strong_context_match","review_status":"approved","approval":True},
     {"candidate_id":"F0002","text":"Another product claim.","category":"product_specification","source":{"path":"docs-brand/other.md","line":2},"subject_context":[],"scope_signals":[],"relationship_status":"contextual_match_requires_human_check","review_status":"unverified_candidate","approval":False}
    ],"knowledge_conflicts":[]
   }]}),encoding="utf-8")
   packet=build_writing_packet(out,"p.html")["packet"]
   claims=packet["sections"][0]["brand_knowledge_candidates"]
   self.assertEqual(claims[0]["use_status"],"human_approved_relevant_candidate_requires_claim_level_citation")
   self.assertTrue(claims[0]["approval"])
   self.assertEqual(claims[0]["source_path"],"docs-brand/film.md")
   self.assertEqual(claims[1]["use_status"],"research_only_do_not_publish_as_fact")
   self.assertFalse(claims[1]["approval"])


 def test_source_ids_are_unique_across_all_page_sections(self):
  with tempfile.TemporaryDirectory() as tmp:
   out=Path(tmp); pages=out/"pages"; pages.mkdir()
   (pages/"p.design-brief.json").write_text(json.dumps({"page":{"goal":"Explain","audience":"buyers"}}),encoding="utf-8")
   (pages/"p.page-architecture.json").write_text(json.dumps({"page":{"goal":"Explain","audience":"buyers"},"section_map":[{"id":"hero"},{"id":"offer"}]}),encoding="utf-8")
   (pages/"p.content-blueprint.json").write_text(json.dumps({"sections":[
    {"section_id":"hero","role":"hero","purpose":"Intro","priority":"required","source_evidence":[{"source_path":"docs-brand/a.md","excerpt":"First source."}]},
    {"section_id":"offer","role":"offer","purpose":"Details","priority":"required","source_evidence":[{"source_path":"docs-brand/b.md","excerpt":"Second source."}]}
   ]}),encoding="utf-8")
   packet=build_writing_packet(out,"p.html")["packet"]
   ids=[item["source_id"] for section in packet["sections"] for item in section["evidence"]]
   self.assertEqual(ids,["S001","S002"])
   self.assertEqual(len(ids),len(set(ids)))

 def test_missing_blueprint_stops(self):
  with tempfile.TemporaryDirectory() as tmp:
   with self.assertRaises(SystemExit): build_writing_packet(tmp,"p.html")
if __name__=="__main__": unittest.main()
