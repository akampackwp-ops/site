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
   self.assertEqual(section["evidence"][0]["source_id"],"S01")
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

 def test_missing_blueprint_stops(self):
  with tempfile.TemporaryDirectory() as tmp:
   with self.assertRaises(SystemExit): build_writing_packet(tmp,"p.html")
if __name__=="__main__": unittest.main()
