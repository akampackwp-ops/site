import sys,tempfile,unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from layout_audit import audit_layout,parse_css

class LayoutAuditTests(unittest.TestCase):
 def test_extracts_sections_and_estimates_measure_without_claiming_exact_fit(self):
  with tempfile.TemporaryDirectory() as tmp:
   root=Path(tmp); html=root/"p.html"; css=root/"style.css"
   html.write_text('<main><section class="hero"><h1>Hello</h1><p>Some copy here</p></section><section id="offer">Offer text</section></main>',encoding="utf-8")
   css.write_text('.hero { max-width: 800px; padding: 20px; font-size: 18px; line-height: 1.5; }',encoding="utf-8")
   result=audit_layout(html,[css],root/"out","p.html")
   self.assertEqual(len(result["sections"]),2)
   hero=result["sections"][0]
   self.assertGreater(hero["heuristic_text_measure"]["estimated_characters_per_line"],0)
   self.assertEqual(hero["heuristic_text_measure"]["status"],"rough_width_estimate_only")
   self.assertFalse(result["approval"]["text_fit_confirmed"])
 def test_media_rules_are_not_misrepresented_as_base_rules(self):
  rules=parse_css('@media(max-width:700px){.hero{font-size:14px}} .hero{max-width:900px}',"x.css")
  self.assertEqual(len(rules),2)
  media=[r for r in rules if r["media_context"]!="base"]
  base=[r for r in rules if r["media_context"]=="base"]
  self.assertEqual(media[0]["declarations"]["font-size"],"14px")
  self.assertEqual(base[0]["declarations"]["max-width"],"900px")
 def test_missing_html_fails(self):
  with tempfile.TemporaryDirectory() as tmp:
   with self.assertRaises(SystemExit):audit_layout(Path(tmp)/"missing.html")
if __name__=="__main__":unittest.main()
