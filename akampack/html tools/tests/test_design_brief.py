import json, sys, tempfile, unittest
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from design_brief import build_design_brief
class DesignBriefTests(unittest.TestCase):
 def test_evidence_boundaries(self):
  with tempfile.TemporaryDirectory() as tmp:
   out=Path(tmp); (out/"pages").mkdir()
   (out/"brand-docs-index.json").write_text(json.dumps([{"path":"company.md"}]),encoding="utf-8")
   (out/"images-index.json").write_text(json.dumps([{"path":"factory.jpg","width":1200}]),encoding="utf-8")
   (out/"visual-profile.json").write_text(json.dumps({"confidence":"early_pattern","positive_examples":["references:hero.webp"],"multimodal_vision_profile":{"reference_traits_from_positive_examples":{"palette":[{"value":"cool neutral"}]},"brand_visual_assets":[{"observations":["factory interior"]}]}}),encoding="utf-8")
   result=build_design_brief(out,"about.html","Introduce company","Buyers","Request quote"); b=result["brief"]
   self.assertEqual(b["evidence"]["positive_design_references"],["references:hero.webp"])
   self.assertEqual(b["evidence"]["company_images"][0]["visual_analysis_status"],"not_semantically_reviewed")
   self.assertEqual(b["evidence"]["brand_image_visual_observations"][0]["observations"],["factory interior"])
   self.assertFalse(b["readiness"]["ready_for_final_html"])
   self.assertIn("docs-brand/company.md",Path(result["markdown"]).read_text(encoding="utf-8"))
 def test_missing_sources(self):
  with tempfile.TemporaryDirectory() as tmp:
   b=build_design_brief(Path(tmp),"landing.html")["brief"]
   self.assertFalse(b["readiness"]["brand_documents_available"]); self.assertFalse(b["readiness"]["ready_for_final_html"])
if __name__=="__main__": unittest.main()