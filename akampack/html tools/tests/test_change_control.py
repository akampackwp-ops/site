import json, os, sys, tempfile, unittest
from unittest.mock import patch
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from change_control import build_change_plan, apply_change_plan, rollback_change_plan

class ChangeControlTests(unittest.TestCase):
    def setup_project(self, root):
        out=Path(root)/"output"; pages=out/"pages"; pages.mkdir(parents=True)
        (pages/"demo.html").write_text("<main><h1>Old</h1></main>\n",encoding="utf-8")
        (out/"style-new.css").write_text("/* demo.html */\n.old { color: red; }\n/* END demo.html */\n",encoding="utf-8")
        return out

    def test_plan_apply_and_rollback_html(self):
        with tempfile.TemporaryDirectory() as tmp:
            out=self.setup_project(tmp); spec=Path(tmp)/"changes.json"; plan=out/"pages"/"demo.change-plan.json"
            spec.write_text(json.dumps({"changes":[{"id":"C1","target_file":"pages/demo.html",
                "original_text":"Old","replacement_text":"New","rationale":"approved copy fix"}]}),encoding="utf-8")
            built=build_change_plan(out,"demo.html",spec,plan)
            self.assertEqual(built["plan"]["status"],"ready_for_explicit_approval")
            with self.assertRaises(SystemExit): apply_change_plan(out,plan,False)
            result=apply_change_plan(out,plan,True)
            self.assertEqual(result["status"],"applied_with_backups")
            self.assertIn("New",(out/"pages/demo.html").read_text(encoding="utf-8"))
            rollback_change_plan(out,plan)
            self.assertIn("Old",(out/"pages/demo.html").read_text(encoding="utf-8"))

    def test_css_patch_is_confined_to_named_page_block(self):
        with tempfile.TemporaryDirectory() as tmp:
            out=self.setup_project(tmp); spec=Path(tmp)/"changes.json"; plan=out/"pages"/"demo.change-plan.json"
            spec.write_text(json.dumps({"changes":[{"target_file":"style-new.css","original_text":"color: red",
                "replacement_text":"color: blue"}]}),encoding="utf-8")
            result=build_change_plan(out,"demo.html",spec,plan)
            self.assertEqual(result["plan"]["changes"][0]["status"],"ready")

    def test_rejects_shared_assets_and_duplicate_anchors(self):
        with tempfile.TemporaryDirectory() as tmp:
            out=self.setup_project(tmp); (out/"style.css").write_text(".x{}",encoding="utf-8")
            spec=Path(tmp)/"changes.json"; plan=out/"pages"/"demo.change-plan.json"
            spec.write_text(json.dumps({"changes":[
                {"target_file":"style.css","original_text":".x{}","replacement_text":".y{}"},
                {"target_file":"pages/demo.html","original_text":"<main>","replacement_text":"<main class='x'>"}
            ]}),encoding="utf-8")
            result=build_change_plan(out,"demo.html",spec,plan)
            self.assertEqual(result["plan"]["changes"][0]["status"],"rejected")
            self.assertEqual(result["plan"]["changes"][1]["status"],"ready")

    def test_multi_file_rollback_preflights_all_targets_before_restoring(self):
        with tempfile.TemporaryDirectory() as tmp:
            out=self.setup_project(tmp); spec=Path(tmp)/"changes.json"; plan=out/"pages"/"demo.change-plan.json"
            spec.write_text(json.dumps({"changes":[
                {"target_file":"pages/demo.html","original_text":"Old","replacement_text":"New"},
                {"target_file":"style-new.css","original_text":"color: red","replacement_text":"color: blue"}
            ]}),encoding="utf-8")
            build_change_plan(out,"demo.html",spec,plan)
            apply_change_plan(out,plan,True)
            html=(out/"pages/demo.html").read_text(encoding="utf-8")
            (out/"style-new.css").write_text("/* demo.html */\\n.external { color: green; }\\n/* END demo.html */\\n",encoding="utf-8")
            with self.assertRaises(SystemExit): rollback_change_plan(out,plan)
            self.assertEqual((out/"pages/demo.html").read_text(encoding="utf-8"),html)
            self.assertIn("external",(out/"style-new.css").read_text(encoding="utf-8"))

    def test_staging_failure_cleans_temporary_files_without_touching_sources(self):
        with tempfile.TemporaryDirectory() as tmp:
            out=self.setup_project(tmp); spec=Path(tmp)/"changes.json"; plan=out/"pages"/"demo.change-plan.json"
            html=out/"pages"/"demo.html"; css=out/"style-new.css"
            original_html=html.read_bytes(); original_css=css.read_bytes()
            spec.write_text(json.dumps({"changes":[
                {"target_file":"pages/demo.html","original_text":"Old","replacement_text":"New"},
                {"target_file":"style-new.css","original_text":"color: red","replacement_text":"color: blue"}
            ]}),encoding="utf-8")
            build_change_plan(out,"demo.html",spec,plan)
            import change_control
            real_mkstemp=change_control.tempfile.mkstemp
            calls={"count":0}
            def fail_second_stage(*args, **kwargs):
                calls["count"]+=1
                if calls["count"]==2:
                    raise OSError("simulated staging failure")
                return real_mkstemp(*args, **kwargs)
            with patch("change_control.tempfile.mkstemp", side_effect=fail_second_stage):
                with self.assertRaisesRegex(OSError, "simulated staging failure"):
                    apply_change_plan(out,plan,True)
            self.assertEqual(html.read_bytes(),original_html)
            self.assertEqual(css.read_bytes(),original_css)
            self.assertEqual(list(out.rglob("*.staged")), [])

    def test_partial_multi_file_apply_failure_restores_already_replaced_files(self):
        with tempfile.TemporaryDirectory() as tmp:
            out=self.setup_project(tmp); spec=Path(tmp)/"changes.json"; plan=out/"pages"/"demo.change-plan.json"
            html=out/"pages"/"demo.html"; css=out/"style-new.css"
            original_html=html.read_bytes(); original_css=css.read_bytes()
            spec.write_text(json.dumps({"changes":[
                {"target_file":"pages/demo.html","original_text":"Old","replacement_text":"New"},
                {"target_file":"style-new.css","original_text":"color: red","replacement_text":"color: blue"}
            ]}),encoding="utf-8")
            build_change_plan(out,"demo.html",spec,plan)
            real_replace=os.replace
            failed={"done":False}
            def fail_second_once(source, destination):
                if Path(destination).name == "style-new.css" and not failed["done"]:
                    failed["done"]=True
                    raise OSError("simulated second-file replacement failure")
                return real_replace(source, destination)
            with patch("change_control.os.replace", side_effect=fail_second_once):
                with self.assertRaisesRegex(SystemExit, "were restored"):
                    apply_change_plan(out,plan,True)
            self.assertTrue(failed["done"], "the simulated second-file failure must occur on every platform")
            self.assertEqual(html.read_bytes(),original_html)
            self.assertEqual(css.read_bytes(),original_css)
            state=json.loads(plan.read_text(encoding="utf-8"))
            self.assertFalse(state["applied"])
            self.assertTrue(list((out/"change-backups").rglob("demo.html")))

    def test_stale_source_hash_prevents_apply(self):
        with tempfile.TemporaryDirectory() as tmp:
            out=self.setup_project(tmp); spec=Path(tmp)/"changes.json"; plan=out/"pages"/"demo.change-plan.json"
            spec.write_text(json.dumps({"changes":[{"target_file":"pages/demo.html","original_text":"Old","replacement_text":"New"}]}),encoding="utf-8")
            build_change_plan(out,"demo.html",spec,plan)
            (out/"pages/demo.html").write_text("External edit",encoding="utf-8")
            with self.assertRaises(SystemExit): apply_change_plan(out,plan,True)

if __name__ == "__main__": unittest.main()
