import sys, unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from scenario_runner import validate_scenario, DEFAULT_VIEWPORTS

class ScenarioValidationTests(unittest.TestCase):
    def test_accepts_safe_steps_and_default_viewport_matrix(self):
        steps,viewports=validate_scenario({"steps":[
            {"action":"click","selector":"#menu"},
            {"action":"fill","selector":"input[name=q]","value":"test"},
            {"action":"expect_value","selector":"input[name=q]","expected":"test"},
            {"action":"expect_document","property":"dir","expected":"rtl"}
        ]})
        self.assertEqual(len(steps),4)
        self.assertEqual([x["name"] for x in viewports],["desktop","tablet","mobile"])
        self.assertEqual(viewports[2]["width"],390)

    def test_accepts_custom_viewports(self):
        _,viewports=validate_scenario({"steps":[{"action":"expect_visible","selector":"h1"}],
            "viewports":[{"name":"wide","width":1920,"height":1080}]})
        self.assertEqual(viewports,[{"name":"wide","width":1920,"height":1080}])

    def test_rejects_submit_and_external_navigation_flags(self):
        for data in [
            {"steps":[{"action":"click","selector":"button"}],"allow_form_submit":True},
            {"steps":[{"action":"click","selector":"a"}],"allow_external_navigation":True}
        ]:
            with self.assertRaises(ValueError): validate_scenario(data)

    def test_rejects_unsupported_actions_and_missing_selectors(self):
        for step in [
            {"action":"submit","selector":"form"},
            {"action":"click","selector":""},
            {"action":"fill","selector":"#name"},
            {"action":"expect_attribute","selector":"#x","expected":"y"},
            {"action":"expect_document","property":"class","expected":"x"}
        ]:
            with self.assertRaises(ValueError): validate_scenario({"steps":[step]})

    def test_rejects_navigation_override_and_bad_viewport_dimensions(self):
        with self.assertRaises(ValueError):
            validate_scenario({"steps":[{"action":"click","selector":"a","allow_navigation":True}]})
        with self.assertRaises(ValueError):
            validate_scenario({"steps":[{"action":"expect_visible","selector":"h1"}],
                "viewports":[{"name":"tiny","width":100,"height":100}]})

    def test_accepts_non_submitting_form_validity_and_reversible_toggle(self):
        steps,_=validate_scenario({"steps":[
            {"action":"probe_aria_toggle","selector":"#menu-toggle"},
            {"action":"expect_form_validity","selector":"form#contact","expected_valid":False}
        ]})
        self.assertEqual([x["action"] for x in steps],["probe_aria_toggle","expect_form_validity"])

    def test_rejects_invalid_form_validity_expectation_and_toggle_without_restore(self):
        for step in [
            {"action":"expect_form_validity","selector":"form","expected_valid":"false"},
            {"action":"probe_aria_toggle","selector":"#menu","restore":False}
        ]:
            with self.assertRaises(ValueError):
                validate_scenario({"steps":[step]})

if __name__=="__main__": unittest.main()
