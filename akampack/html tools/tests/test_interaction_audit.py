import sys, unittest
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from interaction_audit import collect_interaction_issues

class InteractionAuditTests(unittest.TestCase):
    def test_reports_missing_fragment_and_unnamed_link(self):
        issues=collect_interaction_issues({
            "links":[{"visible":True,"text":"","href":"#missing"}],
            "fragments":[{"href":"#missing","exists":False}],
            "controls":[]},[],[])
        codes={x["code"] for x in issues}
        self.assertIn("link-no-detectable-name",codes)
        self.assertIn("missing-fragment-target",codes)

    def test_reports_unfocusable_controls_and_failed_reversible_probe(self):
        issues=collect_interaction_issues({
            "links":[],"fragments":[],
            "controls":[{"visible":True,"disabled":False,"tabIndex":-1}]},
            [{"kind":"details","changed":True,"restored":False}],[])
        codes={x["code"] for x in issues}
        self.assertIn("visible-control-not-keyboard-focusable",codes)
        self.assertIn("details-toggle-probe-failed",codes)

    def test_reports_navigation_and_runtime_errors(self):
        issues=collect_interaction_issues({},[],["Uncaught error"],"Navigation timeout")
        codes={x["code"] for x in issues}
        self.assertIn("navigation-failed",codes)
        self.assertIn("javascript-runtime-error",codes)

    def test_reports_tab_activation_panel_and_restore_failures(self):
        issues=collect_interaction_issues({},[
            {"kind":"tabs","activated":True,"panel_visible":False,"restored":True},
            {"kind":"tabs","activated":False,"panel_visible":False,"restored":False}
        ],[])
        self.assertEqual(sum(x["code"]=="tab-activation-probe-failed" for x in issues),2)

    def test_accepts_successfully_restored_tab_probe(self):
        issues=collect_interaction_issues({},[
            {"kind":"tabs","activated":True,"panel_visible":True,"restored":True}
        ],[])
        self.assertFalse(any(x["code"]=="tab-activation-probe-failed" for x in issues))

    def test_reports_missing_modal_target_and_gallery_alt(self):
        issues=collect_interaction_issues({
            "modal_triggers":[{"target":"missing-modal","exists":False}],
            "galleries":[{"className":"page__gallery","images":2,"images_without_alt":1}]
        },[],[])
        codes={x["code"] for x in issues}
        self.assertIn("missing-modal-target",codes)
        self.assertIn("gallery-image-missing-alt",codes)

    def test_reports_failed_native_dialog_restore(self):
        issues=collect_interaction_issues({},[
            {"kind":"dialog","opened":True,"restored":False}
        ],[])
        self.assertIn("dialog-open-close-probe-failed",{x["code"] for x in issues})

    def test_accepts_dialog_already_open_without_mutating_it(self):
        issues=collect_interaction_issues({},[
            {"kind":"dialog","probe":"already-open","restored":True}
        ],[])
        self.assertFalse(any(x["code"]=="dialog-open-close-probe-failed" for x in issues))

if __name__=="__main__": unittest.main()
