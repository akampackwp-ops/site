import sys, tempfile, unittest
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from accessibility_audit import audit_accessibility

class AccessibilityAuditTests(unittest.TestCase):
    def test_detects_missing_names_alt_and_landmark(self):
        with tempfile.TemporaryDirectory() as tmp:
            page=Path(tmp)/"demo.html"
            page.write_text('<html><body><h1>Title</h1><input id="email"><img src="x.png"><button></button></body></html>',encoding="utf-8")
            result=audit_accessibility(page,Path(tmp)/"out")
            codes={x["code"] for x in result["issues"]}
            self.assertIn("control-no-accessible-name",codes)
            self.assertIn("image-missing-alt",codes)
            self.assertIn("interactive-no-name",codes)
            self.assertIn("missing-main-landmark",codes)
            self.assertFalse(result["approval"]["release_authorized"])

    def test_accepts_labelled_control_and_aria_name(self):
        with tempfile.TemporaryDirectory() as tmp:
            page=Path(tmp)/"demo.html"
            page.write_text('<main><label for="email">Email</label><input id="email"><button aria-label="Close"></button><img src="x.png" alt=""></main>',encoding="utf-8")
            result=audit_accessibility(page,Path(tmp)/"out")
            codes={x["code"] for x in result["issues"]}
            self.assertNotIn("control-no-accessible-name",codes)
            self.assertNotIn("interactive-no-name",codes)
            self.assertIn("empty-alt",codes)

    def test_detects_duplicate_ids_heading_skip_and_broken_aria(self):
        with tempfile.TemporaryDirectory() as tmp:
            page=Path(tmp)/"demo.html"
            page.write_text('<main><h1>A</h1><h3>B</h3><div id="x"></div><div id="x" aria-describedby="missing"></div></main>',encoding="utf-8")
            result=audit_accessibility(page,Path(tmp)/"out")
            codes={x["code"] for x in result["issues"]}
            self.assertIn("duplicate-id",codes)
            self.assertIn("heading-level-skip",codes)
            self.assertIn("broken-aria-reference",codes)

if __name__=="__main__": unittest.main()
