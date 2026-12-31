import json,sys,tempfile,unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from layout_composer import compose_layout, write_composition_report

class LayoutComposerTests(unittest.TestCase):
    def test_recommends_variants_from_structure_without_mutating_input(self):
        spec={"sections":[
            {"type":"hero","heading":"Intro","image":{"src":"/hero.jpg","alt":"Factory"}},
            {"type":"cards","heading":"Services","items":[{"title":"A"},{"title":"B"}]},
            {"type":"cards","heading":"More services","items":[{"title":"C"},{"title":"D"},{"title":"E"},{"title":"F"}]},
            {"type":"stats","heading":"Facts","items":[{"value":"1"},{"value":"2"}]},
            {"type":"testimonials","heading":"Voices","items":[{"quote":"Quote"}]},
            {"type":"product-showcase","heading":"Product","items":[{"name":"Film"}]},
            {"type":"split","heading":"Story","image":{"src":"/story.jpg","alt":"Story"}}
        ]}
        before=json.loads(json.dumps(spec))
        result=compose_layout(spec,"home.html")
        self.assertEqual(spec,before)
        self.assertEqual([x["variant"] for x in result["recommendations"]],
                         ["split","compact","editorial","featured","featured","horizontal","balanced"])
        self.assertEqual(len(result["rhythm_reviews"]),1)
        self.assertFalse(result["section_order_changed"])
        self.assertTrue(all(x["apply_automatically"] is False for x in result["recommendations"]))

    def test_preserves_explicit_variant_and_reports_repeated_families(self):
        spec={"sections":[
            {"type":"hero","heading":"Intro","variant":"minimal"},
            {"type":"product-showcase","heading":"Products","variant":"grid","items":[{"name":"A"},{"name":"B"}]},
            {"type":"product-showcase","heading":"More products","items":[{"name":"C"}]}
        ]}
        result=compose_layout(spec,"catalog.html")
        self.assertEqual(result["recommendations"][0]["variant"],"minimal")
        self.assertEqual(result["recommendations"][0]["basis"],"preserved-explicit-choice")
        self.assertEqual(result["recommendations"][1]["variant"],"grid")
        self.assertEqual(result["rhythm_reviews"][0]["section_type"],"product-showcase")

    def test_rejects_missing_sections_or_non_hero_first(self):
        for spec in ({}, {"sections":[]}, {"sections":[{"type":"prose","heading":"Text"}]}):
            with self.subTest(spec=spec), self.assertRaises(ValueError):
                compose_layout(spec,"bad.html")

    def test_uses_reviewed_visual_profile_and_matches_brand_image_notes(self):
        profile={
            "confidence":"pattern_supported",
            "positive_examples_rating_4_or_5":6,
            "multimodal_vision_profile":{
                "reference_traits_from_positive_examples":{
                    "composition":[{"value":"asymmetric editorial layout","mentions":4}],
                    "palette":[{"value":"cool neutral palette","mentions":3}]
                },
                "brand_visual_assets":[
                    {"key":"brand_images:factory-line.jpg",
                     "observations":["wide production line with machinery"],
                     "possible_page_uses":["factory capacity section","manufacturing process"],
                     "uncertainties":["exact machine model not identified"]},
                    {"key":"brand_images:team.jpg",
                     "observations":["people in a meeting"],
                     "possible_page_uses":["company culture"]}
                ],
                "brand_image_count_with_vision":2
            }
        }
        result=compose_layout({"sections":[
            {"type":"hero","heading":"Introduction"},
            {"type":"split","heading":"Factory capacity and manufacturing process"}
        ]},"factory.html",profile)
        guidance=result["recommendations"][1]["visual_guidance"]
        self.assertTrue(guidance["available"])
        self.assertEqual(guidance["taste_evidence_level"],"pattern_supported")
        self.assertEqual(guidance["positive_reference_traits"]["composition"],["asymmetric editorial layout"])
        self.assertEqual(guidance["brand_image_candidates"][0]["asset_key"],"brand_images:factory-line.jpg")
        self.assertIn("exact machine model not identified",guidance["brand_image_candidates"][0]["uncertainties"])
        self.assertEqual(result["recommendations"][1]["apply_automatically"],False)

    def test_weak_visual_profile_does_not_promote_reference_traits(self):
        profile={"confidence":"insufficient_data","positive_examples_rating_4_or_5":1,
                 "multimodal_vision_profile":{"reference_traits_from_positive_examples":{
                     "palette":[{"value":"bright palette","mentions":1}]},
                     "brand_visual_assets":[]}}
        result=compose_layout({"sections":[{"type":"hero","heading":"Intro"}]},"home.html",profile)
        guidance=result["recommendations"][0]["visual_guidance"]
        self.assertEqual(guidance["positive_reference_traits"],{})
        self.assertEqual(guidance["brand_image_candidates"],[])

    def test_writes_json_and_markdown_reports(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); spec=root/"spec.json"
            spec.write_text(json.dumps({"sections":[{"type":"hero","heading":"Intro"}]}),encoding="utf-8")
            result=write_composition_report(spec,"home.html",root/"reports")
            self.assertTrue(Path(result["json_path"]).is_file())
            self.assertTrue(Path(result["markdown_path"]).is_file())
            saved=json.loads(Path(result["json_path"]).read_text(encoding="utf-8"))
            self.assertEqual(saved["page"],"home.html")


    def test_technical_showcase_variant_recommendations_respect_available_image(self):
        with_image=compose_layout({"sections":[
            {"type":"hero","heading":"Intro"},
            {"type":"technical-showcase","heading":"Specs","image":{"src":"/media/product.jpg","alt":"Product"},"items":[{},{}]}
        ]},"product.html")
        without_image=compose_layout({"sections":[
            {"type":"hero","heading":"Intro"},
            {"type":"technical-showcase","heading":"Specs","items":[{},{},{},{},{},{}]}
        ]},"product.html")
        self.assertEqual(with_image["recommendations"][1]["variant"],"split")
        self.assertEqual(without_image["recommendations"][1]["variant"],"table")


    def test_editorial_showcase_recommendations_follow_image_and_copy_rhythm(self):
        diptych=compose_layout({"sections":[
            {"type":"hero","heading":"Intro"},
            {"type":"editorial-showcase","heading":"Story","secondary_image":{"src":"/media/two.jpg"},
             "blocks":[{},{}]}
        ]},"about.html")
        essay=compose_layout({"sections":[
            {"type":"hero","heading":"Intro"},
            {"type":"editorial-showcase","heading":"Story","blocks":[{},{},{},{}]}
        ]},"about.html")
        self.assertEqual(diptych["recommendations"][1]["variant"],"diptych")
        self.assertEqual(essay["recommendations"][1]["variant"],"essay")


    def test_factory_story_variant_recommendations_use_documented_image_count(self):
        multiple_images=compose_layout({"sections":[
            {"type":"hero","heading":"Intro"},
            {"type":"factory-story","heading":"Story","image":{"src":"/media/main.jpg","alt":"Factory"},
             "chapters":[{"image":{"src":"/media/a.jpg"}},{"image":{"src":"/media/b.jpg"}}]}
        ]},"about.html")
        longer_story=compose_layout({"sections":[
            {"type":"hero","heading":"Intro"},
            {"type":"factory-story","heading":"Story","chapters":[{},{},{},{}]}
        ]},"about.html")
        self.assertEqual(multiple_images["recommendations"][1]["variant"],"editorial")
        self.assertEqual(longer_story["recommendations"][1]["variant"],"process")

if __name__=="__main__":
    unittest.main()
