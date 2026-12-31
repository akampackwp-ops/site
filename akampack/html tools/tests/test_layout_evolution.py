import json,sys,tempfile,unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from layout_concepts import write_concepts
from layout_evolution import compose_evolved_layout

class LayoutEvolutionTests(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory(); self.root=Path(self.temp.name)
        self.source={"title":"Company","description":"Approved metadata","sections":[
            {"type":"hero","heading":"Welcome","body":"Original text","image":{"src":"/brand/hero.jpg","alt":"Factory"}},
            {"type":"cards","heading":"Services","items":[{"title":"One","body":"Fact"}]},
            {"type":"prose","heading":"Details","body":"Keep this exactly."}]}
        self.source_path=self.root/"company.json"
        self.source_path.write_text(json.dumps(self.source),encoding="utf-8")
        self.concepts=write_concepts(self.source_path,"company.html",self.root/"concepts")
    def tearDown(self): self.temp.cleanup()
    def test_mixes_variants_from_different_concepts_and_preserves_content(self):
        feedback={"section_choices":{"1":"narrative","2":"image-led","3":"conversion"}}
        fp=self.root/"feedback.json"; fp.write_text(json.dumps(feedback),encoding="utf-8")
        result=compose_evolved_layout(self.source_path,self.concepts["json_path"],fp,self.root/"evolved","company.html")
        evolved=json.loads(Path(result["evolved_spec"]).read_text(encoding="utf-8"))
        self.assertEqual([x.get("variant") for x in evolved["sections"]],["centered","standard",None])
        self.assertEqual([{k:v for k,v in x.items() if k!="variant"} for x in evolved["sections"]],
                         [{k:v for k,v in x.items() if k!="variant"} for x in self.source["sections"]])
        self.assertTrue(result["preservation"]["content_and_metadata_unchanged"])
        self.assertFalse(result["approval"]["production_generation_authorized"])
    def test_preserves_source_choice_and_existing_explicit_variant(self):
        source=dict(self.source); source["sections"]=[dict(x) for x in self.source["sections"]]
        source["sections"][0]["variant"]="minimal"
        self.source_path.write_text(json.dumps(source),encoding="utf-8")
        concepts=write_concepts(self.source_path,"company.html",self.root/"concepts2")
        fp=self.root/"feedback2.json"; fp.write_text(json.dumps({"section_choices":{"1":"source","2":"narrative"}}),encoding="utf-8")
        result=compose_evolved_layout(self.source_path,concepts["json_path"],fp,self.root/"evolved2","company.html")
        spec=json.loads(Path(result["evolved_spec"]).read_text(encoding="utf-8"))
        self.assertEqual(spec["sections"][0]["variant"],"minimal")
    def test_rejects_unknown_sections_and_invalid_concept(self):
        fp=self.root/"bad.json"; fp.write_text(json.dumps({"section_choices":{"99":"image-led"}}),encoding="utf-8")
        with self.assertRaises(ValueError):
            compose_evolved_layout(self.source_path,self.concepts["json_path"],fp,self.root/"badout","company.html")
        fp.write_text(json.dumps({"section_choices":{"1":"random"}}),encoding="utf-8")
        with self.assertRaises(ValueError):
            compose_evolved_layout(self.source_path,self.concepts["json_path"],fp,self.root/"badout2","company.html")
    def test_rejects_tampered_concept_content(self):
        concept=self.concepts["concepts"][0]
        path=Path(concept["spec_path"]); candidate=json.loads(path.read_text(encoding="utf-8"))
        candidate["sections"][0]["heading"]="Tampered"
        path.write_text(json.dumps(candidate),encoding="utf-8")
        fp=self.root/"feedback3.json"; fp.write_text(json.dumps({"section_choices":{"1":"narrative"}}),encoding="utf-8")
        with self.assertRaises(ValueError):
            compose_evolved_layout(self.source_path,self.concepts["json_path"],fp,self.root/"badout3","company.html")
    def test_refuses_to_overwrite_previous_evolution(self):
        fp=self.root/"feedback4.json"; fp.write_text(json.dumps({"section_choices":{}}),encoding="utf-8")
        out=self.root/"evolved4"
        compose_evolved_layout(self.source_path,self.concepts["json_path"],fp,out,"company.html")
        with self.assertRaises(FileExistsError):
            compose_evolved_layout(self.source_path,self.concepts["json_path"],fp,out,"company.html")
if __name__=="__main__": unittest.main()
