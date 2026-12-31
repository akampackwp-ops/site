import json, sys, tempfile, unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from quality_review import review_copy

class QualityReviewTests(unittest.TestCase):
 def setup_files(self,out):
  pages=out/"pages"; pages.mkdir()
  packet={"sections":[{"section_id":"hero","evidence":[{"source_id":"S01","path":"docs-brand/company.md"}]},{"section_id":"offer","evidence":[]}]}
  (pages/"home.writing-packet.json").write_text(json.dumps(packet),encoding="utf-8")
 def test_detects_source_errors_repetition_and_missing_sections(self):
  with tempfile.TemporaryDirectory() as tmp:
   out=Path(tmp); self.setup_files(out)
   draft={"sections":[
    {"section_id":"hero","heading":"بهترین انتخاب برای شما","body":"با بهترین کیفیت در بازار","claim_ledger":[{"claim_text":"تولید روزانه ۵۰ تن","source_ids":["S99"],"source_paths":["docs-brand/wrong.md"]}]},
    {"section_id":"extra","heading":"با بهترین کیفیت در بازار","body":"بهترین انتخاب برای شما"}
   ]}
   path=out/"draft.json"; path.write_text(json.dumps(draft,ensure_ascii=False),encoding="utf-8")
   result=review_copy(out,"home.html",path)["review"]
   codes={x["code"] for x in result["findings"]}
   self.assertIn("unknown_source_id",codes); self.assertIn("missing_expected_section",codes)
   self.assertIn("generic_phrase",codes); self.assertIn("possible_repetition",codes)
   self.assertFalse(result["approval"]["html_generation_authorized"])
 def test_detects_wrong_path_and_length_budget(self):
  with tempfile.TemporaryDirectory() as tmp:
   out=Path(tmp); self.setup_files(out)
   draft={"sections":[{"section_id":"hero","heading":"متن بسیار طولانی برای آزمایش محدودیت","length_budget":{"max_characters":3},"claim_ledger":[{"claim_text":"نمونه ادعا","source_ids":["S01"],"source_paths":["docs-brand/not-company.md"]}]}]}
   path=out/"draft.json"; path.write_text(json.dumps(draft,ensure_ascii=False),encoding="utf-8")
   codes={x["code"] for x in review_copy(out,"home.html",path)["review"]["findings"]}
   self.assertIn("source_path_mismatch",codes); self.assertIn("length_budget_exceeded",codes)

 def test_numeric_claim_must_match_exact_source_excerpt_and_copy(self):
  with tempfile.TemporaryDirectory() as tmp:
   out=Path(tmp); self.setup_files(out)
   packet_path=out/"pages"/"home.writing-packet.json"
   packet=json.loads(packet_path.read_text(encoding="utf-8"))
   packet["sections"][0]["evidence"][0]["verbatim_excerpt"]="این فیلم با ضخامت ۲۰ میکرون تولید می‌شود."
   packet_path.write_text(json.dumps(packet,ensure_ascii=False),encoding="utf-8")
   draft={"sections":[{"section_id":"hero","body":"این فیلم با ضخامت ۳۰ میکرون تولید می‌شود.","claim_ledger":[
    {"claim_text":"این فیلم با ضخامت ۳۰ میکرون تولید می‌شود.","source_ids":["S01"],"source_paths":["docs-brand/company.md"]}
   ]},{"section_id":"offer"}]}
   path=out/"draft.json"; path.write_text(json.dumps(draft,ensure_ascii=False),encoding="utf-8")
   codes={x["code"] for x in review_copy(out,"home.html",path)["review"]["findings"]}
   self.assertIn("claim_value_not_in_source_excerpt",codes)

 def test_unledgered_numeric_copy_is_an_error(self):
  with tempfile.TemporaryDirectory() as tmp:
   out=Path(tmp); self.setup_files(out)
   draft={"sections":[{"section_id":"hero","body":"ضخامت محصول ۲۰ میکرون است.","claim_ledger":[]},{"section_id":"offer"}]}
   path=out/"draft.json"; path.write_text(json.dumps(draft,ensure_ascii=False),encoding="utf-8")
   codes={x["code"] for x in review_copy(out,"home.html",path)["review"]["findings"]}
   self.assertIn("unledgered_numeric_fact",codes)

 def test_claim_ledger_must_match_exact_copy_text(self):
  with tempfile.TemporaryDirectory() as tmp:
   out=Path(tmp); self.setup_files(out)
   draft={"sections":[{"section_id":"hero","body":"ظرفیت تولید ۲۰ تن است.","claim_ledger":[
    {"claim_text":"ظرفیت تولید ۳۰ تن است.","source_ids":["S01"],"source_paths":["docs-brand/company.md"]}
   ]},{"section_id":"offer"}]}
   path=out/"draft.json"; path.write_text(json.dumps(draft,ensure_ascii=False),encoding="utf-8")
   codes={x["code"] for x in review_copy(out,"home.html",path)["review"]["findings"]}
   self.assertIn("claim_not_found_in_copy",codes)
   self.assertIn("unledgered_numeric_fact",codes)

 def test_requires_packet_and_valid_draft(self):
  with tempfile.TemporaryDirectory() as tmp:
   with self.assertRaises(SystemExit): review_copy(tmp,"home.html")
if __name__=="__main__": unittest.main()
