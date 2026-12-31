import sys, unittest
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from interaction_audit import collect_interaction_issues

class InteractionAuditTests(unittest.TestCase):
    def test_interaction_dependency_graph_maps_controls_forms_and_fragment_links(self):
        from interaction_audit import summarize_interaction_dependencies
        inventory = {
            "controls": [{"id": "menu-button", "tag": "button", "name": "Menu",
                          "role": "button", "controls": "site-menu", "visible": True,
                          "disabled": False, "tabIndex": 0}],
            "forms": [{"id": "contact", "action": "/contact", "method": "post",
                       "fields": [{"name": "email", "type": "email", "required": True, "disabled": False}]}],
            "links": [{"text": "Contact section", "href": "#contact"}],
            "modal_triggers": [{"label": "Open video", "target": "video-dialog"}],
            "dialogs": [{"id": "video-dialog", "open": False, "modal": False}],
            "galleries": [{"className": "page__gallery", "images": 3, "images_without_alt": 0, "captions": 2}],
            "details": [{"summary": "More", "open": False}]
        }
        graph = summarize_interaction_dependencies(inventory)
        relations = {edge["relation"] for edge in graph["edges"]}
        self.assertIn("aria-controls", relations)
        self.assertIn("contains-field", relations)
        self.assertIn("fragment-navigation", relations)
        self.assertIn("opens-target", relations)
        self.assertTrue(any(node["kind"] == "gallery" for node in graph["nodes"]))
        self.assertTrue(any(node["kind"] == "dialog" for node in graph["nodes"]))

    def test_interaction_dependency_graph_maps_data_attributes_to_interaction_contexts(self):
        from interaction_audit import summarize_interaction_dependencies
        inventory = {
            "data_attribute_elements": [
                {"id": "menu-trigger", "tag": "button", "classes": ["menu-toggle"],
                 "attributes": ["data-menu-toggle"], "contexts": ["accessible-control"]},
                {"id": "video-open", "tag": "button", "classes": ["video-button"],
                 "attributes": ["data-open"], "contexts": ["modal-trigger"]},
                {"id": "tabs-root", "tag": "div", "classes": ["tabs"],
                 "attributes": ["data-tabs"], "contexts": ["tabs"]},
                {"id": "gallery-item", "tag": "figure", "classes": ["photo"],
                 "attributes": ["data-gallery-item"], "contexts": ["gallery"]}
            ]
        }
        graph = summarize_interaction_dependencies(inventory)
        contracts = graph["data_attribute_contracts"]
        self.assertEqual(contracts["data-menu-toggle"]["contexts"], ["accessible-control"])
        self.assertEqual(contracts["data-open"]["count"], 1)
        self.assertEqual(contracts["data-tabs"]["contexts"], ["tabs"])
        self.assertEqual(contracts["data-gallery-item"]["contexts"], ["gallery"])
        self.assertTrue(any(edge["relation"] == "declares-data-attribute" for edge in graph["edges"]))

    def test_required_form_control_without_accessible_name_is_error(self):
        issues = collect_interaction_issues({
            "forms": [{
                "id": "contact",
                "fields": [{
                    "id": "email", "type": "email", "required": True,
                    "visible": True, "disabled": False, "hasAccessibleName": False
                }]
            }]
        }, [], [])
        finding = next(item for item in issues if item["code"] == "required-form-control-no-accessible-name")
        self.assertEqual(finding["form"], "contact")
        self.assertEqual(finding["element"]["id"], "email")

    def test_labeled_required_form_control_has_no_accessible_name_error(self):
        issues = collect_interaction_issues({
            "forms": [{
                "id": "contact",
                "fields": [{
                    "id": "email", "type": "email", "required": True,
                    "visible": True, "disabled": False, "hasAccessibleName": True
                }]
            }]
        }, [], [])
        self.assertNotIn("required-form-control-no-accessible-name", [item["code"] for item in issues])

    def test_hidden_or_disabled_required_form_control_is_not_flagged(self):
        issues = collect_interaction_issues({
            "forms": [{
                "id": "contact",
                "fields": [
                    {"required": True, "visible": False, "disabled": False, "hasAccessibleName": False},
                    {"required": True, "visible": True, "disabled": True, "hasAccessibleName": False}
                ]
            }]
        }, [], [])
        self.assertNotIn("required-form-control-no-accessible-name", [item["code"] for item in issues])

    def test_detects_repeated_keyboard_focus_stop(self):
        sequence = [
            {"tag": "button", "id": "stuck", "text": "Stuck"},
            {"tag": "button", "id": "stuck", "text": "Stuck"},
            {"tag": "button", "id": "next", "text": "Next"}
        ]
        issues = collect_interaction_issues({}, [], [], None, sequence)
        stalled = [item for item in issues if item["code"] == "keyboard-focus-stalled"]
        self.assertEqual(len(stalled), 1)
        self.assertEqual(stalled[0]["step"], 2)

    def test_reports_positive_tabindex_elements(self):
        issues = collect_interaction_issues({
            "positiveTabindexElements": [
                {"id": "priority-link", "tag": "a", "tabIndex": 3, "documentIndex": 4}
            ]
        }, [], [])
        finding = next(item for item in issues if item["code"] == "positive-tabindex-in-document")
        self.assertEqual(finding["element"]["tabIndex"], 3)

    def test_does_not_report_focus_stall_when_sequence_advances(self):
        sequence = [
            {"tag": "button", "id": "one", "text": "One"},
            {"tag": "a", "id": "two", "text": "Two"},
            {"tag": "input", "id": "three", "text": "Three"}
        ]
        issues = collect_interaction_issues({}, [], [], None, sequence)
        self.assertNotIn("keyboard-focus-stalled", [item["code"] for item in issues])

    def test_flags_visible_menu_trigger_not_seen_in_keyboard_traversal(self):
        issues = collect_interaction_issues({
            "controls": [{
                "id": "main-menu-toggle", "tag": "button", "name": "Menu",
                "visible": True, "disabled": False, "tabIndex": 0,
                "haspopup": "menu", "controls": "main-menu",
                "controls_target_exists": True
            }]
        }, [], [], None, [{"id": "search", "text": "Search"}])
        self.assertIn("menu-trigger-not-seen-in-tab-traversal", [item["code"] for item in issues])

    def test_accepts_menu_trigger_seen_in_keyboard_traversal(self):
        issues = collect_interaction_issues({
            "controls": [{
                "id": "main-menu-toggle", "tag": "button", "name": "Menu",
                "visible": True, "disabled": False, "tabIndex": 0,
                "haspopup": "menu", "controls": "main-menu",
                "controls_target_exists": True
            }]
        }, [], [], None, [{"id": "main-menu-toggle", "text": "Menu"}])
        self.assertNotIn("menu-trigger-not-seen-in-tab-traversal", [item["code"] for item in issues])

    def test_reports_broken_aria_menu_and_expanded_control_relationships(self):
        issues = collect_interaction_issues({
            "controls": [
                {"tag": "button", "name": "Open menu", "visible": True, "disabled": False,
                 "tabIndex": 0, "haspopup": "menu", "controls": "missing-menu",
                 "controls_target_exists": False, "expanded": "false"},
                {"tag": "button", "name": "Expand", "visible": True, "disabled": False,
                 "tabIndex": 0, "expanded": "true", "controls": ""},
                {"tag": "button", "name": "Wrong popup", "visible": True, "disabled": False,
                 "tabIndex": 0, "haspopup": "menu", "controls": "dialog-target",
                 "controls_target_exists": True, "controls_target_role": "dialog"}
            ]
        }, [], [])
        codes = [item["code"] for item in issues]
        self.assertIn("aria-controls-target-missing", codes)
        self.assertIn("expanded-control-without-target-reference", codes)
        self.assertIn("menu-popup-target-role-mismatch", codes)

    def test_accepts_aria_menu_with_existing_menu_role_target(self):
        issues = collect_interaction_issues({
            "controls": [{
                "tag": "button", "name": "Open actions", "visible": True,
                "disabled": False, "tabIndex": 0, "haspopup": "menu",
                "controls": "actions-menu", "controls_target_exists": True,
                "controls_target_role": "menu", "expanded": "false"
            }]
        }, [], [])
        self.assertFalse(any(item["code"] in {
            "aria-controls-target-missing", "menu-popup-target-role-mismatch"
        } for item in issues))

    def test_reports_tab_groups_with_missing_panel_and_missing_selection(self):
        issues = collect_interaction_issues({
            "tab_groups": [
                {"id": "product-tabs", "tabs": [
                    {"label": "Details", "controls": "details-panel", "panel_exists": True, "selected": False},
                    {"label": "Specs", "controls": "missing-panel", "panel_exists": False, "selected": False},
                    {"label": "FAQ", "controls": "", "panel_exists": False, "selected": False}
                ]}
            ]
        }, [], [])
        codes = [item["code"] for item in issues]
        self.assertIn("tab-panel-target-missing", codes)
        self.assertIn("tab-without-panel-reference", codes)
        self.assertIn("tab-group-without-selected-tab", codes)

    def test_reports_tab_group_without_any_tab_controls(self):
        issues = collect_interaction_issues({"tab_groups": [{"id": "empty-tabs", "tabs": []}]}, [], [])
        self.assertIn("tab-group-without-tabs", [item["code"] for item in issues])

    def test_interaction_dependency_graph_is_empty_for_unrelated_inventory(self):
        from interaction_audit import summarize_interaction_dependencies
        graph = summarize_interaction_dependencies({})
        self.assertEqual(graph["nodes"], [])
        self.assertEqual(graph["edges"], [])
        self.assertEqual(graph["shared_targets"], [])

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


    def test_reports_invalid_field_without_associated_error_or_help_text(self):
        issues = collect_interaction_issues({"forms": [{"id": "signup", "fields": [
            {"id": "email", "visible": True, "disabled": False, "ariaInvalid": "true",
             "ariaErrormessage": "", "ariaErrormessageTarget": None, "ariaDescribedbyTargets": []}
        ]}]}, [], [])
        self.assertIn("invalid-form-control-without-associated-text", [x["code"] for x in issues])

    def test_reports_missing_aria_errormessage_target(self):
        issues = collect_interaction_issues({"forms": [{"id": "signup", "fields": [
            {"id": "email", "visible": True, "disabled": False, "ariaInvalid": "true",
             "ariaErrormessage": "email-error", "ariaErrormessageTarget": False,
             "ariaErrormessageText": "", "ariaDescribedbyTargets": []}
        ]}]}, [], [])
        self.assertIn("aria-errormessage-target-missing", [x["code"] for x in issues])

    def test_accepts_invalid_field_with_linked_error_text(self):
        issues = collect_interaction_issues({"forms": [{"id": "signup", "fields": [
            {"id": "email", "visible": True, "disabled": False, "ariaInvalid": "true",
             "ariaErrormessage": "email-error", "ariaErrormessageTarget": True,
             "ariaErrormessageText": "Enter a valid email address.",
             "ariaDescribedbyTargets": []}
        ]}]}, [], [])
        codes = [x["code"] for x in issues]
        self.assertNotIn("invalid-form-control-without-associated-text", codes)
        self.assertNotIn("aria-errormessage-target-missing", codes)

    def test_accepts_invalid_field_with_describedby_help_or_error_text(self):
        issues = collect_interaction_issues({"forms": [{"id": "signup", "fields": [
            {"id": "email", "visible": True, "disabled": False, "ariaInvalid": "true",
             "ariaErrormessage": "", "ariaErrormessageTarget": None,
             "ariaDescribedbyTargets": [{"id": "email-help", "exists": True, "text": "Use your work email."}]}
        ]}]}, [], [])
        self.assertNotIn("invalid-form-control-without-associated-text", [x["code"] for x in issues])


    def test_reports_error_summary_without_field_links(self):
        issues = collect_interaction_issues({"forms": [{"id": "contact", "fields": [
            {"id": "email", "visible": True, "disabled": False, "ariaInvalid": "true"}
        ], "errorSummaries": [{"id": "form-errors", "text": "Please correct the highlighted fields.", "linkedFieldIds": [], "missingTargets": []}]}]}, [], [])
        self.assertIn("form-error-summary-without-field-links", [x["code"] for x in issues])

    def test_reports_error_summary_link_to_missing_target(self):
        issues = collect_interaction_issues({"forms": [{"id": "contact", "fields": [],
            "errorSummaries": [{"id": "form-errors", "text": "Email is invalid.", "linkedFieldIds": [], "missingTargets": ["email-field"]}]}]}, [], [])
        self.assertIn("form-error-summary-link-target-missing", [x["code"] for x in issues])

    def test_reports_invalid_field_not_linked_from_summary(self):
        issues = collect_interaction_issues({"forms": [{"id": "contact", "fields": [
            {"id": "email", "visible": True, "disabled": False, "ariaInvalid": "true"},
            {"id": "phone", "visible": True, "disabled": False, "ariaInvalid": "true"}
        ], "errorSummaries": [{"id": "form-errors", "text": "Email needs attention.", "linkedFieldIds": ["email"], "missingTargets": []}]}]}, [], [])
        self.assertIn("invalid-field-not-linked-from-error-summary", [x["code"] for x in issues])

    def test_accepts_error_summary_with_valid_field_link(self):
        issues = collect_interaction_issues({"forms": [{"id": "contact", "fields": [
            {"id": "email", "visible": True, "disabled": False, "ariaInvalid": "true"}
        ], "errorSummaries": [{"id": "form-errors", "text": "Email is invalid.", "linkedFieldIds": ["email"], "missingTargets": []}]}]}, [], [])
        self.assertFalse(any(x["code"] in {"form-error-summary-without-field-links", "form-error-summary-link-target-missing", "invalid-field-not-linked-from-error-summary"} for x in issues))


    def test_reports_missing_and_empty_aria_describedby_targets(self):
        issues = collect_interaction_issues({"forms": [{"id": "contact", "fields": [
            {"id": "email", "visible": True, "disabled": False, "ariaDescribedbyTargets": [
                {"id": "missing-help", "exists": False, "text": ""},
                {"id": "empty-help", "exists": True, "text": ""}
            ]}
        ]}]}, [], [])
        codes = [x["code"] for x in issues]
        self.assertIn("aria-describedby-target-missing", codes)
        self.assertIn("aria-describedby-target-empty", codes)

    def test_accepts_populated_aria_describedby_target(self):
        issues = collect_interaction_issues({"forms": [{"id": "contact", "fields": [
            {"id": "email", "visible": True, "disabled": False, "ariaDescribedbyTargets": [
                {"id": "email-help", "exists": True, "text": "Use your work email."}
            ]}
        ]}]}, [], [])
        self.assertNotIn("aria-describedby-target-missing", [x["code"] for x in issues])
        self.assertNotIn("aria-describedby-target-empty", [x["code"] for x in issues])

    def test_reports_error_summary_link_outside_its_form(self):
        issues = collect_interaction_issues({"forms": [{"id": "contact", "fields": [],
            "errorSummaries": [{"id": "errors", "text": "Fix this field.", "linkedFieldIds": [],
                                "missingTargets": [], "outsideFormTargets": ["other-form-field"]}]}]}, [], [])
        self.assertIn("form-error-summary-link-outside-form", [x["code"] for x in issues])


    def test_optional_form_control_without_accessible_name_is_error(self):
        issues = collect_interaction_issues({"forms": [{"id": "contact", "fields": [
            {"id": "nickname", "visible": True, "disabled": False, "required": False, "hasAccessibleName": False}
        ]}]}, [], [])
        self.assertIn("form-control-no-accessible-name", [x["code"] for x in issues])

    def test_optional_form_control_with_accessible_name_is_accepted(self):
        issues = collect_interaction_issues({"forms": [{"id": "contact", "fields": [
            {"id": "nickname", "visible": True, "disabled": False, "required": False, "hasAccessibleName": True}
        ]}]}, [], [])
        self.assertNotIn("form-control-no-accessible-name", [x["code"] for x in issues])


    def test_reports_radio_group_without_fieldset(self):
        issues = collect_interaction_issues({"forms": [{"id": "survey", "fields": [
            {"type": "radio", "name": "plan", "visible": True, "disabled": False},
            {"type": "radio", "name": "plan", "visible": True, "disabled": False}
        ]}]}, [], [])
        self.assertIn("related-choice-controls-without-fieldset", [x["code"] for x in issues])

    def test_reports_fieldset_without_legend(self):
        issues = collect_interaction_issues({"forms": [{"id": "survey", "fields": [
            {"type": "radio", "name": "plan", "fieldsetId": "plans", "fieldsetLegend": "",
             "visible": True, "disabled": False},
            {"type": "radio", "name": "plan", "fieldsetId": "plans", "fieldsetLegend": "",
             "visible": True, "disabled": False}
        ], "fieldsetGroups": [{"id": "plans", "visible": True, "controlCount": 2, "hasLegend": False}]}]}, [], [])
        codes = [x["code"] for x in issues]
        self.assertIn("choice-fieldset-without-legend", codes)
        self.assertIn("fieldset-without-legend", codes)

    def test_accepts_radio_group_with_fieldset_legend(self):
        issues = collect_interaction_issues({"forms": [{"id": "survey", "fields": [
            {"type": "radio", "name": "plan", "fieldsetId": "plans", "fieldsetLegend": "Choose a plan",
             "visible": True, "disabled": False},
            {"type": "radio", "name": "plan", "fieldsetId": "plans", "fieldsetLegend": "Choose a plan",
             "visible": True, "disabled": False}
        ], "fieldsetGroups": [{"id": "plans", "visible": True, "controlCount": 2, "hasLegend": True}]}]}, [], [])
        codes = [x["code"] for x in issues]
        self.assertNotIn("related-choice-controls-without-fieldset", codes)
        self.assertNotIn("choice-fieldset-without-legend", codes)
        self.assertNotIn("fieldset-without-legend", codes)


    def test_reports_multiple_current_form_steps(self):
        issues = collect_interaction_issues({"forms": [{"id": "wizard", "fields": [], "fieldsetGroups": [],
            "stepIndicators": [
                {"visible": True, "ariaCurrent": "step"},
                {"visible": True, "ariaCurrent": "step"}
            ]}]}, [], [])
        self.assertIn("multiple-current-form-steps", [x["code"] for x in issues])

    def test_reports_progressbar_without_accessible_name_and_bad_range(self):
        issues = collect_interaction_issues({"forms": [{"id": "wizard", "fields": [], "fieldsetGroups": [],
            "stepIndicators": [{"visible": True, "role": "progressbar", "accessibleName": False,
                                "valueNow": 120, "valueMin": 0, "valueMax": 100}]}]}, [], [])
        codes = [x["code"] for x in issues]
        self.assertIn("form-progressbar-no-accessible-name", codes)
        self.assertIn("form-progressbar-value-out-of-range", codes)

    def test_accepts_named_progressbar_with_valid_range(self):
        issues = collect_interaction_issues({"forms": [{"id": "wizard", "fields": [], "fieldsetGroups": [],
            "stepIndicators": [{"visible": True, "role": "progressbar", "accessibleName": True,
                                "valueNow": 2, "valueMin": 1, "valueMax": 4}]}]}, [], [])
        codes = [x["code"] for x in issues]
        self.assertNotIn("form-progressbar-no-accessible-name", codes)
        self.assertNotIn("form-progressbar-value-out-of-range", codes)


    def test_reports_form_control_missing_from_complete_tab_traversal(self):
        inventory = {"focusableCount": 2, "forms": [{"id": "contact", "fields": [
            {"id": "name", "name": "name", "type": "text", "visible": True, "disabled": False, "tabIndex": 0},
            {"id": "email", "name": "email", "type": "email", "visible": True, "disabled": False, "tabIndex": 0}
        ]}]}
        focus = [{"id": "name", "name": "name", "type": "text", "formId": "contact", "tabIndex": 0, "documentIndex": 10}]
        issues = collect_interaction_issues(inventory, [], [], focus_sequence=focus)
        self.assertIn("form-control-not-seen-in-tab-traversal", [x["code"] for x in issues])

    def test_reports_form_tab_order_reversal(self):
        inventory = {"focusableCount": 2, "forms": [{"id": "contact", "fields": []}]}
        focus = [
            {"id": "email", "name": "email", "type": "email", "formId": "contact", "tabIndex": 0, "documentIndex": 20},
            {"id": "name", "name": "name", "type": "text", "formId": "contact", "tabIndex": 0, "documentIndex": 10}
        ]
        issues = collect_interaction_issues(inventory, [], [], focus_sequence=focus)
        self.assertIn("form-tab-order-differs-from-dom-order", [x["code"] for x in issues])

    def test_does_not_claim_missing_form_focus_when_traversal_is_truncated(self):
        inventory = {"focusableCount": 45, "forms": [{"id": "contact", "fields": [
            {"id": "email", "name": "email", "type": "email", "visible": True, "disabled": False, "tabIndex": 0}
        ]}]}
        issues = collect_interaction_issues(inventory, [], [], focus_sequence=[])
        self.assertNotIn("form-control-not-seen-in-tab-traversal", [x["code"] for x in issues])


    def test_reports_unnamed_radiogroup(self):
        issues = collect_interaction_issues({"forms": [{"id": "survey", "fields": [],
            "semanticGroups": [{"id": "choices", "role": "radiogroup", "visible": True,
                                "controlCount": 3, "accessibleName": False}]}]}, [], [])
        found = [x for x in issues if x["code"] == "semantic-form-group-no-accessible-name"]
        self.assertEqual(len(found), 1)
        self.assertEqual(found[0]["severity"], "error")

    def test_reports_unnamed_generic_form_group_as_warning(self):
        issues = collect_interaction_issues({"forms": [{"id": "survey", "fields": [],
            "semanticGroups": [{"id": "address", "role": "group", "visible": True,
                                "controlCount": 2, "accessibleName": False}]}]}, [], [])
        found = [x for x in issues if x["code"] == "semantic-form-group-no-accessible-name"]
        self.assertEqual(len(found), 1)
        self.assertEqual(found[0]["severity"], "warning")

    def test_accepts_named_semantic_form_group(self):
        issues = collect_interaction_issues({"forms": [{"id": "survey", "fields": [],
            "semanticGroups": [{"id": "choices", "role": "radiogroup", "visible": True,
                                "controlCount": 3, "accessibleName": True}]}]}, [], [])
        self.assertNotIn("semantic-form-group-no-accessible-name", [x["code"] for x in issues])


    def test_reports_label_control_overlap(self):
        inventory = {"forms": [{"id": "contact", "fields": [{
            "id": "email", "visible": True, "disabled": False,
            "visualRect": {"x": 20, "y": 40, "width": 180, "height": 32},
            "labelGeometry": [{"visible": True, "containsControl": False,
                               "rect": {"x": 20, "y": 30, "width": 180, "height": 32}}]
        }]}]}
        issues = collect_interaction_issues(inventory, [], [])
        self.assertIn("form-label-control-visual-overlap", [x["code"] for x in issues])

    def test_reports_large_label_control_gap(self):
        inventory = {"forms": [{"id": "contact", "fields": [{
            "id": "email", "visible": True, "disabled": False,
            "visualRect": {"x": 20, "y": 120, "width": 180, "height": 32},
            "labelGeometry": [{"visible": True, "containsControl": False,
                               "rect": {"x": 20, "y": 20, "width": 180, "height": 24}}]
        }]}]}
        issues = collect_interaction_issues(inventory, [], [])
        found = [x for x in issues if x["code"] == "form-label-control-large-visual-gap"]
        self.assertEqual(len(found), 1)
        self.assertEqual(found[0]["gap_px"], 76.0)

    def test_ignores_wrapping_label_and_normal_label_spacing(self):
        inventory = {"forms": [{"id": "contact", "fields": [{
            "id": "accept", "visible": True, "disabled": False,
            "visualRect": {"x": 20, "y": 40, "width": 16, "height": 16},
            "labelGeometry": [{"visible": True, "containsControl": True,
                               "rect": {"x": 16, "y": 36, "width": 150, "height": 24}}]
        }, {
            "id": "email", "visible": True, "disabled": False,
            "visualRect": {"x": 20, "y": 100, "width": 180, "height": 32},
            "labelGeometry": [{"visible": True, "containsControl": False,
                               "rect": {"x": 20, "y": 68, "width": 180, "height": 24}}]
        }]}]}
        codes = [x["code"] for x in collect_interaction_issues(inventory, [], [])]
        self.assertNotIn("form-label-control-visual-overlap", codes)
        self.assertNotIn("form-label-control-large-visual-gap", codes)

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
