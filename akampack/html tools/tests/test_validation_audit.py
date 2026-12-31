import sys,tempfile,unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from validation_audit import audit_page
class ValidationAuditTests(unittest.TestCase):
 def test_detects_html_issues(self):
  with tempfile.TemporaryDirectory() as t:
   p=Path(t)/"demo.html"; p.write_text('<html><body><h1>A</h1><h1>B</h1><i id="x"></i><b id="x"></b><img src="lost.png"><a href="missing.html">x</a><button onclick="go()" style="color:red">go</button></body></html>')
   r=audit_page(p,[],Path(t)/"reports"); codes={x["code"] for x in r["findings"]}
   self.assertTrue({"duplicate-id","missing-charset","missing-viewport","image-alt-missing","missing-local-reference","inline-style","inline-event-handler","multiple-h1"}.issubset(codes))
 def test_css_conflicts(self):
  with tempfile.TemporaryDirectory() as t:
   root=Path(t); p=root/"x.html"; p.write_text('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"></head><body><h1>Title</h1></body></html>')
   a=root/"a.css"; b=root/"b.css"; a.write_text(".card { color:red; }"); b.write_text(".card { color:blue; }")
   self.assertIn("selector-property-conflict",{x["code"] for x in audit_page(p,[a,b])["findings"]})
 def test_clean_report_never_approves_production(self):
  with tempfile.TemporaryDirectory() as t:
   p=Path(t)/"x.html"; p.write_text('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"></head><body><h1>Title</h1></body></html>')
   r=audit_page(p); self.assertEqual(r["summary"]["status"],"no_static_findings"); self.assertFalse(r["approval"]["production_ready"])
if __name__=="__main__": unittest.main()
