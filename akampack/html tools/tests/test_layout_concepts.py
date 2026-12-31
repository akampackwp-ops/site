import json,sys,tempfile,unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from layout_concepts import generate_concepts, write_concepts

class LayoutConceptTests(unittest.TestCase):
    def setUp(self):
        self.spec={"page":{"title":"Company"},"sections":[
            {"type":"hero","heading":"Welcome","image":{"src":"/hero.jpg","alt":"Factory"}},
            {"type":"split","heading":"Our process","image":{"src":"/process.jpg","alt":"Process"}},
            {"type":"cards","heading":"Services","items":[{"title":"A"},{"title":"B"}]},
            {"type":"stats","heading":"Facts","items":[{"value":"10"}]},
            {"type":"testimonials","heading":"Voices","items":[{"quote":"Sourced quote"}]},
            {"type":"product-showcase","heading":"Products","items":[{"name":"Film"}]},
            {"type":"prose","heading":"Details","body":"Existing copy remains."}
        ]}

    def test_generates_three_distinct_variant_concepts_without_mutating_source(self):
        before=json.loads(json.dumps(self.spec))
        result=generate_concepts(self.spec,"company.html")
        self.assertEqual(self.spec,before)
        self.assertEqual([x["id"] for x in result["concepts"]],["narrative","image-led","conversion"])
        maps=[]
        for concept in result["concepts"]:
            maps.append({x["section_index"]:x["to"] for x in concept["variant_changes"] if x["status"]=="proposed"})
            self.assertFalse(concept["section_order_changed"])
            self.assertFalse(concept["content_changed"])
            self.assertTrue(concept["requires_human_review"])
            self.assertFalse(concept["build_automatically"])
        self.assertEqual(len({json.dumps(x,sort_keys=True) for x in maps}),3)
        self.assertEqual(self.spec["sections"][0].get("variant"),None)

    def test_preserves_explicit_variants_and_does_not_split_text_only_hero(self):
        spec={"sections":[{"type":"hero","heading":"Welcome","variant":"centered"},
                          {"type":"cards","heading":"Cards","variant":"compact","items":[{"title":"A"}]}]}
        result=generate_concepts(spec,"page.html")
        for concept in result["concepts"]:
            self.assertEqual(concept["spec"]["sections"][0]["variant"],"centered")
            self.assertEqual(concept["spec"]["sections"][1]["variant"],"compact")
            self.assertTrue(all(x["status"]=="preserved-explicit-choice" for x in concept["variant_changes"]))

    def test_rejects_invalid_page_structure(self):
        for spec in ({},{"sections":[]},{"sections":[{"type":"prose"}]},{"sections":[{"type":"hero"},None]}):
            with self.subTest(spec=spec), self.assertRaises(ValueError):
                generate_concepts(spec,"bad.html")

    def test_writes_three_independent_specs_and_reports(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); source=root/"source.json"
            source.write_text(json.dumps(self.spec),encoding="utf-8")
            result=write_concepts(source,"company.html",root/"output")
            self.assertEqual(len(result["concepts"]),3)
            for concept in result["concepts"]:
                spec_path=Path(concept["spec_path"])
                self.assertTrue(spec_path.is_file())
                saved=json.loads(spec_path.read_text(encoding="utf-8"))
                self.assertEqual(saved["sections"][0]["type"],"hero")
            self.assertTrue(Path(result["json_path"]).is_file())
            self.assertTrue(Path(result["markdown_path"]).is_file())
            self.assertIn("Narrative-led",Path(result["markdown_path"]).read_text(encoding="utf-8"))


    def test_technical_showcase_concepts_keep_split_only_when_image_exists(self):
        spec={"sections":[
            {"type":"hero","heading":"Welcome"},
            {"type":"technical-showcase","heading":"Specifications","items":[{"label":"Width","value":"10","source":"facts.md"},{"label":"Height","value":"20","source":"facts.md"}]}
        ]}
        result=generate_concepts(spec,"specs.html")
        for concept in result["concepts"]:
            self.assertNotEqual(concept["spec"]["sections"][1].get("variant"),"split")
        with_image=json.loads(json.dumps(spec))
        with_image["sections"][1]["image"]={"src":"/media/product.jpg","alt":"Product"}
        result=generate_concepts(with_image,"specs.html")
        variants={x["id"]:x["spec"]["sections"][1].get("variant") for x in result["concepts"]}
        self.assertEqual(variants,{"narrative":"grid","image-led":"split","conversion":"table"})


    def test_editorial_showcase_concepts_offer_distinct_magazine_compositions(self):
        spec={"sections":[
            {"type":"hero","heading":"Welcome"},
            {"type":"editorial-showcase","heading":"Editorial","intro":"Intro","source":"facts.md",
             "image":{"src":"/media/main.jpg","alt":"Main image"},
             "blocks":[{"title":"A","body":"One","source":"facts.md"},{"title":"B","body":"Two","source":"facts.md"}]}
        ]}
        result=generate_concepts(spec,"about.html")
        variants={item["id"]:item["spec"]["sections"][1].get("variant") for item in result["concepts"]}
        self.assertEqual(variants,{"narrative":"essay","image-led":"asymmetric","conversion":"diptych"})
        self.assertNotIn("variant",spec["sections"][1])


    def test_factory_story_concepts_offer_distinct_story_structures(self):
        spec={"sections":[
            {"type":"hero","heading":"Welcome"},
            {"type":"factory-story","heading":"Our story","source":"facts.md",
             "image":{"src":"/media/factory.jpg","alt":"Factory"},
             "chapters":[{"title":"A","body":"One","source":"facts.md"},{"title":"B","body":"Two","source":"facts.md"}]}
        ]}
        result=generate_concepts(spec,"about.html")
        variants={item["id"]:item["spec"]["sections"][1].get("variant") for item in result["concepts"]}
        self.assertEqual(variants,{"narrative":"timeline","image-led":"editorial","conversion":"process"})
        self.assertNotIn("variant",spec["sections"][1])

if __name__=="__main__":
    unittest.main()
