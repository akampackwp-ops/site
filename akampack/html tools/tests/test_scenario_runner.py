import sys, unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from scenario_runner import validate_scenario

class ScenarioValidationTests(unittest.TestCase):
    def test_accepts_explicit_safe_steps(self):
        steps=validate_scenario({"steps":[
            {"action":"click","selector":"#menu"},
            {"action":"fill","selector":"input[name=q]","value":"test"},
            {"action":"expect_text","selector":"h1","expected":"Welcome"}
        ]})
        self.assertEqual(len(steps),3)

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
            {"action":"expect_attribute","selector":"#x","expected":"y"}
        ]:
            with self.assertRaises(ValueError): validate_scenario({"steps":[step]})

    def test_rejects_navigation_override(self):
        with self.assertRaises(ValueError):
            validate_scenario({"steps":[{"action":"click","selector":"a","allow_navigation":True}]})

if __name__=="__main__": unittest.main()
