import json,sys,tempfile,unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from page_builder import build_page, validate_spec

class PageBuilderTests(unittest.TestCase):
    def fixture(self,root):
        out=root/"output"; pages=out/"pages"; pages.mkdir(parents=True)
        page=pages/"about.html"
        page.write_text('<!doctype html>\n<html lang="fa" dir="rtl">\n<head>\n  <meta charset="utf-8">\n  <meta name="viewport" content="width=device-width, initial-scale=1">\n  <title></title>\n</head>\n<body>\n</body>\n</html>\n',encoding="utf-8")
        for filename,marker in [("page-new.css","/*"),("style-new.css","/*"),("rtl-new.css","/*")]:
            (out/filename).write_text(f"{marker} about.html */\n/* END about.html */\n",encoding="utf-8")
        (out/"script-new.js").write_text("// about.html\n// END about.html\n",encoding="utf-8")
        (out/"page-new.js").write_text("// about.html\n// END about.html\n",encoding="utf-8")
        site=root/"site"; (site/"docs-brand").mkdir(parents=True)
        (site/"docs-brand"/"facts.md").write_text("# Verified\nCapacity: 20 units.",encoding="utf-8")
        spec={"title":"About <Company>","lang":"fa","dir":"rtl","description":"A description",
          "design_tokens":{"content_width_px":1320,"corner_radius_px":12,"grid_gap_px":24},
          "canonical":"https://example.test/about","robots":"index,follow",
          "og_image":"/media/about.jpg","alternates":[{"lang":"en","href":"https://example.test/en/about"}],
          "sections":[{"type":"hero","heading":"Hello <script>","body":"Welcome & enjoy","eyebrow":"Intro","href":"/contact","cta_label":"Contact"},
            {"type":"feature-grid","heading":"Benefits","items":[{"title":"One","body":"First"},{"title":"Two","body":"Second"}]},
            {"type":"prose","heading":"Details","paragraphs":["Paragraph one","Paragraph two"]}],
          "claims":[{"text":"Capacity: 20 units","sources":["facts.md"]}]}
        sp=root/"spec.json"; sp.write_text(json.dumps(spec),encoding="utf-8")
        return out,site,sp,page

    def test_applies_isolated_section_appearance_without_inline_styles(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            raw=json.loads(spec.read_text(encoding="utf-8"))
            raw["sections"][1]["appearance"]={
                "background":"#f2f5f8","color":"#18202a","padding_block_px":48,
                "padding_inline_px":28,"content_width_px":1040,"text_align":"center",
                "radius_px":12,"border_color":"#d1d9e0","border_width_px":1
            }
            raw["sections"].append({"type":"group","heading":"Grouped content","layout":"grid","children":[
                {"type":"prose","heading":"Nested","body":"Nested content",
                 "appearance":{"background":"#fff4e8","padding_block_px":20}}
            ]})
            spec.write_text(json.dumps(raw),encoding="utf-8")
            build_page(out,"about.html",spec,site,preview=True)
            html=page.read_text(encoding="utf-8")
            css=(out/"page-new.css").read_text(encoding="utf-8")
            self.assertIn('page-about__section--appearance-2',html)
            self.assertIn('page-about__section--appearance-4-1',html)
            self.assertIn(".page-about__section--appearance-2 { background-color:#f2f5f8;color:#18202a;padding-block:48px;padding-inline:28px;max-width:1040px;text-align:center;border-radius:12px;border-color:#d1d9e0;border-width:1px;border-style:solid;margin-inline:auto; }",css)
            self.assertIn(".page-about__section--appearance-4-1 { background-color:#fff4e8;padding-block:20px; }",css)
            self.assertNotIn("style=",html)
            self.assertNotIn("\\\\n",css)

    def test_rejects_unsafe_or_unknown_section_appearance(self):
        invalid=[
            {"background":"red"},
            {"color":"#12345;body{display:none}"},
            {"padding_block_px":-1},
            {"content_width_px":2000},
            {"radius_px":True},
            {"text_align":"left"},
            {"unknown":"value"}
        ]
        for appearance in invalid:
            with self.subTest(appearance=appearance), tempfile.TemporaryDirectory() as td:
                out,site,spec,page=self.fixture(Path(td))
                raw=json.loads(spec.read_text(encoding="utf-8"))
                raw["sections"][1]["appearance"]=appearance
                spec.write_text(json.dumps(raw),encoding="utf-8")
                with self.assertRaises(ValueError):
                    validate_spec(raw,"about.html",site)

    def test_applies_brand_color_and_typography_tokens(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            raw=json.loads(spec.read_text(encoding="utf-8"))
            raw["design_tokens"].update({
                "color_primary":"#123456","color_on_primary":"#ffffff",
                "color_text":"#17202a","color_surface":"#f7f8fa",
                "color_muted":"#667788","color_border":"#ccddee",
                "font_family":"Inter, Arial, sans-serif",
                "font_size_px":18,"line_height":1.8})
            spec.write_text(json.dumps(raw),encoding="utf-8")
            build_page(out,"about.html",spec,site,preview=True)
            css=(out/"page-new.css").read_text(encoding="utf-8")
            for expected in ("--page-about-primary:#123456","--page-about-text:#17202a",
                             "--page-about-surface:#f7f8fa","--page-about-border:#ccddee",
                             "font-family:Inter, Arial, sans-serif","font-size:18px","line-height:1.8"):
                self.assertIn(expected,css)

    def test_rejects_unsafe_brand_design_tokens(self):
        invalid=[
            {"color_primary":"red"},
            {"color_text":"#12345;body{display:none}"},
            {"font_family":"Arial;body{display:none}"},
            {"font_size_px":99},
            {"line_height":0.5}
        ]
        for tokens in invalid:
            with self.subTest(tokens=tokens), tempfile.TemporaryDirectory() as td:
                out,site,spec,page=self.fixture(Path(td))
                raw=json.loads(spec.read_text(encoding="utf-8"))
                raw["design_tokens"].update(tokens)
                spec.write_text(json.dumps(raw),encoding="utf-8")
                with self.assertRaises(ValueError):
                    validate_spec(raw,"about.html",site)


    def test_build_page_rejects_stale_or_missing_human_approval_before_writing(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            with self.assertRaisesRegex(SystemExit, "quality review missing"):
                build_page(out,"about.html",spec,site,approval_path=out/"pages"/"about.build-approval.json")
            self.assertIn("<body>\n</body>",page.read_text(encoding="utf-8"))
            css=(out/"page-new.css").read_text(encoding="utf-8")
            self.assertEqual(css,"/* about.html */\n/* END about.html */\n")

    def test_builds_semantic_escaped_html_and_scoped_css(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            result=build_page(out,"about.html",spec,site,preview=True)
            html=page.read_text(encoding="utf-8")
            self.assertIn("&lt;Company&gt;",html)
            self.assertIn("og:image",html)
            self.assertIn('hreflang="en"',html)
            self.assertIn('name="robots" content="index,follow"',html)
            self.assertIn("&lt;script&gt;",html)
            self.assertIn('<main class="page-about" id="page-about">',html)
            self.assertEqual(html.count("<h1>"),1)
            css=(out/"page-new.css").read_text()
            self.assertIn("page-about__grid",css)
            self.assertIn("1320px",css)
            self.assertIn("border-radius:12px",css)
            self.assertIn("gap:24px",css)
            self.assertEqual(result["sections"],3)
            ledger=json.loads(Path(result["claim_ledger"]).read_text())
            self.assertFalse(ledger["approval"]["claims_verified"])

    def test_composes_split_steps_and_native_accordion(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            raw=json.loads(spec.read_text(encoding="utf-8"))
            raw["sections"] += [
                {"type":"split","heading":"Our approach","body":"A careful process",
                 "image":{"src":"/media/process.jpg","alt":"Production process"},"image_side":"left"},
                {"type":"steps","heading":"How it works","items":[
                    {"title":"First","body":"Start here"},{"title":"Second","body":"Continue here"}]},
                {"type":"accordion","heading":"Common questions","items":[
                    {"title":"Question one?","body":"Answer one."},{"title":"Question two?","body":"Answer two."}]}
            ]
            spec.write_text(json.dumps(raw),encoding="utf-8")
            result=build_page(out,"about.html",spec,site,preview=True)
            html=page.read_text(encoding="utf-8")
            self.assertIn('class="page-about__split',html)
            self.assertIn("<ol class=",html)
            self.assertIn("<details",html)
            self.assertIn("<summary>",html)
            self.assertEqual(result["sections"],6)
            css=(out/"page-new.css").read_text(encoding="utf-8")
            self.assertIn("page-about__accordion-item",css)
            self.assertIn("page-about__split-image--left .page-about__split-copy",css)
            self.assertIn("grid-template-columns:1fr",css)

    def test_builds_nested_group_components_without_inline_styles(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            raw=json.loads(spec.read_text(encoding="utf-8"))
            raw["sections"].append({"type":"group","heading":"Explore","layout":"grid","columns":2,
                "children":[
                    {"type":"feature-grid","heading":"Highlights","items":[
                        {"title":"Durable","body":"Built for long use"},
                        {"title":"Flexible","body":"Multiple configurations"}]},
                    {"type":"image","heading":"Our facility","src":"/media/facility.jpg",
                     "alt":"Company production facility","caption":"Production site"}]})
            spec.write_text(json.dumps(raw),encoding="utf-8")
            result=build_page(out,"about.html",spec,site,preview=True)
            html=page.read_text(encoding="utf-8")
            self.assertIn('class="page-about__group page-about__group--grid page-about__group--cols-2"',html)
            self.assertIn('id="page-about-section-4-1"',html)
            self.assertIn('id="page-about-section-4-2"',html)
            self.assertIn('page-about__section--feature-grid',html)
            self.assertIn('page-about__section--image',html)
            self.assertNotIn('style="--page-about-group-columns',html)
            css=(out/"page-new.css").read_text(encoding="utf-8")
            self.assertIn("page-about__group--cols-2",css)
            self.assertIn("grid-template-columns:1fr",css)
            self.assertEqual(result["sections"],4)

    def test_supports_asymmetric_weighted_group_columns(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            raw=json.loads(spec.read_text(encoding="utf-8"))
            raw["sections"].append({"type":"group","heading":"Editorial layout","layout":"grid",
                "columns":3,"column_weights":[2,1,1],"children":[
                    {"type":"prose","heading":"Main","body":"Primary content"},
                    {"type":"image","heading":"Detail","src":"/media/detail.jpg","alt":"Detail"},
                    {"type":"prose","heading":"More","body":"Additional content"}]})
            spec.write_text(json.dumps(raw),encoding="utf-8")
            build_page(out,"about.html",spec,site,preview=True)
            html=page.read_text(encoding="utf-8")
            css=(out/"page-new.css").read_text(encoding="utf-8")
            self.assertIn("page-about__group--weights-4",html)
            self.assertIn("grid-template-columns:minmax(0,2fr) minmax(0,1fr) minmax(0,1fr)",css)
            self.assertNotIn("style=",html)

    def test_rejects_invalid_asymmetric_group_weights(self):
        invalid=[
            {"type":"group","heading":"Wrong count","columns":3,"column_weights":[2,1],
             "children":[{"type":"prose","heading":"Text","body":"Body"}]},
            {"type":"group","heading":"Wrong weight","columns":2,"column_weights":[2,0],
             "children":[{"type":"prose","heading":"Text","body":"Body"}]},
            {"type":"group","heading":"Wrong layout","layout":"stack","columns":2,"column_weights":[2,1],
             "children":[{"type":"prose","heading":"Text","body":"Body"}]}
        ]
        for section in invalid:
            with self.subTest(section=section), self.assertRaises(ValueError):
                validate_spec({"title":"T","sections":[{"type":"hero","heading":"H"},section]},"about.html","")

    def test_supports_independent_grid_child_spans_and_mobile_order(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            raw=json.loads(spec.read_text(encoding="utf-8"))
            raw["sections"].append({"type":"group","heading":"Editorial","layout":"grid","columns":3,
                "children":[
                    {"type":"prose","heading":"Lead","body":"Main story","column_span":2,"row_span":2},
                    {"type":"image","heading":"Photo","src":"/media/photo.jpg","alt":"Photo","mobile_order":1},
                    {"type":"prose","heading":"Aside","body":"Supporting story","mobile_order":2}
                ]})
            spec.write_text(json.dumps(raw),encoding="utf-8")
            build_page(out,"about.html",spec,site,preview=True)
            html=page.read_text(encoding="utf-8")
            css=(out/"page-new.css").read_text(encoding="utf-8")
            self.assertIn('id="page-about-section-4-1"',html)
            self.assertIn("#page-about-section-4-1 { grid-column:span 2; }",css)
            self.assertIn("#page-about-section-4-1 { grid-row:span 2; }",css)
            self.assertIn("@media (max-width:760px) { #page-about-section-4-2 { order:1; } }",css)
            self.assertIn("@media (max-width:760px) { #page-about-section-4-3 { order:2; } }",css)
            self.assertNotIn("style=",html)

    def test_rejects_grid_child_placement_outside_supported_bounds(self):
        invalid=[
            {"type":"group","heading":"Too wide","layout":"grid","columns":2,"children":[
                {"type":"prose","heading":"Text","body":"Body","column_span":3}]},
            {"type":"group","heading":"Stack placement","layout":"stack","columns":2,"children":[
                {"type":"prose","heading":"Text","body":"Body","row_span":2}]},
            {"type":"group","heading":"Invalid order","layout":"grid","columns":2,"children":[
                {"type":"prose","heading":"Text","body":"Body","mobile_order":0}]}
        ]
        for section in invalid:
            with self.subTest(section=section), self.assertRaises(ValueError):
                validate_spec({"title":"T","sections":[{"type":"hero","heading":"H"},section]},"about.html","")

    def test_rejects_nested_group_and_invalid_group_layout(self):
        invalid=[
            {"type":"group","heading":"Outer","children":[
                {"type":"group","heading":"Inner","children":[
                    {"type":"prose","heading":"Text","body":"Nested"}]}]},
            {"type":"group","heading":"Bad layout","layout":"masonry","children":[
                {"type":"prose","heading":"Text","body":"Body"}]}
        ]
        for section in invalid:
            with self.subTest(section=section), self.assertRaises(ValueError):
                validate_spec({"title":"T","sections":[{"type":"hero","heading":"H"},section]},"about.html","")

    def test_builds_accessible_keyboard_operable_tabs_and_scoped_js(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            raw=json.loads(spec.read_text(encoding="utf-8"))
            raw["sections"].append({"type":"tabs","heading":"Details","items":[
                {"title":"Overview","body":"First panel content"},
                {"title":"Specifications","body":"Second panel content"}]})
            spec.write_text(json.dumps(raw),encoding="utf-8")
            result=build_page(out,"about.html",spec,site,preview=True)
            html=page.read_text(encoding="utf-8")
            js=(out/"page-new.js").read_text(encoding="utf-8")
            self.assertIn('role="tablist"',html)
            self.assertIn('aria-selected="true"',html)
            self.assertIn('aria-controls="page-about-tabs-4-panel-1"',html)
            self.assertIn('role="tabpanel"',html)
            self.assertIn(' hidden>',html)
            self.assertIn('ArrowRight',js)
            self.assertIn('event.key === "Home"',js)
            self.assertIn('page-about-tabs-',js)
            css=(out/"page-new.css").read_text(encoding="utf-8")
            self.assertIn("page-about__tab:focus-visible",css)
            self.assertEqual(result["sections"],4)

    def test_rejects_tabs_with_fewer_than_two_or_incomplete_panels(self):
        cases=[
            {"type":"tabs","heading":"Tabs","items":[{"title":"Only","body":"Panel"}]},
            {"type":"tabs","heading":"Tabs","items":[{"title":"One","body":"Panel"},{"title":"Two","body":" "}]}
        ]
        for section in cases:
            with self.subTest(section=section), self.assertRaises(ValueError):
                validate_spec({"title":"T","sections":[{"type":"hero","heading":"H"},section]},"about.html","")

    def test_renders_reusable_cards_and_source_backed_stats(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            raw=json.loads(spec.read_text(encoding="utf-8"))
            raw["sections"] += [
                {"type":"cards","heading":"Solutions","layout":"grid","columns":2,"items":[
                    {"eyebrow":"Industrial","title":"Flexible film","body":"A verified product description.",
                     "image":{"src":"/media/film.jpg","alt":"Roll of packaging film"},
                     "href":"/products/film","cta_label":"Explore product"},
                    {"title":"Custom service","body":"A second card with no image."}]},
                {"type":"stats","heading":"At a glance","items":[
                    {"value":"20+","label":"Production units","detail":"Current documented figure","source":"facts.md"},
                    {"value":"5","label":"Film layers","source":"facts.md"}]}
            ]
            spec.write_text(json.dumps(raw),encoding="utf-8")
            result=build_page(out,"about.html",spec,site,preview=True)
            html=page.read_text(encoding="utf-8")
            self.assertIn('class="page-about__cards page-about__cards--grid page-about__cards--cols-2"',html)
            self.assertIn('alt="Roll of packaging film"',html)
            self.assertIn('href="/products/film"',html)
            self.assertIn('<dl class="page-about__stats">',html)
            self.assertIn('<dt>Production units</dt><dd><strong>20+</strong>',html)
            ledger=json.loads(Path(result["claim_ledger"]).read_text(encoding="utf-8"))
            stat_claims=[claim for claim in ledger["claims"] if claim.get("kind")=="stat"]
            self.assertEqual(len(stat_claims),2)
            self.assertEqual(stat_claims[0]["sources"],["facts.md"])
            css=(out/"page-new.css").read_text(encoding="utf-8")
            self.assertIn(".page-about__cards--cols-2",css)
            self.assertIn(".page-about__stat strong",css)
            self.assertNotIn("style=",html)

    def test_rejects_invalid_cards_and_stats_sources(self):
        cases=[
            {"type":"cards","heading":"Cards","items":[{"title":"Only one","body":"Text"}]},
            {"type":"cards","heading":"Cards","items":[
                {"title":"One","body":"Text","href":"/x"},
                {"title":"Two","body":"Text"}]},
            {"type":"cards","heading":"Cards","items":[
                {"title":"One","body":"Text","image":{"src":"/x.jpg","alt":" "}},
                {"title":"Two","body":"Text"}]},
            {"type":"stats","heading":"Stats","items":[
                {"value":"20","label":"Capacity","source":"missing.md"},
                {"value":"5","label":"Layers","source":"facts.md"}]}
        ]
        for section in cases:
            with self.subTest(kind=section["type"]), tempfile.TemporaryDirectory() as td:
                out,site,spec,page=self.fixture(Path(td))
                with self.assertRaises(ValueError):
                    validate_spec({"title":"T","sections":[{"type":"hero","heading":"H"},section]},"about.html",site)

    def test_renders_logo_cloud_and_source_verified_testimonials(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            raw=json.loads(spec.read_text(encoding="utf-8"))
            raw["sections"] += [
                {"type":"logo-cloud","heading":"Our partners","items":[
                    {"name":"Partner One","src":"/media/partner-one.svg","alt":"Partner One logo","href":"https://partner-one.example"},
                    {"name":"Partner Two","src":"/media/partner-two.svg","alt":"Partner Two logo"}]},
                {"type":"testimonials","heading":"Customer feedback","items":[
                    {"quote":"A verified customer statement.","author":"A. Customer",
                     "role":"Procurement manager","source":"facts.md"}]}
            ]
            spec.write_text(json.dumps(raw),encoding="utf-8")
            result=build_page(out,"about.html",spec,site,preview=True)
            html=page.read_text(encoding="utf-8")
            css=(out/"page-new.css").read_text(encoding="utf-8")
            ledger=json.loads(Path(result["claim_ledger"]).read_text(encoding="utf-8"))
            quote_claims=[claim for claim in ledger["claims"] if claim.get("kind")=="testimonial"]
            self.assertEqual(len(quote_claims),1)
            self.assertEqual(quote_claims[0]["sources"],["facts.md"])
            self.assertIn('class="page-about__logo-cloud"',html)
            self.assertIn('alt="Partner One logo"',html)
            self.assertIn('aria-label="Partner One"',html)
            self.assertIn('<blockquote><p>A verified customer statement.</p></blockquote>',html)
            self.assertIn('<cite>A. Customer</cite>',html)
            self.assertIn(".page-about__logo-cloud img",css)
            self.assertIn(".page-about__testimonial blockquote p",css)
            self.assertNotIn("style=",html)

    def test_rejects_unsafe_logos_and_unverified_testimonials(self):
        cases=[
            {"type":"logo-cloud","heading":"Logos","items":[
                {"name":"One","src":"javascript:alert(1)","alt":"Logo"},
                {"name":"Two","src":"/two.svg","alt":"Logo"}]},
            {"type":"logo-cloud","heading":"Logos","items":[
                {"name":"One","src":"/one.svg","alt":" "},
                {"name":"Two","src":"/two.svg","alt":"Logo"}]},
            {"type":"testimonials","heading":"Quotes","items":[
                {"quote":"A claim with no source","source":"not-present.md"}]}
        ]
        for section in cases:
            with self.subTest(kind=section["type"]), tempfile.TemporaryDirectory() as td:
                out,site,spec,page=self.fixture(Path(td))
                raw=json.loads(spec.read_text(encoding="utf-8"))
                raw["sections"].append(section)
                with self.assertRaises(ValueError):
                    validate_spec(raw,"about.html",site)

    def test_renders_source_backed_product_showcase_and_claims(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            raw=json.loads(spec.read_text(encoding="utf-8"))
            raw["sections"].append({"type":"product-showcase","heading":"Products","items":[
                {"name":"Industrial film","description":"Documented product summary.",
                 "source":"facts.md","image":{"src":"/media/film.jpg","alt":"Industrial film roll"},
                 "features":["Five layers","Stretch performance"],"href":"/products/film","cta_label":"View details"}]})
            spec.write_text(json.dumps(raw),encoding="utf-8")
            result=build_page(out,"about.html",spec,site,preview=True)
            html=page.read_text(encoding="utf-8")
            self.assertIn('class="page-about__products"',html)
            self.assertIn('<h3>Industrial film</h3>',html)
            self.assertIn('<li>Five layers</li>',html)
            self.assertIn('alt="Industrial film roll"',html)
            ledger=json.loads(Path(result["claim_ledger"]).read_text(encoding="utf-8"))
            product_claims=[claim for claim in ledger["claims"] if claim.get("kind")=="product"]
            self.assertEqual(len(product_claims),1)
            self.assertEqual(product_claims[0]["sources"],["facts.md"])
            self.assertIn(".page-about__product-image", (out/"page-new.css").read_text(encoding="utf-8"))

    def test_rejects_product_without_valid_source_or_paired_cta(self):
        cases=[
            {"name":"Product","description":"Description","source":"missing.md"},
            {"name":"Product","description":"Description","source":"facts.md","href":"/product"},
            {"name":"Product","description":"Description","source":"facts.md","features":[" "]}
        ]
        for item in cases:
            with self.subTest(item=item), tempfile.TemporaryDirectory() as td:
                out,site,spec,page=self.fixture(Path(td))
                raw=json.loads(spec.read_text(encoding="utf-8"))
                raw["sections"].append({"type":"product-showcase","heading":"Products","items":[item]})
                with self.assertRaises(ValueError):
                    validate_spec(raw,"about.html",site)

    def test_renders_distinct_composition_variants_and_mobile_rules(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            raw=json.loads(spec.read_text(encoding="utf-8"))
            raw["sections"][0]["variant"]="centered"
            raw["sections"] += [
                {"type":"split","heading":"Story","body":"A documented story.",
                 "variant":"image-dominant","image":{"src":"/media/story.jpg","alt":"Factory floor"}},
                {"type":"cards","heading":"Choices","variant":"editorial","columns":2,"items":[
                    {"title":"One","body":"First card"},{"title":"Two","body":"Second card"}]},
                {"type":"stats","heading":"Numbers","variant":"featured","items":[
                    {"value":"20","label":"Capacity","source":"facts.md"},
                    {"value":"5","label":"Layers","source":"facts.md"}]},
                {"type":"testimonials","heading":"Feedback","variant":"featured","items":[
                    {"quote":"Verified quote.","source":"facts.md"}]},
                {"type":"product-showcase","heading":"Products","variant":"horizontal","items":[
                    {"name":"Film","description":"Verified description.","source":"facts.md"}]}
            ]
            spec.write_text(json.dumps(raw),encoding="utf-8")
            build_page(out,"about.html",spec,site,preview=True)
            html=page.read_text(encoding="utf-8")
            css=(out/"page-new.css").read_text(encoding="utf-8")
            self.assertIn('page-about__section--variant-centered',html)
            self.assertIn('page-about__section--variant-image-dominant',html)
            self.assertIn('page-about__section--variant-editorial',html)
            self.assertIn('page-about__section--variant-featured',html)
            self.assertIn('page-about__section--variant-horizontal',html)
            self.assertIn(".page-about__section--variant-image-dominant .page-about__split",css)
            self.assertIn(".page-about__section--variant-horizontal .page-about__product",css)
            self.assertIn("@media",css)
            self.assertIn("grid-template-columns:1fr",css)
            self.assertNotIn("style=",html)

    def test_rejects_unknown_or_incompatible_visual_variants(self):
        invalid=[
            {"type":"hero","heading":"Hero","variant":"masonry"},
            {"type":"cards","heading":"Cards","variant":"full-bleed","items":[
                {"title":"One","body":"Body"},{"title":"Two","body":"Body"}]},
            {"type":"prose","heading":"Text","variant":"editorial","body":"Body"},
            {"type":"product-showcase","heading":"Products","variant":"featured","items":[
                {"name":"One","description":"Description","source":"facts.md"}]}
        ]
        for section in invalid:
            with self.subTest(section=section), tempfile.TemporaryDirectory() as td:
                out,site,spec,page=self.fixture(Path(td))
                raw=json.loads(spec.read_text(encoding="utf-8"))
                raw["sections"]=[raw["sections"][0],section]
                with self.assertRaises(ValueError):
                    validate_spec(raw,"about.html",site)

    def test_renders_gallery_and_accessible_comparison_table(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            raw=json.loads(spec.read_text(encoding="utf-8"))
            raw["sections"] += [
                {"type":"gallery","heading":"Our work","items":[
                    {"src":"/media/one.jpg","alt":"First production line","caption":"Line one"},
                    {"src":"/media/two.jpg","alt":"Second production line","caption":"Line two"}]},
                {"type":"comparison","heading":"Compare options","label_column":"Attribute",
                 "columns":["Basic","Advanced"],"rows":[
                    {"label":"Width","values":["Narrow","Wide"]},
                    {"label":"Finish","values":["Matte","Gloss"]}]}
            ]
            spec.write_text(json.dumps(raw),encoding="utf-8")
            result=build_page(out,"about.html",spec,site,preview=True)
            html=page.read_text(encoding="utf-8")
            self.assertIn('class="page-about__gallery"',html)
            self.assertIn('alt="First production line"',html)
            self.assertIn('<table class="page-about__comparison">',html)
            self.assertIn('<th scope="row">Width</th>',html)
            self.assertIn('<th scope="col">Attribute</th>',html)
            self.assertEqual(result["sections"],5)
            css=(out/"page-new.css").read_text(encoding="utf-8")
            self.assertIn("page-about__table-wrap",css)
            self.assertIn("overflow-x:auto",css)

    def test_rejects_invalid_gallery_and_comparison_data(self):
        cases=[
            {"type":"gallery","heading":"Gallery","items":[{"src":"/x.jpg","alt":" "},{"src":"/y.jpg","alt":"Second"}]},
            {"type":"comparison","heading":"Compare","columns":["One","Two"],"rows":[{"label":"Size","values":["Only one"]}]},
            {"type":"comparison","heading":"Compare","columns":["One"],"rows":[{"label":"Size","values":["One"]}]}
        ]
        for section in cases:
            with self.subTest(kind=section["type"]), self.assertRaises(ValueError):
                validate_spec({"title":"T","sections":[{"type":"hero","heading":"H"},section]},"about.html","")

    def test_rejects_malformed_composite_components(self):
        cases=[
            {"type":"split","heading":"Split","body":"Text","image":{"src":"/x.jpg","alt":""}},
            {"type":"steps","heading":"Steps","items":[{"title":"Only","body":"One"}]},
            {"type":"accordion","heading":"FAQ","items":[{"title":"Missing body"}]}
        ]
        for section in cases:
            with self.subTest(kind=section["type"]), self.assertRaises(ValueError):
                validate_spec({"title":"T","sections":[{"type":"hero","heading":"H"},section]},"about.html","")

    def test_rejects_unsupported_url_scheme_and_missing_image_alt(self):
        base={"title":"T","sections":[{"type":"hero","heading":"H","href":"javascript:alert(1)","cta_label":"Go"}]}
        with self.assertRaises(ValueError): validate_spec(base,"about.html","")
        base={"title":"T","sections":[{"type":"hero","heading":"H"},{"type":"image","heading":"Photo","src":"/x.jpg","alt":" "}]}
        with self.assertRaises(ValueError): validate_spec(base,"about.html","")

    def test_requires_single_first_hero(self):
        for sections in [[{"type":"prose","heading":"H"}],[{"type":"hero","heading":"H"},{"type":"hero","heading":"Again"}]]:
            with self.assertRaises(ValueError): validate_spec({"title":"T","sections":sections},"about.html","")

    def test_claim_source_must_exist_under_docs_brand(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); (root/"docs-brand").mkdir()
            with self.assertRaises(ValueError):
                validate_spec({"title":"T","sections":[{"type":"hero","heading":"H"}],
                  "claims":[{"text":"Fact","sources":["../../private.txt"]}]},"about.html",root)

    def test_rejects_windows_style_claim_path_and_requires_site_root(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); (root/"docs-brand").mkdir()
            for source in ["..\\secret.md","C:\\private\\facts.md"]:
                with self.assertRaises(ValueError):
                    validate_spec({"title":"T","sections":[{"type":"hero","heading":"H"}],
                      "claims":[{"text":"Fact","sources":[source]}]},"about.html",root)
            with self.assertRaises(ValueError):
                validate_spec({"title":"T","sections":[{"type":"hero","heading":"H"}],
                  "claims":[{"text":"Fact","sources":["facts.md"]}]},"about.html","")

    def test_rejects_non_object_first_section_cleanly(self):
        with self.assertRaises(ValueError):
            validate_spec({"title":"T","sections":["not-an-object"]},"about.html","")

    def test_rejects_invalid_robots_directive(self):
        with self.assertRaises(ValueError):
            validate_spec({"title":"T","robots":"index,follow;noarchive",
              "sections":[{"type":"hero","heading":"H"}]},"about.html","")

    def test_rejects_unsafe_design_token_ranges(self):
        with self.assertRaises(ValueError):
            validate_spec({"title":"T","sections":[{"type":"hero","heading":"H"}],
              "design_tokens":{"content_width_px":1240,"corner_radius_px":100}},"about.html","")

    def test_refuses_to_overwrite_edited_html_or_css(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            page.write_text("<html>edited</html>",encoding="utf-8")
            with self.assertRaises(SystemExit): build_page(out,"about.html",spec,site,preview=True)
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            css=out/"page-new.css"; css.write_text("/* about.html */\n.user-edit\n/* END about.html */\n")
            with self.assertRaises(SystemExit): build_page(out,"about.html",spec,site,preview=True)


    def test_renders_source_backed_responsive_media_showcase(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            raw=json.loads(spec.read_text(encoding="utf-8"))
            raw["sections"].append({
                "type":"media-showcase","heading":"A closer look","eyebrow":"Our approach",
                "body":"A carefully documented explanation of the company approach.",
                "source":"facts.md","image":{"src":"/media/real-factory.jpg","alt":"Team working on the production line"},
                "image_side":"end","image_fit":"contain","variant":"overlap",
                "highlights":[{"title":"Focus","body":"A documented capability."},
                              {"title":"Process","body":"A documented process."}],
                "href":"/contact","cta_label":"Talk to our team"
            })
            spec.write_text(json.dumps(raw),encoding="utf-8")
            result=build_page(out,"about.html",spec,site,preview=True)
            html=page.read_text(encoding="utf-8")
            css=(out/"page-new.css").read_text(encoding="utf-8")
            self.assertIn('page-about__section--media-showcase',html)
            self.assertIn('page-about__section--variant-overlap',html)
            self.assertIn('alt="Team working on the production line"',html)
            self.assertIn('class="page-about__media-showcase-media page-about__media-showcase-media--contain"',html)
            self.assertIn('class="page-about__media-showcase-highlights"',html)
            self.assertIn('href="/contact"',html)
            ledger=json.loads(Path(result["claim_ledger"]).read_text(encoding="utf-8"))
            self.assertEqual(ledger["claims"][-1]["kind"],"media-showcase")
            self.assertEqual(ledger["claims"][-1]["sources"],["facts.md"])
            self.assertIn(".page-about__section--variant-overlap .page-about__media-showcase-copy",css)
            self.assertIn("@media (max-width:760px)",css)
            self.assertNotIn("style=",html)

    def test_media_showcase_requires_safe_image_source_and_valid_content(self):
        invalid=[
            {"body":"Text","source":"facts.md","image":{"src":"javascript:alert(1)","alt":"Factory"}},
            {"body":"Text","source":"facts.md","image":{"src":"/x.jpg","alt":" "}},
            {"body":" ","source":"facts.md","image":{"src":"/x.jpg","alt":"Factory"}},
            {"body":"Text","source":"../outside.md","image":{"src":"/x.jpg","alt":"Factory"}},
            {"body":"Text","source":"facts.md","image":{"src":"/x.jpg","alt":"Factory"},"image_side":"left"},
            {"body":"Text","source":"facts.md","image":{"src":"/x.jpg","alt":"Factory"},"image_fit":"stretch"},
            {"body":"Text","source":"facts.md","image":{"src":"/x.jpg","alt":"Factory"},"highlights":[{"title":"Only title"}]},
            {"body":"Text","source":"facts.md","image":{"src":"/x.jpg","alt":"Factory"},"href":"/contact"},
            {"body":"Text","source":"facts.md","image":{"src":"/x.jpg","alt":"Factory"},"href":"/contact","cta_label":" "}
        ]
        for extra in invalid:
            with self.subTest(extra=extra), tempfile.TemporaryDirectory() as td:
                out,site,spec,page=self.fixture(Path(td))
                raw=json.loads(spec.read_text(encoding="utf-8"))
                raw["sections"].append({"type":"media-showcase","heading":"Showcase",**extra})
                with self.assertRaises(ValueError):
                    validate_spec(raw,"about.html",site)


    def test_renders_source_backed_technical_showcase_in_all_variants(self):
        for variant in ("grid","table","split"):
            with self.subTest(variant=variant), tempfile.TemporaryDirectory() as td:
                out,site,spec,page=self.fixture(Path(td))
                raw=json.loads(spec.read_text(encoding="utf-8"))
                section={
                    "type":"technical-showcase","heading":"Technical details",
                    "body":"Specifications published from reviewed brand documentation.",
                    "variant":variant,
                    "items":[
                        {"label":"Material","value":"LLDPE","source":"facts.md","note":"Documented material"},
                        {"label":"Layers","value":"5","unit":"layers","source":"facts.md"},
                        {"label":"Stretch","value":"250","unit":"%","source":"facts.md"}
                    ]
                }
                if variant=="split":
                    section["image"]={"src":"/media/product.png","alt":"Actual product package"}
                    section["image_fit"]="contain"
                raw["sections"].append(section)
                spec.write_text(json.dumps(raw),encoding="utf-8")
                result=build_page(out,"about.html",spec,site,preview=True)
                html=page.read_text(encoding="utf-8")
                ledger=json.loads(Path(result["claim_ledger"]).read_text(encoding="utf-8"))
                tech_claims=[x for x in ledger["claims"] if x.get("kind")=="technical-specification"]
                self.assertEqual(len(tech_claims),3)
                self.assertTrue(all(x["sources"]==["facts.md"] for x in tech_claims))
                self.assertIn('page-about__section--variant-'+variant,html)
                self.assertIn("<dt>Material</dt>",html) if variant!="table" else self.assertIn('<th scope="row">Material</th>',html)
                self.assertIn("LLDPE",html)
                self.assertNotIn("style=",html)
                if variant=="split":
                    self.assertIn('alt="Actual product package"',html)
                    self.assertIn("page-about__technical-media--contain",html)
                css=(out/"page-new.css").read_text(encoding="utf-8")
                self.assertIn(".page-about__technical-grid",css)
                self.assertIn("@media (max-width:760px)",css)

    def test_technical_showcase_rejects_missing_sources_invalid_specs_and_split_without_image(self):
        invalid=[
            {"items":[{"label":"Width","value":"10","source":"missing.md"},{"label":"Height","value":"20","source":"facts.md"}]},
            {"items":[{"label":"Width","value":"10"},{"label":"Height","value":"20","source":"facts.md"}]},
            {"items":[{"label":"Width","value":"10","source":"facts.md"}]},
            {"items":[{"label":"Width","value":"10","source":"facts.md"},{"label":"Height","value":"20","source":"facts.md"}],"variant":"split"},
            {"items":[{"label":"Width","value":"10","source":"facts.md"},{"label":"Height","value":"20","source":"facts.md"}],"variant":"unknown"},
            {"items":[{"label":"Width","value":"10","source":"facts.md"},{"label":"Height","value":"20","source":"facts.md"}],"image":{"src":"javascript:alert(1)","alt":"Product"}},
            {"items":[{"label":"Width","value":"10","source":"facts.md"},{"label":"Height","value":"20","source":"facts.md"}],"image":{"src":"/product.png","alt":" "}}
        ]
        for extra in invalid:
            with self.subTest(extra=extra), tempfile.TemporaryDirectory() as td:
                out,site,spec,page=self.fixture(Path(td))
                raw=json.loads(spec.read_text(encoding="utf-8"))
                raw["sections"].append({"type":"technical-showcase","heading":"Specs",**extra})
                spec.write_text(json.dumps(raw),encoding="utf-8")
                with self.assertRaises(ValueError):
                    validate_spec(raw,"about.html",site)


    def test_editorial_showcase_renders_variants_images_and_claim_sources(self):
        for variant in ("asymmetric","diptych","essay"):
            with self.subTest(variant=variant), tempfile.TemporaryDirectory() as td:
                out,site,spec,page=self.fixture(Path(td))
                raw=json.loads(spec.read_text(encoding="utf-8"))
                section={
                    "type":"editorial-showcase","heading":"A closer perspective",
                    "eyebrow":"Inside the work","lead":"A concise editorial statement.",
                    "intro":"A sourced introduction that frames the story.",
                    "source":"facts.md","variant":variant,"image_fit":"contain",
                    "image":{"src":"/media/main.jpg","alt":"Actual brand production detail"},
                    "blocks":[
                        {"title":"Craft","body":"A documented account of the craft.","source":"facts.md","image":{"src":"/media/detail.jpg","alt":"Close view of a product detail"}},
                        {"title":"People","body":"A documented account of the people and process.","source":"facts.md"}
                    ]
                }
                if variant=="diptych":
                    section["secondary_image"]={"src":"/media/secondary.jpg","alt":"Second real brand photograph"}
                raw["sections"].append(section)
                spec.write_text(json.dumps(raw),encoding="utf-8")
                result=build_page(out,"about.html",spec,site,preview=True)
                html=page.read_text(encoding="utf-8")
                ledger=json.loads(Path(result["claim_ledger"]).read_text(encoding="utf-8"))
                claims=[x for x in ledger["claims"] if x.get("kind","").startswith("editorial-showcase")]
                self.assertEqual(len(claims),3)
                self.assertTrue(all(x["sources"]==["facts.md"] for x in claims))
                self.assertIn("page-about__editorial-layout--"+variant,html)
                self.assertIn('alt="Actual brand production detail"',html)
                self.assertIn('alt="Close view of a product detail"',html)
                self.assertIn("A concise editorial statement.",html)
                if variant=="diptych":
                    self.assertIn('alt="Second real brand photograph"',html)
                self.assertNotIn("style=",html)
                css=(out/"page-new.css").read_text(encoding="utf-8")
                self.assertIn(".page-about__editorial-layout--"+variant,css)
                self.assertIn("@media (max-width:760px)",css)

    def test_editorial_showcase_rejects_missing_sources_images_and_invalid_variants(self):
        base={
            "type":"editorial-showcase","heading":"Editorial","intro":"Intro",
            "source":"facts.md","image":{"src":"/media/main.jpg","alt":"Main image"},
            "blocks":[{"title":"One","body":"First","source":"facts.md"},{"title":"Two","body":"Second","source":"facts.md"}]
        }
        invalid=[]
        x=json.loads(json.dumps(base)); x["source"]="../outside.md"; invalid.append(x)
        x=json.loads(json.dumps(base)); x["blocks"][0]["source"]="missing.md"; invalid.append(x)
        x=json.loads(json.dumps(base)); x["image"]["src"]="javascript:alert(1)"; invalid.append(x)
        x=json.loads(json.dumps(base)); x["image"]["alt"]=" "; invalid.append(x)
        x=json.loads(json.dumps(base)); x["blocks"]=[x["blocks"][0]]; invalid.append(x)
        x=json.loads(json.dumps(base)); x["variant"]="unknown"; invalid.append(x)
        x=json.loads(json.dumps(base)); x["variant"]="diptych"; invalid.append(x)
        x=json.loads(json.dumps(base)); x["secondary_image"]={"src":"/media/two.jpg","alt":" "}; invalid.append(x)
        for section in invalid:
            with self.subTest(section=section), tempfile.TemporaryDirectory() as td:
                out,site,spec,page=self.fixture(Path(td))
                raw=json.loads(spec.read_text(encoding="utf-8"))
                raw["sections"].append(section)
                with self.assertRaises(ValueError):
                    validate_spec(raw,"about.html",site)


    def test_factory_story_renders_three_variants_and_tracks_each_source(self):
        for variant in ("timeline","editorial","process"):
            with self.subTest(variant=variant), tempfile.TemporaryDirectory() as td:
                out,site,spec,page=self.fixture(Path(td))
                raw=json.loads(spec.read_text(encoding="utf-8"))
                raw["sections"].append({
                    "type":"factory-story","heading":"Our documented journey",
                    "eyebrow":"Company story","intro":"A sourced introduction to the company.",
                    "source":"facts.md","variant":variant,"image_fit":"contain",
                    "image":{"src":"/media/factory.jpg","alt":"Actual factory production hall"},
                    "chapters":[
                        {"title":"Origins","body":"The documented founding story.","source":"facts.md","date_label":"Company history","image":{"src":"/media/origins.jpg","alt":"Archival company photograph"}},
                        {"title":"Production","body":"A documented description of the production site.","source":"facts.md"},
                        {"title":"Today","body":"A current documented company description.","source":"facts.md"}
                    ]
                })
                spec.write_text(json.dumps(raw),encoding="utf-8")
                result=build_page(out,"about.html",spec,site,preview=True)
                html=page.read_text(encoding="utf-8")
                ledger=json.loads(Path(result["claim_ledger"]).read_text(encoding="utf-8"))
                story_claims=[x for x in ledger["claims"] if x.get("kind","").startswith("factory-story")]
                self.assertEqual(len(story_claims),4)
                self.assertTrue(all(x["sources"]==["facts.md"] for x in story_claims))
                self.assertIn('page-about__factory-chapters--'+variant,html)
                self.assertIn('<ol class="page-about__factory-chapters',html)
                self.assertIn('<li class="page-about__factory-chapter">',html)
                self.assertIn('alt="Actual factory production hall"',html)
                self.assertIn('alt="Archival company photograph"',html)
                self.assertIn('page-about__factory-hero-media--contain',html)
                self.assertNotIn("style=",html)
                css=(out/"page-new.css").read_text(encoding="utf-8")
                self.assertIn(".page-about__factory-chapters--timeline",css)
                self.assertIn("@media (max-width:760px)",css)

    def test_factory_story_rejects_missing_or_unsafe_chapter_evidence(self):
        base={
            "type":"factory-story","heading":"Story","source":"facts.md",
            "image":{"src":"/media/factory.jpg","alt":"Factory"},
            "chapters":[
                {"title":"One","body":"First","source":"facts.md"},
                {"title":"Two","body":"Second","source":"facts.md"}
            ]
        }
        invalid=[]
        x=json.loads(json.dumps(base)); x["source"]="missing.md"; invalid.append(x)
        x=json.loads(json.dumps(base)); x["chapters"][0]["source"]="../outside.md"; invalid.append(x)
        x=json.loads(json.dumps(base)); x["chapters"][1].pop("source"); invalid.append(x)
        x=json.loads(json.dumps(base)); x["chapters"]=[x["chapters"][0]]; invalid.append(x)
        x=json.loads(json.dumps(base)); x["chapters"]=[*x["chapters"]]*5; invalid.append(x)
        x=json.loads(json.dumps(base)); x["image"]["alt"]=" "; invalid.append(x)
        x=json.loads(json.dumps(base)); x["image"]["src"]="javascript:alert(1)"; invalid.append(x)
        x=json.loads(json.dumps(base)); x["variant"]="unknown"; invalid.append(x)
        x=json.loads(json.dumps(base)); x["chapters"][0]["image"]={"src":"/media/a.jpg","alt":" "}; invalid.append(x)
        for section in invalid:
            with self.subTest(section=section), tempfile.TemporaryDirectory() as td:
                out,site,spec,page=self.fixture(Path(td))
                raw=json.loads(spec.read_text(encoding="utf-8"))
                raw["sections"].append(section)
                with self.assertRaises(ValueError):
                    validate_spec(raw,"about.html",site)


if __name__=="__main__": unittest.main()
